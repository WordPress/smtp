<?php
/**
 * Tests for the SendLayer provider.
 *
 * @package smtp
 */

use WordPress\SMTP\Connection_Errors;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Mailer;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Providers\SendLayer;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Transport_PHPMailer;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class SendLayer_Tests extends WP_UnitTestCase {
	use With_Log_Table;
	use With_PHPMailer;

	/**
	 * Requests sent to SendLayer.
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
	 * @var SendLayer
	 */
	private $sendlayer;

	public function set_up() {
		parent::set_up();

		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );
		add_filter( 'pre_http_request', array( $this, 'mock_http' ), 10, 3 );

		$this->create_log_table();

		// Loads the PHPMailer classes before Transport_PHPMailer is autoloaded.
		$this->get_phpmailer();

		$this->sendlayer = new SendLayer();
		$this->requests  = array();
		$this->response  = self::response( 200, array( 'MessageID' => '8912e59e-ec88-bcd6-45dd-0012fe223ab6' ) );
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	public function mock_http( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		if ( SendLayer::SEND_URL !== $url || null === $this->response ) {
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

		$mailer->set_transport( array( $this->sendlayer, 'send' ), array( 'sendlayer_api_key' => 'sl-secret-key' ), array( 'sl-secret-key' ) );

		return array( $mailer->send(), $mailer );
	}

	private function get_body(): array {
		return json_decode( $this->requests[0]['args']['body'], true );
	}

	public function test_send_posts_the_email_as_json() {
		list( $sent ) = $this->send();

		$this->assertTrue( $sent );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( SendLayer::SEND_URL, $this->requests[0]['url'] );
		$this->assertSame( 'Bearer sl-secret-key', $this->requests[0]['args']['headers']['Authorization'] );
		$this->assertSame( 15, $this->requests[0]['args']['timeout'] );

		$body = $this->get_body();
		$this->assertSame(
			array(
				'email' => 'wordpress@example.org',
				'name'  => 'My Site',
			),
			$body['From']
		);
		$this->assertSame(
			array(
				array(
					'email' => 'to@example.org',
					'name'  => 'Jane',
				),
			),
			$body['To']
		);
		$this->assertSame( 'Hello', $body['Subject'] );
		$this->assertSame( 'Text', $body['ContentType'] );
		$this->assertSame( 'Body', $body['PlainContent'] );
		$this->assertArrayNotHasKey( 'HTMLContent', $body );
		$this->assertArrayNotHasKey( 'CC', $body );
		$this->assertArrayNotHasKey( 'Attachments', $body );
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
			$body['To']
		);
		$this->assertSame( array( array( 'email' => 'hidden@example.org' ) ), $body['BCC'] );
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
		$this->assertSame( 'HTML', $body['ContentType'] );
		$this->assertSame( '<p>Body</p>', $body['HTMLContent'] );
		$this->assertSame( 'Body', $body['PlainContent'] );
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
		$this->assertSame( array( array( 'email' => 'cc@example.org' ) ), $body['CC'] );
		$this->assertSame( array( array( 'email' => 'hidden@example.org' ) ), $body['BCC'] );
		$this->assertSame(
			array(
				array(
					'email' => 'reply@example.org',
					'name'  => 'Support',
				),
				array( 'email' => 'second@example.org' ),
			),
			$body['ReplyTo']
		);
		$this->assertSame( array( 'X-Campaign' => 'welcome' ), $body['Headers'] );
	}

	public function test_attachments_are_sent_base64_encoded() {
		$file = wp_tempnam( 'sendlayer' );
		file_put_contents( $file, 'file content' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->send(
			static function ( $mailer ) use ( $file ) {
				$mailer->addAttachment( $file, 'report.txt', 'base64', 'text/plain' );
				$mailer->addStringAttachment( 'string content', 'notes.unknown' );
			}
		);

		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		$body = $this->get_body();
		$this->assertSame(
			array(
				array(
					'Content'     => base64_encode( 'file content' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Type'        => 'text/plain',
					'Filename'    => 'report.txt',
					'Disposition' => 'attachment',
				),
				array(
					'Content'     => base64_encode( 'string content' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Type'        => 'application/octet-stream',
					'Filename'    => 'notes.unknown',
					'Disposition' => 'attachment',
				),
			),
			$body['Attachments']
		);
	}

	public function test_inline_images_are_sent_as_regular_attachments() {
		$this->send(
			static function ( $mailer ) {
				$mailer->isHTML( true );
				$mailer->Body = '<img src="cid:logo">';
				$mailer->addStringEmbeddedImage( 'png bytes', 'logo', 'logo.png', 'base64', 'image/png' );
			}
		);

		$this->assertSame(
			array(
				array(
					'Content'     => base64_encode( 'png bytes' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Type'        => 'image/png',
					'Filename'    => 'logo.png',
					'Disposition' => 'attachment',
				),
			),
			$this->get_body()['Attachments']
		);
	}

	public function test_an_unreadable_attachment_fails_without_a_request() {
		list( $sent, $mailer ) = $this->send(
			static function ( $mailer ) {
				$file = wp_tempnam( 'sendlayer' );
				$mailer->addAttachment( $file, 'gone.txt' );
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		);

		$this->assertFalse( $sent );
		$this->assertCount( 0, $this->requests );
		$this->assertStringContainsString( 'Could not read the attachment gone.txt.', $mailer->ErrorInfo );
	}

	private function send_directly() {
		$mailer = new Transport_PHPMailer( false );
		$mailer->setFrom( 'wordpress@example.org' );
		$mailer->addAddress( 'to@example.org' );
		$mailer->Body = 'Body';
		$mailer->preSend();

		return $this->sendlayer->send( $mailer, array( 'sendlayer_api_key' => 'sl-secret-key' ) );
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

	public function test_a_refused_email_fails_with_the_sendlayer_errors() {
		$this->response = self::response(
			422,
			array(
				'Errors' => array(
					array(
						'Code'    => 32,
						'Message' => 'Domain is not activated',
					),
					array(
						'Code'    => 19,
						'Message' => 'Recipient email address is invalid',
					),
				),
			)
		);

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( 'SendLayer refused the email (HTTP 422): 32: Domain is not activated; 19: Recipient email address is invalid', $mailer->ErrorInfo );
	}

	public function test_the_api_key_echoed_in_a_sendlayer_error_is_redacted() {
		$this->response = self::response(
			401,
			array(
				'Errors' => array(
					array(
						'Code'    => 13,
						'Message' => 'Invalid SenderAPIKey sl-secret-key',
					),
				),
			)
		);

		list( , $mailer ) = $this->send();

		$this->assertStringNotContainsString( 'sl-secret-key', $mailer->ErrorInfo );
		$this->assertStringContainsString( '13: Invalid SenderAPIKey [redacted]', $mailer->ErrorInfo );
	}

	public function test_an_api_key_at_the_truncation_boundary_is_redacted() {
		$this->response = self::response( 502, str_repeat( 'x', 190 ) . ' sl-secret-key' );

		list( , $mailer ) = $this->send();

		// The key is redacted before the message is cut to 200 characters, so no part of it is left.
		$this->assertStringNotContainsString( 'sl-secret', $mailer->ErrorInfo );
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

		$this->assertSame( 'José', $body['From']['name'] );
		$this->assertSame( 'Señal', $body['Subject'] );
		$this->assertSame( 'Año', $body['PlainContent'] );
	}

	public function test_an_http_error_is_returned() {
		$this->response = null;

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( SendLayer::SEND_URL, $mailer->ErrorInfo );
	}

	public function test_the_mailer_sends_through_sendlayer_when_sendlayer_is_the_provider() {
		update_option( Settings::OPTION, array( 'provider' => 'sendlayer' ) );
		$credentials = new Credentials();
		$credentials->set( 'sendlayer_api_key', 'sl-secret-key' );

		$registry = new Provider_Registry();
		$settings = new Settings( $registry, $credentials );
		$this->assertTrue( $settings->is_configured() );

		$phpmailer = new Transport_PHPMailer( true );
		$phpmailer->setFrom( 'wordpress@example.org' );
		$phpmailer->addAddress( 'to@example.org' );
		$phpmailer->Body = 'Body';

		( new Mailer( $settings, $registry, new Delivery_Tracker( $settings ) ) )->configure( $phpmailer );

		$this->assertTrue( $phpmailer->send() );
		$this->assertSame( 'mail', $phpmailer->Mailer, 'The SendLayer provider must not switch PHPMailer to SMTP.' );
		$this->assertCount( 1, $this->requests );
	}

	public function test_the_provider_is_not_configured_without_an_api_key() {
		update_option( Settings::OPTION, array( 'provider' => 'sendlayer' ) );

		$this->assertFalse( ( new Settings( new Provider_Registry(), new Credentials() ) )->is_configured() );
	}
}
