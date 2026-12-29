<?php
/**
 * Tests for the Brevo provider.
 *
 * @package smtp
 */

use WordPress\SMTP\Connection_Errors;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Mailer;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Providers\Brevo;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Transport_PHPMailer;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class Brevo_Tests extends WP_UnitTestCase {
	use With_Log_Table;
	use With_PHPMailer;

	/**
	 * Requests sent to Brevo.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Response returned by the send endpoint, or null for an HTTP error.
	 *
	 * @var array|null
	 */
	private $response;

	/**
	 * @var Brevo
	 */
	private $brevo;

	public function set_up() {
		parent::set_up();

		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );
		add_filter( 'pre_http_request', array( $this, 'mock_http' ), 10, 3 );

		$this->create_log_table();

		// Loads the PHPMailer classes before Transport_PHPMailer is autoloaded.
		$this->get_phpmailer();

		$this->brevo    = new Brevo();
		$this->requests = array();
		$this->response = self::response( 201, array( 'messageId' => '<msg-1@smtp-relay.mailin.fr>' ) );
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	public function mock_http( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		if ( Brevo::SEND_URL !== $url || null === $this->response ) {
			return new WP_Error( 'unexpected_request', $url );
		}

		return $this->response;
	}

	private static function response( int $code, $body ): array {
		return array(
			'headers'  => array(),
			'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	private function send( ?callable $prepare = null ) {
		$mailer = new Transport_PHPMailer( false );
		$mailer->setFrom( 'wordpress@example.org', 'My Site' );
		$mailer->addAddress( 'to@example.org', 'Jane' );
		$mailer->Subject = 'Hello';
		$mailer->Body    = 'Body';
		$mailer->Timeout = 15;

		if ( $prepare ) {
			$prepare( $mailer );
		}

		$mailer->set_transport( array( $this->brevo, 'send' ), array( 'brevo_api_key' => 'xkeysib-secret' ), array( 'xkeysib-secret' ) );

		return array( $mailer->send(), $mailer );
	}

	private function get_body(): array {
		return json_decode( $this->requests[0]['args']['body'], true );
	}

	public function test_send_posts_the_email_as_json() {
		list( $sent ) = $this->send();

		$this->assertTrue( $sent );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( Brevo::SEND_URL, $this->requests[0]['url'] );
		$this->assertSame( 'xkeysib-secret', $this->requests[0]['args']['headers']['api-key'] );
		$this->assertSame( 15, $this->requests[0]['args']['timeout'] );

		$body = $this->get_body();
		$this->assertSame(
			array(
				'email' => 'wordpress@example.org',
				'name'  => 'My Site',
			),
			$body['sender']
		);
		$this->assertSame(
			array(
				array(
					'email' => 'to@example.org',
					'name'  => 'Jane',
				),
			),
			$body['to']
		);
		$this->assertSame( 'Hello', $body['subject'] );
		$this->assertSame( 'Body', $body['textContent'] );
		$this->assertArrayNotHasKey( 'htmlContent', $body );
		$this->assertArrayNotHasKey( 'cc', $body );
		$this->assertArrayNotHasKey( 'attachment', $body );
	}

	public function test_email_without_a_to_recipient_uses_the_sender_as_to() {
		list( $sent ) = $this->send(
			static function ( $mailer ) {
				$mailer->clearAddresses();
				$mailer->addBCC( 'hidden@example.org' );
			}
		);

		$this->assertTrue( $sent );

		$body = $this->get_body();
		$this->assertSame(
			array(
				array(
					'email' => 'wordpress@example.org',
					'name'  => 'My Site',
				),
			),
			$body['to']
		);
		$this->assertSame( array( array( 'email' => 'hidden@example.org' ) ), $body['bcc'] );
	}

	public function test_html_email_sends_the_html_and_the_text_version() {
		$this->send(
			static function ( $mailer ) {
				$mailer->isHTML( true );
				$mailer->Body    = '<p>Body</p>';
				$mailer->AltBody = 'Body';
			}
		);

		$body = $this->get_body();
		$this->assertSame( '<p>Body</p>', $body['htmlContent'] );
		$this->assertSame( 'Body', $body['textContent'] );
	}

	public function test_cc_bcc_reply_to_and_headers_are_sent() {
		$this->send(
			static function ( $mailer ) {
				$mailer->addCC( 'cc@example.org' );
				$mailer->addBCC( 'hidden@example.org' );
				$mailer->addReplyTo( 'reply@example.org', 'Support' );
				$mailer->addReplyTo( 'second@example.org' );
				$mailer->addCustomHeader( 'X-Campaign', 'welcome' );
			}
		);

		$body = $this->get_body();
		$this->assertSame( array( array( 'email' => 'cc@example.org' ) ), $body['cc'] );
		$this->assertSame( array( array( 'email' => 'hidden@example.org' ) ), $body['bcc'] );
		$this->assertSame(
			array(
				'email' => 'reply@example.org',
				'name'  => 'Support',
			),
			$body['replyTo'],
			'Brevo accepts a single Reply-To address, the first one is used.'
		);
		$this->assertSame( array( 'X-Campaign' => 'welcome' ), $body['headers'] );
	}

	public function test_attachments_are_sent_base64_encoded() {
		$file = wp_tempnam( 'brevo' );
		file_put_contents( $file, 'file content' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->send(
			static function ( $mailer ) use ( $file ) {
				$mailer->addAttachment( $file, 'report.txt' );
				$mailer->addStringAttachment( 'string content', 'notes.txt' );
			}
		);

		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		$body = $this->get_body();
		$this->assertSame(
			array(
				array(
					'content' => base64_encode( 'file content' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'name'    => 'report.txt',
				),
				array(
					'content' => base64_encode( 'string content' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'name'    => 'notes.txt',
				),
			),
			$body['attachment']
		);
	}

	private function send_directly() {
		$mailer = new Transport_PHPMailer( false );
		$mailer->setFrom( 'wordpress@example.org' );
		$mailer->addAddress( 'to@example.org' );
		$mailer->Body = 'Body';
		$mailer->preSend();

		return $this->brevo->send( $mailer, array( 'brevo_api_key' => 'xkeysib-secret' ) );
	}

	/**
	 * @dataProvider data_connection_errors
	 */
	public function test_only_a_refused_login_is_a_connection_error( $code, $expected ) {
		$this->response = self::response( $code, array() );

		$this->assertSame( $expected, Connection_Errors::is_provider_error( $this->send_directly() ) );
	}

	public function data_connection_errors() {
		return array(
			'login refused' => array( 401, true ),
			'email refused' => array( 400, false ),
		);
	}

	public function test_a_refused_email_fails_with_the_brevo_error() {
		$this->response = self::response(
			400,
			array(
				'code'    => 'invalid_parameter',
				'message' => 'sender is not valid',
			)
		);

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( 'Brevo refused the email (HTTP 400): invalid_parameter: sender is not valid', $mailer->ErrorInfo );
	}

	public function test_a_long_brevo_error_with_markup_is_stripped_and_cut() {
		$this->response = self::response(
			400,
			array(
				'code'    => 'invalid_parameter',
				'message' => '<b>sender is not valid</b> ' . str_repeat( 'x', 300 ),
			)
		);

		list( , $mailer ) = $this->send();

		$expected = substr( 'invalid_parameter: sender is not valid ' . str_repeat( 'x', 300 ), 0, 200 );

		$this->assertStringContainsString( '(HTTP 400): ' . $expected, $mailer->ErrorInfo );
		$this->assertStringNotContainsString( $expected . 'x', $mailer->ErrorInfo );
		$this->assertStringNotContainsString( '<b>', $mailer->ErrorInfo );
	}

	public function test_the_api_key_echoed_by_brevo_is_redacted() {
		$this->response = self::response(
			401,
			array(
				'code'    => 'unauthorized',
				'message' => 'Key not found: xkeysib-secret',
			)
		);

		list( , $mailer ) = $this->send();

		$this->assertStringNotContainsString( 'xkeysib-secret', $mailer->ErrorInfo );
		$this->assertStringContainsString( '[redacted]', $mailer->ErrorInfo );
	}

	public function test_an_api_key_at_the_truncation_boundary_is_redacted() {
		$this->response = self::response( 502, str_repeat( 'x', 190 ) . ' xkeysib-secret' );

		list( , $mailer ) = $this->send();

		// The key is redacted before the message is cut to 200 characters, so no part of it is left.
		$this->assertStringNotContainsString( 'xkeysib', $mailer->ErrorInfo );
		$this->assertStringContainsString( '[redacted', $mailer->ErrorInfo );
	}

	public function test_text_in_another_charset_is_sent_as_utf8() {
		$this->send(
			static function ( $mailer ) {
				$mailer->CharSet  = 'ISO-8859-1';
				$mailer->FromName = mb_convert_encoding( 'José', 'ISO-8859-1', 'UTF-8' );
				$mailer->Subject  = mb_convert_encoding( 'Señal', 'ISO-8859-1', 'UTF-8' );
				$mailer->Body     = mb_convert_encoding( 'Año', 'ISO-8859-1', 'UTF-8' );
			}
		);

		$body = $this->get_body();

		$this->assertSame( 'José', $body['sender']['name'] );
		$this->assertSame( 'Señal', $body['subject'] );
		$this->assertSame( 'Año', $body['textContent'] );
	}

	public function test_an_http_error_is_returned() {
		$this->response = null;

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( Brevo::SEND_URL, $mailer->ErrorInfo );
	}

	public function test_the_mailer_sends_through_brevo_when_brevo_is_the_provider() {
		update_option( Settings::OPTION, array( 'provider' => 'brevo' ) );
		$credentials = new Credentials();
		$credentials->set( 'brevo_api_key', 'xkeysib-secret' );

		$registry = new Provider_Registry();
		$settings = new Settings( $registry, $credentials );
		$this->assertTrue( $settings->is_configured() );

		$phpmailer = new Transport_PHPMailer( true );
		$phpmailer->setFrom( 'wordpress@example.org' );
		$phpmailer->addAddress( 'to@example.org' );
		$phpmailer->Body = 'Body';

		( new Mailer( $settings, $registry, new Delivery_Tracker( $settings ) ) )->configure( $phpmailer );

		$this->assertTrue( $phpmailer->send() );
		$this->assertSame( 'mail', $phpmailer->Mailer, 'The Brevo provider must not switch PHPMailer to SMTP.' );
		$this->assertCount( 1, $this->requests );
	}
}
