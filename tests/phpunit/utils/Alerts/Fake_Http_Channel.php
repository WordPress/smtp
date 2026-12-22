<?php
/**
 * HTTP alert channel used by the tests.
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils\Alerts;

use WordPress\SMTP\Alerts\Alert;
use WordPress\SMTP\Alerts\Http_Channel;

/**
 * Exposes the request helpers of the HTTP channel base class.
 */
class Fake_Http_Channel extends Http_Channel {

	/**
	 * Channel ID.
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'fake_http';
	}

	/**
	 * Returns the channel name.
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return 'Fake HTTP';
	}

	/**
	 * Returns the settings fields.
	 *
	 * @return array[] Fields.
	 */
	public function get_fields(): array {
		return array();
	}

	/**
	 * Sanitizes the values.
	 *
	 * @param string[] $input Values.
	 * @return string[] Values.
	 */
	public function sanitize_settings( array $input ): array {
		return $input;
	}

	/**
	 * Always configured.
	 *
	 * @param string[] $values Values.
	 * @return bool True.
	 */
	public function is_configured( array $values ): bool {
		return true;
	}

	/**
	 * Sends nothing, the tests call the helpers directly.
	 *
	 * @param Alert    $alert  Alert.
	 * @param string[] $values Values.
	 * @return true Result.
	 */
	public function send( Alert $alert, array $values ) {
		return true;
	}

	/**
	 * Posts JSON.
	 *
	 * @param string   $url     URL.
	 * @param array    $data    Data.
	 * @param string[] $headers Headers.
	 * @return true|\WP_Error Result.
	 */
	public function json( string $url, array $data, array $headers = array() ) {
		return $this->post_json( $url, $data, $headers );
	}

	/**
	 * Posts a form.
	 *
	 * @param string   $url     URL.
	 * @param array    $data    Data.
	 * @param string[] $headers Headers.
	 * @return true|\WP_Error Result.
	 */
	public function form( string $url, array $data, array $headers = array() ) {
		return $this->post_form( $url, $data, $headers );
	}
}
