<?php
/**
 * Tests for the Log_Actions class.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Failure_Notice;
use WordPress\SMTP\Admin\Log_Actions;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Log_Actions_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * @var Log_Actions
	 */
	private $actions;

	public function set_up() {
		parent::set_up();

		$this->create_log_table();

		$this->repository = new Log_Repository();
		$this->actions    = new Log_Actions( $this->repository );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	private function log( string $status = 'sent', string $subject = 'Subject' ): int {
		$this->repository->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => $subject,
				'status'    => $status,
				'error'     => 'failed' === $status ? 'Boom' : '',
				'provider'  => 'smtp',
			)
		);

		return (int) $this->repository->get_items( array( 'per_page' => 1 ) )[0]['id'];
	}

	private function subjects(): array {
		return wp_list_pluck( $this->repository->get_items( array( 'per_page' => 50 ) ), 'subject' );
	}

	/**
	 * Runs the handler and returns the redirect location, or an empty string when it did nothing.
	 */
	private function run_handler(): string {
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( $location );
			}
		);

		try {
			$this->actions->handle();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		return '';
	}

	private function request_row_delete( int $id, ?string $nonce = null ) {
		$_GET['action']       = Log_Actions::DELETE_ACTION;
		$_GET['entry']        = $id;
		$_REQUEST['_wpnonce'] = $nonce ?? wp_create_nonce( Log_Actions::DELETE_ACTION . '_' . $id );
	}

	public function test_delete_keeps_the_filter_and_sort_order() {
		$id = $this->log();

		$_GET['status']  = 'sent';
		$_GET['orderby'] = 'status';
		$_GET['order']   = 'desc';

		// wp_nonce_url() returns the URL with escaped ampersands.
		$this->assertStringContainsString( 'status=sent&orderby=status&order=desc', wp_specialchars_decode( Log_Actions::get_delete_url( $id ) ) );

		$this->request_row_delete( $id );
		$location = $this->run_handler();

		$this->assertStringContainsString( 'status=sent&orderby=status&order=desc', $location );
		$this->assertStringContainsString( Log_Actions::RESULT_ARG . '=1', $location );
	}

	public function test_log_url_keeps_the_search_with_the_filter_and_sort_order() {
		$_GET['status']  = 'failed';
		$_GET['s']       = 'Bob <bob@example.net>';
		$_GET['orderby'] = 'created_at';
		$_GET['order']   = 'asc';

		parse_str( (string) wp_parse_url( Log_Actions::get_log_url(), PHP_URL_QUERY ), $query );

		$this->assertSame( 'failed', $query['status'] );
		$this->assertSame( 'Bob <bob@example.net>', $query['s'] );
		$this->assertSame( 'created_at', $query['orderby'] );
		$this->assertSame( 'asc', $query['order'] );
	}

	public function test_log_url_drops_unknown_view_values() {
		$_GET['status']  = 'queued';
		$_GET['orderby'] = array( 'status' );
		$_GET['order']   = 'sideways';

		$url = Log_Actions::get_log_url();

		$this->assertStringNotContainsString( 'status=', $url );
		$this->assertStringNotContainsString( 'order', $url );
	}

	private function request_bulk_delete( array $ids, ?string $nonce = null ) {
		$_POST['action']      = 'delete';
		$_POST['email']       = $ids;
		$_REQUEST['_wpnonce'] = $nonce ?? wp_create_nonce( 'bulk-emails' );
	}

	private function request_clear( ?string $nonce = null ) {
		$_POST[ Log_Actions::CLEAR_ACTION ] = 'Clear log';
		$_REQUEST['_wpnonce']               = $nonce ?? wp_create_nonce( 'bulk-emails' );
	}

	public function test_add_hooks_registers_the_handler_on_the_smtp_screen() {
		$this->actions->add_hooks();

		$this->assertSame( 10, has_action( 'load-tools_page_smtp', array( $this->actions, 'handle' ) ) );
	}

	public function test_a_request_without_a_delete_action_does_nothing() {
		$this->log();

		$this->assertSame( '', $this->run_handler() );
		$this->assertCount( 1, $this->subjects() );
	}

	public function test_the_delete_redirect_keeps_the_search_and_the_status() {
		$id             = $this->log( 'sent', 'Weekly summary' );
		$_GET['s']      = 'Bob <bob@example.net> 100%';
		$_GET['status'] = 'sent';

		$query = array();
		wp_parse_str( (string) wp_parse_url( html_entity_decode( Log_Actions::get_delete_url( $id ) ), PHP_URL_QUERY ), $query );

		$this->assertSame( 'Bob <bob@example.net> 100%', $query['s'] );
		$this->assertSame( 'sent', $query['status'] );

		$_GET['action']       = Log_Actions::DELETE_ACTION;
		$_GET['entry']        = (string) $id;
		$_REQUEST['_wpnonce'] = wp_create_nonce( Log_Actions::DELETE_ACTION . '_' . $id );

		$query = array();
		wp_parse_str( (string) wp_parse_url( $this->run_handler(), PHP_URL_QUERY ), $query );

		$this->assertSame( 'Bob <bob@example.net> 100%', $query['s'] );
		$this->assertSame( 'sent', $query['status'] );
		$this->assertSame( '1', $query[ Log_Actions::RESULT_ARG ] );
	}

	public function test_row_action_deletes_one_entry() {
		$keep = $this->log( 'sent', 'Keep' );
		$drop = $this->log( 'sent', 'Drop' );

		$this->request_row_delete( $drop );
		$location = $this->run_handler();

		$this->assertSame( array( 'Keep' ), $this->subjects() );
		$this->assertStringContainsString( 'tab=log', $location );
		$this->assertStringContainsString( Log_Actions::RESULT_ARG . '=1', $location );
		$this->assertGreaterThan( 0, $keep );
	}

	public function test_row_action_rejects_a_nonce_made_for_another_entry() {
		$first  = $this->log( 'sent', 'First' );
		$second = $this->log( 'sent', 'Second' );

		$this->request_row_delete( $second, wp_create_nonce( Log_Actions::DELETE_ACTION . '_' . $first ) );

		$this->expectException( WPDieException::class );
		try {
			$this->run_handler();
		} finally {
			$this->assertCount( 2, $this->subjects() );
		}
	}

	public function test_row_action_rejects_a_missing_nonce() {
		$id = $this->log();
		$this->request_row_delete( $id, '' );

		$this->expectException( WPDieException::class );
		try {
			$this->run_handler();
		} finally {
			$this->assertCount( 1, $this->subjects() );
		}
	}

	public function test_bulk_action_deletes_the_selected_entries() {
		$this->log( 'sent', 'Keep' );
		$one = $this->log( 'sent', 'One' );
		$two = $this->log( 'failed', 'Two' );

		$this->request_bulk_delete( array( (string) $one, (string) $two ) );
		$location = $this->run_handler();

		$this->assertSame( array( 'Keep' ), $this->subjects() );
		$this->assertStringContainsString( Log_Actions::RESULT_ARG . '=2', $location );
	}

	public function test_bulk_action_from_the_bottom_selector_works() {
		$id = $this->log();

		$this->request_bulk_delete( array( (string) $id ) );
		$_POST['action']  = '-1';
		$_POST['action2'] = 'delete';
		$this->run_handler();

		$this->assertSame( array(), $this->subjects() );
	}

	public function test_bulk_action_ignores_values_that_are_not_ids() {
		$this->log( 'sent', 'Keep' );

		$this->request_bulk_delete( array( 'abc', '0', '-5' ) );
		$location = $this->run_handler();

		$this->assertSame( array( 'Keep' ), $this->subjects() );
		$this->assertStringContainsString( Log_Actions::RESULT_ARG . '=', $location );
	}

	public function test_bulk_action_rejects_a_bad_nonce() {
		$id = $this->log();
		$this->request_bulk_delete( array( (string) $id ), 'bad' );

		$this->expectException( WPDieException::class );
		try {
			$this->run_handler();
		} finally {
			$this->assertCount( 1, $this->subjects() );
		}
	}

	public function test_clear_log_deletes_everything() {
		$this->log( 'sent', 'One' );
		$this->log( 'failed', 'Two' );

		$this->request_clear();
		$location = $this->run_handler();

		$this->assertSame( array(), $this->subjects() );
		$this->assertStringContainsString( Log_Actions::RESULT_ARG . '=cleared', $location );
	}

	public function test_clear_log_rejects_a_bad_nonce() {
		$this->log();
		$this->request_clear( 'bad' );

		$this->expectException( WPDieException::class );
		try {
			$this->run_handler();
		} finally {
			$this->assertCount( 1, $this->subjects() );
		}
	}

	public function test_users_without_manage_options_delete_nothing() {
		$id = $this->log();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->request_row_delete( $id );
		$_POST[ Log_Actions::CLEAR_ACTION ] = 'Clear log';

		$this->expectException( WPDieException::class );
		try {
			$this->run_handler();
		} finally {
			$this->assertCount( 1, $this->subjects() );
		}
	}

	public function test_clearing_the_log_removes_the_failure_notice() {
		$this->log( 'failed' );
		$notice = new Failure_Notice( $this->repository );
		$user   = get_current_user_id();

		$this->assertSame( 1, $notice->count_failures( $user ) );

		$this->request_clear();
		$this->run_handler();

		$this->assertSame( 0, $notice->count_failures( $user ) );
	}

	public function test_notice_reports_the_number_of_deleted_entries() {
		$_GET[ Log_Actions::RESULT_ARG ] = '3';
		$this->assertSame(
			array(
				'type'    => 'success',
				'message' => '3 log entries deleted.',
			),
			Log_Actions::get_notice()
		);

		$_GET[ Log_Actions::RESULT_ARG ] = '1';
		$this->assertSame( '1 log entry deleted.', Log_Actions::get_notice()['message'] );
	}

	public function test_notice_reports_a_cleared_log_and_errors() {
		$_GET[ Log_Actions::RESULT_ARG ] = 'cleared';
		$this->assertSame( 'Email log cleared.', Log_Actions::get_notice()['message'] );

		$_GET[ Log_Actions::RESULT_ARG ] = 'error';
		$this->assertSame( 'error', Log_Actions::get_notice()['type'] );
	}

	public function test_no_notice_without_a_result() {
		$this->assertSame( array(), Log_Actions::get_notice() );
	}

	public function test_a_log_reader_still_deletes_nothing() {
		add_filter(
			'smtp_log_capability',
			static function () {
				return 'edit_posts';
			}
		);
		$id = $this->log();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->request_row_delete( $id );

		$this->expectException( WPDieException::class );
		try {
			$this->run_handler();
		} finally {
			$this->assertCount( 1, $this->subjects() );
		}
	}
}
