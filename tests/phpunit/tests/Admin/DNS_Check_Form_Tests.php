<?php
/**
 * Tests for the DNS_Check_Form class.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\DNS_Check_Form;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Fake_DNS_Check;

class DNS_Check_Form_Tests extends WP_UnitTestCase {

	/**
	 * @var Fake_DNS_Check
	 */
	private $dns_check;

	/**
	 * @var DNS_Check_Form
	 */
	private $form;

	public function set_up() {
		parent::set_up();

		add_filter(
			'wp_mail_from',
			static function () {
				return 'shop@example.com';
			}
		);

		$registry        = new Provider_Registry();
		$credentials     = new Credentials();
		$connections     = new Connections( $registry, $credentials, new Settings( $registry, $credentials ) );
		$this->dns_check = new Fake_DNS_Check();
		$this->form      = new DNS_Check_Form( $connections, $this->dns_check );
	}

	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_POST['connection'], $_POST['dkim_selector'] );

		parent::tear_down();
	}

	private function request_as( string $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$_REQUEST['_wpnonce'] = wp_create_nonce( DNS_Check_Form::ACTION );
	}

	private function run_handler(): string {
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( $location );
			}
		);

		try {
			$this->form->handle();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		return '';
	}

	private function render(): string {
		ob_start();
		$this->form->render();

		return ob_get_clean();
	}

	private function store_connection() {
		Connections::store_settings(
			'shop',
			array(
				'host'       => 'smtp.example.org',
				'auth'       => false,
				'from_email' => 'shop@example.org',
			)
		);
	}

	public function test_add_hooks_registers_the_admin_post_action() {
		$this->form->add_hooks();

		$this->assertSame( 10, has_action( 'admin_post_smtp_check_dns', array( $this->form, 'handle' ) ) );
	}

	public function test_handle_rejects_a_missing_nonce() {
		$this->request_as( 'administrator' );
		unset( $_REQUEST['_wpnonce'] );

		$this->expectException( WPDieException::class );
		$this->form->handle();
	}

	public function test_handle_rejects_users_without_the_capability() {
		$this->request_as( 'editor' );

		try {
			$this->form->handle();
			$this->fail( 'The request was not rejected.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), $this->dns_check->lookups );
		}
	}

	public function test_the_results_are_shown_once() {
		$this->request_as( 'administrator' );
		$_POST['dkim_selector'] = 'mail';

		$this->dns_check->records = array(
			'TXT example.com'                 => array( 'v=spf1 ~all' ),
			'TXT mail._domainkey.example.com' => array( 'p=MIGf' ),
		);

		$this->assertStringContainsString( 'tab=test#smtp-dns', $this->run_handler() );

		$html = $this->render();
		$this->assertStringContainsString( 'Results for example.com', $html );
		$this->assertStringContainsString( 'v=spf1 ~all', $html );
		$this->assertStringContainsString( '<code>v=spf1 ~all</code>', $html );
		$this->assertStringNotContainsString( 'MIGf', $html );
		$this->assertStringContainsString( 'published at mail._domainkey.example.com', $html );
		$this->assertStringContainsString( 'TXT record named _dmarc.example.com', $html );
		$this->assertStringContainsString( 'value="mail"', $html );
		$this->assertStringContainsString( 'Missing', $html );

		$this->assertStringNotContainsString( 'Results for', $this->render() );
	}

	public function test_dns_records_are_escaped() {
		$this->request_as( 'administrator' );
		$this->dns_check->records = array( 'TXT example.com' => array( 'v=spf1 <script>alert(1)</script>' ) );
		$this->run_handler();

		$html = $this->render();
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_an_error_is_shown() {
		$this->request_as( 'administrator' );
		$_POST['dkim_selector'] = 'not valid';
		$this->run_handler();

		$html = $this->render();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( '<thead>', $html );
	}

	public function test_the_domain_of_the_chosen_connection_is_checked() {
		$this->store_connection();
		$this->request_as( 'administrator' );
		$_POST['connection'] = 'shop';
		$this->run_handler();

		$this->assertContains( 'TXT example.org', $this->dns_check->lookups );
		$this->assertStringContainsString( 'Results for example.org', $this->render() );
	}

	public function test_an_incomplete_connection_says_that_the_default_one_is_used() {
		$this->store_connection();
		$this->request_as( 'administrator' );
		$_POST['connection'] = 'shop';
		$this->run_handler();
		$this->assertStringNotContainsString( 'This connection is not complete', $this->render() );

		Connections::store_settings( 'shop', array( 'from_email' => 'shop@example.org' ) );
		$this->run_handler();

		$output = $this->render();
		$this->assertStringContainsString( 'This connection is not complete', $output );
		$this->assertStringContainsString( 'Results for example.com', $output );
	}

	public function test_an_unknown_connection_checks_the_default_one() {
		$this->request_as( 'administrator' );
		$_POST['connection'] = 'nope';
		$this->run_handler();

		$this->assertContains( 'TXT example.com', $this->dns_check->lookups );
	}

	public function test_the_connection_field_needs_several_connections() {
		$this->request_as( 'administrator' );
		$this->assertStringNotContainsString( 'smtp-dns-connection', $this->render() );

		$this->store_connection();
		$this->assertStringContainsString( 'smtp-dns-connection', $this->render() );
	}
}
