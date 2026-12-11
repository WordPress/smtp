<?php
/**
 * Tests for the Werkmail provider.
 *
 * @package smtp
 */

use WordPress\SMTP\Credentials;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Providers\Werkmail;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class Werkmail_Tests extends WP_UnitTestCase {
	use With_PHPMailer;

	/**
	 * @var Werkmail
	 */
	private $werkmail;

	public function set_up() {
		parent::set_up();

		$this->werkmail = new Werkmail();
	}

	/**
	 * Builds the values the settings screen would pass to configure().
	 *
	 * @param string $port Port as stored, a string because select fields are strings.
	 * @return array
	 */
	private function values( string $port ): array {
		return array(
			'werkmail_port'     => $port,
			'werkmail_username' => 'praxis.abc',
			'werkmail_password' => 'secret',
		);
	}

	public function test_provider_is_registered() {
		$registry = new Provider_Registry();

		$this->assertArrayHasKey( 'werkmail', $registry->get_all() );
		$this->assertContains( 'werkmail', Provider_Registry::BUILT_IN );
		// Adding a provider must not change what a site without settings uses.
		$this->assertSame( 'smtp', $registry->get_default_slug() );
	}

	public function test_provider_needs_a_login_and_no_host_field() {
		$provider = $this->werkmail->get_provider();

		$this->assertSame( 'Werkmail', $provider['label'] );
		// The keys carry the provider prefix: settings are stored by field key, and
		// the bare keys would share the stored credentials of Generic SMTP.
		$this->assertSame( array( 'werkmail_username', 'werkmail_password' ), $provider['required'] );
		$this->assertSame(
			array( 'werkmail_port', 'werkmail_username', 'werkmail_password' ),
			array_keys( $provider['fields'] )
		);
		// The submission endpoint is fixed, so the screen must not ask for it.
		$this->assertArrayNotHasKey( 'host', $provider['fields'] );
		$this->assertSame( 'smtp.werkmail.eu', Werkmail::HOST );
	}

	public function test_provider_declares_the_default_rate_limit() {
		$provider = $this->werkmail->get_provider();

		$this->assertSame( array( 'per_hour' => 500 ), $provider['rate_limits'] );
	}

	public function test_port_options_keep_the_number_outside_the_translated_string() {
		$options = $this->werkmail->get_provider()['fields']['werkmail_port']['options'];

		// PHP turns numeric string keys into integers, so the port keys are ints.
		$this->assertSame( array( 587, 465 ), array_keys( $options ) );
		$this->assertStringStartsWith( '587 (', $options[587] );
		$this->assertStringStartsWith( '465 (', $options[465] );
	}

	public function test_configure_with_starttls() {
		$phpmailer = $this->get_phpmailer();

		$this->werkmail->configure( $phpmailer, $this->values( '587' ) );

		$this->assertSame( 'smtp', $phpmailer->Mailer );
		$this->assertSame( 'smtp.werkmail.eu', $phpmailer->Host );
		$this->assertSame( 587, $phpmailer->Port );
		$this->assertSame( 'tls', $phpmailer->SMTPSecure );
		$this->assertTrue( $phpmailer->SMTPAutoTLS );
		$this->assertTrue( $phpmailer->SMTPAuth );
		$this->assertSame( 'praxis.abc', $phpmailer->Username );
		$this->assertSame( 'secret', $phpmailer->Password );
	}

	public function test_configure_with_implicit_tls() {
		$phpmailer = $this->get_phpmailer();

		$this->werkmail->configure( $phpmailer, $this->values( '465' ) );

		$this->assertSame( 465, $phpmailer->Port );
		$this->assertSame( 'ssl', $phpmailer->SMTPSecure );
		$this->assertFalse( $phpmailer->SMTPAutoTLS );
	}

	public function test_configure_falls_back_to_starttls_for_an_unknown_port() {
		$phpmailer = $this->get_phpmailer();

		$this->werkmail->configure( $phpmailer, $this->values( '25' ) );

		$this->assertSame( 587, $phpmailer->Port );
		$this->assertSame( 'tls', $phpmailer->SMTPSecure );
	}

	/**
	 * The connection must never go out unencrypted, whichever value reaches
	 * configure(). One pass per port keeps the guarantee in one place.
	 */
	public function test_configuration_is_never_sent_unencrypted() {
		foreach ( array( '465', '587', '25' ) as $port ) {
			$phpmailer = $this->get_phpmailer();

			$this->werkmail->configure( $phpmailer, $this->values( $port ) );

			$this->assertContains( $phpmailer->SMTPSecure, array( 'ssl', 'tls' ), 'port ' . $port );
			$this->assertTrue( $phpmailer->SMTPAuth, 'port ' . $port );
		}
	}

	/**
	 * A site that used Generic SMTP keeps its old login after switching to
	 * Werkmail, so the prefixed keys must not read it. Before the prefix this
	 * test failed: the old username and password were sent to smtp.werkmail.eu.
	 */
	public function test_switching_from_generic_smtp_does_not_reuse_its_credentials() {
		$credentials = new Credentials();
		$credentials->set( 'password', 'generic-secret' );
		update_option(
			Settings::OPTION,
			array(
				'provider' => 'smtp',
				'host'     => 'smtp.example.com',
				'port'     => '587',
				'username' => 'generic-user',
			)
		);

		$settings = new Settings( new Provider_Registry(), $credentials );

		// The Generic SMTP connection is complete before the switch.
		$this->assertTrue( $settings->is_configured() );

		update_option(
			Settings::OPTION,
			array_merge(
				(array) get_option( Settings::OPTION ),
				array( 'provider' => 'werkmail' )
			)
		);
		$settings = new Settings( new Provider_Registry(), $credentials );

		$this->assertSame( 'werkmail', $settings->get_provider_slug() );
		// Nothing of the other provider counts as Werkmail configuration.
		$this->assertFalse( $settings->is_configured() );
		$this->assertSame( '', $settings->get( 'werkmail_username' ) );
		$this->assertSame( '', $settings->get( 'werkmail_password' ) );
		// And the old login stays where it belongs.
		$this->assertSame( 'generic-secret', $credentials->get( 'password' ) );
	}
}
