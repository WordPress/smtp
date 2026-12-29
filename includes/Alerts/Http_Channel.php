<?php
/**
 * Class WordPress\SMTP\Alerts\Http_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Base class of the channels that deliver alerts through an HTTP API.
 *
 * @since 1.3.0
 */
abstract class Http_Channel implements Alert_Channel {

	/**
	 * Seconds to wait for the API, kept short so a slow API never delays the request that sent the email.
	 *
	 * @since 1.3.0
	 */
	const TIMEOUT = 5;

	/**
	 * Highest length of the error text taken from a response.
	 *
	 * @since 1.3.0
	 */
	const ERROR_LENGTH = 200;

	/**
	 * Values shorter than this are only removed from an error as whole words.
	 *
	 * @since 1.3.0
	 */
	const WHOLE_WORD_LENGTH = 16;

	/**
	 * Posts data as JSON.
	 *
	 * @since 1.3.0
	 *
	 * @param string   $url     URL.
	 * @param array    $data    Data to encode.
	 * @param string[] $headers Optional. Request headers keyed by name. Default empty.
	 * @param string[] $secrets Optional. Other values never shown in an error, for example a
	 *                          token in the host name. Default empty.
	 * @return true|\WP_Error True on a 2xx answer, an error otherwise.
	 */
	protected function post_json( string $url, array $data, array $headers = array(), array $secrets = array() ) {
		// Header names ignore case, so another spelling would send two content types.
		$request_headers = array_filter(
			$headers,
			static function ( $name ): bool {
				return 0 !== strcasecmp( (string) $name, 'Content-Type' );
			},
			ARRAY_FILTER_USE_KEY
		);

		$request_headers['Content-Type'] = 'application/json; charset=utf-8';

		return $this->post( $url, (string) wp_json_encode( $data ), $request_headers, array_merge( array_values( $headers ), $secrets ) );
	}

	/**
	 * Posts data as a form.
	 *
	 * @since 1.3.0
	 *
	 * @param string   $url     URL.
	 * @param array    $data    Form fields.
	 * @param string[] $headers Optional. Request headers keyed by name. Default empty.
	 * @param string[] $secrets Optional. Other values never shown in an error, for example a
	 *                          secret that a header only holds encoded. Default empty.
	 * @return true|\WP_Error True on a 2xx answer, an error otherwise.
	 */
	protected function post_form( string $url, array $data, array $headers = array(), array $secrets = array() ) {
		return $this->post( $url, $data, $headers, array_merge( array_values( $headers ), $secrets ) );
	}

	/**
	 * Sends a POST request and checks the answer.
	 *
	 * Redirects are not followed, so a token in the headers never reaches another address.
	 *
	 * @since 1.3.0
	 *
	 * @param string       $url     URL.
	 * @param string|array $body    Request body.
	 * @param string[]     $headers Request headers keyed by name.
	 * @param string[]     $secrets Header values and secrets of the channel, never shown in an error.
	 * @return true|\WP_Error True on a 2xx answer, an error otherwise.
	 */
	private function post( string $url, $body, array $headers, array $secrets ) {
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => static::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => 'WordPress-SMTP/' . WP_SMTP_VERSION,
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( $response->get_error_code(), self::redact( $response->get_error_message(), $url, $secrets ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code >= 200 && $code < 300 ) {
			return true;
		}

		if ( 429 === $code ) {
			return $this->rate_limit_error( wp_remote_retrieve_header( $response, 'retry-after' ) );
		}

		$text = self::redact( self::read_error( (string) wp_remote_retrieve_body( $response ) ), $url, $secrets );
		// Redact again, removing the tags can join the parts of a secret.
		$text = self::redact( sanitize_text_field( $text ), $url, $secrets );

		return new \WP_Error(
			'smtp_' . $this->get_id() . '_http_error',
			sprintf(
				/* translators: 1: channel name, 2: HTTP status code, 3: error returned by the service */
				__( '%1$s returned HTTP %2$d: %3$s', 'smtp' ),
				$this->get_label(),
				$code,
				Alert_Message::truncate( $text, self::ERROR_LENGTH )
			)
		);
	}

	/**
	 * Builds the error of a rate limited request.
	 *
	 * @since 1.3.0
	 *
	 * @param string|array $retry_after Value of the Retry-After header. Only a number of seconds is used.
	 * @return \WP_Error Error.
	 */
	private function rate_limit_error( $retry_after ): \WP_Error {
		$seconds = is_string( $retry_after ) && is_numeric( $retry_after ) ? (int) ceil( (float) $retry_after ) : 0;

		if ( $seconds > 0 ) {
			$message = sprintf(
				/* translators: 1: channel name, 2: number of seconds */
				_n( '%1$s is rate limiting requests. Try again in %2$d second.', '%1$s is rate limiting requests. Try again in %2$d seconds.', $seconds, 'smtp' ),
				$this->get_label(),
				$seconds
			);
		} else {
			/* translators: %s: channel name */
			$message = sprintf( __( '%s is rate limiting requests. Try again later.', 'smtp' ), $this->get_label() );
		}

		return new \WP_Error( 'smtp_' . $this->get_id() . '_rate_limited', $message );
	}

	/**
	 * Returns the error text of a response body.
	 *
	 * @since 1.3.0
	 *
	 * @param string $body Response body.
	 * @return string The message of a JSON error, or the whole body. JSON is encoded again, so no
	 *                escape can hide a secret.
	 */
	private static function read_error( string $body ): string {
		$data = json_decode( $body, true );

		if ( is_string( $data ) ) {
			return $data;
		}

		if ( is_array( $data ) ) {
			$candidates = array(
				$data['message'] ?? null,
				$data['description'] ?? null,
				$data['error']['message'] ?? null,
				$data['error'] ?? null,
			);

			foreach ( $candidates as $candidate ) {
				if ( is_string( $candidate ) && '' !== $candidate ) {
					return $candidate;
				}
			}

			return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		return $body;
	}

	/**
	 * Removes the request URL and headers from an error text.
	 *
	 * Some services take the token in the URL, so its parts are removed too. The text and the
	 * values are compared URL-decoded, since a service can answer with either form.
	 *
	 * @since 1.3.0
	 *
	 * @param string   $text    Error text.
	 * @param string   $url     Request URL.
	 * @param string[] $headers Request headers.
	 * @return string Text without them.
	 */
	private static function redact( string $text, string $url, array $headers ): string {
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query   = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$secrets = array_merge(
			array( $url, $path, $query ),
			(array) preg_split( '#[/:]#', rawurldecode( $path ) )
		);

		foreach ( explode( '&', $query ) as $pair ) {
			$value     = (string) substr( (string) strstr( $pair, '=' ), 1 );
			$secrets[] = $value;
			// A "+" in a query can come back as a space.
			$secrets[] = str_replace( '+', ' ', $value );
		}

		foreach ( $headers as $value ) {
			$value     = (string) $value;
			$secrets[] = $value;
			// "Bearer token" and "Basic token" can be quoted without the scheme.
			$secrets[] = (string) substr( (string) strstr( $value, ' ' ), 1 );
		}

		$secrets = array_map( 'rawurldecode', array_map( 'strval', $secrets ) );

		// read_error() encodes an unknown JSON error again, which escapes quotes and backslashes.
		foreach ( $secrets as $secret ) {
			$encoded   = substr( (string) wp_json_encode( $secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 1, -1 );
			$secrets[] = str_replace( '\/', '/', $encoded );
		}

		$secrets = array_filter(
			$secrets,
			static function ( string $secret ): bool {
				return '' !== trim( $secret, '/' );
			}
		);

		// Longest first, so a part never breaks a longer match.
		usort(
			$secrets,
			static function ( string $a, string $b ): int {
				return strlen( $b ) - strlen( $a );
			}
		);

		$patterns = array_map(
			static function ( string $secret ): string {
				$pattern = preg_quote( $secret, '#' );

				// A short value like "1" must not garble every number that contains it.
				return strlen( $secret ) < self::WHOLE_WORD_LENGTH ? '#(?<![A-Za-z0-9])' . $pattern . '(?![A-Za-z0-9])#' : '#' . $pattern . '#';
			},
			$secrets
		);

		return (string) preg_replace( $patterns, '[redacted]', rawurldecode( str_replace( '\/', '/', $text ) ) );
	}
}
