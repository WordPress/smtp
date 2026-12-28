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
