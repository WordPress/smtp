<?php
/**
 * Tests for the Teams_Channel class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\Teams_Channel;

class Teams_Channel_Tests extends WP_UnitTestCase {

	// Dummy webhook, built in parts so secret scanners do not take it for a real one.
	const SIG = 'abcdefghij_KLMNOPQRST-uvwxyz012345';

	const WORKFLOW = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

	const URL = 'https://prod-12.westus.logic.azure.com:443/workflows/' . self::WORKFLOW . '/triggers/manual/paths/invoke?api-version=2016-06-01&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0&sig=' . self::SIG;

	const NEW_URL = 'https://default1234abcd.5e.environment.api.powerplatform.com/powerautomate/automations/direct/workflows/' . self::WORKFLOW . '/triggers/manual/paths/invoke?api-version=1&sig=' . self::SIG;

	/**
	 * @var Teams_Channel
	 */
	private $channel;

	/**
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Response of the next request.
	 *
	 * @var array|WP_Error
	 */
	private $response;

	public function set_up() {
		parent::set_up();

		$GLOBALS['wp_settings_errors'] = array();

		$this->channel  = new Teams_Channel();
		$this->requests = array();
		$this->response = $this->response( 202, '' );

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	public function intercept_request( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		return $this->response;
	}

	private function response( int $code, string $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	private function values( array $changes = array() ): array {
		return array_merge( array( 'webhook_url' => self::URL ), $changes );
	}

	private function sent_card(): array {
		$body = json_decode( $this->requests[0]['args']['body'], true );

		return $body['attachments'][0]['content'];
	}

	public function test_the_webhook_url_is_the_only_field_and_a_secret() {
		$fields = $this->channel->get_fields();

		$this->assertSame( 'teams', $this->channel->get_id() );
		$this->assertSame( 'Microsoft Teams', $this->channel->get_label() );
		$this->assertSame( array( 'webhook_url' ), array_keys( $fields ) );
		$this->assertSame( 'password', $fields['webhook_url']['type'] );
		$this->assertStringContainsString( 'Workflows bot', $fields['webhook_url']['description'] );
		$this->assertStringContainsString( 'https://support.microsoft.com/en-us/workflows/send-messages-in-teams-using-incoming-webhooks', $fields['webhook_url']['description'] );
	}

	public function test_the_webhook_url_can_be_defined_by_a_constant() {
		$this->assertSame( 'SMTP_TEAMS_WEBHOOK_URL', $this->channel->get_fields()['webhook_url']['constant'] );
	}

	/**
	 * @dataProvider data_valid_urls
	 */
	public function test_sanitize_settings_keeps_a_valid_url( $url ) {
		$clean = $this->channel->sanitize_settings( array( 'webhook_url' => '  ' . $url . "\n" ) );

		$this->assertSame( array( 'webhook_url' => $url ), $clean );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertTrue( $this->channel->is_configured( $clean ) );
	}

	public function data_valid_urls() {
		return array(
			'logic.azure.com'   => array( self::URL ),
			'no port'           => array( str_replace( ':443', '', self::URL ) ),
			'powerplatform.com' => array( self::NEW_URL ),
			'upper case host'   => array( str_replace( 'prod-12.westus.logic.azure.com', 'PROD-12.WestUS.Logic.Azure.com', self::URL ) ),
		);
	}

	/**
	 * @dataProvider data_invalid_urls
	 */
	public function test_sanitize_settings_rejects_an_invalid_url( $url ) {
		$clean = $this->channel->sanitize_settings( array( 'webhook_url' => $url ) );

		$this->assertSame( array( 'webhook_url' => '' ), $clean );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( array( 'webhook_url' => $url ) ) );
	}

	public function data_invalid_urls() {
		return array(
			'plain http'        => array( str_replace( 'https://', 'http://', self::URL ) ),
			'other host'        => array( 'https://example.org/workflows/' . self::WORKFLOW . '/triggers/manual/paths/invoke?sig=' . self::SIG ),
			'domain only'       => array( 'https://logic.azure.com/workflows/' . self::WORKFLOW . '?sig=' . self::SIG ),
			'host as a prefix'  => array( 'https://logic.azure.com.example.org/workflows/' . self::WORKFLOW . '?sig=' . self::SIG ),
			'host as a suffix'  => array( 'https://evil-logic.azure.com/workflows/' . self::WORKFLOW . '?sig=' . self::SIG ),
			'user info'         => array( 'https://prod-12.westus.logic.azure.com@example.org/workflows/' . self::WORKFLOW . '?sig=' . self::SIG ),
			'other port'        => array( str_replace( ':443', ':8443', self::URL ) ),
			'fragment'          => array( self::URL . '#x' ),
			'two URLs'          => array( self::URL . ' ' . self::URL ),
			'backslash in host' => array( 'https://example.org\\.logic.azure.com/workflows/' . self::WORKFLOW . '?sig=' . self::SIG ),
			'escape in host'    => array( 'https://example.org%2f.logic.azure.com/workflows/' . self::WORKFLOW . '?sig=' . self::SIG ),
			'semicolon in host' => array( 'https://example.org;.logic.azure.com/workflows/' . self::WORKFLOW . '?sig=' . self::SIG ),
			'not a URL'         => array( 'logic.azure.com' ),
			'legacy connector'  => array( 'https://contoso.webhook.office.com/webhookb2/' . self::WORKFLOW . '/IncomingWebhook/' . self::SIG ),
			'legacy outlook'    => array( 'https://outlook.office.com/webhook/' . self::WORKFLOW . '/IncomingWebhook/' . self::SIG ),
		);
	}

	public function test_a_legacy_connector_url_gets_a_message_that_explains_workflows() {
		$this->channel->sanitize_settings( array( 'webhook_url' => 'https://contoso.webhook.office.com/webhookb2/' . self::WORKFLOW . '/IncomingWebhook/' . self::SIG ) );

		$errors = get_settings_errors( Alert_Settings::OPTION );

		$this->assertStringContainsString( 'retired', $errors[0]['message'] );
		$this->assertStringContainsString( 'Workflows', $errors[0]['message'] );
		$this->assertStringNotContainsString( self::SIG, $errors[0]['message'] );
	}

	public function test_another_invalid_url_lists_the_accepted_domains_without_echoing_it() {
		$this->channel->sanitize_settings( array( 'webhook_url' => 'https://example.org/?sig=' . self::SIG ) );

		$errors = get_settings_errors( Alert_Settings::OPTION );

		$this->assertStringContainsString( 'logic.azure.com, api.powerplatform.com', $errors[0]['message'] );
		$this->assertStringNotContainsString( self::SIG, $errors[0]['message'] );
	}

	public function test_the_accepted_domains_can_be_changed_with_a_filter() {
		$url = 'https://abc.example-flows.net/workflows/' . self::WORKFLOW . '?sig=' . self::SIG;

		$this->assertFalse( $this->channel->is_configured( array( 'webhook_url' => $url ) ) );

		add_filter(
			'smtp_teams_webhook_hosts',
			static function ( $hosts ) {
				$hosts[] = 'Example-Flows.net';
				$hosts[] = 42;

				return $hosts;
			}
		);

		$this->assertTrue( $this->channel->is_configured( array( 'webhook_url' => $url ) ) );
		$this->assertTrue( $this->channel->is_configured( $this->values() ) );
	}

	public function test_a_filter_returning_a_non_array_accepts_no_url() {
		add_filter( 'smtp_teams_webhook_hosts', '__return_null' );

		$this->assertFalse( $this->channel->is_configured( $this->values() ) );
	}

	public function test_empty_settings_are_not_an_error() {
		$this->assertSame( array( 'webhook_url' => '' ), $this->channel->sanitize_settings( array() ) );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( array() ) );
		$this->assertFalse( $this->channel->is_configured( $this->values( array( 'webhook_url' => '' ) ) ) );
	}

	public function test_send_posts_one_adaptive_card_to_the_webhook() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertTrue( $result );
		$this->assertCount( 1, $this->requests );

		$request = $this->requests[0];
		$body    = json_decode( $request['args']['body'], true );

		$this->assertSame( self::URL, $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertTrue( $request['args']['reject_unsafe_urls'] );
		$this->assertSame( 'message', $body['type'] );
		$this->assertCount( 1, $body['attachments'] );
		$this->assertSame( 'application/vnd.microsoft.card.adaptive', $body['attachments'][0]['contentType'] );
		$this->assertSame( 'AdaptiveCard', $body['attachments'][0]['content']['type'] );
	}

	public function test_send_does_nothing_when_not_configured() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'webhook_url' => '' ) ) );

		$this->assertSame( 'smtp_teams_not_configured', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_test_card_links_to_the_site_and_has_no_action() {
		update_option( 'blogname', 'My Site' );

		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );
		$card = $this->sent_card();

		$this->assertCount( 1, $card['body'] );
		$this->assertSame(
			'✅ Test alert from [My Site](' . home_url( '/' ) . '). Alerts about failed emails will be posted here.',
			$card['body'][0]['text']
		);
		$this->assertArrayNotHasKey( 'actions', $card );
	}

	public function test_the_recovery_card_names_the_connection_and_has_no_action() {
		update_option( 'blogname', 'My Site' );

		$this->channel->send( new Alert( Alert::TYPE_RECOVERY, '', array(), '', 1, 0, 'Shop' ), $this->values() );
		$card = $this->sent_card();

		$this->assertCount( 1, $card['body'] );
		$this->assertStringStartsWith( '✅ Sending works again on [My Site](', $card['body'][0]['text'] );
		$this->assertStringContainsString( 'Shop', $card['body'][0]['text'] );
		$this->assertArrayNotHasKey( 'actions', $card );
	}

	public function test_the_failure_card_has_a_title_the_facts_and_a_link_to_the_log() {
		update_option( 'blogname', 'My Site' );
		$alert = new Alert( Alert::TYPE_FAILURE, 'Could not connect', array( 'one@example.org', 'two@example.org' ), 'Order #12', 3 );

		$this->channel->send( $alert, $this->values() );
		$card = $this->sent_card();

		$this->assertSame( 'AdaptiveCard', $card['type'] );
		$this->assertSame( 'An email failed to send on [My Site](' . home_url( '/' ) . ')', $card['body'][0]['text'] );
		$this->assertSame( 'Bolder', $card['body'][0]['weight'] );
		$this->assertSame(
			array(
				array(
					'title' => 'Error',
					'value' => 'Could not connect',
				),
				array(
					'title' => 'To',
					'value' => 'one@example.org, two@example.org',
				),
				array(
					'title' => 'Subject',
					'value' => 'Order #12',
				),
				array(
					'title' => 'Failed since the previous alert',
					'value' => '3',
				),
			),
			$card['body'][1]['facts']
		);
		$this->assertSame( 'FactSet', $card['body'][1]['type'] );
		$this->assertCount( 2, $card['body'] );
		$this->assertSame(
			array(
				array(
					'type'  => 'Action.OpenUrl',
					'title' => 'View failed emails',
					'url'   => esc_url_raw( admin_url( 'tools.php?page=smtp&tab=log&status=failed' ) ),
				),
			),
			$card['actions']
		);
	}

	public function test_a_single_failure_has_no_count() {
		$this->channel->send( new Alert( Alert::TYPE_FAILURE, 'Error', array( 'one@example.org' ), 'Hi', 1 ), $this->values() );

		$facts = $this->sent_card()['body'][1]['facts'];

		$this->assertSame( array( 'Error', 'To', 'Subject' ), wp_list_pluck( $facts, 'title' ) );
	}

	public function test_an_empty_error_does_not_give_its_room_to_the_next_fact() {
		$this->channel->send( new Alert( Alert::TYPE_FAILURE, '', array( str_repeat( 'a', 300 ) . '@example.org' ), 'Hi', 1 ), $this->values() );

		$this->assertSame( 200, mb_strlen( $this->sent_card()['body'][1]['facts'][0]['value'] ) );
	}

	public function test_the_failure_card_escapes_markdown_and_tags() {
		update_option( 'blogname', 'Tom *Co* [1]' );
		$alert = new Alert( Alert::TYPE_FAILURE, 'Rejected <at>one</at> [x](https://example.org) `y`', array( 'a_b@example.org' ), '**Sale** ~z~ \\ (w)', 1 );

		$this->channel->send( $alert, $this->values() );
		$card  = $this->sent_card();
		$facts = $card['body'][1]['facts'];

		$this->assertSame( 'An email failed to send on [Tom \*Co\* \[1\]](' . home_url( '/' ) . ')', $card['body'][0]['text'] );
		$this->assertSame( 'Rejected \<at\>one\</at\> \[x\]\(https://example.org\) \`y\`', $facts[0]['value'] );
		$this->assertSame( 'a\_b@example.org', $facts[1]['value'] );
		$this->assertSame( '\*\*Sale\*\* \~z\~ \\\\ \(w\)', $facts[2]['value'] );
	}

	public function test_a_site_url_with_parentheses_can_not_end_the_link_early() {
		add_filter(
			'home_url',
			static function () {
				return 'https://example.org/a(b)c';
			}
		);

		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringContainsString( '](https://example.org/a%28b%29c)', $this->sent_card()['body'][0]['text'] );
	}

	public function test_a_long_message_stays_far_below_the_teams_limit() {
		update_option( 'blogname', str_repeat( '*', 500 ) );
		// Escaping doubles each of these characters, and JSON can double them again.
		$alert = new Alert( Alert::TYPE_FAILURE, str_repeat( '\\', 30000 ), array_fill( 0, 1000, '*@example.org' ), str_repeat( '😀', 30000 ), 99 );

		$this->channel->send( $alert, $this->values() );
		$card = $this->sent_card();

		$this->assertLessThan( 28 * 1024, strlen( $this->requests[0]['args']['body'] ) );
		$this->assertSame( 'View failed emails', $card['actions'][0]['title'] );
	}

	public function test_any_2xx_answer_is_a_success() {
		foreach ( array( 200, 202, 204 ) as $code ) {
			$this->response = $this->response( $code, '' );

			$this->assertTrue( $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() ) );
		}
	}

	public function test_send_reports_the_error_of_teams() {
		$this->response = $this->response( 400, '{"error": {"code": "TriggerRequestMethodNotSupported", "message": "The request is not valid."}}' );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame( 'smtp_teams_http_error', $result->get_error_code() );
		$this->assertSame( 'Microsoft Teams returned HTTP 400: The request is not valid.', $result->get_error_message() );
	}

	public function test_send_reports_the_rate_limit() {
		$this->response = $this->response( 429, '', array( 'retry-after' => '2' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame( 'smtp_teams_rate_limited', $result->get_error_code() );
		$this->assertStringContainsString( '2 seconds', $result->get_error_message() );
	}

	/**
	 * @dataProvider data_errors_with_the_webhook
	 */
	public function test_send_never_shows_the_webhook_in_an_error( $text ) {
		$this->response = $this->response( 404, (string) wp_json_encode( array( 'message' => $text ) ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringContainsString( '[redacted]', $result->get_error_message() );
		$this->assertStringNotContainsString( self::SIG, $result->get_error_message() );
		$this->assertStringNotContainsString( self::WORKFLOW, $result->get_error_message() );
	}

	/**
	 * @dataProvider data_errors_with_the_webhook
	 */
	public function test_send_never_shows_the_webhook_in_a_connection_error( $text ) {
		$this->response = new WP_Error( 'http_request_failed', $text );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringNotContainsString( self::SIG, $result->get_error_message() );
		$this->assertStringNotContainsString( self::WORKFLOW, $result->get_error_message() );
	}

	public function data_errors_with_the_webhook() {
		return array(
			'signature'   => array( 'Invalid signature ' . self::SIG ),
			'URL'         => array( 'Could not reach ' . self::URL ),
			'workflow ID' => array( 'Workflow ' . self::WORKFLOW . ' was not found' ),
		);
	}
}
