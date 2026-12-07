<?php
/**
 * Class WordPress\SMTP\Providers\SendLayer
 *
 * @package smtp
 */

namespace WordPress\SMTP\Providers;

/**
 * Sends email through the SendLayer SMTP server.
 *
 * Only the SMTP credentials are settings: the host, port and encryption are fixed.
 *
 * @since 1.3.0
 */
class SendLayer {

	/**
	 * SendLayer SMTP host.
	 *
	 * @since 1.3.0
	 */
	const HOST = 'smtp.sendlayer.net';

	/**
	 * SendLayer SMTP port, with STARTTLS.
	 *
	 * @since 1.3.0
	 */
	const PORT = 587;

	/**
	 * Returns the provider definition.
	 *
	 * @since 1.3.0
	 *
	 * @return array Provider definition, see {@see \WordPress\SMTP\Provider_Registry}.
	 */
	public function get_provider(): array {
		return array(
			'label'     => __( 'SendLayer', 'smtp' ),
			'required'  => array( 'sendlayer_username', 'sendlayer_password' ),
			// The fields and constants are not shared with Generic SMTP, so the credentials of another server are never sent to this one.
			'fields'    => array(
				'sendlayer_username' => array(
					'label'       => __( 'SMTP username', 'smtp' ),
					'type'        => 'text',
					'constant'    => 'SMTP_SENDLAYER_USER',
					'description' => __( 'Find your SMTP username and password in your SendLayer account, under Settings > SMTP Credentials.', 'smtp' ),
				),
				'sendlayer_password' => array(
					'label'    => __( 'SMTP password', 'smtp' ),
					'type'     => 'password',
					'constant' => 'SMTP_SENDLAYER_PASSWORD',
				),
			),
			'configure' => array( $this, 'configure' ),
		);
	}

	/**
	 * Configures PHPMailer for the SendLayer SMTP server.
	 *
	 * @since 1.3.0
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer PHPMailer instance.
	 * @param array                          $values    Resolved field values.
	 */
	public function configure( $phpmailer, array $values ) {
		// PHPMailer property names are not snake_case.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->isSMTP();
		$phpmailer->Host       = self::HOST;
		$phpmailer->Port       = self::PORT;
		$phpmailer->SMTPSecure = 'tls';
		$phpmailer->SMTPAuth   = true;
		$phpmailer->Username   = (string) $values['sendlayer_username'];
		$phpmailer->Password   = (string) $values['sendlayer_password'];
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
}
