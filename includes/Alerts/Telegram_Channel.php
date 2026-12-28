<?php
/**
 * Class WordPress\SMTP\Alerts\Telegram_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Sends alerts to a Telegram chat through a bot of the Telegram Bot API.
 *
 * @since 1.3.0
 */
class Telegram_Channel extends Http_Channel implements Recovery_Channel {

	/**
	 * Highest length of the error, short enough to keep the whole message under the 4096 characters of Telegram.
	 *
	 * @since 1.3.0
	 */
	const ERROR_TEXT_LENGTH = 1000;

	/**
	 * Highest length of the site name and of every other value.
	 *
	 * @since 1.3.0
	 */
	const VALUE_LENGTH = 400;

	/**
	 * Accepted format of each field. The token is part of the request URL, so it has no other characters.
	 *
	 * @since 1.3.0
	 */
	const PATTERNS = array(
		'bot_token' => '/^[0-9]+:[A-Za-z0-9_-]+$/D',
		// A numeric chat ID, negative for groups and channels, or a public @name.
		'chat_id'   => '/^(-?[0-9]+|@[A-Za-z][A-Za-z0-9_]{3,31})$/D',
	);

	/**
	 * Returns the channel ID.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel ID.
	 */
	public function get_id(): string {
		return 'telegram';
	}

	/**
	 * Returns the channel name.
	 *
	 * @since 1.3.0
	 *
	 * @return string Channel name.
	 */
	public function get_label(): string {
		return __( 'Telegram', 'smtp' );
	}

	/**
	 * Returns the settings fields.
	 *
	 * The bot token can be defined with `SMTP_TELEGRAM_BOT_TOKEN`.
	 *
	 * @since 1.3.0
	 *
	 * @return array[] Fields keyed by field key.
	 */
	public function get_fields(): array {
		return array(
			'bot_token' => array(
				'label'       => __( 'Bot token', 'smtp' ),
				'type'        => 'password',
				'description' => __( 'The token that @BotFather gave for your bot. It is stored as a secret.', 'smtp' ),
				'constant'    => 'SMTP_TELEGRAM_BOT_TOKEN',
			),
			'chat_id'   => array(
				'label'       => __( 'Chat ID', 'smtp' ),
				'type'        => 'text',
				'description' => __( 'The ID of a user, group or channel, or the @name of a public group or channel. Start the bot or add it to the chat first.', 'smtp' ),
			),
		);
	}

	/**
	 * Sanitizes the submitted values.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $input Submitted values keyed by field key.
	 * @return string[] Sanitized values keyed by field key.
	 */
	public function sanitize_settings( array $input ): array {
		$errors = array(
			'bot_token' => __( 'The Telegram bot token must be a number, a colon and the secret part, as given by @BotFather. The previously saved token was kept.', 'smtp' ),
			'chat_id'   => __( 'The Telegram chat ID must be a number, or the name of a public group or channel starting with @. The field was left empty.', 'smtp' ),
		);
		$clean  = array();

		foreach ( self::PATTERNS as $key => $pattern ) {
			$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? trim( $input[ $key ] ) : '';

			if ( '' !== $value && ! preg_match( $pattern, $value ) ) {
				add_settings_error( Alert_Settings::OPTION, 'smtp_telegram_' . $key, $errors[ $key ] );
				$value = '';
			}

			$clean[ $key ] = $value;
		}

		return $clean;
	}

	/**
	 * Whether a bot token and a chat ID are set.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $values Saved values keyed by field key.
	 * @return bool True when alerts can be sent.
	 */
	public function is_configured( array $values ): bool {
		foreach ( self::PATTERNS as $key => $pattern ) {
			if ( ! preg_match( $pattern, (string) ( $values[ $key ] ?? '' ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Sends the alert to the chat.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert    $alert  Alert to deliver.
	 * @param string[] $values Saved values keyed by field key.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send( Alert $alert, array $values ) {
		if ( ! $this->is_configured( $values ) ) {
			return new \WP_Error( 'smtp_telegram_not_configured', __( 'The Telegram bot token or chat ID is missing or invalid.', 'smtp' ) );
		}

		return $this->post_json(
			'https://api.telegram.org/bot' . $values['bot_token'] . '/sendMessage',
			array(
				'chat_id'              => $values['chat_id'],
				'text'                 => $this->build_message( $alert ),
				'parse_mode'           => 'HTML',
				'link_preview_options' => array( 'is_disabled' => true ),
			)
		);
	}

	/**
	 * Builds the message, in the HTML style of Telegram.
	 *
	 * Values are cut before they are escaped, so no tag or entity is ever cut in half.
	 *
	 * @since 1.3.0
	 *
	 * @param Alert $alert Alert to describe.
	 * @return string Message text.
	 */
	public function build_message( Alert $alert ): string {
		$message = new Alert_Message( $alert );
		$link    = self::link( $message->get_site_url(), Alert_Message::truncate( $message->get_site_name(), self::VALUE_LENGTH ) );
		$title   = sprintf( self::escape( $message->get_title() ), $link );

		if ( in_array( $alert->get_type(), array( Alert::TYPE_TEST, Alert::TYPE_RECOVERY ), true ) ) {
			return '✅ ' . $title . ' ' . self::escape( $message->get_summary() );
		}

		$lines = array( '⚠️ <b>' . $title . '</b>' );

		foreach ( $message->get_fields() as $index => $field ) {
			// The error comes first and gets the most room.
			$value   = Alert_Message::truncate( $field['value'], 0 === $index ? self::ERROR_TEXT_LENGTH : self::VALUE_LENGTH );
			$lines[] = '<b>' . self::escape( $field['label'] ) . ':</b> ' . self::escape( $value );
		}

		if ( '' !== $message->get_failures_text() ) {
			$lines[] = self::escape( $message->get_failures_text() );
		}

		$lines[] = self::link( $message->get_log_url(), $message->get_log_label() );

		return implode( "\n", $lines );
	}

	/**
	 * Builds a link.
	 *
	 * @since 1.3.0
	 *
	 * @param string $url  URL.
	 * @param string $text Link text, not escaped.
	 * @return string HTML link.
	 */
	private static function link( string $url, string $text ): string {
		return '<a href="' . self::escape( esc_url_raw( $url ) ) . '">' . self::escape( $text ) . '</a>';
	}

	/**
	 * Escapes a text for the HTML style of Telegram, which knows only a few named entities.
	 *
	 * `esc_html()` is not used: it keeps entities such as `&nbsp;`, which Telegram does not know.
	 *
	 * @since 1.3.0
	 *
	 * @param string $text Plain text.
	 * @return string Escaped text.
	 */
	private static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
