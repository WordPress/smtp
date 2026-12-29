<?php
/**
 * Class WordPress\SMTP\Providers\SendLayer
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

use WordPress\SMTP\Connection_Errors;

/**
 * Sends email through the SendLayer email API.
 *
 * The site stores a SendLayer API key. Each email is posted as JSON to the `email` endpoint,
 * built from the recipients, content, headers and attachments PHPMailer holds, since the API does
 * not accept a raw MIME message.
 *
 * @since 1.3.0
 */
class SendLayer {
	use Api_Request_Helpers;

	/**
	 * SendLayer API endpoint that sends an email.
	 *
	 * @since 1.3.0
	 */
	const SEND_URL = 'https://console.sendlayer.com/api/v1/email';

	/**
	 * Returns the provider definition.
	 *
	 * @since 1.3.0
	 *
	 * @return array Provider definition, see {@see \WordPress\SMTP\Provider_Registry}.
	 */
	public function get_provider(): array {
		return array(
			'label'       => __( 'SendLayer', 'smtp' ),
			'description' => __( 'Send through your SendLayer account. Uses the SendLayer API, so you only need an API key.', 'smtp' ),
			'required'    => array( 'sendlayer_api_key' ),
			'fields'      => array(
				'sendlayer_api_key' => array(
					'label'       => __( 'API key', 'smtp' ),
					'type'        => 'password',
					'constant'    => 'SMTP_SENDLAYER_API_KEY',
					'description' => __( 'Find it in SendLayer under Settings > API Keys. The From email must use a domain verified in SendLayer.', 'smtp' ),
				),
			),
			'send'        => array( $this, 'send' ),
			// SendLayer limits depend on the plan of the account, so none are set by default.
			'rate_limits' => array(),
		);
	}

	/**
	 * Delivers the email through the SendLayer API.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance, with the email ready to send.
	 * @param array                          $values    Resolved field values.
	 * @return true|\WP_Error True when SendLayer accepted the email.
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
					'Authorization' => 'Bearer ' . (string) $values['sendlayer_api_key'],
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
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
			'smtp_sendlayer_send',
			sprintf(
				/* translators: 1: HTTP status code, 2: error message returned by SendLayer */
				__( 'SendLayer refused the email (HTTP %1$d): %2$s', 'smtp' ),
				$code,
				self::get_error_message( $response, (string) $values['sendlayer_api_key'], array( self::class, 'parse_error' ) )
			),
			array( Connection_Errors::DATA_KEY => 401 === $code )
		);
	}

	/**
	 * Returns the request body of the SendLayer API for the email.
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
			'From'    => self::contact( $phpmailer->From, $phpmailer->FromName ),
			'To'      => self::contacts( $phpmailer->getToAddresses() ),
			'Subject' => (string) $phpmailer->Subject,
		);

		// The API needs a To recipient, so an email with only CC or BCC goes to the sender.
		if ( ! $body['To'] ) {
			$body['To'] = array( $body['From'] );
		}

		// PHPMailer switches an HTML email with a text version to multipart/alternative before sending.
		if ( in_array( $phpmailer->ContentType, array( 'text/html', 'multipart/alternative' ), true ) ) {
			$body['ContentType'] = 'HTML';
			$body['HTMLContent'] = (string) $phpmailer->Body;
			if ( '' !== (string) $phpmailer->AltBody ) {
				$body['PlainContent'] = (string) $phpmailer->AltBody;
			}
		} else {
			$body['ContentType']  = 'Text';
			$body['PlainContent'] = (string) $phpmailer->Body;
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$lists = array(
			'CC'      => $phpmailer->getCcAddresses(),
			'BCC'     => $phpmailer->getBccAddresses(),
			'ReplyTo' => $phpmailer->getReplyToAddresses(),
		);
		foreach ( $lists as $key => $addresses ) {
			if ( $addresses ) {
				$body[ $key ] = self::contacts( $addresses );
			}
		}

		$headers = array();
		foreach ( $phpmailer->getCustomHeaders() as $header ) {
			$headers[ (string) $header[0] ] = (string) $header[1];
		}
		if ( $headers ) {
			$body['Headers'] = $headers;
		}

		// JSON needs UTF-8, so text in another charset is converted. Attachments are base64 and added after.
		$body = self::to_utf8( $body, (string) $phpmailer->CharSet ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$attachments = self::read_attachments( $phpmailer, 'smtp_sendlayer_attachment' );
		if ( is_wp_error( $attachments ) ) {
			return $attachments;
		}
		if ( $attachments ) {
			// SendLayer drops attachments with an `inline` disposition, so inline (`cid:`) images are
			// sent as regular attachments.
			foreach ( $attachments as $attachment ) {
				$body['Attachments'][] = array(
					'Content'     => $attachment['content'],
					'Type'        => $attachment['type'],
					'Filename'    => $attachment['name'],
					'Disposition' => 'attachment',
				);
			}
		}

		return $body;
	}

	/**
	 * Returns the messages of a SendLayer error body.
	 *
	 * @since 1.4.0
	 *
	 * @param array $body Decoded response body.
	 * @return string Error messages, or an empty string when the body is not a SendLayer error.
	 */
	private static function parse_error( array $body ): string {
		// SendLayer errors are a list of numeric codes and messages.
		if ( ! isset( $body['Errors'] ) || ! is_array( $body['Errors'] ) ) {
			return '';
		}

		$messages = array();
		foreach ( $body['Errors'] as $error ) {
			if ( is_array( $error ) && isset( $error['Message'] ) && is_string( $error['Message'] ) ) {
				$messages[] = isset( $error['Code'] ) && is_scalar( $error['Code'] ) ? $error['Code'] . ': ' . $error['Message'] : $error['Message'];
			}
		}

		return implode( '; ', $messages );
	}
}
