<?php
/**
 * Class WordPress\SMTP\Alerts\Slack_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Sends alerts to Slack through an Incoming Webhook.
 *
 * @since 1.2.0
 */
class Slack_Channel extends Http_Channel implements Recovery_Channel {

	/**
	 * Returns the channel ID.
	 *
	 * @since 1.2.0
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'slack';
	}

	/**
	 * Returns the channel name.
	 *
	 * @since 1.2.0
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return __( 'Slack', 'smtp' );
	}

	/**
	 * Returns the settings fields.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 The webhook URL can be defined with `SMTP_SLACK_WEBHOOK_URL`.
	 *
	 * @return array[] Fields keyed by field key.
	 */
	public function get_fields(): array {
		return array(
			'webhook_url' => array(
				'label'       => __( 'Webhook URL', 'smtp' ),
				'type'        => 'password',
				'description' => __( 'The Incoming Webhook URL of your Slack channel. It starts with https://hooks.slack.com/ and is stored as a secret.', 'smtp' ),
				'constant'    => 'SMTP_SLACK_WEBHOOK_URL',
			),
		);
	}

	/**
	 * Sanitizes the submitted values.
	 *
	 * @since 1.2.0
	 *
	 * @param string[] $input Submitted values keyed by field key.
	 * @return string[] Sanitized values keyed by field key.
	 */
	public function sanitize_settings( array $input ): array {
		$url = isset( $input['webhook_url'] ) && is_string( $input['webhook_url'] ) ? trim( $input['webhook_url'] ) : '';

		if ( '' !== $url && ! self::is_webhook_url( $url ) ) {
			add_settings_error(
				Alert_Settings::OPTION,
				'smtp_slack_webhook_url',
				__( 'The Slack webhook URL must start with https://hooks.slack.com/. The previously saved URL was kept.', 'smtp' )
			);
			$url = '';
		}

		return array( 'webhook_url' => $url );
	}

	/**
	 * Whether a webhook URL is set.
	 *
	 * @since 1.2.0
	 *
	 * @param string[] $values Saved values keyed by field key.
	 * @return bool True when alerts can be sent.
	 */
	public function is_configured( array $values ): bool {
		return isset( $values['webhook_url'] ) && self::is_webhook_url( (string) $values['webhook_url'] );
	}

	/**
	 * Posts the alert to the Slack webhook.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert    $alert  Alert to deliver.
	 * @param string[] $values Saved values keyed by field key.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send( Alert $alert, array $values ) {
		if ( ! $this->is_configured( $values ) ) {
			return new \WP_Error( 'smtp_slack_not_configured', __( 'The Slack webhook URL is missing or invalid.', 'smtp' ) );
		}

		return $this->post_json( $values['webhook_url'], array( 'text' => $this->build_message( $alert ) ) );
	}

	/**
	 * Builds the Slack message, in Slack mrkdwn.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert $alert Alert to describe.
	 * @return string Message text.
	 */
	public function build_message( Alert $alert ): string {
		$message = new Alert_Message( $alert );
		$link    = self::link( $message->get_site_url(), self::escape( $message->get_site_name() ) );
		$title   = sprintf( $message->get_title(), $link );

		if ( in_array( $alert->get_type(), array( Alert::TYPE_TEST, Alert::TYPE_RECOVERY ), true ) ) {
			return ':white_check_mark: ' . $title . ' ' . self::escape( $message->get_summary() );
		}

		$lines = array( ':warning: *' . $title . '*' );

		foreach ( $message->get_fields() as $field ) {
			$lines[] = '*' . $field['label'] . ':* ' . self::escape( $field['value'] );
		}

		if ( '' !== $message->get_failures_text() ) {
			$lines[] = $message->get_failures_text();
		}

		$lines[] = self::link( $message->get_log_url(), self::escape( $message->get_log_label() ) );

		return implode( "\n", $lines );
	}

	/**
	 * Whether a URL is a Slack webhook URL.
	 *
	 * @since 1.2.0
	 *
	 * @param string $url URL.
	 * @return bool True for an https://hooks.slack.com/ URL.
	 */
	private static function is_webhook_url( string $url ): bool {
		return 1 === preg_match( '#^https://hooks\.slack\.com/[^\s]+$#', $url );
	}

	/**
	 * Builds a Slack mrkdwn link.
	 *
	 * The URL is not HTML-escaped, so query strings keep their `&`. Characters that would
	 * end the link early are percent-encoded.
	 *
	 * @since 1.2.0
	 *
	 * @param string $url  URL.
	 * @param string $text Link text, already escaped.
	 * @return string Slack link.
	 */
	private static function link( string $url, string $text ): string {
		$url = str_replace( array( '<', '>', '|', ' ' ), array( '%3C', '%3E', '%7C', '%20' ), esc_url_raw( $url ) );

		return '<' . $url . '|' . $text . '>';
	}

	/**
	 * Escapes the characters Slack mrkdwn reserves for links and mentions.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text Plain text.
	 * @return string Escaped text.
	 */
	private static function escape( string $text ): string {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text );
	}
}
