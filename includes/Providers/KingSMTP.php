<?php
/**
 * Class WordPress\SMTP\Providers\KingSMTP
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

/**
 * Sends email through the KingSMTP email API.
 *
 * The site stores a KingSMTP API key. Each email is posted to the `send/raw` endpoint as the MIME
 * message PHPMailer built, so inline images, attachments, custom headers and every Reply-To address
 * arrive as they were set.
 *
 * @since 1.4.0
 */
class KingSMTP {

	/**
	 * KingSMTP API endpoint that sends a raw email.
	 *
	 * @since 1.4.0
	 */
	const SEND_URL = 'https://kingmailer.org/api/v1/send/raw';

	/**
	 * Returns the provider definition.
	 *
	 * @since 1.4.0
	 *
	 * @return array Provider definition, see {@see \WordPress\SMTP\Provider_Registry}.
	 */
	public function get_provider(): array {
		return array(
			'label'       => __( 'KingSMTP', 'smtp' ),
			'description' => __( 'Send through your KingSMTP account. Uses the KingSMTP API, so you only need an API key.', 'smtp' ),
			'required'    => array( 'kingsmtp_api_key' ),
			'fields'      => array(
				'kingsmtp_api_key' => array(
					'label'       => __( 'API key', 'smtp' ),
					'type'        => 'password',
					'constant'    => 'SMTP_KINGSMTP_API_KEY',
					'description' => __( 'Find it in your KingSMTP dashboard under Credentials > API. The From email must use a domain verified in KingSMTP.', 'smtp' ),
				),
			),
			'send'        => array( $this, 'send' ),
			// KingSMTP limits depend on the plan of the account, so none are set by default.
			'rate_limits' => array(),
		);
	}

	/**
	 * Delivers the email through the KingSMTP API.
	 *
	 * @since 1.4.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the MIME message built.
	 * @param array                          $values    Resolved field values.
	 * @return true|\WP_Error True when KingSMTP accepted the email.
	 */
	public function send( $phpmailer, array $values ) {
		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$timeout = (int) $phpmailer->Timeout;
		$from    = (string) $phpmailer->From;
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$body = array(
			'mail_from' => $from,
			'rcpt_to'   => self::get_recipients( $phpmailer ),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The KingSMTP API requires a base64 encoded message.
			'data'      => base64_encode( self::get_raw_message( $phpmailer ) ),
		);

		$response = wp_remote_post(
			self::SEND_URL,
			array(
				'timeout' => $timeout,
				'headers' => array(
					'X-Server-API-Key' => (string) $values['kingsmtp_api_key'],
					'Accept'           => 'application/json',
					'Content-Type'     => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code   = (int) wp_remote_retrieve_response_code( $response );
		$result = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		// The API also answers a refused email with HTTP 200: only the status in the body tells.
		if ( 200 === $code && is_array( $result ) && 'success' === ( $result['status'] ?? '' ) ) {
			return true;
		}

		return new \WP_Error(
			'smtp_kingsmtp_send',
			sprintf(
				/* translators: 1: HTTP status code, 2: error message returned by KingSMTP */
				__( 'KingSMTP refused the email (HTTP %1$d): %2$s', 'smtp' ),
				$code,
				self::get_error_message( $response, (string) $values['kingsmtp_api_key'] )
			)
		);
	}

	/**
	 * Returns every recipient of the email: To, Cc and Bcc.
	 *
	 * @since 1.4.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @return string[] Email addresses.
	 */
	private static function get_recipients( $phpmailer ): array {
		$addresses = array_merge(
			$phpmailer->getToAddresses(),
			$phpmailer->getCcAddresses(),
			$phpmailer->getBccAddresses()
		);

		return array_values( array_unique( array_map( 'strval', array_column( $addresses, 0 ) ) ) );
	}

	/**
	 * Returns the MIME message for the KingSMTP API, without the Bcc header.
	 *
	 * The API delivers the message as it is, to the recipients of the request. PHPMailer writes the
	 * Bcc header when its mailer is `mail`, so it is removed here: otherwise every recipient would
	 * see the hidden ones. PHPMailer may also end lines with a single line feed, while the API needs
	 * the CRLF line endings of an email to find the end of the headers.
	 *
	 * @since 1.4.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the MIME message built.
	 * @return string MIME message.
	 */
	private static function get_raw_message( $phpmailer ): string {
		$message = (string) preg_replace( '/\r\n|\r|\n/', "\r\n", $phpmailer->getSentMIMEMessage() );
		$parts   = explode( "\r\n\r\n", $message, 2 );

		// A long header continues on the next lines, which start with a space or a tab.
		$parts[0] = rtrim( (string) preg_replace( '/^Bcc:.*(?:\r\n[ \t].*)*(?:\r\n|\z)/mi', '', $parts[0] ), "\r\n" );

		return implode( "\r\n\r\n", $parts );
	}

	/**
	 * Returns the error message of a KingSMTP API response.
	 *
	 * @since 1.4.0
	 *
	 * @param array  $response HTTP response.
	 * @param string $api_key  API key, redacted before the message is shortened so no part of it is left.
	 * @return string Error message, or the response body when it has no known error format.
	 */
	private static function get_error_message( $response, string $api_key = '' ): string {
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		// Only the message is used: the error data of an invalid API key repeats that key.
		if ( is_array( $body ) && isset( $body['data']['message'] ) && is_string( $body['data']['message'] ) ) {
			$raw = $body['data']['message'];
		}

		$raw = trim( wp_strip_all_tags( $raw ) );
		if ( '' !== $api_key ) {
			$raw = str_replace( $api_key, '[redacted]', $raw );
		}

		return '' === $raw ? __( 'No error message was returned.', 'smtp' ) : substr( $raw, 0, 200 );
	}
}
