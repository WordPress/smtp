<?php
/**
 * Class WordPress\SMTP\Providers\Werkmail
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

/**
 * Sends email through Werkmail over SMTP.
 *
 * Werkmail accepts mail on port 587 with STARTTLS and on port 465 with TLS from the first
 * byte. Both are encrypted, so the provider offers no plain-text option. The host is fixed
 * because every workspace uses the same submission endpoint.
 *
 * The sender address must belong to a domain verified in the Werkmail workspace, otherwise
 * the server refuses the message after the handshake.
 *
 * The field keys carry a `werkmail_` prefix because settings are stored by field key: with
 * the bare keys `port`, `username` and `password` this provider would read and write the
 * credentials of Generic SMTP, so a site that switched providers would submit its old login
 * to smtp.werkmail.eu.
 *
 * @since 1.3.0
 */
class Werkmail {

	/**
	 * Submission endpoint of Werkmail.
	 *
	 * @since 1.3.0
	 */
	const HOST = 'smtp.werkmail.eu';

	/**
	 * Returns the provider definition.
	 *
	 * @since 1.3.0
	 *
	 * @return array Provider definition, see {@see \WordPress\SMTP\Provider_Registry}.
	 */
	public function get_provider(): array {
		return array(
			'label'       => __( 'Werkmail', 'smtp' ),
			'description' => __( 'Send through your Werkmail account over SMTP, with its username and password.', 'smtp' ),
			'required'    => array( 'werkmail_username', 'werkmail_password' ),
			'fields'      => array(
				'werkmail_port'     => array(
					'label'       => __( 'Port', 'smtp' ),
					'type'        => 'select',
					'default'     => '587',
					'constant'    => 'SMTP_WERKMAIL_PORT',
					// The port number stays outside the translated string so a
					// translation can never change it, and the label reuses the
					// strings Generic SMTP already ships.
					'options'     => array(
						'587' => sprintf( '%1$s (%2$s)', '587', __( 'TLS (STARTTLS)', 'smtp' ) ),
						'465' => sprintf( '%1$s (%2$s)', '465', __( 'SSL', 'smtp' ) ),
					),
					'description' => __( 'Both ports are encrypted. Use 465 when the server blocks outgoing port 587.', 'smtp' ),
				),
				'werkmail_username' => array(
					'label'       => __( 'Username', 'smtp' ),
					'type'        => 'text',
					'constant'    => 'SMTP_WERKMAIL_USERNAME',
					'description' => __( 'The login from the SMTP page of your Werkmail workspace. The From address must use a domain verified there.', 'smtp' ),
				),
				'werkmail_password' => array(
					'label'    => __( 'Password', 'smtp' ),
					'type'     => 'password',
					'constant' => 'SMTP_WERKMAIL_PASSWORD',
				),
			),
			'configure'   => array( $this, 'configure' ),
			// Default limit of a Werkmail SMTP login. The workspace owner can raise it.
			'rate_limits' => array( 'per_hour' => 500 ),
		);
	}

	/**
	 * Configures PHPMailer for Werkmail.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @param array                          $values    Resolved field values.
	 */
	public function configure( $phpmailer, array $values ) {
		$port = isset( $values['werkmail_port'] ) ? (int) $values['werkmail_port'] : 587;
		$port = 465 === $port ? 465 : 587;

		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->isSMTP();
		$phpmailer->Host = self::HOST;
		$phpmailer->Port = $port;

		// 465 is TLS from the first byte, 587 upgrades with STARTTLS.
		$phpmailer->SMTPSecure  = 465 === $port ? 'ssl' : 'tls';
		$phpmailer->SMTPAutoTLS = 587 === $port;

		$phpmailer->SMTPAuth = true;
		$phpmailer->Username = (string) $values['werkmail_username'];
		$phpmailer->Password = (string) $values['werkmail_password'];
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
}
