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
 * The number of days to keep entries for, and whether the message body and the attachments are stored. They
 * apply to the whole site, not to one connection, so they are not part of `Settings`.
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
	 * Name of the constant that defines whether the message body is stored, in `wp-config.php`.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_CONSTANT = 'SMTP_LOG_CONTENT';

	/**
	 * Name of the constant that defines whether attachments are stored, in `wp-config.php`.
	 *
	 * @since 1.4.0
	 */
	const ATTACHMENTS_CONSTANT = 'SMTP_LOG_ATTACHMENTS';

	/**
	 * Store no message body. The default.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_OFF = 'off';

	/**
	 * Store the message body of failed emails only.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_FAILED = 'failed';

	/**
	 * Store the message body of every email.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_ALL = 'all';

	/**
	 * Name of the constant that is checked.
	 *
	 * @since 1.3.0
	 * @var string
	 */
	private $constant;

	/**
	 * Name of the constant that defines the content mode.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private $content_constant;

	/**
	 * Name of the constant that defines the attachments mode.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private $attachments_constant;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Added the `$content_constant` and `$attachments_constant` parameters.
	 *
	 * @param string $constant             Optional. Constant that defines the retention. Default `SMTP_LOG_RETENTION_DAYS`, other names are for tests.
	 * @param string $content_constant     Optional. Constant that defines the content mode. Default `SMTP_LOG_CONTENT`, other names are for tests.
	 * @param string $attachments_constant Optional. Constant that defines the attachments mode. Default `SMTP_LOG_ATTACHMENTS`, other names are for tests.
	 */
	public function __construct( string $constant = self::RETENTION_CONSTANT, string $content_constant = self::CONTENT_CONSTANT, string $attachments_constant = self::ATTACHMENTS_CONSTANT ) {
		$this->constant             = $constant;
		$this->content_constant     = $content_constant;
		$this->attachments_constant = $attachments_constant;
	}

	/**
	 * Returns the modes of the content and the attachments settings, from the fewest emails to the most.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Mode slugs.
	 */
	public static function get_content_modes(): array {
		return array( self::CONTENT_OFF, self::CONTENT_FAILED, self::CONTENT_ALL );
	}

	/**
	 * Whether the content mode is defined by a constant.
	 *
	 * @since 1.4.0
	 *
	 * @return bool True when locked by a constant.
	 */
	public function is_content_locked(): bool {
		return defined( $this->content_constant );
	}

	/**
	 * Returns whether the message body is stored: `off`, `failed` or `all`.
	 *
	 * Order: constant, saved value, `off`. A value that is not a mode, in the constant too, means `off`,
	 * so a typo never starts storing email.
	 *
	 * @since 1.4.0
	 *
	 * @return string Mode slug.
	 */
	public function get_content_mode(): string {
		if ( $this->is_content_locked() ) {
			$mode = constant( $this->content_constant );
		} else {
			$saved = get_option( self::OPTION, array() );
			$mode  = is_array( $saved ) && isset( $saved['content'] ) ? $saved['content'] : self::CONTENT_OFF;
		}

		return is_string( $mode ) && in_array( $mode, self::get_content_modes(), true ) ? $mode : self::CONTENT_OFF;
	}

	/**
	 * Returns where the content mode comes from.
	 *
	 * @since 1.4.0
	 *
	 * @return string One of `constant`, `database` or `default`.
	 */
	public function get_content_source(): string {
		if ( $this->is_content_locked() ) {
			return 'constant';
		}

		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) && isset( $saved['content'] ) ? 'database' : 'default';
	}

	/**
	 * Whether the attachments mode is defined by a constant.
	 *
	 * @since 1.4.0
	 *
	 * @return bool True when locked by a constant.
	 */
	public function is_attachments_locked(): bool {
		return defined( $this->attachments_constant );
	}

	/**
	 * Returns whether attachments are stored: `off`, `failed` or `all`.
	 *
	 * Order: constant, saved value, `off`. Like the content mode, a value that is not a mode means `off`. It
	 * never covers more emails than the content mode, also when both are constants.
	 *
	 * @since 1.4.0
	 *
	 * @return string Mode slug.
	 */
	public function get_attachments_mode(): string {
		if ( $this->is_attachments_locked() ) {
			$mode = constant( $this->attachments_constant );
		} else {
			$saved = get_option( self::OPTION, array() );
			$mode  = is_array( $saved ) && isset( $saved['attachments'] ) ? $saved['attachments'] : self::CONTENT_OFF;
		}

		return self::limit_mode( $mode, $this->get_content_mode() );
	}

	/**
	 * Returns where the attachments mode comes from.
	 *
	 * @since 1.4.0
	 *
	 * @return string One of `constant`, `database` or `default`.
	 */
	public function get_attachments_source(): string {
		if ( $this->is_attachments_locked() ) {
			return 'constant';
		}

		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) && isset( $saved['attachments'] ) ? 'database' : 'default';
	}

	/**
	 * Returns a mode that covers no more emails than another one.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $mode  Mode slug. Anything else counts as `off`.
	 * @param mixed $limit Mode slug that must not be exceeded. Anything else counts as `off`.
	 * @return string Mode slug.
	 */
	public static function limit_mode( $mode, $limit ): string {
		$modes = self::get_content_modes();

		// `off` is the first mode, which is also what `false` (not a mode) becomes as a number.
		return $modes[ min( (int) array_search( $mode, $modes, true ), (int) array_search( $limit, $modes, true ) ) ];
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
		if ( null === $input ) {
			return $saved;
		}

		$input = is_array( $input ) ? $input : array();

		// A value defined by a constant keeps what was saved.
		$content = $saved['content'] ?? null;
		if ( ! $this->is_content_locked() && isset( $input['content'] ) ) {
			$submitted = is_string( $input['content'] ) ? $input['content'] : '';
			$content   = in_array( $submitted, self::get_content_modes(), true ) ? $submitted : self::CONTENT_OFF;
		}

		$attachments = $saved['attachments'] ?? null;
		$submitted   = ! $this->is_attachments_locked() && isset( $input['attachments'] );
		if ( $submitted ) {
			$attachments = $input['attachments'];
		}

		// Lowered together with the content, so storing content again later does not bring attachments back.
		// A content constant can be removed again, so it does not change what was saved.
		if ( null !== $attachments && ( $submitted || ! $this->is_content_locked() ) ) {
			$attachments = self::limit_mode( $attachments, $this->is_content_locked() ? $this->get_content_mode() : $content );
		}

		$modes = array_filter(
			array(
				'content'     => $content,
				'attachments' => $attachments,
			),
			static function ( $mode ) {
				return null !== $mode;
			}
		);

		if ( $this->is_locked() ) {
			return array_merge( $saved, $modes );
		}

		$days = isset( $input['retention_days'] ) ? $input['retention_days'] : '';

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

		return array( 'retention_days' => (int) $days ) + $modes;
	}

	/**
	 * Saves the number of days, for WP-CLI.
	 *
	 * @since 1.3.0
	 *
	 * @param int $days Number of days. `0` keeps entries forever.
	 */
	public function update( int $days ) {
		$saved                   = get_option( self::OPTION, array() );
		$saved                   = is_array( $saved ) ? $saved : array();
		$saved['retention_days'] = max( 0, $days );

		update_option( self::OPTION, $saved );
	}

	/**
	 * Saves the content mode, for WP-CLI. Lowers a saved attachments mode that covers more emails.
	 *
	 * @since 1.4.0
	 *
	 * @param string $mode One of the content modes. Anything else is saved as `off`.
	 */
	public function update_content_mode( string $mode ) {
		$saved            = get_option( self::OPTION, array() );
		$saved            = is_array( $saved ) ? $saved : array();
		$saved['content'] = in_array( $mode, self::get_content_modes(), true ) ? $mode : self::CONTENT_OFF;

		if ( isset( $saved['attachments'] ) ) {
			$saved['attachments'] = self::limit_mode( $saved['attachments'], $saved['content'] );
		}

		update_option( self::OPTION, $saved );
	}

	/**
	 * Saves the attachments mode, for WP-CLI.
	 *
	 * @since 1.4.0
	 *
	 * @param string $mode One of the content modes. Lowered to the content mode when it covers more emails.
	 */
	public function update_attachments_mode( string $mode ) {
		$saved                = get_option( self::OPTION, array() );
		$saved                = is_array( $saved ) ? $saved : array();
		$saved['attachments'] = self::limit_mode( $mode, $this->get_content_mode() );

		update_option( self::OPTION, $saved );
	}
}
