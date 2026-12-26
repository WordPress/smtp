<?php
/**
 * Trait WordPress\SMTP\Test_Utils\Traits\With_Attachments
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils\Traits;

use WordPress\SMTP\Attachment_Store;

trait With_Attachments {

	/**
	 * Files created by the test.
	 *
	 * @var string[]
	 */
	private $created_files = array();

	/**
	 * Creates a file to attach.
	 */
	protected function create_file( string $content ): string {
		$file = wp_tempnam( 'attachment' );
		file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->created_files[] = $file;

		return $file;
	}

	/**
	 * Returns the paths of the stored copies.
	 */
	protected function get_stored_files(): array {
		return glob( ( new Attachment_Store() )->get_folder() . str_repeat( '[a-f0-9]', 32 ) );
	}

	/**
	 * Deletes every file of the test. Call it in `tear_down()`, files are not rolled back.
	 */
	protected function delete_attachments() {
		array_map( 'wp_delete_file', $this->created_files );
		$this->created_files = array();

		( new Attachment_Store() )->delete_all();
	}
}
