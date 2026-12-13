import { describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { renderToString } from 'react-dom/server';

vi.mock( '@wordpress/api-fetch', () => ( {
	default: vi.fn(),
} ) );

vi.mock( '@wordpress/dataviews/wp', () => ( {
	DataViews: ( props ) =>
		createElement(
			'div',
			{ 'data-testid': 'dataviews' },
			JSON.stringify( props.view.fields )
		),
} ) );

import LogView, { getEmptyMessage, resolveResult } from './log-view.jsx';

const config = {
	restPath: '/smtp/v1/logs',
	perPage: 20,
	showConnection: true,
};

describe( 'LogView', () => {
	it( 'renders the status tabs and every column', () => {
		const html = renderToString( createElement( LogView, { config } ) );

		expect( html ).toContain( 'All' );
		expect( html ).toContain( 'Sent' );
		expect( html ).toContain( 'Failed' );

		[
			'date',
			'recipient',
			'subject',
			'status',
			'error',
			'provider',
			'connection',
		].forEach( ( field ) => {
			expect( html.includes( field ) ).toBe( true );
		} );
	} );

	it( 'shows the rows of the current query only', () => {
		const result = {
			key: 'sent',
			items: [ { id: 1 } ],
			total: 4,
			total_pages: 1,
			counts: { all: 4, sent: 3, failed: 1 },
		};

		expect( resolveResult( result, 'sent' ) ).toEqual( result );
		expect( resolveResult( result, 'failed' ).items ).toEqual( [] );
		expect( resolveResult( result, 'failed' ).total ).toBe( 0 );
	} );

	it( 'describes an empty filtered log differently', () => {
		expect( getEmptyMessage( '', [] ) ).toBe( 'No emails logged yet.' );
		expect( getEmptyMessage( 'failed', [] ) ).toBe(
			'No emails match the selected filters.'
		);
		expect( getEmptyMessage( '', [ { field: 'provider' } ] ) ).toBe(
			'No emails match the selected filters.'
		);
	} );
} );
