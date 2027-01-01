<?php
/**
 * Tests for the Alerts_Tab class.
 *
 * @package smtp
 */

use WordPress\SMTP\Admin\Alerts_Tab;
use WordPress\SMTP\Alerts\Alert_Channel_Registry;
use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Test_Utils\Alerts\Fake_Channel;
use WordPress\SMTP\Test_Utils\Traits\With_Described_Fields;

class Alerts_Tab_Tests extends WP_UnitTestCase {
	use With_Described_Fields;

	const WEBHOOK = 'https://hooks.slack.com/services/T000/B000/SECRETPART';

	/**
	 * @var Alerts_Tab
	 */
	private $tab;

	/**
	 * @var Alert_Settings
	 */
	private $settings;

	/**
	 * @var Alert_Dispatcher
	 */
	private $dispatcher;

	/**
	 * @var array[]
	 */
	private $requests = array();

	public function set_up() {
		parent::set_up();

		$this->settings   = new Alert_Settings( new Alert_Channel_Registry(), new Credentials() );
		$this->dispatcher = new Alert_Dispatcher( $this->settings );
		$this->tab        = new Alerts_Tab( $this->settings, $this->dispatcher );
		$this->requests   = array();

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	public function tear_down() {
		unset( $_REQUEST['_wpnonce'], $_POST['channel'] );

		parent::tear_down();
	}

	public function intercept_request( $preempt, $args, $url ) {
		$this->requests[] = $url;

		return array(
			'headers'  => array(),
			'body'     => 'ok',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	private function configure_slack( bool $selected = true ) {
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'slack' => array( 'enabled' => $selected ? '1' : '0' ) ) ) );
		( new Credentials() )->set( Alert_Settings::get_secret_key( 'slack', 'webhook_url' ), self::WEBHOOK );
	}

	private function add_fake_channel() {
		add_filter(
			'smtp_alert_channels',
			static function ( $channels ) {
				$channels[] = new Fake_Channel();

				return $channels;
			}
		);
	}

	private function as_admin() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function render(): string {
		ob_start();
		$this->tab->render();

		return ob_get_clean();
	}

	private function run_test_handler( string $channel ): string {
		$_REQUEST['_wpnonce'] = wp_create_nonce( Alerts_Tab::TEST_ACTION );
		$_POST['channel']     = $channel;

		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( $location );
			}
		);

		try {
			$this->tab->handle_test();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		return '';
	}

	private function register_locked_channel(): Fake_Channel {
		defined( 'SMTP_TESTS_ALERT_TAB_ROOM' ) || define( 'SMTP_TESTS_ALERT_TAB_ROOM', '#from-constant' );
		defined( 'SMTP_TESTS_ALERT_TAB_TOKEN' ) || define( 'SMTP_TESTS_ALERT_TAB_TOKEN', 'CONSTANTSECRET' );

		$channel = new Fake_Channel(
			'fake',
			array(
				'room'  => 'SMTP_TESTS_ALERT_TAB_ROOM',
				'token' => 'SMTP_TESTS_ALERT_TAB_TOKEN',
			)
		);
		add_filter(
			'smtp_alert_channels',
			static function () use ( $channel ) {
				return array( $channel );
			}
		);

		return $channel;
	}

	public function test_a_field_defined_by_a_constant_is_locked() {
		$this->as_admin();
		$this->register_locked_channel();
		( new Credentials() )->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'saved-token' );

		$html = $this->render();

		$this->assertMatchesRegularExpression( '#<input[^>]*id="smtp-alert-fake-room"[^>]*value="\#from-constant"[^>]*disabled=\'disabled\'#', $html );
		$this->assertMatchesRegularExpression( '#<input[^>]*id="smtp-alert-fake-token"[^>]*value=""[^>]*disabled=\'disabled\'#', $html );
		$this->assertStringContainsString( 'Defined by the <code>SMTP_TESTS_ALERT_TAB_ROOM</code> constant.', $html );
		$this->assertStringContainsString( 'Defined by the <code>SMTP_TESTS_ALERT_TAB_TOKEN</code> constant.', $html );
		$this->assertStringNotContainsString( 'CONSTANTSECRET', $html );
		$this->assertStringNotContainsString( 'remove_secrets', $html );
		$this->assertStringNotContainsString( 'A value is already saved.', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-alert-fake-token"[^>]*aria-describedby="smtp-alert-fake-token-description"/s', $html );
		$this->assert_descriptions_resolve( $html );
	}

	public function test_an_editable_field_is_not_disabled() {
		$this->as_admin();

		$this->assertStringNotContainsString( "disabled='disabled'", $this->render() );
	}

	public function test_handle_test_uses_the_value_of_a_constant() {
		$this->as_admin();
		$channel = $this->register_locked_channel();

		$this->run_test_handler( 'fake' );

		$this->assertSame( 'CONSTANTSECRET', $channel->sent[0]['values']['token'] );
	}

	public function test_add_hooks_registers_the_settings_and_the_test_action() {
		$this->tab->add_hooks();

		$this->assertSame( 10, has_action( 'admin_init', array( $this->tab, 'register_settings' ) ) );
		$this->assertSame( 10, has_action( 'admin_post_smtp_send_test_alert', array( $this->tab, 'handle_test' ) ) );
		$this->assertSame( 10, has_action( 'admin_enqueue_scripts', array( $this->tab, 'enqueue_script' ) ) );
	}

	public function test_the_toggle_script_is_only_enqueued_on_the_smtp_screen() {
		$this->tab->enqueue_script( 'index.php' );
		$this->assertFalse( wp_script_is( 'smtp-alerts', 'enqueued' ) );

		$this->tab->enqueue_script( 'tools_page_smtp' );
		$this->assertTrue( wp_script_is( 'smtp-alerts', 'enqueued' ) );
		$this->assertStringContainsString( 'assets/js/alerts.js', wp_scripts()->registered['smtp-alerts']->src );
	}

	public function test_register_settings_registers_the_option_in_its_own_group() {
		$this->tab->register_settings();

		$registered = get_registered_settings();

		$this->assertArrayHasKey( Alert_Settings::OPTION, $registered );
		$this->assertSame( Alerts_Tab::OPTION_GROUP, $registered[ Alert_Settings::OPTION ]['group'] );
		$this->assertSame( array( $this->settings, 'sanitize' ), $registered[ Alert_Settings::OPTION ]['sanitize_callback'] );
	}

	public function test_render_shows_a_switch_for_every_channel_all_off_by_default() {
		$this->as_admin();
		$html = $this->render();

		$this->assertStringNotContainsString( '<select', $html );
		$this->assertMatchesRegularExpression( '/name="smtp_alert_settings\[channels\]\[slack\]\[enabled\]" value="1"\s+\/>/', $html );
		$this->assertStringContainsString( 'Send failure alerts via Slack', $html );
		$this->assertMatchesRegularExpression( '/data-smtp-alert-channel="slack"\s+hidden>/', $html );
		$this->assertStringContainsString( 'name="smtp_alert_settings[channels][slack][webhook_url]"', $html );
		$this->assertStringContainsString( "name='option_page' value='" . Alerts_Tab::OPTION_GROUP . "'", $html );
		$this->assertStringContainsString( 'tab=alerts', $html );
		$this->assertStringNotContainsString( 'Send test alert', $html );
	}

	public function test_the_recovery_switch_is_off_by_default_and_shows_the_saved_value() {
		$this->as_admin();
		$this->assertMatchesRegularExpression( '/name="smtp_alert_settings\[recovery\]" value="1" aria-describedby="smtp-alert-recovery-description"\s+\/>/', $this->render() );

		update_option( Alert_Settings::OPTION, array( 'recovery' => '1' ) );
		$this->assertMatchesRegularExpression( '/name="smtp_alert_settings\[recovery\]"[^>]+checked=/', $this->render() );
	}

	public function test_the_saved_webhook_url_is_never_printed() {
		$this->as_admin();
		$this->configure_slack();

		$html = $this->render();

		$this->assertStringNotContainsString( 'SECRETPART', $html );
		$this->assertStringContainsString( 'A value is already saved.', $html );
		$this->assertMatchesRegularExpression( '/data-smtp-alert-channel="slack"\s+>/', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-alert-slack-webhook_url"[^>]*data-smtp-saved-secret/s', $html );
		$this->assertStringContainsString( 'Send test alert to Slack', $html );
	}

	public function test_the_saved_value_note_is_linked_to_the_field() {
		$this->as_admin();
		$this->configure_slack();

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/id="smtp-alert-slack-webhook_url"[^>]*aria-describedby="smtp-alert-slack-webhook_url-description"/s', $html );
		$this->assertMatchesRegularExpression( '/id="smtp-alert-slack-webhook_url-description"[^>]*>[^<]*A value is already saved\./', $html );
		$this->assertDoesNotMatchRegularExpression( '/id="smtp-alert-slack-webhook_url"[^>]*placeholder=/s', $html );
		$this->assert_descriptions_resolve( $html );
	}

	public function test_a_saved_webhook_url_can_be_removed() {
		$this->as_admin();

		$this->assertStringNotContainsString( 'remove_secrets', $this->render() );

		$this->configure_slack();
		$html = $this->render();

		$this->assertMatchesRegularExpression( '#name="smtp_alert_settings\[channels\]\[slack\]\[remove_secrets\]\[webhook_url\]" value="1" />\s*Remove\s*</label>#', $html );
	}

	public function test_a_switched_on_unconfigured_channel_shows_a_warning() {
		$this->as_admin();
		update_option( Alert_Settings::OPTION, array( 'channels' => array( 'slack' => array( 'enabled' => '1' ) ) ) );

		$html = $this->render();

		$this->assertStringContainsString( 'switched on but not fully configured', $html );
		$this->assertStringNotContainsString( 'Send test alert', $html );
	}

	public function test_a_configured_channel_that_is_switched_off_has_a_test_button() {
		$this->as_admin();
		$this->configure_slack( false );

		$html = $this->render();

		$this->assertSame( 1, substr_count( $html, 'Send test alert to Slack' ) );
		$this->assertStringContainsString( 'form="smtp_send_test_alert" name="channel" value="slack"', $html );
		$this->assertStringContainsString( 'The test uses the saved settings.', $html );
	}

	public function test_each_configured_channel_has_a_test_button_in_its_own_group() {
		$this->as_admin();
		$this->add_fake_channel();
		$this->configure_slack( false );
		( new Credentials() )->set( Alert_Settings::get_secret_key( 'fake', 'token' ), 'token' );

		$html = $this->render();

		foreach ( array( 'slack', 'fake' ) as $id ) {
			preg_match( '#<tbody data-smtp-alert-channel="' . $id . '".*?</tbody>#s', $html, $group );

			$this->assertSame( 1, substr_count( $group[0], '<button type="submit"' ) );
			$this->assertStringContainsString( 'name="channel" value="' . $id . '"', $group[0] );
		}
	}

	public function test_an_unconfigured_channel_has_no_test_button() {
		$this->as_admin();
		$this->add_fake_channel();
		$this->configure_slack( false );

		$this->assertStringNotContainsString( 'name="channel" value="fake"', $this->render() );
	}

	public function test_the_test_buttons_submit_a_form_outside_the_settings_form() {
		$this->as_admin();
		$this->configure_slack();

		$html = $this->render();

		// Forms can not be nested, so the settings form has to be closed first.
		$this->assertMatchesRegularExpression( '#</form>\s*<form id="smtp_send_test_alert" action="[^"]*admin-post\.php" method="post">#', $html );
		$test_form = substr( $html, strpos( $html, '<form id="smtp_send_test_alert"' ) );
		$this->assertStringContainsString( 'name="action" value="smtp_send_test_alert"', $test_form );
		$this->assertStringContainsString( 'name="_wpnonce"', $test_form );
	}

	public function test_the_last_delivery_error_is_shown_escaped() {
		$this->as_admin();
		$this->configure_slack();
		update_option(
			Alert_Dispatcher::STATE_OPTION,
			array(
				'slack' => array(
					'last_error'      => 'Slack returned <b>HTTP 404</b>',
					'last_error_time' => time(),
				),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'The last alert to Slack could not be delivered', $html );
		$this->assertStringContainsString( '&lt;b&gt;HTTP 404&lt;/b&gt;', $html );
	}

	public function test_handle_test_sends_a_test_alert_and_reports_success() {
		$this->as_admin();
		$this->configure_slack( false );

		$location = $this->run_test_handler( 'slack' );

		$this->assertStringContainsString( 'tab=alerts', $location );
		$this->assertSame( array( self::WEBHOOK ), $this->requests );
		$this->assertStringContainsString( 'Test alert sent to Slack.', $this->render() );
	}

	public function test_handle_test_reports_an_unconfigured_channel() {
		$this->as_admin();

		$this->run_test_handler( 'slack' );

		$this->assertSame( array(), $this->requests );
		$this->assertStringContainsString( 'The test alert could not be sent', $this->render() );
	}

	public function test_handle_test_reports_an_unknown_channel() {
		$this->as_admin();

		$this->run_test_handler( 'unknown' );

		$this->assertStringContainsString( 'Unknown alert channel.', $this->render() );
	}

	public function test_the_result_is_shown_only_once() {
		$this->as_admin();
		$this->configure_slack();
		$this->run_test_handler( 'slack' );

		$this->render();

		$this->assertStringNotContainsString( 'Test alert sent', $this->render() );
	}

	public function test_handle_test_rejects_users_without_the_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->configure_slack();

		$this->expectException( WPDieException::class );

		$this->run_test_handler( 'slack' );
	}

	public function test_handle_test_rejects_an_invalid_nonce() {
		$this->as_admin();
		$this->configure_slack();
		$_REQUEST['_wpnonce'] = 'invalid';

		$this->expectException( WPDieException::class );

		$this->tab->handle_test();
	}

	public function test_render_lists_channels_added_through_the_filter() {
		$this->as_admin();
		$this->add_fake_channel();

		$html = $this->render();

		$this->assertStringContainsString( 'name="smtp_alert_settings[channels][fake][enabled]"', $html );
		$this->assertStringContainsString( 'name="smtp_alert_settings[channels][fake][room]"', $html );
		$this->assertStringContainsString( 'name="smtp_alert_settings[channels][fake][token]"', $html );
	}

	public function test_several_channels_can_be_switched_on_at_once() {
		$this->as_admin();
		$this->add_fake_channel();
		update_option(
			Alert_Settings::OPTION,
			array(
				'channels' => array(
					'slack' => array( 'enabled' => '1' ),
					'fake'  => array( 'enabled' => '1' ),
				),
			)
		);

		$html = $this->render();

		$this->assertSame( 2, preg_match_all( '/data-smtp-alert-switch="[a-z]+"[^>]*checked=\'checked\'/', $html ) );
		$this->assertSame( 2, preg_match_all( '/<tbody data-smtp-alert-channel="[a-z]+"\s+>/', $html ) );
		$this->assertStringContainsString( 'Slack is switched on but not fully configured', $html );
		$this->assertStringContainsString( 'Fake is switched on but not fully configured', $html );
	}
}
