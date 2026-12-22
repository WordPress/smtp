<?php
/**
 * Class WordPress\SMTP\Log_Capability
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Tells which capability a user needs to read the email log.
 *
 * Deleting entries and every other screen of the plugin always need manage_options.
 *
 * @since 1.4.0
 */
class Log_Capability {

	/**
	 * Capability that reads the log by default, and that deletes entries.
	 *
	 * @since 1.4.0
	 */
	const DEFAULT_CAPABILITY = 'manage_options';

	/**
	 * Returns the capability that reads the log.
	 *
	 * @since 1.4.0
	 *
	 * @return string Capability.
	 */
	public static function get(): string {
		/**
		 * Filters the capability needed to read the email log.
		 *
		 * Users with it, but without manage_options, only see the Email log tab and can not delete entries.
		 * They see every logged field of every entry, including every recipient.
		 *
		 * Use a primitive capability. A meta capability such as edit_post needs an object ID,
		 * which is not passed here, so it triggers a _doing_it_wrong() notice.
		 *
		 * @since 1.4.0
		 *
		 * @param string $capability Capability. Default manage_options.
		 */
		$capability = apply_filters( 'smtp_log_capability', self::DEFAULT_CAPABILITY );

		return is_string( $capability ) && '' !== $capability ? $capability : self::DEFAULT_CAPABILITY;
	}

	/**
	 * Returns the capability that opens the screen for the current user.
	 *
	 * Administrators keep their access even when the filtered capability is one they lack.
	 *
	 * @since 1.4.0
	 *
	 * @return string Capability.
	 */
	public static function get_menu_capability(): string {
		return self::can_manage() ? self::DEFAULT_CAPABILITY : self::get();
	}

	/**
	 * Returns whether the current user may read the log.
	 *
	 * Users who manage the plugin can always read it.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the user can read the log.
	 */
	public static function can_view(): bool {
		return self::can_manage() || current_user_can( self::get() );
	}

	/**
	 * Returns whether the current user may manage the plugin and delete log entries.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the user has manage_options.
	 */
	public static function can_manage(): bool {
		return current_user_can( self::DEFAULT_CAPABILITY );
	}
}
