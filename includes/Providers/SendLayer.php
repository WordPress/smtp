<?php
/**
 * Class WordPress\SMTP\Providers\SendLayer
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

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
				self::get_error_message( $response, (string) $values['sendlayer_api_key'] )
			)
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

		$attachments = $this->get_attachments( $phpmailer );
		if ( is_wp_error( $attachments ) ) {
			return $attachments;
		}
		if ( $attachments ) {
			$body['Attachments'] = $attachments;
		}

		return $body;
	}

	/**
	 * Returns the attachments of the email in the format of the SendLayer API.
	 *
	 * SendLayer drops attachments with an `inline` disposition, so inline (`cid:`) images are sent
	 * as regular attachments.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @return array[]|\WP_Error Attachments, or an error when a file cannot be read.
	 */
	private function get_attachments( $phpmailer ) {
		$attachments = array();

		foreach ( $phpmailer->getAttachments() as $attachment ) {
			// Each attachment is: path or content, file name, name, encoding, type, is string, disposition, cid.
			$name = '' !== (string) $attachment[2] ? (string) $attachment[2] : (string) $attachment[1];

			if ( ! empty( $attachment[5] ) ) {
				$content = (string) $attachment[0];
			} else {
				$path    = (string) $attachment[0];
				$content = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.
				if ( false === $content ) {
					return new \WP_Error(
						'smtp_sendlayer_attachment',
						sprintf(
							/* translators: %s: attachment file name */
							__( 'Could not read the attachment %s.', 'smtp' ),
							$name
						)
					);
				}
			}

			$attachments[] = array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The SendLayer API requires base64 attachment content.
				'Content'     => base64_encode( $content ),
				'Type'        => (string) $attachment[4],
				'Filename'    => $name,
				'Disposition' => 'attachment',
			);
		}

		return $attachments;
	}

	/**
	 * Returns a list of PHPMailer addresses in the format of the SendLayer API.
	 *
	 * @since 1.3.0
	 *
	 * @param array $addresses Addresses as `array( email, name )` pairs.
	 * @return array[] Contacts.
	 */
	private static function contacts( array $addresses ): array {
		$contacts = array();
		foreach ( $addresses as $address ) {
			$contacts[] = self::contact( (string) $address[0], (string) ( $address[1] ?? '' ) );
		}

		return $contacts;
	}

	/**
	 * Returns a contact in the format of the SendLayer API.
	 *
	 * @since 1.3.0
	 *
	 * @param string $email Email address.
	 * @param string $name  Display name, omitted when empty.
	 * @return array Contact.
	 */
	private static function contact( string $email, string $name ): array {
		$contact = array( 'email' => $email );
		if ( '' !== $name ) {
			$contact['name'] = $name;
		}

		return $contact;
	}

	/**
	 * Converts the strings of the request body from the charset of the email to UTF-8.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $data    Request body.
	 * @param string $charset Charset of the email.
	 * @return array Request body with UTF-8 strings.
	 */
	private static function to_utf8( array $data, string $charset ): array {
		if ( '' === $charset || 'UTF-8' === strtoupper( $charset ) || ! function_exists( 'mb_convert_encoding' ) ) {
			return $data;
		}

		if ( ! in_array( strtoupper( $charset ), array_map( 'strtoupper', mb_list_encodings() ), true ) ) {
			return $data;
		}

		array_walk_recursive(
			$data,
			static function ( &$value ) use ( $charset ) {
				if ( is_string( $value ) ) {
					$value = mb_convert_encoding( $value, 'UTF-8', $charset );
				}
			}
		);

		return $data;
	}

	/**
	 * Returns the error message of a SendLayer API response.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $response HTTP response.
	 * @param string $api_key  API key, redacted before the message is shortened so no part of it is left.
	 * @return string Error message, or the response body when it has no known error format.
	 */
	private static function get_error_message( $response, string $api_key = '' ): string {
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		// SendLayer errors are a list of numeric codes and messages.
		if ( is_array( $body ) && isset( $body['Errors'] ) && is_array( $body['Errors'] ) ) {
			$messages = array();
			foreach ( $body['Errors'] as $error ) {
				if ( is_array( $error ) && isset( $error['Message'] ) && is_string( $error['Message'] ) ) {
					$messages[] = isset( $error['Code'] ) && is_scalar( $error['Code'] ) ? $error['Code'] . ': ' . $error['Message'] : $error['Message'];
				}
			}
			if ( $messages ) {
				$raw = implode( '; ', $messages );
			}
		}

		$raw = trim( wp_strip_all_tags( $raw ) );
		if ( '' !== $api_key ) {
			$raw = str_replace( $api_key, '[redacted]', $raw );
		}

		return '' === $raw ? __( 'No error message was returned.', 'smtp' ) : substr( $raw, 0, 200 );
	}
}
