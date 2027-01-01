<?php
/**
 * Class WordPress\SMTP\Alerts\Alert_Dispatcher
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

use WordPress\SMTP\Connection_Errors;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Delivery_Tracker;

/**
 * Sends an alert to every active channel when an email fails, with throttling.
 *
 * The decision is made in the request where the email failed, the delivery happens in WP-Cron.
 * When the setting is on, the channels that reported a broken connection are also told once
 * when an email is sent through it again.
 *
 * @since 1.2.0
 */
class Alert_Dispatcher {

	/**
	 * Name of the option that stores the delivery state of each channel.
	 *
	 * @since 1.2.0
	 */
	const STATE_OPTION = 'smtp_alert_state';

	/**
	 * Default minimum number of seconds between two alerts on the same channel.
	 *
	 * @since 1.2.0
	 */
	const DEFAULT_THROTTLE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Name of the cron event that delivers an alert to one channel.
	 *
	 * @since 1.3.0
	 */
	const CRON_HOOK = 'smtp_send_alert';

	/**
	 * Alert settings.
	 *
	 * @since 1.2.0
	 * @var Alert_Settings
	 */
	private $settings;

	/**
	 * Delivery tracker, which knows the connection of the current email.
	 *
	 * @since 1.4.0
	 * @var Delivery_Tracker|null
	 */
	private $tracker;

	/**
	 * Connections, to name the one that works again.
	 *
	 * @since 1.4.0
	 * @var Connections|null
	 */
	private $connections;

	/**
	 * Whether alerts are being dispatched, to avoid loops if a channel triggers another failure.
	 *
	 * Shared by every instance, so no dispatcher reacts to a failure caused by another one.
	 *
	 * @since 1.2.0
	 * @var bool
	 */
	private static $dispatching = false;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Added the `$tracker` and `$connections` parameters.
	 *
	 * @param Alert_Settings        $settings    Alert settings.
	 * @param Delivery_Tracker|null $tracker     Optional. Delivery tracker. Without it, recoveries are not reported. Default null.
	 * @param Connections|null      $connections Optional. Connections. Default null, which names a connection by its ID.
	 */
	public function __construct( Alert_Settings $settings, ?Delivery_Tracker $tracker = null, ?Connections $connections = null ) {
		$this->settings    = $settings;
		$this->tracker     = $tracker;
		$this->connections = $connections;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.2.0
	 */
	public function add_hooks() {
		// After the logger, so the failed email is already in the log the alert links to.
		add_action( 'wp_mail_failed', array( $this, 'handle_failure' ), 20 );
		add_action( 'wp_mail_succeeded', array( $this, 'handle_success' ), 20 );
		add_action( self::CRON_HOOK, array( $this, 'deliver' ), 10, 2 );
		add_action( 'update_option_' . Alert_Settings::OPTION, array( $this, 'forget_broken_connections' ) );
	}

	/**
	 * Sends an alert for a failed email.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 The alert is delivered in the background.
	 *
	 * @param \WP_Error $error Error, as passed to `wp_mail_failed`.
	 */
	public function handle_failure( $error ) {
		if ( ! $error instanceof \WP_Error || self::$dispatching || ! $this->settings->is_enabled() ) {
			return;
		}

		$alert = Alert::from_mail_error( $error );

		/**
		 * Filters whether an alert is sent for a failed email, or for a connection that works again.
		 *
		 * @since 1.2.0
		 * @since 1.4.0 Also runs for recovery alerts, check `$alert->get_type()`.
		 *
		 * @param bool  $enabled Whether to send the alert. Default true.
		 * @param Alert $alert   Alert about to be sent.
		 */
		if ( ! apply_filters( 'smtp_alert_enabled', true, $alert ) ) {
			return;
		}

		$broken = $this->get_broken_connection( $error );

		self::$dispatching = true;

		try {
			foreach ( $this->settings->get_active_channels() as $channel ) {
				$this->dispatch( $channel, $alert, $broken );
			}
		} finally {
			self::$dispatching = false;
		}
	}

	/**
	 * Tells the channels that reported a broken connection that an email was sent through it.
	 *
	 * @since 1.4.0
	 */
	public function handle_success() {
		// The settings are autoloaded, the state is not: sites without this setting run no extra query.
		if ( self::$dispatching || null === $this->tracker || ! $this->settings->is_recovery_enabled() ) {
			return;
		}

		$connection = $this->tracker->get_connection_id();
		$waiting    = $this->get_channels_waiting_for( $connection );

		// An email delivered by another plugin says nothing about the connection.
		if ( array() === $waiting || Delivery_Tracker::PROVIDER_OTHER === $this->tracker->get_provider() ) {
			return;
		}

		// Read again, without the copy cached in this request: another email may have reported it already.
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$waiting = $this->get_channels_waiting_for( $connection );

		$delivered = array();
		foreach ( $waiting as $id ) {
			$state = $this->get_state( $id );

			if ( $state['broken'][ $connection ]['delivered'] ) {
				unset( $state['broken'][ $connection ] );
				$delivered[] = $id;
			} else {
				// The failure alert is still on its way: deliver() decides once it knows the result.
				$state['broken'][ $connection ]['recovered'] = time();
			}

			$this->save_state( $id, $state );
		}

		$this->report_recovery( $delivered, $connection, time() );
	}

	/**
	 * Schedules the alerts that tell that a connection works again.
	 *
	 * @since 1.4.0
	 *
	 * @param string[] $ids        IDs of the channels that delivered the failure alert.
	 * @param string   $connection Connection ID.
	 * @param int      $time       Unix timestamp of the email that was sent.
	 */
	private function report_recovery( array $ids, string $connection, int $time ) {
		if ( array() === $ids ) {
			return;
		}

		/** This filter is documented in includes/Alerts/Alert_Dispatcher.php */
		if ( ! apply_filters( 'smtp_alert_enabled', true, $this->get_recovery_alert( $connection, $time ) ) ) {
			return;
		}

		$was_dispatching   = self::$dispatching;
		self::$dispatching = true;

		try {
			foreach ( array_intersect_key( $this->settings->get_active_channels(), array_flip( $ids ) ) as $id => $channel ) {
				if ( $channel instanceof Recovery_Channel ) {
					$this->schedule(
						$id,
						array(
							'id'         => wp_generate_uuid4(),
							'type'       => Alert::TYPE_RECOVERY,
							'connection' => $connection,
							'time'       => $time,
						)
					);
				}
			}
		} finally {
			self::$dispatching = $was_dispatching;
		}
	}

	/**
	 * Forgets the broken connections when recovery alerts are switched off.
	 *
	 * Otherwise an old failure would be reported as solved after they are switched on again.
	 *
	 * @since 1.4.0
	 */
	public function forget_broken_connections() {
		$states = get_option( self::STATE_OPTION, array() );

		if ( $this->settings->is_recovery_enabled() || ! is_array( $states ) ) {
			return;
		}

		foreach ( array_keys( $states ) as $id ) {
			$state = $this->get_state( (string) $id );

			if ( array() !== $state['broken'] ) {
				$state['broken'] = array();
				$this->save_state( (string) $id, $state );
			}
		}
	}

	/**
	 * Delivers an alert to a channel and records the result.
	 *
	 * Nothing is sent when the channel was turned off since the alert was scheduled.
	 *
	 * @since 1.3.0
	 *
	 * @param string $channel_id Channel ID.
	 * @param array  $data       Alert data with `type`, `error`, `recipients`, `subject`, `failures`, `connection` and `time`.
	 */
	public function deliver( $channel_id, $data ) {
		$channels = $this->settings->get_active_channels();

		if ( ! isset( $channels[ $channel_id ] ) ) {
			return;
		}

		// An event scheduled with an older or broken payload may still be pending.
		$data = wp_parse_args(
			$data,
			array(
				'type'       => Alert::TYPE_FAILURE,
				'error'      => '',
				'recipients' => array(),
				'subject'    => '',
				'failures'   => 1,
				'connection' => '',
				'time'       => time(),
			)
		);

		$channel  = $channels[ $channel_id ];
		$recovery = Alert::TYPE_RECOVERY === $data['type'];
		$alert    = $recovery ? $this->get_recovery_alert( (string) $data['connection'], (int) $data['time'] ) : new Alert(
			Alert::TYPE_FAILURE,
			(string) $data['error'],
			(array) $data['recipients'],
			(string) $data['subject'],
			(int) $data['failures'],
			(int) $data['time']
		);

		// Already true when the alert is sent right away, from handle_failure().
		$was_dispatching   = self::$dispatching;
		self::$dispatching = true;

		try {
			$result = $channel->send( $alert, $this->settings->get_channel_values( $channel ) );
		} finally {
			self::$dispatching = $was_dispatching;
		}

		// Read again, without the copy cached in this request, to keep failures counted by other requests meanwhile.
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$state = $this->get_state( $channel_id );

		if ( is_wp_error( $result ) ) {
			$state['last_error']      = sanitize_text_field( $result->get_error_message() );
			$state['last_error_time'] = time();

			// Nobody received this alert, so the next one reports its failures too. When a part of the
			// recipients did receive it, counting them again would give those a wrong number. A recovery
			// alert reports no failure.
			$error_data = $result->get_error_data();
			if ( ! $recovery && ( ! is_array( $error_data ) || empty( $error_data['partial'] ) ) ) {
				$state['suppressed'] += $alert->get_failures();
			}
		} else {
			$state['last_error']      = '';
			$state['last_error_time'] = 0;
		}

		$connection = (string) $data['connection'];
		$recovered  = 0;

		if ( ! $recovery && isset( $state['broken'][ $connection ] ) ) {
			$recovered = $state['broken'][ $connection ]['recovered'];

			if ( ! is_wp_error( $result ) ) {
				$state['broken'][ $connection ]['delivered'] = true;
			}

			// Settled when it works again, or when the channel never told that it is broken and has nothing to take back.
			if ( $recovered || ! $state['broken'][ $connection ]['delivered'] ) {
				unset( $state['broken'][ $connection ] );
			}
		}

		$this->save_state( $channel_id, $state );

		if ( $recovered && ! is_wp_error( $result ) ) {
			$this->report_recovery( array( $channel_id ), $connection, $recovered );
		}
	}

	/**
	 * Sends a test alert to a channel, ignoring the switches and the throttling.
	 *
	 * @since 1.2.0
	 *
	 * @param Alert_Channel $channel Channel.
	 * @return true|\WP_Error True on success, an error otherwise.
	 */
	public function send_test( Alert_Channel $channel ) {
		$values = $this->settings->get_channel_values( $channel );

		if ( ! $channel->is_configured( $values ) ) {
			return new \WP_Error(
				'smtp_alert_channel_not_configured',
				/* translators: %s: channel name */
				sprintf( __( '%s is not configured yet. Save its settings first.', 'smtp' ), $channel->get_label() )
			);
		}

		return $channel->send( new Alert( Alert::TYPE_TEST ), $values );
	}

	/**
	 * Returns the delivery state of a channel.
	 *
	 * @since 1.2.0
	 *
	 * @param string $id Channel ID.
	 * @return array State with `last_sent`, `suppressed`, `last_error`, `last_error_time` and `broken`: the
	 *               connections with a failure alert that no recovery alert followed yet, by ID. `delivered` tells whether
	 *               the channel accepted the failure alert, `recovered` when an email was sent before that, or 0.
	 */
	public function get_state( string $id ): array {
		$states = get_option( self::STATE_OPTION, array() );
		$state  = is_array( $states ) && isset( $states[ $id ] ) && is_array( $states[ $id ] ) ? $states[ $id ] : array();

		return array(
			'last_sent'       => isset( $state['last_sent'] ) ? (int) $state['last_sent'] : 0,
			'suppressed'      => isset( $state['suppressed'] ) ? (int) $state['suppressed'] : 0,
			'last_error'      => isset( $state['last_error'] ) ? (string) $state['last_error'] : '',
			'last_error_time' => isset( $state['last_error_time'] ) ? (int) $state['last_error_time'] : 0,
			'broken'          => isset( $state['broken'] ) && is_array( $state['broken'] ) ? $state['broken'] : array(),
		);
	}

	/**
	 * Schedules an alert for a channel unless it is throttled.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Schedules the delivery instead of sending right away.
	 *
	 * @param Alert_Channel $channel Channel.
	 * @param Alert         $alert   Alert.
	 * @param string        $broken  ID of the connection that broke, empty when the failure says nothing about it.
	 */
	private function dispatch( Alert_Channel $channel, Alert $alert, string $broken ) {
		$id    = $channel->get_id();
		$state = $this->get_state( $id );
		$now   = $alert->get_time();

		/**
		 * Filters the minimum number of seconds between two alerts on the same channel.
		 *
		 * Failures in between are counted and reported with the next alert.
		 *
		 * @since 1.2.0
		 *
		 * @param int    $seconds    Seconds. Default 900 (15 minutes). `0` sends an alert for every failure.
		 * @param string $channel_id Channel ID.
		 */
		$throttle = (int) apply_filters( 'smtp_alert_throttle', self::DEFAULT_THROTTLE, $id );

		if ( $throttle > 0 && $state['last_sent'] > 0 && $now - $state['last_sent'] < $throttle ) {
			++$state['suppressed'];

			// It broke again before the failure alert was delivered, so the email sent in between no longer counts.
			if ( isset( $state['broken'][ $broken ] ) ) {
				$state['broken'][ $broken ]['recovered'] = 0;
			}

			$this->save_state( $id, $state );

			return;
		}

		// Channel secrets stay out of the data, which is stored in the `cron` option until the event runs.
		$data = array(
			// WordPress drops an event identical to a pending one.
			'id'         => wp_generate_uuid4(),
			'error'      => $alert->get_error(),
			'recipients' => $alert->get_recipients(),
			'subject'    => $alert->get_subject(),
			'failures'   => $state['suppressed'] + 1,
			'connection' => $broken,
			'time'       => $now,
		);

		// Saved before scheduling: the request can take seconds, and failures in the meantime must be
		// throttled, also when a channel accepts the alert for one recipient and rejects it for
		// another. This is best effort, without a lock two failures at the same moment can both send.
		$state['last_sent']  = $now;
		$state['suppressed'] = 0;

		if ( '' !== $broken && $channel instanceof Recovery_Channel ) {
			$state['broken'][ $broken ] = array(
				'delivered' => $state['broken'][ $broken ]['delivered'] ?? false,
				'recovered' => 0,
			);
		}

		$this->save_state( $id, $state );

		$this->schedule( $id, $data );
	}

	/**
	 * Schedules the delivery of an alert, or delivers it right away when it can not be scheduled.
	 *
	 * @since 1.4.0
	 *
	 * @param string $id   Channel ID.
	 * @param array  $data Alert data, see deliver().
	 */
	private function schedule( string $id, array $data ) {
		/**
		 * Filters whether an alert is delivered in the background, through WP-Cron.
		 *
		 * Return `false` on a site where WP-Cron does not run.
		 *
		 * @since 1.3.0
		 *
		 * @param bool   $background Whether to schedule the delivery. Default true.
		 * @param string $channel_id Channel ID.
		 */
		if ( apply_filters( 'smtp_alert_background', true, $id ) && true === wp_schedule_single_event( time(), self::CRON_HOOK, array( $id, $data ) ) ) {
			return;
		}

		$this->deliver( $id, $data );
	}

	/**
	 * Returns the connection a failure shows to be broken.
	 *
	 * @since 1.4.0
	 *
	 * @param \WP_Error $error Error, as passed to `wp_mail_failed`.
	 * @return string Connection ID. Empty when recoveries are not reported, or when the failure is about
	 *                the email itself or comes from another plugin.
	 */
	private function get_broken_connection( \WP_Error $error ): string {
		if ( null === $this->tracker || ! $this->settings->is_recovery_enabled() || ! Connection_Errors::is_mail_error( $error ) ) {
			return '';
		}

		return Delivery_Tracker::PROVIDER_OTHER === $this->tracker->get_provider() ? '' : $this->tracker->get_connection_id();
	}

	/**
	 * Returns the channels with a failure alert about a connection, delivered or still on its way.
	 *
	 * @since 1.4.0
	 *
	 * @param string $connection Connection ID.
	 * @return string[] Channel IDs.
	 */
	private function get_channels_waiting_for( string $connection ): array {
		$states = get_option( self::STATE_OPTION, array() );
		$ids    = array_map( 'strval', array_keys( is_array( $states ) ? $states : array() ) );

		return array_values(
			array_filter(
				$ids,
				function ( string $id ) use ( $connection ): bool {
					return isset( $this->get_state( $id )['broken'][ $connection ] );
				}
			)
		);
	}

	/**
	 * Builds the alert that tells that a connection works again.
	 *
	 * It leaves out the recipients and the subject of the email that was sent, which are not needed.
	 *
	 * @since 1.4.0
	 *
	 * @param string $connection Connection ID.
	 * @param int    $time       Optional. Unix timestamp of the event. Default now.
	 * @return Alert Recovery alert.
	 */
	private function get_recovery_alert( string $connection, int $time = 0 ): Alert {
		$label = $this->connections ? $this->connections->get_label( $connection ) : $connection;

		return new Alert( Alert::TYPE_RECOVERY, '', array(), '', 1, $time, $label );
	}

	/**
	 * Stores the delivery state of a channel.
	 *
	 * @since 1.2.0
	 *
	 * @param string $id    Channel ID.
	 * @param array  $state State.
	 */
	private function save_state( string $id, array $state ) {
		$states = get_option( self::STATE_OPTION, array() );
		if ( ! is_array( $states ) ) {
			$states = array();
		}

		$states[ $id ] = $state;

		update_option( self::STATE_OPTION, $states, false );
	}
}
