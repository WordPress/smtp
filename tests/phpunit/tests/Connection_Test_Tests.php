<?php
/**
 * Tests for the Connection_Test and Recording_SMTP classes.
 *
 * @package smtp
 */

use WordPress\SMTP\Connection_Test;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;
use WordPress\SMTP\Test_Utils\Traits\With_SMTP_Server;

class Connection_Test_Tests extends WP_UnitTestCase {
	use With_Log_Table;
	use With_SMTP_Server;

	/**
	 * @var Connections
	 */
	private $connections;

	/**
	 * @var Connection_Test
	 */
	private $connection_test;

	public function set_up() {
		parent::set_up();

		$this->create_log_table();

		$registry              = new Provider_Registry();
		$credentials           = new Credentials();
		$settings              = new Settings( $registry, $credentials );
		$this->connections     = new Connections( $registry, $credentials, $settings );
		$this->connection_test = new Connection_Test( $settings, $registry, $this->connections );
	}

	private function use_server( int $port, array $settings = array() ) {
		update_option(
			Settings::OPTION,
			$settings + array(
				'provider'   => 'smtp',
				'host'       => '127.0.0.1',
				'port'       => $port,
				'encryption' => 'none',
				'auth'       => true,
				'username'   => 'user',
			)
		);
		( new Credentials() )->set( 'password', 's3cret-value' );
	}

	private function use_api_provider( $check ) {
		add_filter(
			'smtp_providers',
			static function ( $providers ) use ( $check ) {
				$providers['api'] = array(
					'label'  => 'API',
					'fields' => array( 'api_key' => array( 'type' => 'password' ) ),
					'send'   => '__return_true',
					'check'  => $check,
				);

				return $providers;
			}
		);
		update_option( Settings::OPTION, array( 'provider' => 'api' ) );
		( new Credentials() )->set( 'api_key', 'api-key-123' );
	}

	public function test_a_working_connection_passes_every_step_without_sending() {
		$this->use_server( $this->start_smtp_server() );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::PASSED, $result['status'] );
		$this->assertSame( '', $result['error'] );
		$this->assertSame( array( 'connect', 'ehlo', 'auth', 'quit' ), array_keys( $result['steps'] ) );
		$this->assertSame( array( true, true, true, true ), array_column( $result['steps'], 'passed' ) );
		$this->assertSame( '220 mail.example.com ready', $result['steps']['connect']['reply'] );
		$this->assertSame( '221 2.0.0 Bye', $result['steps']['quit']['reply'] );
		$this->assertSame( array( 'EHLO', 'AUTH', 'QUIT' ), $this->get_received_commands() );
		$this->assertSame( array(), $this->get_logged_entries() );
	}

	public function test_the_login_is_skipped_without_authentication() {
		$this->use_server( $this->start_smtp_server(), array( 'auth' => false ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::PASSED, $result['status'] );
		$this->assertArrayNotHasKey( 'auth', $result['steps'] );
	}

	public function test_a_pass_without_a_login_says_that_no_login_was_tested() {
		$this->use_server( $this->start_smtp_server(), array( 'auth' => false ) );

		$message = Connection_Test::get_passed_message( $this->connection_test->run() );

		$this->assertStringContainsString( 'no login was tested', $message );
	}

	public function test_a_pass_with_a_login_does_not_mention_the_login() {
		$this->use_server( $this->start_smtp_server() );

		$message = Connection_Test::get_passed_message( $this->connection_test->run() );

		$this->assertSame( 'The connection works. No email was sent.', $message );
	}

	public function test_the_error_is_translated_like_the_error_of_an_email() {
		if ( ! file_exists( ABSPATH . WPINC . '/class-wp-phpmailer.php' ) ) {
			$this->markTestSkipped( 'PHPMailer errors are translated since WordPress 6.8.' );
		}

		$translate = static function ( $translation, $text ) {
			return 'SMTP Error: Could not authenticate.' === $text ? 'Anmeldung fehlgeschlagen.' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 2 );
		$this->use_server( $this->start_smtp_server( array( 'AUTH' => '535 5.7.8 Bad login' ) ) );

		$result = $this->connection_test->run();

		// The translations are kept on the class, so later tests would see this one.
		remove_filter( 'gettext', $translate );
		new \WP_PHPMailer();

		$this->assertStringContainsString( 'Anmeldung fehlgeschlagen.', $result['error'] );
	}

	public function test_an_encoded_key_in_a_check_error_is_removed() {
		$this->use_api_provider(
			static function ( $values ) {
				return new WP_Error( 'denied', 'Bad key ' . rawurlencode( $values['api_key'] ) );
			}
		);
		( new Credentials() )->set( 'api_key', 'a+b/c=d' );

		$result = $this->connection_test->run();

		$this->assertSame( 'Bad key [redacted]', $result['error'] );
	}

	public function test_a_pass_of_an_api_provider_only_says_that_the_credentials_were_accepted() {
		$this->use_api_provider( '__return_true' );

		$message = Connection_Test::get_passed_message( $this->connection_test->run() );

		$this->assertSame( 'The provider accepted the credentials. No email was sent.', $message );
	}

	public function test_a_closed_port_fails_at_connect() {
		$this->use_server( $this->get_closed_port() );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertSame( array( 'connect' ), array_keys( $result['steps'] ) );
		$this->assertFalse( $result['steps']['connect']['passed'] );
		$this->assertStringContainsString( 'Failed to connect to server', $result['steps']['connect']['reply'] );
		$this->assertStringContainsString( 'Failed to connect to server', $result['debug'] );
	}

	public function test_a_refused_greeting_shows_the_refusal_and_not_the_answer_to_quit() {
		$this->use_server( $this->start_smtp_server( array( 'greeting' => '554 5.7.1 Go away' ) ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertSame( array( 'connect' ), array_keys( $result['steps'] ) );
		$this->assertSame( '554 5.7.1 Go away', $result['steps']['connect']['reply'] );
	}

	public function test_the_steps_of_an_encrypted_connection_are_in_order() {
		$key  = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
		$cert = openssl_csr_sign( openssl_csr_new( array( 'commonName' => 'mail.example.com' ), $key ), null, $key, 1 );
		openssl_x509_export( $cert, $public );
		openssl_pkey_export( $key, $private );
		$file = wp_tempnam( 'smtp-cert' );
		file_put_contents( $file, $public . $private ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$port = $this->start_smtp_server(
			array(
				'STARTTLS' => '220 Ready',
				'cert'     => $file,
			)
		);
		add_filter(
			'smtp_providers',
			static function ( $providers ) use ( $port ) {
				$providers['encrypted'] = array(
					'label'     => 'Encrypted',
					'configure' => static function ( $phpmailer ) use ( $port ) {
						$phpmailer->isSMTP();
						$phpmailer->Host        = '127.0.0.1';
						$phpmailer->Port        = $port;
						$phpmailer->SMTPSecure  = 'tls';
						$phpmailer->SMTPOptions = array(
							'ssl' => array(
								'verify_peer'      => false,
								'verify_peer_name' => false,
							),
						);
					},
				);

				return $providers;
			}
		);
		update_option( Settings::OPTION, array( 'provider' => 'encrypted' ) );

		$result = $this->connection_test->run();
		wp_delete_file( $file );

		$this->assertSame( Connection_Test::PASSED, $result['status'], $result['error'] );
		$this->assertSame( array( 'connect', 'ehlo', 'starttls', 'ehlo_tls', 'quit' ), array_keys( $result['steps'] ) );
		$this->assertSame( array(), array_diff_key( $result['steps'], Connection_Test::get_step_labels() ) );
	}

	public function test_a_refused_starttls_stops_before_the_login() {
		$this->use_server( $this->start_smtp_server( array( 'STARTTLS' => '454 4.7.0 TLS not available' ) ), array( 'encryption' => 'tls' ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertSame( array( 'connect', 'ehlo', 'starttls' ), array_keys( $result['steps'] ) );
		$this->assertSame( '454 4.7.0 TLS not available', $result['steps']['starttls']['reply'] );
		$this->assertNotContains( 'AUTH', $this->get_received_commands() );
	}

	public function test_a_refused_ehlo_fails_even_when_phpmailer_goes_on() {
		$replies = array(
			'EHLO' => '550 5.7.1 Not from here',
			'HELO' => '550 5.7.1 Not from here',
		);
		$this->use_server( $this->start_smtp_server( $replies ), array( 'auth' => false ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertSame( '550 5.7.1 Not from here', $result['error'] );
	}

	public function test_a_refused_quit_does_not_fail_the_test() {
		$this->use_server( $this->start_smtp_server( array( 'QUIT' => '500 No' ) ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::PASSED, $result['status'] );
		$this->assertFalse( $result['steps']['quit']['passed'] );
	}

	public function test_a_refused_login_never_shows_the_password() {
		$plain = base64_encode( "\0user\0s3cret-value" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->use_server( $this->start_smtp_server( array( 'AUTH' => "535 5.7.8 Bad login s3cret-value $plain" ) ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertFalse( $result['steps']['auth']['passed'] );
		$this->assertSame( '535 5.7.8 Bad login [redacted] [redacted]', $result['steps']['auth']['reply'] );
		$this->assertStringContainsString( 'CLIENT -> SERVER: AUTH PLAIN', $result['debug'] );
		$this->assertStringNotContainsString( 's3cret-value', wp_json_encode( $result ) );
		$this->assertStringNotContainsString( $plain, wp_json_encode( $result, JSON_UNESCAPED_SLASHES ) );
	}

	public function test_a_login_the_server_does_not_offer_shows_the_reason() {
		$this->use_server( $this->start_smtp_server( array( 'EHLO' => '250 mail.example.com' ) ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertFalse( $result['steps']['auth']['passed'] );
		$this->assertStringStartsNotWith( '250', $result['steps']['auth']['reply'] );
		$this->assertNotSame( '', $result['steps']['auth']['reply'] );
	}

	public function test_the_selected_connection_is_tested_with_its_own_password() {
		$this->use_server( $this->get_closed_port() );
		$this->connections->save(
			'sponsors',
			'Sponsors',
			array(
				'provider'   => 'smtp',
				'host'       => '127.0.0.1',
				'port'       => (string) $this->start_smtp_server( array( 'AUTH' => '535 No sponsors-secret' ) ),
				'encryption' => 'none',
				'auth'       => '1',
				'username'   => 'sponsors-user',
				'password'   => 'sponsors-secret',
			)
		);

		$result = $this->connection_test->run( 'sponsors' );

		$this->assertSame( 'sponsors', $result['connection_id'] );
		$this->assertSame( '535 No [redacted]', $result['steps']['auth']['reply'] );
	}

	public function test_an_unknown_connection_fails_instead_of_testing_the_default_one() {
		$this->use_server( $this->get_closed_port() );

		$result = $this->connection_test->run( 'missing' );

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertSame( 'This connection does not exist.', $result['error'] );
		$this->assertSame( array(), $result['steps'] );
	}

	public function test_an_unconfigured_connection_fails() {
		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertSame( 'This connection is not configured yet.', $result['error'] );
	}

	public function test_check_receives_the_values_and_the_timeout() {
		$received = array();
		$this->use_api_provider(
			static function ( ...$args ) use ( &$received ) {
				$received = $args;

				return true;
			}
		);
		add_filter(
			'smtp_timeout',
			static function () {
				return 7;
			}
		);

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::PASSED, $result['status'] );
		$this->assertSame( array(), $result['steps'] );
		$this->assertSame( array( array( 'api_key' => 'api-key-123' ), 7 ), $received );
	}

	public function test_a_failed_check_shows_the_error_without_the_key() {
		$this->use_api_provider(
			static function () {
				return new WP_Error( 'refused', 'Unknown key api-key-123' );
			}
		);

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertSame( 'Unknown key [redacted]', $result['error'] );
	}

	public function test_a_check_that_returns_anything_else_fails() {
		$this->use_api_provider( '__return_null' );

		$this->assertSame( Connection_Test::FAILED, $this->connection_test->run()['status'] );
	}

	public function test_a_provider_without_check_is_unsupported() {
		$this->use_api_provider( null );

		$this->assertSame( Connection_Test::UNSUPPORTED, $this->connection_test->run()['status'] );
	}

	public function test_a_provider_that_does_not_configure_smtp_is_unsupported() {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['local'] = array(
					'label'     => 'Local',
					'configure' => static function ( $phpmailer ) {
						$phpmailer->isSendmail();
					},
				);

				return $providers;
			}
		);
		update_option( Settings::OPTION, array( 'provider' => 'local' ) );

		$this->assertSame( Connection_Test::UNSUPPORTED, $this->connection_test->run()['status'] );
	}

	public function test_a_failed_handshake_leaves_no_unreadable_text() {
		// The server accepts STARTTLS and then does not speak TLS.
		$this->use_server( $this->start_smtp_server( array( 'STARTTLS' => "220 Ready\r\n\xff\xfe garbage" ) ), array( 'encryption' => 'tls' ) );

		$result = $this->connection_test->run();

		$this->assertSame( Connection_Test::FAILED, $result['status'] );
		$this->assertFalse( $result['steps']['starttls']['passed'] );
		$this->assertStringNotContainsString( 'QUIT', $result['debug'] );
	}

	public function test_a_reply_that_is_not_utf8_can_be_stored_and_shown() {
		$this->use_server( $this->start_smtp_server( array( 'AUTH' => "535 Acc\xe8s refus\xe9" ) ) );

		$result = $this->connection_test->run();

		$this->assertTrue( (bool) preg_match( '//u', $result['steps']['auth']['reply'] . $result['debug'] ) );
		$this->assertStringContainsString( '535 Acc', esc_html( $result['steps']['auth']['reply'] ) );
		$this->assertTrue( set_transient( 'smtp_send_test_1', $result, 60 ) );
	}
}
