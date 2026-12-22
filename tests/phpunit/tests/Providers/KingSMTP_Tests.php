<?php
/**
 * Tests for the KingSMTP provider.
 *
 * @package smtp
 */

use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Mailer;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Providers\KingSMTP;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Transport_PHPMailer;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class KingSMTP_Tests extends WP_UnitTestCase {
	use With_Log_Table;
	use With_PHPMailer;

	/**
	 * Requests sent to KingSMTP.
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
	 * @var KingSMTP
	 */
	private $kingsmtp;

	public function set_up() {
		parent::set_up();

		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );
		add_filter( 'pre_http_request', array( $this, 'mock_http' ), 10, 3 );

		$this->create_log_table();

		// Loads the PHPMailer classes before Transport_PHPMailer is autoloaded.
		$this->get_phpmailer();

		$this->kingsmtp = new KingSMTP();
		$this->requests = array();
		$this->response = self::response(
			200,
			array(
				'status' => 'success',
				'data'   => array(
					'message_id' => 'c0ffee@example.org',
					'messages'   => array(
						'to@example.org' => array(
							'id'    => 1,
							'token' => 'abcdef',
						),
					),
				),
			)
		);
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	public function mock_http( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		if ( KingSMTP::SEND_URL !== $url || null === $this->response ) {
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

	private static function error( string $code, string $message, array $data = array() ): array {
		return self::response(
			200,
			array(
				'status' => 'error',
				'data'   => array_merge(
					array(
						'code'    => $code,
						'message' => $message,
					),
					$data
				),
			)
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

		$mailer->set_transport( array( $this->kingsmtp, 'send' ), array( 'kingsmtp_api_key' => 'ks-secret-key' ), array( 'ks-secret-key' ) );

		return array( $mailer->send(), $mailer );
	}

	private function get_body(): array {
		return json_decode( $this->requests[0]['args']['body'], true );
	}

	private function get_raw(): string {
		return base64_decode( $this->get_body()['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	private function get_raw_headers(): string {
		return explode( "\r\n\r\n", $this->get_raw(), 2 )[0];
	}

	public function test_send_posts_the_raw_email() {
		list( $sent ) = $this->send();

		$this->assertTrue( $sent );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( KingSMTP::SEND_URL, $this->requests[0]['url'] );
		$this->assertSame( 'ks-secret-key', $this->requests[0]['args']['headers']['X-Server-API-Key'] );
		$this->assertSame( 15, $this->requests[0]['args']['timeout'] );

		$body = $this->get_body();
		$this->assertSame( array( 'mail_from', 'rcpt_to', 'data' ), array_keys( $body ) );
		$this->assertSame( 'wordpress@example.org', $body['mail_from'] );
		$this->assertSame( array( 'to@example.org' ), $body['rcpt_to'] );

		$headers = $this->get_raw_headers();
		$this->assertStringContainsString( 'From: My Site <wordpress@example.org>', $headers );
		$this->assertStringContainsString( 'To: Jane <to@example.org>', $headers );
		$this->assertStringContainsString( 'Subject: Hello', $headers );
		$this->assertStringContainsString( 'Body', explode( "\r\n\r\n", $this->get_raw(), 2 )[1] );
	}

	public function test_the_api_key_is_not_part_of_the_request_body() {
		$this->send();

		$this->assertStringNotContainsString( 'ks-secret-key', $this->requests[0]['args']['body'] );
		$this->assertStringNotContainsString( 'ks-secret-key', $this->get_raw() );
	}

	public function test_every_recipient_is_sent_once() {
		$this->send(
			static function ( $mailer ) {
				$mailer->addAddress( 'second@example.org' );
				$mailer->addCC( 'cc@example.org', 'Copy' );
				$mailer->addBCC( 'hidden@example.org' );
			}
		);

		$this->assertSame(
			array( 'to@example.org', 'second@example.org', 'cc@example.org', 'hidden@example.org' ),
			$this->get_body()['rcpt_to']
		);
		$this->assertStringContainsString( 'Cc: Copy <cc@example.org>', $this->get_raw_headers() );
	}

	public function test_hidden_recipients_are_not_in_the_message() {
		$this->send(
			static function ( $mailer ) {
				// Enough addresses for PHPMailer to fold the Bcc header over several lines.
				for ( $i = 1; $i <= 40; $i++ ) {
					$mailer->addBCC( "hidden{$i}@example.org", "Hidden person {$i}" );
				}
				$mailer->addCustomHeader( 'X-Campaign', 'welcome' );
			}
		);

		$raw = $this->get_raw();
		$this->assertCount( 41, $this->get_body()['rcpt_to'] );
		$this->assertDoesNotMatchRegularExpression( '/^Bcc:/mi', $raw );
		$this->assertStringNotContainsString( 'hidden', $raw );
		$this->assertStringNotContainsString( 'Hidden person', $raw );

		// The headers around it are kept.
		$headers = $this->get_raw_headers();
		$this->assertStringContainsString( 'To: Jane <to@example.org>', $headers );
		$this->assertStringContainsString( 'Subject: Hello', $headers );
		$this->assertStringContainsString( 'X-Campaign: welcome', $headers );
	}

	/**
	 * @dataProvider data_bcc_headers
	 */
	public function test_the_bcc_header_is_removed_wherever_it_is( string $message, string $expected ) {
		$mailer = $this->getMockBuilder( Transport_PHPMailer::class )->onlyMethods( array( 'getSentMIMEMessage' ) )->getMock();
		$mailer->method( 'getSentMIMEMessage' )->willReturn( $message );

		$this->kingsmtp->send( $mailer, array( 'kingsmtp_api_key' => 'ks-secret-key' ) );

		$this->assertSame( $expected, $this->get_raw() );
	}

	public function data_bcc_headers(): array {
		return array(
			'line feeds only'    => array( "To: a@example.org\nBcc: b@example.org\nSubject: Hi\n\nBody\n", "To: a@example.org\r\nSubject: Hi\r\n\r\nBody\r\n" ),
			'folded'             => array( "Bcc: b@example.org,\r\n c@example.org,\r\n\td@example.org\r\nSubject: Hi\r\n\r\nBody", "Subject: Hi\r\n\r\nBody" ),
			'last header'        => array( "Subject: Hi\r\nBcc: b@example.org\r\n\r\nBody", "Subject: Hi\r\n\r\nBody" ),
			'text in the body'   => array( "Subject: Hi\r\n\r\nBcc: not a header\r\n", "Subject: Hi\r\n\r\nBcc: not a header\r\n" ),
			'no hidden contacts' => array( "Subject: Hi\r\nX-Bcc: kept\r\n\r\nBody", "Subject: Hi\r\nX-Bcc: kept\r\n\r\nBody" ),
		);
	}

	public function test_reply_to_and_custom_headers_are_sent() {
		$this->send(
			static function ( $mailer ) {
				$mailer->addReplyTo( 'reply@example.org', 'Support' );
				$mailer->addReplyTo( 'second@example.org' );
				$mailer->addCustomHeader( 'X-Campaign', 'welcome' );
			}
		);

		$headers = $this->get_raw_headers();
		$this->assertStringContainsString( 'Reply-To: Support <reply@example.org>, second@example.org', $headers );
		$this->assertStringContainsString( 'X-Campaign: welcome', $headers );
	}

	public function test_html_text_attachments_and_inline_images_are_sent() {
		$this->send(
			static function ( $mailer ) {
				$mailer->isHTML( true );
				$mailer->Body    = '<p>Body <img src="cid:logo"></p>';
				$mailer->AltBody = 'Plain version';
				$mailer->addStringEmbeddedImage( 'png bytes', 'logo', 'logo.png', 'base64', 'image/png' );
				$mailer->addStringAttachment( 'file content', 'report.txt', 'base64', 'text/plain' );
			}
		);

		$raw = $this->get_raw();
		$this->assertStringContainsString( 'Content-Type: text/html', $raw );
		$this->assertStringContainsString( 'Plain version', $raw );
		$this->assertStringContainsString( 'Content-ID: <logo>', $raw );
		$this->assertStringContainsString( 'Content-Disposition: attachment; filename=report.txt', $raw );
		$this->assertStringContainsString( base64_encode( 'file content' ), $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public function test_every_line_ends_with_crlf() {
		$this->send(
			static function ( $mailer ) {
				$mailer->Body = "First\nSecond\r\nThird";
			}
		);

		$this->assertDoesNotMatchRegularExpression( '/(?<!\r)\n|\r(?!\n)/', $this->get_raw() );
	}

	public function test_a_refused_email_fails_although_the_http_status_is_200() {
		$this->response = self::error( 'UnauthenticatedFromAddress', 'The From address is not authorised to send mail from this server' );

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( 'KingSMTP refused the email (HTTP 200): The From address is not authorised to send mail from this server', $mailer->ErrorInfo );
	}

	public function test_the_api_key_repeated_by_an_invalid_key_error_is_not_shown() {
		$this->response = self::error( 'InvalidServerAPIKey', 'The API token provided in X-Server-API-Key was not valid.', array( 'token' => 'ks-secret-key' ) );

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringNotContainsString( 'ks-secret-key', $mailer->ErrorInfo );
		$this->assertStringContainsString( 'The API token provided in X-Server-API-Key was not valid.', $mailer->ErrorInfo );
	}

	public function test_an_api_key_at_the_truncation_boundary_is_redacted() {
		$this->response = self::response( 502, str_repeat( 'x', 190 ) . ' ks-secret-key' );

		list( , $mailer ) = $this->send();

		// The key is redacted before the message is cut to 200 characters, so no part of it is left.
		$this->assertStringNotContainsString( 'ks-secret', $mailer->ErrorInfo );
		$this->assertStringContainsString( '[redacted', $mailer->ErrorInfo );
	}

	/**
	 * @dataProvider data_unexpected_responses
	 */
	public function test_an_unexpected_response_is_not_a_sent_email( int $code, $body, string $expected ) {
		$this->response = self::response( $code, $body );

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( $expected, $mailer->ErrorInfo );
	}

	public function data_unexpected_responses(): array {
		return array(
			'maintenance page'  => array( 503, '<html><body>Service unavailable</body></html>', 'KingSMTP refused the email (HTTP 503): Service unavailable' ),
			'HTML with 200'     => array( 200, '<html><body>Hello</body></html>', 'KingSMTP refused the email (HTTP 200): Hello' ),
			'empty body'        => array( 200, '', 'KingSMTP refused the email (HTTP 200): No error message was returned.' ),
			'success with 500'  => array( 500, array( 'status' => 'success' ), 'KingSMTP refused the email (HTTP 500)' ),
			'JSON without data' => array( 200, 'null', 'KingSMTP refused the email (HTTP 200): null' ),
		);
	}

	public function test_an_http_error_is_returned() {
		$this->response = null;

		list( $sent, $mailer ) = $this->send();

		$this->assertFalse( $sent );
		$this->assertStringContainsString( KingSMTP::SEND_URL, $mailer->ErrorInfo );
	}

	public function test_the_mailer_sends_through_kingsmtp_when_kingsmtp_is_the_provider() {
		update_option( Settings::OPTION, array( 'provider' => 'kingsmtp' ) );
		$credentials = new Credentials();
		$credentials->set( 'kingsmtp_api_key', 'ks-secret-key' );

		$registry = new Provider_Registry();
		$settings = new Settings( $registry, $credentials );
		$this->assertTrue( $settings->is_configured() );

		$phpmailer = new Transport_PHPMailer( true );
		$phpmailer->setFrom( 'wordpress@example.org' );
		$phpmailer->addAddress( 'to@example.org' );
		$phpmailer->Body = 'Body';

		( new Mailer( $settings, $registry, new Delivery_Tracker( $settings ) ) )->configure( $phpmailer );

		$this->assertTrue( $phpmailer->send() );
		$this->assertSame( 'mail', $phpmailer->Mailer, 'The KingSMTP provider must not switch PHPMailer to SMTP.' );
		$this->assertCount( 1, $this->requests );
	}

	public function test_the_provider_is_not_configured_without_an_api_key() {
		update_option( Settings::OPTION, array( 'provider' => 'kingsmtp' ) );

		$this->assertFalse( ( new Settings( new Provider_Registry(), new Credentials() ) )->is_configured() );
	}
}
