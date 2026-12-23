<?php
/**
 * Class WordPress\SMTP\Recording_SMTP
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use PHPMailer\PHPMailer\SMTP;

/**
 * SMTP client that remembers how each step of the connection went.
 *
 * PHPMailer decides which steps are needed, so they are the same ones an email goes through.
 *
 * @since 1.4.0
 */
class Recording_SMTP extends SMTP {

	/**
	 * Steps that ran, keyed by `connect`, `ehlo`, `starttls`, `ehlo_tls`, `auth` and `quit`.
	 *
	 * @since 1.4.0
	 * @var array[]
	 */
	private $steps = array();

	/**
	 * Returns the steps that ran, in order.
	 *
	 * @since 1.4.0
	 *
	 * @return array[] Entries with `passed` (bool) and `reply` (string), the answer of the server or
	 *                 the connection error. Not redacted.
	 */
	public function get_steps(): array {
		return $this->steps;
	}

	/**
	 * Connects to the server.
	 *
	 * @since 1.4.0
	 *
	 * @param string   $host    Host name.
	 * @param int|null $port    Port.
	 * @param int      $timeout Timeout in seconds.
	 * @param array    $options Stream context options.
	 * @return bool Whether the server accepted the connection.
	 */
	public function connect( $host, $port = null, $timeout = 30, $options = array() ) {
		// PHPMailer tries the next host when there are several: only the last attempt counts.
		$this->steps      = array();
		$this->last_reply = '';

		return $this->record( 'connect', parent::connect( $host, $port, $timeout, $options ) );
	}

	/**
	 * Sends EHLO, or HELO when the server does not support it.
	 *
	 * @since 1.4.0
	 *
	 * @param string $host Host name of this site.
	 * @return bool Whether the server accepted it.
	 */
	public function hello( $host = '' ) {
		// PHPMailer greets the server again once the connection is encrypted.
		return $this->record( isset( $this->steps['starttls'] ) ? 'ehlo_tls' : 'ehlo', parent::hello( $host ) );
	}

	/**
	 * Turns on encryption.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the connection is encrypted.
	 */
	public function startTLS() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHPMailer method.
		return $this->record( 'starttls', parent::startTLS() );
	}

	/**
	 * Logs in.
	 *
	 * @since 1.4.0
	 *
	 * @param string                                       $username Username.
	 * @param string                                       $password Password.
	 * @param string|null                                  $authtype AUTH mechanism, or null to pick one the server offers.
	 * @param \PHPMailer\PHPMailer\OAuthTokenProvider|null $OAuth    Token provider for XOAUTH2.
	 * @return bool Whether the server accepted the login.
	 */
	public function authenticate( $username, $password, $authtype = null, $OAuth = null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PHPMailer parameter.
		return $this->record( 'auth', parent::authenticate( $username, $password, $authtype, $OAuth ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PHPMailer parameter.
	}

	/**
	 * Ends the session.
	 *
	 * @since 1.4.0
	 *
	 * @param bool $close_on_error Whether to close the connection when the server refuses.
	 * @return bool Whether the server accepted it.
	 */
	public function quit( $close_on_error = true ) {
		// After a failed handshake the server still speaks TLS, so its answer would be unreadable.
		if ( isset( $this->steps['starttls'] ) && ! $this->steps['starttls']['passed'] ) {
			$this->close();

			return true;
		}

		$reply  = $this->last_reply;
		$result = parent::quit( $close_on_error );

		// PHPMailer also quits after a failure. Then the reply that matters is the one before.
		if ( array() === $this->steps || in_array( false, array_column( $this->steps, 'passed' ), true ) ) {
			$this->last_reply = $reply;

			return $result;
		}

		return $this->record( 'quit', $result );
	}

	/**
	 * Remembers the result of a step.
	 *
	 * @since 1.4.0
	 *
	 * @param string $step   Step key.
	 * @param bool   $passed Whether it worked.
	 * @return bool The same value as `$passed`.
	 */
	private function record( string $step, bool $passed ): bool {
		$reply = trim( $this->last_reply );

		// Without a refusal from the server, the problem is on this side: no connection, a certificate
		// that is not trusted, or a login the server does not offer.
		if ( ! $passed && ( '' === $reply || '2' === $reply[0] ) ) {
			$error = $this->getError();
			$reply = trim( $error['error'] . ' ' . $error['detail'] . ' ' . $error['smtp_code_ex'] );
		}

		$this->steps[ $step ] = array(
			'passed' => $passed,
			'reply'  => $reply,
		);

		return $passed;
	}
}
