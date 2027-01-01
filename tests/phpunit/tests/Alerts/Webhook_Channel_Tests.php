<?php
/**
 * Tests for the Webhook_Channel class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\Webhook_Channel;

class Webhook_Channel_Tests extends WP_UnitTestCase {

	// An IP address, so validating it needs no DNS lookup.
	const URL = 'https://8.8.8.8/hooks/catch/secret-hook-key';

	/**
	 * @var Webhook_Channel
	 */
	private $channel;

	/**
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Response of the next request.
	 *
	 * @var array|WP_Error
	 */
	private $response;

	public function set_up() {
		parent::set_up();

		$GLOBALS['wp_settings_errors'] = array();

		$this->channel  = new Webhook_Channel();
		$this->requests = array();
		$this->response = $this->response( 200, 'ok' );

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	public function intercept_request( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		return $this->response;
	}

	private function response( int $code, string $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	private function failure_alert(): Alert {
		return new Alert( Alert::TYPE_FAILURE, 'SMTP connect() failed.', array( 'jane@example.com' ), 'Order <#12> & receipt', 3, 1700000000 );
	}

	private function hostname_channel(): Webhook_Channel {
		return new class() extends Webhook_Channel {
			protected static function resolve_addresses( string $host ): array {
				return array( '8.8.8.8' );
			}
		};
	}

	public function test_the_url_is_a_secret_field() {
		$this->assertSame( 'webhook', $this->channel->get_id() );
		$this->assertSame( 'Webhook', $this->channel->get_label() );
		$this->assertSame( array( 'url' ), array_keys( $this->channel->get_fields() ) );
		$this->assertSame( 'password', $this->channel->get_fields()['url']['type'] );
	}

	public function test_the_url_can_be_defined_by_a_constant() {
		$this->assertSame( 'SMTP_WEBHOOK_URL', $this->channel->get_fields()['url']['constant'] );
	}

	/**
	 * @dataProvider data_valid_urls
	 */
	public function test_sanitize_settings_keeps_a_valid_url( $url ) {
		$clean = $this->channel->sanitize_settings( array( 'url' => "  $url\n" ) );

		$this->assertSame( array( 'url' => $url ), $clean );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertTrue( $this->channel->is_configured( $clean ) );
	}

	public function data_valid_urls() {
		return array(
			'path'             => array( self::URL ),
			'query string'     => array( 'https://8.8.8.8/hook?token=a%2Bb&team=2' ),
			'allowed port'     => array( 'https://8.8.8.8:8080/hook' ),
			'upper case start' => array( 'HTTPS://8.8.8.8/hook' ),
		);
	}

	/**
	 * @dataProvider data_invalid_urls
	 */
	public function test_sanitize_settings_rejects_an_invalid_url( $url ) {
		$clean = $this->channel->sanitize_settings( array( 'url' => $url ) );

		$this->assertSame( array( 'url' => '' ), $clean );
		$this->assertSame( array( 'smtp_webhook_url' ), wp_list_pluck( get_settings_errors( Alert_Settings::OPTION ), 'code' ) );
	}

	public function data_invalid_urls() {
		return array(
			'plain http'   => array( 'http://example.org/hook' ),
			'other scheme' => array( 'ftp://example.org/hook' ),
			'no scheme'    => array( 'example.org/hook' ),
			'no host'      => array( 'https:///hook' ),
			'space'        => array( 'https://example.org/a hook' ),
			'user in URL'  => array( 'https://user:pass@example.org/hook' ),
			'loopback'     => array( 'https://127.0.0.1/hook' ),
			'private IP'   => array( 'https://192.168.1.10/hook' ),
			'link-local'   => array( 'https://169.254.1.1/hook' ),
			'shared space' => array( 'https://100.64.0.1/hook' ),
			'blocked port' => array( 'https://8.8.8.8:5678/hook' ),
		);
	}

	public function test_core_filters_can_allow_another_port() {
		add_filter(
			'http_allowed_safe_ports',
			static function ( $ports ) {
				$ports[] = 5678;

				return $ports;
			}
		);

		$clean = $this->channel->sanitize_settings( array( 'url' => 'https://8.8.8.8:5678/hook' ) );

		$this->assertSame( array( 'url' => 'https://8.8.8.8:5678/hook' ), $clean );
	}

	public function test_core_filters_can_allow_a_private_address() {
		add_filter( 'http_request_host_is_external', '__return_true' );

		$clean = $this->channel->sanitize_settings( array( 'url' => 'https://192.168.1.10/hook' ) );

		$this->assertSame( array( 'url' => 'https://192.168.1.10/hook' ), $clean );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
	}

	public function test_sanitize_settings_accepts_an_empty_url_silently() {
		$this->assertSame( array( 'url' => '' ), $this->channel->sanitize_settings( array() ) );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( array( 'url' => '' ) ) );
		$this->assertFalse( $this->channel->is_configured( array() ) );
	}

	public function test_the_payload_describes_a_failure() {
		update_option( 'blogname', 'Tom &amp; Jerry' );

		$this->assertSame(
			array(
				'version'  => 1,
				'event'    => 'failure',
				'time'     => '2023-11-14T22:13:20+00:00',
				'site'     => array(
					'name' => 'Tom & Jerry',
					'url'  => home_url( '/' ),
				),
				'email'    => array(
					'error'      => 'SMTP connect() failed.',
					'recipients' => array( 'jane@example.com' ),
					'subject'    => 'Order <#12> & receipt',
				),
				'failures' => 3,
				'log_url'  => admin_url( 'tools.php?page=smtp&tab=log&status=failed' ),
			),
			$this->channel->build_payload( $this->failure_alert() )
		);
	}

	public function test_the_test_payload_has_the_same_keys_with_empty_values() {
		$payload = $this->channel->build_payload( new Alert( Alert::TYPE_TEST ) );
		$failure = $this->channel->build_payload( $this->failure_alert() );

		$this->assertSame( array_keys( $failure ), array_keys( $payload ) );
		$this->assertSame( array_keys( $failure['email'] ), array_keys( $payload['email'] ) );
		$this->assertSame( 'test', $payload['event'] );
		$this->assertSame(
			array(
				'error'      => '',
				'recipients' => array(),
				'subject'    => '',
			),
			$payload['email']
		);
		$this->assertSame( 1, $payload['failures'] );
		$this->assertSame( '', $payload['log_url'] );
	}

	public function test_the_recovery_payload_adds_the_connection() {
		$payload = $this->channel->build_payload( new Alert( Alert::TYPE_RECOVERY, '', array(), '', 1, 1700000000, 'Shop' ) );
		$test    = $this->channel->build_payload( new Alert( Alert::TYPE_TEST ) );

		$this->assertSame( array_merge( array_keys( $test ), array( 'connection' ) ), array_keys( $payload ) );
		$this->assertSame( 'recovery', $payload['event'] );
		$this->assertSame( 'Shop', $payload['connection'] );
		$this->assertSame( $test['email'], $payload['email'] );
		$this->assertSame( '', $payload['log_url'] );
	}

	public function test_send_posts_the_payload_as_json() {
		$alert = $this->failure_alert();

		$this->assertTrue( $this->channel->send( $alert, array( 'url' => self::URL ) ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( self::URL, $this->requests[0]['url'] );

		$args = $this->requests[0]['args'];

		$this->assertSame( 'POST', $args['method'] );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 'application/json; charset=utf-8', $args['headers']['Content-Type'] );
		$this->assertSame( $this->channel->build_payload( $alert ), json_decode( $args['body'], true ) );
	}

	public function test_send_does_nothing_without_a_valid_url() {
		$result = $this->channel->send( $this->failure_alert(), array( 'url' => 'http://example.org/hook' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_webhook_not_configured', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_send_rejects_a_host_with_a_private_ipv6_address() {
		$channel = new class() extends Webhook_Channel {
			protected static function resolve_addresses( string $host ): array {
				return array( '8.8.8.8', 'fd00::1' );
			}
		};

		$result = $channel->send( $this->failure_alert(), array( 'url' => 'https://receiver.example/hook' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_webhook_url_not_allowed', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_send_accepts_a_host_with_only_public_addresses() {
		$channel = new class() extends Webhook_Channel {
			protected static function resolve_addresses( string $host ): array {
				return array( '8.8.8.8' );
			}
		};

		$this->assertTrue( $channel->send( $this->failure_alert(), array( 'url' => 'https://receiver.example/hook' ) ) );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * @dataProvider data_private_ipv4_mapped_ipv6_addresses
	 */
	public function test_send_rejects_a_private_ipv4_mapped_ipv6_address( $ip ) {
		$channel = new class( $ip ) extends Webhook_Channel {
			public static $address;

			public function __construct( string $address ) {
				self::$address = $address;
			}

			protected static function resolve_addresses( string $host ): array {
				return array( '8.8.8.8', self::$address );
			}
		};

		$result = $channel->send( $this->failure_alert(), array( 'url' => 'https://receiver.example/hook' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_webhook_url_not_allowed', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function data_private_ipv4_mapped_ipv6_addresses() {
		return array(
			'dotted loopback' => array( '::ffff:127.0.0.1' ),
			'hex loopback'    => array( '::ffff:7f00:1' ),
			'link-local'      => array( '::ffff:169.254.1.1' ),
		);
	}

	public function test_send_does_nothing_for_an_address_that_is_not_public() {
		$result = $this->channel->send( $this->failure_alert(), array( 'url' => 'https://169.254.1.1/hook' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_webhook_url_not_allowed', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_failed_request_never_shows_the_url() {
		$this->response = $this->response( 500, 'No workflow for ' . self::URL . ' (secret-hook-key)' );

		$result = $this->channel->send( $this->failure_alert(), array( 'url' => self::URL ) );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_webhook_http_error', $result->get_error_code() );
		$this->assertStringContainsString( 'Webhook returned HTTP 500', $result->get_error_message() );
		$this->assertStringNotContainsString( 'secret-hook-key', $result->get_error_message() );
	}

	public function test_an_error_never_shows_the_host() {
		// Some services put the token in the host name, and a connection error names the host.
		$this->response = new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: secret-token.example.net' );

		$result = $this->hostname_channel()->send( $this->failure_alert(), array( 'url' => 'https://Secret-Token.example.net/hook' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'http_request_failed', $result->get_error_code() );
		$this->assertSame( 'cURL error 6: Could not resolve host: [redacted]', $result->get_error_message() );
		$this->assertCount( 1, $this->requests );
	}

	public function test_an_error_never_shows_a_host_label() {
		// A service can return one label of the host, without the rest of it.
		$this->response = $this->response( 400, 'Unknown token: hook-secret-0123456789' );

		$result = $this->hostname_channel()->send( $this->failure_alert(), array( 'url' => 'https://hook-secret-0123456789.example.net/notify' ) );

		$this->assertWPError( $result );
		$this->assertStringNotContainsString( 'hook-secret-0123456789', $result->get_error_message() );
		$this->assertCount( 1, $this->requests );
	}

	public function test_an_error_never_shows_an_uppercase_host_label() {
		$this->response = $this->response( 400, 'Unknown token: HOOK-SECRET-0123456789' );

		$result = $this->hostname_channel()->send( $this->failure_alert(), array( 'url' => 'https://hook-secret-0123456789.example.net/notify' ) );

		$this->assertWPError( $result );
		$this->assertStringNotContainsString( 'HOOK-SECRET-0123456789', $result->get_error_message() );
		$this->assertCount( 1, $this->requests );
	}

	public function test_an_error_keeps_a_word_that_is_a_short_host_label() {
		$this->response = $this->response( 400, 'Unknown api hooks' );

		$result = $this->hostname_channel()->send( $this->failure_alert(), array( 'url' => 'https://api.hooks.example.net/notify' ) );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'Unknown api hooks', $result->get_error_message() );
	}

	public function test_a_long_error_never_shows_part_of_the_host() {
		// The error is cut after 200 characters, which would split a host that is still in it.
		$this->response = $this->response( 400, str_repeat( 'x', 185 ) . ' secret-token.example.net' );

		$result = $this->hostname_channel()->send( $this->failure_alert(), array( 'url' => 'https://secret-token.example.net/hook' ) );

		$this->assertWPError( $result );
		$this->assertStringNotContainsString( 'secret', $result->get_error_message() );
		$this->assertCount( 1, $this->requests );
	}
}
