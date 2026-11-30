<?php
/**
 * Trait WordPress\SMTP\Test_Utils\Traits\With_Described_Fields
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils\Traits;

trait With_Described_Fields {

	/**
	 * Asserts that every `aria-describedby` of the markup points to exactly one element.
	 */
	protected function assert_descriptions_resolve( string $html ) {
		preg_match_all( '/aria-describedby="([^"]*)"/', $html, $matches );

		$this->assertNotEmpty( $matches[1] );

		foreach ( $matches[1] as $id ) {
			$this->assertSame( 1, substr_count( $html, ' id="' . $id . '"' ), $id );
		}
	}
}
