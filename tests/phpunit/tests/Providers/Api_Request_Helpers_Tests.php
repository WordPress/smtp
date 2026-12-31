<?php
/**
 * Tests for the helpers shared by the API providers.
 *
 * @package smtp
 */

use WordPress\SMTP\Providers\Api_Request_Helpers;

class Api_Request_Helpers_Tests extends WP_UnitTestCase {

	private $harness;

	public function set_up() {
		parent::set_up();

		$this->harness = new class() {
			use Api_Request_Helpers {
				contacts as public;
				read_attachments as public;
				split_multipart as public;
				to_utf8 as public;
				get_error_message as public;
			}
		};

		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
	}

	private function error_message( string $body, ?callable $parse = null ): string {
		return $this->harness::get_error_message(
			array( 'body' => $body ),
			'secret-key',
			$parse ?? static function () {
				return '';
			}
		);
	}

	public function test_contacts_omit_an_empty_name() {
		$this->assertSame(
			array(
				array(
					'email' => 'a@example.org',
					'name'  => 'Ann',
				),
				array( 'email' => 'b@example.org' ),
			),
			$this->harness::contacts( array( array( 'a@example.org', 'Ann' ), array( 'b@example.org', '' ) ) )
		);
	}

	public function test_attachments_are_read_with_name_type_and_base64_content() {
		$mailer = new PHPMailer\PHPMailer\PHPMailer();
		$mailer->addStringAttachment( 'hello', 'a.txt', 'base64', 'text/plain' );

		$this->assertSame(
			array(
				array(
					'name'    => 'a.txt',
					'type'    => 'text/plain',
					'content' => 'aGVsbG8=',
				),
			),
			$this->harness::read_attachments( $mailer, 'smtp_test_attachment' )
		);
	}

	public function test_an_unreadable_attachment_returns_the_error_code_given() {
		$path = wp_tempnam( 'smtp-helpers' );

		$mailer = new PHPMailer\PHPMailer\PHPMailer();
		$mailer->addAttachment( $path, 'gone.txt' );
		unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		$result = $this->harness::read_attachments( $mailer, 'smtp_test_attachment' );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_test_attachment', $result->get_error_code() );
		$this->assertStringContainsString( 'gone.txt', $result->get_error_message() );
	}

	private function split( string $body, string $content_type = 'multipart/mixed; boundary="B1"' ) {
		$mailer              = new PHPMailer\PHPMailer\PHPMailer();
		$mailer->ContentType = $content_type;
		$mailer->Body        = $body;

		return $this->harness::split_multipart( $mailer );
	}

	public function test_a_multipart_body_is_split_into_text_and_html() {
		$body = "Preamble\r\n--B1\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nHello\r\n\r\nJane\r\n"
			. "--B1\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>A=C3=B1o</p>\r\n"
			. "--B1-- \r\nEpilogue";

		foreach ( array( $body, str_replace( "\r\n", "\n", $body ) ) as $source ) {
			$split = $this->split( $source, 'multipart/alternative; boundary="B1"' );

			$this->assertSame( 'text/html', $split->ContentType );
			$this->assertSame( '<p>Año</p>', $split->Body );
			$this->assertSame( "Hello\n\nJane", str_replace( "\r\n", "\n", $split->AltBody ) );
			$this->assertSame( array(), $split->getAttachments() );
		}
	}

	public function test_nested_parts_and_attachments_are_split() {
		$split = $this->split(
			"--B1\nContent-Type: multipart/alternative;\n boundary=B2\n\n"
			. "--B2\n\nPlain\n--B2\nContent-Type: TEXT/HTML; charset=ISO-8859-1\n\n<p>A\xF1o</p>\n--B2--\n"
			. "--B1\nContent-Type: application/pdf; name=\"a.pdf\"\nContent-Transfer-Encoding: BASE64\n\naGVs\nbG8=\n"
			. "--B1\nContent-Type: text/plain\nContent-Disposition: attachment; filename=\"n.txt\"\n\nNote\n"
			. "--B1\nContent-Type: text/plain\nContent-Disposition: attachment\n\nLog\n"
			. "--B1\nContent-Type: text/calendar; method=REQUEST\n\nBEGIN:VCALENDAR\n"
			. "--B1\nContent-Type: application/x-unknown\n\nx\n--B1--"
		);

		$this->assertSame( '<p>Año</p>', $split->Body );
		$this->assertSame( 'Plain', $split->AltBody );
		$this->assertSame( 'UTF-8', $split->CharSet );
		$this->assertSame(
			array(
				array( 'a.pdf', 'application/pdf', 'hello' ),
				array( 'n.txt', 'text/plain', 'Note' ),
				array( 'attachment.txt', 'text/plain', 'Log' ),
				array( 'attachment.ics', 'text/calendar', 'BEGIN:VCALENDAR' ),
				array( 'attachment', 'application/x-unknown', 'x' ),
			),
			array_map(
				static function ( $attachment ) {
					return array( $attachment[2], $attachment[4], $attachment[0] );
				},
				$split->getAttachments()
			)
		);
	}

	/**
	 * @dataProvider data_encoded_file_names
	 */
	public function test_an_encoded_file_name_is_decoded( string $header, string $expected ) {
		$split = $this->split( "--B1\nContent-Type: application/pdf\nContent-Disposition: attachment; {$header}\n\nx\n--B1--" );

		$this->assertSame( $expected, $split->getAttachments()[0][2] );
	}

	public function data_encoded_file_names(): array {
		return array(
			'encoded word'                => array( 'filename="=?UTF-8?B?Y2Fmw6kucGRm?="', 'café.pdf' ),
			'RFC 2231'                    => array( "filename*=UTF-8''caf%C3%A9.pdf", 'café.pdf' ),
			'RFC 2231 in another charset' => array( "filename*=iso-8859-1'fr'caf%E9.pdf", 'café.pdf' ),
			'RFC 2231 after a plain name' => array( "filename=\"cafe.pdf\"; filename*=UTF-8''caf%C3%A9.pdf", 'café.pdf' ),
		);
	}

	public function test_a_multipart_body_without_html_is_sent_as_text() {
		$split = $this->split( "--B1\nContent-Type: text/plain\n\nHello\n--B1--" );

		$this->assertSame( 'text/plain', $split->ContentType );
		$this->assertSame( 'Hello', $split->Body );
	}

	public function test_the_subject_and_the_name_are_converted_with_the_parts() {
		$mailer              = new PHPMailer\PHPMailer\PHPMailer();
		$mailer->CharSet     = 'ISO-8859-1';
		$mailer->Subject     = "A\xF1o";
		$mailer->FromName    = "Jos\xE9";
		$mailer->ContentType = 'multipart/mixed; boundary="B1"';
		$mailer->Body        = "--B1\nContent-Type: text/html; charset=UTF-8\n\n<p>Año</p>\n--B1--";

		$split = $this->harness::split_multipart( $mailer );

		$this->assertSame( array( 'Año', 'José', '<p>Año</p>' ), array( $split->Subject, $split->FromName, $split->Body ) );
	}

	public function test_the_boundary_of_a_custom_header_is_used() {
		$mailer              = new PHPMailer\PHPMailer\PHPMailer();
		$mailer->ContentType = 'multipart/alternative';
		$mailer->Body        = "--B1\nContent-Type: text/html\n\n<p>Hi</p>\n--B1--";
		$mailer->addCustomHeader( 'Content-Type: multipart/alternative; boundary="B1"' );
		$mailer->addCustomHeader( 'X-Test: 1' );

		$split = $this->harness::split_multipart( $mailer );

		$this->assertSame( '<p>Hi</p>', $split->Body );
		$this->assertSame( array( array( 'X-Test', '1' ) ), $split->getCustomHeaders() );
		// The email of PHPMailer is kept, the log and other plugins may still read it.
		$this->assertStringStartsWith( '--B1', $mailer->Body );
		$this->assertCount( 2, $mailer->getCustomHeaders() );
	}

	public function test_a_body_that_can_not_be_split_is_not_changed() {
		$this->assertSame( "--B1\n\nHi", $this->split( "--B1\n\nHi", 'text/plain; boundary="B1"' )->Body );
		$this->assertSame( "Hi\n--\nJane", $this->split( "Hi\n--\nJane", 'multipart/mixed' )->Body );
		$this->assertSame( '<p>Hi</p>', $this->split( '<p>Hi</p>', 'multipart/alternative' )->Body );
		$this->assertSame( 'No parts', $this->split( 'No parts' )->Body );
	}

	public function test_strings_are_converted_to_utf8() {
		$latin = mb_convert_encoding( 'Año', 'ISO-8859-1', 'UTF-8' );

		$this->assertSame( array( 'a' => array( 'Año' ) ), $this->harness::to_utf8( array( 'a' => array( $latin ) ), 'ISO-8859-1' ) );
		$this->assertSame( array( $latin ), $this->harness::to_utf8( array( $latin ), 'x-unknown' ) );
	}

	public function test_a_parsed_message_is_stripped_redacted_and_cut() {
		$message = $this->error_message(
			'{"message":"ignored"}',
			static function () {
				return '<b>Bad key secret-key</b> ' . str_repeat( 'x', 300 );
			}
		);

		$this->assertStringStartsWith( 'Bad key [redacted] xxx', $message );
		$this->assertSame( 200, strlen( $message ) );
	}

	public function test_an_unknown_body_is_returned_without_the_key() {
		$this->assertSame( 'Down: [redacted]', $this->error_message( '<p>Down: secret-key</p>' ) );
		$this->assertSame( '{"other":1}', $this->error_message( '{"other":1}' ) );
	}

	public function test_the_cut_does_not_split_a_multibyte_character() {
		$this->assertSame( str_repeat( 'ñ', 200 ), $this->error_message( str_repeat( 'ñ', 300 ) ) );
	}

	public function test_the_cut_does_not_depend_on_the_encoding_of_the_site() {
		$encoding = mb_internal_encoding();
		mb_internal_encoding( 'ISO-8859-1' );

		try {
			$message = $this->error_message( 'x' . str_repeat( 'ñ', 300 ) );
		} finally {
			mb_internal_encoding( $encoding );
		}

		$this->assertSame( 'x' . str_repeat( 'ñ', 199 ), $message );
	}

	public function test_an_empty_body_has_a_message() {
		$this->assertSame( 'No error message was returned.', $this->error_message( '' ) );
	}
}
