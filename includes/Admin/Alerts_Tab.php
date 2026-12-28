<?php
/**
 * Class WordPress\SMTP\Admin\Alerts_Tab
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Alerts\Alert_Channel;
use WordPress\SMTP\Alerts\Alert_Dispatcher;
use WordPress\SMTP\Alerts\Alert_Settings;

/**
 * Registers, renders and handles the Alerts tab of the Tools > SMTP screen.
 *
 * @since 1.2.0
 */
class Alerts_Tab {

	/**
	 * Settings group of the alert settings.
	 *
	 * @since 1.2.0
	 */
	const OPTION_GROUP = 'smtp_alerts';

	/**
	 * Action and nonce name of the test alert.
	 *
	 * @since 1.2.0
	 */
	const TEST_ACTION = 'smtp_send_test_alert';

	/**
	 * Alert settings.
	 *
	 * @since 1.2.0
	 * @var Alert_Settings
	 */
	private $settings;

	/**
	 * Alert dispatcher.
	 *
	 * @since 1.2.0
	 * @var Alert_Dispatcher
	 */
	private $dispatcher;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert_Settings   $settings   Alert settings.
	 * @param Alert_Dispatcher $dispatcher Alert dispatcher.
	 */
	public function __construct( Alert_Settings $settings, Alert_Dispatcher $dispatcher ) {
		$this->settings   = $settings;
		$this->dispatcher = $dispatcher;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'handle_test' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_script' ) );
	}

	/**
	 * Adds the script that shows the fields of the channels that are switched on only.
	 *
	 * @since 1.2.0
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue_script( $hook_suffix ) {
		if ( 'tools_page_' . Admin_Page::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script( 'smtp-alerts', plugins_url( 'assets/js/alerts.js', WP_SMTP_MAIN_FILE ), array(), WP_SMTP_VERSION, true );
	}

	/**
	 * Registers the alert settings.
	 *
	 * @since 1.2.0
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			Alert_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->settings, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Returns the last test alert result of a user and forgets it.
	 *
	 * @since 1.2.0
	 *
	 * @param int $user_id User ID.
	 * @return array|null Result with `success`, `channel` and `error`, or null when there is none.
	 */
	public static function pull_result( int $user_id ): ?array {
		$key    = self::TEST_ACTION . '_' . $user_id;
		$result = get_transient( $key );

		if ( ! is_array( $result ) ) {
			return null;
		}

		delete_transient( $key );

		return $result;
	}

	/**
	 * Handles the test alert request.
	 *
	 * @since 1.2.0
	 */
	public function handle_test() {
		check_admin_referer( self::TEST_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'smtp' ), '', array( 'response' => 403 ) );
		}

		// The nonce was verified above.
		$id      = isset( $_POST['channel'] ) ? sanitize_key( wp_unslash( $_POST['channel'] ) ) : '';
		$channel = $this->settings->get_registry()->get( $id );

		if ( ! $channel ) {
			$result = array(
				'success' => false,
				'channel' => $id,
				'error'   => __( 'Unknown alert channel.', 'smtp' ),
			);
		} else {
			$sent   = $this->dispatcher->send_test( $channel );
			$result = array(
				'success' => true === $sent,
				'channel' => $channel->get_label(),
				'error'   => is_wp_error( $sent ) ? $sent->get_error_message() : '',
			);
		}

		set_transient( self::TEST_ACTION . '_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( Admin_Page::get_url( 'alerts' ) );
		exit;
	}

	/**
	 * Renders the Alerts tab.
	 *
	 * @since 1.2.0
	 */
	public function render() {
		$result   = self::pull_result( get_current_user_id() );
		$channels = $this->settings->get_registry()->get_all();

		if ( $result ) {
			?>
			<div class="notice <?php echo $result['success'] ? 'notice-success' : 'notice-error'; ?> inline">
				<p>
					<?php
					if ( $result['success'] ) {
						/* translators: %s: channel name */
						echo esc_html( sprintf( __( 'Test alert sent to %s.', 'smtp' ), $result['channel'] ) );
					} else {
						/* translators: %s: error message */
						echo esc_html( sprintf( __( 'The test alert could not be sent: %s', 'smtp' ), $result['error'] ) );
					}
					?>
				</p>
			</div>
			<?php
		}

		foreach ( $channels as $id => $channel ) {
			if ( $this->settings->is_channel_enabled( $id ) ) {
				$this->render_status( $channel );
			}
		}
		?>
		<p>
			<?php esc_html_e( 'Get notified outside of email when an email fails to send, so a broken mailer does not go unnoticed.', 'smtp' ); ?>
		</p>
		<form action="options.php" method="post">
			<?php settings_fields( self::OPTION_GROUP ); ?>
			<input type="hidden" name="_wp_http_referer" value="<?php echo esc_url( Admin_Page::get_url( 'alerts' ) ); ?>" />
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Alert channels', 'smtp' ); ?></th>
						<td>
							<p class="description">
								<?php esc_html_e( 'Switch on every channel that should receive failure alerts. To avoid flooding a channel, at most one alert is sent to it every 15 minutes. Failures in between are counted in the next alert.', 'smtp' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Recovery alerts', 'smtp' ); ?></th>
						<td>
							<label for="smtp-alert-recovery">
								<input type="checkbox" id="smtp-alert-recovery" name="<?php echo esc_attr( Alert_Settings::OPTION . '[recovery]' ); ?>" value="1" aria-describedby="smtp-alert-recovery-description" <?php checked( $this->settings->is_recovery_enabled() ); ?> />
								<?php esc_html_e( 'Tell the channels when sending works again', 'smtp' ); ?>
							</label>
							<p class="description" id="smtp-alert-recovery-description">
								<?php esc_html_e( 'After an alert about a connection or login error, the first email sent through the same connection sends one more alert. WhatsApp does not support this.', 'smtp' ); ?>
							</p>
						</td>
					</tr>
				</tbody>
				<?php
				foreach ( $channels as $id => $channel ) {
					$this->render_channel_fields( $channel, $this->settings->is_channel_enabled( $id ) );
				}
				?>
			</table>
			<?php submit_button(); ?>
		</form>
		<form id="<?php echo esc_attr( self::TEST_ACTION ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_ACTION ); ?>" />
			<?php wp_nonce_field( self::TEST_ACTION ); ?>
		</form>
		<?php
	}

	/**
	 * Renders the notices about a channel that is switched on: missing settings and last delivery error.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert_Channel $channel Channel.
	 */
	private function render_status( Alert_Channel $channel ) {
		$state = $this->dispatcher->get_state( $channel->get_id() );

		if ( ! $channel->is_configured( $this->settings->get_channel_values( $channel ) ) ) {
			?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					/* translators: %s: channel name */
					echo esc_html( sprintf( __( '%s is switched on but not fully configured, so no alerts will be sent.', 'smtp' ), $channel->get_label() ) );
					?>
				</p>
			</div>
			<?php
		}

		if ( '' !== $state['last_error'] ) {
			?>
			<div class="notice notice-error inline">
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: channel name, 2: date and time, 3: error message */
							__( 'The last alert to %1$s could not be delivered on %2$s: %3$s', 'smtp' ),
							$channel->get_label(),
							wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['last_error_time'] ),
							$state['last_error']
						)
					);
					?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Renders the switch and the settings rows of a channel, the rows are hidden unless it is switched on.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Adds a switch and a test button when the channel is configured.
	 *
	 * @param Alert_Channel $channel Channel.
	 * @param bool          $enabled Whether the channel is switched on.
	 */
	private function render_channel_fields( Alert_Channel $channel, bool $enabled ) {
		$id     = $channel->get_id();
		$name   = Alert_Settings::OPTION . '[channels][' . $id . ']';
		$values = $this->settings->get_channel_values( $channel );
		?>
		<tbody>
			<tr>
				<th scope="row"><?php echo esc_html( $channel->get_label() ); ?></th>
				<td>
					<label for="smtp-alert-<?php echo esc_attr( $id ); ?>-enabled">
						<input type="checkbox" id="smtp-alert-<?php echo esc_attr( $id ); ?>-enabled" data-smtp-alert-switch="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name . '[enabled]' ); ?>" value="1" <?php checked( $enabled ); ?> />
						<?php
						/* translators: %s: channel name */
						echo esc_html( sprintf( __( 'Send failure alerts via %s', 'smtp' ), $channel->get_label() ) );
						?>
					</label>
				</td>
			</tr>
		</tbody>
		<tbody data-smtp-alert-channel="<?php echo esc_attr( $id ); ?>" <?php echo $enabled ? '' : 'hidden'; ?>>
			<?php
			foreach ( $channel->get_fields() as $key => $field ) {
				$field_id    = 'smtp-alert-' . $id . '-' . $key;
				$type        = in_array( $field['type'] ?? '', array( 'url', 'password' ), true ) ? $field['type'] : 'text';
				$value       = $values[ $key ] ?? '';
				$description = (string) ( $field['description'] ?? '' );
				$locked      = $this->settings->is_locked( $field );
				if ( 'password' === $type && '' !== $value && ! $locked ) {
					$description = trim( $description . ' ' . __( 'A value is already saved. Leave the field empty to keep it, or check the box above to remove it.', 'smtp' ) );
				}
				$description_id = $field_id . '-description';
				$describedby    = $locked || '' !== $description ? ' aria-describedby="' . esc_attr( $description_id ) . '"' : '';
				?>
				<tr>
					<th scope="row"><label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( (string) ( $field['label'] ?? $key ) ); ?></label></th>
					<td>
						<?php if ( 'password' === $type ) : ?>
							<?php // The saved secret is never printed back into the page. ?>
							<input
								type="password"
								class="regular-text"
								id="<?php echo esc_attr( $field_id ); ?>"
								name="<?php echo esc_attr( $name . '[' . $key . ']' ); ?>"
								value=""
								autocomplete="new-password"
								<?php echo $describedby; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?>
								<?php
								if ( '' !== $value && ! $locked ) {
									Field_Renderer::render_saved_secret_attributes();
								}
								?>
								<?php disabled( $locked ); ?>
							/>
							<?php if ( '' !== $value && ! $locked ) : ?>
								<p>
									<label for="<?php echo esc_attr( $field_id . '-remove' ); ?>">
										<input type="checkbox" id="<?php echo esc_attr( $field_id . '-remove' ); ?>" name="<?php echo esc_attr( $name . '[remove_secrets][' . $key . ']' ); ?>" value="1" />
										<?php esc_html_e( 'Remove', 'smtp' ); ?>
									</label>
								</p>
							<?php endif; ?>
						<?php else : ?>
							<input
								type="<?php echo esc_attr( $type ); ?>"
								class="regular-text"
								id="<?php echo esc_attr( $field_id ); ?>"
								name="<?php echo esc_attr( $name . '[' . $key . ']' ); ?>"
								value="<?php echo esc_attr( $value ); ?>"
								<?php echo $describedby; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?>
								<?php disabled( $locked ); ?>
							/>
						<?php endif; ?>
						<?php if ( $locked ) : ?>
							<?php Field_Renderer::render_constant_notice( $field, $description_id ); ?>
						<?php elseif ( '' !== $description ) : ?>
							<p class="description" id="<?php echo esc_attr( $description_id ); ?>"><?php echo esc_html( $description ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<?php
			}

			if ( $channel->is_configured( $values ) ) {
				?>
				<tr>
					<td></td>
					<td>
						<?php // Forms can not be nested, so the button belongs to the test form printed after the settings form. ?>
						<button type="submit" class="button button-secondary" form="<?php echo esc_attr( self::TEST_ACTION ); ?>" name="channel" value="<?php echo esc_attr( $id ); ?>">
							<?php
							/* translators: %s: channel name */
							echo esc_html( sprintf( __( 'Send test alert to %s', 'smtp' ), $channel->get_label() ) );
							?>
						</button>
						<p class="description"><?php esc_html_e( 'The test uses the saved settings.', 'smtp' ); ?></p>
					</td>
				</tr>
				<?php
			}
			?>
		</tbody>
		<?php
	}
}
