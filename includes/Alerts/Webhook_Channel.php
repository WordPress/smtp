<?php
/**
 * Class WordPress\SMTP\Alerts\Webhook_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Posts alerts as JSON to any URL, for automation tools and custom receivers.
 *
 * @since 1.3.0
 */
class Webhook_Channel extends Http_Channel {

	/**
	 * Version of the JSON payload. New keys keep it, a removed or changed key raises it.
	 *
	 * @since 1.3.0
	 */
	const PAYLOAD_VERSION = 1;

	/**
	 * Returns the channel ID.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'webhook';
	}

	/**
	 * Returns the channel name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return __( 'Webhook', 'smtp' );
	}

	/**
	 * Returns the settings fields.
	 *
	 * @since 1.3.0
	 *
	 * @return array[] Fields keyed by field key.
	 */
	public function get_fields(): array {
		return array(
			'url' => array(
				'label'       => __( 'Webhook URL', 'smtp' ),
				'type'        => 'password',
				'description' => __( 'Alerts are sent to this address as JSON. It must start with https:// and is stored as a secret.', 'smtp' ),
			),
		);
	}

	/**
	 * Sanitizes the submitted values.
	 *
	 * The URL is also checked with the rules of the request, so a blocked address is reported on save.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $input Submitted values keyed by field key.
	 * @return string[] Sanitized values keyed by field key.
	 */
	public function sanitize_settings( array $input ): array {
		$url = isset( $input['url'] ) && is_string( $input['url'] ) ? trim( $input['url'] ) : '';

		if ( '' !== $url && ( ! self::is_https_url( $url ) || ! wp_http_validate_url( $url ) ) ) {
			add_settings_error(
				Alert_Settings::OPTION,
				'smtp_webhook_url',
				__( 'The webhook URL must start with https:// and point to a public address on port 443, 80 or 8080. The previously saved URL was kept.', 'smtp' )
			);
			$url = '';
		}

		return array( 'url' => $url );
	}

	/**
	 * Whether a webhook URL is set.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $values Saved values keyed by field key.
	 * @return bool True when alerts can be sent.
	 */
	public function is_configured( array $values ): bool {
		return isset( $values['url'] ) && self::is_https_url( (string) $values['url'] );
	}

	/**
	 * Posts the alert to the webhook.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert    $alert  Alert to deliver.
	 * @param string[] $values Saved values keyed by field key.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send( Alert $alert, array $values ) {
		if ( ! $this->is_configured( $values ) ) {
			return new \WP_Error( 'smtp_webhook_not_configured', __( 'The webhook URL is missing or invalid.', 'smtp' ) );
		}

		// Some services put the token in the host name, and an answer may spell it in lower case.
		$host = (string) wp_parse_url( $values['url'], PHP_URL_HOST );

		return $this->post_json( $values['url'], $this->build_payload( $alert ), array(), array( $host, strtolower( $host ) ) );
	}

	/**
	 * Builds the JSON payload of an alert.
	 *
	 * A test alert has the same keys with empty values, so a receiver can be set up with it.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert $alert Alert to describe.
	 * @return array Payload.
	 */
	public function build_payload( Alert $alert ): array {
		$message = new Alert_Message( $alert );

		return array(
			'version'  => self::PAYLOAD_VERSION,
			'event'    => $alert->get_type(),
			'time'     => gmdate( 'c', $alert->get_time() ),
			'site'     => array(
				'name' => $message->get_site_name(),
				'url'  => $message->get_site_url(),
			),
			'email'    => array(
				'error'      => $alert->get_error(),
				'recipients' => $alert->get_recipients(),
				'subject'    => $alert->get_subject(),
			),
			'failures' => $alert->get_failures(),
			'log_url'  => $message->get_log_url(),
		);
	}

	/**
	 * Whether a URL is an https URL.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url URL.
	 * @return bool True for an https:// URL with a host and no spaces.
	 */
	private static function is_https_url( string $url ): bool {
		return 1 === preg_match( '#^https://[^\s/?\#][^\s]*$#i', $url );
	}
}
