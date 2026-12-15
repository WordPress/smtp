<?php
/**
 * Class WordPress\SMTP\Delivery_Tracker
 *
 * @package smtp
 */

namespace WordPress\SMTP;

/**
 * Finds out whether the email being sent goes through this plugin or through someone else.
 *
 * Other mailer plugins can replace `wp_mail()`, short-circuit it with `pre_wp_mail`, or change
 * PHPMailer after this plugin configured it. In all those cases the email log must not credit
 * the active provider, and the admin screens must say that the settings are not in use.
 *
 * @since 1.2.0
 */
class Delivery_Tracker {

	/**
	 * Log provider value for emails sent by the default WordPress mailer.
	 *
	 * @since 1.2.0
	 */
	const PROVIDER_DEFAULT = 'default';

	/**
	 * Log provider value for emails that were delivered by another plugin.
	 *
	 * @since 1.2.0
	 */
	const PROVIDER_OTHER = 'other';

	/**
	 * PHPMailer properties that must keep the values set by the provider.
	 *
	 * @since 1.2.0
	 */
	const TRACKED_PROPERTIES = array( 'Mailer', 'Host', 'Port', 'SMTPSecure', 'SMTPAuth', 'Username' );

	/**
	 * Mailers PHPMailer uses when nobody configures it.
	 *
	 * @since 1.2.0
	 */
	const DEFAULT_MAILERS = array( 'mail', 'sendmail', 'qmail' );

	/**
	 * Settings.
	 *
	 * @since 1.2.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * PHPMailer state right after the provider configured it, or null when it did not.
	 *
	 * @since 1.2.0
	 * @var array|null
	 */
	private $snapshot = null;

	/**
	 * Delivery of the current email, once `phpmailer_init` finished: `handled`, `default` or `other`.
	 *
	 * @since 1.2.0
	 * @var string|null
	 */
	private $state = null;

	/**
	 * Settings of the connection the current email is sent through, or null for the default connection.
	 *
	 * @since 1.3.0
	 * @var Settings|null
	 */
	private $connection_settings = null;

	/**
	 * PHPMailer instance of the current email, until it finished. Its message ID is only known once it was built.
	 *
	 * @since 1.4.0
	 * @var \PHPMailer\PHPMailer\PHPMailer|null
	 */
	private $phpmailer = null;

	/**
	 * Message ID PHPMailer had when `phpmailer_init` ran. WordPress sends every email with the same
	 * PHPMailer, so an email that is never built still reports the ID of the previous one.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	private $previous_message_id = '';

	/**
	 * Time `phpmailer_init` finished for the current email, in seconds, or null when it did not run.
	 *
	 * @since 1.4.0
	 * @var float|null
	 */
	private $started_at = null;

	/**
	 * Details of the current email that the log stores, see get_mail_details().
	 *
	 * @since 1.4.0
	 * @var array
	 */
	private $mail_details = array();

	/**
	 * State of the emails being finished, innermost last, while their `wp_mail_succeeded` or
	 * `wp_mail_failed` listeners run.
	 *
	 * @since 1.3.0
	 * @var array[]
	 */
	private $finishing = array();

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Settings $settings Settings of the default connection.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Sets the connection the current email is sent through.
	 *
	 * It runs when an email starts, so it also forgets what the tracker knew about the previous email.
	 *
	 * @since 1.3.0
	 *
	 * @param string   $id       Connection ID.
	 * @param Settings $settings Settings of the connection.
	 */
	public function set_connection( string $id, Settings $settings ) {
		// A listener that threw skips reset(), so the state of its email, or a stale one restored from
		// the stack, must not be read for this one. The state of an outer email is safe in the stack.
		$this->snapshot            = null;
		$this->state               = null;
		$this->phpmailer           = null;
		$this->previous_message_id = '';
		$this->started_at          = null;
		$this->mail_details        = array();
		$this->connection_settings = Connections::DEFAULT_ID === $id ? null : $settings;
	}

	/**
	 * Returns the ID of the connection the current email is sent through.
	 *
	 * @since 1.3.0
	 *
	 * @return string Connection ID, `default` for the default connection.
	 */
	public function get_connection_id(): string {
		return $this->get_settings()->get_connection_id();
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		add_action( 'phpmailer_init', array( $this, 'inspect' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( $this, 'keep' ), PHP_INT_MIN );
		add_action( 'wp_mail_failed', array( $this, 'keep' ), PHP_INT_MIN );
		add_action( 'wp_mail_succeeded', array( $this, 'reset' ), PHP_INT_MAX );
		add_action( 'wp_mail_failed', array( $this, 'reset' ), PHP_INT_MAX );
	}

	/**
	 * Remembers how the provider configured PHPMailer.
	 *
	 * @since 1.2.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer|null $phpmailer PHPMailer instance. Null when another plugin sends the
	 *                                                       email: the snapshot is empty and never matches the real instance.
	 */
	public function remember( $phpmailer ) {
		$this->snapshot = $this->take_snapshot( $phpmailer );
	}

	/**
	 * Checks, once every `phpmailer_init` callback ran, who is going to deliver the email.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Also keeps the addresses and content type of the email, and starts timing it.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 */
	public function inspect( $phpmailer ) {
		$this->capture_mail_details( $phpmailer );

		if ( null !== $this->snapshot ) {
			$this->state = $this->snapshot === $this->take_snapshot( $phpmailer ) ? 'handled' : self::PROVIDER_OTHER;
			return;
		}

		$mailer      = is_object( $phpmailer ) && isset( $phpmailer->Mailer ) ? (string) $phpmailer->Mailer : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->state = in_array( $mailer, self::DEFAULT_MAILERS, true ) ? self::PROVIDER_DEFAULT : self::PROVIDER_OTHER;
	}

	/**
	 * Keeps the state of the email being finished, before its listeners run.
	 *
	 * A listener can send another email, which replaces the state. It is restored once that email
	 * finished, so the current one is still logged with the provider and connection that delivered it.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Also keeps the details of the email, with its message ID and how long it took.
	 */
	public function keep() {
		$this->finish_mail_details();

		$this->finishing[] = array( $this->snapshot, $this->state, $this->connection_settings, $this->mail_details );
	}

	/**
	 * Forgets the current email, once it was logged.
	 *
	 * When the email was sent by a listener of another email, the state of that one comes back.
	 *
	 * @since 1.2.0
	 */
	public function reset() {
		array_pop( $this->finishing );
		$outer = end( $this->finishing );

		list( $this->snapshot, $this->state, $this->connection_settings, $this->mail_details ) = false === $outer ? array( null, null, null, array() ) : $outer;
	}

	/**
	 * Returns the details of the current email that the log stores.
	 *
	 * The details come from the PHPMailer instance, because `wp_mail_succeeded` and `wp_mail_failed` do not
	 * pass the Cc, Bcc, Reply-To and From addresses. They only exist when PHPMailer was set up, so they are
	 * missing for an email that failed before that or that another plugin sent without it.
	 *
	 * @since 1.4.0
	 *
	 * @return array Keys `cc`, `bcc`, `reply_to` and `from_address` (addresses as `Name <email>`, comma separated),
	 *               `content_type`, `message_id` and `duration_ms` (milliseconds). Only the details that are known.
	 */
	public function get_mail_details(): array {
		return $this->mail_details;
	}

	/**
	 * Returns the provider to log for the current email.
	 *
	 * @since 1.2.0
	 *
	 * @return string Slug of the active provider, `default` for the WordPress mailer or `other` for another plugin.
	 */
	public function get_provider(): string {
		$configured = $this->get_settings()->is_configured();

		if ( 'handled' === $this->state ) {
			// A replaced wp_mail(), like the one in FluentSMTP, can change PHPMailer after phpmailer_init.
			return '' === $this->get_wp_mail_owner() ? $this->get_settings()->get_provider_slug() : self::PROVIDER_OTHER;
		}

		if ( null !== $this->state ) {
			// Another plugin may also send through its own copy of wp_mail() and the default mailer.
			return self::PROVIDER_DEFAULT === $this->state && '' === $this->get_wp_mail_owner() ? self::PROVIDER_DEFAULT : self::PROVIDER_OTHER;
		}

		// PHPMailer was never set up: either the email failed before that, or someone else sent it.
		if ( '' !== $this->get_wp_mail_owner() || has_filter( 'pre_wp_mail' ) ) {
			return self::PROVIDER_OTHER;
		}

		return $configured ? $this->get_settings()->get_provider_slug() : self::PROVIDER_DEFAULT;
	}

	/**
	 * Returns the name of the plugin that replaced `wp_mail()`, if any.
	 *
	 * @since 1.2.0
	 *
	 * @return string Plugin name, a generic label when it can not be identified, or an empty string.
	 */
	public function get_wp_mail_owner(): string {
		return $this->get_function_owner( 'wp_mail' );
	}

	/**
	 * Keeps the addresses and the content type of the email, and starts timing it.
	 *
	 * @since 1.4.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 */
	private function capture_mail_details( $phpmailer ) {
		$this->mail_details = array();

		if ( ! $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			return;
		}

		$this->phpmailer           = $phpmailer;
		$this->previous_message_id = (string) $phpmailer->getLastMessageID();
		$this->started_at          = microtime( true );

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$details = $this->get_address_details( $phpmailer ) + array(
			'from_address' => $this->format_addresses( array( array( $phpmailer->From, $phpmailer->FromName ) ) ),
			'content_type' => (string) $phpmailer->ContentType,
		);
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$this->mail_details = $this->remove_empty( $details );
	}

	/**
	 * Returns the Cc, Bcc and Reply-To addresses PHPMailer has now.
	 *
	 * @since 1.4.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @return string[] Keys `cc`, `bcc` and `reply_to`, empty strings for an empty list.
	 */
	private function get_address_details( $phpmailer ): array {
		return array(
			'cc'       => $this->format_addresses( $phpmailer->getCcAddresses() ),
			'bcc'      => $this->format_addresses( $phpmailer->getBccAddresses() ),
			'reply_to' => $this->format_addresses( array_values( $phpmailer->getReplyToAddresses() ) ),
		);
	}

	/**
	 * Removes the empty strings from a list of details.
	 *
	 * @since 1.4.0
	 *
	 * @param array $details Details.
	 * @return array The details that have a value.
	 */
	private function remove_empty( array $details ): array {
		return array_filter(
			$details,
			static function ( $value ) {
				return '' !== $value;
			}
		);
	}

	/**
	 * Adds the message ID and the send time to the details, once the email finished.
	 *
	 * @since 1.4.0
	 */
	private function finish_mail_details() {
		if ( null !== $this->started_at ) {
			$this->mail_details['duration_ms'] = (int) round( ( microtime( true ) - $this->started_at ) * 1000 );
		}

		if ( $this->phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			// PHPMailer queues some addresses (internationalized domains) until it builds the email.
			// An email that failed before that keeps the addresses read in inspect().
			$this->mail_details = $this->remove_empty( $this->get_address_details( $this->phpmailer ) ) + $this->mail_details;

			// The ID is set while PHPMailer builds the email. An email that was never built still has the
			// ID of the previous one, so only a new ID counts.
			$message_id = (string) $this->phpmailer->getLastMessageID();
			if ( '' !== $message_id && $message_id !== $this->previous_message_id ) {
				$this->mail_details['message_id'] = $message_id;
			}
		}

		$this->phpmailer           = null;
		$this->previous_message_id = '';
		$this->started_at          = null;
	}

	/**
	 * Formats the addresses of a PHPMailer list the way the log stores recipients.
	 *
	 * @since 1.4.0
	 *
	 * @param array[] $addresses Addresses, each one `array( email, name )`.
	 * @return string `Name <email>` or `email`, comma separated. Empty without addresses.
	 */
	private function format_addresses( array $addresses ): string {
		$formatted = array();

		foreach ( $addresses as $address ) {
			$email = isset( $address[0] ) ? (string) $address[0] : '';
			$name  = isset( $address[1] ) ? (string) $address[1] : '';

			if ( '' !== $email ) {
				$formatted[] = '' === $name ? $email : $name . ' <' . $email . '>';
			}
		}

		return implode( ', ', $formatted );
	}

	/**
	 * Returns the settings of the connection the current email is sent through.
	 *
	 * @since 1.3.0
	 *
	 * @return Settings Settings.
	 */
	private function get_settings(): Settings {
		return $this->connection_settings ?? $this->settings;
	}

	/**
	 * Returns the name of the plugin that defines a pluggable function instead of WordPress.
	 *
	 * @since 1.2.0
	 *
	 * @param string $function_name Function name.
	 * @return string Plugin name, a generic label when it can not be identified, or an empty string
	 *                when WordPress defines the function or it does not exist.
	 */
	public function get_function_owner( string $function_name ): string {
		if ( ! function_exists( $function_name ) ) {
			return '';
		}

		$file = ( new \ReflectionFunction( $function_name ) )->getFileName();

		if ( ! is_string( $file ) || wp_normalize_path( ABSPATH . WPINC . '/pluggable.php' ) === wp_normalize_path( $file ) ) {
			return '';
		}

		return $this->get_plugin_name( wp_normalize_path( $file ) );
	}

	/**
	 * Returns the name of the plugin a file belongs to.
	 *
	 * @since 1.2.0
	 *
	 * @param string $file Normalized file path.
	 * @return string Plugin name, or a generic label.
	 */
	private function get_plugin_name( string $file ): string {
		$fallback    = __( 'Another plugin', 'smtp' );
		$plugins_dir = trailingslashit( wp_normalize_path( dirname( plugin_dir_path( WP_SMTP_MAIN_FILE ) ) ) );

		if ( 0 !== strpos( $file, $plugins_dir ) ) {
			return $fallback;
		}

		$folder = strtok( substr( $file, strlen( $plugins_dir ) ), '/' );

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( get_plugins() as $basename => $plugin ) {
			if ( 0 === strpos( $basename, $folder . '/' ) && ! empty( $plugin['Name'] ) ) {
				return $plugin['Name'];
			}
		}

		return $fallback;
	}

	/**
	 * Returns the PHPMailer properties a provider sets.
	 *
	 * @since 1.2.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @return array Class name and property values.
	 */
	private function take_snapshot( $phpmailer ): array {
		$snapshot = array( 'class' => is_object( $phpmailer ) ? get_class( $phpmailer ) : '' );

		foreach ( self::TRACKED_PROPERTIES as $property ) {
			$snapshot[ $property ] = is_object( $phpmailer ) && isset( $phpmailer->$property ) ? $phpmailer->$property : null;
		}

		return $snapshot;
	}
}
