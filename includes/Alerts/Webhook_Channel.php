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
class Webhook_Channel extends Http_Channel implements Recovery_Channel {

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
	 * The webhook URL can be defined with `SMTP_WEBHOOK_URL`.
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
				'constant'    => 'SMTP_WEBHOOK_URL',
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

		if ( '' !== $url && ! self::is_allowed_url( $url ) ) {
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

		// Resolve the host again, in case DNS changed since the URL was saved.
		if ( ! self::is_allowed_destination( $values['url'] ) ) {
			return new \WP_Error( 'smtp_webhook_url_not_allowed', __( 'The webhook URL points to an address that is not allowed.', 'smtp' ) );
		}

		// Some services put the token in the host name, and an answer can change its case.
		$host    = (string) wp_parse_url( $values['url'], PHP_URL_HOST );
		$secrets = array( $host, strtolower( $host ), strtoupper( $host ) );

		// A service can return one label, without the rest of the host name. Only a label that looks
		// like a token is removed, so words like "api" or "hooks" stay readable in an error.
		foreach ( explode( '.', $host ) as $label ) {
			if ( strlen( $label ) < 10 && ! preg_match( '/[0-9]/', $label ) ) {
				continue;
			}

			$secrets[] = $label;
			$secrets[] = strtolower( $label );
			$secrets[] = strtoupper( $label );
		}

		return $this->post_json( $values['url'], $this->build_payload( $alert ), array(), $secrets );
	}

	/**
	 * Builds the JSON payload of an alert.
	 *
	 * A test alert has the same keys with empty values, so a receiver can be set up with it.
	 * A recovery alert also has them, and adds the name of the connection.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Added the `recovery` event.
	 *
	 * @param Alert $alert Alert to describe.
	 * @return array Payload.
	 */
	public function build_payload( Alert $alert ): array {
		$message = new Alert_Message( $alert );

		$payload = array(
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

		if ( Alert::TYPE_RECOVERY === $alert->get_type() ) {
			$payload['connection'] = $alert->get_connection();
		}

		return $payload;
	}

	/**
	 * Whether a URL is an https URL that WordPress allows.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url URL.
	 * @return bool True for an allowed https URL.
	 */
	private static function is_allowed_url( string $url ): bool {
		return self::is_https_url( $url ) && wp_http_validate_url( $url ) && self::is_allowed_destination( $url );
	}

	/**
	 * Whether the host of a URL resolves to a public address.
	 *
	 * WordPress 6.3 accepts IPv4 link-local addresses in `wp_http_validate_url()`, and DNS can
	 * change after the URL was saved. Every IPv4 and IPv6 address of the host is checked. An
	 * unresolvable host is left to the WordPress HTTP API.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url URL.
	 * @return bool True when every address of the host is public or can not be resolved yet.
	 */
	private static function is_allowed_destination( string $url ): bool {
		$host      = trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' );
		$addresses = false !== filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : static::resolve_addresses( $host );

		if ( array() === $addresses ) {
			return true;
		}

		foreach ( $addresses as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				// Keep the core escape hatch for a service on a private address.
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
				return (bool) apply_filters( 'http_request_host_is_external', false, $host, $url );
			}
		}

		return true;
	}

	/**
	 * Resolves the IPv4 and IPv6 addresses of a host.
	 *
	 * @since 1.3.0
	 *
	 * @param string $host Host name.
	 * @return string[] IP addresses. Empty when the host can not be resolved.
	 */
	protected static function resolve_addresses( string $host ): array {
		$addresses = array();

		if ( function_exists( 'dns_get_record' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A DNS failure is expected and handled.
			$records = @dns_get_record( $host, DNS_A | DNS_AAAA );

			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( isset( $record['ip'] ) ) {
					$addresses[] = (string) $record['ip'];
				}

				if ( isset( $record['ipv6'] ) ) {
					$addresses[] = (string) $record['ipv6'];
				}
			}
		}

		if ( array() === $addresses ) {
			$ip = gethostbyname( $host );

			if ( $ip !== $host ) {
				$addresses[] = $ip;
			}
		}

		return array_values( array_unique( $addresses ) );
	}

	/**
	 * Whether an IP address is public.
	 *
	 * PHP does not treat the shared address space of RFC 6598 as private or reserved, so IPv4
	 * addresses in 100.64.0.0/10 are excluded here. Older PHP versions do not reject a private
	 * IPv4 address embedded in IPv4-mapped IPv6 notation, so that is checked as IPv4 too.
	 *
	 * @since 1.3.0
	 *
	 * @param string $ip IP address.
	 * @return bool True when the address is public.
	 */
	private static function is_public_ip( string $ip ): bool {
		$binary = inet_pton( $ip );

		if ( is_string( $binary ) && 16 === strlen( $binary ) && str_repeat( "\0", 10 ) === substr( $binary, 0, 10 ) && "\xff\xff" === substr( $binary, 10, 2 ) ) {
			$ip = (string) inet_ntop( substr( $binary, 12, 4 ) );
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return true;
		}

		$number = ip2long( $ip );

		return false === $number || $number < ip2long( '100.64.0.0' ) || $number > ip2long( '100.127.255.255' );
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
