<?php
/**
 * Trait WordPress\SMTP\CLI\Settings_Input
 *
 * @package smtp
 */

namespace WordPress\SMTP\CLI;

/**
 * Reads the `key=value` arguments, `--remove-secret` and secrets of the commands that change settings.
 *
 * The class that uses it sets `$input` to the stream that secrets are read from.
 *
 * @since 1.4.0
 */
trait Settings_Input {

	/**
	 * Splits `key=value` arguments.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Moved from Settings_Command.
	 *
	 * @param string[] $args Positional arguments.
	 * @return array Values keyed by setting key.
	 */
	private function parse( array $args ): array {
		$input = array();

		foreach ( $args as $arg ) {
			$parts = explode( '=', $arg, 2 );

			if ( 2 !== count( $parts ) || '' === $parts[0] ) {
				/* translators: %s: command line argument */
				\WP_CLI::error( sprintf( __( 'Invalid argument "%s". Use key=value.', 'smtp' ), $parts[0] ) );
			}

			$input[ $parts[0] ] = $parts[1];
		}

		return $input;
	}

	/**
	 * Returns the keys given to `--remove-secret`.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Moved from Settings_Command.
	 *
	 * @param array $assoc_args Associative arguments.
	 * @return string[] Setting keys, empty when the flag is not used.
	 */
	private function parse_removals( array $assoc_args ): array {
		if ( ! array_key_exists( 'remove-secret', $assoc_args ) ) {
			return array();
		}

		// WP-CLI passes a boolean when the flag has no value.
		if ( ! is_string( $assoc_args['remove-secret'] ) ) {
			\WP_CLI::error( __( 'Use --remove-secret=<key>.', 'smtp' ) );
		}

		return explode( ',', $assoc_args['remove-secret'] );
	}

	/**
	 * Reads a secret, with a hidden prompt in a terminal.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Moved from Settings_Command.
	 *
	 * @param string $label Field label.
	 * @return string Secret.
	 */
	private function read_secret( string $label ): string {
		if ( stream_isatty( $this->input ) ) {
			return \cli\prompt( $label, false, ': ', true );
		}

		$line   = fgets( $this->input );
		$secret = false === $line ? '' : rtrim( $line, "\r\n" );

		if ( '' === $secret ) {
			\WP_CLI::error( __( 'No password received on STDIN.', 'smtp' ) );
		}

		return $secret;
	}
}
