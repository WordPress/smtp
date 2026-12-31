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
	 * Returns the email with a ready-made multipart body split into its text, HTML and attachments.
	 *
	 * A plugin can pass `wp_mail()` a MIME body and its boundary in the Content-Type header. The APIs do not
	 * take a MIME body, so it would be sent as the text of the email.
	 *
	 * @since 1.4.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @return \PHPMailer\PHPMailer\PHPMailer A changed copy, or the same instance when the body is not multipart.
	 */
	private static function split_multipart( $phpmailer ) {
		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$content_type = (string) $phpmailer->ContentType;
		$headers      = array();
		foreach ( $phpmailer->getCustomHeaders() as $header ) {
			// Before WordPress 6.9, wp_mail() adds the boundary as a custom header.
			if ( 'content-type' === strtolower( (string) $header[0] ) ) {
				$content_type = (string) $header[1];
			} else {
				$headers[] = $header;
			}
		}

		$parts = self::parse_multipart( $content_type, (string) $phpmailer->Body );
		if ( ! $parts ) {
			return $phpmailer;
		}

		$copy = clone $phpmailer;
		$copy->clearCustomHeaders();
		foreach ( $headers as $header ) {
			$copy->addCustomHeader( (string) $header[0], (string) $header[1] );
		}

		$texts = array(
			'text/plain' => array(),
			'text/html'  => array(),
		);
		foreach ( $parts as $part ) {
			if ( '' !== $part['name'] ) {
				$copy->addStringAttachment( $part['content'], $part['name'], 'base64', $part['type'] );
			} else {
				$texts[ $part['type'] ][] = self::to_utf8( array( $part['content'] ), $part['charset'] )[0];
			}
		}

		$text = implode( "\n", $texts['text/plain'] );
		$html = implode( "\n", $texts['text/html'] );

		// The parts are UTF-8 now. The subject and the name can be in the charset of the email.
		list( $copy->Subject, $copy->FromName ) = self::to_utf8( array( $copy->Subject, $copy->FromName ), (string) $copy->CharSet );

		$copy->CharSet     = 'UTF-8';
		$copy->ContentType = '' === $html ? 'text/plain' : 'text/html';
		$copy->Body        = '' === $html ? $text : $html;
		$copy->AltBody     = $text;
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $copy;
	}

	/**
	 * Returns the decoded parts of a multipart body, with the parts of nested multiparts.
	 *
	 * @since 1.4.0
	 *
	 * @param string $content_type Content-Type header, with the boundary.
	 * @param string $body         MIME body.
	 * @return array[] Parts with `type`, `charset`, `name` (file name, empty for the text and the HTML) and
	 *                 `content`. Empty when the body is not multipart.
	 */
	private static function parse_multipart( string $content_type, string $body ): array {
		$boundary = self::get_header_parameter( $content_type, 'boundary' );
		if ( 0 !== stripos( $content_type, 'multipart/' ) || '' === $boundary ) {
			return array();
		}

		// The offsets are used instead of copies of the parts, which can hold large files.
		$delimiter = '/(?:^|\r?\n)--' . preg_quote( $boundary, '/' ) . '(--)?[ \t]*(?:\r?\n|$)/';
		preg_match_all( $delimiter, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		$parts = array();
		foreach ( $matches as $index => $match ) {
			if ( isset( $match[1] ) ) {
				// The text after the closing boundary is not part of the email.
				break;
			}

			$start = $match[0][1] + strlen( $match[0][0] );
			$end   = $matches[ $index + 1 ][0][1] ?? strlen( $body );
			// An empty line ends the headers. A part without headers starts with it.
			$pieces  = (array) preg_split( '/^\r?\n|\r?\n\r?\n/', substr( $body, $start, $end - $start ), 2 );
			$content = (string) ( $pieces[1] ?? '' );
			$headers = array(
				'content-type'              => 'text/plain',
				'content-transfer-encoding' => '',
				'content-disposition'       => '',
			);
			foreach ( (array) preg_split( '/\r?\n(?![ \t])/', (string) $pieces[0] ) as $header ) {
				$pair = explode( ':', (string) $header, 2 );
				if ( isset( $pair[1] ) ) {
					$headers[ strtolower( trim( $pair[0] ) ) ] = trim( $pair[1] );
				}
			}

			$nested = self::parse_multipart( $headers['content-type'], $content );
			if ( $nested ) {
				$parts = array_merge( $parts, $nested );
				continue;
			}

			$encoding = strtolower( $headers['content-transfer-encoding'] );
			if ( 'base64' === $encoding ) {
				$content = (string) base64_decode( $content ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Content of a MIME part.
			} elseif ( 'quoted-printable' === $encoding ) {
				$content = quoted_printable_decode( $content );
			}

			$type = strtolower( trim( explode( ';', $headers['content-type'] )[0] ) );
			$name = self::get_header_parameter( $headers['content-disposition'], 'filename' );
			if ( '' === $name ) {
				$name = self::get_header_parameter( $headers['content-type'], 'name' );
			}
			$is_file = 0 === stripos( $headers['content-disposition'], 'attachment' ) || ! in_array( $type, array( 'text/plain', 'text/html' ), true );
			if ( '' === $name && $is_file ) {
				// The APIs need a file name, also for a part without one, like a calendar invitation.
				$extensions = (string) array_search( $type, wp_get_mime_types(), true );
				$name       = 'attachment.' . explode( '|', $extensions )[0];
			}

			$parts[] = array(
				'type'    => $type,
				'charset' => self::get_header_parameter( $headers['content-type'], 'charset' ),
				'name'    => $name,
				'content' => $content,
			);
		}

		return $parts;
	}

	/**
	 * Returns a parameter of a MIME header, such as the boundary of a Content-Type.
	 *
	 * @since 1.4.0
	 *
	 * @param string $header Header value.
	 * @param string $name   Parameter name.
	 * @return string Parameter value, or an empty string when the header does not have it.
	 */
	private static function get_header_parameter( string $header, string $name ): string {
		// RFC 2231, a format for file names with other characters than ASCII: charset'language'encoded name.
		if ( preg_match( '/;\s*' . $name . "\*\s*=\s*([^\s;']*)'[^\s;']*'([^\s;]+)/i", $header, $matches ) ) {
			return self::to_utf8( array( rawurldecode( $matches[2] ) ), $matches[1] )[0];
		}

		if ( ! preg_match( '/;\s*' . $name . '\s*=\s*(?:"([^"]*)"|([^\s;]+))/i', $header, $matches ) ) {
			return '';
		}

		$value = $matches[2] ?? $matches[1];

		// PHPMailer uses encoded words for these file names.
		return false !== strpos( $value, '=?' ) && function_exists( 'mb_decode_mimeheader' ) ? mb_decode_mimeheader( $value ) : $value;
	}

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
