import { describe, expect, it } from 'vitest';
import {
	buildQuery,
	filtersToQuery,
	getViewFromUrl,
	getViewUrl,
} from './query';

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

	it( 'adds the date and provider filters', () => {
		const query = buildQuery( {
			page: 1,
			perPage: 20,
			status: 'failed',
			filters: [
				{
					field: 'date',
					operator: 'between',
					value: [ '2026-11-01', '2026-11-03' ],
				},
				{ field: 'provider', operator: 'is', value: 'smtp' },
			],
		} );

		expect( query ).toBe(
			'page=1&per_page=20&status=failed&after=2026-11-01&before=2026-11-03&provider=smtp'
		);
	} );
} );

describe( 'filtersToQuery', () => {
	it( 'maps a complete date range', () => {
		expect(
			filtersToQuery( [
				{
					field: 'date',
					operator: 'between',
					value: [ '2026-11-01', '2026-11-03' ],
				},
			] )
		).toEqual( { after: '2026-11-01', before: '2026-11-03' } );
	} );

	it( 'swaps a reversed date range', () => {
		expect(
			filtersToQuery( [
				{
					field: 'date',
					operator: 'between',
					value: [ '2026-11-03', '2026-11-01' ],
				},
			] )
		).toEqual( { after: '2026-11-01', before: '2026-11-03' } );
	} );

	it( 'keeps an open date range open', () => {
		expect(
			filtersToQuery( [
				{
					field: 'date',
					operator: 'between',
					value: [ '2026-11-01', '' ],
				},
			] )
		).toEqual( { after: '2026-11-01' } );

		expect(
			filtersToQuery( [
				{
					field: 'date',
					operator: 'between',
					value: [ undefined, '2026-11-03' ],
				},
			] )
		).toEqual( { before: '2026-11-03' } );
	} );

	it( 'maps the provider filter', () => {
		expect(
			filtersToQuery( [
				{ field: 'provider', operator: 'is', value: 'other' },
			] )
		).toEqual( { provider: 'other' } );
	} );

	it( 'ignores an incomplete range and other fields', () => {
		expect(
			filtersToQuery( [
				{ field: 'date', operator: 'between', value: [] },
				{ field: 'provider', operator: 'is', value: '' },
				{ field: 'subject', operator: 'contains', value: 'hello' },
			] )
		).toEqual( {} );
	} );
} );

describe( 'search and sort', () => {
	const sort = { field: 'status', direction: 'asc' };

	it( 'sends the search and a custom sort with column names', () => {
		expect(
			buildQuery( { page: 1, perPage: 20, search: ' a&b ', sort } )
		).toBe( 'page=1&per_page=20&search=a%26b&orderby=status&order=asc' );
		expect(
			buildQuery( { sort: { field: 'date', direction: 'asc' } } )
		).toBe( 'page=1&per_page=20&orderby=created_at&order=asc' );
		expect(
			buildQuery( { sort: { field: 'date', direction: 'desc' } } )
		).toBe( 'page=1&per_page=20' );
	} );

	it( 'reads them from the URL', () => {
		expect( getViewFromUrl( '?s=+bob+&orderby=status' ) ).toEqual( {
			search: 'bob',
			sort,
		} );
		expect( getViewFromUrl( '?orderby=id&order=asc' ) ).toEqual( {
			search: '',
			sort: { field: 'date', direction: 'desc' },
		} );
	} );
} );

describe( 'getViewUrl', () => {
	it( 'sets the view and keeps the other parameters', () => {
		expect(
			getViewUrl(
				'https://example.org/wp-admin/tools.php?page=smtp&tab=log',
				{
					status: 'failed',
					search: 'bob',
					sort: { field: 'status', direction: 'desc' },
				}
			)
		).toBe(
			'/wp-admin/tools.php?page=smtp&tab=log&status=failed&s=bob&orderby=status&order=desc'
		);
	} );

	it( 'removes what is not set and keeps the hash', () => {
		expect(
			getViewUrl(
				'https://example.org/wp-admin/tools.php?tab=log&status=failed&s=a&orderby=status&order=asc#top',
				{ status: '', search: '' }
			)
		).toBe( '/wp-admin/tools.php?tab=log#top' );
	} );
} );
