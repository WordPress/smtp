import { describe, expect, it } from 'vitest';
import { buildQuery, getStatusUrl } from './query';

describe( 'buildQuery', () => {
	it( 'builds the page and the page size', () => {
		expect( buildQuery( { page: 2, perPage: 20, status: '' } ) ).toBe(
			'page=2&per_page=20'
		);
	} );

	it( 'adds the status filter', () => {
		expect( buildQuery( { page: 1, perPage: 20, status: 'failed' } ) ).toBe(
			'page=1&per_page=20&status=failed'
		);
	} );

	it( 'falls back to the first page and the default page size', () => {
		expect( buildQuery( { page: 0, perPage: 0 } ) ).toBe(
			'page=1&per_page=20'
		);
		expect( buildQuery( {} ) ).toBe( 'page=1&per_page=20' );
	} );
} );

describe( 'getStatusUrl', () => {
	it( 'sets the status and keeps the other parameters', () => {
		expect(
			getStatusUrl(
				'https://example.org/wp-admin/tools.php?page=smtp&tab=log',
				'failed'
			)
		).toBe( '/wp-admin/tools.php?page=smtp&tab=log&status=failed' );
	} );

	it( 'removes the status for All and keeps the hash', () => {
		expect(
			getStatusUrl(
				'https://example.org/wp-admin/tools.php?tab=log&status=failed#top',
				''
			)
		).toBe( '/wp-admin/tools.php?tab=log#top' );
	} );
} );
