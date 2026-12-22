<?php
/**
 * Tests for the Log_Repository class.
 *
 * @package smtp
 */

use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Log_Repository_Tests extends WP_UnitTestCase {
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

	public function set_up() {
		parent::set_up();

		$this->repository = new Log_Repository();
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
		$this->assertSame( 2, $this->repository->count( 'sent' ) );
		$this->assertSame( 1, $this->repository->count( 'failed' ) );
	}

	public function test_count_is_zero_for_an_empty_log() {
		$this->assertSame( 0, $this->repository->count() );
	}

	public function test_get_items_returns_the_newest_first() {
		$this->repository->insert( $this->entry( 'sent', 'First' ) );
		$this->repository->insert( $this->entry( 'sent', 'Second' ) );

		$items = $this->repository->get_items( '', 10, 0 );

		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_filters_by_status() {
		$this->repository->insert( $this->entry( 'sent', 'Ok' ) );
		$this->repository->insert( $this->entry( 'failed', 'Bad' ) );

		$items = $this->repository->get_items( 'failed', 10, 0 );

		$this->assertSame( array( 'Bad' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_paginates() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->repository->insert( $this->entry( 'sent', "Mail {$i}" ) );
		}

		$first_page  = $this->repository->get_items( '', 2, 0 );
		$second_page = $this->repository->get_items( '', 2, 2 );
		$last_page   = $this->repository->get_items( '', 2, 4 );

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

	public function test_insert_keeps_an_entry_that_is_too_long_for_its_column() {
		global $wpdb;

		$entry              = $this->entry( 'sent', 'Newsletter' );
		$entry['recipient'] = str_repeat( 'reader@example.com, ', 3500 );
		$suppress           = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$logged = $this->get_logged_entries();
		$this->assertCount( 1, $logged );
		$this->assertSame( 'Newsletter', $logged[0]['subject'] );
		$this->assertSame( 65535, strlen( $logged[0]['recipient'] ) );
	}

	public function test_insert_keeps_an_entry_with_characters_the_table_can_not_store() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// Like a log table created on a site whose database has no utf8mb4.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} CONVERT TO CHARACTER SET utf8mb3" );
		$this->forget_table_charsets();

		$suppress = $wpdb->suppress_errors();
		$this->repository->insert( $this->entry( 'sent', "Your order \u{1F389} is ready" ) );
		$wpdb->suppress_errors( $suppress );

		$logged = $this->get_logged_entries();
		$this->assertCount( 1, $logged );
		$this->assertSame( 'Your order  is ready', $logged[0]['subject'] );
	}

	private function forget_table_charsets() {
		global $wpdb;

		// wpdb keeps the charset of each column for the whole request.

		foreach ( array( 'col_meta', 'table_charset' ) as $name ) {
			$property = new ReflectionProperty( $wpdb, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $wpdb, array() );
		}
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
}
