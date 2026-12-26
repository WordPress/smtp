<?php
/**
 * Tests for the Network_Log_Page and Network_Log_List_Table classes.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Log_Actions;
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

	public function test_page_has_no_delete_controls() {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->create_log_table();
		( new Log_Repository() )->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => 'Keep me',
				'status'    => 'sent',
				'error'     => '',
				'provider'  => 'smtp',
			)
		);
		restore_current_blog();

		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		$html = $this->render_page();

		$this->assertStringContainsString( 'Keep me', $html );
		$this->assertStringNotContainsString( Log_Actions::DELETE_ACTION, $html );
		$this->assertStringNotContainsString( Log_Actions::CLEAR_ACTION, $html );
		$this->assertStringNotContainsString( 'name="email[]"', $html );
		$this->assertStringNotContainsString( 'cb-select-all', $html );
		$this->assertStringNotContainsString( 'name="action"', $html );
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

	public function test_site_filter_can_not_reach_a_site_of_another_network() {
		$other_network = self::factory()->network->create();
		$other_site    = self::factory()->blog->create( array( 'network_id' => $other_network ) );
		switch_to_blog( $other_site );
		$this->create_log_table();
		( new Log_Repository() )->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => 'Another network',
				'status'    => 'sent',
				'error'     => '',
				'provider'  => 'smtp',
			)
		);
		restore_current_blog();

		$_GET['site'] = (string) $other_site;
		$table        = new Network_Log_List_Table( new Log_Repository(), new Provider_Registry() );
		$table->prepare_items();

		$this->assertSame( array(), $table->items );
	}

	public function test_site_filter_can_not_reach_an_archived_site() {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->create_log_table();
		( new Log_Repository() )->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => 'Archived site',
				'status'    => 'sent',
				'error'     => '',
				'provider'  => 'smtp',
			)
		);
		restore_current_blog();
		update_blog_status( $site, 'archived', 1 );

		$_GET['site'] = (string) $site;
		$table        = new Network_Log_List_Table( new Log_Repository(), new Provider_Registry() );
		$table->prepare_items();

		$this->assertSame( array(), $table->items );
	}

	public function test_site_select_keeps_every_site_when_one_is_filtered() {
		$first  = self::factory()->blog->create( array( 'title' => 'First site' ) );
		$second = self::factory()->blog->create( array( 'title' => 'Second site' ) );
		foreach ( array( $first, $second ) as $id ) {
			switch_to_blog( $id );
			$this->create_log_table();
			restore_current_blog();
		}

		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		$_GET['site'] = (string) $first;

		$html = $this->render_page();

		$this->assertStringContainsString( 'First site', $html );
		$this->assertStringContainsString( 'Second site', $html );
	}

	public function test_site_filter_keeps_the_selected_status() {
		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
		$_GET['status'] = 'failed';

		$this->assertMatchesRegularExpression( '/<input type="hidden" name="status" value="failed"/', $this->render_page() );

		$_GET['status'] = 'bogus';

		$this->assertStringNotContainsString( 'name="status"', $this->render_page() );
	}

	public function test_sites_without_a_log_do_not_use_up_the_site_limit() {
		// Only the row of each site is needed, without its tables.
		remove_action( 'wp_initialize_site', 'wp_initialize_site', 10 );
		for ( $i = 0; $i < Log_Repository::NETWORK_SITE_LIMIT; $i++ ) {
			wp_insert_site(
				array(
					'domain'     => 'example.org',
					'path'       => "/empty-{$i}/",
					'network_id' => get_current_network_id(),
				)
			);
		}
		add_action( 'wp_initialize_site', 'wp_initialize_site', 10, 2 );

		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->create_log_table();
		restore_current_blog();

		$table = new Network_Log_List_Table( new Log_Repository(), new Provider_Registry() );

		$this->assertArrayHasKey( $site, $table->get_all_tables() );
		$this->assertFalse( $table->is_over_site_limit() );
	}

	public function test_notice_tells_when_more_sites_have_a_log_than_the_screen_reads() {
		$admin = self::factory()->user->create();
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		$this->assertStringNotContainsString( 'notice-warning', $this->render_page() );

		$repository = $this->getMockBuilder( Log_Repository::class )->onlyMethods( array( 'get_network_tables', 'get_network_items', 'count_network' ) )->getMock();
		$repository->method( 'get_network_tables' )->willReturn( array_fill( 1, Log_Repository::NETWORK_SITE_LIMIT + 1, 'unused' ) );
		$repository->method( 'get_network_items' )->willReturn( array() );

		ob_start();
		( new Network_Log_Page( $repository, new Provider_Registry() ) )->render_page();

		$this->assertStringContainsString( 'Only the first 100 of them by site ID are listed.', (string) ob_get_clean() );
	}
}
