<?php
/**
 * Class WordPress\SMTP\Admin\Network_Log_List_Table
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Provider_Registry;

/**
 * Lists the email log of every site of the network.
 *
 * @since 1.3.0
 */
class Network_Log_List_Table extends Log_List_Table {

	/**
	 * Log repository.
	 *
	 * @since 1.3.0
	 * @var Log_Repository
	 */
	private $network_repository;

	/**
	 * Log tables of the sites shown, keyed by site ID.
	 *
	 * @since 1.3.0
	 * @var string[]
	 */
	private $tables;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 *
	 * @param Log_Repository    $repository Log repository.
	 * @param Provider_Registry $registry   Provider registry.
	 */
	public function __construct( Log_Repository $repository, Provider_Registry $registry ) {
		parent::__construct( $repository, $registry );

		$this->network_repository = $repository;
		$this->tables             = $repository->get_network_tables( $this->get_current_site() );
	}

	/**
	 * Returns the table columns.
	 *
	 * @since 1.3.0
	 *
	 * @return string[] Column labels keyed by column slug.
	 */
	public function get_columns() {
		$columns = parent::get_columns();

		return array(
			'created_at' => $columns['created_at'],
			'site'       => __( 'Site', 'smtp' ),
		) + $columns;
	}

	/**
	 * Returns the status filter links.
	 *
	 * @since 1.3.0
	 *
	 * @return string[] Links keyed by status.
	 */
	protected function get_views() {
		$current = $this->get_current_status();
		$base    = $this->get_url( array( 'site' => $this->get_current_site() ) );

		$statuses = array(
			''       => __( 'All', 'smtp' ),
			'sent'   => __( 'Sent', 'smtp' ),
			'failed' => __( 'Failed', 'smtp' ),
		);

		$views = array();
		foreach ( $statuses as $status => $label ) {
			$views[ '' === $status ? 'all' : $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
				esc_url( '' === $status ? $base : add_query_arg( 'status', $status, $base ) ),
				$status === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$this->network_repository->count_network( $this->tables, $status )
			);
		}

		return $views;
	}

	/**
	 * Loads the entries for the current page.
	 *
	 * @since 1.3.0
	 */
	public function prepare_items() {
		$status = $this->get_current_status();
		$paged  = $this->get_pagenum();

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $this->network_repository->get_network_items( $this->tables, $status, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );

		$this->set_pagination_args(
			array(
				'total_items' => $this->network_repository->count_network( $this->tables, $status ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Renders a column.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $item        Log entry.
	 * @param string $column_name Column slug.
	 * @return string Column content.
	 */
	protected function column_default( $item, $column_name ) {
		if ( 'site' !== $column_name ) {
			return parent::column_default( $item, $column_name );
		}

		$site_id = (int) $item['blog_id'];
		$name    = get_blog_option( $site_id, 'blogname' );
		$name    = is_string( $name ) && '' !== $name ? $name : (string) get_site_url( $site_id );

		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( get_admin_url( $site_id, 'tools.php?page=' . Admin_Page::PAGE_SLUG . '&tab=log' ) ),
			esc_html( $name )
		);
	}

	/**
	 * Returns the site filter from the request.
	 *
	 * @since 1.3.0
	 *
	 * @return int Site ID, or 0 for every site.
	 */
	public function get_current_site(): int {
		// Read-only filter parameter, no state is changed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['site'] ) ? absint( $_GET['site'] ) : 0;
	}

	/**
	 * Returns the URL of the network screen.
	 *
	 * @since 1.3.0
	 *
	 * @param array $args Optional. Query arguments, empty ones are left out.
	 * @return string URL.
	 */
	public function get_url( array $args = array() ): string {
		return add_query_arg( array_filter( $args ), network_admin_url( 'settings.php?page=' . Network_Log_Page::PAGE_SLUG ) );
	}

	/**
	 * Returns the status filter from the request.
	 *
	 * @since 1.3.0
	 *
	 * @return string `sent`, `failed` or an empty string.
	 */
	protected function get_current_status(): string {
		// Read-only filter parameter, no state is changed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		return in_array( $status, array( 'sent', 'failed' ), true ) ? $status : '';
	}
}
