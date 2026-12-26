<?php
/**
 * Class WordPress\SMTP\Log_Settings
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Reads and sanitizes the settings of the email log.
 *
 * Only the number of days to keep entries for, for now. It applies to the whole site, not to one
 * connection, so it is not part of `Settings`.
 *
 * @since 1.3.0
 */
class Log_Settings {

	/**
	 * Name of the option that stores the log settings.
	 *
	 * @since 1.3.0
	 */
	const OPTION = 'smtp_log_settings';

	/**
	 * Name of the constant that defines the retention in `wp-config.php`.
	 *
	 * @since 1.3.0
	 */
	const RETENTION_CONSTANT = 'SMTP_LOG_RETENTION_DAYS';

	/**
	 * Name of the constant that is checked.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	private $constant;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 *
	 * @param string $constant Optional. Constant that defines the retention. Default `SMTP_LOG_RETENTION_DAYS`, other names are for tests.
	 */
	public function __construct( string $constant = self::RETENTION_CONSTANT ) {
		$this->constant = $constant;
	}

	/**
	 * Whether the retention is defined by a constant.
	 *
	 * @since 1.3.0
	 *
	 * @return bool True when locked by a constant.
	 */
	public function is_locked(): bool {
		return defined( $this->constant );
	}

	/**
	 * Returns the configured number of days, before the `smtp_log_retention_days` filter.
	 *
	 * Order: constant, saved value, default. `0` keeps entries forever. A constant that is not
	 * a whole number of days, 0 or more, falls back to the default, so a typo never stops the purge.
	 *
	 * @since 1.3.0
	 *
	 * @return int Number of days.
	 */
	public function get_configured_days(): int {
		if ( $this->is_locked() ) {
			$days = constant( $this->constant );

			if ( is_int( $days ) && $days >= 0 ) {
				return $days;
			}

			return is_string( $days ) && ctype_digit( $days ) ? (int) $days : Logger::DEFAULT_RETENTION_DAYS;
		}

		$saved = get_option( self::OPTION, array() );

		if ( is_array( $saved ) && isset( $saved['retention_days'] ) ) {
			return max( 0, (int) $saved['retention_days'] );
		}

		return Logger::DEFAULT_RETENTION_DAYS;
	}

	/**
	 * Returns the number of days entries are kept, which is what the purge uses.
	 *
	 * The filter runs last, so code can still override the constant and the saved value.
	 *
	 * @since 1.3.0
	 *
	 * @return int Number of days. `0` or less means entries are not deleted.
	 */
	public function get_retention_days(): int {
		/**
		 * Filters the number of days email log entries are kept.
		 *
		 * @since 1.2.0
		 * @since 1.3.0 Receives the days set by the `SMTP_LOG_RETENTION_DAYS` constant or the settings screen.
		 *
		 * @param int $days Number of days. Default 30. `0` or less keeps entries forever.
		 */
		return (int) apply_filters( 'smtp_log_retention_days', $this->get_configured_days() );
	}

	/**
	 * Returns where the configured number of days comes from.
	 *
	 * @since 1.3.0
	 *
	 * @return string One of `constant`, `database` or `default`.
	 */
	public function get_source(): string {
		if ( $this->is_locked() ) {
			return 'constant';
		}

		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) && isset( $saved['retention_days'] ) ? 'database' : 'default';
	}

	/**
	 * Sanitizes the submitted settings.
	 *
	 * A value defined by the constant is never saved, so removing the constant brings back what was saved before.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Keeps the saved value when the field was not submitted.
	 *
	 * @param mixed $input Submitted value.
	 * @return array Value to save.
	 */
	public function sanitize( $input ): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		// The option is part of the main settings form, and options.php passes null when the field is missing from it.
		if ( null === $input || $this->is_locked() ) {
			return $saved;
		}

		$days = is_array( $input ) && isset( $input['retention_days'] ) ? $input['retention_days'] : '';

		// Anything but a whole number of days, including a negative one, goes back to the default.
		if ( ! is_scalar( $days ) || ! preg_match( '/^\d{1,5}$/', trim( (string) $days ) ) ) {
			add_settings_error(
				self::OPTION,
				'smtp_invalid_retention',
				sprintf(
					/* translators: %d: default number of days */
					__( 'The number of days to keep log entries must be a whole number, 0 or more. It was reset to %d.', 'smtp' ),
					Logger::DEFAULT_RETENTION_DAYS
				)
			);
			$days = Logger::DEFAULT_RETENTION_DAYS;
		}

		return array( 'retention_days' => (int) $days );
	}

	/**
	 * Saves the number of days, for WP-CLI.
	 *
	 * @since 1.3.0
	 *
	 * @param int $days Number of days. `0` keeps entries forever.
	 */
	public function update( int $days ) {
		update_option( self::OPTION, array( 'retention_days' => max( 0, $days ) ) );
	}
}
