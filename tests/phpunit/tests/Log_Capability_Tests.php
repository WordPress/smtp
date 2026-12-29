<?php
/**
 * Tests for the Log_Capability class.
 *
 * @package smtp
 */

use WordPress\SMTP\Log_Capability;

class Log_Capability_Tests extends WP_UnitTestCase {

	public function test_the_default_is_manage_options() {
		$this->assertSame( 'manage_options', Log_Capability::get() );
	}

	public function test_the_filter_changes_the_capability() {
		add_filter(
			'smtp_log_capability',
			static function () {
				return 'manage_woocommerce';
			}
		);

		$this->assertSame( 'manage_woocommerce', Log_Capability::get() );
	}

	/**
	 * @dataProvider invalid_values
	 *
	 * @param mixed $value Filtered value.
	 */
	public function test_an_invalid_value_falls_back_to_manage_options( $value ) {
		add_filter(
			'smtp_log_capability',
			static function () use ( $value ) {
				return $value;
			}
		);

		$this->assertSame( 'manage_options', Log_Capability::get() );
	}

	public function invalid_values(): array {
		return array(
			'empty string' => array( '' ),
			'false'        => array( false ),
			'array'        => array( array( 'edit_posts' ) ),
		);
	}

	public function test_can_view_follows_the_filtered_capability() {
		add_filter(
			'smtp_log_capability',
			static function () {
				return 'edit_posts';
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertTrue( Log_Capability::can_view() );
		$this->assertFalse( Log_Capability::can_manage() );
	}

	public function test_administrators_can_view_and_manage() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( Log_Capability::can_view() );
		$this->assertTrue( Log_Capability::can_manage() );
	}
}
