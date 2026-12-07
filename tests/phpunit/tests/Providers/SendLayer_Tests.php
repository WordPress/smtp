<?php
/**
 * Tests for the SendLayer provider.
 *
 * @package smtp
 */

use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Providers\SendLayer;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class SendLayer_Tests extends WP_UnitTestCase {
	use With_PHPMailer;

	/**
	 * @var SendLayer
	 */
	private $sendlayer;

	public function set_up() {
		parent::set_up();

		$this->sendlayer = new SendLayer();
	}

	public function test_sendlayer_only_asks_for_the_credentials() {
		$fields = $this->sendlayer->get_provider()['fields'];

		$this->assertSame( array( 'sendlayer_username', 'sendlayer_password' ), array_keys( $fields ) );
		$this->assertSame( 'text', $fields['sendlayer_username']['type'] );
		$this->assertSame( 'SMTP_SENDLAYER_USER', $fields['sendlayer_username']['constant'] );
		$this->assertSame( 'password', $fields['sendlayer_password']['type'] );
		$this->assertSame( 'SMTP_SENDLAYER_PASSWORD', $fields['sendlayer_password']['constant'] );
	}

	public function test_sendlayer_does_not_share_fields_or_constants_with_generic_smtp() {
		$generic   = ( new Provider_Registry() )->get( 'smtp' )['fields'];
		$sendlayer = $this->sendlayer->get_provider()['fields'];

		$this->assertSame( array(), array_intersect_key( $sendlayer, $generic ) );
		$this->assertSame(
			array(),
			array_intersect( array_column( $sendlayer, 'constant' ), array_column( $generic, 'constant' ) )
		);
	}

	public function test_configure_sendlayer_sets_the_server_and_the_credentials() {
		$phpmailer = $this->get_phpmailer();

		$this->sendlayer->configure(
			$phpmailer,
			array(
				'sendlayer_username' => 'user',
				'sendlayer_password' => 'secret',
			)
		);

		$this->assertSame( 'smtp', $phpmailer->Mailer );
		$this->assertSame( 'smtp.sendlayer.net', $phpmailer->Host );
		$this->assertSame( 587, $phpmailer->Port );
		$this->assertSame( 'tls', $phpmailer->SMTPSecure );
		$this->assertTrue( $phpmailer->SMTPAuth );
		$this->assertSame( 'user', $phpmailer->Username );
		$this->assertSame( 'secret', $phpmailer->Password );
	}

	public function test_configure_sendlayer_ignores_the_generic_smtp_values() {
		$phpmailer = $this->get_phpmailer();

		$this->sendlayer->configure(
			$phpmailer,
			array(
				'host'               => 'smtp.example.com',
				'port'               => 25,
				'encryption'         => 'none',
				'auth'               => false,
				'username'           => 'other-user',
				'password'           => 'other-secret',
				'sendlayer_username' => 'user',
				'sendlayer_password' => 'secret',
			)
		);

		$this->assertSame( 'smtp.sendlayer.net', $phpmailer->Host );
		$this->assertSame( 587, $phpmailer->Port );
		$this->assertSame( 'tls', $phpmailer->SMTPSecure );
		$this->assertTrue( $phpmailer->SMTPAuth );
		$this->assertSame( 'user', $phpmailer->Username );
		$this->assertSame( 'secret', $phpmailer->Password );
	}
}
