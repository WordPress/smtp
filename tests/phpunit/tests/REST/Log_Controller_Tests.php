<?php
/**
 * Tests for the Log_Controller class.
 *
 * @package smtp
 */

use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\REST\Log_Controller;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Log_Controller_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * @var Connections
	 */
	private $connections;

	/**
	 * @var Log_Controller
	 */
	private $controller;

	public function set_up() {
		parent::set_up();

		$this->repository  = new Log_Repository();
		$this->registry    = new Provider_Registry();
		$credentials       = new Credentials();
		$this->connections = new Connections( $this->registry, $credentials, new Settings( $this->registry, $credentials ) );
		$this->controller  = new Log_Controller( $this->repository, $this->registry, $this->connections );

		// Routes may only be registered on rest_api_init, which does not run again after boot.
		$this->controller->add_hooks();
		do_action( 'rest_api_init' );

		$this->create_log_table();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function insert( string $subject, string $status = 'sent', string $provider = 'smtp', string $connection_id = '' ) {
		$this->repository->insert(
			array(
				'recipient'     => 'to@example.org',
				'subject'       => $subject,
				'status'        => $status,
				'error'         => 'failed' === $status ? 'Boom' : '',
				'provider'      => $provider,
				'connection_id' => $connection_id,
			)
		);
	}

	private function request( array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/smtp/v1/logs' );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request );
	}

	private function delete_request( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'DELETE', '/smtp/v1/logs' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );

		return rest_do_request( $request );
	}

	private function get_ids(): array {
		return wp_list_pluck( $this->request( array( 'per_page' => 100 ) )->get_data()['items'], 'id' );
	}

	public function test_add_hooks_registers_the_route_on_rest_init() {
		$this->controller->add_hooks();

		$this->assertSame( 10, has_action( 'rest_api_init', array( $this->controller, 'register_routes' ) ) );
	}

	public function test_the_route_is_registered() {
		$this->assertArrayHasKey( '/smtp/v1/logs', rest_get_server()->get_routes() );
	}

	public function test_reading_the_log_requires_a_user() {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->request()->get_status() );
	}

	public function test_reading_the_log_requires_manage_options() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->request()->get_status() );
	}

	public function test_deleting_entries_requires_a_user() {
		$this->insert( 'Kept' );
		$ids = $this->get_ids();
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->delete_request( array( 'ids' => $ids ) )->get_status() );
		$this->assertSame( 1, $this->repository->count() );
	}

	public function test_deleting_entries_requires_manage_options() {
		$this->insert( 'Kept' );
		$ids = $this->get_ids();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->delete_request( array( 'ids' => $ids ) )->get_status() );
		$this->assertSame( 1, $this->repository->count() );
	}

	public function test_delete_items_deletes_one_entry() {
		$this->insert( 'First' );
		$this->insert( 'Second' );

		$response = $this->delete_request( array( 'ids' => array( $this->get_ids()[0] ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'deleted' => 1 ), $response->get_data() );
		$this->assertSame( array( 'First' ), wp_list_pluck( $this->request()->get_data()['items'], 'subject' ) );
	}

	public function test_delete_items_deletes_a_page_and_updates_the_counts() {
		$this->insert( 'Oldest', 'failed' );
		for ( $i = 1; $i <= Log_Controller::PER_PAGE; $i++ ) {
			$this->insert( "Mail {$i}" );
		}

		$page = $this->request()->get_data();
		$this->assertSame( 2, $page['total_pages'] );

		$response = $this->delete_request( array( 'ids' => wp_list_pluck( $page['items'], 'id' ) ) );
		$this->assertSame( array( 'deleted' => Log_Controller::PER_PAGE ), $response->get_data() );

		$data = $this->request()->get_data();
		$this->assertSame( array( 'Oldest' ), wp_list_pluck( $data['items'], 'subject' ) );
		$this->assertSame( 1, $data['total_pages'] );
		$this->assertSame(
			array(
				'all'    => 1,
				'sent'   => 0,
				'failed' => 1,
			),
			$data['counts']
		);
	}

	public function test_delete_items_ignores_ids_that_no_longer_exist() {
		$this->insert( 'Only' );
		$id = $this->get_ids()[0];

		$response = $this->delete_request( array( 'ids' => array( $id, $id + 1000 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'deleted' => 1 ), $response->get_data() );
	}

	/**
	 * @dataProvider data_invalid_ids
	 */
	public function test_delete_items_rejects_invalid_ids( array $params ) {
		$this->insert( 'Kept' );

		$this->assertSame( 400, $this->delete_request( $params )->get_status() );
		$this->assertSame( 1, $this->repository->count() );
	}

	public function data_invalid_ids(): array {
		return array(
			'missing'  => array( array() ),
			'empty'    => array( array( 'ids' => array() ) ),
			'text'     => array( array( 'ids' => array( 'all' ) ) ),
			'zero'     => array( array( 'ids' => array( 0 ) ) ),
			'negative' => array( array( 'ids' => array( -1 ) ) ),
			'too many' => array( array( 'ids' => range( 1, Log_Controller::MAX_PER_PAGE + 1 ) ) ),
		);
	}

	public function test_delete_items_reports_a_failed_query() {
		global $wpdb;

		$this->insert( 'Kept' );
		$ids = $this->get_ids();

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'DELETE' ) ? 'DELETE FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$response = $this->delete_request( array( 'ids' => $ids ) );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'smtp_logs_not_deleted', $response->get_data()['code'] );
	}

	public function test_get_items_returns_the_entries_newest_first() {
		$this->insert( 'First' );
		$this->insert( 'Second' );

		$data = $this->request()->get_data();

		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $data['items'], 'subject' ) );
		$this->assertSame( 2, $data['total'] );
		$this->assertSame( 1, $data['total_pages'] );
		$this->assertSame(
			array(
				'all'    => 2,
				'sent'   => 2,
				'failed' => 0,
			),
			$data['counts']
		);
	}

	public function test_get_items_is_empty_for_an_empty_log() {
		$data = $this->request()->get_data();

		$this->assertSame( array(), $data['items'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( 0, $data['total_pages'] );
	}

	public function test_get_items_paginates() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->insert( "Mail {$i}" );
		}

		$first = $this->request( array( 'per_page' => 2 ) );
		$data  = $first->get_data();

		$this->assertSame( array( 'Mail 5', 'Mail 4' ), wp_list_pluck( $data['items'], 'subject' ) );
		$this->assertSame( 5, $data['total'] );
		$this->assertSame( 3, $data['total_pages'] );

		$second = $this->request(
			array(
				'per_page' => 2,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( array( 'Mail 3', 'Mail 2' ), wp_list_pluck( $second['items'], 'subject' ) );
	}

	public function test_get_items_filters_by_status() {
		$this->insert( 'Ok' );
		$this->insert( 'Bad', 'failed' );

		$data = $this->request( array( 'status' => 'failed' ) )->get_data();

		$this->assertSame( array( 'Bad' ), wp_list_pluck( $data['items'], 'subject' ) );
		$this->assertSame( 1, $data['total'] );
		// The status tabs still report the counts of all statuses.
		$this->assertSame(
			array(
				'all'    => 2,
				'sent'   => 1,
				'failed' => 1,
			),
			$data['counts']
		);
	}

	public function test_get_items_searches_and_counts_the_matches() {
		$this->insert( 'Invoice' );
		$this->insert( 'Invoice copy', 'failed' );
		$this->insert( 'Welcome' );

		$data = $this->request(
			array(
				'status' => 'failed',
				'search' => ' invoice ',
			)
		)->get_data();

		$this->assertSame( array( 'Invoice copy' ), wp_list_pluck( $data['items'], 'subject' ) );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame(
			array(
				'all'    => 2,
				'sent'   => 1,
				'failed' => 1,
			),
			$data['counts']
		);
	}

	public function test_get_items_keeps_a_bracketed_address_in_the_search() {
		$this->insert( 'Hello' );

		$this->assertSame( 0, $this->request( array( 'search' => 'Bob <to@example.org>' ) )->get_data()['total'] );
		$this->assertSame( 1, $this->request( array( 'search' => 'to@example.org' ) )->get_data()['total'] );
	}

	public function test_get_items_sorts_by_status_and_date() {
		$this->insert( 'First' );
		$this->insert( 'Bad', 'failed' );
		$this->insert( 'Last' );

		$subjects = function ( array $params ) {
			return wp_list_pluck( $this->request( $params )->get_data()['items'], 'subject' );
		};

		$this->assertSame(
			array( 'First', 'Bad', 'Last' ),
			$subjects(
				array(
					'orderby' => 'created_at',
					'order'   => 'asc',
				)
			)
		);
		$this->assertSame(
			'Bad',
			$subjects(
				array(
					'orderby' => 'status',
					'order'   => 'asc',
				)
			)[0]
		);
	}

	public function test_get_items_rejects_an_unknown_sort() {
		$this->assertSame( 400, $this->request( array( 'orderby' => 'recipient' ) )->get_status() );
		$this->assertSame( 400, $this->request( array( 'order' => 'up' ) )->get_status() );
	}

	public function test_get_items_rejects_an_unknown_status() {
		$this->assertSame( 400, $this->request( array( 'status' => 'other' ) )->get_status() );
	}

	public function test_get_items_limits_the_page_size() {
		$this->assertSame( 400, $this->request( array( 'per_page' => 1000 ) )->get_status() );
	}

	public function test_get_items_shapes_an_entry() {
		$this->insert( 'Hello', 'failed' );

		$entry = $this->get_logged_entries()[0];
		$item  = $this->request()->get_data()['items'][0];

		$this->assertSame( (int) $entry['id'], $item['id'] );
		$this->assertSame( get_date_from_gmt( $entry['created_at'], 'Y-m-d H:i:s' ), $item['date'] );
		$this->assertSame( get_date_from_gmt( $entry['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ), $item['date_formatted'] );
		$this->assertSame( 'to@example.org', $item['recipient'] );
		$this->assertSame( 'Hello', $item['subject'] );
		$this->assertSame( 'failed', $item['status'] );
		$this->assertSame( __( 'Failed', 'smtp' ), $item['status_label'] );
		$this->assertSame( 'Boom', $item['error'] );
		$this->assertSame( 'smtp', $item['provider'] );
		$this->assertSame( $this->registry->get( 'smtp' )['label'], $item['provider_label'] );
		$this->assertArrayHasKey( 'connection_label', $item );
	}

	public function test_provider_labels_cover_the_wordpress_mailer_and_other_plugins() {
		$this->insert( 'WP', 'sent', Delivery_Tracker::PROVIDER_DEFAULT );
		$this->insert( 'Other', 'sent', Delivery_Tracker::PROVIDER_OTHER );
		$this->insert( 'Removed', 'sent', 'removed-provider' );

		$items = $this->request()->get_data()['items'];

		$this->assertSame( 'removed-provider', $items[0]['provider_label'] );
		$this->assertSame( __( 'Another plugin', 'smtp' ), $items[1]['provider_label'] );
		$this->assertSame( __( 'WordPress default', 'smtp' ), $items[2]['provider_label'] );
	}

	public function test_the_connection_label_is_empty_for_a_single_connection() {
		$this->insert( 'Hello', 'sent', 'smtp', 'sponsors' );

		$this->assertSame( '', $this->request()->get_data()['items'][0]['connection_label'] );
	}

	public function test_the_connection_labels_are_resolved_with_extra_connections() {
		$this->connections->save( 'sponsors', 'Sponsors team', array( 'host' => 'smtp.example.com' ) );

		$this->insert( 'Extra', 'sent', 'smtp', 'sponsors' );
		$this->insert( 'Other', 'sent', Delivery_Tracker::PROVIDER_OTHER );
		$this->insert( 'Default', 'sent', 'smtp' );

		$items = $this->request()->get_data()['items'];

		$this->assertSame( $this->connections->get_label( Connections::DEFAULT_ID ), $items[0]['connection_label'] );
		$this->assertSame( '—', $items[1]['connection_label'] );
		$this->assertSame( 'Sponsors team', $items[2]['connection_label'] );
	}
}
