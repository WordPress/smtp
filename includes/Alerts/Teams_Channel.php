<?php
/**
 * Class WordPress\SMTP\Alerts\Teams_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Sends alerts to a Microsoft Teams channel or chat through a Workflows webhook.
 *
 * @since 1.3.0
 */
class Teams_Channel extends Http_Channel implements Recovery_Channel {

	/**
	 * Highest length of the error. Teams accepts 28 KB per message, so the limits are generous.
	 *
	 * @since 1.3.0
	 */
	const ERROR_TEXT_LENGTH = 500;

	/**
	 * Highest length of the site name and of every other value.
	 *
	 * @since 1.3.0
	 */
	const VALUE_LENGTH = 200;

	/**
	 * Host names of the retired Office 365 connectors, which no longer deliver anything.
	 *
	 * @since 1.3.0
	 */
	const LEGACY_HOSTS = array( 'webhook.office.com', 'outlook.office.com', 'outlook.office365.com' );

	/**
	 * Characters that Teams reads as markdown or as a tag.
	 *
	 * @since 1.3.0
	 */
	const SPECIAL_CHARACTERS = '#([\\\\*_~`<>\[\]()])#';

	/**
	 * Returns the channel ID.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'teams';
	}

	/**
	 * Returns the channel name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return __( 'Microsoft Teams', 'smtp' );
	}

	/**
	 * Returns the settings fields.
	 *
	 * The webhook URL can be defined with `SMTP_TEAMS_WEBHOOK_URL`.
	 *
	 * @since 1.3.0
	 *
	 * @return array[] Fields keyed by field key.
	 */
	public function get_fields(): array {
		return array(
			'webhook_url' => array(
				'label'       => __( 'Webhook URL', 'smtp' ),
				'type'        => 'password',
				'description' => __( 'The URL of a Workflows webhook ("Send webhook alerts to a channel"). It is stored as a secret. Messages are posted by the Workflows bot, and its name and icon can not be changed. How to create one: https://support.microsoft.com/en-us/workflows/send-messages-in-teams-using-incoming-webhooks', 'smtp' ),
				'constant'    => 'SMTP_TEAMS_WEBHOOK_URL',
			),
		);
	}

	/**
	 * Sanitizes the submitted values.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $input Submitted values keyed by field key.
	 * @return string[] Sanitized values keyed by field key.
	 */
	public function sanitize_settings( array $input ): array {
		$url = isset( $input['webhook_url'] ) && is_string( $input['webhook_url'] ) ? trim( $input['webhook_url'] ) : '';

		if ( '' !== $url && ! self::is_webhook_url( $url ) ) {
			add_settings_error( Alert_Settings::OPTION, 'smtp_teams_webhook_url', self::get_url_error( $url ) );
			$url = '';
		}

		return array( 'webhook_url' => $url );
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
		return isset( $values['webhook_url'] ) && self::is_webhook_url( (string) $values['webhook_url'] );
	}

	/**
	 * Posts the alert to the Teams webhook.
	 *
	 * Workflows answers 202 Accepted, which counts as success like any other 2xx.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert    $alert  Alert to deliver.
	 * @param string[] $values Saved values keyed by field key.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send( Alert $alert, array $values ) {
		if ( ! $this->is_configured( $values ) ) {
			return new \WP_Error( 'smtp_teams_not_configured', __( 'The Microsoft Teams webhook URL is missing or invalid.', 'smtp' ) );
		}

		return $this->post_json( $values['webhook_url'], $this->build_payload( $alert ) );
	}

	/**
	 * Builds the message, with one Adaptive Card attachment.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert $alert Alert to describe.
	 * @return array Message to encode as JSON.
	 */
	public function build_payload( Alert $alert ): array {
		$message = new Alert_Message( $alert );
		$link    = '[' . self::escape( Alert_Message::truncate( $message->get_site_name(), self::VALUE_LENGTH ) ) . '](' . str_replace( array( '(', ')' ), array( '%28', '%29' ), esc_url_raw( $message->get_site_url() ) ) . ')';
		$title   = sprintf( self::escape( $message->get_title() ), $link );

		$card = array(
			'$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
			'type'    => 'AdaptiveCard',
			'version' => '1.2',
			'body'    => array(),
		);

		if ( in_array( $alert->get_type(), array( Alert::TYPE_TEST, Alert::TYPE_RECOVERY ), true ) ) {
			$card['body'][] = self::text( '✅ ' . $title . ' ' . self::escape( $message->get_summary() ) );
		} else {
			$card['body'][] = self::text( $title, array( 'weight' => 'Bolder' ) );
			$card['body'][] = array(
				'type'  => 'FactSet',
				'facts' => $this->get_facts( $alert, $message ),
			);

			$card['actions'] = array(
				array(
					'type'  => 'Action.OpenUrl',
					'title' => $message->get_log_label(),
					'url'   => esc_url_raw( $message->get_log_url() ),
				),
			);
		}

		return array(
			'type'        => 'message',
			'attachments' => array(
				array(
					'contentType' => 'application/vnd.microsoft.card.adaptive',
					'content'     => $card,
				),
			),
		);
	}

	/**
	 * Builds the facts of a failure.
	 *
	 * Values are cut before they are escaped, so no escape is ever cut in half.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert         $alert   Alert to describe.
	 * @param Alert_Message $message Message to describe.
	 * @return array[] Facts, each with a `title` and a `value`.
	 */
	private function get_facts( Alert $alert, Alert_Message $message ): array {
		$facts = array();

		foreach ( $message->get_fields() as $field ) {
			// The error gets the most room.
			$limit   = __( 'Error', 'smtp' ) === $field['label'] ? self::ERROR_TEXT_LENGTH : self::VALUE_LENGTH;
			$facts[] = array(
				'title' => $field['label'],
				'value' => self::escape( Alert_Message::truncate( $field['value'], $limit ) ),
			);
		}

		if ( $alert->get_failures() > 1 ) {
			$facts[] = array(
				'title' => __( 'Failed since the previous alert', 'smtp' ),
				'value' => (string) $alert->get_failures(),
			);
		}

		return $facts;
	}

	/**
	 * Returns the host names a Workflows webhook can use.
	 *
	 * @since 1.3.0
	 *
	 * @return string[] Domain names. A webhook host must be a subdomain of one of them.
	 */
	public static function get_webhook_hosts(): array {
		/**
		 * Filters the domains of Microsoft Teams Workflows webhooks.
		 *
		 * Microsoft has moved the webhook URLs before. Add the new domain here when it does so again.
		 *
		 * @since 1.3.0
		 *
		 * @param string[] $hosts Domain names. Default `logic.azure.com` and `api.powerplatform.com`.
		 */
		$hosts = apply_filters( 'smtp_teams_webhook_hosts', array( 'logic.azure.com', 'api.powerplatform.com' ) );

		return array_values( array_filter( array_map( 'strtolower', array_filter( is_array( $hosts ) ? $hosts : array(), 'is_string' ) ) ) );
	}

	/**
	 * Whether a text is a Workflows webhook URL.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url Text to check.
	 * @return bool True for a webhook URL.
	 */
	private static function is_webhook_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';

		// Only plain host name characters, since a parser can read a backslash or a percent escape as part of the host.
		if ( 1 !== preg_match( '#^[a-z0-9.-]+$#', $host ) || 1 === preg_match( '#\s#', $url ) ) {
			return false;
		}

		// The signature is part of the URL, so only the plain parts are allowed around it.
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) || 443 !== ( $parts['port'] ?? 443 ) ) {
			return false;
		}

		return '' !== self::match_host( $host, self::get_webhook_hosts() );
	}

	/**
	 * Returns the domain a host belongs to.
	 *
	 * @since 1.3.0
	 *
	 * @param string   $host    Host name.
	 * @param string[] $domains Domain names.
	 * @return string The matching domain, empty when the host is not a subdomain of any.
	 */
	private static function match_host( string $host, array $domains ): string {
		foreach ( $domains as $domain ) {
			// The dot keeps "evil-logic.azure.com" out, and the length check rejects the bare domain.
			if ( strlen( $host ) > strlen( $domain ) + 1 && 0 === substr_compare( $host, '.' . $domain, -strlen( $domain ) - 1 ) ) {
				return $domain;
			}
		}

		return '';
	}

	/**
	 * Builds the message of a rejected URL.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url Rejected URL.
	 * @return string Message.
	 */
	private static function get_url_error( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' !== self::match_host( $host, self::LEGACY_HOSTS ) || in_array( $host, self::LEGACY_HOSTS, true ) ) {
			return __( 'That is the URL of an Office 365 connector, which Microsoft has retired. Create a webhook with the Workflows app instead: in Teams, open the channel, choose More options, Workflows, then "Send webhook alerts to a channel", and paste its URL. The URL was not saved.', 'smtp' );
		}

		return sprintf(
			/* translators: %s: list of domain names */
			__( 'The Microsoft Teams webhook URL must be a Workflows webhook URL: https, on one of these domains: %s. The URL was not saved.', 'smtp' ),
			implode( ', ', self::get_webhook_hosts() )
		);
	}

	/**
	 * Builds a text block.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text       Text, already escaped.
	 * @param array  $properties Optional. More block properties. Default empty.
	 * @return array Adaptive Card element.
	 */
	private static function text( string $text, array $properties = array() ): array {
		return array_merge(
			array(
				'type' => 'TextBlock',
				'text' => $text,
				'wrap' => true,
			),
			$properties
		);
	}

	/**
	 * Escapes a text so Teams shows it as it is.
	 *
	 * Cards read basic markdown in their text, and `<` could start a tag.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text Plain text.
	 * @return string Escaped text.
	 */
	private static function escape( string $text ): string {
		return (string) preg_replace( self::SPECIAL_CHARACTERS, '\\\\$1', $text );
	}
}
