<?php
/**
 * Class WordPress\SMTP\Initiator
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Finds out what sent an email: a plugin, a must-use plugin, a theme or WordPress itself.
 *
 * The call stack of `wp_mail()` is read when the email is logged. The first file above the call that
 * belongs to a plugin, a must-use plugin or a theme is the source. When WordPress sends the email on
 * behalf of a plugin or theme (a password reset started by a plugin, for example), both are kept.
 *
 * Sources are stored as keys, so the label follows the current name of the plugin or theme:
 *
 * - `plugin:<folder>` (or `plugin:<file>.php` for a plugin that is a single file)
 * - `mu-plugin:<file or folder>`
 * - `theme:<folder>`
 * - `core`, or `core|<key>` when WordPress sent it on behalf of a plugin or theme
 * - `unknown` when no file could be matched
 *
 * @since 1.4.0
 */
class Initiator {

	/**
	 * Key of an email sent by WordPress itself.
	 *
	 * @since 1.4.0
	 */
	const CORE = 'core';

	/**
	 * Key of an email whose source could not be found.
	 *
	 * @since 1.4.0
	 */
	const UNKNOWN = 'unknown';

	/**
	 * Longest key that fits in the `initiator` column.
	 *
	 * @since 1.4.0
	 */
	const MAX_LENGTH = 191;

	/**
	 * Returns the source of the email being sent.
	 *
	 * Must run while `wp_mail()` runs, as the `wp_mail_succeeded` and `wp_mail_failed` listeners do.
	 *
	 * @since 1.4.0
	 *
	 * @return string Source key.
	 */
	public function detect(): string {
		// Only file names are needed: the arguments could hold the whole email.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		return $this->from_trace( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) );
	}

	/**
	 * Returns the source of an email from a call stack.
	 *
	 * The nearest `wp_mail()` frame is the email being logged: a listener of one email can send
	 * another, and each is credited to its own caller.
	 *
	 * @since 1.4.0
	 *
	 * @param array[] $trace Call stack, as returned by `debug_backtrace()`, innermost frame first.
	 * @return string Source key.
	 */
	public function from_trace( array $trace ): string {
		$start = null;

		foreach ( $trace as $index => $frame ) {
			if ( isset( $frame['function'] ) && 'wp_mail' === $frame['function'] && ! isset( $frame['class'] ) ) {
				$start = $index;
				break;
			}
		}

		if ( null === $start ) {
			return self::UNKNOWN;
		}

		$core = false;

		// The `file` of a frame is where its function was called from, so the `wp_mail()` frame
		// itself names the file that called `wp_mail()`.
		foreach ( array_slice( $trace, $start ) as $frame ) {
			if ( empty( $frame['file'] ) || ! is_string( $frame['file'] ) ) {
				continue;
			}

			$key = $this->get_file_key( $frame['file'] );

			if ( self::CORE === $key ) {
				$core = true;
				continue;
			}

			if ( '' !== $key ) {
				return $core ? self::CORE . '|' . $key : $key;
			}
		}

		return $core ? self::CORE : self::UNKNOWN;
	}

	/**
	 * Returns the key of the plugin, must-use plugin or theme a file belongs to.
	 *
	 * @since 1.4.0
	 *
	 * @param string $file File path.
	 * @return string Source key, `core` for a WordPress file, or an empty string for any other file.
	 */
	public function get_file_key( string $file ): string {
		$file = wp_normalize_path( $file );

		$mu_folder = $this->get_relative_folder( $file, array( WPMU_PLUGIN_DIR ) );
		if ( '' !== $mu_folder ) {
			return 'mu-plugin:' . $mu_folder;
		}

		// plugin_basename() also knows the real path of a plugin folder that is a symbolic link. A file
		// outside the plugin folders comes back whole, only without its leading and trailing slashes.
		$basename = wp_normalize_path( plugin_basename( $file ) );
		if ( '' !== $basename && trim( $file, '/' ) !== $basename && ! path_is_absolute( $basename ) ) {
			return 'plugin:' . (string) strtok( $basename, '/' );
		}

		$theme_folder = $this->get_relative_folder( $file, $this->get_theme_directories() );
		if ( '' !== $theme_folder ) {
			return 'theme:' . $theme_folder;
		}

		if ( $this->is_core_file( $file ) ) {
			return self::CORE;
		}

		return '';
	}

	/**
	 * Returns a readable label for a source key.
	 *
	 * A plugin or theme that is no longer installed is shown by its folder name. A key that is
	 * not in a known format, for example one set with the `smtp_log_initiator` filter, is shown as is.
	 *
	 * @since 1.4.0
	 *
	 * @param string $key Source key.
	 * @return string Label, or an empty string for an empty key.
	 */
	public function get_label( string $key ): string {
		if ( '' === $key ) {
			return '';
		}

		if ( self::CORE === $key ) {
			return __( 'WordPress core', 'smtp' );
		}

		if ( self::UNKNOWN === $key ) {
			return __( 'Unknown', 'smtp' );
		}

		if ( 0 === strpos( $key, self::CORE . '|' ) ) {
			return sprintf(
				/* translators: %s: name of the plugin or theme on whose behalf WordPress sent the email */
				__( 'WordPress core, via %s', 'smtp' ),
				$this->get_label( substr( $key, strlen( self::CORE ) + 1 ) )
			);
		}

		$parts = explode( ':', $key, 2 );
		if ( 2 !== count( $parts ) || '' === $parts[1] ) {
			return $key;
		}

		list( $type, $slug ) = $parts;

		switch ( $type ) {
			case 'plugin':
				return $this->get_plugin_name( $slug );

			case 'mu-plugin':
				return sprintf(
					/* translators: %s: name of a must-use plugin */
					__( '%s (must-use plugin)', 'smtp' ),
					$this->get_mu_plugin_name( $slug )
				);

			case 'theme':
				$theme = wp_get_theme( $slug );

				return sprintf(
					/* translators: %s: theme name */
					__( '%s (theme)', 'smtp' ),
					$theme->exists() ? $theme->get( 'Name' ) : $slug
				);
		}

		return $key;
	}

	/**
	 * Returns the name of an installed plugin from its folder or file name.
	 *
	 * @since 1.4.0
	 *
	 * @param string $slug Plugin folder, or file name of a single file plugin.
	 * @return string Plugin name, or the slug when the plugin is not installed.
	 */
	private function get_plugin_name( string $slug ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( get_plugins() as $basename => $plugin ) {
			if ( ( $basename === $slug || 0 === strpos( $basename, $slug . '/' ) ) && ! empty( $plugin['Name'] ) ) {
				return $plugin['Name'];
			}
		}

		return $slug;
	}

	/**
	 * Returns the name of a must-use plugin from its file or folder name.
	 *
	 * @since 1.4.0
	 *
	 * @param string $slug File name, or the folder of a must-use plugin loaded by a file of its own.
	 * @return string Plugin name, or the slug when it has no plugin header.
	 */
	private function get_mu_plugin_name( string $slug ): string {
		if ( ! function_exists( 'get_mu_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = get_mu_plugins();

		return isset( $plugins[ $slug ] ) && ! empty( $plugins[ $slug ]['Name'] ) ? $plugins[ $slug ]['Name'] : $slug;
	}

	/**
	 * Returns every folder themes can be in, with the real path of each.
	 *
	 * `get_theme_roots()` lists only the folders that hold a theme, relative to `wp-content`, so the
	 * folders added with `register_theme_directory()` are read from where WordPress keeps them.
	 * The folders of the active themes are added too, in case they are symbolic links.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Folders.
	 */
	private function get_theme_directories(): array {
		global $wp_theme_directories;

		$folders   = is_array( $wp_theme_directories ) ? $wp_theme_directories : array();
		$folders[] = get_theme_root();

		foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $theme ) {
			$real = realpath( $theme );
			if ( false !== $real ) {
				$folders[] = dirname( $real );
			}
		}

		return array_values( array_unique( $folders ) );
	}

	/**
	 * Returns the first folder (or file) of a path below one of the given folders.
	 *
	 * Each folder is also compared by its real path, so a symbolic link to it matches.
	 *
	 * @since 1.4.0
	 *
	 * @param string   $file    Normalized file path.
	 * @param string[] $folders Folders.
	 * @return string Folder or file name right below the matching folder, or an empty string.
	 */
	private function get_relative_folder( string $file, array $folders ): string {
		foreach ( $folders as $folder ) {
			$paths = array( $folder );
			$real  = realpath( $folder );
			if ( false !== $real ) {
				$paths[] = $real;
			}

			foreach ( $paths as $path ) {
				$path = trailingslashit( wp_normalize_path( $path ) );

				if ( '/' !== $path && 0 === strpos( $file, $path ) ) {
					return (string) strtok( substr( $file, strlen( $path ) ), '/' );
				}
			}
		}

		return '';
	}

	/**
	 * Whether a file is part of WordPress: in `wp-admin`, in `wp-includes`, or a file such as
	 * `wp-login.php` directly in the WordPress folder.
	 *
	 * @since 1.4.0
	 *
	 * @param string $file Normalized file path.
	 * @return bool Whether it is a WordPress file.
	 */
	private function is_core_file( string $file ): bool {
		$root = trailingslashit( wp_normalize_path( ABSPATH ) );

		if ( 0 !== strpos( $file, $root ) ) {
			return false;
		}

		$relative = substr( $file, strlen( $root ) );

		return 0 === strpos( $relative, 'wp-admin/' ) || 0 === strpos( $relative, WPINC . '/' ) || false === strpos( $relative, '/' );
	}
}
