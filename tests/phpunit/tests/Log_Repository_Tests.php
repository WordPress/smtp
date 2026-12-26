<?php
/**
 * Tests for the Log_Repository class.
 *
 * @package smtp
 */

use WordPress\SMTP\Attachment_Store;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Test_Utils\Traits\With_Attachments;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Log_Repository_Tests extends WP_UnitTestCase {
	use With_Attachments;
	use With_Log_Table;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	public static function set_up_before_class() {
		global $wpdb;

		parent::set_up_before_class();

		// The plugin creates the real table on init while the test suite boots. Without it, these tests
		// only see the temporary table they create, so dropping that one really leaves no table.
		$table = ( new Log_Repository() )->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	public function tear_down() {
		$this->delete_attachments();

		parent::tear_down();
	}

	public static function tear_down_after_class() {
		global $wpdb;

		// ALTER TABLE commits, so the columns a test dropped stay dropped. The next test class gets a new table.
		$table = ( new Log_Repository() )->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$this->repository = new Log_Repository();

		// Tests drop columns of the table, which is not rolled back, so every test starts from a new one.
		$this->drop_table();
		$this->create_log_table();
	}

	private function entry( string $status = 'sent', string $subject = 'Subject' ): array {
		return array(
			'recipient' => 'to@example.org',
			'subject'   => $subject,
			'status'    => $status,
			'error'     => 'failed' === $status ? 'Boom' : '',
			'provider'  => 'smtp',
		);
	}

	public function test_table_name_uses_the_site_prefix() {
		global $wpdb;

		$this->assertSame( $wpdb->prefix . 'smtp_logs', $this->repository->get_table_name() );
	}

	public function test_maybe_upgrade_stores_the_schema_version() {
		delete_option( Log_Repository::DB_VERSION_OPTION );

		$this->repository->maybe_upgrade();

		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_is_skipped_when_the_version_matches() {
		update_option( Log_Repository::DB_VERSION_OPTION, Log_Repository::DB_VERSION );

		$this->repository->maybe_upgrade();

		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_insert_stores_the_entry() {
		$this->repository->insert( $this->entry( 'failed', 'Hello' ) );

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'to@example.org', $entries[0]['recipient'] );
		$this->assertSame( 'Hello', $entries[0]['subject'] );
		$this->assertSame( 'failed', $entries[0]['status'] );
		$this->assertSame( 'Boom', $entries[0]['error'] );
		$this->assertSame( 'smtp', $entries[0]['provider'] );
	}

	public function test_insert_stores_the_date_in_gmt() {
		$this->repository->insert( $this->entry() );

		$created = strtotime( $this->get_logged_entries()[0]['created_at'] . ' UTC' );

		$this->assertEqualsWithDelta( time(), $created, 5 );
	}

	public function test_count_filters_by_status() {
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed' ) );

		$this->assertSame( 3, $this->repository->count() );
		$this->assertSame( 2, $this->repository->count( array( 'status' => 'sent' ) ) );
		$this->assertSame( 1, $this->repository->count( array( 'status' => 'failed' ) ) );
	}

	public function test_count_is_zero_for_an_empty_log() {
		$this->assertSame( 0, $this->repository->count() );
	}

	public function test_get_status_counts_counts_every_status() {
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed' ) );

		$this->assertSame(
			array(
				'all'    => 3,
				'sent'   => 2,
				'failed' => 1,
			),
			$this->repository->get_status_counts()
		);
	}

	public function test_get_status_counts_ignores_the_status_filter() {
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed' ) );

		$this->assertSame(
			array(
				'all'    => 2,
				'sent'   => 1,
				'failed' => 1,
			),
			$this->repository->get_status_counts( array( 'status' => 'failed' ) )
		);
	}

	public function test_get_status_counts_is_zero_for_an_empty_log() {
		$this->assertSame(
			array(
				'all'    => 0,
				'sent'   => 0,
				'failed' => 0,
			),
			$this->repository->get_status_counts()
		);
	}

	public function test_get_items_returns_the_newest_first() {
		$this->repository->insert( $this->entry( 'sent', 'First' ) );
		$this->repository->insert( $this->entry( 'sent', 'Second' ) );

		$items = $this->repository->get_items();

		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_filters_by_status() {
		$this->repository->insert( $this->entry( 'sent', 'Ok' ) );
		$this->repository->insert( $this->entry( 'failed', 'Bad' ) );

		$items = $this->repository->get_items( array( 'status' => 'failed' ) );

		$this->assertSame( array( 'Bad' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_paginates() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->repository->insert( $this->entry( 'sent', "Mail {$i}" ) );
		}

		$first_page  = $this->repository->get_items( array( 'per_page' => 2 ) );
		$second_page = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 2,
			)
		);
		$last_page   = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 4,
			)
		);

		$this->assertSame( array( 'Mail 5', 'Mail 4' ), wp_list_pluck( $first_page, 'subject' ) );
		$this->assertSame( array( 'Mail 3', 'Mail 2' ), wp_list_pluck( $second_page, 'subject' ) );
		$this->assertSame( array( 'Mail 1' ), wp_list_pluck( $last_page, 'subject' ) );
	}

	public function test_purge_deletes_only_old_entries() {
		global $wpdb;

		$this->repository->insert( $this->entry( 'sent', 'Old' ) );
		$this->repository->insert( $this->entry( 'sent', 'Recent' ) );

		$wpdb->update(
			$this->repository->get_table_name(),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 40 * DAY_IN_SECONDS ) ) ),
			array( 'subject' => 'Old' )
		);

		$this->repository->purge( 30 );

		$this->assertSame( array( 'Recent' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	public function test_purge_deletes_in_batches() {
		global $wpdb;

		$table  = $this->repository->get_table_name();
		$old    = gmdate( 'Y-m-d H:i:s', time() - ( 40 * DAY_IN_SECONDS ) );
		$values = implode( ',', array_fill( 0, Log_Repository::PURGE_BATCH_SIZE + 1, $wpdb->prepare( "(%s, 'to@example.org', 'Old', 'sent', '', 'smtp')", $old ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "INSERT INTO {$table} (created_at, recipient, subject, status, error, provider) VALUES {$values}" );
		$this->repository->insert( $this->entry( 'sent', 'Recent' ) );

		$deletes = array();
		$record  = static function ( $query ) use ( &$deletes ) {
			if ( 0 === stripos( $query, 'DELETE' ) ) {
				$deletes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $record );
		$deleted = $this->repository->purge( 30 );
		remove_filter( 'query', $record );

		$this->assertSame( Log_Repository::PURGE_BATCH_SIZE + 1, $deleted );
		$this->assertCount( 2, $deletes );
		$this->assertStringContainsString( 'ORDER BY created_at, id', $deletes[0] );
		$this->assertSame( array( 'Recent' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	public function test_purge_returns_false_when_a_query_fails() {
		global $wpdb;

		$this->repository->insert( $this->entry( 'sent', 'Old' ) );

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'DELETE' ) ? 'DELETE FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = $this->repository->purge( -1 );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertFalse( $result );
	}

	public function test_clear_deletes_every_entry_in_batches() {
		global $wpdb;

		$table  = $this->repository->get_table_name();
		$values = implode( ',', array_fill( 0, Log_Repository::PURGE_BATCH_SIZE + 1, "(NOW(), 'to@example.org', 'Mail', 'sent', '', 'smtp')" ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "INSERT INTO {$table} (created_at, recipient, subject, status, error, provider) VALUES {$values}" );

		$deletes = array();
		$record  = static function ( $query ) use ( &$deletes ) {
			if ( 0 === stripos( $query, 'DELETE' ) ) {
				$deletes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $record );
		$deleted = $this->repository->clear();
		remove_filter( 'query', $record );

		$this->assertSame( Log_Repository::PURGE_BATCH_SIZE + 1, $deleted );
		$this->assertCount( 2, $deletes );
		$this->assertStringContainsString( 'LIMIT', $deletes[0] );
		$this->assertStringNotContainsString( 'TRUNCATE', implode( ' ', $deletes ) );
		$this->assertSame( 0, $this->repository->count() );
	}

	public function test_clear_returns_zero_for_an_empty_log() {
		$this->assertSame( 0, $this->repository->clear() );
	}

	public function test_clear_returns_false_when_a_query_fails() {
		global $wpdb;

		$this->repository->insert( $this->entry() );

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'DELETE' ) ? 'DELETE FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = $this->repository->clear();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertFalse( $result );
	}

	public function test_count_failed_since_counts_only_newer_failures() {
		global $wpdb;

		$this->repository->insert( $this->entry( 'failed' ) );
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed', 'Old' ) );
		$wpdb->update(
			$this->repository->get_table_name(),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 2 * DAY_IN_SECONDS ) ) ),
			array( 'subject' => 'Old' )
		);

		$this->assertSame( 1, $this->repository->count_failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$this->assertSame( 2, $this->repository->count_failed_since( gmdate( 'Y-m-d H:i:s', time() - ( 3 * DAY_IN_SECONDS ) ) ) );
	}

	public function test_insert_stores_the_connection() {
		$entry                  = $this->entry();
		$entry['connection_id'] = 'sponsors';

		$this->repository->insert( $entry );

		$this->assertSame( 'sponsors', $this->get_logged_entries()[0]['connection_id'] );
	}

	public function test_insert_leaves_the_connection_empty_by_default() {
		$this->repository->insert( $this->entry() );

		$this->assertSame( '', $this->get_logged_entries()[0]['connection_id'] );
	}

	public function test_insert_keeps_the_entry_when_the_table_has_no_connection_column_yet() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// Like a request that runs while another one still upgrades the table to the current schema.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN connection_id" );

		$entry                  = $this->entry( 'sent', 'Early email' );
		$entry['connection_id'] = 'sponsors';
		$suppress               = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 'Early email', $this->get_logged_entries()[0]['subject'] );
	}

	private const VERSION_3_COLUMNS = array( 'cc', 'bcc', 'reply_to', 'from_address', 'content_type', 'message_id', 'duration_ms', 'headers', 'initiator', 'message', 'attachments', 'content_status' );

	private const ADDRESS_COLUMNS = array( 'recipient', 'cc', 'bcc', 'reply_to', 'from_address' );

	private function get_column_names(): array {
		global $wpdb;

		$table = $this->repository->get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return wp_list_pluck( $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ), 'Field' );
	}

	private function drop_version_3_columns() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		$drops = implode(
			', ',
			array_map(
				static function ( $column ) {
					return "DROP COLUMN {$column}";
				},
				self::VERSION_3_COLUMNS
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} {$drops}" );
	}

	public function test_get_items_does_not_load_the_message() {
		$this->repository->insert(
			$this->entry() + array(
				'message'        => 'Body',
				'content_status' => 'stored',
			)
		);

		$item = $this->repository->get_items()[0];

		$this->assertArrayNotHasKey( 'message', $item );
		$this->assertSame( 'stored', $item['content_status'] );
	}

	public function test_insert_keeps_the_message_out_when_the_table_has_no_content_status_column() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN content_status" );
		update_option( Log_Repository::DB_VERSION_OPTION, Log_Repository::DB_VERSION );

		$this->repository->insert(
			$this->entry( 'sent', 'Hello' ) + array(
				'message'        => 'Body',
				'content_status' => 'stored',
			)
		);

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'Hello', $entries[0]['subject'] );
		$this->assertNull( $entries[0]['message'] );
	}

	public function test_maybe_upgrade_creates_the_version_3_columns() {
		foreach ( self::VERSION_3_COLUMNS as $column ) {
			$this->assertContains( $column, $this->get_column_names(), $column );
		}
	}

	public function test_maybe_upgrade_from_version_2_keeps_the_entries_and_leaves_the_new_fields_empty() {
		$this->repository->insert( $this->entry( 'failed', 'Old email' ) );
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		$this->repository->maybe_upgrade();

		$this->assertSame( '3', get_option( Log_Repository::DB_VERSION_OPTION ) );
		foreach ( self::VERSION_3_COLUMNS as $column ) {
			$this->assertContains( $column, $this->get_column_names(), $column );
		}

		$entries = $this->get_logged_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'Old email', $entries[0]['subject'] );
		foreach ( self::VERSION_3_COLUMNS as $column ) {
			$this->assertNull( $entries[0][ $column ], $column );
		}
	}

	public function test_maybe_upgrade_adds_the_new_columns_in_one_query() {
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		$alters  = array();
		$collect = static function ( $query ) use ( &$alters ) {
			if ( 0 === stripos( ltrim( $query ), 'ALTER TABLE' ) ) {
				$alters[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $collect );
		$this->repository->maybe_upgrade();
		remove_filter( 'query', $collect );

		$this->assertCount( 1, $alters );
		$this->assertSame( count( self::VERSION_3_COLUMNS ), substr_count( $alters[0], 'ADD COLUMN' ) );
		$this->assertSame( '3', get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_does_not_alter_a_table_that_is_up_to_date() {
		$queries = array();
		$collect = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;

			return $query;
		};
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		add_filter( 'query', $collect );
		$this->repository->maybe_upgrade();
		remove_filter( 'query', $collect );

		$alters = array_filter(
			$queries,
			static function ( $query ) {
				return 0 === stripos( ltrim( $query ), 'ALTER TABLE' );
			}
		);
		$this->assertSame( array(), array_values( $alters ) );
	}

	public function test_maybe_upgrade_keeps_the_version_unsaved_when_the_columns_cannot_be_added() {
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		// Like a database user that can not alter tables, or an ALTER that times out.
		$block = static function ( $query ) {
			return 0 === stripos( ltrim( $query ), 'ALTER TABLE' ) ? 'SELECT 1' : $query;
		};
		add_filter( 'query', $block, PHP_INT_MAX );
		$this->repository->maybe_upgrade();
		remove_filter( 'query', $block, PHP_INT_MAX );

		$this->assertSame( '2', get_option( Log_Repository::DB_VERSION_OPTION ) );
		$this->assertNotFalse( get_transient( Log_Repository::UPGRADE_LOCK ) );

		// The privacy lookup keeps working with the columns the table has.
		$entry              = $this->entry( 'sent', 'Still found' );
		$entry['recipient'] = 'jane@example.com';
		$this->repository->insert( $entry );
		$this->assertCount( 1, $this->repository->get_items_by_recipient( 'jane@example.com', 100 ) );
	}

	public function test_insert_stores_the_version_3_details() {
		$entry = $this->entry() + array(
			'cc'           => 'Cc Person <cc@example.org>',
			'bcc'          => 'bcc@example.org',
			'reply_to'     => 'Reply Person <reply@example.org>',
			'from_address' => 'WordPress <wordpress@example.org>',
			'content_type' => 'text/html',
			'message_id'   => '<abc123@example.org>',
			'duration_ms'  => 245,
		);

		$this->repository->insert( $entry );

		$row = $this->get_logged_entries()[0];
		$this->assertSame( 'Cc Person <cc@example.org>', $row['cc'] );
		$this->assertSame( 'bcc@example.org', $row['bcc'] );
		$this->assertSame( 'Reply Person <reply@example.org>', $row['reply_to'] );
		$this->assertSame( 'WordPress <wordpress@example.org>', $row['from_address'] );
		$this->assertSame( 'text/html', $row['content_type'] );
		$this->assertSame( '<abc123@example.org>', $row['message_id'] );
		$this->assertSame( '245', $row['duration_ms'] );
	}

	public function test_insert_leaves_missing_and_blank_details_empty() {
		$this->repository->insert(
			$this->entry() + array(
				'cc'          => '',
				'duration_ms' => null,
			)
		);

		$row = $this->get_logged_entries()[0];
		foreach ( self::VERSION_3_COLUMNS as $column ) {
			$this->assertNull( $row[ $column ], $column );
		}
	}

	public function test_insert_keeps_the_entry_when_the_table_has_no_version_3_columns_yet() {
		global $wpdb;

		$this->drop_version_3_columns();

		$entry                  = $this->entry( 'sent', 'Early email' );
		$entry['connection_id'] = 'sponsors';
		$entry['cc']            = 'cc@example.org';
		$entry['duration_ms']   = 12;
		$suppress               = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$row = $this->get_logged_entries()[0];
		$this->assertSame( 'Early email', $row['subject'] );
		$this->assertSame( 'sponsors', $row['connection_id'] );
	}

	public function test_insert_keeps_the_entry_when_the_table_still_has_the_version_1_schema() {
		global $wpdb;

		$this->drop_version_3_columns();
		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN connection_id" );

		$entry                  = $this->entry( 'sent', 'Very early email' );
		$entry['connection_id'] = 'sponsors';
		$entry['cc']            = 'cc@example.org';
		$suppress               = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 'Very early email', $this->get_logged_entries()[0]['subject'] );
	}

	public function test_insert_keeps_the_details_of_the_columns_a_half_upgraded_table_has() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN message_id" );

		$entry               = $this->entry( 'sent', 'Half upgraded' );
		$entry['cc']         = 'Cc Person <cc@example.org>';
		$entry['message_id'] = '<id@example.org>';
		$suppress            = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$logged = $this->get_logged_entries()[0];
		$this->assertSame( 'Half upgraded', $logged['subject'] );
		$this->assertSame( 'Cc Person <cc@example.org>', $logged['cc'] );
	}

	public function test_get_items_by_recipient_matches_the_address_in_every_address_column() {
		foreach ( self::ADDRESS_COLUMNS as $column ) {
			$entry              = $this->entry( 'sent', $column );
			$entry['recipient'] = 'other@example.org';
			$entry[ $column ]   = 'Jane <jane@example.com>';
			$this->repository->insert( $entry );
		}

		$entry       = $this->entry( 'sent', 'Not hers' );
		$entry['cc'] = 'ajane@example.com, j_ne@example.com';
		$this->repository->insert( $entry );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( self::ADDRESS_COLUMNS, wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_by_recipient_matches_an_address_inside_a_list_of_a_new_column() {
		$entry        = $this->entry( 'sent', 'In a list' );
		$entry['bcc'] = 'a@example.org, jane@example.com, b@example.org';
		$this->repository->insert( $entry );

		$this->assertCount( 1, $this->repository->get_items_by_recipient( 'jane@example.com', 100 ) );
	}

	public function test_get_items_by_recipient_reads_every_address_column_while_the_version_is_not_saved() {
		$entry              = $this->entry( 'sent', 'In the Bcc' );
		$entry['recipient'] = 'other@example.org';
		$entry['bcc']       = 'Jane <jane@example.com>';
		$this->repository->insert( $entry );

		// Like the minute after dbDelta() added the columns, or when it could not add all of them.
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( array( 'In the Bcc' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_by_recipient_reads_the_address_columns_that_exist() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN from_address" );

		$entry        = $this->entry( 'sent', 'In the Cc' );
		$entry['cc']  = 'jane@example.com';
		$entry['bcc'] = 'jane@example.com';
		$this->repository->insert( $entry );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( array( 'In the Cc' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_by_recipient_sends_no_query_when_the_table_is_missing() {
		$this->drop_table();

		$selects = array();
		$collect = static function ( $query ) use ( &$selects ) {
			if ( 0 === stripos( ltrim( $query ), 'SELECT' ) ) {
				$selects[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $collect );
		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );
		remove_filter( 'query', $collect );

		$this->assertSame( array(), $items );
		$this->assertSame( array(), $selects );
	}

	public function test_get_items_by_recipient_only_reads_the_recipient_when_the_version_3_columns_are_missing() {
		$entry              = $this->entry( 'sent', 'Before version 3' );
		$entry['recipient'] = 'jane@example.com';
		$this->repository->insert( $entry );
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( array( 'Before version 3' ), wp_list_pluck( $items, 'subject' ) );
	}

	private function drop_table() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	public function test_maybe_upgrade_keeps_the_version_unsaved_when_the_table_cannot_be_created() {
		global $wpdb;

		$this->drop_table();
		delete_option( Log_Repository::DB_VERSION_OPTION );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		// Like a database user without the CREATE privilege.
		$block = static function ( $query ) {
			return false !== stripos( $query, 'CREATE' ) && false !== strpos( $query, 'smtp_logs' ) ? 'SELECT * FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $block );
		$suppress = $wpdb->suppress_errors();
		$this->repository->maybe_upgrade();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $block );

		$this->assertFalse( get_option( Log_Repository::DB_VERSION_OPTION ) );

		// The next attempt waits instead of running on every request.
		$this->repository->maybe_upgrade();
		$this->assertFalse( get_option( Log_Repository::DB_VERSION_OPTION ) );

		delete_transient( Log_Repository::UPGRADE_LOCK );
		$this->repository->maybe_upgrade();
		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );
		$this->assertFalse( get_transient( Log_Repository::UPGRADE_LOCK ) );
	}

	public function test_maybe_upgrade_waits_while_another_request_creates_the_table() {
		delete_option( Log_Repository::DB_VERSION_OPTION );
		set_transient( Log_Repository::UPGRADE_LOCK, '1', MINUTE_IN_SECONDS );

		$this->repository->maybe_upgrade();

		$this->assertFalse( get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_insert_creates_the_table_for_email_sent_before_init() {
		$this->drop_table();
		delete_option( Log_Repository::DB_VERSION_OPTION );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		$this->repository->insert( $this->entry( 'sent', 'Early email' ) );

		$this->assertSame( 'Early email', $this->get_logged_entries()[0]['subject'] );
	}

	public function test_insert_recreates_a_table_dropped_after_the_upgrade() {
		global $wpdb;

		$this->drop_table();
		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );

		$suppress = $wpdb->suppress_errors( true );
		$this->repository->insert( $this->entry( 'failed', 'After the drop' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 'After the drop', $this->get_logged_entries()[0]['subject'] );
	}

	private function insert_with_file( string $subject ) {
		$this->repository->insert(
			$this->entry( 'sent', $subject ) + array(
				'message'        => 'Body',
				'content_status' => 'stored',
				'attachments'    => ( new Attachment_Store() )->store( array( $this->create_file( $subject ) ) ),
			)
		);
	}

	public function test_delete_removes_the_files_of_the_deleted_entries_only() {
		$this->insert_with_file( 'One' );
		$this->insert_with_file( 'Two' );

		$this->assertSame( 1, $this->repository->delete( array( (int) $this->get_logged_entries()[0]['id'] ) ) );

		$files = $this->get_stored_files();
		$this->assertCount( 1, $files );
		$this->assertStringEqualsFile( $files[0], 'Two' );
	}

	public function test_clear_removes_every_file_and_counts_every_entry() {
		$this->insert_with_file( 'One' );
		$this->repository->insert( $this->entry( 'sent', 'No file' ) );
		$this->insert_with_file( 'Two' );

		$this->assertSame( 3, $this->repository->clear() );
		$this->assertSame( array(), $this->get_logged_entries() );
		$this->assertSame( array(), $this->get_stored_files() );
	}

	public function test_an_entry_that_can_not_be_deleted_keeps_its_file() {
		global $wpdb;

		$this->insert_with_file( 'One' );

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'DELETE' ) ? 'DELETE FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$deleted  = $this->repository->delete( array( (int) $this->get_logged_entries()[0]['id'] ) );
		$cleared  = $this->repository->clear();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( 0, $deleted );
		$this->assertFalse( $cleared );
		$this->assertCount( 1, $this->get_stored_files() );
	}

	public function test_the_files_are_removed_when_the_entry_is_saved_without_them() {
		global $wpdb;

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'INSERT' ) && false !== strpos( $query, '`attachments`' ) ? 'INSERT INTO smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$this->insert_with_file( 'One' );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( 'One', $this->get_logged_entries()[0]['subject'] );
		$this->assertNull( $this->get_logged_entries()[0]['attachments'] );
		$this->assertSame( array(), $this->get_stored_files() );
	}

	public function test_get_items_does_not_return_the_attachments() {
		$this->insert_with_file( 'One' );

		$this->assertArrayNotHasKey( 'attachments', $this->repository->get_items()[0] );
	}
}
