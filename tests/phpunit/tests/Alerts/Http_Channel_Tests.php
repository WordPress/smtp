<?php
/**
 * Tests for the Http_Channel class.
 *
 * @package smtp
 */

use WordPress\SMTP\Test_Utils\Alerts\Fake_Http_Channel;

class Http_Channel_Tests extends WP_UnitTestCase {

	const URL = 'https://api.example.org/bot123456789:SECRET-TOKEN-VALUE/send?sig=QUERY-SIGNATURE-VALUE';

	/**
	 * @var Fake_Http_Channel
	 */
	private $channel;

	/**
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * @var array|WP_Error
	 */
	private $response;

	public function set_up() {
		parent::set_up();

		$this->channel  = new Fake_Http_Channel();
		$this->requests = array();
		$this->respond( 200 );

		add_filter( 'pre_http_request', array( $this, 'intercept_request' ), 10, 3 );
	}

	public function intercept_request( $preempt, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		return $this->response;
	}

	private function respond( int $code, string $body = '', array $headers = array() ) {
		$this->response = array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_post_json_sends_a_safe_request() {
		$result = $this->channel->json( self::URL, array( 'text' => 'Hello' ), array( 'X-Token' => 'abc' ) );

		$this->assertTrue( $result );
		$this->assertCount( 1, $this->requests );

		$args = $this->requests[0]['args'];
		$this->assertSame( self::URL, $this->requests[0]['url'] );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( Fake_Http_Channel::TIMEOUT, $args['timeout'] );
		$this->assertSame( 'WordPress-SMTP/' . WP_SMTP_VERSION, $args['user-agent'] );
		$this->assertSame( 'abc', $args['headers']['X-Token'] );
		$this->assertSame( 'application/json; charset=utf-8', $args['headers']['Content-Type'] );
		$this->assertSame( '{"text":"Hello"}', $args['body'] );
	}

	public function test_post_form_sends_the_fields_as_a_form() {
		$result = $this->channel->form( self::URL, array( 'To' => '+15550100' ) );

		$this->assertTrue( $result );

		$args = $this->requests[0]['args'];
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( array( 'To' => '+15550100' ), $args['body'] );
		$this->assertArrayNotHasKey( 'Content-Type', $args['headers'] );
	}

	/**
	 * @dataProvider data_success_codes
	 */
	public function test_any_2xx_answer_is_a_success( $code ) {
		$this->respond( $code );

		$this->assertTrue( $this->channel->json( self::URL, array() ) );
	}

	public function data_success_codes() {
		return array(
			'ok'         => array( 200 ),
			'accepted'   => array( 202 ),
			'no content' => array( 204 ),
		);
	}

	/**
	 * @dataProvider data_error_bodies
	 */
	public function test_the_error_message_is_read_from_the_body( $body, $expected ) {
		$this->respond( 400, $body );

		$result = $this->channel->json( self::URL, array() );

		$this->assertWPError( $result );
		$this->assertSame( 'smtp_fake_http_http_error', $result->get_error_code() );
		$this->assertSame( 'Fake HTTP returned HTTP 400: ' . $expected, $result->get_error_message() );
	}

	public function data_error_bodies() {
		return array(
			'plain text'    => array( 'no_service', 'no_service' ),
			'message'       => array( '{"code":21211,"message":"Invalid number"}', 'Invalid number' ),
			'description'   => array( '{"ok":false,"description":"chat not found"}', 'chat not found' ),
			'error string'  => array( '{"error":"bad request"}', 'bad request' ),
			'error message' => array( '{"error":{"message":"Template missing"}}', 'Template missing' ),
			'unknown json'  => array( '{"ok":false}', '{"ok":false}' ),
			'html'          => array( '<p>Bad <b>gateway</b></p>', 'Bad gateway' ),
		);
	}

	public function test_a_long_error_body_is_shortened() {
		$this->respond( 500, str_repeat( 'a', 1000 ) );

		$result = $this->channel->json( self::URL, array() );

		$this->assertSame( 'Fake HTTP returned HTTP 500: ' . str_repeat( 'a', 199 ) . '…', $result->get_error_message() );
	}

	public function test_a_redirect_is_an_error() {
		$this->respond( 302 );

		$this->assertWPError( $this->channel->json( self::URL, array() ) );
	}

	public function test_a_rate_limit_reports_when_to_retry() {
		$this->respond( 429, 'rate_limited', array( 'retry-after' => '30' ) );

		$result = $this->channel->json( self::URL, array() );

		$this->assertSame( 'smtp_fake_http_rate_limited', $result->get_error_code() );
		$this->assertSame( 'Fake HTTP is rate limiting requests. Try again in 30 seconds.', $result->get_error_message() );
	}

	/**
	 * @dataProvider data_unusable_retry_after
	 */
	public function test_a_rate_limit_without_a_number_of_seconds( $headers ) {
		$this->respond( 429, '', $headers );

		$result = $this->channel->json( self::URL, array() );

		$this->assertSame( 'Fake HTTP is rate limiting requests. Try again later.', $result->get_error_message() );
	}

	public function data_unusable_retry_after() {
		return array(
			'missing' => array( array() ),
			'date'    => array( array( 'retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT' ) ),
			'zero'    => array( array( 'retry-after' => '0' ) ),
			'twice'   => array( array( 'retry-after' => array( '30', '60' ) ) ),
		);
	}

	/**
	 * @dataProvider data_leaking_texts
	 */
	public function test_errors_never_include_the_url_or_the_headers( $text ) {
		$headers = array( 'Authorization' => 'Bearer HEADER-TOKEN-VALUE' );

		$this->response = new WP_Error( 'http_request_failed', 'Failed: ' . $text );
		$transport      = $this->channel->json( self::URL, array(), $headers );

		$this->respond( 401, 'Failed: ' . $text );
		$http = $this->channel->json( self::URL, array(), $headers );

		$this->assertSame( 'http_request_failed', $transport->get_error_code() );

		foreach ( array( $transport, $http ) as $result ) {
			$this->assertStringContainsString( 'Failed:', $result->get_error_message() );
			$this->assertStringContainsString( '[redacted]', $result->get_error_message() );
			$this->assertStringNotContainsString( 'SECRET-TOKEN-VALUE', $result->get_error_message() );
			$this->assertStringNotContainsString( 'QUERY-SIGNATURE-VALUE', $result->get_error_message() );
			$this->assertStringNotContainsString( 'HEADER-TOKEN-VALUE', $result->get_error_message() );
		}
	}

	public function data_leaking_texts() {
		return array(
			'full url'      => array( self::URL ),
			'path'          => array( '/bot123456789:SECRET-TOKEN-VALUE/send' ),
			'path segment'  => array( 'unknown bot123456789:SECRET-TOKEN-VALUE' ),
			'query value'   => array( 'bad signature QUERY-SIGNATURE-VALUE' ),
			'escaped json'  => array( '{"path":"\/bot123456789:SECRET-TOKEN-VALUE\/send"}' ),
			'header'        => array( 'Bearer HEADER-TOKEN-VALUE' ),
			'header secret' => array( 'token HEADER-TOKEN-VALUE is invalid' ),
		);
	}

	/**
	 * @dataProvider data_other_forms_of_a_secret
	 */
	public function test_other_forms_of_a_secret_are_redacted( $url, $text, $leak ) {
		$this->respond( 401, $text );

		$result = $this->channel->json( $url, array() );

		$this->assertStringContainsString( '[redacted]', $result->get_error_message() );
		$this->assertStringNotContainsString( $leak, $result->get_error_message() );
	}

	public function data_other_forms_of_a_secret() {
		return array(
			'encoded echo'         => array( self::URL, '/bot123456789%3ASECRET-TOKEN-VALUE/send', 'SECRET-TOKEN-VALUE' ),
			'decoded query value'  => array( 'https://example.org/hook?sig=AbCdEfGh%2FIjKlMnOpQr', 'bad sig AbCdEfGh/IjKlMnOpQr', 'IjKlMnOpQr' ),
			'token without prefix' => array( self::URL, 'bad token 123456789:SECRET-TOKEN-VALUE', 'SECRET-TOKEN-VALUE' ),
			'short query value'    => array( 'https://example.org/hook?key=abc123def456', 'invalid key abc123def456', 'abc123def456' ),
			'short path token'     => array( 'https://example.org/hook/abc123def456/send', 'invalid token abc123def456', 'abc123def456' ),
			'letters only path'    => array( 'https://example.org/hook/AbCdEfGhIjKl/send', 'invalid token AbCdEfGhIjKl', 'AbCdEfGhIjKl' ),
			'very short query'     => array( 'https://example.org/hook?key=Ab9Qx', 'invalid key Ab9Qx.', 'Ab9Qx' ),
			'plus as a space'      => array( 'https://example.org/hook?sig=AbCdEfGh+IjKlMnOp', 'bad signature AbCdEfGh IjKlMnOp', 'IjKlMnOp' ),
			'quote in json'        => array( 'https://example.org/hook?sig=AbCdEfGh%22IjKlMnOp', '{"errors":["AbCdEfGh\\"IjKlMnOp"]}', 'IjKlMnOp' ),
			'backslash in json'    => array( 'https://example.org/hook?sig=AbCdEfGh%5CIjKlMnOp', '{"errors":["AbCdEfGh\\\\IjKlMnOp"]}', 'IjKlMnOp' ),
			'quote in a json key'  => array( 'https://example.org/hook?sig=AbCdEfGh%22IjKlMnOp', '{"AbCdEfGh\\"IjKlMnOp":1}', 'IjKlMnOp' ),
			'escaped slash'        => array( 'https://example.org/hook?sig=AbCdEfGh%22%5C%2FIjKlMnOp', '{"errors":["AbCdEfGh\\"\\\\/IjKlMnOp"]}', 'IjKlMnOp' ),
		);
	}

	public function test_escapes_in_an_unknown_json_error_do_not_hide_a_secret() {
		$this->respond( 401, '{"errors":["HEADER\\u002dTOKEN\\u002dVALUE"]}' );

		$result = $this->channel->json( self::URL, array(), array( 'Authorization' => 'Bearer HEADER-TOKEN-VALUE' ) );

		$this->assertSame( 'Fake HTTP returned HTTP 401: {"errors":["[redacted]"]}', $result->get_error_message() );
	}

	public function test_escapes_in_a_json_string_error_do_not_hide_a_secret() {
		$this->respond( 401, '"Invalid token HEADER\\u002dTOKEN\\u002dVALUE"' );

		$result = $this->channel->json( self::URL, array(), array( 'Authorization' => 'Bearer HEADER-TOKEN-VALUE' ) );

		$this->assertSame( 'Fake HTTP returned HTTP 401: Invalid token [redacted]', $result->get_error_message() );
	}

	public function test_removing_tags_does_not_bring_a_secret_back() {
		$this->respond( 401, 'Invalid token HEADER-<b>TOKEN</b>-VALUE' );

		$result = $this->channel->json( self::URL, array(), array( 'Authorization' => 'Bearer HEADER-TOKEN-VALUE' ) );

		$this->assertSame( 'Fake HTTP returned HTTP 401: Invalid token [redacted]', $result->get_error_message() );
	}

	public function test_a_very_short_header_value_is_redacted() {
		$this->respond( 401, 'Invalid key Ab9Qx' );

		$result = $this->channel->json( self::URL, array(), array( 'X-API-Key' => 'Ab9Qx' ) );

		$this->assertSame( 'Fake HTTP returned HTTP 401: Invalid key [redacted]', $result->get_error_message() );
	}

	public function test_short_values_do_not_garble_the_error() {
		$this->respond( 400, 'Invalid number 21211' );

		$result = $this->channel->json( 'https://example.org/v1/send?v=1', array(), array( 'X-Version' => '1' ) );

		$this->assertSame( 'Fake HTTP returned HTTP 400: Invalid number 21211', $result->get_error_message() );
	}

	public function test_post_json_sets_one_content_type() {
		$this->channel->json(
			self::URL,
			array(),
			array(
				'content-type' => 'text/plain',
				'X-Token'      => 'abc',
			)
		);

		$this->assertSame(
			array(
				'X-Token'      => 'abc',
				'Content-Type' => 'application/json; charset=utf-8',
			),
			$this->requests[0]['args']['headers']
		);
	}

	public function test_a_json_error_message_is_redacted_too() {
		$this->respond( 404, wp_json_encode( array( 'message' => 'Not found: ' . self::URL ) ) );

		$result = $this->channel->json( self::URL, array() );

		$this->assertSame( 'Fake HTTP returned HTTP 404: Not found: [redacted]', $result->get_error_message() );
	}
}
