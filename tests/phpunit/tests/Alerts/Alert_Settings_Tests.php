<?php
/**
 * Tests for the Alert_Settings class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;

class Alert_Settings_Tests extends WP_UnitTestCase {

	/**
	 * @var Alert_Settings
	 */
	private $settings;

	/**
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * @var Fake_Channel
	 */
	private $fake;

	public function set_up() {
		parent::set_up();

		$this->fake = new Fake_Channel();
		add_filter(
			'smtp_alert_channels',
			function () {
				return array( $this->fake );
			}
		);

		$this->credentials = new Credentials();
		$this->settings    = new Alert_Settings( new Alert_Channel_Registry(), $this->credentials );
	}

	public function test_alerts_are_disabled_by_default() {
		$this->assertFalse( $this->settings->is_enabled() );
		$this->assertFalse( $this->settings->is_channel_enabled( 'fake' ) );
		$this->assertSame( array(), $this->settings->get_active_channels() );
	}

	public function test_switching_a_channel_on_enables_alerts() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'enabled' => '1' ) ) ) );

		$this->assertTrue( $this->settings->is_enabled() );
		$this->assertTrue( $this->settings->is_channel_enabled( 'fake' ) );
	}

	public function test_a_channel_that_no_longer_exists_disables_alerts() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'removed' => array( 'enabled' => '1' ) ) ) );

		$this->assertFalse( $this->settings->is_enabled() );
		$this->assertFalse( $this->settings->is_channel_enabled( 'removed' ) );
	}

	public function test_the_legacy_single_channel_counts_as_switched_on() {
		update_option( Alert_Settings::OPTION, array( 'channel' => 'fake' ) );

		$this->assertTrue( $this->settings->is_enabled() );
		$this->assertTrue( $this->settings->is_channel_enabled( 'fake' ) );
	}

	public function test_a_saved_switch_wins_over_the_legacy_channel() {
		update_option(
			Alert_Settings::OPTION,
			array(
				'channel'  => 'fake',
				'channels' => array( 'fake' => array( 'enabled' => '0' ) ),
			)
		);

		$this->assertFalse( $this->settings->is_channel_enabled( 'fake' ) );
	}

	public function test_sanitize_stores_secrets_in_the_credentials() {
		$clean = $this->settings->sanitize(
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => '1',
						'room'    => ' #alerts ',
						'token'   => 'secret-token',
					),
				),
			)
		);

		$this->assertSame(
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => '1',
						'room'    => '#alerts',
					),
				),
			),
			$clean
		);
		$this->assertSame( 'secret-token', $this->credentials->get( 'alert_fake_token' ) );
	}

	public function test_an_empty_secret_keeps_the_saved_one() {
		$this->credentials->set( 'alert_fake_token', 'saved-token' );

		$this->settings->sanitize( array( 'channels' => array( 'fake' => array( 'token' => '' ) ) ) );

		$this->assertSame( 'saved-token', $this->credentials->get( 'alert_fake_token' ) );
	}

	public function test_a_secret_is_removed_when_asked() {
		$this->credentials->set( 'alert_fake_token', 'saved-token' );

		$clean = $this->settings->sanitize(
			array(
				'channels' => array(
					'fake' => array(
						'token'          => '',
						'remove_secrets' => array( 'token' => '1' ),
					),
				),
			)
		);

		$this->assertSame( '', $this->credentials->get( 'alert_fake_token' ) );
		$this->assertArrayNotHasKey( 'remove_secrets', $clean['channels']['fake'] );
	}

	public function test_a_new_secret_wins_over_its_removal() {
		$this->credentials->set( 'alert_fake_token', 'saved-token' );

		$this->settings->sanitize(
			array(
				'channels' => array(
					'fake' => array(
						'token'          => 'new-token',
						'remove_secrets' => array( 'token' => '1' ),
					),
				),
			)
		);

		$this->assertSame( 'new-token', $this->credentials->get( 'alert_fake_token' ) );
	}

	public function test_sanitize_ignores_unknown_channels_and_malformed_input() {
		$this->assertSame(
			array(
				'channels' => array(
					'fake' => array(
						'enabled' => '0',
						'room'    => '',
					),
				),
			),
			$this->settings->sanitize(
				array(
					'channels' => array(
						'unknown' => array( 'enabled' => '1' ),
						'fake'    => array( 'room' => array( 'not', 'a', 'string' ) ),
					),
				)
			)
		);

		$this->assertSame( array( 'channels' ), array_keys( $this->settings->sanitize( 'not an array' ) ) );
	}

	public function test_get_channel_values_resolves_secrets() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'room' => '#alerts' ) ) ) );
		$this->credentials->set( 'alert_fake_token', 'secret-token' );

		$this->assertSame(
			array(
				'room'  => '#alerts',
				'token' => 'secret-token',
			),
			$this->settings->get_channel_values( $this->fake )
		);
	}

	public function test_secrets_are_never_written_to_the_settings_option() {
		update_option(
			Alert_Settings::OPTION,
			$this->settings->sanitize( array( 'channels' => array( 'fake' => array( 'token' => 'secret-token' ) ) ) )
		);

		$this->assertStringNotContainsString( 'secret-token', maybe_serialize( get_option( Alert_Settings::OPTION ) ) );
	}

	public function test_an_active_channel_must_be_switched_on_and_configured() {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'enabled' => '1' ) ) ) );
		$this->assertSame( array(), $this->settings->get_active_channels() );

		$this->credentials->set( 'alert_fake_token', 'secret-token' );
		$this->assertSame( array( 'fake' => $this->fake ), $this->settings->get_active_channels() );

		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'fake' => array( 'enabled' => '0' ) ) ) );
		$this->assertSame( array(), $this->settings->get_active_channels() );
	}

	public function test_several_channels_can_be_active_at_once() {
		$other = new Fake_Channel( 'other' );
		add_filter(
			'smtp_alert_channels',
			function ( $channels ) use ( $other ) {
				$channels[] = $other;
				return $channels;
			}
		);
		$this->credentials->set( 'alert_fake_token', 'secret-token' );
		$this->credentials->set( 'alert_other_token', 'other-token' );

		$clean = $this->settings->sanitize(
			array(
				'channels' => array(
					'fake'  => array( 'enabled' => '1' ),
					'other' => array( 'enabled' => '1' ),
				),
			)
		);
		update_option( Alert_Settings::OPTION, $clean );

		$this->assertSame( array( 'fake', 'other' ), array_keys( $this->settings->get_active_channels() ) );
	}

	public function test_sanitize_drops_the_legacy_channel_and_saves_a_switch_for_every_channel() {
		$clean = $this->settings->sanitize( array( 'channel' => 'fake' ) );

		$this->assertArrayNotHasKey( 'channel', $clean );
		$this->assertSame( '0', $clean['channels']['fake']['enabled'] );
	}

	public function test_switching_a_channel_off_keeps_its_fields() {
		$clean = $this->settings->sanitize(
			array(
				'channels' => array( 'fake' => array( 'room' => '#alerts' ) ),
			)
		);

		$this->assertSame( '#alerts', $clean['channels']['fake']['room'] );
		$this->assertSame( '0', $clean['channels']['fake']['enabled'] );
	}
}
