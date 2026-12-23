<?php
/**
 * Tests for the Logger class.
 *
 * @package smtp
 */

use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Log_Settings;
use WordPress\SMTP\Logger;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Logger_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Logger
	 */
	private $logger;

	/**
	 * PHPMailer instance of the test suite, put back after a test replaced it.
	 *
	 * @var mixed
	 */
	private $original_phpmailer;

	public function set_up() {
		parent::set_up();

		$this->original_phpmailer = $GLOBALS['phpmailer'] ?? null;

		// The wp-env site runs on localhost, which makes the default From address invalid.
		add_filter( 'wp_mail_from', array( $this, 'get_valid_from_email' ) );

		$this->create_log_table();

		$this->logger = new Logger(
			new Log_Repository(),
			new Delivery_Tracker( new Settings( new Provider_Registry(), new Credentials() ) )
		);
	}

	public function tear_down() {
		$GLOBALS['phpmailer'] = $this->original_phpmailer;

		parent::tear_down();
	}

	public function get_valid_from_email() {
		return 'wordpress@example.org';
	}

	private function use_failing_phpmailer() {
		$GLOBALS['phpmailer'] = new class( true ) extends \PHPMailer\PHPMailer\PHPMailer {
			public function send() {
				throw new \PHPMailer\PHPMailer\Exception( 'SMTP Error: Could not connect to SMTP host.' );
			}
		};
	}

	public function test_add_hooks_registers_the_log_hooks() {
		$this->logger->add_hooks();

		$this->assertSame( 10, has_action( 'wp_mail_succeeded', array( $this->logger, 'log_success' ) ) );
		$this->assertSame( 10, has_action( 'wp_mail_failed', array( $this->logger, 'log_failure' ) ) );
		$this->assertSame( 10, has_action( 'smtp_purge_logs', array( $this->logger, 'purge' ) ) );
	}

	public function test_log_success_records_a_sent_email() {
		$this->logger->log_success(
			array(
				'to'      => array( 'a@example.org', 'b@example.org' ),
				'subject' => 'Hello',
			)
		);

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'a@example.org, b@example.org', $entries[0]['recipient'] );
		$this->assertSame( 'Hello', $entries[0]['subject'] );
		$this->assertSame( 'sent', $entries[0]['status'] );
		$this->assertSame( '', $entries[0]['error'] );
	}

	public function test_log_failure_records_the_error_message() {
		$this->logger->log_failure(
			new WP_Error(
				'wp_mail_failed',
				'SMTP connect() failed.',
				array(
					'to'      => array( 'a@example.org' ),
					'subject' => 'Hello',
				)
			)
		);

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'failed', $entries[0]['status'] );
		$this->assertSame( 'SMTP connect() failed.', $entries[0]['error'] );
		$this->assertSame( 'a@example.org', $entries[0]['recipient'] );
	}

	public function test_log_failure_ignores_anything_but_a_wp_error() {
		$this->logger->log_failure( 'not an error' );

		$this->assertCount( 0, $this->get_logged_entries() );
	}

	public function test_log_failure_without_mail_data_still_records_the_error() {
		$this->logger->log_failure( new WP_Error( 'wp_mail_failed', 'Boom' ) );

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( '', $entries[0]['recipient'] );
		$this->assertSame( 'Boom', $entries[0]['error'] );
	}

	public function test_log_success_tolerates_unexpected_data() {
		$this->logger->log_success( 'unexpected' );

		$this->assertCount( 1, $this->get_logged_entries() );
	}

	public function test_recipients_with_a_display_name_keep_their_address() {
		$this->logger->log_success(
			array(
				'to'      => array( 'John Doe <john@example.com>', 'jane@example.com' ),
				'subject' => 'Hello',
			)
		);

		$this->assertSame( 'John Doe <john@example.com>, jane@example.com', $this->get_logged_entries()[0]['recipient'] );
	}

	public function test_wp_mail_to_a_named_recipient_logs_the_address() {
		wp_mail( 'John Doe <john@example.com>', 'Hi', 'Body' );

		$this->assertStringContainsString( 'john@example.com', $this->get_logged_entries()[0]['recipient'] );
	}

	public function test_addresses_in_error_messages_are_kept() {
		$this->logger->log_failure( new WP_Error( 'wp_mail_failed', 'Invalid address:  (to): <foo>' ) );

		$this->assertSame( 'Invalid address:  (to): <foo>', $this->get_logged_entries()[0]['error'] );
	}

	public function test_markup_in_the_subject_is_stored_as_text() {
		$this->logger->log_success( array( 'subject' => '<b>Hi</b>' ) );

		$this->assertSame( '<b>Hi</b>', $this->get_logged_entries()[0]['subject'] );
	}

	public function test_line_breaks_and_invalid_utf8_are_removed_before_storing() {
		$this->logger->log_success(
			array(
				'to'      => array( "a@example.org\r\nBcc: b@example.org" ),
				'subject' => "Hi \xC3 there",
			)
		);

		$entry = $this->get_logged_entries()[0];

		$this->assertSame( 'a@example.org Bcc: b@example.org', $entry['recipient'] );
		$this->assertNotSame( '', wp_check_invalid_utf8( $entry['subject'] ), 'The subject must be valid UTF-8.' );
		$this->assertStringStartsWith( 'Hi ', $entry['subject'] );
	}

	public function test_non_scalar_recipients_are_ignored() {
		$this->logger->log_success(
			array(
				'to'      => array( 'a@example.org', array( 'nested' ), null ),
				'subject' => 'Hello',
			)
		);

		$this->assertSame( 'a@example.org', $this->get_logged_entries()[0]['recipient'] );
	}

	public function test_the_message_body_is_never_stored() {
		$this->logger->log_success(
			array(
				'to'          => array( 'a@example.org' ),
				'subject'     => 'Hello',
				'message'     => 'Top secret body',
				'attachments' => array( '/tmp/secret.pdf' ),
			)
		);

		$this->assertStringNotContainsString( 'Top secret body', wp_json_encode( $this->get_logged_entries() ) );
		$this->assertStringNotContainsString( 'secret.pdf', wp_json_encode( $this->get_logged_entries() ) );
	}

	public function test_logging_can_be_disabled_with_a_filter() {
		add_filter( 'smtp_log_enabled', '__return_false' );

		$this->logger->log_success( array( 'subject' => 'Hello' ) );
		$this->logger->log_failure( new WP_Error( 'wp_mail_failed', 'Boom' ) );

		$this->assertCount( 0, $this->get_logged_entries() );
	}

	public function test_log_enabled_filter_receives_the_status_and_mail_data() {
		$received = array();

		add_filter(
			'smtp_log_enabled',
			static function ( $enabled, $mail_data, $status ) use ( &$received ) {
				$received = array( $mail_data, $status );

				return $enabled;
			},
			10,
			3
		);

		$this->logger->log_success( array( 'subject' => 'Hello' ) );

		$this->assertSame( array( array( 'subject' => 'Hello' ), 'sent' ), $received );
	}

	public function test_provider_is_default_until_a_host_is_configured() {
		$this->logger->log_success( array( 'subject' => 'Hello' ) );

		$this->assertSame( 'default', $this->get_logged_entries()[0]['provider'] );
	}

	public function test_provider_is_recorded_once_configured() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);

		$this->logger->log_success( array( 'subject' => 'Hello' ) );

		$this->assertSame( 'smtp', $this->get_logged_entries()[0]['provider'] );
	}

	public function test_wp_mail_sent_with_the_settings_logs_the_provider() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);

		wp_mail( 'to@example.org', 'Integration', 'Body' );

		$this->assertSame( 'smtp', $this->get_logged_entries()[0]['provider'] );
	}

	public function test_wp_mail_reconfigured_by_another_plugin_is_logged_as_other() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);

		$other_plugin = static function ( $phpmailer ) {
			$phpmailer->Host = 'smtp.other-plugin.example';
		};
		add_action( 'phpmailer_init', $other_plugin, 20 );

		wp_mail( 'to@example.org', 'Integration', 'Body' );

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, $this->get_logged_entries()[0]['provider'] );
	}

	public function test_wp_mail_short_circuited_by_another_plugin_is_logged_as_other() {
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, $atts ) {
				do_action( 'wp_mail_succeeded', $atts );

				return true;
			},
			10,
			2
		);

		wp_mail( 'to@example.org', 'Integration', 'Body' );

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, $this->get_logged_entries()[0]['provider'] );
	}

	public function test_wp_mail_is_logged_through_the_plugin_hooks() {
		wp_mail( 'to@example.org', 'Integration', 'Body' );

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'to@example.org', $entries[0]['recipient'] );
		$this->assertSame( 'Integration', $entries[0]['subject'] );
		$this->assertSame( 'sent', $entries[0]['status'] );
	}

	public function test_a_failed_wp_mail_is_logged_through_the_plugin_hooks() {
		do_action(
			'wp_mail_failed',
			new WP_Error(
				'wp_mail_failed',
				'Could not connect.',
				array(
					'to'      => array( 'to@example.org' ),
					'subject' => 'Integration',
				)
			)
		);

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'failed', $entries[0]['status'] );
		$this->assertSame( 'Could not connect.', $entries[0]['error'] );
	}

	public function test_wp_mail_logs_the_addresses_the_content_type_and_the_message_id() {
		wp_mail(
			'to@example.org',
			'Hi',
			'<p>Body</p>',
			array(
				'Cc: Cc Person <cc@example.org>, cc2@example.org',
				'Bcc: bcc@example.org',
				'Reply-To: Reply Person <reply@example.org>',
				'Content-Type: text/html',
			)
		);

		$entry = $this->get_logged_entries()[0];

		$this->assertSame( 'Cc Person <cc@example.org>, cc2@example.org', $entry['cc'] );
		$this->assertSame( 'bcc@example.org', $entry['bcc'] );
		$this->assertSame( 'Reply Person <reply@example.org>', $entry['reply_to'] );
		$this->assertSame( 'WordPress <wordpress@example.org>', $entry['from_address'] );
		$this->assertSame( 'text/html', $entry['content_type'] );
		$this->assertMatchesRegularExpression( '/^<.+@.+>$/', $entry['message_id'] );
		$this->assertNotNull( $entry['duration_ms'] );
		$this->assertGreaterThanOrEqual( 0, (int) $entry['duration_ms'] );
	}

	public function test_a_plain_text_email_without_extra_addresses_leaves_them_empty() {
		wp_mail( 'to@example.org', 'Hi', 'Body' );

		$entry = $this->get_logged_entries()[0];

		$this->assertSame( 'text/plain', $entry['content_type'] );
		$this->assertNull( $entry['cc'] );
		$this->assertNull( $entry['bcc'] );
		$this->assertNull( $entry['reply_to'] );
	}

	public function test_a_failed_wp_mail_logs_the_details_it_has() {
		$this->use_failing_phpmailer();

		wp_mail( 'to@example.org', 'Hi', 'Body', array( 'Cc: cc@example.org' ) );

		$entry = $this->get_logged_entries()[0];

		$this->assertSame( 'failed', $entry['status'] );
		$this->assertSame( 'cc@example.org', $entry['cc'] );
		$this->assertSame( 'WordPress <wordpress@example.org>', $entry['from_address'] );
		$this->assertNotNull( $entry['duration_ms'] );
	}

	public function test_an_email_that_never_reached_phpmailer_does_not_get_the_details_of_the_previous_one() {
		wp_mail( 'to@example.org', 'First', 'Body', array( 'Cc: cc@example.org', 'Content-Type: text/html' ) );

		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, $atts ) {
				do_action( 'wp_mail_succeeded', $atts );

				return true;
			},
			10,
			2
		);
		wp_mail( 'to@example.org', 'Second', 'Body' );

		$entries = $this->get_logged_entries();

		$this->assertSame( 'cc@example.org', $entries[0]['cc'] );
		$this->assertNull( $entries[1]['cc'] );
		$this->assertNull( $entries[1]['content_type'] );
		$this->assertNull( $entries[1]['message_id'] );
	}

	public function test_the_new_details_are_cleaned_like_the_other_text() {
		$this->use_failing_phpmailer();
		add_action(
			'phpmailer_init',
			static function ( $phpmailer ) {
				$phpmailer->addReplyTo( 'reply@example.org', "Name\tWith\x01Controls" );
			}
		);

		wp_mail( 'to@example.org', 'Hi', 'Body' );

		$this->assertSame( 'Name With Controls <reply@example.org>', $this->get_logged_entries()[0]['reply_to'] );
	}

	public function test_the_message_body_and_headers_are_still_not_stored() {
		wp_mail( 'to@example.org', 'Hi', 'Top secret body', array( 'X-Secret: value', 'Cc: cc@example.org' ) );

		$entry = $this->get_logged_entries()[0];

		$this->assertStringNotContainsString( 'Top secret body', wp_json_encode( $entry ) );
		$this->assertStringNotContainsString( 'X-Secret', wp_json_encode( $entry ) );
		$this->assertNull( $entry['message'] );
		$this->assertNull( $entry['headers'] );
	}

	private function insert_old_entry() {
		global $wpdb;

		$repository = new Log_Repository();
		$repository->insert(
			array(
				'recipient' => 'old@example.org',
				'subject'   => 'Old',
				'status'    => 'sent',
				'error'     => '',
				'provider'  => 'smtp',
			)
		);

		$wpdb->update(
			$repository->get_table_name(),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 40 * DAY_IN_SECONDS ) ) ),
			array( 'subject' => 'Old' )
		);
	}

	public function test_purge_deletes_entries_older_than_thirty_days_by_default() {
		$this->insert_old_entry();
		$this->logger->log_success( array( 'subject' => 'Recent' ) );

		$this->logger->purge();

		$this->assertSame( array( 'Recent' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	public function test_purge_honors_the_retention_filter() {
		$this->insert_old_entry();

		add_filter(
			'smtp_log_retention_days',
			static function () {
				return 60;
			}
		);

		$this->logger->purge();

		$this->assertCount( 1, $this->get_logged_entries() );
	}

	public function test_purge_honors_the_saved_retention() {
		$this->insert_old_entry();
		update_option( Log_Settings::OPTION, array( 'retention_days' => 60 ) );

		$this->logger->purge();

		$this->assertCount( 1, $this->get_logged_entries() );
	}

	public function test_purge_keeps_everything_when_the_saved_retention_is_zero() {
		$this->insert_old_entry();
		update_option( Log_Settings::OPTION, array( 'retention_days' => 0 ) );

		$this->logger->purge();

		$this->assertCount( 1, $this->get_logged_entries() );
	}

	public function test_the_filter_overrides_the_saved_retention() {
		$this->insert_old_entry();
		update_option( Log_Settings::OPTION, array( 'retention_days' => 0 ) );
		add_filter(
			'smtp_log_retention_days',
			static function () {
				return 30;
			}
		);

		$this->logger->purge();

		$this->assertCount( 0, $this->get_logged_entries() );
	}

	public function test_purge_keeps_everything_when_retention_is_disabled() {
		$this->insert_old_entry();

		add_filter( 'smtp_log_retention_days', '__return_zero' );

		$this->logger->purge();

		$this->assertCount( 1, $this->get_logged_entries() );
	}

	public function test_purge_reports_a_failed_query() {
		global $wpdb;

		$this->setExpectedIncorrectUsage( 'WordPress\SMTP\Logger::purge' );

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'DELETE' ) ? 'DELETE FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$this->logger->purge();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );
	}

	public function test_log_leaves_the_connection_empty_for_the_default_connection() {
		update_option(
			Settings::OPTION,
			array(
				'provider' => 'smtp',
				'host'     => 'smtp.example.com',
				'auth'     => false,
			)
		);

		$this->logger->log_success( array( 'to' => 'a@example.org' ) );

		$this->assertSame( '', $this->get_logged_entries()[0]['connection_id'] );
	}

	private function get_plugin_key(): string {
		return 'plugin:' . basename( dirname( WP_SMTP_MAIN_FILE ) );
	}

	public function test_wp_mail_logs_the_plugin_that_sent_it() {
		// This test file is inside the plugin folder, so the plugin is the source.
		wp_mail( 'to@example.org', 'Hi', 'Body' );

		$this->assertSame( $this->get_plugin_key(), $this->get_logged_entries()[0]['initiator'] );
	}

	public function test_an_email_wordpress_sends_for_a_plugin_logs_both() {
		$user = self::factory()->user->create_and_get( array( 'user_email' => 'reset@example.org' ) );

		retrieve_password( $user->user_login );

		$entry = $this->get_logged_entries()[0];
		$this->assertSame( 'reset@example.org', $entry['recipient'] );
		$this->assertSame( 'core|' . $this->get_plugin_key(), $entry['initiator'] );
	}

	public function test_a_failed_email_logs_its_source_too() {
		$this->use_failing_phpmailer();

		wp_mail( 'to@example.org', 'Hi', 'Body' );

		$entry = $this->get_logged_entries()[0];
		$this->assertSame( 'failed', $entry['status'] );
		$this->assertSame( $this->get_plugin_key(), $entry['initiator'] );
	}

	public function test_an_email_logged_outside_wp_mail_has_an_unknown_source() {
		$this->logger->log_success( array( 'to' => 'a@example.org' ) );

		$this->assertSame( 'unknown', $this->get_logged_entries()[0]['initiator'] );
	}

	public function test_the_source_can_be_changed_with_a_filter() {
		$received = array();
		$filter   = function ( $initiator, $mail_data, $status ) use ( &$received ) {
			$received = array( $initiator, $mail_data['subject'], $status );

			return 'plugin:newsletter';
		};
		add_filter( 'smtp_log_initiator', $filter, 10, 3 );

		wp_mail( 'to@example.org', 'Weekly', 'Body' );

		$this->assertSame( array( $this->get_plugin_key(), 'Weekly', 'sent' ), $received );
		$this->assertSame( 'plugin:newsletter', $this->get_logged_entries()[0]['initiator'] );
	}

	public function test_an_empty_source_from_the_filter_stores_none() {
		add_filter( 'smtp_log_initiator', '__return_empty_string' );

		wp_mail( 'to@example.org', 'Hi', 'Body' );

		$this->assertNull( $this->get_logged_entries()[0]['initiator'] );
	}

	public function test_a_source_that_is_not_a_string_stores_none() {
		add_filter( 'smtp_log_initiator', '__return_false' );

		wp_mail( 'to@example.org', 'Hi', 'Body' );

		$this->assertNull( $this->get_logged_entries()[0]['initiator'] );
	}

	public function test_a_long_source_from_the_filter_is_cut_to_fit_the_column() {
		$long = function () {
			return str_repeat( 'é', 300 ) . "\nline";
		};
		add_filter( 'smtp_log_initiator', $long );

		wp_mail( 'to@example.org', 'Hi', 'Body' );

		$this->assertSame( str_repeat( 'é', 191 ), $this->get_logged_entries()[0]['initiator'] );
	}

	public function test_a_nested_email_is_credited_to_its_own_caller() {
		$nested = function ( $mail_data ) {
			if ( 'Outer' === $mail_data['subject'] ) {
				// Sent from the core function below, which is called from a closure in this file.
				wp_new_user_notification( self::factory()->user->create( array( 'user_email' => 'new@example.org' ) ), null, 'user' );
			}
		};
		add_action( 'wp_mail_succeeded', $nested, 5 );

		wp_mail( 'outer@example.org', 'Outer', 'Body' );

		$by_recipient = wp_list_pluck( $this->get_logged_entries(), 'initiator', 'recipient' );
		$this->assertSame( 'core|' . $this->get_plugin_key(), $by_recipient['new@example.org'] );
		$this->assertSame( $this->get_plugin_key(), $by_recipient['outer@example.org'] );
	}
}
