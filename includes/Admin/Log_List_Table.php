<?php
/**
 * Class WordPress\SMTP\Admin\Log_List_Table
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Connections;
use WordPress\SMTP\Delivery_Tracker;
use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Logger;
use WordPress\SMTP\Provider_Registry;

/**
 * Lists the email log.
 *
 * @since 1.2.0
 */
class Log_List_Table extends \WP_List_Table {

	/**
	 * Entries shown per page.
	 *
	 * @since 1.2.0
	 */
	const PER_PAGE = 20;

	/**
	 * Log repository.
	 *
	 * @since 1.2.0
	 * @var Log_Repository
	 */
	protected $repository;

	/**
	 * Provider registry.
	 *
	 * @since 1.2.0
	 * @var Provider_Registry
	 */
	private $registry;

	/**
	 * Connections, or null when the connection of each email is not shown.
	 *
	 * @since 1.3.0
	 * @var Connections|null
	 */
	private $connections;

	/**
	 * Constructor.
	 *
	 * @since 1.2.0
	 *
	 * @param Log_Repository    $repository  Log repository.
	 * @param Provider_Registry $registry    Provider registry.
	 * @param Connections|null  $connections Optional. Connections. Default null. The Connection column is shown when there is more than one.
	 */
	public function __construct( Log_Repository $repository, Provider_Registry $registry, ?Connections $connections = null ) {
		parent::__construct(
			array(
				'singular' => 'email',
				'plural'   => 'emails',
				'ajax'     => false,
			)
		);

		$this->repository  = $repository;
		$this->registry    = $registry;
		$this->connections = $connections;
	}

	/**
	 * Returns the table columns.
	 *
	 * @since 1.2.0
	 *
	 * @return string[] Column labels keyed by column slug.
	 */
	public function get_columns() {
		$columns = array(
			'cb'         => '<input type="checkbox" />',
			'created_at' => __( 'Date', 'smtp' ),
			'recipient'  => __( 'To', 'smtp' ),
			'subject'    => __( 'Subject', 'smtp' ),
			'status'     => __( 'Status', 'smtp' ),
			'error'      => __( 'Error', 'smtp' ),
			'provider'   => __( 'Provider', 'smtp' ),
		);

		// Single connection sites keep the table they always had.
		if ( $this->connections && $this->connections->has_extra() ) {
			$columns['connection'] = __( 'Connection', 'smtp' );
		}

		return $columns;
	}

	/**
	 * Returns the sortable columns.
	 *
	 * @since 1.4.0
	 *
	 * @return array[] Sortable column settings keyed by column slug.
	 */
	protected function get_sortable_columns() {
		return array(
			'created_at' => array( 'created_at', true, '', __( 'Date', 'smtp' ), 'desc' ),
			'status'     => array( 'status', false, '', __( 'Status', 'smtp' ) ),
		);
	}

	/**
	 * Returns the bulk actions.
	 *
	 * @since 1.3.0
	 *
	 * @return string[] Labels keyed by action.
	 */
	protected function get_bulk_actions() {
		return array(
			'delete' => __( 'Delete', 'smtp' ),
		);
	}

	/**
	 * Renders the checkbox of an entry.
	 *
	 * @since 1.3.0
	 *
	 * @param array $item Log entry.
	 * @return string Checkbox.
	 */
	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="email[]" value="%d" />', (int) $item['id'] );
	}

	/**
	 * Renders the date, with the Delete row action.
	 *
	 * @since 1.3.0
	 *
	 * @param array $item Log entry.
	 * @return string Column content.
	 */
	protected function column_created_at( $item ) {
		$local = get_date_from_gmt( $item['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		$actions = array(
			'delete' => sprintf(
				'<a href="%1$s" class="submitdelete">%2$s</a>',
				esc_url( Log_Actions::get_delete_url( (int) $item['id'] ) ),
				esc_html__( 'Delete', 'smtp' )
			),
		);

		return esc_html( $local ) . $this->row_actions( $actions );
	}

	/**
	 * Renders the Clear log button above the table.
	 *
	 * @since 1.3.0
	 *
	 * @param string $which `top` or `bottom`.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which || ! $this->has_items() ) {
			return;
		}

		printf(
			'<input type="submit" name="%1$s" class="button" value="%2$s" data-confirm="%3$s" onclick="return confirm(this.dataset.confirm);" />',
			esc_attr( Log_Actions::CLEAR_ACTION ),
			esc_attr__( 'Clear log', 'smtp' ),
			esc_attr__( 'Delete every entry of the email log? This can not be undone.', 'smtp' )
		);
	}

	/**
	 * Returns the status filter links.
	 *
	 * @since 1.2.0
	 *
	 * @return string[] Links keyed by status.
	 */
	protected function get_views() {
		$current = $this->get_current_status();
		$base    = Admin_Page::get_url( 'log' );

		// A chosen sort order stays when the filter changes. The page number does not.
		if ( $this->get_current_orderby() === $this->get_query_value( 'orderby' ) ) {
			$base = add_query_arg(
				array(
					'orderby' => $this->get_current_orderby(),
					'order'   => $this->get_current_order(),
				),
				$base
			);
		}

		$statuses = array(
			''       => __( 'All', 'smtp' ),
			'sent'   => __( 'Sent', 'smtp' ),
			'failed' => __( 'Failed', 'smtp' ),
			'paused' => __( 'Paused', 'smtp' ),
		);

		$views = array();
		foreach ( $statuses as $status => $label ) {
			$views[ '' === $status ? 'all' : $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
				esc_url( '' === $status ? $base : add_query_arg( 'status', $status, $base ) ),
				$status === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$this->repository->count( array( 'status' => $status ) )
			);
		}

		return $views;
	}

	/**
	 * Loads the entries for the current page.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Loads the entries that match the search from the request, in the requested sort order.
	 */
	public function prepare_items() {
		$status = $this->get_current_status();
		$search = $this->get_current_search();
		$total  = $this->repository->count(
			array(
				'status' => $status,
				'search' => $search,
			)
		);
		$paged  = $this->get_pagenum();

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'created_at' );
		$this->items           = $this->repository->get_items(
			array(
				'status'   => $status,
				'search'   => $search,
				'orderby'  => $this->get_current_orderby(),
				'order'    => $this->get_current_order(),
				'per_page' => self::PER_PAGE,
				'offset'   => ( $paged - 1 ) * self::PER_PAGE,
			)
		);

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Renders a column.
	 *
	 * @since 1.2.0
	 *
	 * @param array  $item        Log entry.
	 * @param string $column_name Column slug.
	 * @return string Column content.
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'status':
				return esc_html( Logger::get_status_label( (string) $item['status'] ) );

			case 'provider':
				return esc_html( $this->get_provider_label( (string) $item['provider'] ) );

			case 'connection':
				return esc_html( $this->get_connection_label( $item ) );

			case 'recipient':
			case 'subject':
			case 'error':
				return esc_html( (string) $item[ $column_name ] );
		}

		return '';
	}

	/**
	 * Message shown when there are no entries.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Added the message for a search that matches no entry.
	 */
	public function no_items() {
		if ( '' !== $this->get_current_search() ) {
			esc_html_e( 'No emails match your search.', 'smtp' );
			return;
		}

		esc_html_e( 'No emails logged yet.', 'smtp' );
	}

	/**
	 * Returns the label of a logged provider.
	 *
	 * @since 1.2.0
	 *
	 * @param string $provider Logged provider: a provider slug, `default`, `other` or an empty string.
	 * @return string Provider label, or a dash when nobody delivered the email.
	 */
	private function get_provider_label( string $provider ): string {
		if ( '' === $provider ) {
			return '—';
		}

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
	 * @since 1.3.0
	 *
	 * @param array $item Log entry.
	 * @return string Connection name, or a dash when no connection delivered the email.
	 */
	private function get_connection_label( array $item ): string {
		if ( ! $this->connections ) {
			return '';
		}

		$id = (string) ( $item['connection_id'] ?? '' );

		if ( '' !== $id ) {
			return $this->connections->get_label( $id );
		}

		// Entries of the default connection have no ID. Those that went through the WordPress mailer or
		// another plugin, or that were not sent because sending is paused, did not use a connection at all.
		$provider = (string) $item['provider'];
		if ( in_array( $provider, array( '', Delivery_Tracker::PROVIDER_DEFAULT, Delivery_Tracker::PROVIDER_OTHER ), true ) ) {
			return '—';
		}

		return $this->connections->get_label( Connections::DEFAULT_ID );
	}

	/**
	 * Returns the sort column from the request.
	 *
	 * @since 1.4.0
	 *
	 * @return string `created_at` or `status`.
	 */
	private function get_current_orderby(): string {
		$orderby = $this->get_query_value( 'orderby' );

		return in_array( $orderby, array( 'created_at', 'status' ), true ) ? $orderby : 'created_at';
	}

	/**
	 * Returns the sort direction from the request.
	 *
	 * @since 1.4.0
	 *
	 * @return string `asc` or `desc`.
	 */
	private function get_current_order(): string {
		// Without a known column the default is newest first. For a known column, WordPress treats
		// a missing or invalid direction as ascending, so the rows match its headers and caption.
		if ( $this->get_current_orderby() !== $this->get_query_value( 'orderby' ) ) {
			return 'desc';
		}

		return 'desc' === $this->get_query_value( 'order' ) ? 'desc' : 'asc';
	}

	/**
	 * Returns a sort parameter as it is in the request.
	 *
	 * WP_List_Table compares the raw values to draw the headers and the caption, so they are not
	 * cleaned up here. Callers only use a value that matches an allowed one exactly.
	 *
	 * @since 1.4.0
	 *
	 * @param string $key `orderby` or `order`.
	 * @return string Value, or an empty string.
	 */
	private function get_query_value( string $key ): string {
		// Read-only sorting parameter, no state is changed. It is compared with an allowlist.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$value = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Returns the status filter from the request.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Made public, so the search form can keep the filter.
	 *
	 * @return string `sent`, `failed`, `paused` or an empty string.
	 */
	public function get_current_status(): string {
		// Read-only filter parameter, no state is changed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		return in_array( $status, array( 'sent', 'failed', 'paused' ), true ) ? $status : '';
	}

	/**
	 * Returns the search from the request.
	 *
	 * The text is kept as typed. `sanitize_text_field()` would drop a display name in angle
	 * brackets and text that looks percent-encoded, and the recipient column stores addresses as
	 * `Name <email>`. The value is escaped where it is printed and bound with `prepare()` in
	 * the query.
	 *
	 * @since 1.4.0
	 *
	 * @return string Search text, or an empty string when there is none.
	 */
	private function get_current_search(): string {
		// Read-only filter parameter, no state is changed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Escaped on output and prepared in the query.
		$search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? wp_check_invalid_utf8( wp_unslash( $_GET['s'] ) ) : '';

		return trim( $search );
	}
}
