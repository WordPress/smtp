<?php
/**
 * Class WordPress\SMTP\Logger
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Records the outcome of every email sent through `wp_mail()`.
 *
 * Only metadata is stored: the message body and attachments are never logged.
 *
 * @since 1.2.0
 */
class Logger {

	/**
	 * Status of an email that was not sent because sending is paused.
	 *
	 * @since 1.4.0
	 */
	const STATUS_PAUSED = 'paused';

	/**
	 * Default number of days log entries are kept.
	 *
	 * @since 1.2.0
	 */
	const DEFAULT_RETENTION_DAYS = 30;

	/**
	 * Log repository.
	 *
	 * @since 1.2.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Delivery tracker.
	 *
	 * @since 1.2.0
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * Log settings.
	 *
	 * @since 1.3.0
	 * @var Log_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added the `$settings` parameter.
	 *
	 * @param Log_Repository    $repository Log repository.
	 * @param Delivery_Tracker  $tracker    Delivery tracker.
	 * @param Log_Settings|null $settings   Optional. Log settings. Default the stored settings.
	 */
	public function __construct( Log_Repository $repository, Delivery_Tracker $tracker, ?Log_Settings $settings = null ) {
		$this->repository = $repository;
		$this->tracker    = $tracker;
		$this->settings   = $settings ?? new Log_Settings();
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		add_action( 'wp_mail_succeeded', array( $this, 'log_success' ) );
		add_action( 'wp_mail_failed', array( $this, 'log_failure' ) );
		add_action( Plugin_Main::PURGE_HOOK, array( $this, 'purge' ) );
	}

	/**
	 * Logs a sent email.
	 *
	 * @since 1.2.0
	 *
	 * @param array $mail_data Email data, as passed to `wp_mail_succeeded`.
	 */
	public function log_success( $mail_data ) {
		$mail_data = is_array( $mail_data ) ? $mail_data : array();

		$this->log( 'sent', $mail_data, '' );
	}

	/**
	 * Logs a failed email.
	 *
	 * @since 1.2.0
	 *
	 * @param \WP_Error $error Error, as passed to `wp_mail_failed`.
	 */
	public function log_failure( $error ) {
		if ( ! $error instanceof \WP_Error ) {
			return;
		}

		$mail_data = $error->get_error_data();
		$mail_data = is_array( $mail_data ) ? $mail_data : array();

		$this->log( 'failed', $mail_data, $error->get_error_message() );
	}

	/**
	 * Logs an email that was not sent because sending is paused.
	 *
	 * @since 1.4.0
	 *
	 * @param array $mail_data Email data, as passed to `pre_wp_mail`.
	 */
	public function log_paused( $mail_data ) {
		$mail_data = is_array( $mail_data ) ? $mail_data : array();

		$this->log( self::STATUS_PAUSED, $mail_data, '' );
	}

	/**
	 * Returns the label of a logged status.
	 *
	 * @since 1.4.0
	 *
	 * @param string $status Either `sent`, `failed` or `paused`.
	 * @return string Status label.
	 */
	public static function get_status_label( string $status ): string {
		if ( self::STATUS_PAUSED === $status ) {
			return __( 'Not sent (paused)', 'smtp' );
		}

		return 'sent' === $status ? __( 'Sent', 'smtp' ) : __( 'Failed', 'smtp' );
	}

	/**
	 * Deletes entries older than the retention period.
	 *
	 * @since 1.2.0
	 */
	public function purge() {
		$days = $this->settings->get_retention_days();

		if ( $days > 0 && false === $this->repository->purge( $days ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'The email log could not be purged because the database query failed.', 'smtp' ), '1.3.0' );
		}
	}

	/**
	 * Writes a log entry.
	 *
	 * @since 1.2.0
	 *
	 * @param string $status    Either `sent`, `failed` or `paused`.
	 * @param array  $mail_data Email data.
	 * @param string $error     Error message, if any.
	 */
	private function log( string $status, array $mail_data, string $error ) {
		/**
		 * Filters whether an email should be logged.
		 *
		 * @since 1.2.0
		 * @since 1.4.0 The status can be `paused`.
		 *
		 * @param bool   $enabled   Whether to log the email. Default true.
		 * @param array  $mail_data Email data.
		 * @param string $status    Either `sent`, `failed` or `paused`.
		 */
		if ( ! apply_filters( 'smtp_log_enabled', true, $mail_data, $status ) ) {
			return;
		}

		$recipients = isset( $mail_data['to'] ) ? (array) $mail_data['to'] : array();
		$recipients = array_filter( array_map( 'strval', array_filter( $recipients, 'is_scalar' ) ) );
		$subject    = isset( $mail_data['subject'] ) && is_string( $mail_data['subject'] ) ? $mail_data['subject'] : '';

		// Nobody delivers a paused email.
		$provider = self::STATUS_PAUSED === $status ? '' : $this->tracker->get_provider();

		// Only a connection that delivered the email is credited. The default connection stays empty, like
		// the entries logged before there were connections.
		$connection_id = $this->tracker->get_connection_id();
		if ( Connections::DEFAULT_ID === $connection_id || in_array( $provider, array( '', Delivery_Tracker::PROVIDER_DEFAULT, Delivery_Tracker::PROVIDER_OTHER ), true ) ) {
			$connection_id = '';
		}

		$this->repository->insert(
			array(
				'recipient'     => $this->clean_text( implode( ', ', $recipients ) ),
				'subject'       => $this->clean_text( $subject ),
				'status'        => $status,
				'error'         => $this->clean_text( $error ),
				'provider'      => $provider,
				'connection_id' => $connection_id,
			)
		);
	}

	/**
	 * Prepares a text value for storage.
	 *
	 * Values are stored as sent and escaped on output. Stripping tags here would remove
	 * addresses written as `Name <email>` and the addresses PHPMailer quotes in its errors.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text Raw text.
	 * @return string Text with invalid UTF-8, control characters and line breaks removed.
	 */
	private function clean_text( string $text ): string {
		$text = $this->scrub_utf8( $text );

		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text ) );
	}

	/**
	 * Replaces invalid UTF-8 sequences in a string.
	 *
	 * The strip mode of wp_check_invalid_utf8() relies on iconv() before WordPress 6.9,
	 * which raises a notice on invalid input with some iconv implementations.
	 *
	 * @since 1.2.0
	 *
	 * @param string $text Raw text.
	 * @return string Valid UTF-8 text.
	 */
	private function scrub_utf8( string $text ): string {
		if ( '' !== wp_check_invalid_utf8( $text ) ) {
			return $text;
		}

		if ( function_exists( 'wp_scrub_utf8' ) ) {
			return wp_scrub_utf8( $text );
		}

		if ( function_exists( 'mb_convert_encoding' ) ) {
			return (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}

		return '';
	}
}
