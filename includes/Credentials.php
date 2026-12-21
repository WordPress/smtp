<?php
/**
 * Class WordPress\SMTP\Credentials
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Reads and writes secret values (passwords, API keys).
 *
 * All access to secrets goes through this class so the storage can be replaced
 * (for example by the core credentials API) without touching the rest of the plugin.
 *
 * @since 1.2.0
 */
class Credentials {

	/**
	 * Name of the option that stores the secrets.
	 *
	 * @since 1.2.0
	 */
	const OPTION = 'smtp_credentials';

	/**
	 * Returns a stored secret.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key Secret key.
	 * @return string Secret value, or an empty string when not set.
	 */
	public function get( string $key ): string {
		$secrets = get_option( self::OPTION, array() );

		if ( ! is_array( $secrets ) || ! isset( $secrets[ $key ] ) || ! is_string( $secrets[ $key ] ) ) {
			return '';
		}

		return $secrets[ $key ];
	}

	/**
	 * Stores a secret.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key   Secret key.
	 * @param string $value Secret value.
	 */
	public function set( string $key, string $value ) {
		$secrets = self::read_fresh();

		$secrets[ $key ] = $value;

		// Not autoloaded: secrets are only needed when sending mail or saving settings.
		update_option( self::OPTION, $secrets, false );
	}

	/**
	 * Deletes every secret whose key starts with a prefix.
	 *
	 * @since 1.3.0
	 *
	 * @param string $prefix Key prefix. An empty prefix deletes nothing.
	 */
	public function delete_prefixed( string $prefix ) {
		if ( '' === $prefix ) {
			return;
		}

		$secrets = self::read_fresh();
		$count   = count( $secrets );

		foreach ( array_keys( $secrets ) as $key ) {
			if ( 0 === strpos( (string) $key, $prefix ) ) {
				unset( $secrets[ $key ] );
			}
		}

		// Nothing to delete, or the option is corrupted: leave it as it is.
		if ( count( $secrets ) === $count ) {
			return;
		}

		// Like delete(): the option is deleted once it holds no secret.
		if ( empty( $secrets ) ) {
			delete_option( self::OPTION );

			return;
		}

		update_option( self::OPTION, $secrets, false );
	}

	/**
	 * Removes a stored secret. The option is deleted once it holds no secret.
	 *
	 * @since 1.3.0
	 *
	 * @param string $key Secret key.
	 */
	public function delete( string $key ) {
		$secrets = self::read_fresh();

		if ( ! array_key_exists( $key, $secrets ) ) {
			return;
		}

		unset( $secrets[ $key ] );

		if ( empty( $secrets ) ) {
			delete_option( self::OPTION );

			return;
		}

		update_option( self::OPTION, $secrets, false );
	}

	/**
	 * Moves a secret to another key in one write, so a failure keeps it under the old one.
	 *
	 * A secret already stored under the new key is kept, and the old one is dropped.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $old_key Current key.
	 * @param string $new_key New key.
	 */
	public function rename( string $old_key, string $new_key ) {
		$secrets = self::read_fresh();

		if ( ! array_key_exists( $old_key, $secrets ) || $old_key === $new_key ) {
			return;
		}

		if ( ! isset( $secrets[ $new_key ] ) || '' === $secrets[ $new_key ] ) {
			$secrets[ $new_key ] = $secrets[ $old_key ];
		}

		unset( $secrets[ $old_key ] );

		update_option( self::OPTION, $secrets, false );
	}

	/**
	 * Returns the keys of the stored secrets that start with a prefix.
	 *
	 * @since 1.3.0
	 *
	 * @param string $prefix Key prefix.
	 * @return string[] Secret keys.
	 */
	public function get_keys( string $prefix ): array {
		$secrets = get_option( self::OPTION, array() );
		if ( ! is_array( $secrets ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'strval', array_keys( $secrets ) ),
				static function ( $key ) use ( $prefix ) {
					return 0 === strpos( $key, $prefix );
				}
			)
		);
	}

	/**
	 * Reads the stored secrets from the database, not from the object cache.
	 *
	 * Writes change one secret and save all of them. A copy cached earlier in the request, for
	 * example before a cron event renewed a token or an administrator saved a secret, would put
	 * back the old values of the others.
	 *
	 * @since 1.3.0
	 *
	 * @return array Secrets keyed by secret key.
	 */
	private static function read_fresh(): array {
		wp_cache_delete( self::OPTION, 'options' );

		$secrets = get_option( self::OPTION, array() );

		return is_array( $secrets ) ? $secrets : array();
	}
}
