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
 * @since 1.4.0
 */
class Network_Log_List_Table extends Log_List_Table {

	/**
	 * Whether more sites have a log than the network log reads.
	 *
	 * @since 1.4.0
	 * @var bool
	 */
	private $over_site_limit;

	/**
	 * Log tables of every site of the network, keyed by site ID.
	 *
	 * @since 1.4.0
	 * @var string[]
	 */
	private $all_tables;

	/**
	 * Log tables of the sites shown, keyed by site ID.
	 *
	 * @since 1.4.0
	 * @var string[]
	 */
	private $tables;

	/**
	 * Entries counted, keyed by status.
	 *
	 * @since 1.4.0
	 * @var int[]
	 */
	private $counts = array();

	/**
	 * Names of the sites, keyed by site ID.
	 *
	 * @since 1.4.0
	 * @var string[]
	 */
	private $site_names = array();

	/**
	 * Constructor.
	 *
	 * @since 1.4.0
	 *
	 * @param Log_Repository    $repository Log repository.
	 * @param Provider_Registry $registry   Provider registry.
	 */
	public function __construct( Log_Repository $repository, Provider_Registry $registry ) {
		parent::__construct( $repository, $registry );

		// The tables are looked up once. A site ID from the request only narrows this list, so it can
		// not reach a site that the list leaves out (another network, or an archived, deleted or spam site).
		$site   = $this->get_current_site();
		$tables = $repository->get_network_tables();

		$this->over_site_limit = count( $tables ) > Log_Repository::NETWORK_SITE_LIMIT;
		$this->all_tables      = array_slice( $tables, 0, Log_Repository::NETWORK_SITE_LIMIT, true );
		$this->tables          = $site > 0 ? array_intersect_key( $this->all_tables, array( $site => true ) ) : $this->all_tables;
	}

	/**
	 * Returns whether more sites have a log than the network log reads.
	 *
	 * @since 1.4.0
	 *
	 * @return bool Whether sites are left out.
	 */
	public function is_over_site_limit(): bool {
		return $this->over_site_limit;
	}

	/**
	 * Returns the log tables of every site of the network, whatever the site filter is.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Table names keyed by site ID.
	 */
	public function get_all_tables(): array {
		return $this->all_tables;
	}

	/**
	 * Returns the name of a site.
	 *
	 * @since 1.4.0
	 *
	 * @param int $site_id Site ID.
	 * @return string Site title, or its address when it has none.
	 */
	public function get_site_name( int $site_id ): string {
		if ( ! isset( $this->site_names[ $site_id ] ) ) {
			$site = get_site( $site_id );
			$name = $site instanceof \WP_Site ? (string) $site->blogname : '';

			if ( '' === $name ) {
				$name = $site instanceof \WP_Site ? $site->domain . $site->path : (string) $site_id;
			}

			$this->site_names[ $site_id ] = $name;
		}

		return $this->site_names[ $site_id ];
	}

	/**
	 * Counts the entries of the sites shown with a status. A count is only run once.
	 *
	 * @since 1.4.0
	 *
	 * @param string $status `sent`, `failed` or an empty string for all.
	 * @return int Number of entries.
	 */
	private function get_count( string $status ): int {
		if ( ! isset( $this->counts[ $status ] ) ) {
			$this->counts[ $status ] = $this->repository->count_network( $this->tables, $status );
		}

		return $this->counts[ $status ];
	}

	/**
	 * Returns the table columns.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Column labels keyed by column slug.
	 */
	public function get_columns() {
		$columns = parent::get_columns();

		// The network log is read-only, so there is nothing to select.
		unset( $columns['cb'] );

		return array(
			'created_at' => $columns['created_at'],
			'site'       => __( 'Site', 'smtp' ),
		) + $columns;
	}

	/**
	 * Returns no bulk actions: the network log is read-only.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Empty list.
	 */
	protected function get_bulk_actions() {
		return array();
	}

	/**
	 * Renders the date without row actions. The Delete action of the site log would delete the entry
	 * with the same ID on the main site.
	 *
	 * @since 1.4.0
	 *
	 * @param array $item Log entry.
	 * @return string Date in the format of the network admin site.
	 */
	protected function column_created_at( $item ) {
		return esc_html( get_date_from_gmt( $item['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) );
	}

	/**
	 * Renders nothing above the table: the network log has no Clear log button.
	 *
	 * @since 1.4.0
	 *
	 * @param string $which `top` or `bottom`.
	 */
	protected function extra_tablenav( $which ) {}

	/**
	 * Returns the status filter links.
	 *
	 * @since 1.4.0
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
				$this->get_count( $status )
			);
		}

		return $views;
	}

	/**
	 * Loads the entries for the current page.
	 *
	 * @since 1.4.0
	 */
	public function prepare_items() {
		$status = $this->get_current_status();
		$paged  = $this->get_pagenum();

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $this->repository->get_network_items( $this->tables, $status, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );

		$this->set_pagination_args(
			array(
				'total_items' => $this->get_count( $status ),
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Renders a column.
	 *
	 * @since 1.4.0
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

		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( get_admin_url( $site_id, 'tools.php?page=' . Admin_Page::PAGE_SLUG . '&tab=log' ) ),
			esc_html( $this->get_site_name( $site_id ) )
		);
	}

	/**
	 * Returns the site filter from the request.
	 *
	 * @since 1.4.0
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
	 * @since 1.4.0
	 *
	 * @param array $args Optional. Query arguments, empty ones are left out.
	 * @return string URL.
	 */
	public function get_url( array $args = array() ): string {
		return add_query_arg( array_filter( $args ), network_admin_url( 'settings.php?page=' . Network_Log_Page::PAGE_SLUG ) );
	}
}
