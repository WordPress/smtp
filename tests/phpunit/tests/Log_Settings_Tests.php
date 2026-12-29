<?php
/**
 * Tests for the Log_Settings class.
 *
 * @package smtp
 */

use WordPress\SMTP\Log_Settings;

class Log_Settings_Tests extends WP_UnitTestCase {

	public function test_defaults_to_thirty_days() {
		$settings = new Log_Settings();

		$this->assertSame( 30, $settings->get_configured_days() );
		$this->assertSame( 30, $settings->get_retention_days() );
		$this->assertSame( 'default', $settings->get_source() );
	}

	public function test_uses_the_saved_value() {
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$settings = new Log_Settings();

		$this->assertSame( 90, $settings->get_retention_days() );
		$this->assertSame( 'database', $settings->get_source() );
	}

	public function test_zero_is_a_valid_saved_value() {
		update_option( Log_Settings::OPTION, array( 'retention_days' => 0 ) );

		$this->assertSame( 0, ( new Log_Settings() )->get_retention_days() );
	}

	public function test_a_constant_wins_over_the_saved_value_and_locks_the_field() {
		define( 'SMTP_TESTS_LOG_RETENTION_LOCKED', 7 );
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$settings = new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_LOCKED' );

		$this->assertTrue( $settings->is_locked() );
		$this->assertSame( 7, $settings->get_retention_days() );
		$this->assertSame( 'constant', $settings->get_source() );
	}

	/**
	 * @dataProvider data_invalid_constants
	 */
	public function test_an_invalid_constant_falls_back_to_the_default( string $name, $value ) {
		define( $name, $value );

		$settings = new Log_Settings( $name );

		$this->assertTrue( $settings->is_locked() );
		$this->assertSame( 30, $settings->get_configured_days() );
	}

	public function data_invalid_constants(): array {
		return array(
			'negative' => array( 'SMTP_TESTS_LOG_RETENTION_NEGATIVE', -1 ),
			'text'     => array( 'SMTP_TESTS_LOG_RETENTION_TEXT', 'abc' ),
			'decimal'  => array( 'SMTP_TESTS_LOG_RETENTION_DECIMAL', 1.5 ),
			'empty'    => array( 'SMTP_TESTS_LOG_RETENTION_EMPTY', '' ),
			'boolean'  => array( 'SMTP_TESTS_LOG_RETENTION_BOOLEAN', true ),
		);
	}

	public function test_a_numeric_string_constant_is_accepted() {
		define( 'SMTP_TESTS_LOG_RETENTION_STRING', '14' );

		$this->assertSame( 14, ( new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_STRING' ) )->get_configured_days() );
	}

	public function test_a_zero_constant_keeps_entries_forever() {
		define( 'SMTP_TESTS_LOG_RETENTION_ZERO', 0 );

		$this->assertSame( 0, ( new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_ZERO' ) )->get_configured_days() );
	}

	public function test_update_autoloads_the_option_like_the_settings_form() {
		( new Log_Settings() )->update( 60 );

		$this->assertArrayHasKey( Log_Settings::OPTION, wp_load_alloptions() );
	}

	public function test_the_filter_runs_last() {
		define( 'SMTP_TESTS_LOG_RETENTION_FILTERED', 7 );
		add_filter(
			'smtp_log_retention_days',
			static function ( $days ) {
				return $days + 1;
			}
		);

		$settings = new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_FILTERED' );

		$this->assertSame( 7, $settings->get_configured_days() );
		$this->assertSame( 8, $settings->get_retention_days() );
	}

	public function test_sanitize_keeps_a_valid_number() {
		$this->assertSame( array( 'retention_days' => 45 ), ( new Log_Settings() )->sanitize( array( 'retention_days' => '45' ) ) );
		$this->assertSame( array( 'retention_days' => 0 ), ( new Log_Settings() )->sanitize( array( 'retention_days' => '0' ) ) );
	}

	/**
	 * @dataProvider invalid_values
	 */
	public function test_sanitize_resets_an_invalid_value_to_the_default( $value ) {
		require_once ABSPATH . 'wp-admin/includes/template.php';

		$result = ( new Log_Settings() )->sanitize( array( 'retention_days' => $value ) );

		$this->assertSame( array( 'retention_days' => 30 ), $result );
		$this->assertNotEmpty( get_settings_errors( Log_Settings::OPTION ) );
	}

	public function invalid_values() {
		return array(
			'negative'  => array( '-5' ),
			'text'      => array( 'abc' ),
			'decimal'   => array( '1.5' ),
			'empty'     => array( '' ),
			'too large' => array( '123456' ),
			'array'     => array( array( '1' ) ),
		);
	}

	public function test_sanitize_never_saves_a_value_defined_by_a_constant() {
		define( 'SMTP_TESTS_LOG_RETENTION_NOSAVE', 7 );
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$result = ( new Log_Settings( 'SMTP_TESTS_LOG_RETENTION_NOSAVE' ) )->sanitize( array( 'retention_days' => '5' ) );

		$this->assertSame( array( 'retention_days' => 90 ), $result );
	}

	public function test_sanitize_keeps_the_saved_value_when_the_field_was_not_submitted() {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		// The errors of the other tests stay in this global.
		$GLOBALS['wp_settings_errors'] = array();
		update_option( Log_Settings::OPTION, array( 'retention_days' => 90 ) );

		$this->assertSame( array( 'retention_days' => 90 ), ( new Log_Settings() )->sanitize( null ) );
		$this->assertSame( array(), get_settings_errors( Log_Settings::OPTION ) );
	}

	public function test_update_saves_the_number_of_days() {
		( new Log_Settings() )->update( 14 );

		$this->assertSame( array( 'retention_days' => 14 ), get_option( Log_Settings::OPTION ) );
	}
}
