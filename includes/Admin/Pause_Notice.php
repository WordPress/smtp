<?php
/**
 * Class WordPress\SMTP\Admin\Pause_Notice
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Pause;

/**
 * Tells administrators on every admin screen that outgoing email is paused, so nobody leaves it on by mistake.
 *
 * It can not be dismissed: it goes away when sending is resumed.
 *
 * @since 1.4.0
 */
class Pause_Notice {

	/**
	 * Pause setting.
	 *
	 * @since 1.4.0
	 * @var Pause
	 */
	private $pause;

	/**
	 * Delivery tracker.
	 *
	 * @since 1.4.0
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Pause            $pause   Pause setting.
	 * @param Delivery_Tracker $tracker Delivery tracker.
	 */
	public function __construct( Pause $pause, Delivery_Tracker $tracker ) {
		$this->pause   = $pause;
		$this->tracker = $tracker;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.4.0
	 */
	public function add_hooks() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Renders the notice.
	 *
	 * @since 1.4.0
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) || ! $this->pause->is_paused() ) {
			return;
		}

		$owner = $this->tracker->get_wp_mail_owner();
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'SMTP: all outgoing email is paused.', 'smtp' ); ?></strong>
				<?php esc_html_e( 'Emails that WordPress and plugins send, such as password resets and order emails, are not delivered.', 'smtp' ); ?>
				<?php
				if ( $this->pause->is_locked() ) {
					echo wp_kses(
						sprintf(
							/* translators: %s: PHP constant name */
							__( 'Defined by the %s constant.', 'smtp' ),
							'<code>' . esc_html( Pause::CONSTANT ) . '</code>'
						),
						array( 'code' => array() )
					);
				} else {
					?>
					<a href="<?php echo esc_url( Admin_Page::get_url( 'settings' ) . '#smtp-pause-sending' ); ?>"><?php esc_html_e( 'Change this setting', 'smtp' ); ?></a>
					<?php
				}
				?>
			</p>
			<?php if ( '' !== $owner ) : ?>
				<p>
					<?php
					/* translators: %s: plugin name */
					echo esc_html( sprintf( __( '%s replaces the WordPress mailer, so its emails may still be sent. Deactivate it to be sure that no email leaves this site.', 'smtp' ), $owner ) );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
