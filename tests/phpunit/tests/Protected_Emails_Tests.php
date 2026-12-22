<?php
/**
 * Tests for the Protected_Emails class.
 *
 * @package smtp
 */

use WordPress\SMTP\Protected_Emails;

class Protected_Emails_Tests extends WP_UnitTestCase {

	/**
	 * @dataProvider data_login_links
	 */
	public function test_an_email_with_a_login_link_is_protected( string $message ) {
		$this->assertTrue( ( new Protected_Emails() )->is_protected( array( 'message' => $message ) ) );
	}

	public function data_login_links(): array {
		return array(
			'password reset'      => array( 'https://example.org/wp-login.php?action=rp&key=abc&login=jane' ),
			'reset in HTML'       => array( '<a href="https://example.org/wp-login.php?action=rp&amp;key=abc">Reset</a>' ),
			'reset action first'  => array( 'https://example.org/wp-login.php?login=jane&action=resetpass' ),
			'key only'            => array( 'https://example.org/custom?key=abc' ),
			'email change'        => array( 'https://example.org/wp-admin/profile.php?newuseremail=abc' ),
			'privacy request'     => array( 'https://example.org/wp-login.php?action=confirmaction&request_id=5&confirm_key=x' ),
			'admin email'         => array( 'https://example.org/wp-admin/options.php?adminhash=abc' ),
			'multisite activate'  => array( 'https://example.org/wp-activate.php?key=abc' ),
			'personal data'       => array( 'https://example.org/wp-content/uploads/wp-personal-data-exports/export.zip' ),
			'network admin email' => array( 'https://example.org/wp-admin/network/settings.php?network_admin_hash=abc' ),
			'recovery mode'       => array( 'https://example.org/wp-login.php?action=enter_recovery_mode&rm_token=abc&rm_key=def' ),
			'encoded redirect'    => array( 'https://track.example.com/?url=https%3A%2F%2Fexample.org%2Fwp-login.php%3Faction%3Drp%26key%3Dabc' ),
			'multisite welcome'   => array( "Username: jane\nPassword: secret\nLog in here: https://example.org/wp-login.php" ),
			'upper case'          => array( 'https://example.org/wp-login.php?ACTION=RP&KEY=abc' ),
		);
	}

	/**
	 * @dataProvider data_plain_emails
	 */
	public function test_other_emails_are_not_protected( $mail_data ) {
		$this->assertFalse( ( new Protected_Emails() )->is_protected( $mail_data ) );
	}

	public function data_plain_emails(): array {
		return array(
			'plain text'           => array( array( 'message' => 'New comment on your post.' ) ),
			'a page link'          => array( array( 'message' => 'Read it at https://example.org/hello-world/?replytocom=3' ) ),
			'a word with key'      => array( array( 'message' => 'The key to success is not in a link.' ) ),
			'no message'           => array( array() ),
			'message not a string' => array( array( 'message' => array( 'key=abc' ) ) ),
		);
	}
}
