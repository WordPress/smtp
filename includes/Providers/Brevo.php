<?php
/**
 * Class WordPress\SMTP\Providers\Brevo
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

use WordPress\SMTP\Connection_Errors;

/**
 * Sends email through the Brevo (formerly Sendinblue) transactional email API.
 *
 * The site stores a Brevo API key. Each email is posted as JSON to the `smtp/email` endpoint,
 * built from the recipients, content, headers and attachments PHPMailer holds, since the API does
 * not accept a raw MIME message.
 *
 * @since 1.3.0
 */
class Brevo {
	use Api_Request_Helpers;

	/**
	 * Brevo API endpoint that sends a transactional email.
	 *
	 * @since 1.3.0
	 */
	const SEND_URL = 'https://api.brevo.com/v3/smtp/email';

	/**
	 * Returns the provider definition.
	 *
	 * @since 1.3.0
	 *
	 * @return array Provider definition, see {@see \WordPress\SMTP\Provider_Registry}.
	 */
	public function get_provider(): array {
		return array(
			'label'       => __( 'Brevo', 'smtp' ),
			'description' => __( 'Send through your Brevo account. Uses the Brevo API, so you only need an API key.', 'smtp' ),
			'required'    => array( 'brevo_api_key' ),
			'fields'      => array(
				'brevo_api_key' => array(
					'label'       => __( 'API key', 'smtp' ),
					'type'        => 'password',
					'constant'    => 'SMTP_BREVO_API_KEY',
					'description' => __( 'Create it in Brevo under SMTP & API > API keys. The From email must be a sender or domain verified in Brevo.', 'smtp' ),
				),
			),
			'send'        => array( $this, 'send' ),
			// Brevo limits depend on the plan of the account, so none are set by default.
			'rate_limits' => array(),
		);
	}

	/**
	 * Delivers the email through the Brevo API.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the email ready to send.
	 * @param array                          $values    Resolved field values.
	 * @return true|\WP_Error True when Brevo accepted the email.
	 */
	public function send( $phpmailer, array $values ) {
		$body = $this->get_body( $phpmailer );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$response = wp_remote_post(
			self::SEND_URL,
			array(
				// PHPMailer property names are not snake_case.
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'timeout' => (int) $phpmailer->Timeout,
				'headers' => array(
					'api-key'      => (string) $values['brevo_api_key'],
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		return new \WP_Error(
			'smtp_brevo_send',
			sprintf(
				/* translators: 1: HTTP status code, 2: error message returned by Brevo */
				__( 'Brevo refused the email (HTTP %1$d): %2$s', 'smtp' ),
				$code,
				self::get_error_message( $response, (string) $values['brevo_api_key'], array( self::class, 'parse_error' ) )
			),
			array( Connection_Errors::DATA_KEY => 401 === $code )
		);
	}

	/**
	 * Returns the request body of the Brevo API for the email.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the email ready to send.
	 * @return array|\WP_Error Request body, or an error when an attachment cannot be read.
	 */
	private function get_body( $phpmailer ) {
		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$body = array(
			'sender'  => self::contact( $phpmailer->From, $phpmailer->FromName ),
			'to'      => self::contacts( $phpmailer->getToAddresses() ),
			'subject' => (string) $phpmailer->Subject,
		);

		// The API needs a To recipient, so an email with only CC or BCC goes to the sender.
		if ( ! $body['to'] ) {
			$body['to'] = array( $body['sender'] );
		}

		// PHPMailer switches an HTML email with a text version to multipart/alternative before sending.
		if ( in_array( $phpmailer->ContentType, array( 'text/html', 'multipart/alternative' ), true ) ) {
			$body['htmlContent'] = (string) $phpmailer->Body;
			if ( '' !== (string) $phpmailer->AltBody ) {
				$body['textContent'] = (string) $phpmailer->AltBody;
			}
		} else {
			$body['textContent'] = (string) $phpmailer->Body;
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$cc = self::contacts( $phpmailer->getCcAddresses() );
		if ( $cc ) {
			$body['cc'] = $cc;
		}

		$bcc = self::contacts( $phpmailer->getBccAddresses() );
		if ( $bcc ) {
			$body['bcc'] = $bcc;
		}

		// Brevo accepts a single Reply-To address.
		$reply_to = self::contacts( $phpmailer->getReplyToAddresses() );
		if ( $reply_to ) {
			$body['replyTo'] = $reply_to[0];
		}

		$headers = array();
		foreach ( $phpmailer->getCustomHeaders() as $header ) {
			$headers[ (string) $header[0] ] = (string) $header[1];
		}
		if ( $headers ) {
			$body['headers'] = $headers;
		}

		// JSON needs UTF-8, so text in another charset is converted. Attachments are base64 and added after.
		$body = self::to_utf8( $body, (string) $phpmailer->CharSet ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$attachments = self::read_attachments( $phpmailer, 'smtp_brevo_attachment' );
		if ( is_wp_error( $attachments ) ) {
			return $attachments;
		}
		if ( $attachments ) {
			// Brevo has no inline (`cid:`) attachments, so inline images are sent as regular attachments.
			foreach ( $attachments as $attachment ) {
				$body['attachment'][] = array(
					'content' => $attachment['content'],
					'name'    => $attachment['name'],
				);
			}
		}

		return $body;
	}

	/**
	 * Returns the message of a Brevo error body.
	 *
	 * @since 1.4.0
	 *
	 * @param array $body Decoded response body.
	 * @return string Error message, or an empty string when the body is not a Brevo error.
	 */
	private static function parse_error( array $body ): string {
		// Brevo errors have a code, such as `unauthorized`, and a message.
		if ( ! isset( $body['message'] ) || ! is_string( $body['message'] ) ) {
			return '';
		}

		$code = isset( $body['code'] ) && is_string( $body['code'] ) ? $body['code'] : '';

		return '' === $code ? $body['message'] : $code . ': ' . $body['message'];
	}
}
