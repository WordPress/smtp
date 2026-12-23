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
use WordPress\SMTP\Error_Hints;
use WordPress\SMTP\Initiator;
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
	 * Turns the stored source of an email into a label.
	 *
	 * @since 1.4.0
	 * @var Initiator
	 */
	private $initiator;

	/**
	 * Labels of the sources already looked up in this request, by key.
	 *
	 * @since 1.4.0
	 * @var string[]
	 */
	private $initiator_labels = array();

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Log_Repository    $repository  Log repository.
	 * @param Provider_Registry $registry    Provider registry.
	 * @param Connections|null  $connections Optional. Connections. Default null. The Connection
	 *                                       field is added when there is more than one.
	 * @param Initiator|null    $initiator   Optional. Turns the stored source of an email into a label.
	 */
	public function __construct( Log_Repository $repository, Provider_Registry $registry, ?Connections $connections = null, ?Initiator $initiator = null ) {
		$this->repository  = $repository;
		$this->registry    = $registry;
		$this->connections = $connections;
		$this->initiator   = $initiator ?? new Initiator();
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
		$status   = (string) $request['status'];

		$args  = array( 'status' => $status );
		$total = $this->repository->count( $args );

		$items = $this->repository->get_items(
			array_merge(
				$args,
				array(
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
		);

		return rest_ensure_response( $response );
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
			'hint'           => 'failed' === $item['status'] ? Error_Hints::get_for_error( (string) $item['error'] ) : '',
			'provider'       => (string) $item['provider'],
			'provider_label' => $this->get_provider_label( (string) $item['provider'] ),
			// Details logged since schema version 3. Older entries, and emails that never reached PHPMailer, have none.
			'cc'             => (string) ( $item['cc'] ?? '' ),
			'bcc'            => (string) ( $item['bcc'] ?? '' ),
			'reply_to'       => (string) ( $item['reply_to'] ?? '' ),
			'from_address'   => (string) ( $item['from_address'] ?? '' ),
			'content_type'   => (string) ( $item['content_type'] ?? '' ),
			'message_id'     => (string) ( $item['message_id'] ?? '' ),
			'duration_ms'    => isset( $item['duration_ms'] ) ? (int) $item['duration_ms'] : null,
			// What sent the email, shown as Source. Entries logged before it was recorded have none.
			'initiator'      => (string) ( $item['initiator'] ?? '' ),
		);

		$prepared['initiator_label'] = $this->get_initiator_label( $prepared['initiator'] );

		$prepared['connection_label'] = $this->get_connection_label( $item );

		return $prepared;
	}

	/**
	 * Returns the label of a stored source, looking each one up once per request.
	 *
	 * @since 1.4.0
	 *
	 * @param string $key Source key.
	 * @return string Label, or an empty string when no source was stored.
	 */
	private function get_initiator_label( string $key ): string {
		if ( ! isset( $this->initiator_labels[ $key ] ) ) {
			$this->initiator_labels[ $key ] = $this->initiator->get_label( $key );
		}

		return $this->initiator_labels[ $key ];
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
