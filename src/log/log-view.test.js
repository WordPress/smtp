// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { renderToString } from 'react-dom/server';
import apiFetch from '@wordpress/api-fetch';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
// jsdom has no ResizeObserver, which the tab list uses.
globalThis.ResizeObserver = class {
	observe() {}
	unobserve() {}
	disconnect() {}
};

const dataViewsSpy = vi.hoisted( () => ( {
	latestProps: null,
} ) );

vi.mock( '@wordpress/api-fetch', () => ( {
	default: vi.fn(),
} ) );

vi.mock( '@wordpress/dataviews/wp', () => {
	const Slot = ( { children } ) => createElement( 'div', null, children );
	const MockDataViews = ( props ) => {
		dataViewsSpy.latestProps = props;

		return createElement(
			'div',
			{ 'data-testid': 'dataviews' },
			JSON.stringify( props.view.fields ),
			props.children
		);
	};

	MockDataViews.Search = Slot;
	MockDataViews.FiltersToggle = Slot;
	MockDataViews.FiltersToggled = Slot;
	MockDataViews.ViewConfig = Slot;
	MockDataViews.Layout = Slot;
	MockDataViews.Footer = Slot;

	return { DataViews: MockDataViews };
} );

import LogView, {
	getEmptyMessage,
	getInitialStatus,
	hasActiveFilters,
	isQueryPending,
	resolveResult,
	withPrimaryFilters,
} from './log-view.jsx';

const config = {
	restPath: '/smtp/v1/logs',
	perPage: 20,
	showConnection: true,
};

beforeEach( () => {
	apiFetch.mockReset();
	dataViewsSpy.latestProps = null;
} );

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

	it( 'selects the status from the URL when it is known', () => {
		expect( getInitialStatus( '?tab=log&status=failed' ) ).toBe( 'failed' );
		expect( getInitialStatus( '?status=sent' ) ).toBe( 'sent' );
		expect( getInitialStatus( '?status=other' ) ).toBe( '' );
		expect( getInitialStatus( '?status=' ) ).toBe( '' );
		expect( getInitialStatus( '' ) ).toBe( '' );
	} );

	it( 'requests the URL status and clears it when All is selected', async () => {
		window.history.replaceState(
			null,
			'',
			'/tools.php?page=smtp&tab=log&status=failed'
		);
		apiFetch.mockImplementation( () => new Promise( () => {} ) );

		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );

		try {
			await act( async () => {
				root.render( createElement( LogView, { config } ) );
			} );

			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/smtp/v1/logs?page=1&per_page=20&status=failed',
			} );

			const tabs = [ ...container.querySelectorAll( '[role="tab"]' ) ];
			expect(
				tabs.map( ( tab ) => tab.getAttribute( 'aria-selected' ) )
			).toEqual( [ 'false', 'false', 'true' ] );
			// The table sits in the panel of the selected tab.
			expect(
				container.querySelector( '[role="tabpanel"]:not([hidden])' ).id
			).toBe( tabs[ 2 ].getAttribute( 'aria-controls' ) );

			await act( async () => {
				tabs[ 0 ].click();
			} );

			expect( window.location.search ).toBe( '?page=smtp&tab=log' );
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/smtp/v1/logs?page=1&per_page=20',
			} );
		} finally {
			await act( async () => {
				root.unmount();
			} );
			container.remove();
			window.history.replaceState( null, '', '/' );
		}
	} );

	it( 'treats a result for another query as loading', () => {
		const result = { key: 'page-1' };

		expect( isQueryPending( result, 'page-1' ) ).toBe( false );
		expect( isQueryPending( result, 'page-2' ) ).toBe( true );
	} );

	it( 'offers the logged providers in the Provider filter', async () => {
		const providers = [ { value: 'brevo', label: 'Brevo' } ];
		apiFetch.mockResolvedValue( {
			items: [],
			total: 0,
			total_pages: 0,
			counts: { all: 0, sent: 0, failed: 0 },
			providers,
		} );

		const container = document.createElement( 'div' );
		const root = createRoot( container );

		await act( async () => {
			root.render( createElement( LogView, { config } ) );
		} );

		expect(
			dataViewsSpy.latestProps.fields.find(
				( field ) => field.id === 'provider'
			).elements
		).toEqual( providers );

		await act( async () => {
			root.unmount();
		} );
	} );

	it( 'keeps page 2 selected while its result is pending', async () => {
		const requests = [];
		apiFetch.mockImplementation(
			() => new Promise( ( resolve ) => requests.push( resolve ) )
		);

		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );

		try {
			await act( async () => {
				root.render( createElement( LogView, { config } ) );
			} );

			expect( requests ).toHaveLength( 1 );

			await act( async () => {
				requests.shift()( {
					items: [],
					total: 40,
					total_pages: 2,
					counts: { all: 40, sent: 40, failed: 0 },
				} );
			} );

			expect( dataViewsSpy.latestProps.isLoading ).toBe( false );

			await act( async () => {
				dataViewsSpy.latestProps.onChangeView( {
					...dataViewsSpy.latestProps.view,
					page: 2,
				} );
			} );

			expect( dataViewsSpy.latestProps.view.page ).toBe( 2 );
			expect( dataViewsSpy.latestProps.isLoading ).toBe( true );
			expect( dataViewsSpy.latestProps.paginationInfo.totalPages ).toBe(
				1
			);
			// The tab counts and Clear log stay while the next page loads.
			expect( container.textContent ).toContain( '(40)' );
			expect( container.textContent ).toContain( 'Clear log' );
			expect( requests ).toHaveLength( 1 );

			await act( async () => {
				requests.shift()( {
					items: [],
					total: 40,
					total_pages: 2,
					counts: { all: 40, sent: 40, failed: 0 },
				} );
			} );
		} finally {
			await act( async () => {
				root.unmount();
			} );
			container.remove();
		}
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

	it( 'describes why the log is empty', () => {
		const message = ( options ) =>
			getEmptyMessage( { status: '', filters: [], ...options } );

		expect( message() ).toBe( 'No emails logged yet.' );
		expect( message( { status: 'failed' } ) ).toBe(
			'No emails match the selected filters.'
		);
		expect(
			message( { filters: [ { field: 'provider', value: 'brevo' } ] } )
		).toBe( 'No emails match the selected filters.' );
		expect( message( { search: 'bob' } ) ).toBe(
			'No emails match your search.'
		);
		expect( message( { search: 'bob', failed: true } ) ).toBe(
			'The email log could not be loaded.'
		);
	} );

	it( 'ignores the primary filters until they hold a value', () => {
		const emptyFilters = withPrimaryFilters();

		expect( hasActiveFilters( '', emptyFilters ) ).toBe( false );
		expect(
			hasActiveFilters( '', [
				{ field: 'date', value: [ '', '2026-12-13' ] },
			] )
		).toBe( true );
		expect(
			hasActiveFilters( '', [ { field: 'date', value: [ '', '' ] } ] )
		).toBe( false );
	} );

	it( 'keeps both primary filters in the view', () => {
		expect( withPrimaryFilters() ).toEqual( [
			{ field: 'date', operator: 'between', value: undefined },
			{ field: 'provider', operator: 'is', value: undefined },
		] );

		const active = {
			field: 'date',
			operator: 'between',
			value: [ '2026-12-01', '2026-12-13' ],
		};

		expect( withPrimaryFilters( [ active ] ) ).toEqual( [
			active,
			{ field: 'provider', operator: 'is', value: undefined },
		] );
	} );
} );
