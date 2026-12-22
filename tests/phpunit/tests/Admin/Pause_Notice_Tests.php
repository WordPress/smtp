<?php
/**
 * Tests for the Pause_Notice class.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Pause_Notice;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Pause;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;

class Pause_Notice_Tests extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function get_tracker(): Delivery_Tracker {
		return new Delivery_Tracker( new Settings( new Provider_Registry(), new Credentials() ) );
	}

	private function render( ?Pause $pause = null, ?Delivery_Tracker $tracker = null ): string {
		ob_start();
		( new Pause_Notice( $pause ?? new Pause(), $tracker ?? $this->get_tracker() ) )->render();

		return ob_get_clean();
	}

	public function test_add_hooks_registers_the_notice() {
		$notice = new Pause_Notice( new Pause(), $this->get_tracker() );
		$notice->add_hooks();

		$this->assertSame( 10, has_action( 'admin_notices', array( $notice, 'render' ) ) );
	}

	public function test_no_notice_when_sending_is_not_paused() {
		$this->assertSame( '', $this->render() );
	}

	public function test_the_notice_links_to_the_setting_and_can_not_be_dismissed() {
		update_option( Pause::OPTION, '1' );

		$html = $this->render();

		$this->assertStringContainsString( 'all outgoing email is paused', $html );
		$this->assertStringContainsString( 'tab=settings#smtp-pause-sending', $html );
		$this->assertStringNotContainsString( 'is-dismissible', $html );
		$this->assertStringNotContainsString( 'replaces the WordPress mailer', $html );
	}

	public function test_the_notice_names_the_constant() {
		define( 'SMTP_TESTS_PAUSE_NOTICE', true );

		$html = $this->render( new Pause( null, 'SMTP_TESTS_PAUSE_NOTICE' ) );

		$this->assertStringContainsString( '<code>SMTP_PAUSE_SENDING</code>', $html );
		$this->assertStringNotContainsString( 'Change this setting', $html );
	}

	public function test_the_notice_warns_when_another_plugin_replaces_wp_mail() {
		update_option( Pause::OPTION, '1' );

		$tracker = new class( new Settings( new Provider_Registry(), new Credentials() ) ) extends Delivery_Tracker {
			public function get_wp_mail_owner(): string {
				return '<b>FluentSMTP</b>';
			}
		};

		$html = $this->render( null, $tracker );

		$this->assertStringContainsString( '&lt;b&gt;FluentSMTP&lt;/b&gt; replaces the WordPress mailer', $html );
	}

	public function test_users_without_access_do_not_see_the_notice() {
		update_option( Pause::OPTION, '1' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->render() );
	}
}
