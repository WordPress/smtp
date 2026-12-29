<?php
/**
 * Class WordPress\SMTP\Admin\DNS_Check_Form
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Connections;
use WordPress\SMTP\DNS_Check;

/**
 * The DNS check of the Test tab: its form, request handler and results.
 *
 * @since 1.4.0
 */
class DNS_Check_Form {

	/**
	 * Action and nonce name.
	 *
	 * @since 1.4.0
	 */
	const ACTION = 'smtp_check_dns';

	/**
	 * Connections.
	 *
	 * @since 1.4.0
	 * @var Connections
	 */
	private $connections;

	/**
	 * DNS check.
	 *
	 * @since 1.4.0
	 * @var DNS_Check
	 */
	private $dns_check;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Connections $connections Connections.
	 * @param DNS_Check   $dns_check   DNS check.
	 */
	public function __construct( Connections $connections, DNS_Check $dns_check ) {
		$this->connections = $connections;
		$this->dns_check   = $dns_check;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.4.0
	 */
	public function add_hooks() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handles the request, stores the results for the Test tab and redirects to it.
	 *
	 * @since 1.4.0
	 */
	public function handle() {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'smtp' ), '', array( 'response' => 403 ) );
		}

		// The nonce was verified above.
		$connection = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		$selector   = isset( $_POST['dkim_selector'] ) ? sanitize_text_field( wp_unslash( $_POST['dkim_selector'] ) ) : '';
		$connection = $this->connections->exists( $connection ) ? $connection : Connections::DEFAULT_ID;
		$settings   = $this->connections->get_settings( $connection );
		$from       = $settings ? DNS_Check::get_from_email( $settings ) : '';
		$results    = $this->dns_check->run( $from, $selector );

		set_transient(
			self::ACTION . '_' . get_current_user_id(),
			array(
				'connection' => $connection,
				'selector'   => $selector,
				'from'       => $from,
				'fallback'   => Connections::DEFAULT_ID !== $connection && $settings && ! $settings->is_configured(),
				'error'      => is_wp_error( $results ) ? $results->get_error_message() : '',
				'results'    => is_wp_error( $results ) ? array() : $results,
			),
			5 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( Admin_Page::get_url( 'test' ) . '#smtp-dns' );
		exit;
	}

	/**
	 * Renders the form, and the results of the last check once.
	 *
	 * @since 1.4.0
	 */
	public function render() {
		$key  = self::ACTION . '_' . get_current_user_id();
		$last = get_transient( $key );
		$last = is_array( $last ) ? $last : null;

		delete_transient( $key );
		?>
		<h2 id="smtp-dns"><?php esc_html_e( 'DNS records', 'smtp' ); ?></h2>
		<p><?php esc_html_e( 'Checks the SPF, DKIM and DMARC records of the domain in your From address. Receivers use them to decide whether to trust your email. This only looks up DNS records and changes nothing.', 'smtp' ); ?></p>
		<?php
		if ( $last ) {
			$this->render_results( $last );
		}
		?>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<?php wp_nonce_field( self::ACTION ); ?>
			<table class="form-table" role="presentation">
				<?php if ( $this->connections->has_extra() ) : ?>
					<tr>
						<th scope="row"><label for="smtp-dns-connection"><?php esc_html_e( 'Connection', 'smtp' ); ?></label></th>
						<td>
							<select id="smtp-dns-connection" name="connection">
								<?php foreach ( $this->connections->get_ids() as $connection_id ) : ?>
									<option value="<?php echo esc_attr( $connection_id ); ?>" <?php selected( $last['connection'] ?? Connections::DEFAULT_ID, $connection_id ); ?>>
										<?php echo esc_html( $this->connections->get_label( $connection_id ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><label for="smtp-dns-selector"><?php esc_html_e( 'DKIM selector', 'smtp' ); ?></label></th>
					<td>
						<input
							type="text"
							class="regular-text"
							id="smtp-dns-selector"
							name="dkim_selector"
							value="<?php echo esc_attr( $last['selector'] ?? '' ); ?>"
							autocomplete="off"
							spellcheck="false"
							aria-describedby="smtp-dns-selector-description"
						/>
						<p class="description" id="smtp-dns-selector-description"><?php esc_html_e( 'Optional. Your email service shows it in its domain settings. Leave it empty to check only SPF and DMARC.', 'smtp' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Check DNS records', 'smtp' ), 'secondary', 'smtp-check-dns' ); ?>
		</form>
		<?php
	}

	/**
	 * Renders the results of a check.
	 *
	 * @since 1.4.0
	 *
	 * @param array $last Stored results of the last check.
	 */
	private function render_results( array $last ) {
		if ( ! empty( $last['fallback'] ) ) {
			?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'This connection is not complete, so its email is sent through the default connection. The results are for the From address of the default connection.', 'smtp' ); ?></p>
			</div>
			<?php
		}

		if ( '' !== $last['error'] ) {
			?>
			<div class="notice notice-error inline">
				<p><?php echo esc_html( $last['error'] ); ?></p>
			</div>
			<?php
			return;
		}
		?>
		<p id="smtp-dns-results">
			<?php
			/* translators: %s: domain name */
			echo esc_html( sprintf( __( 'Results for %s', 'smtp' ), DNS_Check::get_domain( $last['from'] ) ) );
			?>
		</p>
		<table class="widefat striped" aria-labelledby="smtp-dns-results" style="max-width: 60em;">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Record', 'smtp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'smtp' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Details', 'smtp' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $last['results'] as $result ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( strtoupper( $result['check'] ) ); ?></th>
						<td><?php echo esc_html( DNS_Check::get_status_label( $result['status'] ) ); ?></td>
						<td style="overflow-wrap: anywhere;">
							<?php echo esc_html( $result['message'] ); ?>
							<?php if ( '' !== $result['hint'] ) : ?>
								<p class="description"><?php echo esc_html( $result['hint'] ); ?></p>
							<?php endif; ?>
							<?php if ( '' !== $result['record'] ) : ?>
								<p><code><?php echo esc_html( $result['record'] ); ?></code></p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
