<?php
/**
 * Tests for the Test_Email class.
 *
 * @package smtp
 */

use WordPress\SMTP\Connections;
use WordPress\SMTP\Admin\Test_Email;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Mailer;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Fake_Secrets_API;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Test_Email_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Test_Email
	 */
	private $test_email;

	/**
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * @var Mailer
	 */
	private $mailer;

	public function set_up() {
		parent::set_up();

		// The wp-env site runs on localhost, which makes the default From address invalid.
		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );

		$this->create_log_table();
		reset_phpmailer_instance();

		$registry      = new Provider_Registry();
		$settings      = new Settings( $registry, new Credentials() );
		$this->tracker = new Delivery_Tracker( $settings );
		$this->mailer  = new Mailer( $settings, $registry, $this->tracker );

		$this->test_email = new Test_Email( $settings, $this->tracker );
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_POST['to'], $_POST['test_connection'] );

		parent::tear_down();
	}

	private function request_as( string $role ) {
		$user_id = self::factory()->user->create(
			array(
				'role'       => $role,
				'user_email' => 'tester@example.org',
			)
		);
		wp_set_current_user( $user_id );

		$_REQUEST['_wpnonce'] = wp_create_nonce( Test_Email::ACTION );

		return $user_id;
	}

	private function run_handler(): string {
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( $location );
			}
		);

		try {
			$this->test_email->handle();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		return '';
	}

	public function test_add_hooks_registers_the_admin_post_action() {
		$this->test_email->add_hooks();

		$this->assertSame( 10, has_action( 'admin_post_smtp_send_test', array( $this->test_email, 'handle' ) ) );
	}

	public function test_pull_result_returns_the_result_once() {
		set_transient( 'smtp_send_test_7', array( 'success' => true ), 60 );

		$this->assertSame( array( 'success' => true ), Test_Email::pull_result( 7 ) );
		$this->assertNull( Test_Email::pull_result( 7 ) );
	}

	public function test_pull_result_is_null_when_there_is_nothing_to_show() {
		$this->assertNull( Test_Email::pull_result( 99 ) );
	}

	public function test_handle_rejects_a_missing_nonce() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->expectException( WPDieException::class );

		$this->test_email->handle();
	}

	public function test_handle_rejects_users_without_the_capability() {
		$this->request_as( 'subscriber' );

		$this->expectException( WPDieException::class );

		$this->test_email->handle();
	}

	public function test_handle_sends_the_email_and_redirects_to_the_test_tab() {
		$user_id = $this->request_as( 'administrator' );

		$location = $this->run_handler();

		$this->assertStringContainsString( 'tools.php?page=smtp&tab=test', $location );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'tester@example.org', $mailer->get_recipient( 'to' )->address );

		$result = Test_Email::pull_result( $user_id );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'tester@example.org', $result['to'] );
		$this->assertSame( '', $result['error'] );
	}

	public function test_handle_sends_the_email_to_the_requested_address() {
		$user_id     = $this->request_as( 'administrator' );
		$_POST['to'] = 'someone.else@example.com';

		$this->run_handler();

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'someone.else@example.com', $mailer->get_recipient( 'to' )->address );

		$result = Test_Email::pull_result( $user_id );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'someone.else@example.com', $result['to'] );
	}

	public function test_handle_sends_to_the_current_user_when_the_address_is_empty() {
		$user_id     = $this->request_as( 'administrator' );
		$_POST['to'] = '   ';

		$this->run_handler();

		$this->assertSame( 'tester@example.org', tests_retrieve_phpmailer_instance()->get_recipient( 'to' )->address );
		$this->assertSame( 'tester@example.org', Test_Email::pull_result( $user_id )['to'] );
	}

	public function test_handle_trims_the_requested_address() {
		$user_id     = $this->request_as( 'administrator' );
		$_POST['to'] = '  spaced@example.com ';

		$this->run_handler();

		$this->assertSame( 'spaced@example.com', Test_Email::pull_result( $user_id )['to'] );
	}

	public function test_handle_rejects_an_invalid_address_without_sending() {
		$user_id     = $this->request_as( 'administrator' );
		$_POST['to'] = 'not-an-email';

		reset_phpmailer_instance();
		$location = $this->run_handler();

		$this->assertStringContainsString( 'tab=test', $location );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );

		$result = Test_Email::pull_result( $user_id );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'not-an-email', $result['to'] );
		$this->assertSame( 'Please enter a valid email address.', $result['error'] );
		$this->assertSame( '', $result['debug'] );
	}

	public function test_handle_does_not_send_to_several_addresses_at_once() {
		$user_id     = $this->request_as( 'administrator' );
		$_POST['to'] = 'one@example.com, two@example.com';

		reset_phpmailer_instance();
		$this->run_handler();

		$this->assertFalse( Test_Email::pull_result( $user_id )['success'] );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );
	}

	public function test_handle_does_not_send_mail_to_a_user_without_the_capability() {
		$this->request_as( 'subscriber' );
		$_POST['to'] = 'victim@example.com';

		reset_phpmailer_instance();

		try {
			$this->test_email->handle();
		} catch ( WPDieException $e ) {
			$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );
			return;
		}

		$this->fail( 'The request should have been rejected.' );
	}

	public function test_handle_reports_a_failure() {
		$user_id = $this->request_as( 'administrator' );

		add_filter(
			'pre_wp_mail',
			static function () {
				do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Could not connect.' ) );

				return false;
			}
		);

		$this->run_handler();

		$result = Test_Email::pull_result( $user_id );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Could not connect.', $result['error'] );
	}

	public function test_handle_reports_when_another_plugin_delivered_the_email() {
		$user_id = $this->request_as( 'administrator' );
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);
		$this->tracker->add_hooks();
		$this->mailer->add_hooks();

		add_action(
			'phpmailer_init',
			static function ( $phpmailer ) {
				$phpmailer->Host = 'smtp.other-plugin.example';
			},
			20
		);

		$this->run_handler();

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, Test_Email::pull_result( $user_id )['provider'] );
	}

	public function test_handle_reports_the_provider_that_delivered_the_email() {
		$user_id = $this->request_as( 'administrator' );
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);
		$this->tracker->add_hooks();
		$this->mailer->add_hooks();

		$this->run_handler();

		$this->assertSame( 'smtp', Test_Email::pull_result( $user_id )['provider'] );
	}

	public function test_send_returns_the_result_without_redirecting() {
		$result = $this->test_email->send( 'someone@example.com' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'someone@example.com', $result['to'] );
		$this->assertSame( 'someone@example.com', tests_retrieve_phpmailer_instance()->get_recipient( 'to' )->address );
	}

	public function test_send_returns_the_resulting_sender() {
		update_option(
			Settings::OPTION,
			array(
				'provider'         => 'smtp',
				'host'             => 'smtp.example.com',
				'auth'             => false,
				'from_email'       => 'team@example.com',
				'force_from_email' => true,
				'reply_to'         => 'help@example.com',
			)
		);

		$result = $this->test_email->send( 'someone@example.com' );

		$this->assertSame( 'team@example.com', $result['from'] );
		$this->assertSame( 'help@example.com', $result['reply_to'] );
		$this->assertSame( 'team@example.com', $result['return_path'] );
	}

	public function test_send_rejects_an_invalid_address_without_sending() {
		$result = $this->test_email->send( 'not-an-email' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Please enter a valid email address.', $result['error'] );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );
	}

	public function test_redact_removes_the_credentials_in_plain_text_and_base64() {
		update_option(
			Settings::OPTION,
			array(
				'host'     => 'smtp.example.com',
				'auth'     => true,
				'username' => 'user',
			)
		);
		( new Credentials() )->set( 'password', 'hunter2' );

		$log = implode(
			"\n",
			array(
				'AUTH LOGIN',
				'CLIENT -> SERVER: ' . base64_encode( 'hunter2' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'CLIENT -> SERVER: AUTH PLAIN ' . base64_encode( "\0user\0hunter2" ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'password is hunter2',
			)
		);

		$method = new ReflectionMethod( Test_Email::class, 'redact' );
		$method->setAccessible( true );
		$redacted = $method->invoke( $this->test_email, $log );

		$this->assertStringNotContainsString( 'hunter2', $redacted );
		$this->assertStringNotContainsString( base64_encode( 'hunter2' ), $redacted ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertStringNotContainsString( base64_encode( "\0user\0hunter2" ), $redacted ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertStringContainsString( '[redacted]', $redacted );
		$this->assertStringContainsString( 'AUTH LOGIN', $redacted );
	}

	public function test_redact_removes_a_password_read_from_the_secrets_api() {
		update_option(
			Settings::OPTION,
			array(
				'host'     => 'smtp.example.com',
				'auth'     => true,
				'username' => 'user',
			)
		);
		$api         = new Fake_Secrets_API();
		$credentials = new Credentials( $api );
		$credentials->set( 'password', 'hunter2' );
		$settings   = new Settings( new Provider_Registry(), $credentials );
		$test_email = new Test_Email( $settings, new Delivery_Tracker( $settings ) );

		$method = new ReflectionMethod( Test_Email::class, 'redact' );
		$method->setAccessible( true );
		$redacted = $method->invoke( $test_email, 'CLIENT -> SERVER: ' . base64_encode( 'hunter2' ) . "\npassword is hunter2" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$this->assertSame( array( 'smtp/password' => 'hunter2' ), $api->secrets );
		$this->assertStringNotContainsString( 'hunter2', $redacted );
		$this->assertStringNotContainsString( base64_encode( 'hunter2' ), $redacted ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public function test_redact_leaves_the_text_alone_without_a_password() {
		$method = new ReflectionMethod( Test_Email::class, 'redact' );
		$method->setAccessible( true );

		$this->assertSame( 'SERVER -> CLIENT: 220 ready', $method->invoke( $this->test_email, 'SERVER -> CLIENT: 220 ready' ) );
	}

	private function connections_for_test(): Connections {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$settings    = new Settings( $registry, $credentials );
		$connections = new Connections( $registry, $credentials, $settings );
		$connections->save(
			'sponsors',
			'Sponsors',
			array(
				'provider'   => 'smtp',
				'host'       => 'smtp.sponsors.example',
				'auth'       => '1',
				'username'   => 'sponsors-user',
				'password'   => 'sponsors-secret',
				'from_email' => 'sponsors@example.org',
			)
		);

		$mailer = new Mailer( $settings, $registry, $this->tracker, $connections );
		$mailer->add_hooks();

		return $connections;
	}

	public function test_send_tests_the_selected_connection() {
		$connections = $this->connections_for_test();
		$test_email  = new Test_Email( new Settings( new Provider_Registry(), new Credentials() ), $this->tracker, $connections );

		$result = $test_email->send( 'to@example.org', 'sponsors' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'sponsors', $result['connection_id'] );
		$this->assertSame( 'smtp.sponsors.example', tests_retrieve_phpmailer_instance()->Host );
		$this->assertSame( 'sponsors', $this->get_logged_entries()[0]['connection_id'] );
	}

	public function test_redact_removes_the_password_of_the_selected_connection() {
		$connections = $this->connections_for_test();
		$test_email  = new Test_Email( new Settings( new Provider_Registry(), new Credentials() ), $this->tracker, $connections );
		$log         = 'AUTH PLAIN ' . base64_encode( "\0sponsors-user\0sponsors-secret" ) . ' sponsors-secret'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$method = new ReflectionMethod( Test_Email::class, 'redact' );
		$method->setAccessible( true );
		$redacted = $method->invoke( $test_email, $log, 'sponsors' );

		$this->assertStringNotContainsString( 'sponsors-secret', $redacted );
		$this->assertStringNotContainsString( base64_encode( "\0sponsors-user\0sponsors-secret" ), $redacted ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertStringContainsString( '[redacted]', $redacted );
	}

	public function test_send_uses_the_default_connection_for_an_unknown_one() {
		$connections = $this->connections_for_test();
		$test_email  = new Test_Email( new Settings( new Provider_Registry(), new Credentials() ), $this->tracker, $connections );

		$result = $test_email->send( 'to@example.org', 'missing' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'default', $result['connection_id'] );
	}

	public function test_send_does_not_leave_the_connection_filter_behind() {
		$connections = $this->connections_for_test();
		$test_email  = new Test_Email( new Settings( new Provider_Registry(), new Credentials() ), $this->tracker, $connections );

		$test_email->send( 'to@example.org', 'sponsors' );

		$this->assertFalse( has_filter( 'smtp_connection_for_email' ) );
	}

	public function test_redact_uses_the_password_fields_of_the_selected_connection() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['api'] = array(
					'label'     => 'API',
					'required'  => array( 'api_key' ),
					'fields'    => array(
						'api_key' => array(
							'label' => 'API key',
							'type'  => 'password',
						),
					),
					'configure' => static function () {},
				);

				return $providers;
			}
		);

		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$connections = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
		$connections->save(
			'api',
			'API',
			array(
				'provider' => 'api',
				'api_key'  => 'api-secret-key',
			)
		);

		$test_email = new Test_Email( new Settings( $registry, $credentials ), $this->tracker, $connections );

		$method = new ReflectionMethod( Test_Email::class, 'redact' );
		$method->setAccessible( true );
		$redacted = $method->invoke( $test_email, 'request failed for api-secret-key', 'api' );

		$this->assertSame( 'request failed for [redacted]', $redacted );
	}

	public function test_redact_removes_every_password_field_of_the_provider() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['relay'] = array(
					'label'     => 'Relay',
					'required'  => array( 'api_key' ),
					'fields'    => array(
						'api_key' => array(
							'label' => 'API key',
							'type'  => 'password',
						),
					),
					'configure' => '__return_null',
				);

				return $providers;
			}
		);
		update_option( Settings::OPTION, array( 'provider' => 'relay' ) );
		( new Credentials() )->set( 'api_key', 'relay-key-123' );

		$log = implode(
			"\n",
			array(
				'CLIENT -> SERVER: ' . base64_encode( 'relay-key-123' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'key is relay-key-123',
			)
		);

		$method = new ReflectionMethod( Test_Email::class, 'redact' );
		$method->setAccessible( true );
		$redacted = $method->invoke( $this->test_email, $log );

		$this->assertStringNotContainsString( 'relay-key-123', $redacted );
		$this->assertStringNotContainsString( base64_encode( 'relay-key-123' ), $redacted ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertSame( "CLIENT -> SERVER: [redacted]\nkey is [redacted]", $redacted );
	}

	private function use_provider_with_fields( array $fields ) {
		add_filter(
			'smtp_providers',
			static function ( $providers ) use ( $fields ) {
				$providers['relay'] = array(
					'label'     => 'Relay',
					'fields'    => $fields,
					'configure' => '__return_null',
				);

				return $providers;
			}
		);
		update_option( Settings::OPTION, array( 'provider' => 'relay' ) );
	}

	private function redact( string $log ): string {
		$method = new ReflectionMethod( Test_Email::class, 'redact' );
		$method->setAccessible( true );

		return $method->invoke( $this->test_email, $log );
	}

	public function test_redact_removes_the_auth_plain_form_of_any_password_field() {
		$this->use_provider_with_fields(
			array(
				'username' => array( 'type' => 'text' ),
				'api_key'  => array( 'type' => 'password' ),
			)
		);
		update_option(
			Settings::OPTION,
			array(
				'provider' => 'relay',
				'username' => 'relay-user',
			)
		);
		( new Credentials() )->set( 'api_key', 'relay-key-123' );

		$plain = base64_encode( "\0relay-user\0relay-key-123" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$this->assertSame( 'CLIENT -> SERVER: AUTH PLAIN [redacted]', $this->redact( 'CLIENT -> SERVER: AUTH PLAIN ' . $plain ) );
	}

	public function test_redact_replaces_a_secret_that_contains_another_as_a_whole() {
		// The shorter secret comes first, so only the longest-first order replaces the longer one whole.
		$this->use_provider_with_fields(
			array(
				'token'   => array( 'type' => 'password' ),
				'api_key' => array( 'type' => 'password' ),
			)
		);
		( new Credentials() )->set( 'token', 'abc' );
		( new Credentials() )->set( 'api_key', 'abc-def-ghi' );

		$this->assertSame( 'key [redacted], token [redacted]', $this->redact( 'key abc-def-ghi, token abc' ) );
	}

	public function test_redact_removes_an_xoauth2_token_sent_with_the_command() {
		$token = base64_encode( "user=jane@example.com\x01auth=Bearer ya29.access-token\x01\x01" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$this->assertSame( 'CLIENT -> SERVER: AUTH XOAUTH2 [redacted]', $this->redact( 'CLIENT -> SERVER: AUTH XOAUTH2 ' . $token ) );
	}

	public function test_redact_removes_the_lines_sent_during_the_auth_exchange() {
		$log = implode(
			"\n",
			array(
				'CLIENT -> SERVER: AUTH XOAUTH2',
				'SERVER -> CLIENT: 334',
				'CLIENT -> SERVER: dXNlcj1qYW5lQGV4YW1wbGUuY29tAWF1dGg9QmVhcmVyIGxvbmctdG9rZW4BAQ==',
				'SERVER -> CLIENT: 235 2.7.0 Accepted',
				'CLIENT -> SERVER: MAIL FROM:<jane@example.com>',
			)
		);

		$this->assertSame(
			implode(
				"\n",
				array(
					'CLIENT -> SERVER: AUTH XOAUTH2',
					'SERVER -> CLIENT: 334',
					'CLIENT -> SERVER: [redacted]',
					'SERVER -> CLIENT: 235 2.7.0 Accepted',
					'CLIENT -> SERVER: MAIL FROM:<jane@example.com>',
				)
			),
			$this->redact( $log )
		);
	}

	public function test_handle_tests_the_connection_without_sending() {
		$user_id                  = $this->request_as( 'administrator' );
		$_POST['to']              = 'not-an-email';
		$_POST['test_connection'] = 'Test connection';

		$location = $this->run_handler();

		$this->assertStringContainsString( 'tab=test', $location );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_recipient( 'to' ) );

		$result = Test_Email::pull_result( $user_id );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertSame( 'This connection is not configured yet.', $result['error'] );
		$this->assertSame( 'not-an-email', $result['to'] );
	}

	public function test_handle_does_not_test_the_connection_without_the_capability() {
		$user_id                  = $this->request_as( 'subscriber' );
		$_POST['test_connection'] = 'Test connection';

		try {
			$this->test_email->handle();
		} catch ( WPDieException $e ) {
			$this->assertNull( Test_Email::pull_result( $user_id ) );
			return;
		}

		$this->fail( 'The request should have been rejected.' );
	}

	public function test_handle_does_not_test_the_connection_without_a_nonce() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST['test_connection'] = 'Test connection';

		$this->expectException( WPDieException::class );

		$this->test_email->handle();
	}
}
