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

	public function test_the_date_range_uses_the_site_timezone() {
		update_option( 'timezone_string', 'America/New_York' );

		$this->insert_at( 'Before the day', '2026-12-01 04:59:59' );
		$this->insert_at( 'At local midnight', '2026-12-01 05:00:00' );
		$this->insert_at( 'Next local midnight', '2026-12-02 05:00:00' );

		$data = $this->request(
			array(
				'after'  => '2026-12-01',
				'before' => '2026-12-01',
			)
		)->get_data();

		$this->assertSame( array( 'At local midnight' ), wp_list_pluck( $data['items'], 'subject' ) );
	}

	public function test_the_date_range_supports_a_positive_offset() {
		update_option( 'timezone_string', 'Asia/Kathmandu' );

		$this->insert_at( 'Before the day', '2026-11-30 18:14:59' );
		$this->insert_at( 'At local midnight', '2026-11-30 18:15:00' );

		$data = $this->request(
			array(
				'after'  => '2026-12-01',
				'before' => '2026-12-01',
			)
		)->get_data();

		$this->assertSame( array( 'At local midnight' ), wp_list_pluck( $data['items'], 'subject' ) );
	}

	public function test_the_end_of_the_day_follows_a_daylight_saving_change() {
		// Daylight saving ends in New York on 2026-11-01, so that local day lasts 25 hours.
		update_option( 'timezone_string', 'America/New_York' );

		$this->insert_at( 'Previous day', '2026-11-01 03:59:59' );
		$this->insert_at( 'Start of the day', '2026-11-01 04:00:00' );
		$this->insert_at( 'End of the day', '2026-11-02 04:59:59' );
		$this->insert_at( 'Next day', '2026-11-02 05:00:00' );

		$data = $this->request(
			array(
				'after'  => '2026-11-01',
				'before' => '2026-11-01',
			)
		)->get_data();

		$this->assertSame( array( 'End of the day', 'Start of the day' ), wp_list_pluck( $data['items'], 'subject' ) );
	}

	public function test_the_end_of_the_day_is_the_next_existing_local_midnight() {
		// Chile starts daylight saving on 2026-09-06: 00:00 does not exist, the day starts at 01:00.
		update_option( 'timezone_string', 'America/Santiago' );

		$this->insert_at( 'Start of the day', '2026-09-06 04:00:00' );
		$this->insert_at( 'End of the day', '2026-09-07 02:59:59' );
		$this->insert_at( 'Next day', '2026-09-07 03:00:00' );

		$data = $this->request(
			array(
				'after'  => '2026-09-06',
				'before' => '2026-09-06',
			)
		)->get_data();

		$this->assertSame( array( 'End of the day', 'Start of the day' ), wp_list_pluck( $data['items'], 'subject' ) );
	}

	public function test_a_date_bound_must_be_a_real_date() {
		$this->assertSame( 400, $this->request( array( 'after' => '2026-02-30' ) )->get_status() );
		$this->assertSame( 400, $this->request( array( 'before' => 'yesterday' ) )->get_status() );
		$this->assertSame( 400, $this->request( array( 'after' => "2026-12-13\0" ) )->get_status() );
	}

	public function test_get_items_filters_by_provider() {
		$this->insert( 'SMTP', 'sent', 'smtp' );
		$this->insert( 'Brevo', 'sent', 'brevo' );

		$data = $this->request( array( 'provider' => 'brevo' ) )->get_data();

		$this->assertSame( array( 'Brevo' ), wp_list_pluck( $data['items'], 'subject' ) );
		$this->assertSame( 1, $data['total'] );
		$this->assertSame(
			array(
				'all'    => 1,
				'sent'   => 1,
				'failed' => 0,
			),
			$data['counts']
		);
	}

	public function test_get_items_filters_by_a_provider_slug_with_a_dot() {
		$this->insert( 'Dotted', 'sent', 'acme.mail' );
		$this->insert( 'Other' );

		$data = $this->request( array( 'provider' => 'acme.mail' ) )->get_data();

		$this->assertSame( array( 'Dotted' ), wp_list_pluck( $data['items'], 'subject' ) );
	}

	public function test_the_provider_list_contains_only_the_providers_in_the_log() {
		$this->insert( 'SMTP', 'sent', 'smtp' );
		$this->insert( 'Brevo', 'sent', 'brevo' );

		$this->assertSame(
			array(
				array(
					'value' => 'brevo',
					'label' => $this->registry->get( 'brevo' )['label'],
				),
				array(
					'value' => 'smtp',
					'label' => $this->registry->get( 'smtp' )['label'],
				),
			),
			$this->request()->get_data()['providers']
		);
	}

	public function test_the_status_date_and_provider_filters_compose() {
		update_option( 'timezone_string', 'UTC' );

		$this->insert_at( 'Match', '2026-11-02 10:00:00', 'failed', 'smtp' );
		$this->insert_at( 'Wrong status', '2026-11-02 11:00:00', 'sent', 'smtp' );
		$this->insert_at( 'Wrong provider', '2026-11-02 12:00:00', 'failed', 'brevo' );
		$this->insert_at( 'Wrong date', '2026-11-03 10:00:00', 'failed', 'smtp' );

		$data = $this->request(
			array(
				'status'   => 'failed',
				'provider' => 'smtp',
				'after'    => '2026-11-02',
				'before'   => '2026-11-02',
			)
		)->get_data();

		$this->assertSame( array( 'Match' ), wp_list_pluck( $data['items'], 'subject' ) );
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

	private function insert_at( string $subject, string $gmt, string $status = 'sent', string $provider = 'smtp' ) {
		global $wpdb;

		$this->insert( $subject, $status, $provider );

		$wpdb->update(
			$this->repository->get_table_name(),
			array( 'created_at' => $gmt ),
			array( 'subject' => $subject )
		);
	}
}
