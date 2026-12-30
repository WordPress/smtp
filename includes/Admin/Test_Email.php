<?php
/**
 * Class WordPress\SMTP\Admin\Test_Email
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Connection_Test;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Pause;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;

/**
 * Sends a test email, or tests the connection without sending one, and reports the outcome.
 *
 * @since 1.2.0
 */
class Test_Email {

	/**
	 * Action and nonce name.
	 *
	 * @since 1.2.0
	 */
	const ACTION = 'smtp_send_test';

	/**
	 * Settings.
	 *
	 * @since 1.2.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * Delivery tracker.
	 *
	 * @since 1.2.0
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * Connections, or null to only test the default connection.
	 *
	 * @since 1.3.0
	 * @var Connections|null
	 */
	private $connections;

	/**
	 * Test of a connection without an email.
	 *
	 * @since 1.4.0
	 * @var Connection_Test
	 */
	private $connection_test;

	/**
	 * Pause setting.
	 *
	 * @since 1.4.0
	 * @var Pause
	 */
	private $pause;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Added the `$connection_test` and `$pause` parameters.
	 *
	 * @param Settings             $settings        Settings of the default connection.
	 * @param Delivery_Tracker     $tracker         Delivery tracker.
	 * @param Connections|null     $connections     Optional. Connections. Default null, which only tests the default connection.
	 * @param Connection_Test|null $connection_test Optional. Test of a connection without an email. Default one for the same connections.
	 * @param Pause|null           $pause           Optional. Pause setting. Default the stored setting.
	 */
	public function __construct( Settings $settings, Delivery_Tracker $tracker, ?Connections $connections = null, ?Connection_Test $connection_test = null, ?Pause $pause = null ) {
		$this->settings        = $settings;
		$this->tracker         = $tracker;
		$this->connections     = $connections;
		$this->connection_test = $connection_test ?? new Connection_Test( $settings, new Provider_Registry(), $connections );
		$this->pause           = $pause ?? new Pause();
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Returns the last test result of a user and forgets it.
	 *
	 * @since 1.2.0
	 *
	 * @param int $user_id User ID.
	 * @return array|null Result of send(), or of Connection_Test::run() with `to` when only the connection
	 *                    was tested. Null when there is none.
	 */
	public static function pull_result( int $user_id ): ?array {
		$key    = self::ACTION . '_' . $user_id;
		$result = get_transient( $key );

		if ( ! is_array( $result ) ) {
			return null;
		}

		delete_transient( $key );

		return $result;
	}

	/**
	 * Handles the test email request, and the connection test of the same form.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Tests the connection without an email when `test_connection` is sent.
	 */
	public function handle() {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'smtp' ), '', array( 'response' => 403 ) );
		}

		$user = wp_get_current_user();

		// The nonce was verified above. An empty field falls back to the email of the current user.
		// The address is validated as typed: sanitize_email() would turn a list of addresses into a different, valid one.
		$requested  = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$to         = '' === $requested ? $user->user_email : $requested;
		$connection = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';

		if ( isset( $_POST['test_connection'] ) ) {
			// The address is only kept to fill in the form again.
			$this->finish( $user->ID, $this->connection_test->run( $connection ) + array( 'to' => $to ) );
		}

		$this->finish( $user->ID, $this->send( $to, $connection ) );
	}

	/**
	 * Sends a test email and captures the connection log.
	 *
	 * @since 1.2.0
	 *
	 * @param string $to         Recipient address.
	 * @param string $connection Optional. ID of the connection to test. Default empty, the connection the email would normally use.
	 * @return array Result with `success`, `to`, `error`, `debug`, `provider`, `connection_id`, `from`, `reply_to`
	 *               and `return_path`. The credentials are removed from `debug`.
	 */
	public function send( string $to, string $connection = '' ): array {
		$sender = array(
			'from'        => '',
			'reply_to'    => '',
			'return_path' => '',
		);

		if ( ! is_email( $to ) ) {
			return array(
				'success'       => false,
				'to'            => $to,
				'error'         => __( 'Please enter a valid email address.', 'smtp' ),
				'debug'         => '',
				'provider'      => '',
				'connection_id' => '' === $connection ? Connections::DEFAULT_ID : $connection,
			) + $sender;
		}

		// Pick the connection like a plugin would, with the filter.
		$select = null;
		if ( $this->connections && '' !== $connection && $this->connections->exists( $connection ) ) {
			$select = static function () use ( $connection ) {
				return $connection;
			};
			add_filter( 'smtp_connection_for_email', $select, PHP_INT_MAX );
		}

		$debug         = array();
		$error         = '';
		$provider      = '';
		$connection_id = Connections::DEFAULT_ID;

		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$capture_debug = static function ( $phpmailer ) use ( &$debug, &$sender ) {
			$sender = array(
				'from'        => (string) $phpmailer->From,
				'reply_to'    => implode( ', ', array_column( $phpmailer->getReplyToAddresses(), 0 ) ),
				'return_path' => (string) $phpmailer->Sender,
			);

			$phpmailer->SMTPDebug   = 2;
			$phpmailer->Debugoutput = static function ( $message ) use ( &$debug ) {
				$debug[] = trim( (string) $message );
			};
		};
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$capture_error = static function ( $wp_error ) use ( &$error ) {
			$error = $wp_error->get_error_message();
		};
		// Read before the tracker forgets the email, at the end of the same hooks.
		$tracker          = $this->tracker;
		$capture_provider = static function () use ( &$provider, &$connection_id, $tracker ) {
			$provider      = $tracker->get_provider();
			$connection_id = $tracker->get_connection_id();
		};

		add_action( 'phpmailer_init', $capture_debug, PHP_INT_MAX );
		add_action( 'wp_mail_failed', $capture_error );
		add_action( 'wp_mail_succeeded', $capture_provider );
		add_action( 'wp_mail_failed', $capture_provider );

		$sent = wp_mail(
			$to,
			/* translators: %s: site name */
			sprintf( __( 'SMTP test email from %s', 'smtp' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			__( 'This is a test email sent by the SMTP plugin. If you are reading it, your settings work.', 'smtp' )
		);

		if ( $select ) {
			remove_filter( 'smtp_connection_for_email', $select, PHP_INT_MAX );
		}

		remove_action( 'phpmailer_init', $capture_debug, PHP_INT_MAX );
		remove_action( 'wp_mail_failed', $capture_error );
		remove_action( 'wp_mail_succeeded', $capture_provider );
		remove_action( 'wp_mail_failed', $capture_provider );

		// wp_mail() returns true for a paused email, but nothing was tested.
		if ( $this->pause->is_paused() ) {
			$sent  = false;
			$error = __( 'All outgoing email is paused. Resume sending to send a test email.', 'smtp' );
		}

		return array(
			'success'       => $sent,
			'to'            => $to,
			'error'         => $error,
			'debug'         => $this->redact( implode( "\n", $debug ), $connection_id ),
			'provider'      => $provider,
			'connection_id' => $connection_id,
		) + $sender;
	}

	/**
	 * Stores the result for the Test tab and redirects to it.
	 *
	 * @since 1.2.0
	 *
	 * @param int   $user_id User ID.
	 * @param array $result  Result of send() or Connection_Test::run().
	 */
	private function finish( int $user_id, array $result ) {
		set_transient( self::ACTION . '_' . $user_id, $result, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( Admin_Page::get_url( 'test' ) );
		exit;
	}

	/**
	 * Removes the credentials from the connection log, in plain text and base64.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text          Connection log.
	 * @param string $connection_id Optional. ID of the connection that was used. Default the default connection.
	 * @return string Connection log without credentials.
	 */
	private function redact( string $text, string $connection_id = Connections::DEFAULT_ID ): string {
		// The fields and the values must come from the same connection: another provider has other field keys.
		$settings = ( $this->connections ? $this->connections->get_settings( $connection_id ) : null ) ?? $this->settings;

		return Connection_Test::redact( $text, $settings );
	}
}
