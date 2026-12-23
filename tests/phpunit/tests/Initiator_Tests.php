<?php
/**
 * Tests for the Initiator class.
 *
 * @package smtp
 */

use WordPress\SMTP\Initiator;

class Initiator_Tests extends WP_UnitTestCase {

	/**
	 * @var Initiator
	 */
	private $initiator;

	/**
	 * Theme folders before a test registered one.
	 *
	 * @var string[]
	 */
	private $original_theme_directories;

	/**
	 * Plugin real paths before a test added one.
	 *
	 * @var string[]
	 */
	private $original_plugin_paths;

	/**
	 * Folder a test registered as a theme folder, removed afterwards.
	 *
	 * @var string
	 */
	private $extra_theme_root = '';

	public function set_up() {
		parent::set_up();

		$this->initiator                  = new Initiator();
		$this->original_theme_directories = $GLOBALS['wp_theme_directories'];
		$this->original_plugin_paths      = $GLOBALS['wp_plugin_paths'];
	}

	public function tear_down() {
		$GLOBALS['wp_theme_directories'] = $this->original_theme_directories;
		$GLOBALS['wp_plugin_paths']      = $this->original_plugin_paths;

		if ( '' !== $this->extra_theme_root && is_dir( $this->extra_theme_root ) ) {
			rmdir( $this->extra_theme_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- An empty folder this test created.
		}

		parent::tear_down();
	}

	/**
	 * Returns a call stack in which `wp_mail()` is called from `$caller`, which was called from the
	 * files that follow, as `debug_backtrace()` lists it (innermost frame first).
	 *
	 * @param string ...$files Files, from the one that called `wp_mail()` outwards.
	 */
	private function trace( string ...$files ): array {
		$trace = array(
			array(
				'file'     => ABSPATH . WPINC . '/class-wp-hook.php',
				'function' => 'log_success',
				'class'    => 'WordPress\SMTP\Logger',
			),
			array(
				'file'     => ABSPATH . WPINC . '/plugin.php',
				'function' => 'apply_filters',
				'class'    => 'WP_Hook',
			),
			array(
				'file'     => ABSPATH . WPINC . '/pluggable.php',
				'function' => 'do_action',
			),
		);

		foreach ( $files as $index => $file ) {
			$trace[] = array(
				'file'     => $file,
				'function' => 0 === $index ? 'wp_mail' : 'caller_' . $index,
			);
		}

		return $trace;
	}

	private function core_file( string $file = 'user.php' ): string {
		return ABSPATH . WPINC . '/' . $file;
	}

	public function test_an_email_sent_by_a_plugin_is_credited_to_its_folder() {
		$this->assertSame(
			'plugin:woocommerce',
			$this->initiator->from_trace( $this->trace( WP_PLUGIN_DIR . '/woocommerce/includes/emails/class-wc-email.php' ) )
		);
	}

	public function test_a_single_file_plugin_is_credited_to_its_file() {
		$this->assertSame( 'plugin:hello.php', $this->initiator->from_trace( $this->trace( WP_PLUGIN_DIR . '/hello.php' ) ) );
	}

	public function test_an_email_sent_by_a_must_use_plugin() {
		$this->assertSame( 'mu-plugin:notify.php', $this->initiator->from_trace( $this->trace( WPMU_PLUGIN_DIR . '/notify.php' ) ) );
	}

	public function test_an_email_sent_by_a_theme() {
		$this->assertSame(
			'theme:my-theme',
			$this->initiator->from_trace( $this->trace( get_theme_root() . '/my-theme/inc/contact.php' ) )
		);
	}

	public function test_an_email_sent_by_wordpress_alone_is_credited_to_core() {
		$this->assertSame(
			Initiator::CORE,
			$this->initiator->from_trace( $this->trace( $this->core_file(), ABSPATH . 'wp-login.php' ) )
		);
	}

	public function test_an_email_wordpress_sends_on_behalf_of_a_plugin_keeps_both() {
		$this->assertSame(
			'core|plugin:my-membership',
			$this->initiator->from_trace(
				$this->trace(
					$this->core_file( 'pluggable.php' ),
					$this->core_file( 'class-wp-hook.php' ),
					$this->core_file( 'user.php' ),
					WP_PLUGIN_DIR . '/my-membership/src/register.php',
					ABSPATH . 'wp-admin/admin-post.php'
				)
			)
		);
	}

	public function test_the_nearest_wp_mail_frame_is_used_for_a_nested_email() {
		// A listener of an email sent by plugin A sends another email, from plugin B.
		$trace = array_merge(
			$this->trace( WP_PLUGIN_DIR . '/plugin-b/listener.php', $this->core_file( 'class-wp-hook.php' ) ),
			array(
				array(
					'file'     => $this->core_file( 'pluggable.php' ),
					'function' => 'do_action',
				),
				array(
					'file'     => WP_PLUGIN_DIR . '/plugin-a/send.php',
					'function' => 'wp_mail',
				),
			)
		);

		$this->assertSame( 'plugin:plugin-b', $this->initiator->from_trace( $trace ) );
	}

	public function test_a_wp_mail_method_of_a_class_is_not_taken_for_the_function() {
		$trace = array(
			array(
				'file'     => WP_PLUGIN_DIR . '/queue/worker.php',
				'function' => 'wp_mail',
				'class'    => 'Some_Queue',
			),
		);

		$this->assertSame( Initiator::UNKNOWN, $this->initiator->from_trace( $trace ) );
	}

	public function test_a_trace_without_wp_mail_is_unknown() {
		$this->assertSame( Initiator::UNKNOWN, $this->initiator->from_trace( array() ) );
	}

	public function test_files_that_belong_to_nothing_known_are_skipped() {
		$this->assertSame(
			'plugin:my-plugin',
			$this->initiator->from_trace( $this->trace( '/usr/share/php/vendor/lib.php', WP_PLUGIN_DIR . '/my-plugin/my-plugin.php' ) )
		);
		$this->assertSame( Initiator::UNKNOWN, $this->initiator->from_trace( $this->trace( '/usr/share/php/vendor/lib.php' ) ) );
	}

	public function test_a_plugin_folder_that_is_a_symbolic_link_is_found_by_its_real_path() {
		// WordPress records the real path of each plugin folder that is a symbolic link.
		$GLOBALS['wp_plugin_paths'][ wp_normalize_path( WP_PLUGIN_DIR . '/linked-plugin' ) ] = '/srv/code/linked-plugin';

		$this->assertSame( 'plugin:linked-plugin', $this->initiator->get_file_key( '/srv/code/linked-plugin/includes/mail.php' ) );
	}

	public function test_a_theme_folder_added_with_register_theme_directory_is_found() {
		$this->extra_theme_root = get_temp_dir() . 'smtp-initiator-themes-' . wp_generate_password( 6, false );
		wp_mkdir_p( $this->extra_theme_root );

		$this->assertTrue( register_theme_directory( $this->extra_theme_root ) );
		$this->assertSame( 'theme:bundled-theme', $this->initiator->get_file_key( $this->extra_theme_root . '/bundled-theme/functions.php' ) );
	}

	public function test_wordpress_files_are_core() {
		foreach ( array( $this->core_file(), ABSPATH . 'wp-admin/includes/user.php', ABSPATH . 'wp-login.php' ) as $file ) {
			$this->assertSame( Initiator::CORE, $this->initiator->get_file_key( $file ), $file );
		}
	}

	public function test_a_file_outside_wordpress_is_not_core() {
		$this->assertSame( '', $this->initiator->get_file_key( '/usr/share/php/vendor/lib.php' ) );
		$this->assertSame( '', $this->initiator->get_file_key( WP_CONTENT_DIR . '/object-cache.php' ) );
	}

	public function test_labels_of_core_and_unknown() {
		$this->assertSame( 'WordPress core', $this->initiator->get_label( 'core' ) );
		$this->assertSame( 'Unknown', $this->initiator->get_label( 'unknown' ) );
		$this->assertSame( '', $this->initiator->get_label( '' ) );
	}

	public function test_an_installed_plugin_is_labelled_with_its_name() {
		$folder = basename( dirname( WP_SMTP_MAIN_FILE ) );

		$this->assertSame( 'SMTP', $this->initiator->get_label( 'plugin:' . $folder ) );
		$this->assertSame( 'WordPress core, via SMTP', $this->initiator->get_label( 'core|plugin:' . $folder ) );
	}

	public function test_a_plugin_that_is_not_installed_is_labelled_with_its_folder() {
		$this->assertSame( 'removed-plugin', $this->initiator->get_label( 'plugin:removed-plugin' ) );
	}

	public function test_a_theme_is_labelled_with_its_name() {
		$theme = wp_get_theme();

		$this->assertSame( $theme->get( 'Name' ) . ' (theme)', $this->initiator->get_label( 'theme:' . $theme->get_stylesheet() ) );
		$this->assertSame( 'gone-theme (theme)', $this->initiator->get_label( 'theme:gone-theme' ) );
	}

	public function test_a_must_use_plugin_without_a_header_is_labelled_with_its_file() {
		$this->assertSame( 'notify.php (must-use plugin)', $this->initiator->get_label( 'mu-plugin:notify.php' ) );
	}

	public function test_a_key_set_by_a_filter_is_shown_as_it_is() {
		$this->assertSame( 'Newsletter queue', $this->initiator->get_label( 'Newsletter queue' ) );
		$this->assertSame( 'plugin:', $this->initiator->get_label( 'plugin:' ) );
	}

	public function test_detect_finds_the_caller_of_wp_mail() {
		$found = '';
		$check = function () use ( &$found ) {
			$found = $this->initiator->detect();
		};
		add_action( 'wp_mail_succeeded', $check );
		add_action( 'wp_mail_failed', $check );

		wp_mail( 'to@example.org', 'Hi', 'Body' );

		// This test file is inside the plugin folder.
		$this->assertSame( 'plugin:' . basename( dirname( WP_SMTP_MAIN_FILE ) ), $found );
	}
}
