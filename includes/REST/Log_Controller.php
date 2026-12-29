<?php
/**
 * Class WordPress\SMTP\REST\Log_Controller
 *
 * @package smtp
 */

namespace WordPress\SMTP\REST;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WordPress\SMTP\Connections;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Provider_Registry;

/**
 * Serves the email log to the admin screen.
 *
 * @since 1.4.0
 */
class Log_Controller {

	/**
	 * Namespace of the plugin routes.
	 *
	 * @since 1.4.0
	 */
	const REST_NAMESPACE = 'smtp/v1';

	/**
	 * Route of the log collection.
	 *
	 * @since 1.4.0
	 */
	const ROUTE = '/logs';

	/**
	 * Entries shown per page.
	 *
	 * @since 1.4.0
	 */
	const PER_PAGE = 20;

	/**
	 * Highest number of entries a request may ask for.
	 *
	 * @since 1.4.0
	 */
	const MAX_PER_PAGE = 100;

	/**
	 * Log repository.
	 *
	 * @since 1.4.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Provider registry.
	 *
	 * @since 1.4.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Connections, or null when the connection of each email is not shown.
	 *
	 * @since 1.4.0
	 * @var Connections|null
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Log_Repository    $repository  Log repository.
	 * @param Provider_Registry $registry    Provider registry.
	 * @param Connections|null  $connections Optional. Connections. Default null. The Connection
	 *                                       field is added when there is more than one.
	 */
	public function __construct( Log_Repository $repository, Provider_Registry $registry, ?Connections $connections = null ) {
		$this->repository  = $repository;
		$this->registry    = $registry;
		$this->connections = $connections;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.4.0
	 */
	public function add_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the log route.
	 *
	 * @since 1.4.0
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'page'     => array(
						'description' => __( 'Current page of the collection.', 'smtp' ),
						'type'        => 'integer',
						'default'     => 1,
						'minimum'     => 1,
					),
					'per_page' => array(
						'description' => __( 'Maximum number of entries returned.', 'smtp' ),
						'type'        => 'integer',
						'default'     => self::PER_PAGE,
						'minimum'     => 1,
						'maximum'     => self::MAX_PER_PAGE,
					),
					'status'   => array(
						'description' => __( 'Limit the result to sent or failed emails.', 'smtp' ),
						'type'        => 'string',
						'default'     => '',
						'enum'        => array( '', 'sent', 'failed' ),
					),
					'after'    => array(
						'description'       => __( 'Only entries from this day, in the site timezone.', 'smtp' ),
						'type'              => 'string',
						'validate_callback' => array( $this, 'validate_date' ),
					),
					'before'   => array(
						'description'       => __( 'Only entries until this day, in the site timezone.', 'smtp' ),
						'type'              => 'string',
						'validate_callback' => array( $this, 'validate_date' ),
					),
					'provider' => array(
						'description'       => __( 'Only entries delivered by this provider.', 'smtp' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'search'   => array(
						'description' => __( 'Limit the result to entries whose recipient, subject or error contains the text.', 'smtp' ),
						'type'        => 'string',
						'default'     => '',
					),
					'orderby'  => array(
						'description' => __( 'Column to sort the entries by.', 'smtp' ),
						'type'        => 'string',
						'default'     => 'created_at',
						'enum'        => array( 'created_at', 'status' ),
					),
					'order'    => array(
						'description' => __( 'Sort direction.', 'smtp' ),
						'type'        => 'string',
						'default'     => 'desc',
						'enum'        => array( 'asc', 'desc' ),
					),
				),
			)
		);
	}

	/**
	 * Returns whether the current user may read the log.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether the user has the capability.
	 */
	public function check_permission(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Validates a date range bound.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed $value Date in the Y-m-d format.
	 * @return true|\WP_Error Whether the date is valid.
	 */
	public function validate_date( $value ) {
		if ( null === $value || '' === $value ) {
			return true;
		}

		if ( ! is_string( $value ) || null === $this->parse_local_date( $value ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'Use a valid date in the YYYY-MM-DD format.', 'smtp' )
			);
		}

		return true;
	}

	/**
	 * Returns a page of the log.
	 *
	 * @since 1.4.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response Response.
	 */
	public function get_items( WP_REST_Request $request ): WP_REST_Response {
		$page     = max( 1, (int) $request['page'] );
		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) $request['per_page'] ) );
		// Not `sanitize_text_field()`: it would drop the address of `Name <email>`. Bound with prepare() in the query.
		$search = trim( wp_check_invalid_utf8( (string) $request['search'] ) );

		$args = array(
			'status'   => (string) $request['status'],
			'search'   => $search,
			'provider' => (string) $request['provider'],
			'after'    => $this->get_gmt_start( (string) $request['after'] ),
			'before'   => $this->get_gmt_end( (string) $request['before'] ),
		);

		$total = $this->repository->count( $args );

		$items = $this->repository->get_items(
			array_merge(
				$args,
				array(
					'orderby'  => (string) $request['orderby'],
					'order'    => (string) $request['order'],
					'per_page' => $per_page,
					'offset'   => ( $page - 1 ) * $per_page,
				)
			)
		);

		$response = array(
			'items'       => array_map( array( $this, 'prepare_item' ), $items ),
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $per_page ),
			'counts'      => $this->repository->get_status_counts( $args ),
			'providers'   => $this->get_provider_options(),
		);

		return rest_ensure_response( $response );
	}

	/**
	 * Converts the local start of a day to GMT.
	 *
	 * @since 1.4.0
	 *
	 * @param string $date Local date in the Y-m-d format.
	 * @return string GMT datetime, or an empty string when no valid date was given.
	 */
	private function get_gmt_start( string $date ): string {
		$local = $this->parse_local_date( $date );

		if ( ! $local ) {
			return '';
		}

		return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Converts the local end of a day, the next midnight, to GMT.
	 *
	 * Using the next local midnight keeps a whole day inclusive across daylight saving
	 * changes, where the day does not always last 24 hours.
	 *
	 * @since 1.4.0
	 *
	 * @param string $date Local date in the Y-m-d format.
	 * @return string GMT datetime, or an empty string when no valid date was given.
	 */
	private function get_gmt_end( string $date ): string {
		$local = $this->parse_local_date( $date );

		if ( ! $local ) {
			return '';
		}

		return $local->modify( 'tomorrow' )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Parses a local calendar day.
	 *
	 * @since 1.4.0
	 *
	 * @param string $date Date in the Y-m-d format.
	 * @return \DateTimeImmutable|null The date at local midnight, or null when invalid.
	 */
	private function parse_local_date( string $date ): ?\DateTimeImmutable {
		// createFromFormat() throws on a NUL byte.
		if ( '' === $date || false !== strpos( $date, "\0" ) ) {
			return null;
		}

		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );

		// createFromFormat rolls over dates like 2026-02-30, so the round trip has to match.
		if ( false === $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
			return null;
		}

		return $parsed;
	}

	/**
	 * Returns the providers that appear in the log, for the provider filter.
	 *
	 * @since 1.4.0
	 *
	 * @return array[] Options with `value` and `label`.
	 */
	private function get_provider_options(): array {
		$options = array();

		foreach ( $this->repository->get_providers() as $provider ) {
			$options[] = array(
				'value' => $provider,
				'label' => $this->get_provider_label( $provider ),
			);
		}

		return $options;
	}

	/**
	 * Returns a log entry in the shape the admin screen expects.
	 *
	 * @since 1.4.0
	 *
	 * @param array $item Log entry.
	 * @return array Prepared entry.
	 */
	private function prepare_item( array $item ): array {
		$created_at = (string) $item['created_at'];

		$prepared = array(
			'id'             => (int) $item['id'],
			// Local time: the admin screen shows and filters the dates in the site timezone.
			'date'           => get_date_from_gmt( $created_at, 'Y-m-d H:i:s' ),
			'date_formatted' => get_date_from_gmt( $created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			'recipient'      => (string) $item['recipient'],
			'subject'        => (string) $item['subject'],
			'status'         => (string) $item['status'],
			'status_label'   => 'sent' === $item['status'] ? __( 'Sent', 'smtp' ) : __( 'Failed', 'smtp' ),
			'error'          => (string) $item['error'],
			'provider'       => (string) $item['provider'],
			'provider_label' => $this->get_provider_label( (string) $item['provider'] ),
		);

		$prepared['connection_label'] = $this->get_connection_label( $item );

		return $prepared;
	}

	/**
	 * Returns the label of a logged provider.
	 *
	 * @since 1.4.0
	 *
	 * @param string $provider Logged provider: a provider slug, `default` or `other`.
	 * @return string Provider label.
	 */
	private function get_provider_label( string $provider ): string {
		if ( Delivery_Tracker::PROVIDER_DEFAULT === $provider ) {
			return __( 'WordPress default', 'smtp' );
		}

		if ( Delivery_Tracker::PROVIDER_OTHER === $provider ) {
			return __( 'Another plugin', 'smtp' );
		}

		$definition = $this->registry->get( $provider );

		return $definition ? (string) $definition['label'] : $provider;
	}

	/**
	 * Returns the name of the connection that sent an email.
	 *
	 * @since 1.4.0
	 *
	 * @param array $item Log entry.
	 * @return string Connection name, or a dash when no connection delivered the email.
	 */
	private function get_connection_label( array $item ): string {
		if ( ! $this->connections || ! $this->connections->has_extra() ) {
			return '';
		}

		$id = (string) ( $item['connection_id'] ?? '' );

		if ( '' !== $id ) {
			return $this->connections->get_label( $id );
		}

		// Entries of the default connection have no ID. Those that went through the WordPress mailer or
		// another plugin did not use a connection at all.
		$provider = (string) $item['provider'];
		if ( in_array( $provider, array( Delivery_Tracker::PROVIDER_DEFAULT, Delivery_Tracker::PROVIDER_OTHER ), true ) ) {
			return '—';
		}

		return $this->connections->get_label( Connections::DEFAULT_ID );
	}
}
