<?php
/**
 * Class WordPress\SMTP\Attachment_Store
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Keeps copies of the files attached to logged emails.
 *
 * The copies are in a folder in uploads that Apache does not serve. Other servers ignore `.htaccess`, so every
 * copy also has a random name without an extension, which can not be guessed or run as code. The random name is
 * only in the log table and must never be shown.
 *
 * It is also the only class that knows the format of the `attachments` column: a JSON list with the `name`,
 * `type`, `size` and `file` (random name) of each file, and the `cid` of an embedded image. `file` is empty when
 * the file could not be copied, so it is known that the email is not complete.
 *
 * @since 1.4.0
 */
class Attachment_Store {

	/**
	 * Name of the folder in uploads.
	 *
	 * @since 1.4.0
	 */
	const FOLDER = 'smtp-attachments';

	/**
	 * Rules that stop Apache from serving the folder.
	 *
	 * @since 1.4.0
	 */
	const HTACCESS = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	/**
	 * Copies the files of an email.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $attachments Attachments, as passed to `wp_mail()`: paths, optionally keyed by file name.
	 * @param mixed $embeds      Optional. Embedded images, as passed to `wp_mail()`: paths keyed by content ID.
	 * @return string Value of the `attachments` column, or an empty string when the email has no files.
	 */
	public function store( $attachments, $embeds = array() ): string {
		$files = array();

		foreach ( $this->get_paths( $attachments ) as $name => $path ) {
			$files[] = $this->store_file( $path, is_string( $name ) && '' !== $name ? $name : wp_basename( $path ) );
		}

		foreach ( $this->get_paths( $embeds ) as $cid => $path ) {
			$files[] = $this->store_file( $path, wp_basename( $path ) ) + array( 'cid' => (string) $cid );
		}

		return array() === $files ? '' : (string) wp_json_encode( $files );
	}

	/**
	 * Returns the files of a log entry.
	 *
	 * @since 1.4.0
	 *
	 * @param string $value Value of the `attachments` column.
	 * @return array[] Files, see the class description.
	 */
	public static function get_files( string $value ): array {
		$files = json_decode( $value, true );

		return is_array( $files ) ? array_filter( $files, 'is_array' ) : array();
	}

	/**
	 * Deletes the copies of a log entry.
	 *
	 * @since 1.4.0
	 *
	 * @param string $value Value of the `attachments` column.
	 */
	public function delete( string $value ) {
		foreach ( self::get_files( $value ) as $file ) {
			$name = $file['file'] ?? '';

			// Only a name this class made, so a changed log entry can not delete another file.
			if ( is_string( $name ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $name ) && file_exists( $this->get_folder() . $name ) ) {
				wp_delete_file( $this->get_folder() . $name );
			}
		}
	}

	/**
	 * Deletes the folder with every copy, on uninstall.
	 *
	 * @since 1.4.0
	 */
	public function delete_all() {
		$folder = $this->get_folder();

		if ( ! is_dir( $folder ) ) {
			return;
		}

		foreach ( new \DirectoryIterator( $folder ) as $file ) {
			if ( $file->isFile() ) {
				wp_delete_file( $file->getPathname() );
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Stays when a file could not be deleted.
		@rmdir( $folder );
	}

	/**
	 * Returns the folder of the current site. It may not exist yet.
	 *
	 * @since 1.4.0
	 *
	 * @return string Path with a trailing slash.
	 */
	public function get_folder(): string {
		return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . self::FOLDER . '/';
	}

	/**
	 * Returns the file paths of a `wp_mail()` argument.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $paths Paths, or a string with one path per line.
	 * @return string[] Paths, with their keys.
	 */
	private function get_paths( $paths ): array {
		if ( is_string( $paths ) ) {
			$paths = explode( "\n", str_replace( "\r\n", "\n", $paths ) );
		}

		return array_filter(
			is_array( $paths ) ? $paths : array(),
			static function ( $path ) {
				return is_string( $path ) && '' !== $path;
			}
		);
	}

	/**
	 * Copies one file.
	 *
	 * @since 1.4.0
	 *
	 * @param string $path Path of the file.
	 * @param string $name File name in the email.
	 * @return array File, see the class description.
	 */
	private function store_file( string $path, string $name ): array {
		$file = array(
			'name' => $name,
			'type' => (string) wp_check_filetype( wp_basename( $path ) )['type'],
			'size' => 0,
			'file' => '',
		);

		// Like PHPMailer, which does not attach a URL or a file it can not read.
		if ( wp_is_stream( $path ) || ! is_file( $path ) || ! is_readable( $path ) || ! $this->prepare_folder() ) {
			return $file;
		}

		$copy   = bin2hex( random_bytes( 16 ) );
		$target = $this->get_folder() . $copy;

		// A warning here would show on the page that sends the email.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @copy( $path, $target ) ) {
			// A full disk can leave a part of the file.
			if ( file_exists( $target ) ) {
				wp_delete_file( $target );
			}

			return $file;
		}

		$file['size'] = (int) filesize( $target );
		$file['file'] = $copy;

		return $file;
	}

	/**
	 * Creates the folder and the files that protect it.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the folder exists and is protected. Without protection nothing is stored.
	 */
	private function prepare_folder(): bool {
		$folder = $this->get_folder();

		if ( ! wp_mkdir_p( $folder ) ) {
			return false;
		}

		$guards = array(
			'.htaccess' => self::HTACCESS,
			'index.php' => "<?php\n// Silence is golden.\n",
		);

		foreach ( $guards as $name => $content ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem can ask for credentials, and email is sent from any request.
			if ( ! file_exists( $folder . $name ) && strlen( $content ) !== @file_put_contents( $folder . $name, $content ) ) {
				return false;
			}
		}

		return true;
	}
}
