<?php
/**
 * Class WordPress\SMTP\CLI\Command
 *
 * @package smtp
 */

namespace WordPress\SMTP\CLI;

use WordPress\SMTP\Admin\Test_Email;
use WordPress\SMTP\DNS_Check;
use WordPress\SMTP\Error_Hints;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Settings;

/**
 * Shows the SMTP configuration, sends test emails and checks the DNS records.
 *
 * @since 1.2.0
 */
class Command {

	/**
	 * Settings.
	 *
	 * @since 1.2.0
	 * @var Settings
	 */
	private $settings;

	/**
	 * Test email sender.
	 *
	 * @since 1.2.0
	 * @var Test_Email
	 */
	private $test_email;

	/**
	 * Log settings.
	 *
	 * @since 1.3.0
	 * @var Log_Settings
	 */
	private $log_settings;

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
	 * @since 1.2.0
	 * @since 1.4.0 Added the `$dns_check` parameter.
	 *
	 * @param Settings          $settings   Settings.
	 * @param Test_Email        $test_email Test email sender.
	 * @param Log_Settings|null $log_settings Optional. Log settings. Default the stored settings.
	 * @param DNS_Check|null    $dns_check Optional. DNS check.
	 */
	public function __construct( Settings $settings, Test_Email $test_email, ?Log_Settings $log_settings = null, ?DNS_Check $dns_check = null ) {
		$this->settings     = $settings;
		$this->test_email   = $test_email;
		$this->log_settings = $log_settings ?? new Log_Settings();
		$this->dns_check    = $dns_check ?? new DNS_Check();
	}

	/**
	 * Shows the active provider, its settings and where each value comes from.
	 *
	 * Passwords are never shown, only whether they are set.
	 *
	 * ## OPTIONS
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
	 *     wp smtp status
	 *     wp smtp status --format=json
	 *
	 * @since 1.2.0
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function status( $args, $assoc_args ) {
		$rows = array(
			array(
				'field'  => 'provider',
				'value'  => $this->settings->get_provider_slug(),
				'source' => '',
			),
			array(
				'field'  => 'configured',
				'value'  => $this->settings->is_configured() ? 'yes' : 'no',
				'source' => '',
			),
		);

		foreach ( $this->settings->get_fields() as $key => $field ) {
			$rows[] = array(
				'field'  => $key,
				'value'  => $this->format_value( $this->settings->get( $key ), $field ),
				'source' => $this->settings->get_source( $key ),
			);
		}

		// The effective value: a `smtp_log_retention_days` callback overrides every other source.
		$days   = $this->log_settings->get_retention_days();
		$rows[] = array(
			'field'  => 'log_retention_days',
			'value'  => (string) $days,
			'source' => $days === $this->log_settings->get_configured_days() ? $this->log_settings->get_source() : 'filter',
		);

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'field', 'value', 'source' ) );
	}

	/**
	 * Sends a test email.
	 *
	 * Exits with a non-zero code when the email cannot be sent, and adds a hint on what to check
	 * when the problem is recognized.
	 *
	 * ## OPTIONS
	 *
	 * [<to>]
	 * : Recipient address. Defaults to the admin email of the site.
	 *
	 * [--connection-log]
	 * : Print the connection log, without the password.
	 *
	 * ## EXAMPLES
	 *
	 *     wp smtp test
	 *     wp smtp test someone@example.com --connection-log
	 *
	 * @since 1.2.0
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function test( $args, $assoc_args ) {
		if ( ! $this->settings->is_configured() ) {
			\WP_CLI::warning( __( 'SMTP is not configured, so this does not test an SMTP connection.', 'smtp' ) );
		}

		$result = $this->test_email->send( $args[0] ?? (string) get_option( 'admin_email' ) );

		if ( ! empty( $assoc_args['connection-log'] ) && '' !== $result['debug'] ) {
			\WP_CLI::log( $result['debug'] );
		}

		if ( ! $result['success'] ) {
			$message = '' !== $result['error'] ? $result['error'] : __( 'The email could not be sent.', 'smtp' );
			$hint    = Error_Hints::get( (string) ( $result['debug'] ?? '' ) );

			\WP_CLI::error( '' !== $hint ? $message . "\n" . $hint : $message );
		}

		/* translators: %s: email address */
		\WP_CLI::success( sprintf( __( 'Test email sent to %s.', 'smtp' ), $result['to'] ) );
	}

	/**
	 * Checks the SPF, DKIM and DMARC records of the domain that sends the email. Experimental.
	 *
	 * Only looks up DNS records and changes nothing.
	 *
	 * Exits with a non-zero code when a record is missing or not valid. A missing SPF record is not always a problem, because some email services use their own domain for SPF.
	 *
	 * ## OPTIONS
	 *
	 * [--from=<email>]
	 * : Check the domain of this address instead of the From address of the site.
	 *
	 * [--dkim-selector=<selector>]
	 * : DKIM selector of your email service. Without it, DKIM is not checked.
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
	 *     wp smtp doctor
	 *     wp smtp doctor --from=shop@example.com --dkim-selector=mail
	 *     wp smtp doctor --format=json
	 *
	 * @since 1.4.0
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function doctor( $args, $assoc_args ) {
		$from    = (string) ( $assoc_args['from'] ?? DNS_Check::get_from_email( $this->settings ) );
		$format  = $assoc_args['format'] ?? 'table';
		$results = $this->dns_check->run( $from, (string) ( $assoc_args['dkim-selector'] ?? '' ) );

		if ( is_wp_error( $results ) ) {
			\WP_CLI::error( $results->get_error_message() );
			return;
		}

		if ( 'table' === $format ) {
			/* translators: %s: domain name */
			\WP_CLI::log( sprintf( __( 'DNS records of %s', 'smtp' ), DNS_Check::get_domain( $from ) ) );
			\WP_CLI\Utils\format_items( $format, $results, array( 'check', 'status', 'record' ) );

			// The table has no room for sentences, so they follow it where they add something.
			$domain = DNS_Check::get_domain( $from );
			foreach ( $results as $result ) {
				$inherited = 'dmarc' === $result['check'] && '_dmarc.' . $domain !== $result['name'];

				if ( DNS_Check::FOUND !== $result['status'] || $inherited ) {
					\WP_CLI::log( strtoupper( $result['check'] ) . ': ' . trim( $result['message'] . ' ' . $result['hint'] ) );
				}
			}
		} else {
			\WP_CLI\Utils\format_items( $format, $results, array( 'check', 'name', 'status', 'message', 'record', 'hint' ) );
		}

		$statuses = array_column( $results, 'status' );

		// Errors and warnings go to STDERR, so they do not break the JSON.
		if ( array_intersect( array( DNS_Check::MISSING, DNS_Check::INVALID ), $statuses ) ) {
			\WP_CLI::error( __( 'Some DNS records are missing or not valid.', 'smtp' ) );
		} elseif ( in_array( DNS_Check::UNKNOWN, $statuses, true ) ) {
			\WP_CLI::warning( __( 'Some DNS records were not checked.', 'smtp' ) );
		} elseif ( 'table' === $format ) {
			\WP_CLI::success( __( 'All DNS records were found.', 'smtp' ) );
		}
	}

	/**
	 * Formats a field value for the status output.
	 *
	 * @since 1.2.0
	 *
	 * @param string|int|bool $value Resolved value.
	 * @param array           $field Normalized field.
	 * @return string Value to show.
	 */
	private function format_value( $value, array $field ): string {
		if ( 'password' === $field['type'] ) {
			return '' !== $value ? 'set' : 'not set';
		}

		if ( 'checkbox' === $field['type'] ) {
			return $value ? 'yes' : 'no';
		}

		return (string) $value;
	}
}
