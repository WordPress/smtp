<?php
/**
 * Class WordPress\SMTP\Pause
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Stops all outgoing email while sending is paused, for example on a staging copy of a live site.
 *
 * It applies to the whole site, not to one connection, so it is not part of `Settings`.
 *
 * @since 1.4.0
 */
class Pause {

	/**
	 * Name of the option that stores whether sending is paused, `'1'` or `'0'`.
	 *
	 * @since 1.4.0
	 */
	const OPTION = 'smtp_pause_sending';

	/**
	 * Name of the constant that pauses sending in `wp-config.php`.
	 *
	 * @since 1.4.0
	 */
	const CONSTANT = 'SMTP_PAUSE_SENDING';

	/**
	 * Name of the constant that is checked.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private $constant;

	/**
	 * Logger, or null to not log the paused emails.
	 *
	 * @since 1.4.0
	 * @var Logger|null
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Logger|null $logger   Optional. Logger of the paused emails. Default null, which does not log them.
	 * @param string      $constant Optional. Constant that pauses sending. Default `SMTP_PAUSE_SENDING`, other names are for tests.
	 */
	public function __construct( ?Logger $logger = null, string $constant = self::CONSTANT ) {
		$this->logger   = $logger;
		$this->constant = $constant;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.4.0
	 */
	public function add_hooks() {
		add_filter( 'wp_mail', array( $this, 'prepare' ), PHP_INT_MAX );
	}

	/**
	 * Adds the callbacks that stop the email when sending is paused, and removes them when it is not.
	 *
	 * `wp_mail()` applies the `wp_mail` filter right before `pre_wp_mail`. The callbacks are not left in
	 * place all the time, because `Delivery_Tracker` reads any `pre_wp_mail` callback as another plugin
	 * that may deliver the email.
	 *
	 * @since 1.4.0
	 *
	 * @param array $args Email data, as passed to the `wp_mail` filter.
	 * @return array Email data, unchanged.
	 */
	public function prepare( $args ) {
		if ( $this->is_paused() ) {
			// First, so a plugin that sends from pre_wp_mail sees that the email was already handled. And
			// last, so no other callback can let the email through.
			add_filter( 'pre_wp_mail', array( $this, 'stop' ), PHP_INT_MIN, 2 );
			add_filter( 'pre_wp_mail', array( $this, 'keep_stopped' ), PHP_INT_MAX );
		} else {
			remove_filter( 'pre_wp_mail', array( $this, 'stop' ), PHP_INT_MIN );
			remove_filter( 'pre_wp_mail', array( $this, 'keep_stopped' ), PHP_INT_MAX );
		}

		return $args;
	}

	/**
	 * Logs the email and stops it before anything is sent.
	 *
	 * Returns true, so the code that sends the email carries on as if it was sent. With false, a checkout or
	 * a form would show an error.
	 *
	 * @since 1.4.0
	 *
	 * @param bool|null $sent      Value of the `pre_wp_mail` filter.
	 * @param array     $mail_data Email data.
	 * @return bool Always true.
	 */
	public function stop( $sent, $mail_data = array() ): bool {
		if ( $this->logger ) {
			$this->logger->log_paused( $mail_data );
		}

		return true;
	}

	/**
	 * Keeps the email stopped, whatever the other callbacks returned.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Always true.
	 */
	public function keep_stopped(): bool {
		return true;
	}

	/**
	 * Whether sending is paused.
	 *
	 * Order: constant, saved value, not paused. A constant that is not a recognized boolean pauses sending:
	 * an email that was not sent can be sent again, one that reached a customer can not be taken back.
	 *
	 * @since 1.4.0
	 *
	 * @return bool True when no email must leave the site.
	 */
	public function is_paused(): bool {
		if ( $this->is_locked() ) {
			return filter_var( constant( $this->constant ), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? true;
		}

		return '1' === (string) get_option( self::OPTION, '0' );
	}

	/**
	 * Whether the pause is defined by a constant.
	 *
	 * @since 1.4.0
	 *
	 * @return bool True when locked by a constant.
	 */
	public function is_locked(): bool {
		return defined( $this->constant );
	}

	/**
	 * Returns where the value comes from.
	 *
	 * @since 1.4.0
	 *
	 * @return string One of `constant`, `database` or `default`.
	 */
	public function get_source(): string {
		if ( $this->is_locked() ) {
			return 'constant';
		}

		return false === get_option( self::OPTION, false ) ? 'default' : 'database';
	}

	/**
	 * Sanitizes the submitted value.
	 *
	 * A value defined by the constant is never saved, so removing the constant brings back what was saved
	 * before. A form without the field does not change the value either, so it never resumes sending.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $input Submitted value.
	 * @return string `'1'` when paused, `'0'` when not.
	 */
	public function sanitize( $input ): string {
		if ( null === $input || $this->is_locked() ) {
			return '1' === (string) get_option( self::OPTION, '0' ) ? '1' : '0';
		}

		return is_scalar( $input ) && filter_var( $input, FILTER_VALIDATE_BOOLEAN ) ? '1' : '0';
	}

	/**
	 * Saves whether sending is paused, for WP-CLI.
	 *
	 * @since 1.4.0
	 *
	 * @param bool $paused Whether to pause sending.
	 */
	public function update( bool $paused ) {
		update_option( self::OPTION, $paused ? '1' : '0' );
	}
}
