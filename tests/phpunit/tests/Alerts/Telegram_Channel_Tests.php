<?php
/**
 * Tests for the Telegram_Channel class.
 *
 * @package smtp
 */

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Alert_Settings;
use WordPress\SMTP\Alerts\Telegram_Channel;

class Telegram_Channel_Tests extends WP_UnitTestCase {

	// Dummy token, built in parts so secret scanners do not take it for a real one.
	const KEY = 'abcdefghij_KLMNOPQRST-uvwxyz012345';

	const TOKEN = '123456789:' . self::KEY;

	/**
	 * @var Telegram_Channel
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

		$this->channel  = new Telegram_Channel();
		$this->requests = array();
		$this->response = $this->response( 200, '{"ok":true}' );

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
		return array_merge(
			array(
				'bot_token' => self::TOKEN,
				'chat_id'   => '-1001234567890',
			),
			$changes
		);
	}

	private function sent_body(): array {
		return json_decode( $this->requests[0]['args']['body'], true );
	}

	public function test_the_bot_token_can_be_defined_by_a_constant() {
		$this->assertSame( 'SMTP_TELEGRAM_BOT_TOKEN', $this->channel->get_fields()['bot_token']['constant'] );
		$this->assertArrayNotHasKey( 'constant', $this->channel->get_fields()['chat_id'] );
	}

	public function test_the_bot_token_is_the_only_secret_field() {
		$fields = $this->channel->get_fields();

		$this->assertSame( 'telegram', $this->channel->get_id() );
		$this->assertSame( 'Telegram', $this->channel->get_label() );
		$this->assertSame( array( 'bot_token', 'chat_id' ), array_keys( $fields ) );
		$this->assertSame( array( 'bot_token' ), array_keys( wp_list_filter( $fields, array( 'type' => 'password' ) ) ) );
	}

	/**
	 * @dataProvider data_valid_chat_ids
	 */
	public function test_sanitize_settings_keeps_valid_values( $chat_id ) {
		$clean = $this->channel->sanitize_settings(
			array(
				'bot_token' => '  ' . self::TOKEN . "\n",
				'chat_id'   => ' ' . $chat_id . ' ',
			)
		);

		$this->assertSame( $this->values( array( 'chat_id' => $chat_id ) ), $clean );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertTrue( $this->channel->is_configured( $clean ) );
	}

	public function data_valid_chat_ids() {
		return array(
			'user'           => array( '123456789' ),
			'group'          => array( '-123456789' ),
			'supergroup'     => array( '-1001234567890' ),
			'public channel' => array( '@my_alerts' ),
		);
	}

	/**
	 * @dataProvider data_invalid_values
	 */
	public function test_sanitize_settings_rejects_an_invalid_value( $key, $value ) {
		$clean = $this->channel->sanitize_settings( $this->values( array( $key => $value ) ) );

		$this->assertSame( '', $clean[ $key ] );
		$this->assertCount( 1, get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( $this->values( array( $key => $value ) ) ) );
	}

	public function data_invalid_values() {
		return array(
			'token without colon'  => array( 'bot_token', self::KEY ),
			'token with bot'       => array( 'bot_token', 'bot' . self::TOKEN ),
			'token with a path'    => array( 'bot_token', self::TOKEN . '/getUpdates' ),
			'token going up'       => array( 'bot_token', self::TOKEN . '/../x' ),
			'token with a query'   => array( 'bot_token', self::TOKEN . '?a=1' ),
			'token with a space'   => array( 'bot_token', '123456789: ' . self::KEY ),
			'chat name without @'  => array( 'chat_id', 'my_alerts' ),
			'chat link'            => array( 'chat_id', 'https://t.me/my_alerts' ),
			'short chat name'      => array( 'chat_id', '@abc' ),
			'chat name with space' => array( 'chat_id', '@my alerts' ),
			'two chats'            => array( 'chat_id', '123456789, 987654321' ),
		);
	}

	public function test_empty_settings_are_not_an_error() {
		$empty = array(
			'bot_token' => '',
			'chat_id'   => '',
		);

		$this->assertSame( $empty, $this->channel->sanitize_settings( array() ) );
		$this->assertSame( array(), get_settings_errors( Alert_Settings::OPTION ) );
		$this->assertFalse( $this->channel->is_configured( array() ) );
		$this->assertFalse( $this->channel->is_configured( $this->values( array( 'bot_token' => '' ) ) ) );
		$this->assertFalse( $this->channel->is_configured( $this->values( array( 'chat_id' => '' ) ) ) );
	}

	public function test_send_posts_the_message_to_the_bot_api() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertTrue( $result );
		$this->assertCount( 1, $this->requests );

		$request = $this->requests[0];
		$this->assertSame( 'https://api.telegram.org/bot' . self::TOKEN . '/sendMessage', $request['url'] );
		$this->assertSame( 'POST', $request['args']['method'] );
		$this->assertSame( 0, $request['args']['redirection'] );
		$this->assertTrue( $request['args']['reject_unsafe_urls'] );

		$body = $this->sent_body();
		$this->assertSame( array( 'chat_id', 'text', 'parse_mode', 'link_preview_options' ), array_keys( $body ) );
		$this->assertSame( '-1001234567890', $body['chat_id'] );
		$this->assertSame( 'HTML', $body['parse_mode'] );
		$this->assertSame( array( 'is_disabled' => true ), $body['link_preview_options'] );
	}

	public function test_send_does_nothing_when_not_configured() {
		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values( array( 'chat_id' => '' ) ) );

		$this->assertSame( 'smtp_telegram_not_configured', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_test_message_links_to_the_site() {
		update_option( 'blogname', 'My Site' );

		$this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame(
			'✅ Test alert from <a href="' . home_url( '/' ) . '">My Site</a>. Alerts about failed emails will be posted here.',
			$this->sent_body()['text']
		);
	}

	public function test_the_recovery_message_names_the_connection() {
		update_option( 'blogname', 'My Site' );

		$this->channel->send( new Alert( Alert::TYPE_RECOVERY, '', array(), '', 1, 0, '<b>Shop</b>' ), $this->values() );

		$this->assertStringStartsWith( '✅ Sending works again on <a href="' . home_url( '/' ) . '">My Site</a>. ', $this->sent_body()['text'] );
		$this->assertStringContainsString( '&lt;b&gt;Shop&lt;/b&gt;', $this->sent_body()['text'] );
	}

	public function test_the_failure_message_escapes_every_value() {
		update_option( 'blogname', 'Tom &amp; "Co"' );
		$alert = new Alert( Alert::TYPE_FAILURE, 'Rejected <one@example.org>', array( 'one@example.org', 'two@example.org' ), '<b>Sale</b> &nbsp;', 3 );

		$this->channel->send( $alert, $this->values() );

		$this->assertSame(
			implode(
				"\n",
				array(
					'⚠️ <b>An email failed to send on <a href="' . home_url( '/' ) . '">Tom &amp; &quot;Co&quot;</a></b>',
					'<b>Error:</b> Rejected &lt;one@example.org&gt;',
					'<b>To:</b> one@example.org, two@example.org',
					'<b>Subject:</b> &lt;b&gt;Sale&lt;/b&gt; &amp;nbsp;',
					'3 emails failed since the previous alert.',
					'<a href="' . htmlspecialchars( admin_url( 'tools.php?page=smtp&tab=log&status=failed' ) ) . '">View failed emails</a>',
				)
			),
			$this->sent_body()['text']
		);
	}

	public function test_a_long_message_fits_the_telegram_limit() {
		update_option( 'blogname', str_repeat( 'n', 500 ) );
		// Each of these characters counts twice in UTF-16, the longest way to count them.
		$alert = new Alert( Alert::TYPE_FAILURE, str_repeat( '😀', 3000 ), array_fill( 0, 100, 'someone@example.org' ), str_repeat( '😀', 3000 ), 99 );

		$this->channel->send( $alert, $this->values() );
		$text = html_entity_decode( wp_strip_all_tags( $this->sent_body()['text'] ) );

		$this->assertLessThanOrEqual( 4096, strlen( mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ) / 2 );
		$this->assertStringContainsString( 'Subject: 😀', $text );
		$this->assertStringContainsString( '99 emails failed', $text );
		$this->assertStringContainsString( 'View failed emails', $text );
	}

	public function test_send_reports_the_error_of_telegram() {
		$this->response = $this->response( 400, '{"ok":false,"error_code":400,"description":"Bad Request: chat not found"}' );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame( 'smtp_telegram_http_error', $result->get_error_code() );
		$this->assertSame( 'Telegram returned HTTP 400: Bad Request: chat not found', $result->get_error_message() );
	}

	public function test_send_reports_the_rate_limit() {
		$this->response = $this->response( 429, '{"ok":false,"parameters":{"retry_after":30}}', array( 'retry-after' => '30' ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertSame( 'smtp_telegram_rate_limited', $result->get_error_code() );
		$this->assertStringContainsString( '30 seconds', $result->get_error_message() );
	}

	/**
	 * @dataProvider data_errors_with_the_token
	 */
	public function test_send_never_shows_the_token_in_an_error( $text ) {
		$this->response = $this->response( 404, (string) wp_json_encode( array( 'description' => $text ) ) );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringContainsString( '[redacted]', $result->get_error_message() );
		$this->assertStringNotContainsString( self::KEY, $result->get_error_message() );
	}

	/**
	 * @dataProvider data_errors_with_the_token
	 */
	public function test_send_never_shows_the_token_in_a_connection_error( $text ) {
		$this->response = new WP_Error( 'http_request_failed', $text );

		$result = $this->channel->send( new Alert( Alert::TYPE_TEST ), $this->values() );

		$this->assertStringNotContainsString( self::KEY, $result->get_error_message() );
	}

	public function data_errors_with_the_token() {
		return array(
			'token'       => array( 'Unknown token ' . self::TOKEN ),
			'URL'         => array( 'Could not reach https://api.telegram.org/bot' . self::TOKEN . '/sendMessage' ),
			'encoded URL' => array( 'Not found: /bot' . rawurlencode( self::TOKEN ) . '/sendMessage' ),
		);
	}
}
