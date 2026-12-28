<?php
/**
 * Class WordPress\SMTP\Connection_Test
 *
 * @package smtp
 */

namespace WordPress\SMTP;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Tests a connection without sending an email.
 *
 * SMTP connections go through every step up to the login. Providers that send through an API are
 * tested with their `check` callback, see {@see Provider_Registry}.
 *
 * @since 1.4.0
 */
class Connection_Test {

	/**
	 * The connection works.
	 *
	 * @since 1.4.0
	 */
	const PASSED = 'passed';

	/**
	 * The connection does not work.
	 *
	 * @since 1.4.0
	 */
	const FAILED = 'failed';

	/**
	 * The provider can only be tested by sending an email.
	 *
	 * @since 1.4.0
	 */
	const UNSUPPORTED = 'unsupported';

	/**
	 * Settings of the default connection.
	 *
	 * @since 1.4.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * Provider registry.
	 *
	 * @since 1.4.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Connections, or null to only test the default connection.
	 *
	 * @since 1.4.0
	 * @var Connections|null
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Settings          $settings    Settings of the default connection.
	 * @param Provider_Registry $registry    Provider registry.
	 * @param Connections|null  $connections Optional. Connections. Default null, which only tests the default connection.
	 */
	public function __construct( Settings $settings, Provider_Registry $registry, ?Connections $connections = null ) {
		$this->settings    = $settings;
		$this->registry    = $registry;
		$this->connections = $connections;
	}

	/**
	 * Returns the settings of a connection.
	 *
	 * @since 1.4.0
	 *
	 * @param string $connection_id Connection ID. Empty for the default connection.
	 * @return Settings|null Settings, or null when the connection does not exist.
	 */
	public function get_settings( string $connection_id = '' ): ?Settings {
		if ( $this->connections ) {
			return $this->connections->get_settings( $connection_id );
		}

		return in_array( $connection_id, array( '', Connections::DEFAULT_ID ), true ) ? $this->settings : null;
	}

	/**
	 * Returns the names of the steps of an SMTP connection.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Translated names keyed by step.
	 */
	public static function get_step_labels(): array {
		return array(
			'connect'  => __( 'Connect to the server', 'smtp' ),
			'ehlo'     => __( 'Greet the server (EHLO)', 'smtp' ),
			'starttls' => __( 'Turn on encryption (STARTTLS)', 'smtp' ),
			'ehlo_tls' => __( 'Greet the server again, encrypted (EHLO)', 'smtp' ),
			'auth'     => __( 'Log in (AUTH)', 'smtp' ),
			'quit'     => __( 'Close the connection (QUIT)', 'smtp' ),
		);
	}

	/**
	 * Returns the message for a connection that works.
	 *
	 * @since 1.4.0
	 *
	 * @param array $result Result of run(), with the status `passed`.
	 * @return string Translated message.
	 */
	public static function get_passed_message( array $result ): string {
		// Without SMTP steps, the provider only checked its credentials.
		if ( ! $result['steps'] ) {
			return __( 'The provider accepted the credentials. No email was sent.', 'smtp' );
		}

		// SMTP steps without a login: PHPMailer skips it when authentication is off.
		if ( ! isset( $result['steps']['auth'] ) ) {
			return __( 'The connection works, but no login was tested because authentication is off. No email was sent.', 'smtp' );
		}

		return __( 'The connection works. No email was sent.', 'smtp' );
	}

	/**
	 * Tests a connection.
	 *
	 * @since 1.4.0
	 *
	 * @param string $connection_id Optional. Connection ID. Default empty, the default connection.
	 * @return array Result with `status` (one of the constants of this class), `connection_id`, `error`,
	 *               `debug` (connection log) and `steps`, entries with `passed` and `reply` keyed like
	 *               get_step_labels(). `steps` is empty for providers that do not use SMTP. The
	 *               credentials are removed from every text.
	 */
	public function run( string $connection_id = '' ): array {
		$connection_id = '' === $connection_id ? Connections::DEFAULT_ID : $connection_id;
		$settings      = $this->get_settings( $connection_id );

		if ( ! $settings ) {
			return self::result( self::FAILED, $connection_id, __( 'This connection does not exist.', 'smtp' ) );
		}

		$provider = $this->registry->get( $settings->get_provider_slug() );
		if ( ! $provider || ! $settings->is_configured() ) {
			return self::result( self::FAILED, $connection_id, __( 'This connection is not configured yet.', 'smtp' ) );
		}

		/** This filter is documented in includes/Mailer.php */
		$timeout = (int) apply_filters( 'smtp_timeout', Mailer::DEFAULT_TIMEOUT, $settings->get_provider_slug() );

		$result = null === $provider['send']
			? $this->test_smtp( $connection_id, $provider['configure'], $settings->get_provider_values(), $timeout )
			: $this->test_api( $connection_id, $provider['check'], $settings->get_provider_values(), $timeout );

		$result['error'] = self::redact( $result['error'], $settings );
		$result['debug'] = self::redact( $result['debug'], $settings );
		foreach ( $result['steps'] as $step => $data ) {
			$result['steps'][ $step ]['reply'] = self::redact( $data['reply'], $settings );
		}

		return $result;
	}

	/**
	 * Goes through the steps of an SMTP connection, up to the login.
	 *
	 * @since 1.4.0
	 *
	 * @param string   $connection_id Connection ID.
	 * @param callable $configure     `configure` callback of the provider.
	 * @param array    $values        Resolved field values.
	 * @param int      $timeout       Timeout in seconds.
	 * @return array Result, see run().
	 */
	private function test_smtp( string $connection_id, callable $configure, array $values, int $timeout ): array {
		// Only wp_mail() loads these. Recording_SMTP extends one of them.
		require_once ABSPATH . 'wp-includes/PHPMailer/PHPMailer.php';
		require_once ABSPATH . 'wp-includes/PHPMailer/SMTP.php';
		require_once ABSPATH . 'wp-includes/PHPMailer/Exception.php';

		// Since WordPress 6.8, WP_PHPMailer translates the error messages, as for an email.
		$class = PHPMailer::class;
		if ( file_exists( ABSPATH . 'wp-includes/class-wp-phpmailer.php' ) ) {
			require_once ABSPATH . 'wp-includes/class-wp-phpmailer.php';
			$class = \WP_PHPMailer::class;
		}

		$debug     = array();
		$error     = '';
		$smtp      = new Recording_SMTP();
		$phpmailer = new $class( true );
		$phpmailer->setSMTPInstance( $smtp );

		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( $timeout > 0 ) {
			$phpmailer->Timeout = $timeout;
			$smtp->Timelimit    = $timeout;
		}

		try {
			call_user_func( $configure, $phpmailer, $values );

			if ( 'smtp' !== $phpmailer->Mailer ) {
				return self::unsupported( $connection_id );
			}

			$phpmailer->SMTPDebug   = 2;
			$phpmailer->Debugoutput = static function ( $message ) use ( &$debug ) {
				$debug[] = trim( (string) $message );
			};

			$phpmailer->smtpConnect();
			$phpmailer->smtpClose();
		} catch ( Exception $e ) {
			$error = $e->getMessage();
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$steps = $smtp->get_steps();

		// PHPMailer goes on when the server refuses EHLO. A refused QUIT does not stop an email.
		foreach ( $steps as $step => $data ) {
			if ( '' === $error && 'quit' !== $step && ! $data['passed'] ) {
				$error = $data['reply'];
			}
		}

		return self::result( '' === $error ? self::PASSED : self::FAILED, $connection_id, $error, $steps, implode( "\n", $debug ) );
	}

	/**
	 * Asks a provider that sends through an API to check its credentials.
	 *
	 * @since 1.4.0
	 *
	 * @param string        $connection_id Connection ID.
	 * @param callable|null $check         `check` callback of the provider.
	 * @param array         $values        Resolved field values.
	 * @param int           $timeout       Timeout in seconds.
	 * @return array Result, see run().
	 */
	private function test_api( string $connection_id, ?callable $check, array $values, int $timeout ): array {
		if ( null === $check ) {
			return self::unsupported( $connection_id );
		}

		$checked = call_user_func( $check, $values, $timeout > 0 ? $timeout : Mailer::DEFAULT_TIMEOUT );

		if ( true === $checked ) {
			return self::result( self::PASSED, $connection_id );
		}

		return self::result(
			self::FAILED,
			$connection_id,
			is_wp_error( $checked ) ? $checked->get_error_message() : __( 'The provider did not accept the credentials.', 'smtp' )
		);
	}

	/**
	 * Returns the result for a provider that can not be tested.
	 *
	 * @since 1.4.0
	 *
	 * @param string $connection_id Connection ID.
	 * @return array Result, see run().
	 */
	private static function unsupported( string $connection_id ): array {
		return self::result( self::UNSUPPORTED, $connection_id, __( 'This provider can not be tested without sending an email. Send a test email instead.', 'smtp' ) );
	}

	/**
	 * Builds a result.
	 *
	 * @since 1.4.0
	 *
	 * @param string  $status        Status.
	 * @param string  $connection_id Connection ID.
	 * @param string  $error         Optional. Error message.
	 * @param array[] $steps         Optional. Steps that ran.
	 * @param string  $debug         Optional. Connection log.
	 * @return array Result, see run().
	 */
	private static function result( string $status, string $connection_id, string $error = '', array $steps = array(), string $debug = '' ): array {
		return array(
			'status'        => $status,
			'connection_id' => $connection_id,
			'error'         => $error,
			'steps'         => $steps,
			'debug'         => $debug,
		);
	}

	/**
	 * Removes the credentials from the connection log, in plain text and base64.
	 *
	 * @since 1.4.0
	 *
	 * @param string   $text     Connection log.
	 * @param Settings $settings Settings of the connection that was used.
	 * @return string Connection log without credentials.
	 */
	public static function redact( string $text, Settings $settings ): string {
		$fields   = $settings->get_fields();
		$values   = $settings->get_provider_values();
		$username = isset( $values['username'] ) ? (string) $values['username'] : '';
		$secrets  = array();
		$encoded  = array();

		// Every password field is a secret, not only the one named `password`: providers added
		// through the smtp_providers filter may call it `api_key` or `token`.
		foreach ( $values as $key => $value ) {
			$value = (string) $value;
			if ( '' === $value || ! isset( $fields[ $key ] ) || 'password' !== $fields[ $key ]['type'] ) {
				continue;
			}

			$secrets[] = $value;
			$encoded[] = base64_encode( "\0" . $username . "\0" . $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Needed to match the SMTP AUTH exchange.
		}

		$secrets = array_merge( Credentials::get_redacted_values( $secrets, $values ), $encoded );

		// Longest first, so a secret that contains another one is replaced as a whole.
		usort(
			$secrets,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		// A server can answer with bytes that are not UTF-8. The database refuses them, and esc_html() shows nothing.
		return wp_check_invalid_utf8( self::redact_auth_exchange( str_replace( $secrets, '[redacted]', $text ) ), true );
	}

	/**
	 * Removes what the client sends to authenticate, whatever the AUTH mechanism.
	 *
	 * Some data sent there does not come from a field, like the access token of XOAUTH2.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text Connection log.
	 * @return string Connection log without the authentication data.
	 */
	private static function redact_auth_exchange( string $text ): string {
		$client  = 'CLIENT -> SERVER: ';
		$lines   = explode( "\n", $text );
		$in_auth = false;

		foreach ( $lines as $i => $line ) {
			if ( preg_match( '/^(' . preg_quote( $client, '/' ) . 'AUTH [A-Z0-9_-]+)(\s+\S.*)?$/i', $line, $matches ) ) {
				$in_auth = true;
				if ( isset( $matches[2] ) ) {
					$lines[ $i ] = $matches[1] . ' [redacted]';
				}
			} elseif ( $in_auth && 0 === strpos( $line, $client ) && '' !== trim( substr( $line, strlen( $client ) ) ) ) {
				$lines[ $i ] = $client . '[redacted]';
			} elseif ( 0 === strpos( $line, 'SERVER -> CLIENT: ' ) && 0 !== strpos( $line, 'SERVER -> CLIENT: 334' ) ) {
				// Any answer other than a challenge ends the exchange.
				$in_auth = false;
			}
		}

		return implode( "\n", $lines );
	}
}
