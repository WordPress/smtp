<?php
/**
 * Class WordPress\SMTP\CLI\Alerts_Command
 *
 * @package smtp
 */

namespace WordPress\SMTP\CLI;

use WordPress\SMTP\Alerts\Alert_Channel;
use WordPress\SMTP\Alerts\Alert_Settings;

/**
 * Shows and changes the settings of the alert channels.
 *
 * @since 1.4.0
 */
class Alerts_Command {

	use Settings_Input;

	/**
	 * Value of a secret field that asks for it to be read from STDIN.
	 *
	 * @since 1.4.0
	 */
	const READ_FROM_STDIN = '-';

	/**
	 * Alert settings.
	 *
	 * @since 1.4.0
	 * @var Alert_Settings
	 */
	private $settings;

	/**
	 * Stream that secrets are read from.
	 *
	 * @since 1.4.0
	 * @var resource
	 */
	private $input;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Alert_Settings $settings Alert settings.
	 * @param resource|null  $input    Optional. Stream that secrets are read from. Default STDIN.
	 */
	public function __construct( Alert_Settings $settings, $input = null ) {
		$this->settings = $settings;
		$this->input    = $input ?? STDIN;
	}

	/**
	 * Shows each alert channel, whether it is switched on and configured, its settings and where each value comes from.
	 *
	 * Secrets are never shown, only whether they are set.
	 *
	 * ## OPTIONS
	 *
	 * [<channel>]
	 * : Only show this channel.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp smtp alerts status
	 *     wp smtp alerts status slack --format=json
	 *
	 * @since 1.4.0
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function status( $args, $assoc_args ) {
		$channels = isset( $args[0] ) ? array( $args[0] => $this->get_channel( $args[0] ) ) : $this->settings->get_registry()->get_all();
		$rows     = array();

		foreach ( $channels as $id => $channel ) {
			$values  = $this->settings->get_channel_values( $channel );
			$enabled = $this->settings->is_channel_enabled( $id );

			$rows[] = array(
				'channel' => $id,
				'field'   => 'enabled',
				'value'   => $enabled ? 'yes' : 'no',
				'source'  => '',
			);
			$rows[] = array(
				'channel' => $id,
				'field'   => 'configured',
				'value'   => $channel->is_configured( $values ) ? 'yes' : 'no',
				'source'  => '',
			);

			foreach ( $channel->get_fields() as $key => $field ) {
				$value = $values[ $key ] ?? '';

				if ( self::is_secret( $field ) ) {
					$value = '' !== $value ? 'set' : 'not set';
				}

				$rows[] = array(
					'channel' => $id,
					'field'   => $key,
					'value'   => $value,
					'source'  => $this->settings->get_source( $channel, $key ),
				);
			}
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'channel', 'field', 'value', 'source' ) );
	}

	/**
	 * Changes the settings of one alert channel and keeps the others.
	 *
	 * Nothing is saved when any of the values is not valid.
	 *
	 * Secrets, such as webhook URLs and tokens, cannot be passed as arguments, since those end up
	 * in the shell history. Use `-` as the value to read the secret from STDIN, or to get a hidden
	 * prompt in a terminal. Use `--remove-secret` to delete a saved secret.
	 *
	 * ## OPTIONS
	 *
	 * <channel>
	 * : Channel ID. See `wp smtp alerts status` for the channels and their fields.
	 *
	 * [<setting>...]
	 * : One or more settings of the channel, as `key=value`.
	 *
	 * [--enable]
	 * : Switch the channel on.
	 *
	 * [--disable]
	 * : Switch the channel off. Its settings are kept.
	 *
	 * [--remove-secret=<keys>]
	 * : Comma-separated keys of the saved secrets to delete.
	 *
	 * ## EXAMPLES
	 *
	 *     printf '%s' "$SLACK_WEBHOOK_URL" | wp smtp alerts set slack webhook_url=- --enable
	 *     wp smtp alerts set telegram chat_id=@my_alerts
	 *     printf '%s' "$TWILIO_SECRET" | wp smtp alerts set twilio account_sid="$TWILIO_ACCOUNT_SID" secret=- from=+15550100 to=+15550101
	 *     wp smtp alerts set webhook --disable --remove-secret=url
	 *
	 * @since 1.4.0
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function set( $args, $assoc_args = array() ) {
		$id      = (string) array_shift( $args );
		$channel = $this->get_channel( $id );
		$fields  = $channel->get_fields();
		$input   = $this->parse( $args );
		$remove  = $this->parse_removals( $assoc_args );
		$enabled = null;

		if ( ! empty( $assoc_args['enable'] ) && ! empty( $assoc_args['disable'] ) ) {
			\WP_CLI::error( __( 'Use either --enable or --disable.', 'smtp' ) );
		}

		if ( ! empty( $assoc_args['enable'] ) || ! empty( $assoc_args['disable'] ) ) {
			$enabled = ! empty( $assoc_args['enable'] );
		}

		if ( ! $input && ! $remove && null === $enabled ) {
			\WP_CLI::error( __( 'Nothing to change. Pass at least one key=value setting, --enable, --disable or --remove-secret=<key>.', 'smtp' ) );
		}

		$values = array();
		$secret = '';

		foreach ( $input as $key => $value ) {
			if ( ! isset( $fields[ $key ] ) ) {
				/* translators: 1: setting key, 2: channel ID, 3: comma-separated list of setting keys */
				\WP_CLI::error( sprintf( __( 'Unknown setting "%1$s" for the channel "%2$s". Available settings: %3$s.', 'smtp' ), $key, $id, implode( ', ', array_keys( $fields ) ) ) );
			}

			$this->assert_not_locked( $key, $fields[ $key ] );

			if ( self::is_secret( $fields[ $key ] ) ) {
				if ( self::READ_FROM_STDIN !== $value ) {
					/* translators: %s: setting key */
					\WP_CLI::error( sprintf( __( 'Secrets cannot be passed as arguments. Use exactly %s=- to enter it at a hidden prompt, or pipe it through STDIN.', 'smtp' ), $key ) );
				}

				if ( '' !== $secret ) {
					\WP_CLI::error( __( 'Only one secret can be read from STDIN at a time.', 'smtp' ) );
				}

				$secret = $key;
				continue;
			}

			$values[ $key ] = $value;
		}

		foreach ( $remove as $key ) {
			if ( ! isset( $fields[ $key ] ) || ! self::is_secret( $fields[ $key ] ) ) {
				$secrets = array_keys( array_filter( $fields, array( self::class, 'is_secret' ) ) );

				// The rejected key is not printed, since it could be a secret passed by mistake.
				/* translators: %s: comma-separated list of setting keys */
				\WP_CLI::error( sprintf( __( '--remove-secret only accepts the keys of secrets. Available keys: %s.', 'smtp' ), implode( ', ', $secrets ) ) );
			}

			$this->assert_not_locked( $key, $fields[ $key ] );

			if ( $key === $secret ) {
				/* translators: %s: setting key */
				\WP_CLI::error( sprintf( __( 'The setting "%s" cannot be set and removed at the same time.', 'smtp' ), $key ) );
			}
		}

		$this->validate( $channel, $values );

		// Read last, so nothing is asked when another argument is not valid.
		if ( '' !== $secret ) {
			$values[ $secret ] = $this->read_secret( $fields[ $secret ]['label'] ?? $secret );
			$this->validate( $channel, array( $secret => $values[ $secret ] ) );
		}

		$this->settings->update_channel( $id, $values, $enabled, $remove );

		if ( $this->settings->is_channel_enabled( $id ) && ! $channel->is_configured( $this->settings->get_channel_values( $channel ) ) ) {
			\WP_CLI::warning( __( 'The channel is switched on but still missing required settings, so no alerts are sent through it yet.', 'smtp' ) );
		}

		\WP_CLI::success( __( 'Alert settings saved.', 'smtp' ) );
	}

	/**
	 * Returns a channel, or fails with the list of channels.
	 *
	 * @since 1.4.0
	 *
	 * @param string $id Channel ID.
	 * @return Alert_Channel Channel.
	 */
	private function get_channel( string $id ): Alert_Channel {
		$channel = $this->settings->get_registry()->get( $id );

		if ( null === $channel ) {
			/* translators: 1: channel ID, 2: comma-separated list of channel IDs */
			\WP_CLI::error( sprintf( __( 'Unknown alert channel "%1$s". Available channels: %2$s.', 'smtp' ), $id, implode( ', ', array_keys( $this->settings->get_registry()->get_all() ) ) ) );
		}

		return $channel;
	}

	/**
	 * Fails when a setting is defined by a constant.
	 *
	 * @since 1.4.0
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Channel field.
	 */
	private function assert_not_locked( string $key, array $field ) {
		if ( $this->settings->is_locked( $field ) ) {
			/* translators: 1: setting key, 2: constant name */
			\WP_CLI::error( sprintf( __( 'The setting "%1$s" is defined by the constant %2$s.', 'smtp' ), $key, $field['constant'] ) );
		}
	}

	/**
	 * Fails when the channel rejects a value, since saving would replace it silently.
	 *
	 * Channels report invalid values with `add_settings_error()`, as the admin screen shows them.
	 * Each value is checked on its own, so the error names the setting.
	 *
	 * @since 1.4.0
	 *
	 * @param Alert_Channel $channel Channel.
	 * @param string[]      $values  Values keyed by field key.
	 */
	private function validate( Alert_Channel $channel, array $values ) {
		global $wp_settings_errors;

		// The settings errors API is only loaded in the admin.
		require_once ABSPATH . 'wp-admin/includes/template.php';

		foreach ( $values as $key => $value ) {
			$wp_settings_errors = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only the errors of this value are wanted.

			$channel->sanitize_settings( array( $key => $value ) );

			$messages = wp_list_pluck( get_settings_errors( Alert_Settings::OPTION ), 'message' );

			if ( array() !== $messages ) {
				/* translators: 1: setting key, 2: error messages */
				\WP_CLI::error( sprintf( __( 'Invalid value for "%1$s". Nothing was saved. %2$s', 'smtp' ), $key, implode( ' ', $messages ) ) );
			}
		}
	}

	/**
	 * Whether a channel field holds a secret.
	 *
	 * @since 1.4.0
	 *
	 * @param array $field Channel field.
	 * @return bool True for a `password` field.
	 */
	private static function is_secret( array $field ): bool {
		return 'password' === ( $field['type'] ?? '' );
	}
}
