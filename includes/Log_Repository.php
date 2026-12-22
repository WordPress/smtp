<?php
/**
 * Class WordPress\SMTP\Log_Repository
 *
 * @package smtp
 */

namespace WordPress\SMTP;

// The email log lives in its own table, so direct queries are expected here. The table name is
// built from the trusted `$wpdb->prefix` and every dynamic value goes through `$wpdb->prepare()`.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Stores and queries the email log.
 *
 * @since 1.2.0
 */
class Log_Repository {

	/**
	 * Number of sites the network log reads.
	 *
	 * @since 1.4.0
	 */
	const NETWORK_SITE_LIMIT = 100;

	/**
	 * Current version of the log table schema.
	 *
	 * @since 1.2.0
	 */
	const DB_VERSION = '2';

	/**
	 * Name of the option that stores the installed schema version.
	 *
	 * @since 1.2.0
	 */
	const DB_VERSION_OPTION = 'smtp_db_version';

	/**
	 * Name of the transient that stops several requests from creating the table at once, and
	 * delays the next attempt after a failure.
	 *
	 * @since 1.3.0
	 */
	const UPGRADE_LOCK = 'smtp_db_upgrade_lock';

	/**
	 * Number of entries deleted per query by the purge.
	 *
	 * @since 1.3.0
	 */
	const PURGE_BATCH_SIZE = 1000;

	/**
	 * Returns the full table name.
	 *
	 * @since 1.2.0
	 *
	 * @return string Table name.
	 */
	public function get_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'smtp_logs';
	}

	/**
	 * Creates or updates the table when the stored schema version is outdated.
	 *
	 * @since 1.2.0
	 */
	public function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}

		// Right after an update many requests arrive at once, and only one of them needs to run dbDelta.
		if ( get_transient( self::UPGRADE_LOCK ) ) {
			return;
		}
		set_transient( self::UPGRADE_LOCK, '1', MINUTE_IN_SECONDS );

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->get_table_name();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				recipient text NOT NULL,
				subject text NOT NULL,
				status varchar(10) NOT NULL,
				error text NOT NULL,
				provider varchar(50) NOT NULL,
				connection_id varchar(50) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY status (status),
				KEY created_at (created_at)
			) {$charset};"
		);

		// Without the table (for example when the database user cannot create tables), the version is
		// not saved, so the table is created later. The lock keeps that to one attempt an hour instead
		// of one per request.
		if ( ! $this->table_exists() ) {
			set_transient( self::UPGRADE_LOCK, '1', HOUR_IN_SECONDS );

			return;
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		delete_transient( self::UPGRADE_LOCK );
	}

	/**
	 * Inserts a log entry.
	 *
	 * @since 1.2.0
	 *
	 * @param array $entry Entry with `recipient`, `subject`, `status`, `error`, `provider` and, optionally, `connection_id`.
	 */
	public function insert( array $entry ) {
		// Email sent before init, for example on plugins_loaded, arrives before the table is created.
		// Once the table exists this only reads an autoloaded option.
		$this->maybe_upgrade();

		$row = array(
			'created_at'    => current_time( 'mysql', true ),
			'recipient'     => $entry['recipient'],
			'subject'       => $entry['subject'],
			'status'        => $entry['status'],
			'error'         => $entry['error'],
			'provider'      => $entry['provider'],
			'connection_id' => $entry['connection_id'] ?? '',
		);

		if ( false !== $this->insert_row( $row ) ) {
			return;
		}

		if ( $this->table_exists() ) {
			// The table can still have the version 1 schema while another request upgrades it, and
			// it has no `connection_id` column yet. The entry is kept without it instead of lost.
			unset( $row['connection_id'] );
			$this->insert_row( $row );

			return;
		}

		// The table was removed after it was created, so it is created again, once.
		delete_option( self::DB_VERSION_OPTION );
		$this->maybe_upgrade();

		if ( $this->table_exists() ) {
			$this->insert_row( $row );
		}
	}

	/**
	 * Inserts a row of the log table.
	 *
	 * @since 1.3.0
	 *
	 * @param array $row Column values, all strings.
	 * @return int|false Number of rows inserted, or false on error.
	 */
	private function insert_row( array $row ) {
		global $wpdb;

		return $wpdb->insert( $this->get_table_name(), $row, array_fill( 0, count( $row ), '%s' ) );
	}

	/**
	 * Returns whether the log table exists.
	 *
	 * Uses SHOW COLUMNS instead of SHOW TABLES, which does not list temporary tables.
	 *
	 * @since 1.3.0
	 *
	 * @return bool Whether the table exists.
	 */
	private function table_exists(): bool {
		global $wpdb;

		$table    = $this->get_table_name();
		$suppress = $wpdb->suppress_errors( true );
		$columns  = $wpdb->get_results( "SHOW COLUMNS FROM {$table}" );
		$wpdb->suppress_errors( $suppress );

		return ! empty( $columns );
	}

	/**
	 * Returns a page of log entries, newest first.
	 *
	 * @since 1.2.0
	 *
	 * @param string $status   Status to filter by, or an empty string for all.
	 * @param int    $per_page Entries per page.
	 * @param int    $offset   Offset.
	 * @return array[] Entries.
	 */
	public function get_items( string $status, int $per_page, int $offset ): array {
		global $wpdb;

		$table = $this->get_table_name();

		if ( '' !== $status ) {
			$query = $wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d",
				$status,
				$per_page,
				$offset
			);
		} else {
			$query = $wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d",
				$per_page,
				$offset
			);
		}

		$items = $wpdb->get_results( $query, ARRAY_A );

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Counts log entries.
	 *
	 * @since 1.2.0
	 *
	 * @param string $status Status to filter by, or an empty string for all.
	 * @return int Number of entries.
	 */
	public function count( string $status = '' ): int {
		global $wpdb;

		$table = $this->get_table_name();

		if ( '' !== $status ) {
			$query = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status );
		} else {
			$query = "SELECT COUNT(*) FROM {$table}";
		}

		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Returns the log tables of the sites of the network that have one.
	 *
	 * Only active sites of the current network are read, up to NETWORK_SITE_LIMIT.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Table names keyed by site ID.
	 */
	public function get_network_tables(): array {
		global $wpdb;

		/**
		 * Site IDs, because of the `ids` fields argument.
		 *
		 * @var int[] $ids
		 */
		$ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => self::NETWORK_SITE_LIMIT,
			) + $this->get_network_site_args()
		);

		// One query for every site. The names are compared in lower case, as some servers store them that way.
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( 'smtp_logs' ) ) );
		$found = array_flip( array_map( 'strtolower', $found ) );

		$tables = array();
		foreach ( $ids as $id ) {
			$table = $wpdb->get_blog_prefix( $id ) . 'smtp_logs';

			if ( isset( $found[ strtolower( $table ) ] ) ) {
				$tables[ (int) $id ] = $table;
			}
		}

		return $tables;
	}

	/**
	 * Counts the active sites of the current network, including the ones beyond NETWORK_SITE_LIMIT.
	 *
	 * @since 1.4.0
	 *
	 * @return int Number of sites.
	 */
	public function count_network_sites(): int {
		return (int) get_sites( array( 'count' => true ) + $this->get_network_site_args() );
	}

	/**
	 * Returns the query arguments that select the sites of the network log.
	 *
	 * @since 1.4.0
	 *
	 * @return array Arguments for get_sites().
	 */
	private function get_network_site_args(): array {
		return array(
			'network_id' => get_current_network_id(),
			'archived'   => 0,
			'deleted'    => 0,
			'spam'       => 0,
		);
	}

	/**
	 * Returns a page of log entries of several sites, newest first.
	 *
	 * Each site returns only its newest `$offset + $per_page` entries, so its `created_at` index
	 * is used and the result that is sorted again stays small. It grows with the page number: page 50
	 * of 100 sites sorts 100,000 rows.
	 *
	 * @since 1.4.0
	 *
	 * @param string[] $tables   Table names keyed by site ID, from get_network_tables().
	 * @param string   $status   Status to filter by, or an empty string for all.
	 * @param int      $per_page Entries per page.
	 * @param int      $offset   Offset.
	 * @return array[] Entries, each with a `blog_id`.
	 */
	public function get_network_items( array $tables, string $status, int $per_page, int $offset ): array {
		global $wpdb;

		if ( array() === $tables ) {
			return array();
		}

		$limit   = absint( $per_page ) + absint( $offset );
		$selects = array();
		foreach ( $tables as $site_id => $table ) {
			// The text columns are converted, because tables of different sites can use different
			// collations and MySQL refuses to combine those in one result.
			$select = $wpdb->prepare( "SELECT %d AS blog_id, id, created_at, CONVERT( recipient USING utf8mb4 ) AS recipient, CONVERT( subject USING utf8mb4 ) AS subject, CONVERT( status USING utf8mb4 ) AS status, CONVERT( error USING utf8mb4 ) AS error, CONVERT( provider USING utf8mb4 ) AS provider FROM {$table}", $site_id );

			if ( '' !== $status ) {
				$select .= $wpdb->prepare( ' WHERE status = %s', $status );
			}

			// The version 1 table has no `connection_id` column, so it is not selected.
			$selects[] = '(' . $select . ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ')';
		}

		$query = 'SELECT * FROM (' . implode( ' UNION ALL ', $selects ) . ') AS network_logs ORDER BY created_at DESC, blog_id DESC, id DESC LIMIT ' . absint( $per_page ) . ' OFFSET ' . absint( $offset );
		$items = $wpdb->get_results( $query, ARRAY_A );

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Counts the log entries of several sites.
	 *
	 * Each site returns one row with its own count, and those are added.
	 *
	 * @since 1.4.0
	 *
	 * @param string[] $tables Table names keyed by site ID, from get_network_tables().
	 * @param string   $status Status to filter by, or an empty string for all.
	 * @return int Number of entries.
	 */
	public function count_network( array $tables, string $status = '' ): int {
		global $wpdb;

		if ( array() === $tables ) {
			return 0;
		}

		$selects = array();
		foreach ( $tables as $table ) {
			$select = "SELECT COUNT(*) AS total FROM {$table}";

			if ( '' !== $status ) {
				$select .= $wpdb->prepare( ' WHERE status = %s', $status );
			}

			$selects[] = $select;
		}

		return (int) $wpdb->get_var( 'SELECT SUM(total) FROM (' . implode( ' UNION ALL ', $selects ) . ') AS network_counts' );
	}

	/**
	 * Counts the failed emails logged after a date.
	 *
	 * @since 1.2.0
	 *
	 * @param string $since GMT date in MySQL format.
	 * @return int Number of failed emails.
	 */
	public function count_failed_since( string $since ): int {
		global $wpdb;

		$table = $this->get_table_name();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed' AND created_at > %s", $since ) );
	}

	/**
	 * Returns the entries sent to an email address, oldest first.
	 *
	 * @since 1.2.0
	 *
	 * @param string $email  Email address.
	 * @param int    $limit  Maximum number of entries.
	 * @param int    $offset Offset.
	 * @return array[] Entries.
	 */
	public function get_items_by_recipient( string $email, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$table  = $this->get_table_name();
		$args   = $this->get_recipient_patterns( $email );
		$args[] = $limit;
		$args[] = $offset;

		$items = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per value of get_recipient_patterns(), plus limit and offset.
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE (recipient = %s OR recipient LIKE %s OR recipient LIKE %s OR recipient LIKE %s OR recipient LIKE %s OR recipient LIKE %s OR recipient LIKE %s) ORDER BY id ASC LIMIT %d OFFSET %d",
				$args
			),
			ARRAY_A
		);

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Deletes entries by ID.
	 *
	 * @since 1.2.0
	 *
	 * @param int[] $ids Entry IDs.
	 * @return int Number of deleted entries.
	 */
	public function delete( array $ids ): int {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( array() === $ids ) {
			return 0;
		}

		$table        = $this->get_table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d placeholder per ID.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) );
	}

	/**
	 * Returns the provider of the newest entry.
	 *
	 * @since 1.2.0
	 *
	 * @return string Provider, or an empty string when the log is empty.
	 */
	public function get_latest_provider(): string {
		global $wpdb;

		$table = $this->get_table_name();

		return (string) $wpdb->get_var( "SELECT provider FROM {$table} ORDER BY id DESC LIMIT 1" );
	}

	/**
	 * Deletes entries older than the given number of days.
	 *
	 * Entries are deleted in batches: on a large log one query could lock the table for a long time,
	 * or time out and delete nothing. Each batch is kept even if a later one fails.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Deletes in batches and returns the number of deleted entries.
	 *
	 * @param int $days Number of days to keep.
	 * @return int|false Number of deleted entries, or false when a query failed.
	 */
	public function purge( int $days ) {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		return $this->delete_in_batches( $wpdb->prepare( 'created_at < %s', $cutoff ), 'created_at, id' );
	}

	/**
	 * Deletes every entry.
	 *
	 * Uses the same batches as the purge, instead of a `TRUNCATE` or one unbounded `DELETE`.
	 *
	 * @since 1.3.0
	 *
	 * @return int|false Number of deleted entries, or false when a query failed.
	 */
	public function clear() {
		return $this->delete_in_batches( '1=1', 'id' );
	}

	/**
	 * Deletes the entries that match a condition, one batch at a time.
	 *
	 * @since 1.3.0
	 *
	 * @param string $where Prepared SQL condition.
	 * @param string $order Columns to order by. A fixed order keeps the batches safe under statement based replication.
	 * @return int|false Number of deleted entries, or false when a query failed.
	 */
	private function delete_in_batches( string $where, string $order ) {
		global $wpdb;

		$table   = $this->get_table_name();
		$deleted = 0;

		do {
			// The condition is prepared by the caller and the order is a fixed string.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT %d", self::PURGE_BATCH_SIZE ) );

			if ( false === $count ) {
				return false;
			}

			$deleted += $count;
		} while ( self::PURGE_BATCH_SIZE === $count );

		return $deleted;
	}

	/**
	 * Returns the values that match an address in the recipient column.
	 *
	 * The column holds a comma separated list where each recipient is either `email` or
	 * `Name <email>`. The address must match a whole entry, so `bob@example.com` does not
	 * match `jbob@example.com`.
	 *
	 * @since 1.2.0
	 *
	 * @param string $email Email address.
	 * @return string[] The exact address, followed by six `LIKE` patterns.
	 */
	private function get_recipient_patterns( string $email ): array {
		global $wpdb;

		$like = $wpdb->esc_like( $email );

		return array(
			$email,
			'%<' . $like . '>%',
			$like . ',%',
			'%,' . $like,
			'%, ' . $like,
			'%,' . $like . ',%',
			'%, ' . $like . ',%',
		);
	}
}
