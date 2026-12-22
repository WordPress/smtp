<?php
/**
 * Trait WordPress\SMTP\Test_Utils\Traits\With_Log_Table
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils\Traits;

use WordPress\SMTP\Log_Repository;

trait With_Log_Table {

	/**
	 * Names of the log tables created by the test.
	 *
	 * @var string[]
	 */
	private $log_tables = array();

	/**
	 * Answers SHOW TABLES with the created log tables, which are temporary and so not listed by MySQL.
	 *
	 * @param string $query Query.
	 * @return string Query.
	 */
	public function list_temporary_log_tables( $query ) {
		if ( 0 !== strpos( $query, 'SHOW TABLES LIKE ' ) || false === strpos( $query, 'smtp' ) ) {
			return $query;
		}

		$names = array();
		foreach ( $this->log_tables as $table ) {
			$names[] = "SELECT '{$table}' AS name";
		}

		return 'SELECT name FROM (' . implode( ' UNION ', $names ) . ') AS log_tables WHERE name LIKE ' . substr( $query, strlen( 'SHOW TABLES LIKE ' ) );
	}

	/**
	 * Creates the log table. The WordPress test suite turns it into a temporary table.
	 *
	 * Another test may have dropped the table, which is not rolled back like the options are. The saved
	 * schema version would then skip the upgrade, so it is removed when the table is missing.
	 */
	protected function create_log_table() {
		global $wpdb;

		$repository = new Log_Repository();
		$suppress   = $wpdb->suppress_errors();
		// SHOW TABLES does not list temporary tables.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$exists = (bool) $wpdb->get_results( 'SHOW COLUMNS FROM ' . $repository->get_table_name() );
		$wpdb->suppress_errors( $suppress );

		if ( ! $exists ) {
			delete_option( Log_Repository::DB_VERSION_OPTION );
			delete_transient( Log_Repository::UPGRADE_LOCK );
		}

		$repository->maybe_upgrade();

		$this->log_tables[] = $repository->get_table_name();
		add_filter( 'query', array( $this, 'list_temporary_log_tables' ) );
	}

	/**
	 * Returns the logged entries, oldest first.
	 */
	protected function get_logged_entries(): array {
		global $wpdb;

		$table = ( new Log_Repository() )->get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A );
	}
}
