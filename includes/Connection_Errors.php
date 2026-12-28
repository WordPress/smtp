<?php
/**
 * Class WordPress\SMTP\Connection_Errors
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Tells the errors of a broken connection apart from the errors of a single email.
 *
 * A connection is broken when the server can not be reached or refuses the login, so every email
 * sent through it fails. A rejected recipient or an invalid address says nothing about it.
 *
 * @since 1.4.0
 */
class Connection_Errors {

	/**
	 * Exception code of a connection error reported by a provider `send` callback.
	 *
	 * PHPMailer uses 0 to 2 for its own exceptions.
	 *
	 * @since 1.4.0
	 */
	const EXCEPTION_CODE = 100;

	/**
	 * Key of the error data a provider `send` callback sets to report a connection error.
	 *
	 * @since 1.4.0
	 */
	const DATA_KEY = 'connection_error';

	/**
	 * PHPMailer messages of a connection that could not be opened or a login that was refused.
	 *
	 * @since 1.4.0
	 */
	const PHPMAILER_MESSAGES = array( 'authenticate', 'connect_host', 'smtp_connect_failed' );

	/**
	 * Whether a failed email was caused by its connection.
	 *
	 * Runs during `wp_mail_failed`, while the PHPMailer instance of the email is still there.
	 *
	 * @since 1.4.0
	 *
	 * @param \WP_Error $error Error, as passed to `wp_mail_failed`.
	 * @return bool True for a connection or login error.
	 */
	public static function is_mail_error( \WP_Error $error ): bool {
		global $phpmailer;

		$data = $error->get_error_data();
		if ( is_array( $data ) && self::EXCEPTION_CODE === ( $data['phpmailer_exception_code'] ?? null ) ) {
			return true;
		}

		if ( ! is_object( $phpmailer ) || ! method_exists( $phpmailer, 'getTranslations' ) ) {
			return false;
		}

		// PHPMailer gives these errors no code of their own, and WordPress translates the messages.
		$messages = $phpmailer->getTranslations();

		foreach ( self::PHPMAILER_MESSAGES as $key ) {
			if ( ! empty( $messages[ $key ] ) && 0 === strpos( $error->get_error_message(), $messages[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the error of a provider `send` callback is a connection error.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $result Result of the callback.
	 * @return bool True when the API could not be reached, or the provider marked the error.
	 */
	public static function is_provider_error( $result ): bool {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}

		$data = $result->get_error_data();

		return 'http_request_failed' === $result->get_error_code() || ( is_array( $data ) && ! empty( $data[ self::DATA_KEY ] ) );
	}
}
