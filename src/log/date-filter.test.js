import { describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { renderToString } from 'react-dom/server';
import DateRangeFilter, { getRange, setRange } from './date-filter.jsx';
import { getFields } from './fields';

describe( 'Date filter', () => {
	it( 'provides the edit control DataViews needs to render the filter', () => {
		const field = getFields().find(
			( candidate ) => candidate.id === 'date'
		);

		expect( field.Edit ).toBe( DateRangeFilter );
	} );

	it( 'reads both ends of a range', () => {
		expect( getRange( [ '2026-12-01', '2026-12-13' ] ) ).toEqual( [
			'2026-12-01',
			'2026-12-13',
		] );
		expect( getRange( [ '2026-12-01', '' ] ) ).toEqual( [
			'2026-12-01',
			'',
		] );
		expect( getRange( undefined ) ).toEqual( [ '', '' ] );
	} );

	it( 'keeps the other end when one end changes', () => {
		expect( setRange( [ '2026-12-01', '2026-12-13' ], 1, '' ) ).toEqual( [
			'2026-12-01',
			'',
		] );
		expect( setRange( [ '', '2026-12-13' ], 0, '2026-12-02' ) ).toEqual( [
			'2026-12-02',
			'2026-12-13',
		] );
	} );

	it( 'renders both dates', () => {
		const field = getFields().find(
			( candidate ) => candidate.id === 'date'
		);
		const html = renderToString(
			createElement( field.Edit, {
				data: { date: [ '2026-12-01', '2026-12-13' ] },
				field,
				onChange: vi.fn(),
			} )
		);

		expect( html ).toContain( 'From' );
		expect( html ).toContain( 'To' );
		expect( html ).toContain( 'value="2026-12-01"' );
		expect( html ).toContain( 'value="2026-12-13"' );
	} );
} );
