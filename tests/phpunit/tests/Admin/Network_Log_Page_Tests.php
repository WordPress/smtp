<?php
/**
 * Tests for the Network_Log_Page and Network_Log_List_Table classes.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Network_Log_List_Table;
use WordPress\SMTP\Admin\Network_Log_Page;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Network_Log_Page_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	public function set_up() {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		require_once ABSPATH . 'wp-admin/includes/admin.php';
	}

	public function tear_down() {
		unset( $_GET['status'], $_GET['site'] );

		parent::tear_down();
	}

	private function render_page(): string {
		ob_start();
		( new Network_Log_Page( new Log_Repository(), new Provider_Registry() ) )->render_page();

		return (string) ob_get_clean();
	}

	public function test_menu_is_added_under_network_settings() {
		global $_parent_pages;

		$page = new Network_Log_Page( new Log_Repository(), new Provider_Registry() );
		$page->add_hooks();
		$this->assertNotFalse( has_action( 'network_admin_menu', array( $page, 'add_menu' ) ) );

		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		$page->add_menu();

		$this->assertSame( 'settings.php', $_parent_pages[ Network_Log_Page::PAGE_SLUG ] );
	}

	public function test_page_renders_nothing_without_network_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( '', $this->render_page() );
	}

	public function test_page_lists_emails_of_other_sites_with_a_link_to_their_log() {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->create_log_table();
		( new Log_Repository() )->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => 'From the other site',
				'status'    => 'failed',
				'error'     => 'Boom',
				'provider'  => 'smtp',
			)
		);
		restore_current_blog();

		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		$html = $this->render_page();

		$this->assertStringContainsString( 'From the other site', $html );
		$this->assertStringContainsString( esc_url( get_admin_url( $site, 'tools.php?page=smtp&tab=log' ) ), $html );
	}

	public function test_site_filter_limits_the_list() {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->create_log_table();
		restore_current_blog();

		$_GET['site'] = (string) $site;
		$table        = new Network_Log_List_Table( new Log_Repository(), new Provider_Registry() );
		$table->prepare_items();

		$this->assertSame( $site, $table->get_current_site() );
		$this->assertSame( array(), $table->items );
	}
}
