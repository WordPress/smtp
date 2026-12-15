<?php
/**
 * Tests for the Delivery_Tracker class.
 *
 * @package smtp
 */

use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class Delivery_Tracker_Tests extends WP_UnitTestCase {
	use With_PHPMailer;

	/**
	 * @var Delivery_Tracker
	 */
	private $tracker;

	/**
	 * @var Provider_Registry
	 */
	private $registry;

	public function set_up() {
		parent::set_up();

		$this->registry = new Provider_Registry();
		$this->tracker  = new Delivery_Tracker( new Settings( $this->registry, new Credentials() ) );
	}

	private function configure_plugin() {
		update_option(
			Settings::OPTION,
			array(
				'host' => 'smtp.example.com',
				'auth' => false,
			)
		);
	}

	private function configured_phpmailer() {
		$phpmailer = $this->get_phpmailer();
		$this->registry->configure_generic(
			$phpmailer,
			array(
				'host'       => 'smtp.example.com',
				'port'       => 587,
				'encryption' => 'tls',
				'auth'       => false,
				'username'   => '',
				'password'   => '',
			)
		);

		return $phpmailer;
	}

	private function tracker_with_wp_mail_owner( string $owner ): Delivery_Tracker {
		return new class( new Settings( $this->registry, new Credentials() ), $owner ) extends Delivery_Tracker {
			private $owner;

			public function __construct( Settings $settings, string $owner ) {
				parent::__construct( $settings );
				$this->owner = $owner;
			}

			public function get_wp_mail_owner(): string {
				return $this->owner;
			}
		};
	}

	public function test_add_hooks_registers_the_hooks() {
		$this->tracker->add_hooks();

		$this->assertSame( PHP_INT_MAX, has_action( 'phpmailer_init', array( $this->tracker, 'inspect' ) ) );
		$this->assertSame( PHP_INT_MIN, has_action( 'wp_mail_succeeded', array( $this->tracker, 'keep' ) ) );
		$this->assertSame( PHP_INT_MIN, has_action( 'wp_mail_failed', array( $this->tracker, 'keep' ) ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'wp_mail_succeeded', array( $this->tracker, 'reset' ) ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'wp_mail_failed', array( $this->tracker, 'reset' ) ) );
	}

	public function test_an_email_sent_with_the_provider_settings_is_credited_to_the_provider() {
		$this->configure_plugin();
		$phpmailer = $this->configured_phpmailer();

		$this->tracker->remember( $phpmailer );
		$this->tracker->inspect( $phpmailer );

		$this->assertSame( 'smtp', $this->tracker->get_provider() );
	}

	public function test_an_email_sent_through_a_replaced_wp_mail_is_credited_to_another_plugin() {
		$this->configure_plugin();
		$tracker   = $this->tracker_with_wp_mail_owner( 'FluentSMTP' );
		$phpmailer = $this->configured_phpmailer();

		// FluentSMTP runs phpmailer_init and then sets its own host in send().
		$tracker->remember( $phpmailer );
		$tracker->inspect( $phpmailer );

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, $tracker->get_provider() );
	}

	public function test_an_email_reconfigured_after_the_provider_is_credited_to_another_plugin() {
		$this->configure_plugin();
		$phpmailer = $this->configured_phpmailer();

		$this->tracker->remember( $phpmailer );
		$phpmailer->Host = 'smtp.other-plugin.example';
		$this->tracker->inspect( $phpmailer );

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, $this->tracker->get_provider() );
	}

	public function test_an_email_with_a_replaced_phpmailer_is_credited_to_another_plugin() {
		$this->configure_plugin();
		$phpmailer = $this->configured_phpmailer();
		$this->tracker->remember( $phpmailer );

		$replacement = new class() extends PHPMailer\PHPMailer\PHPMailer {};
		foreach ( Delivery_Tracker::TRACKED_PROPERTIES as $property ) {
			$replacement->$property = $phpmailer->$property;
		}
		$this->tracker->inspect( $replacement );

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, $this->tracker->get_provider() );
	}

	public function test_an_unconfigured_plugin_credits_the_default_mailer() {
		$phpmailer = $this->get_phpmailer();
		$phpmailer->isMail();

		$this->tracker->inspect( $phpmailer );

		$this->assertSame( Delivery_Tracker::PROVIDER_DEFAULT, $this->tracker->get_provider() );
	}

	public function test_an_unconfigured_plugin_credits_another_plugin_that_switched_to_smtp() {
		$phpmailer = $this->get_phpmailer();
		$phpmailer->isSMTP();

		$this->tracker->inspect( $phpmailer );

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, $this->tracker->get_provider() );
	}

	public function test_an_email_that_never_reached_phpmailer_is_credited_to_a_pre_wp_mail_callback() {
		$this->configure_plugin();
		add_filter( 'pre_wp_mail', '__return_true' );

		$this->assertSame( Delivery_Tracker::PROVIDER_OTHER, $this->tracker->get_provider() );
	}

	public function test_an_email_that_failed_before_phpmailer_keeps_the_provider() {
		$this->configure_plugin();

		$this->assertSame( 'smtp', $this->tracker->get_provider() );
	}

	public function test_an_email_that_failed_before_phpmailer_is_default_when_not_configured() {
		$this->assertSame( Delivery_Tracker::PROVIDER_DEFAULT, $this->tracker->get_provider() );
	}

	public function test_reset_forgets_the_current_email() {
		$this->configure_plugin();
		$phpmailer = $this->configured_phpmailer();
		$this->tracker->remember( $phpmailer );
		$phpmailer->Host = 'smtp.other-plugin.example';
		$this->tracker->inspect( $phpmailer );

		$this->tracker->reset();

		$this->assertSame( 'smtp', $this->tracker->get_provider() );
	}

	public function test_the_core_wp_mail_has_no_owner() {
		$this->assertSame( '', $this->tracker->get_wp_mail_owner() );
	}

	public function test_a_function_defined_by_a_plugin_is_owned_by_that_plugin() {
		$this->assertSame( 'SMTP', $this->tracker->get_function_owner( 'wp_smtp_load' ) );
	}

	public function test_a_missing_function_has_no_owner() {
		$this->assertSame( '', $this->tracker->get_function_owner( 'smtp_tests_missing_function' ) );
	}

	public function test_a_function_outside_the_plugins_folder_has_a_generic_owner() {
		$this->assertSame( 'Another plugin', $this->tracker->get_function_owner( 'tests_add_filter' ) );
	}

	public function test_get_provider_is_not_fooled_by_previous_emails() {
		$this->configure_plugin();
		$this->tracker->add_hooks();

		add_action(
			'phpmailer_init',
			static function ( $phpmailer ) {
				$phpmailer->Host = 'smtp.other-plugin.example';
			},
			20
		);
		wp_mail( 'to@example.org', 'First', 'Body' );

		$this->assertSame( 'smtp', $this->tracker->get_provider() );
	}

	public function test_the_connection_is_the_default_one_until_another_is_set() {
		$this->assertSame( 'default', $this->tracker->get_connection_id() );
	}

	public function test_it_uses_the_provider_of_the_selected_connection() {
		$registry = new Provider_Registry();
		$settings = new Settings( $registry, new Credentials(), 'sponsors' );
		update_option(
			Connections::OPTION,
			array(
				'sponsors' => array(
					'label'    => 'Sponsors',
					'settings' => array(
						'provider' => 'sponsor_mailer',
						'token'    => 'x',
					),
				),
			)
		);
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['sponsor_mailer'] = array(
					'label'     => 'Sponsor mailer',
					'configure' => '__return_null',
				);

				return $providers;
			}
		);

		$this->tracker->set_connection( 'sponsors', $settings );

		$this->assertSame( 'sponsors', $this->tracker->get_connection_id() );
		$this->assertSame( 'sponsor_mailer', $this->tracker->get_provider() );
	}

	public function test_reset_goes_back_to_the_default_connection() {
		$this->tracker->set_connection( 'sponsors', new Settings( new Provider_Registry(), new Credentials(), 'sponsors' ) );

		$this->tracker->reset();

		$this->assertSame( 'default', $this->tracker->get_connection_id() );
	}

	public function test_an_email_whose_listener_threw_does_not_change_the_next_emails() {
		$default_settings = new Settings( $this->registry, new Credentials() );
		$phpmailer        = $this->configured_phpmailer();

		// A listener throws and the exception is caught: reset() never runs for this email.
		$this->tracker->set_connection( 'default', $default_settings );
		$this->tracker->remember( $phpmailer );
		$this->tracker->inspect( $phpmailer );
		$this->tracker->keep();

		// The next email finishes normally, so reset() restores the state left in the stack.
		$this->tracker->set_connection( 'default', $default_settings );
		$this->tracker->remember( $phpmailer );
		$this->tracker->inspect( $phpmailer );
		$this->tracker->keep();
		$this->tracker->reset();

		// An email sent by the default WordPress mailer, as the plugin is not configured.
		$this->tracker->set_connection( 'default', $default_settings );
		$this->tracker->inspect( $this->get_phpmailer() );

		$this->assertSame( Delivery_Tracker::PROVIDER_DEFAULT, $this->tracker->get_provider() );
	}

	private function phpmailer_with_addresses(): PHPMailer\PHPMailer\PHPMailer {
		$phpmailer = $this->get_phpmailer();
		$phpmailer->setFrom( 'from@example.org', 'Site Name', false );
		$phpmailer->addAddress( 'to@example.org' );
		$phpmailer->addCC( 'cc@example.org', 'Cc Person' );
		$phpmailer->addCC( 'cc2@example.org' );
		$phpmailer->addBCC( 'bcc@example.org' );
		$phpmailer->addReplyTo( 'reply@example.org', 'Reply Person' );
		$phpmailer->ContentType = 'text/html'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Subject     = 'Subject'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Body        = '<p>Body</p>'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $phpmailer;
	}

	public function test_the_mail_details_are_empty_until_phpmailer_is_inspected() {
		$this->assertSame( array(), $this->tracker->get_mail_details() );
	}

	public function test_it_keeps_the_addresses_and_the_content_type_of_the_email() {
		$this->tracker->inspect( $this->phpmailer_with_addresses() );

		$details = $this->tracker->get_mail_details();

		$this->assertSame( 'Cc Person <cc@example.org>, cc2@example.org', $details['cc'] );
		$this->assertSame( 'bcc@example.org', $details['bcc'] );
		$this->assertSame( 'Reply Person <reply@example.org>', $details['reply_to'] );
		$this->assertSame( 'Site Name <from@example.org>', $details['from_address'] );
		$this->assertSame( 'text/html', $details['content_type'] );
	}

	public function test_it_leaves_out_the_addresses_an_email_does_not_have() {
		$phpmailer = $this->get_phpmailer();
		$phpmailer->setFrom( 'from@example.org', '', false );
		$phpmailer->addAddress( 'to@example.org' );

		$this->tracker->inspect( $phpmailer );

		$details = $this->tracker->get_mail_details();
		$this->assertSame( 'from@example.org', $details['from_address'] );
		$this->assertArrayNotHasKey( 'cc', $details );
		$this->assertArrayNotHasKey( 'bcc', $details );
		$this->assertArrayNotHasKey( 'reply_to', $details );
	}

	public function test_it_keeps_the_message_id_and_the_send_time_once_the_email_finished() {
		$phpmailer = $this->phpmailer_with_addresses();
		$this->tracker->inspect( $phpmailer );

		usleep( 20000 );
		$phpmailer->preSend();
		$this->tracker->keep();

		$details = $this->tracker->get_mail_details();
		$this->assertSame( $phpmailer->getLastMessageID(), $details['message_id'] );
		$this->assertMatchesRegularExpression( '/^<.+@.+>$/', $details['message_id'] );
		$this->assertIsInt( $details['duration_ms'] );
		$this->assertGreaterThanOrEqual( 15, $details['duration_ms'] );
	}

	public function test_it_has_no_message_id_when_the_email_was_never_built() {
		$this->tracker->inspect( $this->phpmailer_with_addresses() );

		$this->tracker->keep();

		$this->assertArrayNotHasKey( 'message_id', $this->tracker->get_mail_details() );
	}

	public function test_reset_forgets_the_mail_details() {
		$this->tracker->inspect( $this->phpmailer_with_addresses() );
		$this->tracker->keep();

		$this->tracker->reset();

		$this->assertSame( array(), $this->tracker->get_mail_details() );
	}

	public function test_a_new_email_does_not_see_the_details_of_the_previous_one() {
		$settings = new Settings( $this->registry, new Credentials() );
		$this->tracker->set_connection( 'default', $settings );
		$this->tracker->inspect( $this->phpmailer_with_addresses() );
		$this->tracker->keep();

		// The listener of the first email threw, so reset() never ran. Then another email starts.
		$this->tracker->set_connection( 'default', $settings );

		$this->assertSame( array(), $this->tracker->get_mail_details() );
	}

	public function test_an_email_sent_by_a_listener_does_not_replace_the_details_of_the_email_being_logged() {
		$settings = new Settings( $this->registry, new Credentials() );
		$this->tracker->set_connection( 'default', $settings );
		$this->tracker->inspect( $this->phpmailer_with_addresses() );
		$this->tracker->keep();

		// A listener of the first email sends another one.
		$other = $this->get_phpmailer();
		$other->setFrom( 'other@example.org', '', false );
		$other->addAddress( 'to@example.org' );
		$other->addCC( 'other-cc@example.org' );
		$this->tracker->set_connection( 'default', $settings );
		$this->tracker->inspect( $other );
		$this->tracker->keep();
		$this->assertSame( 'other-cc@example.org', $this->tracker->get_mail_details()['cc'] );
		$this->tracker->reset();

		$this->assertSame( 'Cc Person <cc@example.org>, cc2@example.org', $this->tracker->get_mail_details()['cc'] );
	}

	public function test_it_adds_the_addresses_phpmailer_only_resolves_while_building_the_email() {
		// Like an address with an internationalized domain, which PHPMailer queues until preSend().
		$phpmailer = new class( true ) extends PHPMailer\PHPMailer\PHPMailer {
			public function preSend() {
				$this->addCC( 'late@example.org' );

				return parent::preSend();
			}
		};
		$phpmailer->setFrom( 'from@example.org', '', false );
		$phpmailer->addAddress( 'to@example.org' );
		$phpmailer->addCC( 'early@example.org' );
		$phpmailer->Subject = 'Subject'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Body    = 'Body'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$this->tracker->inspect( $phpmailer );
		$this->assertSame( 'early@example.org', $this->tracker->get_mail_details()['cc'] );

		$phpmailer->preSend();
		$this->tracker->keep();

		$this->assertSame( 'early@example.org, late@example.org', $this->tracker->get_mail_details()['cc'] );
	}

	public function test_it_keeps_the_addresses_it_had_when_the_email_failed_before_it_was_built() {
		$this->tracker->inspect( $this->phpmailer_with_addresses() );

		$this->tracker->keep();

		$this->assertSame( 'Cc Person <cc@example.org>, cc2@example.org', $this->tracker->get_mail_details()['cc'] );
	}

	public function test_it_does_not_give_an_email_the_message_id_of_the_previous_one() {
		// WordPress sends every email with the same PHPMailer, so it still has the previous ID.
		$phpmailer = $this->phpmailer_with_addresses();
		$settings  = new Settings( $this->registry, new Credentials() );

		$this->tracker->set_connection( 'default', $settings );
		$this->tracker->inspect( $phpmailer );
		$phpmailer->preSend();
		$this->tracker->keep();
		$first_id = $this->tracker->get_mail_details()['message_id'];
		$this->tracker->reset();

		// The second email fails before PHPMailer builds it.
		$this->tracker->set_connection( 'default', $settings );
		$this->tracker->inspect( $phpmailer );
		$this->tracker->keep();

		$this->assertNotEmpty( $first_id );
		$this->assertArrayNotHasKey( 'message_id', $this->tracker->get_mail_details() );
	}

	public function test_it_gives_every_built_email_its_own_message_id() {
		$phpmailer = $this->phpmailer_with_addresses();
		$settings  = new Settings( $this->registry, new Credentials() );
		$ids       = array();

		foreach ( array( 1, 2 ) as $unused ) {
			$this->tracker->set_connection( 'default', $settings );
			$this->tracker->inspect( $phpmailer );
			$phpmailer->preSend();
			$this->tracker->keep();
			$ids[] = $this->tracker->get_mail_details()['message_id'];
			$this->tracker->reset();
		}

		$this->assertNotSame( $ids[0], $ids[1] );
	}
}
