<?php
/**
 * Class WordPress\SMTP\Error_Hints
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Explains what to check when an email could not be sent.
 *
 * The get() method reads the connection log: WordPress translates the PHPMailer error messages, while
 * the server replies and the SMTP class log lines stay the same on every site. The get_for_error()
 * method serves the email log, which keeps only the error message.
 *
 * @since 1.2.0
 */
class Error_Hints {

	/**
	 * Returns a hint for a failed connection log.
	 *
	 * @since 1.2.0
	 *
	 * @param string $log Connection log.
	 * @return string Translated hint, or an empty string when the problem is not recognized.
	 */
	public static function get( string $log ): string {
		// Servers answer AUTH with 530 or 538 when encryption is off, so check this before the login replies.
		if ( preg_match( '/command failed: (?:538\b|[^\n]*(?:STARTTLS|Encryption required))/i', $log ) ) {
			return __( 'The server only accepts a login over an encrypted connection. Set Encryption to TLS for port 587, or to SSL for port 465.', 'smtp' );
		}

		// Microsoft blocks passwords here whatever the SMTP AUTH setting of the mailbox is.
		if ( preg_match( '/command failed: 550[- ]5\.7\.30\b/', $log ) ) {
			return __( 'Microsoft 365 no longer accepts a username and password over SMTP for this account. Switch the connection to the Microsoft 365 / Outlook provider, which signs in with OAuth.', 'smtp' );
		}

		// Any Exchange server can answer 535 5.7.3 and 530 5.7.57, so those also need a greeting from Microsoft 365.
		$microsoft = preg_match( '/SERVER -> CLIENT: 220[- ]\S+\.(?:outlook|office365)\.com\s/i', $log );

		// The server answers this to an email sent without a login, so Authentication comes first.
		if ( $microsoft && preg_match( '/command failed: 530[- ]5\.7\.57\b/', $log ) ) {
			return __( 'Microsoft 365 did not accept the email without a login. Turn on Authentication and enter your username and password, or switch the connection to the Microsoft 365 / Outlook provider, which signs in with OAuth.', 'smtp' );
		}

		if ( preg_match( '/command failed: 535[- ]5\.7\.139\b/', $log ) || ( $microsoft && preg_match( '/command failed: 535[- ]5\.7\.3\b/', $log ) ) ) {
			return __( 'Microsoft 365 did not accept the login. Switch the connection to the Microsoft 365 / Outlook provider, which signs in with OAuth, or turn on Authenticated SMTP for the mailbox in the Microsoft 365 admin center. If it is already on, check that the username and password are correct.', 'smtp' );
		}

		if ( preg_match( '/command failed: 530\b/', $log ) ) {
			return __( 'The server requires a login. Turn on Authentication and enter your username and password.', 'smtp' );
		}

		if ( preg_match( '/command failed: 53[458]\b/', $log ) ) {
			return __( 'The server rejected the login. Check the username and password. Many providers need a separate SMTP login and SMTP key or app password, and an API key or your account password will not work.', 'smtp' );
		}

		if ( preg_match( '/Failed to connect to server: [^\n]*(getaddrinfo|getaddresses|not known|nodename)/i', $log ) ) {
			return __( 'The host name could not be found. Check the Host setting for typos.', 'smtp' );
		}

		if ( preg_match( '/(?:SSL operation failed|Failed to enable crypto|did not match expected CN)/i', $log )
			|| false !== strpos( $log, 'STARTTLS command failed' )
			|| preg_match( '/CLIENT -> SERVER: STARTTLS\s+SERVER -> CLIENT: 220(?![\s\S]*CLIENT -> SERVER: EHLO)/', $log )
		) {
			return __( 'The encrypted connection could not be set up. Check that the Encryption setting matches the port, and that the host name matches the certificate of the server.', 'smtp' );
		}

		if ( false !== strpos( $log, 'Failed to connect to server' ) ) {
			return __( 'The server could not be reached. Check the host and port. Port 465 needs SSL and port 587 needs TLS. If they are correct, your hosting company may be blocking the port, so try 587 or ask them.', 'smtp' );
		}

		if ( false !== strpos( $log, 'MAIL FROM command failed' ) ) {
			return __( 'The server rejected the sender. Set the From email to an address your provider has verified, and check "Also replace addresses set by other plugins" under From email if another plugin changes it.', 'smtp' );
		}

		if ( false !== strpos( $log, 'RCPT TO command failed' ) ) {
			return __( 'The server rejected the recipient. Check the address. Your provider may also only allow certain recipients, for example on a trial account.', 'smtp' );
		}

		if ( preg_match( '/DATA(?: END)? command failed/', $log ) ) {
			return __( 'The server rejected the message. Check the logs and sending limits of your provider.', 'smtp' );
		}

		if ( false !== strpos( $log, 'Sending with mail()' ) && false !== strpos( $log, 'Result: false' ) ) {
			return __( 'This server cannot send email with the default WordPress mailer. Configure an SMTP server in the Settings tab.', 'smtp' );
		}

		return '';
	}

	/**
	 * Returns a hint for the error message of a logged email.
	 *
	 * The message is rewritten into the connection log lines that get() knows.
	 *
	 * @since 1.4.0
	 *
	 * @param string $error Error message.
	 * @return string Translated hint, or an empty string when the problem is not recognized.
	 */
	public static function get_for_error( string $error ): string {
		// A rejected sender reads "command failed,reply,code,".
		$log = (string) preg_replace( '/command failed,(.*?),(\d{3}),/', 'command failed: $2 $1 ', $error );

		// Failures that PHPMailer only describes with a message that core translates, see WP_PHPMailer.
		// phpcs:disable WordPress.WP.I18n.MissingArgDomain
		$messages = array(
			'command failed: 535'                => array( 'SMTP Error: Could not authenticate.', __( 'SMTP Error: Could not authenticate.' ) ),
			'RCPT TO command failed'             => array( 'SMTP Error: The following recipients failed: ', __( 'SMTP Error: The following recipients failed: ' ) ),
			'DATA command failed'                => array( 'SMTP Error: Data not accepted.', __( 'SMTP Error: Data not accepted.' ) ),
			'Failed to connect to server'        => array( 'SMTP Error: Could not connect to SMTP host.', __( 'SMTP Error: Could not connect to SMTP host.' ) ),
			"Sending with mail()\nResult: false" => array( 'Could not instantiate mail function.', __( 'Could not instantiate mail function.' ) ),
		);
		// phpcs:enable WordPress.WP.I18n.MissingArgDomain

		foreach ( $messages as $line => $variants ) {
			foreach ( $variants as $message ) {
				// Case differs between core and the PHPMailer of WordPress 6.7 and older.
				if ( false !== stripos( $error, trim( $message ) ) ) {
					$log .= "\n" . $line;
					break;
				}
			}
		}

		return self::get( $log );
	}
}
