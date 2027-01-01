<?php
/**
 * Tests for the Connection_Errors class.
 *
 * @package smtp
 */

use WordPress\SMTP\Connection_Errors;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class Connection_Errors_Tests extends WP_UnitTestCase {
	use With_PHPMailer;

	private $previous;

	public function set_up() {
		parent::set_up();

		$this->previous       = $GLOBALS['phpmailer'] ?? null;
		$GLOBALS['phpmailer'] = $this->get_phpmailer(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	public function tear_down() {
		$GLOBALS['phpmailer'] = $this->previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		parent::tear_down();
	}

	/**
	 * @dataProvider data_messages
	 */
	public function test_connection_and_login_messages_are_recognized( $key, $expected ) {
		$message = $GLOBALS['phpmailer']->getTranslations()[ $key ] . ' More details.';

		$this->assertSame( $expected, Connection_Errors::is_mail_error( new WP_Error( 'wp_mail_failed', $message ) ) );
	}

	public function data_messages() {
		return array(
			'login refused'     => array( 'authenticate', true ),
			'host unreachable'  => array( 'connect_host', true ),
			'connect failed'    => array( 'smtp_connect_failed', true ),
			'recipient refused' => array( 'recipients_failed', false ),
			'sender refused'    => array( 'from_failed', false ),
			'invalid address'   => array( 'invalid_address', false ),
			'message refused'   => array( 'data_not_accepted', false ),
		);
	}

	public function test_the_exception_code_of_a_provider_is_recognized() {
		$error = new WP_Error( 'wp_mail_failed', 'Any text', array( 'phpmailer_exception_code' => Connection_Errors::EXCEPTION_CODE ) );

		$this->assertTrue( Connection_Errors::is_mail_error( $error ) );
	}

	public function test_an_error_without_phpmailer_is_not_a_connection_error() {
		$GLOBALS['phpmailer'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertFalse( Connection_Errors::is_mail_error( new WP_Error( 'wp_mail_failed', 'Any text' ) ) );
	}

	public function test_provider_errors() {
		$this->assertTrue( Connection_Errors::is_provider_error( new WP_Error( 'http_request_failed', 'Timeout' ) ) );
		$this->assertTrue( Connection_Errors::is_provider_error( new WP_Error( 'any', 'Login', array( 'connection_error' => true ) ) ) );
		$this->assertFalse( Connection_Errors::is_provider_error( new WP_Error( 'any', 'Refused', array( 'connection_error' => false ) ) ) );
		$this->assertFalse( Connection_Errors::is_provider_error( new WP_Error( 'any', 'Refused' ) ) );
		$this->assertFalse( Connection_Errors::is_provider_error( false ) );
	}
}
