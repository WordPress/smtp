<?php
/**
 * Tests for the Mailer class.
 *
 * @package smtp
 */

use WordPress\SMTP\Connections;
use WordPress\SMTP\Credentials;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Mailer;
use WordPress\SMTP\Provider_Registry;
use WordPress\SMTP\Settings;
use WordPress\SMTP\Transport_PHPMailer;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;
use WordPress\SMTP\Test_Utils\Traits\With_PHPMailer;

class Mailer_Tests extends WP_UnitTestCase {
	use With_Log_Table;
	use With_PHPMailer;

	/**
	 * @var Mailer
	 */
	private $mailer;

	/**
	 * @var Delivery_Tracker
	 */
	private $tracker;

	public function set_up() {
		parent::set_up();

		$this->create_log_table();

		$registry      = new Provider_Registry();
		$settings      = new Settings( $registry, new Credentials() );
		$this->tracker = new Delivery_Tracker( $settings );
		$this->mailer  = new Mailer( $settings, $registry, $this->tracker );
	}

	private function configure( array $extra = array() ) {
		update_option(
			Settings::OPTION,
			array_merge(
				array(
					'provider' => 'smtp',
					'host'     => 'smtp.example.com',
					'auth'     => false,
				),
				$extra
			)
		);
	}

	private function default_from_email(): string {
		return 'wordpress@' . wp_parse_url( network_home_url(), PHP_URL_HOST );
	}

	public function test_add_hooks_registers_the_mail_hooks() {
		$mailer = $this->mailer;
		$mailer->add_hooks();

		$this->assertSame( PHP_INT_MAX, has_filter( 'wp_mail', array( $mailer, 'use_transport' ) ) );
		$this->assertSame( 10, has_action( 'phpmailer_init', array( $mailer, 'configure' ) ) );
		$this->assertSame( PHP_INT_MAX, has_filter( 'wp_mail_from', array( $mailer, 'filter_from_email' ) ) );
		$this->assertSame( PHP_INT_MAX, has_filter( 'wp_mail_from_name', array( $mailer, 'filter_from_name' ) ) );
	}

	public function test_configure_does_nothing_until_a_host_is_set() {
		$phpmailer = $this->get_phpmailer();

		$this->mailer->configure( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer );
		$this->assertSame( 'localhost', $phpmailer->Host );
	}

	public function test_configure_applies_the_provider_settings() {
		$this->configure(
			array(
				'port'       => 465,
				'encryption' => 'ssl',
				'auth'       => true,
				'username'   => 'user',
			)
		);
		( new Credentials() )->set( 'password', 'secret' );

		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );

		$this->assertSame( 'smtp', $phpmailer->Mailer );
		$this->assertSame( 'smtp.example.com', $phpmailer->Host );
		$this->assertSame( 465, $phpmailer->Port );
		$this->assertSame( 'ssl', $phpmailer->SMTPSecure );
		$this->assertSame( 'user', $phpmailer->Username );
		$this->assertSame( 'secret', $phpmailer->Password );
	}

	public function test_configure_does_nothing_until_sendlayer_has_its_credentials() {
		update_option(
			Settings::OPTION,
			array(
				'provider'           => 'sendlayer',
				'sendlayer_username' => 'user',
			)
		);

		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer );
		$this->assertSame( 'localhost', $phpmailer->Host );
	}

	public function test_configure_does_not_send_the_generic_smtp_credentials_to_sendlayer() {
		update_option(
			Settings::OPTION,
			array(
				'provider' => 'sendlayer',
				'host'     => 'smtp.example.com',
				'auth'     => true,
				'username' => 'other-user',
			)
		);
		( new Credentials() )->set( 'password', 'other-secret' );

		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer );
		$this->assertSame( 'localhost', $phpmailer->Host );
		$this->assertSame( '', $phpmailer->Username );
		$this->assertSame( '', $phpmailer->Password );
	}

	public function test_configure_applies_the_sendlayer_settings() {
		update_option(
			Settings::OPTION,
			array(
				'provider'           => 'sendlayer',
				'sendlayer_username' => 'user',
			)
		);
		( new Credentials() )->set( 'sendlayer_password', 'secret' );

		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );
		$this->tracker->inspect( $phpmailer );

		$this->assertSame( 'smtp', $phpmailer->Mailer );
		$this->assertSame( 'smtp.sendlayer.net', $phpmailer->Host );
		$this->assertSame( 587, $phpmailer->Port );
		$this->assertSame( 'tls', $phpmailer->SMTPSecure );
		$this->assertTrue( $phpmailer->SMTPAuth );
		$this->assertSame( 'user', $phpmailer->Username );
		$this->assertSame( 'secret', $phpmailer->Password );
		$this->assertSame( 'sendlayer', $this->tracker->get_provider() );
	}

	public function test_configure_tells_the_tracker_the_email_is_handled() {
		$this->configure();

		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );
		$this->tracker->inspect( $phpmailer );

		$this->assertSame( 'smtp', $this->tracker->get_provider() );
	}

	public function test_configure_sets_a_short_timeout() {
		$this->configure();

		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );

		$this->assertSame( 15, $phpmailer->Timeout );
		$this->assertSame( 15, $phpmailer->getSMTPInstance()->Timelimit, 'The wait for each reply must be limited too.' );
	}

	public function test_timeout_is_untouched_until_a_host_is_set() {
		$phpmailer = $this->get_phpmailer();
		$default   = $phpmailer->Timeout;

		$this->mailer->configure( $phpmailer );

		$this->assertSame( $default, $phpmailer->Timeout );
	}

	public function test_timeout_can_be_changed_with_a_filter() {
		$this->configure();

		$received = null;
		add_filter(
			'smtp_timeout',
			static function ( $timeout, $provider ) use ( &$received ) {
				$received = array( $timeout, $provider );

				return 30;
			},
			10,
			2
		);

		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );

		$this->assertSame( 30, $phpmailer->Timeout );
		$this->assertSame( 30, $phpmailer->getSMTPInstance()->Timelimit );
		$this->assertSame( array( 15, 'smtp' ), $received );
	}

	public function test_a_timeout_of_zero_keeps_the_phpmailer_default() {
		$this->configure();
		add_filter( 'smtp_timeout', '__return_zero' );

		$phpmailer = $this->get_phpmailer();
		$default   = $phpmailer->Timeout;
		$limit     = $phpmailer->getSMTPInstance()->Timelimit;
		$this->mailer->configure( $phpmailer );

		$this->assertSame( $default, $phpmailer->Timeout );
		$this->assertSame( $limit, $phpmailer->getSMTPInstance()->Timelimit );
	}

	public function test_configure_calls_the_provider_with_the_resolved_values() {
		$received = null;

		add_filter(
			'smtp_providers',
			static function ( $providers ) use ( &$received ) {
				$providers['custom'] = array(
					'label'     => 'Custom',
					'required'  => array( 'api_user' ),
					'fields'    => array(
						'api_user' => array( 'label' => 'API user' ),
					),
					'configure' => static function ( $phpmailer, $values ) use ( &$received ) {
						$received = $values;
					},
				);

				return $providers;
			}
		);
		update_option(
			Settings::OPTION,
			array(
				'provider' => 'custom',
				'api_user' => 'abc',
			)
		);

		$this->mailer->configure( $this->get_phpmailer() );

		$this->assertSame( array( 'api_user' => 'abc' ), $received );
	}

	private function configure_api_provider( bool $with_key = true ) {
		add_filter(
			'smtp_providers',
			static function ( $providers ) {
				$providers['api'] = array(
					'label'    => 'API',
					'required' => array( 'api_key' ),
					'fields'   => array(
						'api_key' => array(
							'label' => 'API key',
							'type'  => 'password',
						),
					),
					'send'     => '__return_true',
				);

				return $providers;
			}
		);
		update_option( Settings::OPTION, array( 'provider' => 'api' ) );

		if ( $with_key ) {
			( new Credentials() )->set( 'api_key', 'key-123' );
		}
	}

	public function test_use_transport_puts_the_transport_mailer_in_place() {
		$this->configure_api_provider();
		$GLOBALS['phpmailer'] = null;

		$atts = array( 'to' => 'to@example.org' );

		$this->assertSame( $atts, $this->mailer->use_transport( $atts ) );
		$this->assertInstanceOf( Transport_PHPMailer::class, $GLOBALS['phpmailer'] );
	}

	public function test_use_transport_replaces_the_default_phpmailer() {
		$this->configure_api_provider();
		$GLOBALS['phpmailer'] = $this->get_phpmailer();

		$this->mailer->use_transport( array() );

		$this->assertInstanceOf( Transport_PHPMailer::class, $GLOBALS['phpmailer'] );
	}

	public function test_use_transport_keeps_a_phpmailer_set_by_another_plugin() {
		$this->configure_api_provider();
		$this->get_phpmailer();
		$GLOBALS['phpmailer'] = new class( true ) extends \PHPMailer\PHPMailer\PHPMailer {};

		$this->mailer->use_transport( array() );

		$this->assertNotInstanceOf( Transport_PHPMailer::class, $GLOBALS['phpmailer'] );
	}

	public function test_use_transport_does_nothing_for_smtp_providers() {
		$this->configure();
		$GLOBALS['phpmailer'] = null;

		$this->mailer->use_transport( array() );

		$this->assertNull( $GLOBALS['phpmailer'] );
	}

	public function test_an_unconfigured_provider_sends_like_phpmailer() {
		$this->configure_api_provider( false );
		$GLOBALS['phpmailer'] = null;

		$this->mailer->use_transport( array() );
		$this->mailer->configure( $GLOBALS['phpmailer'] );

		$transport = new ReflectionProperty( Transport_PHPMailer::class, 'transport' );
		$transport->setAccessible( true );
		$this->assertNull( $transport->getValue( $GLOBALS['phpmailer'] ), 'Another wp_mail callback may still pick a configured provider.' );
		$this->assertSame( 'mail', $GLOBALS['phpmailer']->Mailer );
	}

	public function test_configure_sets_the_transport_and_tells_the_tracker() {
		$this->configure_api_provider();
		$this->get_phpmailer();

		$phpmailer = new Transport_PHPMailer( true );
		$phpmailer->setFrom( 'wordpress@example.org' );
		$phpmailer->addAddress( 'to@example.org' );
		$phpmailer->Body = 'Body';

		$this->mailer->configure( $phpmailer );
		$this->tracker->inspect( $phpmailer );

		$this->assertSame( 'mail', $phpmailer->Mailer, 'An API provider must not switch PHPMailer to SMTP.' );
		$this->assertSame( 'api', $this->tracker->get_provider() );
		$this->assertTrue( $phpmailer->send() );
	}

	public function test_use_transport_replaces_phpmailer_while_an_smtp_provider_is_active() {
		$this->configure_api_provider();
		$this->configure();
		$GLOBALS['phpmailer'] = null;

		$this->mailer->use_transport( array() );

		$this->assertInstanceOf( Transport_PHPMailer::class, $GLOBALS['phpmailer'], 'Another wp_mail callback may still pick the API provider.' );
	}

	public function test_use_transport_keeps_phpmailer_when_no_connection_uses_the_google_provider() {
		$this->configure();
		$GLOBALS['phpmailer'] = null;

		$this->mailer->use_transport( array() );

		$this->assertNull( $GLOBALS['phpmailer'], 'Sites that only send through SMTP must keep the PHPMailer of WordPress.' );
	}

	public function test_use_transport_replaces_phpmailer_when_a_connection_uses_the_google_provider() {
		$this->configure();
		( new Connections( new Provider_Registry(), new Credentials(), new Settings( new Provider_Registry(), new Credentials() ) ) )->save(
			'newsletter',
			'Newsletter',
			array( 'provider' => 'google' )
		);
		$GLOBALS['phpmailer'] = null;

		$this->mailer_with_connections()->use_transport( array() );

		$this->assertInstanceOf( Transport_PHPMailer::class, $GLOBALS['phpmailer'], 'Another wp_mail callback may still pick the Google connection.' );
	}

	public function test_use_transport_replaces_phpmailer_when_the_default_connection_uses_google() {
		$this->configure( array( 'provider' => 'google' ) );
		$GLOBALS['phpmailer'] = null;

		$this->mailer->use_transport( array() );

		$this->assertInstanceOf( Transport_PHPMailer::class, $GLOBALS['phpmailer'] );
	}

	public function test_use_transport_validates_addresses_with_is_email() {
		$this->configure_api_provider();
		$GLOBALS['phpmailer'] = null;

		add_filter( 'is_email', '__return_false' );
		$this->mailer->use_transport( array() );

		$validator = $GLOBALS['phpmailer']::$validator;
		$this->assertFalse( $validator( 'to@example.org' ) );
	}

	public function test_from_email_is_untouched_when_not_configured() {
		update_option( Settings::OPTION, array( 'from_email' => 'team@example.com' ) );

		$this->assertSame( 'someone@else.com', $this->mailer->filter_from_email( 'someone@else.com' ) );
		$this->assertSame( $this->default_from_email(), $this->mailer->filter_from_email( $this->default_from_email() ) );
	}

	public function test_from_email_replaces_the_wordpress_default() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );

		$this->assertSame( 'team@example.com', $this->mailer->filter_from_email( $this->default_from_email() ) );
	}

	public function test_from_email_keeps_an_address_set_by_someone_else() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );

		$this->assertSame( 'someone@else.com', $this->mailer->filter_from_email( 'someone@else.com' ) );
	}

	public function test_force_from_email_overrides_any_address() {
		$this->configure(
			array(
				'from_email'       => 'team@example.com',
				'force_from_email' => true,
			)
		);

		$this->assertSame( 'team@example.com', $this->mailer->filter_from_email( 'someone@else.com' ) );
	}

	public function test_from_email_is_untouched_when_empty_or_invalid() {
		$this->configure( array( 'from_email' => '' ) );
		$this->assertSame( 'someone@else.com', $this->mailer->filter_from_email( 'someone@else.com' ) );

		$this->configure(
			array(
				'from_email'       => 'not-an-email',
				'force_from_email' => true,
			)
		);
		$this->assertSame( 'someone@else.com', $this->mailer->filter_from_email( 'someone@else.com' ) );
	}

	public function test_from_name_is_untouched_when_not_configured() {
		update_option( Settings::OPTION, array( 'from_name' => 'Team' ) );

		$this->assertSame( 'WordPress', $this->mailer->filter_from_name( 'WordPress' ) );
	}

	public function test_from_name_replaces_the_wordpress_default() {
		$this->configure( array( 'from_name' => 'Team' ) );

		$this->assertSame( 'Team', $this->mailer->filter_from_name( 'WordPress' ) );
	}

	public function test_from_name_keeps_a_name_set_by_someone_else() {
		$this->configure( array( 'from_name' => 'Team' ) );

		$this->assertSame( 'Other', $this->mailer->filter_from_name( 'Other' ) );
	}

	public function test_force_from_name_overrides_any_name() {
		$this->configure(
			array(
				'from_name'       => 'Team',
				'force_from_name' => true,
			)
		);

		$this->assertSame( 'Team', $this->mailer->filter_from_name( 'Other' ) );
	}

	public function test_from_name_is_untouched_when_empty() {
		$this->configure(
			array(
				'from_name'       => '',
				'force_from_name' => true,
			)
		);

		$this->assertSame( 'Other', $this->mailer->filter_from_name( 'Other' ) );
	}

	public function test_wp_mail_uses_the_configured_transport_and_sender() {
		$this->configure(
			array(
				'from_email' => 'team@example.com',
				'from_name'  => 'Team',
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$mailer = tests_retrieve_phpmailer_instance();

		$this->assertSame( 'smtp', $mailer->Mailer );
		$this->assertSame( 'smtp.example.com', $mailer->Host );
		$this->assertSame( 'team@example.com', $mailer->From );
		$this->assertSame( 'Team', $mailer->FromName );
	}

	public function test_force_from_email_alone_keeps_the_name() {
		$this->configure(
			array(
				'from_email'       => 'team@example.com',
				'from_name'        => 'Team',
				'force_from_email' => true,
			)
		);

		$this->assertSame( 'team@example.com', $this->mailer->filter_from_email( 'someone@else.com' ) );
		$this->assertSame( 'Other', $this->mailer->filter_from_name( 'Other' ) );
	}

	public function test_force_from_name_alone_keeps_the_address() {
		$this->configure(
			array(
				'from_email'      => 'team@example.com',
				'from_name'       => 'Team',
				'force_from_name' => true,
			)
		);

		$this->assertSame( 'someone@else.com', $this->mailer->filter_from_email( 'someone@else.com' ) );
		$this->assertSame( 'Team', $this->mailer->filter_from_name( 'Other' ) );
	}

	public function test_return_path_uses_the_from_email_by_default() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( 'team@example.com', tests_retrieve_phpmailer_instance()->Sender );
	}

	public function test_return_path_is_not_set_when_off() {
		reset_phpmailer_instance();

		$this->configure(
			array(
				'from_email'  => 'team@example.com',
				'return_path' => false,
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( '', tests_retrieve_phpmailer_instance()->Sender );
	}

	public function test_return_path_of_the_previous_email_is_not_kept() {
		reset_phpmailer_instance();
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->settings_update( array( 'return_path' => false ) );
		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( '', tests_retrieve_phpmailer_instance()->Sender );
	}

	public function test_return_path_of_the_previous_email_is_not_kept_when_no_longer_configured() {
		reset_phpmailer_instance();
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->settings_update( array( 'host' => '' ) );
		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'From: someone@example.org' ) );

		$this->assertSame( '', tests_retrieve_phpmailer_instance()->Sender );
	}

	public function test_return_path_set_by_another_plugin_is_kept_when_off() {
		reset_phpmailer_instance();
		$this->configure(
			array(
				'from_email'  => 'team@example.com',
				'return_path' => false,
			)
		);
		$set_sender = static function ( $phpmailer ) {
			$phpmailer->Sender = 'bounces@example.com'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};
		add_action( 'phpmailer_init', $set_sender, 5 );

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		remove_action( 'phpmailer_init', $set_sender, 5 );
		$this->assertSame( 'bounces@example.com', tests_retrieve_phpmailer_instance()->Sender );
	}

	private function settings_update( array $values ) {
		update_option( Settings::OPTION, array_merge( get_option( Settings::OPTION ), $values ) );
	}

	public function test_return_path_is_not_set_until_configured() {
		reset_phpmailer_instance();

		update_option( Settings::OPTION, array( 'from_email' => 'team@example.com' ) );

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( '', tests_retrieve_phpmailer_instance()->Sender );
	}

	// The test site runs on localhost, which makes the WordPress default From address invalid.
	private function configure_with_from( array $extra = array() ) {
		$this->configure( array_merge( array( 'from_email' => 'team@example.com' ), $extra ) );
	}

	private function reply_tos(): array {
		return array_column( tests_retrieve_phpmailer_instance()->getReplyToAddresses(), 0 );
	}

	public function test_no_reply_to_is_added_by_default() {
		$this->configure_with_from();

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( array(), $this->reply_tos() );
	}

	public function test_default_reply_to_is_used_when_the_email_has_none() {
		$this->configure_with_from( array( 'reply_to' => 'help@example.com' ) );

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( array( 'help@example.com' ), $this->reply_tos() );
	}

	public function test_reply_to_of_the_email_wins_over_the_default() {
		$this->configure_with_from( array( 'reply_to' => 'help@example.com' ) );

		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'Reply-To: visitor@example.org' ) );

		$this->assertSame( array( 'visitor@example.org' ), $this->reply_tos() );
	}

	public function test_forced_reply_to_replaces_the_reply_to_of_the_email() {
		$this->configure_with_from(
			array(
				'reply_to'       => 'help@example.com',
				'force_reply_to' => true,
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'Reply-To: visitor@example.org' ) );

		$this->assertSame( array( 'help@example.com' ), $this->reply_tos() );
	}

	public function test_force_reply_to_without_an_address_keeps_the_reply_to_of_the_email() {
		$this->configure_with_from( array( 'force_reply_to' => true ) );

		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'Reply-To: visitor@example.org' ) );

		$this->assertSame( array( 'visitor@example.org' ), $this->reply_tos() );
	}

	public function test_original_sender_becomes_reply_to_when_the_from_email_is_forced() {
		$this->configure(
			array(
				'from_email'       => 'team@example.com',
				'force_from_email' => true,
				'reply_to_sender'  => true,
				'reply_to'         => 'help@example.com',
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'From: Visitor <visitor@example.org>' ) );

		$this->assertSame( 'team@example.com', tests_retrieve_phpmailer_instance()->From );
		$this->assertSame( array( 'visitor@example.org' ), $this->reply_tos() );
	}

	public function test_reply_to_of_the_email_wins_over_the_original_sender() {
		$this->configure(
			array(
				'from_email'       => 'team@example.com',
				'force_from_email' => true,
				'reply_to_sender'  => true,
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'From: visitor@example.org', 'Reply-To: other@example.org' ) );

		$this->assertSame( array( 'other@example.org' ), $this->reply_tos() );
	}

	public function test_original_sender_is_ignored_when_the_option_is_off() {
		$this->configure(
			array(
				'from_email'       => 'team@example.com',
				'force_from_email' => true,
				'reply_to'         => 'help@example.com',
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'From: visitor@example.org' ) );

		$this->assertSame( array( 'help@example.com' ), $this->reply_tos() );
	}

	public function test_wordpress_default_address_never_becomes_reply_to() {
		$this->configure(
			array(
				'from_email'       => 'team@example.com',
				'force_from_email' => true,
				'reply_to_sender'  => true,
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( array(), $this->reply_tos() );
	}

	public function test_original_sender_is_not_kept_for_the_next_email() {
		$this->configure(
			array(
				'from_email'       => 'team@example.com',
				'force_from_email' => true,
				'reply_to_sender'  => true,
			)
		);

		wp_mail( 'to@example.org', 'Subject', 'Body', array( 'From: visitor@example.org' ) );
		wp_mail( 'to@example.org', 'Subject', 'Body' );

		$this->assertSame( array(), $this->reply_tos() );
	}

	private function add_connection( string $id = 'sponsors' ) {
		( new Connections( new Provider_Registry(), new Credentials(), new Settings( new Provider_Registry(), new Credentials() ) ) )->save(
			$id,
			'Sponsors',
			array(
				'provider'   => 'smtp',
				'host'       => 'smtp.sponsors.example',
				'port'       => 2525,
				'auth'       => '1',
				'username'   => 'sponsors-user',
				'password'   => 'sponsors-secret',
				'from_email' => 'sponsors@example.org',
				'from_name'  => 'Sponsors team',
			)
		);
	}

	private function mailer_with_connections(): Mailer {
		$registry    = new Provider_Registry();
		$credentials = new Credentials();
		$settings    = new Settings( $registry, $credentials );
		$mailer      = new Mailer( $settings, $registry, $this->tracker, new Connections( $registry, $credentials, $settings ) );
		$mailer->add_hooks();

		return $mailer;
	}

	public function test_add_hooks_registers_the_connection_hooks() {
		$mailer = $this->mailer;
		$mailer->add_hooks();

		$this->assertSame( PHP_INT_MAX, has_filter( 'wp_mail', array( $mailer, 'select_connection' ) ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'wp_mail_succeeded', array( $mailer, 'reset_connection' ) ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'wp_mail_failed', array( $mailer, 'reset_connection' ) ) );
	}

	public function test_select_connection_returns_the_email_data_unchanged() {
		$args = array( 'to' => 'a@example.org' );

		$this->assertSame( $args, $this->mailer->select_connection( $args ) );
	}

	public function test_without_connections_the_default_settings_are_used() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );

		$this->mailer->select_connection( array() );
		$phpmailer = $this->get_phpmailer();
		$this->mailer->configure( $phpmailer );

		$this->assertSame( 'smtp.example.com', $phpmailer->Host );
	}

	public function test_a_selected_connection_configures_phpmailer_and_the_sender() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		add_filter(
			'smtp_connection_for_email',
			static function () {
				return 'sponsors';
			}
		);
		$this->mailer_with_connections();

		wp_mail( 'to@example.org', 'Subject', 'Message' );

		$phpmailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'smtp.sponsors.example', $phpmailer->Host );
		$this->assertSame( 2525, $phpmailer->Port );
		$this->assertSame( 'sponsors-user', $phpmailer->Username );
		$this->assertSame( 'sponsors-secret', $phpmailer->Password );
		$this->assertSame( 'sponsors@example.org', $phpmailer->From );
		$this->assertSame( 'Sponsors team', $phpmailer->FromName );
	}

	public function test_the_sender_options_of_the_selected_connection_are_used() {
		reset_phpmailer_instance();
		$this->configure(
			array(
				'from_email' => 'team@example.com',
				'reply_to'   => 'help@example.com',
			)
		);
		// Saved without Return-Path and Reply-To, unlike the default connection.
		$this->add_connection();
		add_filter(
			'smtp_connection_for_email',
			static function () {
				return 'sponsors';
			}
		);
		$this->mailer_with_connections();

		wp_mail( 'to@example.org', 'Subject', 'Message' );

		$phpmailer = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'sponsors@example.org', $phpmailer->From );
		$this->assertSame( '', $phpmailer->Sender );
		$this->assertSame( array(), $this->reply_tos() );
	}

	public function test_the_default_connection_is_used_when_none_is_selected() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		$this->mailer_with_connections();

		wp_mail( 'to@example.org', 'Subject', 'Message' );

		$this->assertSame( 'smtp.example.com', tests_retrieve_phpmailer_instance()->Host );
	}

	public function test_the_connection_is_not_kept_for_the_next_email() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		$select = static function () {
			return 'sponsors';
		};
		add_filter( 'smtp_connection_for_email', $select );
		$this->mailer_with_connections();

		wp_mail( 'to@example.org', 'Subject', 'Message' );
		remove_filter( 'smtp_connection_for_email', $select );
		reset_phpmailer_instance();
		wp_mail( 'to@example.org', 'Subject', 'Message' );

		$this->assertSame( 'smtp.example.com', tests_retrieve_phpmailer_instance()->Host );
	}

	public function test_an_unknown_connection_falls_back_to_the_default_one() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		add_filter(
			'smtp_connection_for_email',
			static function () {
				return 'missing';
			}
		);
		$this->mailer_with_connections();

		wp_mail( 'to@example.org', 'Subject', 'Message' );

		$this->assertSame( 'smtp.example.com', tests_retrieve_phpmailer_instance()->Host );
	}

	public function test_the_log_credits_the_connection_that_sent_the_email() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		add_filter(
			'smtp_connection_for_email',
			static function () {
				return 'sponsors';
			}
		);

		wp_mail( 'to@example.org', 'Subject', 'Message' );

		$entries = $this->get_logged_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'smtp', $entries[0]['provider'] );
		$this->assertSame( 'sponsors', $entries[0]['connection_id'] );
	}

	public function test_an_email_sent_by_a_listener_does_not_change_the_log_of_the_current_email() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		add_filter(
			'smtp_connection_for_email',
			static function ( $connection_id, $mail_data ) {
				return 'Outer' === $mail_data['subject'] ? 'sponsors' : $connection_id;
			},
			10,
			2
		);
		add_action(
			'wp_mail_succeeded',
			static function ( $mail_data ) {
				if ( 'Outer' === $mail_data['subject'] ) {
					wp_mail( 'ops@example.org', 'Nested', 'Message' );
				}
			},
			5
		);

		wp_mail( 'to@example.org', 'Outer', 'Message' );

		$entries = array_column( $this->get_logged_entries(), null, 'subject' );
		$this->assertCount( 2, $entries );
		$this->assertSame( 'smtp', $entries['Outer']['provider'] );
		$this->assertSame( 'sponsors', $entries['Outer']['connection_id'] );
		$this->assertSame( 'smtp', $entries['Nested']['provider'] );
		$this->assertSame( '', $entries['Nested']['connection_id'] );
	}

	public function test_wp_smtp_mail_does_not_change_the_connection_of_emails_sent_by_listeners() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		add_action(
			'wp_mail_succeeded',
			static function ( $mail_data ) {
				if ( 'Outer' === $mail_data['subject'] ) {
					wp_mail( 'ops@example.org', 'Nested', 'Message' );
				}
			},
			5
		);

		wp_smtp_mail( 'sponsors', 'to@example.org', 'Outer', 'Message' );

		$entries = array_column( $this->get_logged_entries(), null, 'subject' );
		$this->assertSame( 'sponsors', $entries['Outer']['connection_id'] );
		$this->assertSame( '', $entries['Nested']['connection_id'] );
	}

	public function test_wp_smtp_mail_sends_through_the_given_connection() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		$this->mailer_with_connections();

		$sent = wp_smtp_mail( 'sponsors', 'to@example.org', 'Subject', 'Message' );

		$this->assertTrue( $sent );
		$this->assertSame( 'smtp.sponsors.example', tests_retrieve_phpmailer_instance()->Host );
	}

	public function test_wp_smtp_mail_does_not_change_the_connection_of_later_emails() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection();
		$this->mailer_with_connections();

		wp_smtp_mail( 'sponsors', 'to@example.org', 'Subject', 'Message' );
		reset_phpmailer_instance();
		wp_mail( 'to@example.org', 'Subject', 'Message' );

		$this->assertFalse( has_filter( 'smtp_connection_for_email' ) );
		$this->assertSame( 'smtp.example.com', tests_retrieve_phpmailer_instance()->Host );
	}

	public function test_wp_smtp_mail_wins_over_the_filter_of_other_code() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->add_connection( 'sponsors' );
		$this->add_connection( 'volunteers' );
		add_filter(
			'smtp_connection_for_email',
			static function () {
				return 'volunteers';
			}
		);
		$this->mailer_with_connections();

		wp_smtp_mail( 'sponsors', 'to@example.org', 'Subject', 'Message' );

		$this->assertSame( 'smtp.sponsors.example', tests_retrieve_phpmailer_instance()->Host );
	}

	public function test_wp_smtp_mail_with_an_unknown_connection_uses_the_default_one() {
		$this->configure( array( 'from_email' => 'team@example.com' ) );
		$this->mailer_with_connections();

		$this->assertTrue( wp_smtp_mail( 'missing', 'to@example.org', 'Subject', 'Message' ) );
		$this->assertSame( 'smtp.example.com', tests_retrieve_phpmailer_instance()->Host );
	}
}
