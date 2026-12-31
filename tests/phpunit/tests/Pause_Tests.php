<?php
/**
 * Tests for the Pause class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Pause;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

/**
 * The emails are sent through the hooks of the active plugin, so its real wiring is tested.
 */
class Pause_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var int
	 */
	private $sent_by_provider = 0;

	public function set_up() {
		parent::set_up();

		// The wp-env site runs on localhost, which makes the default From address invalid.
		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );

		$this->create_log_table();
		$this->sent_by_provider = 0;
		reset_phpmailer_instance();
	}

	public function tear_down() {
		reset_phpmailer_instance();

		parent::tear_down();
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	private function add_api_provider() {
		// The plugin never replaces the mock of the test suite, so without this the provider is not used.
		unset( $GLOBALS['phpmailer'] );

		add_filter(
			'smtp_providers',
			function ( $providers ) {
				$providers['fake-api'] = array(
					'label' => 'Fake API',
					'send'  => function () {
						++$this->sent_by_provider;

						return true;
					},
				);

				return $providers;
			}
		);
	}

	public function use_default_mailer() {
		delete_option( Settings::OPTION );
	}

	public function use_smtp() {
		update_option(
			Settings::OPTION,
			array(
				'provider' => 'smtp',
				'host'     => 'smtp.example.com',
				'auth'     => false,
			)
		);
	}

	public function use_api() {
		$this->add_api_provider();
		update_option( Settings::OPTION, array( 'provider' => 'fake-api' ) );
	}

	public function use_extra_connection() {
		$this->add_api_provider();
		update_option(
			Connections::OPTION,
			array(
				'extra' => array(
					'label'    => 'Extra',
					'settings' => array( 'provider' => 'fake-api' ),
				),
			)
		);
		add_filter(
			'smtp_connection_for_email',
			static function () {
				return 'extra';
			}
		);
	}

	public function data_routes(): array {
		return array(
			'default WordPress mailer' => array( 'use_default_mailer', 'default', 0 ),
			'SMTP provider'            => array( 'use_smtp', 'smtp', 0 ),
			'HTTP API provider'        => array( 'use_api', 'fake-api', 1 ),
			'extra connection'         => array( 'use_extra_connection', 'fake-api', 1 ),
		);
	}

	/**
	 * @dataProvider data_routes
	 */
	public function test_no_email_leaves_the_site_while_paused( string $route ) {
		$this->$route();
		update_option( Pause::OPTION, '1' );

		$initialized = did_action( 'phpmailer_init' );
		$succeeded   = did_action( 'wp_mail_succeeded' );
		$failed      = did_action( 'wp_mail_failed' );

		$this->assertTrue( wp_mail( 'to@example.org', 'Order received', 'Body' ) );

		$this->assertSame( $initialized, did_action( 'phpmailer_init' ), 'PHPMailer must not be set up.' );
		$this->assertSame( $succeeded, did_action( 'wp_mail_succeeded' ) );
		$this->assertSame( $failed, did_action( 'wp_mail_failed' ) );
		$this->assertSame( 0, $this->sent_by_provider );

		$entries = $this->get_logged_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'paused', $entries[0]['status'] );
		$this->assertSame( 'to@example.org', $entries[0]['recipient'] );
		$this->assertSame( 'Order received', $entries[0]['subject'] );
		$this->assertSame( '', $entries[0]['error'] );
		$this->assertSame( '', $entries[0]['provider'] );
		$this->assertSame( '', $entries[0]['connection_id'] );
	}

	/**
	 * @dataProvider data_routes
	 */
	public function test_email_is_sent_when_it_is_not_paused( string $route, string $provider, int $sent_by_provider ) {
		$this->$route();

		$initialized = did_action( 'phpmailer_init' );

		wp_mail( 'to@example.org', 'Order received', 'Body' );

		$this->assertSame( $initialized + 1, did_action( 'phpmailer_init' ) );
		$this->assertSame( $sent_by_provider, $this->sent_by_provider );

		$entries = $this->get_logged_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'sent', $entries[0]['status'] );
		$this->assertSame( $provider, $entries[0]['provider'] );
	}

	public function test_wp_smtp_mail_is_paused_too() {
		$this->use_extra_connection();
		update_option( Pause::OPTION, '1' );

		$this->assertTrue( wp_smtp_mail( 'extra', 'to@example.org', 'Subject', 'Body' ) );
		$this->assertSame( 0, $this->sent_by_provider );

		update_option( Pause::OPTION, '0' );

		$this->assertTrue( wp_smtp_mail( 'extra', 'to@example.org', 'Subject', 'Body' ) );
		$this->assertSame( 1, $this->sent_by_provider );
	}

	public function test_resuming_sends_again_and_leaves_no_callback_behind() {
		update_option( Pause::OPTION, '1' );
		wp_mail( 'to@example.org', 'Paused', 'Body' );
		$this->assertTrue( has_filter( 'pre_wp_mail' ) );

		update_option( Pause::OPTION, '0' );
		wp_mail( 'to@example.org', 'Sent', 'Body' );

		// Delivery_Tracker reads any callback as another plugin that delivers the email.
		$this->assertFalse( has_filter( 'pre_wp_mail' ) );
		$this->assertSame( array( 'paused', 'sent' ), wp_list_pluck( $this->get_logged_entries(), 'status' ) );
		$this->assertSame( 'default', $this->get_logged_entries()[1]['provider'] );
	}

	public function test_another_pre_wp_mail_callback_can_not_let_the_email_through() {
		update_option( Pause::OPTION, '1' );
		add_filter( 'pre_wp_mail', '__return_null', 100 );

		$initialized = did_action( 'phpmailer_init' );

		$this->assertTrue( wp_mail( 'to@example.org', 'Subject', 'Body' ) );
		$this->assertSame( $initialized, did_action( 'phpmailer_init' ) );
	}

	public function test_a_plugin_that_sends_from_pre_wp_mail_sees_that_the_email_was_handled() {
		update_option( Pause::OPTION, '1' );

		$seen = null;
		add_filter(
			'pre_wp_mail',
			static function ( $sent ) use ( &$seen ) {
				$seen = $sent;

				return $sent;
			},
			-1000
		);

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertTrue( $seen );
	}

	/**
	 * @dataProvider data_alerts
	 */
	public function test_only_an_email_that_is_not_paused_can_schedule_an_alert( string $paused, bool $expected ) {
		( new Credentials() )->set( Alert_Settings::get_secret_key( 'slack', 'webhook_url' ), 'https://hooks.slack.com/services/T/B/X' );
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'slack' => array( 'enabled' => '1' ) ) ) );
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['failing-api'] = array(
					'label' => 'Failing API',
					'send'  => static function () {
						return new WP_Error( 'failed', 'The provider is down.' );
					},
				);

				return $providers;
			}
		);
		unset( $GLOBALS['phpmailer'] );
		update_option( Settings::OPTION, array( 'provider' => 'failing-api' ) );
		update_option( Pause::OPTION, $paused );

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$hooks = array();
		foreach ( _get_cron_array() as $events ) {
			$hooks = array_merge( $hooks, array_keys( $events ) );
		}
		$this->assertSame( $expected, in_array( Alert_Dispatcher::CRON_HOOK, $hooks, true ) );
	}

	public function data_alerts(): array {
		return array(
			'not paused' => array( '0', true ),
			'paused'     => array( '1', false ),
		);
	}

	public function test_is_off_by_default() {
		$pause = new Pause();

		$this->assertFalse( $pause->is_paused() );
		$this->assertFalse( $pause->is_locked() );
		$this->assertSame( 'default', $pause->get_source() );
	}

	public function test_uses_the_saved_value() {
		$pause = new Pause();

		$pause->update( true );
		$this->assertTrue( $pause->is_paused() );
		$this->assertSame( 'database', $pause->get_source() );

		$pause->update( false );
		$this->assertFalse( $pause->is_paused() );
		$this->assertSame( 'database', $pause->get_source() );
	}

	/**
	 * @dataProvider data_constants
	 */
	public function test_a_constant_wins_over_the_saved_value( string $name, $value, bool $expected ) {
		define( $name, $value );
		update_option( Pause::OPTION, $expected ? '0' : '1' );

		$pause = new Pause( null, $name );

		$this->assertTrue( $pause->is_locked() );
		$this->assertSame( $expected, $pause->is_paused() );
		$this->assertSame( 'constant', $pause->get_source() );
	}

	public function data_constants(): array {
		return array(
			'true'           => array( 'SMTP_TESTS_PAUSE_TRUE', true, true ),
			'one'            => array( 'SMTP_TESTS_PAUSE_ONE', 1, true ),
			'"true"'         => array( 'SMTP_TESTS_PAUSE_TRUE_TEXT', 'true', true ),
			'"yes"'          => array( 'SMTP_TESTS_PAUSE_YES', 'yes', true ),
			'not recognized' => array( 'SMTP_TESTS_PAUSE_TYPO', 'ture', true ),
			'false'          => array( 'SMTP_TESTS_PAUSE_FALSE', false, false ),
			'"false"'        => array( 'SMTP_TESTS_PAUSE_FALSE_TEXT', 'false', false ),
			'zero'           => array( 'SMTP_TESTS_PAUSE_ZERO', 0, false ),
			'empty'          => array( 'SMTP_TESTS_PAUSE_EMPTY', '', false ),
		);
	}

	public function test_sanitize_returns_one_or_zero() {
		$pause = new Pause();

		$this->assertSame( '1', $pause->sanitize( '1' ) );
		$this->assertSame( '0', $pause->sanitize( '0' ) );
		$this->assertSame( '0', $pause->sanitize( '' ) );
		$this->assertSame( '0', $pause->sanitize( array( '1' ) ) );
	}

	public function test_a_form_without_the_field_does_not_resume_sending() {
		update_option( Pause::OPTION, '1' );

		$this->assertSame( '1', ( new Pause() )->sanitize( null ) );
	}

	public function test_sanitize_never_saves_a_value_defined_by_a_constant() {
		define( 'SMTP_TESTS_PAUSE_NOSAVE', false );
		update_option( Pause::OPTION, '1' );

		$this->assertSame( '1', ( new Pause( null, 'SMTP_TESTS_PAUSE_NOSAVE' ) )->sanitize( '0' ) );
	}
}
