<?php
/**
 * Class WordPress\SMTP\Admin\Log_Actions
 *
 * @package smtp
 */

namespace WordPress\SMTP\Admin;

use WordPress\SMTP\Log_Repository;

/**
 * Deletes email log entries from the Email log tab: one entry, a selection, or the whole log.
 *
 * @since 1.3.0
 */
class Log_Actions {

	/**
	 * Nonce action of the row action link. The entry ID is added to it.
	 *
	 * @since 1.3.0
	 */
	const DELETE_ACTION = 'smtp_delete_log_entry';

	/**
	 * Nonce action and button name of Clear log.
	 *
	 * @since 1.3.0
	 */
	const CLEAR_ACTION = 'smtp_clear_log';

	/**
	 * Query argument that carries the result to the next request.
	 *
	 * @since 1.3.0
	 */
	const RESULT_ARG = 'smtp_log_deleted';

	/**
	 * Log repository.
	 *
	 * @since 1.3.0
	 * @var Log_Repository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @since 1.3.0
	 *
	 * @param Log_Repository $repository Log repository.
	 */
	public function __construct( Log_Repository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.3.0
	 */
	public function add_hooks() {
		add_action( 'load-tools_page_' . Admin_Page::PAGE_SLUG, array( $this, 'handle' ) );
	}

	/**
	 * Returns the URL of the Email log tab with the current status filter, search and sort order.
	 *
	 * A delete goes through this URL, so it does not leave the list the administrator was on.
	 *
	 * @since 1.4.0
	 *
	 * @return string URL.
	 */
	public static function get_log_url(): string {
		$allowed = array(
			'status'  => array( 'sent', 'failed' ),
			'orderby' => array( 'created_at', 'status' ),
			'order'   => array( 'asc', 'desc' ),
		);

		$args = array();

		foreach ( array( 'status', 's', 'orderby', 'order' ) as $key ) {
			// Read-only view parameters. The search is encoded, the others must match an allowed value exactly.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';

			if ( '' !== $value && ( ! isset( $allowed[ $key ] ) || in_array( $value, $allowed[ $key ], true ) ) ) {
				$args[ $key ] = rawurlencode( $value );
			}
		}

		return add_query_arg( $args, Admin_Page::get_url( 'log' ) );
	}

	/**
	 * Returns the URL of a row action that deletes one entry.
	 *
	 * The Email log screen posts a form instead. This URL and its GET request stay for code that uses them.
	 *
	 * @since 1.3.0
	 *
	 * @param int $id Entry ID.
	 * @return string URL with a nonce.
	 */
	public static function get_delete_url( int $id ): string {
		$url = add_query_arg(
			array(
				'action' => self::DELETE_ACTION,
				'entry'  => $id,
			),
			self::get_log_url()
		);

		return wp_nonce_url( $url, self::DELETE_ACTION . '_' . $id );
	}

	/**
	 * Handles a delete request: the row action, the bulk action or Clear log.
	 *
	 * Does nothing when the request is not one of them.
	 *
	 * @since 1.3.0
	 */
	public function handle() {
		// The request is only read to find the action. Each branch checks its nonce before it deletes.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		$action = $this->get_action();

		if ( '' === $action ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'smtp' ), '', array( 'response' => 403 ) );
		}

		if ( self::CLEAR_ACTION === $action ) {
			check_admin_referer( 'bulk-emails' );
			$result = $this->repository->clear();
		} elseif ( self::DELETE_ACTION === $action ) {
			$id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
			check_admin_referer( self::DELETE_ACTION . '_' . $id );
			$result = $this->repository->delete( array( $id ) );
		} else {
			check_admin_referer( 'bulk-emails' );
			$ids    = isset( $_POST['email'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['email'] ) ) : array();
			$result = $this->repository->delete( $ids );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing

		$args = array(
			self::RESULT_ARG => false === $result ? 'error' : ( self::CLEAR_ACTION === $action ? 'cleared' : (int) $result ),
		);

		wp_safe_redirect( add_query_arg( $args, self::get_log_url() ) );
		exit;
	}

	/**
	 * Returns the notice that reports the result of the last request, or an empty array.
	 *
	 * @since 1.3.0
	 *
	 * @return array{type: string, message: string}|array{} Notice type and message.
	 */
	public static function get_notice(): array {
		// Read-only result of a request that was already handled.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = isset( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) : '';

		if ( '' === $result ) {
			return array();
		}

		if ( 'error' === $result ) {
			return array(
				'type'    => 'error',
				'message' => __( 'The log entries could not be deleted.', 'smtp' ),
			);
		}

		if ( 'cleared' === $result ) {
			return array(
				'type'    => 'success',
				'message' => __( 'Email log cleared.', 'smtp' ),
			);
		}

		$count = absint( $result );

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %d: number of deleted log entries */
				_n( '%d log entry deleted.', '%d log entries deleted.', $count, 'smtp' ),
				$count
			),
		);
	}

	/**
	 * Returns which delete request this is.
	 *
	 * @since 1.3.0
	 *
	 * @return string `smtp_clear_log`, `smtp_delete_log_entry`, `delete` for the bulk action, or an empty string.
	 */
	private function get_action(): string {
		// Only reads which button or link sent the request. The nonce is checked by the caller.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ self::CLEAR_ACTION ] ) ) {
			return self::CLEAR_ACTION;
		}

		if ( isset( $_GET['action'] ) && self::DELETE_ACTION === sanitize_key( wp_unslash( $_GET['action'] ) ) ) {
			return self::DELETE_ACTION;
		}

		// The bulk action select is printed above (action) and below (action2) the table.
		foreach ( array( 'action', 'action2' ) as $key ) {
			if ( isset( $_POST[ $key ] ) && 'delete' === sanitize_key( wp_unslash( $_POST[ $key ] ) ) ) {
				return 'delete';
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing

		return '';
	}
}
