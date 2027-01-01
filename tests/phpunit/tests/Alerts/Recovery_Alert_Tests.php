<?php
/**
 * Tests for the recovery alerts of the Alert_Dispatcher class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\Recovery_Channel;
use WordPress\SMTP\Connection_Errors;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Recovery_Channel;

class Recovery_Alert_Tests extends WP_UnitTestCase {

	private $tracker;
	private $dispatcher;
	private $connection = 'default';
	private $provider   = 'smtp';
	private $fake;
	private $plain;

	public function set_up() {
		parent::set_up();

		$this->fake  = new Fake_Recovery_Channel();
		$this->plain = new Fake_Channel( 'plain' );
		add_filter(
			'smtp_alert_channels',
			function () {
				return array( $this->fake, $this->plain );
			}
		);

		$credentials = new Credentials();
		$credentials->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'secret-token' );
		$credentials->set( Alert_Settings::get_secret_key( 'plain', 'token' ), 'secret-token' );

		$this->tracker = $this->createStub( Delivery_Tracker::class );
		$this->tracker->method( 'get_connection_id' )->willReturnCallback(
			function () {
				return $this->connection;
			}
		);
		$this->tracker->method( 'get_provider' )->willReturnCallback(
			function () {
				return $this->provider;
			}
		);

		$registry         = new Provider_Registry();
		$connections      = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
		$this->dispatcher = new Alert_Dispatcher( new Alert_Settings( new Alert_Channel_Registry(), $credentials ), $this->tracker, $connections );

		// The dispatcher of the active plugin would also react to the emails and settings of these tests.
		remove_all_actions( 'wp_mail_failed', 20 );
		remove_all_actions( 'wp_mail_succeeded', 20 );
		remove_all_actions( 'update_option_' . Alert_Settings::OPTION );
		remove_all_actions( Alert_Dispatcher::CRON_HOOK );

		$this->dispatcher->add_hooks();
		add_filter( 'smtp_alert_background', '__return_false' );
		$this->save_settings();
	}

	private function save_settings( string $recovery = '1', string $enabled = '1' ) {
		update_option(
			Alert_Settings::OPTION,
			array(
				'channels' => array(
					'fake'  => array( 'enabled' => $enabled ),
					'plain' => array( 'enabled' => '1' ),
				),
				'recovery' => $recovery,
			)
		);
	}

	private function fail_email( bool $connection_error = true ) {
		do_action(
			'wp_mail_failed',
			new WP_Error(
				'wp_mail_failed',
				'It failed',
				array(
					'to'                       => array( 'a@example.org' ),
					'subject'                  => 'Hello',
					'phpmailer_exception_code' => $connection_error ? Connection_Errors::EXCEPTION_CODE : 1,
				)
			)
		);
	}

	private function send_email() {
		do_action( 'wp_mail_succeeded', array( 'to' => array( 'b@example.org' ) ) );
	}

	private function types( Fake_Channel $channel ): array {
		return array_map(
			static function ( array $sent ): string {
				return $sent['alert']->get_type();
			},
			$channel->sent
		);
	}

	private function end_throttle() {
		$states = get_option( Alert_Dispatcher::STATE_OPTION );
		foreach ( array_keys( $states ) as $id ) {
			$states[ $id ]['last_sent'] = 1;
		}
		update_option( Alert_Dispatcher::STATE_OPTION, $states );
	}

	public function test_the_first_success_after_a_connection_error_sends_one_recovery_alert() {
		$this->fail_email();
		$this->send_email();
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE, Alert::TYPE_RECOVERY ), $this->types( $this->fake ) );

		$alert = $this->fake->sent[1]['alert'];
		$this->assertSame( 'Default', $alert->get_connection() );
		$this->assertSame( '', $alert->get_error() );
		$this->assertSame( array(), $alert->get_recipients() );
		$this->assertSame( '', $alert->get_subject() );
	}

	public function test_a_success_without_a_failure_sends_nothing() {
		$this->send_email();

		$this->assertSame( array(), $this->fake->sent );
	}

	public function test_nothing_is_sent_when_the_setting_is_off() {
		$this->save_settings( '0' );
		$this->fail_email();
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}

	public function test_a_success_runs_no_query_when_the_setting_is_off() {
		$this->save_settings( '0' );
		get_option( Alert_Settings::OPTION );
		wp_cache_delete( Alert_Dispatcher::STATE_OPTION, 'options' );
		$queries = get_num_queries();

		$this->dispatcher->handle_success();

		$this->assertSame( $queries, get_num_queries() );
	}

	public function test_a_refused_email_is_not_a_broken_connection() {
		$this->fail_email( false );
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}

	public function test_another_connection_does_not_report_the_recovery() {
		$this->connection = 'shop';
		$this->fail_email();

		$this->connection = 'default';
		$this->send_email();
		$this->assertCount( 1, $this->fake->sent );

		$this->connection = 'shop';
		$this->send_email();
		$this->assertSame( 'shop', $this->fake->sent[1]['alert']->get_connection() );
	}

	public function test_two_broken_connections_are_reported_separately() {
		$this->fail_email();
		$this->end_throttle();
		$this->connection = 'shop';
		$this->fail_email();

		$this->send_email();
		$this->assertSame( array( 'default' ), array_keys( $this->dispatcher->get_state( 'fake' )['broken'] ) );

		$this->connection = 'default';
		$this->send_email();
		$this->assertCount( 4, $this->fake->sent );
		$this->assertSame( array(), $this->dispatcher->get_state( 'fake' )['broken'] );
	}

	public function test_every_built_in_channel_but_whatsapp_accepts_recovery_alerts() {
		remove_all_filters( 'smtp_alert_channels' );
		$without = array();
		foreach ( ( new Alert_Channel_Registry() )->get_all() as $id => $channel ) {
			if ( ! $channel instanceof Recovery_Channel ) {
				$without[] = $id;
			}
		}

		$this->assertSame( array( 'whatsapp' ), $without );
	}

	public function test_a_channel_that_does_not_opt_in_gets_no_recovery_alert() {
		$this->fail_email();
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->plain ) );
		$this->assertSame( array(), $this->dispatcher->get_state( 'plain' )['broken'] );
	}

	public function test_a_channel_that_did_not_get_the_failure_alert_gets_no_recovery_alert() {
		$this->fake->result = new WP_Error( 'down', 'Slack is down' );
		$this->fail_email();

		$this->fake->result = true;
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}

	public function test_a_throttled_failure_sends_no_recovery_alert() {
		$this->fail_email( false );
		$this->fail_email();
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}

	public function test_a_channel_switched_off_gets_no_recovery_alert_later() {
		$this->fail_email();
		$this->save_settings( '1', '0' );
		$this->send_email();
		$this->save_settings();
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}

	public function test_switching_the_setting_off_forgets_old_failures() {
		$this->fail_email();
		$this->save_settings( '0' );
		$this->save_settings( '1' );
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}

	public function test_emails_of_another_plugin_are_ignored() {
		$this->fail_email();
		$this->provider = Delivery_Tracker::PROVIDER_OTHER;
		$this->send_email();
		$this->assertCount( 1, $this->fake->sent );

		$this->provider = 'smtp';
		$this->send_email();
		$this->assertCount( 2, $this->fake->sent );

		$this->end_throttle();
		$this->provider = Delivery_Tracker::PROVIDER_OTHER;
		$this->fail_email();
		$this->assertSame( array(), $this->dispatcher->get_state( 'fake' )['broken'] );
	}

	public function test_the_recovery_alert_can_be_skipped_with_a_filter() {
		$this->fail_email();
		add_filter(
			'smtp_alert_enabled',
			static function ( $enabled, $alert ) {
				return Alert::TYPE_RECOVERY === $alert->get_type() ? false : $enabled;
			},
			10,
			2
		);
		$this->send_email();

		$this->assertCount( 1, $this->fake->sent );
	}

	public function test_the_recovery_alert_is_delivered_in_the_background() {
		remove_filter( 'smtp_alert_background', '__return_false' );
		$this->fail_email();
		$this->run_pending_alerts();
		$this->send_email();
		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );

		$this->run_pending_alerts();
		$this->assertSame( array( Alert::TYPE_FAILURE, Alert::TYPE_RECOVERY ), $this->types( $this->fake ) );
	}

	private function run_pending_alerts() {
		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks[ Alert_Dispatcher::CRON_HOOK ] ?? array() as $event ) {
				wp_unschedule_event( $timestamp, Alert_Dispatcher::CRON_HOOK, $event['args'] );
				do_action_ref_array( Alert_Dispatcher::CRON_HOOK, $event['args'] );
			}
		}
	}

	public function test_an_early_recovery_is_not_sent_when_the_pending_failure_alert_is_not_delivered() {
		remove_filter( 'smtp_alert_background', '__return_false' );
		$this->fail_email();
		$this->send_email();

		$this->fake->result = new WP_Error( 'down', 'Slack is down' );
		$this->run_pending_alerts();
		$this->fake->result = true;
		$this->run_pending_alerts();
		$this->send_email();
		$this->run_pending_alerts();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}

	public function test_an_early_recovery_is_sent_once_after_the_pending_failure_alert() {
		remove_filter( 'smtp_alert_background', '__return_false' );
		$this->fail_email();
		$this->send_email();
		$this->send_email();
		$this->run_pending_alerts();
		$this->run_pending_alerts();
		$this->send_email();
		$this->run_pending_alerts();

		$this->assertSame( array( Alert::TYPE_FAILURE, Alert::TYPE_RECOVERY ), $this->types( $this->fake ) );
	}

	public function test_an_early_recovery_is_forgotten_when_the_connection_breaks_again() {
		remove_filter( 'smtp_alert_background', '__return_false' );
		$this->fail_email();
		$this->send_email();
		$this->fail_email();
		$this->run_pending_alerts();
		$this->run_pending_alerts();
		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );

		$this->send_email();
		$this->run_pending_alerts();
		$this->assertSame( array( Alert::TYPE_FAILURE, Alert::TYPE_RECOVERY ), $this->types( $this->fake ) );
	}

	public function test_a_later_alert_that_is_not_delivered_keeps_the_recovery_of_the_first_one() {
		$this->fail_email();
		$this->end_throttle();
		$this->fake->result = new WP_Error( 'down', 'Slack is down' );
		$this->fail_email();
		$this->fake->result = true;
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE, Alert::TYPE_FAILURE, Alert::TYPE_RECOVERY ), $this->types( $this->fake ) );
	}

	public function test_a_recovery_alert_that_is_not_delivered_is_not_counted_as_a_failure() {
		$this->fail_email();
		$this->fake->result = new WP_Error( 'down', 'Slack is down' );
		$this->send_email();

		$this->assertSame( array( Alert::TYPE_FAILURE, Alert::TYPE_RECOVERY ), $this->types( $this->fake ) );
		$this->assertSame( 'Slack is down', $this->dispatcher->get_state( 'fake' )['last_error'] );
		$this->assertSame( 0, $this->dispatcher->get_state( 'fake' )['suppressed'] );

		$this->fake->result = true;
		$this->end_throttle();
		$this->fail_email();
		$this->assertSame( 1, $this->fake->sent[2]['alert']->get_failures() );
	}

	public function test_a_dispatcher_without_a_tracker_reports_no_recovery() {
		$dispatcher = new Alert_Dispatcher( new Alert_Settings( new Alert_Channel_Registry(), new Credentials() ) );
		$dispatcher->handle_failure( new WP_Error( 'wp_mail_failed', 'It failed', array( 'phpmailer_exception_code' => Connection_Errors::EXCEPTION_CODE ) ) );
		$dispatcher->handle_success();

		$this->assertSame( array( Alert::TYPE_FAILURE ), $this->types( $this->fake ) );
	}
}
