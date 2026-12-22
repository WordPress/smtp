import { describe, expect, it } from 'vitest';
import { buildQuery, filtersToQuery, getStatusUrl } from './query';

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
