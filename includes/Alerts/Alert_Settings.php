<?php
/**
 * Class WordPress\SMTP\Alerts\Alert_Settings
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

use WordPress\SMTP\Credentials;

/**
 * Reads and sanitizes the alert settings.
 *
 * Values of `password` fields are stored through `Credentials`, never in the settings option.
 *
 * @since 1.2.0
 */
class Alert_Settings {

	/**
	 * Name of the option that stores the alert settings.
	 *
	 * @since 1.2.0
	 */
	const OPTION = 'smtp_alert_settings';

	/**
	 * Channel registry.
	 *
	 * @since 1.2.0
	 * @var Alert_Channel_Registry
	 */
	private $registry;

	/**
	 * Credentials storage.
	 *
	 * @since 1.2.0
	 * @var Credentials
	 */
	private $credentials;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert_Channel_Registry $registry    Channel registry.
	 * @param Credentials            $credentials Credentials storage.
	 */
	public function __construct( Alert_Channel_Registry $registry, Credentials $credentials ) {
		$this->registry    = $registry;
		$this->credentials = $credentials;
	}

	/**
	 * Returns the channel registry.
	 *
	 * @since 1.2.0
	 *
	 * @return Alert_Channel_Registry Channel registry.
	 */
	public function get_registry(): Alert_Channel_Registry {
		return $this->registry;
	}

	/**
	 * Whether a channel is switched on.
	 *
	 * Sites that saved settings before every channel had its own switch have a single `channel` option:
	 * it counts as the switch of that channel until the settings are saved again.
	 *
	 * @since 1.3.0
	 *
	 * @param string $id Channel ID.
	 * @return bool True when the channel exists and is switched on.
	 */
	public function is_channel_enabled( string $id ): bool {
		if ( null === $this->registry->get( $id ) ) {
			return false;
		}

		$options = $this->get_saved_options();

		if ( isset( $options['channels'][ $id ] ) && is_array( $options['channels'][ $id ] ) && isset( $options['channels'][ $id ]['enabled'] ) ) {
			return '1' === (string) $options['channels'][ $id ]['enabled'];
		}

		return isset( $options['channel'] ) && $id === $options['channel'];
	}

	/**
	 * Whether alerts are turned on, meaning at least one channel is switched on.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Several channels can be switched on.
	 *
	 * @return bool True when a channel is switched on.
	 */
	public function is_enabled(): bool {
		foreach ( array_keys( $this->registry->get_all() ) as $id ) {
			if ( $this->is_channel_enabled( $id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the value of a channel field is defined by a constant.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed $field Channel field, as the channel declares it.
	 * @return bool True when locked by a constant.
	 */
	public function is_locked( $field ): bool {
		// Channels come from a filter, and a fatal error here would break the request that sends email.
		return is_array( $field ) && ! empty( $field['constant'] ) && is_string( $field['constant'] ) && defined( $field['constant'] );
	}

	/**
	 * Returns the values of a channel, secrets included.
	 *
	 * A defined constant wins over the saved value.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Fields can be defined by a constant.
	 *
	 * @param Alert_Channel $channel Channel.
	 * @return string[] Values keyed by field key.
	 */
	public function get_channel_values( Alert_Channel $channel ): array {
		$options = $this->get_saved_options();
		$saved   = isset( $options['channels'][ $channel->get_id() ] ) && is_array( $options['channels'][ $channel->get_id() ] ) ? $options['channels'][ $channel->get_id() ] : array();
		$values  = array();

		foreach ( $channel->get_fields() as $key => $field ) {
			if ( $this->is_locked( $field ) ) {
				$constant       = constant( $field['constant'] );
				$values[ $key ] = is_scalar( $constant ) ? (string) $constant : '';
			} elseif ( 'password' === ( $field['type'] ?? '' ) ) {
				$values[ $key ] = $this->credentials->get( self::get_secret_key( $channel->get_id(), $key ) );
			} else {
				$values[ $key ] = isset( $saved[ $key ] ) && is_scalar( $saved[ $key ] ) ? (string) $saved[ $key ] : '';
			}
		}

		return $values;
	}

	/**
	 * Returns the channels that will receive alerts: the ones that are switched on and configured.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Returns every channel that is switched on.
	 *
	 * @return Alert_Channel[] Channels keyed by channel ID.
	 */
	public function get_active_channels(): array {
		$active = array();

		foreach ( $this->registry->get_all() as $id => $channel ) {
			if ( $this->is_channel_enabled( $id ) && $channel->is_configured( $this->get_channel_values( $channel ) ) ) {
				$active[ $id ] = $channel;
			}
		}

		return $active;
	}

	/**
	 * Sanitizes the submitted alert settings.
	 *
	 * The fields of every channel are kept, so switching a channel off does not lose them.
	 * An empty secret keeps the saved one, unless it is listed in the `remove_secrets` of its channel.
	 * Fields defined by a constant are not saved, and their saved secrets are left alone.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Accepts `remove_secrets` and a switch per channel, instead of a single `channel`, and skips fields defined by a constant.
	 *
	 * @param mixed $input Submitted settings.
	 * @return array Sanitized settings.
	 */
	public function sanitize( $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$channels = $this->registry->get_all();
		$clean    = array( 'channels' => array() );

		foreach ( $channels as $id => $channel ) {
			$raw = isset( $input['channels'][ $id ] ) && is_array( $input['channels'][ $id ] ) ? $input['channels'][ $id ] : array();

			$submitted = array();
			foreach ( array_keys( $channel->get_fields() ) as $key ) {
				$submitted[ $key ] = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? $raw[ $key ] : '';
			}

			$values = $channel->sanitize_settings( $submitted );

			$clean['channels'][ $id ] = array( 'enabled' => empty( $raw['enabled'] ) ? '0' : '1' );

			foreach ( $channel->get_fields() as $key => $field ) {
				if ( $this->is_locked( $field ) ) {
					continue;
				}

				$value = isset( $values[ $key ] ) && is_string( $values[ $key ] ) ? $values[ $key ] : '';

				if ( 'password' === ( $field['type'] ?? '' ) ) {
					if ( '' !== $value ) {
						$this->credentials->set( self::get_secret_key( $id, $key ), $value );
					} elseif ( ! empty( $raw['remove_secrets'][ $key ] ) ) {
						$this->credentials->delete( self::get_secret_key( $id, $key ) );
					}
					continue;
				}

				$clean['channels'][ $id ][ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Saves the settings of one channel and leaves the rest of the saved settings untouched.
	 *
	 * Only the entry of this channel is written. The other channels, and the single `channel`
	 * option of sites that saved settings before every channel had its own switch, are kept as
	 * they are. Fields left out keep their saved value, and an empty secret keeps the saved one.
	 *
	 * @since 1.4.0
	 *
	 * @param string    $id             Channel ID.
	 * @param string[]  $values         Values keyed by field key, secrets included.
	 * @param bool|null $enabled        Optional. Whether to switch the channel on or off. Default null, which keeps the switch.
	 * @param string[]  $remove_secrets Optional. Keys of the secrets to delete. Default empty.
	 */
	public function update_channel( string $id, array $values, ?bool $enabled = null, array $remove_secrets = array() ) {
		$channel = $this->registry->get( $id );

		if ( null === $channel ) {
			return;
		}

		$options = $this->get_saved_options();
		$saved   = isset( $options['channels'][ $id ] ) && is_array( $options['channels'][ $id ] ) ? $options['channels'][ $id ] : array();
		$raw     = array( 'enabled' => $this->is_channel_enabled( $id ) ? '1' : '' );

		foreach ( $channel->get_fields() as $key => $field ) {
			if ( 'password' !== ( $field['type'] ?? '' ) && isset( $saved[ $key ] ) && is_scalar( $saved[ $key ] ) ) {
				$raw[ $key ] = (string) $saved[ $key ];
			}
		}

		$raw = array_merge( $raw, $values );

		if ( null !== $enabled ) {
			$raw['enabled'] = $enabled ? '1' : '';
		}

		$raw['remove_secrets'] = array_fill_keys( $remove_secrets, '1' );

		// Only this channel is submitted, so only its secrets can change. The other channels of the result are dropped.
		$clean = $this->sanitize( array( 'channels' => array( $id => $raw ) ) );

		if ( ! isset( $options['channels'] ) || ! is_array( $options['channels'] ) ) {
			$options['channels'] = array();
		}

		$options['channels'][ $id ] = $clean['channels'][ $id ];

		update_option( self::OPTION, $options );
	}

	/**
	 * Returns where the value of a channel field comes from.
	 *
	 * @since 1.4.0
	 *
	 * @param Alert_Channel $channel Channel.
	 * @param string        $key     Field key.
	 * @return string `constant`, `database`, `default`, or an empty string for an unknown field.
	 */
	public function get_source( Alert_Channel $channel, string $key ): string {
		$fields = $channel->get_fields();

		if ( ! isset( $fields[ $key ] ) ) {
			return '';
		}

		if ( $this->is_locked( $fields[ $key ] ) ) {
			return 'constant';
		}

		if ( 'password' === ( $fields[ $key ]['type'] ?? '' ) ) {
			return '' !== $this->credentials->get( self::get_secret_key( $channel->get_id(), $key ) ) ? 'database' : 'default';
		}

		$options = $this->get_saved_options();

		return isset( $options['channels'][ $channel->get_id() ] ) && is_array( $options['channels'][ $channel->get_id() ] ) && array_key_exists( $key, $options['channels'][ $channel->get_id() ] ) ? 'database' : 'default';
	}

	/**
	 * Returns the credentials key of a channel secret.
	 *
	 * @since 1.2.0
	 *
	 * @param string $channel_id Channel ID.
	 * @param string $field_key  Field key.
	 * @return string Credentials key.
	 */
	public static function get_secret_key( string $channel_id, string $field_key ): string {
		return 'alert_' . $channel_id . '_' . $field_key;
	}

	/**
	 * Returns the saved alert settings.
	 *
	 * @since 1.2.0
	 *
	 * @return array Saved settings.
	 */
	private function get_saved_options(): array {
		$options = get_option( self::OPTION, array() );

		return is_array( $options ) ? $options : array();
	}
}
