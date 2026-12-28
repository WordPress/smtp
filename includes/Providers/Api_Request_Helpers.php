<?php
/**
 * Trait WordPress\SMTP\Providers\Api_Request_Helpers
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

/**
 * Helpers of the providers that build the request of an HTTP API from PHPMailer.
 *
 * @since 1.4.0
 */
trait Api_Request_Helpers {

	/**
	 * Returns a list of PHPMailer addresses as contacts.
	 *
	 * @since 1.4.0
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
	 * Returns a contact.
	 *
	 * @since 1.4.0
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
	 * Returns the attachments of the email, including inline (`cid:`) images.
	 *
	 * @since 1.4.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer  PHPMailer instance.
	 * @param string                         $error_code Code of the error of an unreadable file.
	 * @return array[]|\WP_Error Attachments with `name`, `type` and base64 `content`, or an error.
	 */
	private static function read_attachments( $phpmailer, string $error_code ) {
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
						$error_code,
						sprintf(
							/* translators: %s: attachment file name */
							__( 'Could not read the attachment %s.', 'smtp' ),
							$name
						)
					);
				}
			}

			$attachments[] = array(
				'name'    => $name,
				'type'    => (string) $attachment[4],
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Email APIs require base64 attachment content.
				'content' => base64_encode( $content ),
			);
		}

		return $attachments;
	}

	/**
	 * Converts the strings of the request body from the charset of the email to UTF-8.
	 *
	 * @since 1.4.0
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
	 * Returns the error message of an API response, without markup or the API key.
	 *
	 * @since 1.4.0
	 *
	 * @param array    $response HTTP response.
	 * @param string   $api_key  API key, redacted before the message is shortened so no part of it is left.
	 * @param callable $parse    Receives the decoded body and returns its message, or an empty string
	 *                           when the body has no known error format.
	 * @return string Error message, or the response body when it has no known error format.
	 */
	private static function get_error_message( $response, string $api_key, callable $parse ): string {
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		if ( is_array( $body ) ) {
			$message = (string) $parse( $body );
			$raw     = '' === $message ? $raw : $message;
		}

		$raw = trim( wp_strip_all_tags( $raw ) );
		if ( '' !== $api_key ) {
			$raw = str_replace( $api_key, '[redacted]', $raw );
		}

		return '' === $raw ? __( 'No error message was returned.', 'smtp' ) : mb_substr( $raw, 0, 200, 'UTF-8' );
	}
}
