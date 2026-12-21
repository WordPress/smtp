<?php
/**
 * Class WordPress\SMTP\Protected_Emails
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Tells which emails must never have their message body stored in the log.
 *
 * Emails that carry a login link (password reset, new user, email change confirmation, privacy request
 * confirmation) would let anyone who can read the log take over the account. WordPress does not mark
 * them, so the body is checked for the links core puts in them. When in doubt the body is not stored.
 *
 * @since 1.4.0
 */
class Protected_Emails {

	/**
	 * Pattern for the links of the emails core sends: a secret key in the query string, a password
	 * reset, confirmation or recovery mode action, the login page (the multisite welcome emails send the
	 * password in plain text next to it), an account activation page and the download of a personal data export.
	 *
	 * `;` also matches the end of `&amp;` in an HTML email.
	 *
	 * @since 1.4.0
	 */
	const LINK_PATTERN = '~(?:[?&;](?:key|rp_key|login_key|confirm_key|request_id|newuseremail|adminhash|network_admin_hash|rm_token|rm_key)=|[?&;]action=(?:rp|resetpass|confirmaction|enter_recovery_mode)\b|wp-login\.php|wp-activate\.php|wp-personal-data-exports/)~i';

	/**
	 * Returns whether an email has a login link, so its body must never be stored.
	 *
	 * @since 1.4.0
	 *
	 * @param array $mail_data Email data, as passed to `wp_mail_succeeded`.
	 * @return bool True when the body must not be stored.
	 */
	public function is_protected( array $mail_data ): bool {
		$message = isset( $mail_data['message'] ) && is_string( $mail_data['message'] ) ? $mail_data['message'] : '';

		// A redirect or click tracking URL carries the link percent encoded.
		return 1 === preg_match( self::LINK_PATTERN, $message ) || 1 === preg_match( self::LINK_PATTERN, rawurldecode( $message ) );
	}
}
