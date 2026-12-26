<?php
/**
 * Tests for the Attachment_Store class.
 *
 * @package smtp
 */

use WordPress\SMTP\Attachment_Store;
use WordPress\SMTP\Test_Utils\Traits\With_Attachments;

class Attachment_Store_Tests extends WP_UnitTestCase {
	use With_Attachments;

	/**
	 * @var Attachment_Store
	 */
	private $store;

	public function set_up() {
		parent::set_up();

		$this->store = new Attachment_Store();
	}

	public function tear_down() {
		$this->delete_attachments();

		parent::tear_down();
	}

	public function test_store_copies_the_files_with_random_names() {
		$path  = $this->create_file( 'Hello' );
		$files = Attachment_Store::get_files( $this->store->store( array( 'Bill.pdf' => $path, 0 => $path ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( 'Bill.pdf', $files[0]['name'] );
		$this->assertSame( wp_basename( $path ), $files[1]['name'] );
		$this->assertSame( 5, $files[0]['size'] );
		$this->assertNotSame( $files[0]['file'], $files[1]['file'] );

		foreach ( $files as $file ) {
			$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $file['file'] );
			$this->assertStringEqualsFile( $this->store->get_folder() . $file['file'], 'Hello' );
		}
	}

	public function test_store_protects_the_folder() {
		$this->store->store( array( $this->create_file( 'Hello' ) ) );

		$this->assertStringEqualsFile( $this->store->get_folder() . '.htaccess', Attachment_Store::HTACCESS );
		$this->assertStringContainsString( 'Require all denied', Attachment_Store::HTACCESS );
		$this->assertFileExists( $this->store->get_folder() . 'index.php' );
	}

	public function test_store_accepts_a_string_with_a_path_per_line() {
		$paths = $this->create_file( 'One' ) . "\r\n" . $this->create_file( 'Two' );

		$this->assertCount( 2, Attachment_Store::get_files( $this->store->store( $paths ) ) );
		$this->assertCount( 2, $this->get_stored_files() );
	}

	public function test_store_keeps_the_content_id_of_embedded_images() {
		$files = Attachment_Store::get_files( $this->store->store( array(), array( 'logo' => $this->create_file( 'Logo' ) ) ) );

		$this->assertSame( 'logo', $files[0]['cid'] );
	}

	/**
	 * @dataProvider data_no_files
	 */
	public function test_store_returns_an_empty_string_without_files( $attachments ) {
		$this->assertSame( '', $this->store->store( $attachments ) );
		$this->assertDirectoryDoesNotExist( $this->store->get_folder() );
	}

	public function data_no_files(): array {
		return array(
			'empty array'  => array( array() ),
			'empty string' => array( '' ),
			'null'         => array( null ),
			'not strings'  => array( array( null, array( '/tmp/a' ), 5 ) ),
		);
	}

	/**
	 * @dataProvider data_unreadable_paths
	 */
	public function test_store_records_a_file_it_can_not_copy( string $path ) {
		$files = Attachment_Store::get_files( $this->store->store( array( $path ) ) );

		$this->assertSame( '', $files[0]['file'] );
		$this->assertSame( wp_basename( $path ), $files[0]['name'] );
		$this->assertSame( array(), $this->get_stored_files() );
	}

	public function data_unreadable_paths(): array {
		return array(
			'missing' => array( '/no/such/file.pdf' ),
			'folder'  => array( __DIR__ ),
			'url'     => array( 'https://example.org/file.pdf' ),
			'stream'  => array( 'file://' . __FILE__ ),
		);
	}

	public function test_store_records_the_file_when_the_folder_can_not_be_created() {
		$blocker = $this->create_file( 'Not a folder' );
		$filter  = static function ( $uploads ) use ( $blocker ) {
			$uploads['basedir'] = $blocker;

			return $uploads;
		};
		add_filter( 'upload_dir', $filter );
		$files = Attachment_Store::get_files( $this->store->store( array( $this->create_file( 'Hello' ) ) ) );
		remove_filter( 'upload_dir', $filter );

		$this->assertSame( '', $files[0]['file'] );
	}

	public function test_store_keeps_a_name_with_invalid_utf8() {
		$files = Attachment_Store::get_files( $this->store->store( array( "Caf\xE9.pdf" => $this->create_file( 'Hello' ) ) ) );

		$this->assertCount( 1, $files );
		$this->assertNotSame( '', $files[0]['file'] );
	}

	public function test_delete_removes_only_the_files_of_the_entry() {
		$first  = $this->store->store( array( $this->create_file( 'One' ) ) );
		$second = $this->store->store( array( $this->create_file( 'Two' ) ) );

		$this->store->delete( $first );

		$this->assertSame( array( $this->store->get_folder() . Attachment_Store::get_files( $second )[0]['file'] ), $this->get_stored_files() );
	}

	/**
	 * @dataProvider data_foreign_names
	 */
	public function test_delete_never_leaves_the_folder( $name ) {
		$this->store->store( array( $this->create_file( 'Hello' ) ) );
		$outside = dirname( $this->store->get_folder() ) . '/smtp-outside.txt';
		copy( $this->create_file( 'Keep' ), $outside );

		$this->store->delete( wp_json_encode( array( array( 'file' => $name ) ) ) );

		$kept = file_exists( $outside );
		wp_delete_file( $outside );

		$this->assertTrue( $kept );
		$this->assertFileExists( $this->store->get_folder() . '.htaccess' );
	}

	public function data_foreign_names(): array {
		return array(
			'parent folder' => array( '../smtp-outside.txt' ),
			'guard file'    => array( '.htaccess' ),
			'array'         => array( array( 'x' ) ),
			'empty'         => array( '' ),
		);
	}

	public function test_delete_ignores_a_value_that_is_not_a_list() {
		$this->store->store( array( $this->create_file( 'Hello' ) ) );

		foreach ( array( '', 'nope', '5', '["a"]' ) as $value ) {
			$this->store->delete( $value );
		}

		$this->assertCount( 1, $this->get_stored_files() );
	}

	public function test_delete_all_removes_the_folder() {
		$this->store->store( array( $this->create_file( 'Hello' ) ) );
		$this->store->delete_all();

		$this->assertDirectoryDoesNotExist( $this->store->get_folder() );
	}
}
