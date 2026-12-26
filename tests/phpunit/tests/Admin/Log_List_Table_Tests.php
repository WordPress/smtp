<?php
/**
 * Tests for the Log_List_Table class.
 *
 * @package smtp
 */

use WordPress\SMTP\Settings;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Admin\Log_List_Table;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Log_List_Table_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$this->repository = new Log_Repository();
		$this->create_log_table();
	}

	public function tear_down() {
		unset( $_GET['status'], $_GET['s'], $_GET['orderby'], $_GET['order'], $_REQUEST['paged'] );

		parent::tear_down();
	}

	private function add_entry( string $status = 'sent', string $subject = 'Subject', string $recipient = 'to@example.org', string $error = '' ) {
		$this->repository->insert(
			array(
				'recipient' => $recipient,
				'subject'   => $subject,
				'status'    => $status,
				'error'     => '' !== $error ? $error : ( 'failed' === $status ? 'Boom' : '' ),
				'provider'  => 'smtp',
			)
		);
	}

	private function add_entry_at( string $status, string $subject, string $created_at ) {
		global $wpdb;

		$this->add_entry( $status, $subject );
		$wpdb->update(
			$this->repository->get_table_name(),
			array( 'created_at' => $created_at ),
			array( 'subject' => $subject )
		);
	}

	private function render_table(): string {
		$table = new Log_List_Table( $this->repository, new Provider_Registry() );
		$table->prepare_items();

		ob_start();
		$table->views();
		$table->display();

		return ob_get_clean();
	}

	private function views(): array {
		$method = new ReflectionMethod( Log_List_Table::class, 'get_views' );
		$method->setAccessible( true );

		return $method->invoke( new Log_List_Table( $this->repository, new Provider_Registry() ) );
	}

	private function assert_appears_before( string $first, string $second, string $html ) {
		$this->assertStringContainsString( $first, $html );
		$this->assertStringContainsString( $second, $html );
		$this->assertLessThan( strpos( $html, $second ), strpos( $html, $first ) );
	}

	public function test_columns() {
		$table = new Log_List_Table( $this->repository, new Provider_Registry() );

		$this->assertSame(
			array( 'cb', 'created_at', 'recipient', 'subject', 'status', 'error', 'provider' ),
			array_keys( $table->get_columns() )
		);
	}

	public function test_entries_have_a_checkbox_and_a_delete_row_action() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->add_entry( 'sent', 'Welcome' );
		$id = (int) $this->repository->get_items(
			array(
				'per_page' => 1,
				'offset'   => 0,
			)
		)[0]['id'];

		$html = $this->render_table();

		$this->assertStringContainsString( 'name="email[]" value="' . $id . '"', $html );
		$this->assertStringContainsString( 'action=smtp_delete_log_entry', $html );
		$this->assertStringContainsString( 'entry=' . $id, $html );
		$this->assertStringContainsString( '_wpnonce=', $html );
		$this->assertStringContainsString( '<option value="delete">Delete</option>', $html );
	}

	public function test_clear_log_button_is_shown_only_with_entries() {
		$this->assertStringNotContainsString( 'name="smtp_clear_log"', $this->render_table() );

		$this->add_entry();

		$html = $this->render_table();

		$this->assertStringContainsString( 'name="smtp_clear_log"', $html );
		$this->assertStringContainsString( 'confirm(', $html );
	}

	public function test_empty_log_shows_a_message() {
		$this->assertStringContainsString( 'No emails logged yet.', $this->render_table() );
	}

	public function test_entries_are_listed() {
		$this->add_entry( 'sent', 'Welcome' );
		$this->add_entry( 'failed', 'Reset' );

		$html = $this->render_table();

		$this->assertStringContainsString( 'Welcome', $html );
		$this->assertStringContainsString( 'Reset', $html );
		$this->assertStringContainsString( 'to@example.org', $html );
		$this->assertStringContainsString( 'Boom', $html );
	}

	public function test_values_are_escaped() {
		$this->repository->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => '<script>alert(1)</script>',
				'status'    => 'sent',
				'error'     => '',
				'provider'  => 'smtp',
			)
		);

		$html = $this->render_table();

		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_views_show_the_counts() {
		$this->add_entry( 'sent' );
		$this->add_entry( 'sent' );
		$this->add_entry( 'failed' );

		$html = $this->render_table();

		$this->assertStringContainsString( 'All <span class="count">(3)</span>', $html );
		$this->assertStringContainsString( 'Sent <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'Failed <span class="count">(1)</span>', $html );
	}

	public function test_status_filter_limits_the_entries() {
		$this->add_entry( 'sent', 'Delivered' );
		$this->add_entry( 'failed', 'Rejected' );
		$_GET['status'] = 'failed';

		$html = $this->render_table();

		$this->assertStringContainsString( 'Rejected', $html );
		$this->assertStringNotContainsString( 'Delivered', $html );
		$this->assertStringContainsString( 'class="current" aria-current="page"', $html );
	}

	public function test_unknown_status_filter_is_ignored() {
		$this->add_entry( 'sent', 'Delivered' );
		$_GET['status'] = 'bogus';

		$this->assertStringContainsString( 'Delivered', $this->render_table() );
	}

	public function test_date_and_status_headers_are_sortable() {
		$html = $this->render_table();

		$this->assertMatchesRegularExpression( '/orderby=created_at(?:&amp;|&#038;)order=asc/', $html );
		$this->assertMatchesRegularExpression( '/orderby=status(?:&amp;|&#038;)order=asc/', $html );
	}

	public function test_the_initial_table_describes_date_descending_order() {
		$this->assertStringContainsString( 'Date Descending.', $this->render_table() );
	}

	public function test_sorting_by_status_changes_the_direction_link() {
		$_GET['orderby'] = 'status';
		$_GET['order']   = 'asc';

		$html = $this->render_table();

		$this->assertMatchesRegularExpression( '/orderby=status(?:&amp;|&#038;)order=desc/', $html );
	}

	public function test_a_non_canonical_direction_matches_the_ascending_header_and_caption() {
		$this->add_entry( 'sent', 'Sent' );
		$this->add_entry( 'failed', 'Failed' );
		$_GET['orderby'] = 'status';
		$_GET['order']   = 'DESC';

		$html = $this->render_table();

		$this->assert_appears_before( '>Failed<', '>Sent<', $html );
		$this->assertStringContainsString( 'Status Ascending.', $html );
		$this->assertMatchesRegularExpression( '/orderby=status(?:&amp;|&#038;)order=desc/', $html );
	}

	public function test_a_missing_direction_matches_the_ascending_header_and_caption() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Second', '2026-01-02 10:00:00' );
		$_GET['orderby'] = 'created_at';

		$html = $this->render_table();

		$this->assert_appears_before( '>First<', '>Second<', $html );
		$this->assertStringContainsString( 'Date Ascending.', $html );
		$this->assertMatchesRegularExpression( '/orderby=created_at(?:&amp;|&#038;)order=desc/', $html );
	}

	public function test_entries_are_sorted_by_date() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Second', '2026-01-02 10:00:00' );
		$_GET['orderby'] = 'created_at';
		$_GET['order']   = 'asc';

		$html = $this->render_table();

		$this->assert_appears_before( '>First<', '>Second<', $html );
	}

	public function test_entries_are_sorted_by_status() {
		$this->add_entry_at( 'sent', 'Sent first', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Failed first', '2026-01-02 10:00:00' );
		$this->add_entry_at( 'sent', 'Sent second', '2026-01-03 10:00:00' );
		$this->add_entry_at( 'failed', 'Failed second', '2026-01-04 10:00:00' );
		$_GET['orderby'] = 'status';
		$_GET['order']   = 'asc';

		$html = $this->render_table();

		$this->assert_appears_before( '>Failed second<', '>Failed first<', $html );
		$this->assert_appears_before( '>Failed first<', '>Sent second<', $html );
		$this->assert_appears_before( '>Sent second<', '>Sent first<', $html );
	}

	public function test_sorting_combines_with_the_status_filter() {
		$this->add_entry_at( 'sent', 'Sent first', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Failed', '2026-01-02 10:00:00' );
		$this->add_entry_at( 'sent', 'Sent second', '2026-01-03 10:00:00' );
		$_GET['status']  = 'sent';
		$_GET['orderby'] = 'created_at';
		$_GET['order']   = 'asc';

		$html = $this->render_table();

		$this->assert_appears_before( '>Sent first<', '>Sent second<', $html );
		$this->assertStringNotContainsString( '>Failed<', $html );
	}

	public function test_unknown_sort_values_keep_the_newest_entries_first() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Second', '2026-01-02 10:00:00' );
		$_GET['orderby'] = 'created_at DESC; DROP TABLE smtp_logs';
		$_GET['order']   = 'sideways';

		$html = $this->render_table();

		$this->assert_appears_before( '>Second<', '>First<', $html );
	}

	public function test_a_non_canonical_sort_column_is_ignored() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Second', '2026-01-02 10:00:00' );
		$_GET['orderby'] = 'STATUS';
		$_GET['order']   = 'asc';

		$html = $this->render_table();

		$this->assert_appears_before( '>Second<', '>First<', $html );
	}

	public function test_status_filter_links_keep_the_sort_order() {
		$_GET['orderby'] = 'status';
		$_GET['order']   = 'asc';
		$_GET['status']  = 'sent';

		$views = $this->views();

		$this->assertMatchesRegularExpression( '/orderby=status(?:&amp;|&#038;)order=asc"/', $views['all'] );
		$this->assertMatchesRegularExpression( '/orderby=status(?:&amp;|&#038;)order=asc(?:&amp;|&#038;)status=failed/', $views['failed'] );
	}

	public function test_status_filter_links_have_no_sort_order_by_default() {
		$_GET['orderby'] = 'unknown';
		$_GET['order']   = 'asc';

		foreach ( $this->views() as $view ) {
			$this->assertStringNotContainsString( 'order=', $view );
			$this->assertStringNotContainsString( 'orderby=', $view );
		}
	}

	public function test_a_padded_direction_matches_the_header_and_caption() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Second', '2026-01-02 10:00:00' );
		$_GET['orderby'] = 'created_at';
		$_GET['order']   = ' desc ';

		$html = $this->render_table();

		$this->assert_appears_before( '>First<', '>Second<', $html );
		$this->assertStringContainsString( 'Date Ascending.', $html );
	}

	public function test_a_padded_sort_column_is_ignored() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Second', '2026-01-02 10:00:00' );
		$_GET['orderby'] = ' status ';
		$_GET['order']   = 'asc';

		$html = $this->render_table();

		$this->assert_appears_before( '>Second<', '>First<', $html );
	}

	public function test_sorted_entries_are_paginated() {
		for ( $i = 1; $i <= Log_List_Table::PER_PAGE + 1; $i++ ) {
			$this->add_entry_at( 'sent', "Mail number {$i}", sprintf( '2026-01-%02d 10:00:00', $i ) );
		}
		$_GET['orderby'] = 'created_at';
		$_GET['order']   = 'asc';

		$first_page = $this->render_table();

		$_REQUEST['paged'] = 2;
		$second_page       = $this->render_table();

		$this->assertStringContainsString( 'Mail number 1<', $first_page );
		$this->assertStringNotContainsString( 'Mail number ' . ( Log_List_Table::PER_PAGE + 1 ), $first_page );
		$this->assertStringContainsString( 'Mail number ' . ( Log_List_Table::PER_PAGE + 1 ), $second_page );
	}

	public function test_search_results_are_sorted() {
		$this->add_entry_at( 'sent', 'Summary one', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Invoice', '2026-01-02 10:00:00' );
		$this->add_entry_at( 'sent', 'Summary two', '2026-01-03 10:00:00' );
		$_GET['s']       = 'Summary';
		$_GET['orderby'] = 'created_at';
		$_GET['order']   = 'asc';

		$html = $this->render_table();

		$this->assert_appears_before( '>Summary one<', '>Summary two<', $html );
		$this->assertStringNotContainsString( '>Invoice<', $html );
	}

	public function test_search_limits_the_entries() {
		$this->add_entry( 'sent', 'Weekly summary' );
		$this->add_entry( 'failed', 'Invoice', 'bob@example.net' );
		$_GET['s'] = 'bob@example.net';

		$html = $this->render_table();

		$this->assertStringContainsString( 'Invoice', $html );
		$this->assertStringNotContainsString( 'Weekly summary', $html );
	}

	public function test_search_and_status_filter_work_together() {
		$this->add_entry( 'sent', 'Summary' );
		$this->add_entry( 'failed', 'Summary' );
		$this->add_entry( 'failed', 'Invoice' );
		$_GET['s']      = 'Summary';
		$_GET['status'] = 'failed';

		$this->assertSame( 1, substr_count( $this->render_table(), '>Summary<' ) );
	}

	public function test_search_finds_a_recipient_with_a_display_name() {
		$this->add_entry( 'sent', 'Account details', 'Bob <bob@example.net>' );
		$this->add_entry( 'sent', 'Weekly summary', 'carol@example.org' );
		$_GET['s'] = '<bob@example.net>';

		$html = $this->render_table();

		$this->assertStringContainsString( 'Account details', $html );
		$this->assertStringNotContainsString( 'Weekly summary', $html );
	}

	public function test_search_without_matches_shows_its_own_message() {
		$this->add_entry( 'sent', 'Weekly summary' );
		$_GET['s'] = 'invoice';

		$html = $this->render_table();

		$this->assertStringContainsString( 'No emails match your search.', $html );
		$this->assertStringNotContainsString( 'No emails logged yet.', $html );
	}

	public function test_the_views_keep_the_global_counts_during_a_search() {
		$this->add_entry( 'sent', 'Summary' );
		$this->add_entry( 'sent', 'Invoice' );
		$this->add_entry( 'failed', 'Summary' );
		$_GET['s'] = 'Summary';

		$html = $this->render_table();

		$this->assertStringContainsString( 'All <span class="count">(3)</span>', $html );
		$this->assertStringContainsString( 'Sent <span class="count">(2)</span>', $html );
		$this->assertStringContainsString( 'Failed <span class="count">(1)</span>', $html );
	}

	public function test_search_results_are_paginated() {
		for ( $i = 1; $i <= Log_List_Table::PER_PAGE + 1; $i++ ) {
			$this->add_entry( 'sent', "Summary {$i}" );
		}
		$this->add_entry( 'sent', 'Invoice' );
		$_GET['s'] = 'Summary';

		$first_page = $this->render_table();

		$_REQUEST['paged'] = 2;
		$second_page       = $this->render_table();

		$this->assertStringContainsString( 'Summary ' . ( Log_List_Table::PER_PAGE + 1 ), $first_page );
		$this->assertStringNotContainsString( 'Summary 1<', $first_page );
		$this->assertStringNotContainsString( 'Invoice', $first_page );
		$this->assertStringContainsString( 'Summary 1<', $second_page );
	}

	public function test_entries_are_paginated() {
		for ( $i = 1; $i <= Log_List_Table::PER_PAGE + 1; $i++ ) {
			$this->add_entry( 'sent', "Mail number {$i}" );
		}

		$first_page = $this->render_table();

		$_REQUEST['paged'] = 2;
		$second_page       = $this->render_table();

		$this->assertStringContainsString( 'Mail number ' . ( Log_List_Table::PER_PAGE + 1 ), $first_page );
		$this->assertStringNotContainsString( 'Mail number 1<', $first_page );
		$this->assertStringContainsString( 'Mail number 1<', $second_page );
	}

	public function test_provider_column_shows_labels() {
		foreach ( array( 'smtp', 'default', 'other', 'unknown-provider' ) as $provider ) {
			$this->repository->insert(
				array(
					'recipient' => 'to@example.org',
					'subject'   => 'Subject',
					'status'    => 'sent',
					'error'     => '',
					'provider'  => $provider,
				)
			);
		}

		$html = $this->render_table();

		$this->assertStringContainsString( 'Generic SMTP', $html );
		$this->assertStringContainsString( 'WordPress default', $html );
		$this->assertStringContainsString( 'Another plugin', $html );
		$this->assertStringContainsString( 'unknown-provider', $html );
	}

	private function get_connections(): Connections {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();

		return new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
	}

	private function render_table_with( Connections $connections ): string {
		$table = new Log_List_Table( $this->repository, new Provider_Registry(), $connections );
		$table->prepare_items();

		ob_start();
		$table->display();

		return ob_get_clean();
	}

	public function test_the_connection_column_is_hidden_without_other_connections() {
		$table = new Log_List_Table( $this->repository, new Provider_Registry(), $this->get_connections() );

		$this->assertArrayNotHasKey( 'connection', $table->get_columns() );
	}

	public function test_the_connection_column_is_shown_with_other_connections() {
		$connections = $this->get_connections();
		$connections->save( 'sponsors', 'Sponsors', array( 'host' => 'smtp.example.com' ) );
		$table = new Log_List_Table( $this->repository, new Provider_Registry(), $connections );

		$this->assertSame(
			array( 'cb', 'created_at', 'recipient', 'subject', 'status', 'error', 'provider', 'connection' ),
			array_keys( $table->get_columns() )
		);
	}

	public function test_entries_show_the_connection_that_sent_them() {
		$connections = $this->get_connections();
		$connections->save( 'sponsors', 'Sponsors team', array( 'host' => 'smtp.example.com' ) );
		$base = array(
			'recipient' => 'to@example.org',
			'subject'   => 'Subject',
			'status'    => 'sent',
			'error'     => '',
		);
		$this->repository->insert(
			array_merge(
				$base,
				array(
					'provider'      => 'smtp',
					'connection_id' => 'sponsors',
				)
			)
		);
		$this->repository->insert( array_merge( $base, array( 'provider' => 'smtp' ) ) );
		$this->repository->insert( array_merge( $base, array( 'provider' => 'other' ) ) );
		$this->repository->insert(
			array_merge(
				$base,
				array(
					'provider'      => 'smtp',
					'connection_id' => 'removed',
				)
			)
		);

		$html = $this->render_table_with( $connections );

		$this->assertStringContainsString( '>Sponsors team<', $html );
		$this->assertStringContainsString( '>Default<', $html );
		$this->assertStringContainsString( '>removed<', $html );
		$this->assertStringContainsString( '>—<', $html );
	}

	public function test_paused_entries_have_their_own_status_and_filter() {
		$this->add_entry( 'sent', 'Delivered' );
		$this->repository->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => 'Held back',
				'status'    => 'paused',
				'error'     => '',
				'provider'  => '',
			)
		);

		$html = $this->render_table();

		$this->assertStringContainsString( 'Not sent (paused)', $html );
		$this->assertStringContainsString( 'Paused <span class="count">(1)</span>', $html );
		$this->assertStringContainsString( 'Failed <span class="count">(0)</span>', $html );
		$this->assertMatchesRegularExpression( '/data-colname="Provider">—</', $html );

		$_GET['status'] = 'paused';
		$html           = $this->render_table();

		$this->assertStringContainsString( 'Held back', $html );
		$this->assertStringNotContainsString( 'Delivered', $html );
	}
}
