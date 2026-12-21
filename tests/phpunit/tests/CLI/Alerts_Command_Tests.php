<?php
/**
 * Tests for the CLI Alerts_Command class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\CLI\Alerts_Command;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;

require_once TESTS_PLUGIN_DIR . '/tests/phpunit/utils/wp-cli-stub.php';

class Alerts_Command_Tests extends WP_UnitTestCase {

	const SLACK_URL = 'https://hooks.slack.com/services/T000/B000/secret-part';

	/**
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * @var Alert_Settings
	 */
	private $settings;

	public function set_up() {
		parent::set_up();

		WP_CLI::reset();

		$this->credentials = new Credentials();
		$this->settings    = new Alert_Settings( new Alert_Channel_Registry(), $this->credentials );
	}

	public function tear_down() {
		$GLOBALS['wp_settings_errors'] = array();

		parent::tear_down();
	}

	private function command( string $stdin = '' ): Alerts_Command {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- An in-memory stream, not a file.
		$input = fopen( 'php://memory', 'r+' );
		fwrite( $input, $stdin );
		// phpcs:enable WordPress.WP.AlternativeFunctions
		rewind( $input );

		return new Alerts_Command( $this->settings, $input );
	}

	private function run_set( array $args, string $stdin = '', array $assoc_args = array() ) {
		$this->command( $stdin )->set( $args, $assoc_args );
	}

	private function assert_set_fails( array $args, string $message, string $stdin = '', array $assoc_args = array() ): string {
		$before  = get_option( Alert_Settings::OPTION );
		$secrets = get_option( Credentials::OPTION );
		$error   = '';

		try {
			$this->run_set( $args, $stdin, $assoc_args );
			$this->fail( 'Expected the command to fail.' );
		} catch ( RuntimeException $exception ) {
			$error = $exception->getMessage();
			$this->assertStringContainsString( $message, $error );
		}

		$this->assertSame( $before, get_option( Alert_Settings::OPTION ), 'Nothing should be saved.' );
		$this->assertSame( $secrets, get_option( Credentials::OPTION ), 'No secret should change.' );

		return $error;
	}

	private function slack_secret(): string {
		return $this->credentials->get( Alert_Settings::get_secret_key( 'slack', 'webhook_url' ) );
	}

	private function add_locked_channel() {
		defined( 'SMTP_TESTS_CLI_ALERT_ROOM' ) || define( 'SMTP_TESTS_CLI_ALERT_ROOM', '#from-constant' );
		defined( 'SMTP_TESTS_CLI_ALERT_TOKEN' ) || define( 'SMTP_TESTS_CLI_ALERT_TOKEN', 'from-constant' );

		add_filter(
			'smtp_alert_channels',
			static function ( $channels ) {
				$channels[] = new Fake_Channel(
					'fake',
					array(
						'room'  => 'SMTP_TESTS_CLI_ALERT_ROOM',
						'token' => 'SMTP_TESTS_CLI_ALERT_TOKEN',
					)
				);

				return $channels;
			}
		);
	}

	public function test_set_saves_a_field_and_keeps_the_other_channels() {
		$this->credentials->set( Alert_Settings::get_secret_key( 'slack', 'webhook_url' ), self::SLACK_URL );
		update_option(
			Alert_Settings::OPTION,
			array(
				'channels' => array(
					'slack'    => array( 'enabled' => '1' ),
					'telegram' => array(
						'enabled' => '0',
						'chat_id' => '@old_chat',
					),
				),
			)
		);

		$this->run_set( array( 'telegram', 'chat_id=@new_chat' ) );

		$this->assertSame( '@new_chat', $this->settings->get_channel_values( $this->settings->get_registry()->get( 'telegram' ) )['chat_id'] );
		$this->assertFalse( $this->settings->is_channel_enabled( 'telegram' ) );
		$this->assertTrue( $this->settings->is_channel_enabled( 'slack' ) );
		$this->assertSame( self::SLACK_URL, $this->slack_secret() );
		$this->assertSame( array( 'Alert settings saved.' ), WP_CLI::$successes );
	}

	public function test_set_keeps_the_legacy_channel_switched_on() {
		update_option( Alert_Settings::OPTION, array( 'channel' => 'slack' ) );

		$this->run_set( array( 'telegram', 'chat_id=@new_chat' ) );

		$this->assertTrue( $this->settings->is_channel_enabled( 'slack' ) );
		$this->assertSame( 'slack', get_option( Alert_Settings::OPTION )['channel'] );
		$this->assertArrayNotHasKey( 'slack', get_option( Alert_Settings::OPTION )['channels'] );
	}

	public function test_enable_and_disable_switch_the_channel() {
		$this->run_set( array( 'telegram' ), '', array( 'enable' => true ) );
		$this->assertTrue( $this->settings->is_channel_enabled( 'telegram' ) );

		$this->run_set( array( 'telegram' ), '', array( 'disable' => true ) );
		$this->assertFalse( $this->settings->is_channel_enabled( 'telegram' ) );
	}

	public function test_enable_and_disable_together_fail() {
		$this->assert_set_fails(
			array( 'telegram' ),
			'Use either --enable or --disable.',
			'',
			array(
				'enable'  => true,
				'disable' => true,
			)
		);
	}

	public function test_a_channel_switched_on_without_its_settings_gives_a_warning() {
		$this->run_set( array( 'slack' ), '', array( 'enable' => true ) );

		$this->assertCount( 1, WP_CLI::$warnings );
		$this->assertStringContainsString( 'missing required settings', WP_CLI::$warnings[0] );
	}

	public function test_a_secret_is_read_from_stdin() {
		$this->run_set( array( 'slack', 'webhook_url=-' ), self::SLACK_URL . "\n", array( 'enable' => true ) );

		$this->assertSame( self::SLACK_URL, $this->slack_secret() );
		$this->assertSame( array(), WP_CLI::$warnings );
		$this->assertStringNotContainsString( 'secret-part', (string) wp_json_encode( get_option( Alert_Settings::OPTION ) ) );
	}

	public function test_a_secret_cannot_be_passed_as_an_argument() {
		$error = $this->assert_set_fails( array( 'slack', 'webhook_url=' . self::SLACK_URL ), 'Secrets cannot be passed as arguments.' );

		$this->assertStringNotContainsString( 'secret-part', $error );
	}

	public function test_an_empty_secret_on_stdin_fails() {
		$this->assert_set_fails( array( 'slack', 'webhook_url=-' ), 'No password received on STDIN.' );
	}

	public function test_an_invalid_value_fails_and_saves_nothing() {
		$this->assert_set_fails( array( 'telegram', 'chat_id=not a chat', 'bot_token=-' ), 'Invalid value for "chat_id". Nothing was saved.', "123:abc\n" );
	}

	public function test_an_invalid_secret_fails_and_saves_nothing() {
		$error = $this->assert_set_fails( array( 'slack', 'webhook_url=-' ), 'Invalid value for "webhook_url". Nothing was saved.', "https://example.com/secret-part\n" );

		$this->assertStringNotContainsString( 'secret-part', $error );
	}

	public function test_an_unknown_channel_fails() {
		$this->assert_set_fails( array( 'pager', 'url=x' ), 'Unknown alert channel "pager". Available channels: slack,' );
	}

	public function test_an_unknown_setting_fails() {
		$this->assert_set_fails( array( 'telegram', 'room=x' ), 'Unknown setting "room" for the channel "telegram". Available settings: bot_token, chat_id.' );
	}

	public function test_nothing_to_change_fails() {
		$this->assert_set_fails( array( 'telegram' ), 'Nothing to change.' );
	}

	public function test_a_setting_defined_by_a_constant_cannot_be_changed() {
		$this->add_locked_channel();

		$this->assert_set_fails( array( 'fake', 'room=#other' ), 'The setting "room" is defined by the constant SMTP_TESTS_CLI_ALERT_ROOM.' );
		$this->assert_set_fails( array( 'fake' ), 'The setting "token" is defined by the constant SMTP_TESTS_CLI_ALERT_TOKEN.', '', array( 'remove-secret' => 'token' ) );
	}

	public function test_remove_secret_deletes_a_saved_secret() {
		$this->credentials->set( Alert_Settings::get_secret_key( 'slack', 'webhook_url' ), self::SLACK_URL );

		$this->run_set( array( 'slack' ), '', array( 'remove-secret' => 'webhook_url' ) );

		$this->assertSame( '', $this->slack_secret() );
	}

	public function test_remove_secret_only_accepts_secrets() {
		$error = $this->assert_set_fails( array( 'telegram' ), '--remove-secret only accepts the keys of secrets. Available keys: bot_token.', '', array( 'remove-secret' => 'chat_id' ) );

		$this->assertStringNotContainsString( 'chat_id', $error );
	}

	public function test_a_secret_cannot_be_set_and_removed_at_once() {
		$this->assert_set_fails( array( 'slack', 'webhook_url=-' ), 'cannot be set and removed at the same time', self::SLACK_URL . "\n", array( 'remove-secret' => 'webhook_url' ) );
	}

	public function test_status_shows_whether_a_secret_is_set_but_never_its_value() {
		$this->credentials->set( Alert_Settings::get_secret_key( 'slack', 'webhook_url' ), self::SLACK_URL );
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'slack' => array( 'enabled' => '1' ) ) ) );

		$this->command()->status( array( 'slack' ), array() );

		list( $format, $rows, $fields ) = WP_CLI::$logs[0];

		$this->assertSame( 'table', $format );
		$this->assertSame( array( 'channel', 'field', 'value', 'source' ), $fields );
		$this->assertSame(
			array(
				array(
					'channel' => 'slack',
					'field'   => 'enabled',
					'value'   => 'yes',
					'source'  => '',
				),
				array(
					'channel' => 'slack',
					'field'   => 'configured',
					'value'   => 'yes',
					'source'  => '',
				),
				array(
					'channel' => 'slack',
					'field'   => 'webhook_url',
					'value'   => 'set',
					'source'  => 'database',
				),
			),
			$rows
		);
	}

	public function test_status_lists_every_channel_by_default() {
		$this->command()->status( array(), array( 'format' => 'json' ) );

		$channels = array_unique( wp_list_pluck( WP_CLI::$logs[0][1], 'channel' ) );

		$this->assertSame( array_keys( $this->settings->get_registry()->get_all() ), array_values( $channels ) );
	}

	public function test_status_shows_the_source_of_each_value() {
		$this->add_locked_channel();
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'telegram' => array( 'chat_id' => '@saved_chat' ) ) ) );

		$this->command()->status( array(), array() );

		$sources = array();
		foreach ( WP_CLI::$logs[0][1] as $row ) {
			$sources[ $row['channel'] . '.' . $row['field'] ] = $row['source'];
		}

		$this->assertSame( 'constant', $sources['fake.room'] );
		$this->assertSame( 'constant', $sources['fake.token'] );
		$this->assertSame( 'database', $sources['telegram.chat_id'] );
		$this->assertSame( 'default', $sources['telegram.bot_token'] );
	}

	public function test_status_of_an_unknown_channel_fails() {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Unknown alert channel "pager".' );

		$this->command()->status( array( 'pager' ), array() );
	}
}
