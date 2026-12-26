// @vitest-environment jsdom
// Renders with the real DataViews. log-view.test.js mocks it.
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import LogView from './log-view.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
// jsdom has neither, DataViews and the tab list use them.
globalThis.ResizeObserver = class {
	observe() {}
	unobserve() {}
	disconnect() {}
};
window.matchMedia ??= () => ( {
	matches: false,
	addEventListener() {},
	removeEventListener() {},
	addListener() {},
	removeListener() {},
} );

vi.mock( '@wordpress/api-fetch', () => ( {
	default: vi.fn(),
} ) );

const config = {
	restPath: '/smtp/v1/logs',
	perPage: 20,
	showConnection: true,
};

const page = {
	items: [
		{
			id: 1,
			date: '2026-12-15T10:00:00',
			date_formatted: 'December 15, 2026',
			status: 'sent',
			status_label: 'Sent',
			subject: 'Hello',
		},
	],
	total: 40,
	total_pages: 2,
	counts: { all: 40, sent: 40, failed: 0 },
};

async function render( props = config ) {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );

	await act( async () => {
		root.render( createElement( LogView, { config: props } ) );
	} );

	return {
		container,
		unmount: async () => {
			await act( async () => {
				root.unmount();
			} );
			container.remove();
		},
	};
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'LogView with DataViews', () => {
	it( 'shows HTML in log values as text', async () => {
		const html = ( name ) => `<img src=x data-xss="${ name }">`;
		const values = {
			date_formatted: html( 'date' ),
			recipient: html( 'recipient' ),
			subject: html( 'subject' ),
			status_label: html( 'status' ),
			error: html( 'error' ),
			provider_label: html( 'provider' ),
			connection_label: html( 'connection' ),
		};

		apiFetch.mockResolvedValue( {
			items: [
				{
					id: 1,
					date: '2026-12-15T10:00:00',
					status: 'failed',
					...values,
				},
			],
			total: 1,
			total_pages: 1,
			counts: { all: 1, sent: 0, failed: 1 },
			providers: [],
		} );

		const { container, unmount } = await render();

		try {
			Object.values( values ).forEach( ( value ) => {
				expect( container.textContent ).toContain( value );
			} );
			expect( container.querySelector( '[data-xss]' ) ).toBeNull();
		} finally {
			await unmount();
		}
	} );

	it( 'announces a load error', async () => {
		apiFetch.mockRejectedValue( new Error( 'No connection.' ) );

		const { container, unmount } = await render();

		try {
			expect(
				container.querySelector( '[role="alert"]' ).textContent
			).toBe( 'No connection.' );
		} finally {
			await unmount();
		}
	} );

	it( 'stays on a page that failed to load and keeps its error', async () => {
		apiFetch
			.mockResolvedValueOnce( page )
			.mockRejectedValueOnce( new Error( 'No connection.' ) )
			.mockResolvedValue( page );

		const { container, unmount } = await render();

		try {
			await act( async () => {
				container.querySelector( '[aria-label="Next page"]' ).click();
			} );

			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
			expect(
				container.querySelector( '[role="alert"]' ).textContent
			).toBe( 'No connection.' );
			expect( container.textContent ).toContain(
				'The email log could not be loaded.'
			);
			expect( container.textContent ).not.toContain(
				'No emails logged yet.'
			);
			expect( container.textContent ).toContain( '(40)' );
		} finally {
			await unmount();
		}
	} );

	it( 'keeps the view of the URL in the Clear log form', async () => {
		window.history.replaceState(
			null,
			'',
			'/tools.php?page=smtp&tab=log&status=sent&s=Hel&orderby=status&order=asc'
		);
		apiFetch.mockResolvedValue( page );

		const { container, unmount } = await render( {
			...config,
			logUrl: 'http://localhost/tools.php?page=smtp&tab=log',
		} );

		try {
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/smtp/v1/logs?page=1&per_page=20&status=sent&search=Hel&orderby=status&order=asc',
			} );
			expect(
				container.querySelector( 'input[type="search"]' ).value
			).toBe( 'Hel' );

			const clear = [ ...container.querySelectorAll( 'button' ) ].find(
				( button ) => 'Clear log' === button.textContent
			);
			await act( async () => {
				clear.click();
			} );

			expect(
				document.querySelector( 'input[name="smtp_clear_log"]' ).value
			).toBe( '1' );
			expect(
				document.querySelector( 'input[name="_wpnonce"]' )
			).not.toBeNull();
			expect(
				document.querySelector( 'form' ).getAttribute( 'action' )
			).toBe(
				'/tools.php?page=smtp&tab=log&status=sent&s=Hel&orderby=status&order=asc'
			);
		} finally {
			await unmount();
			window.history.replaceState( null, '', '/' );
		}
	} );

	describe( 'delete', () => {
		// A small log behind the mocked endpoint.
		const mockLog = ( total, { failDelete = false } = {} ) => {
			let ids = Array.from( { length: total }, ( _, i ) => total - i );

			apiFetch.mockImplementation( async ( { path, method, data } ) => {
				if ( 'DELETE' === method ) {
					if ( failDelete ) {
						throw new Error( 'Not deleted.' );
					}

					const before = ids.length;
					ids = ids.filter( ( id ) => ! data.ids.includes( id ) );
					return { deleted: before - ids.length };
				}

				const number = Number(
					new URLSearchParams( path.split( '?' )[ 1 ] ).get( 'page' )
				);

				return {
					items: ids
						.slice( ( number - 1 ) * 20, number * 20 )
						.map( ( id ) => ( {
							...page.items[ 0 ],
							id,
							subject: `Mail ${ id }.`,
						} ) ),
					total: ids.length,
					total_pages: Math.ceil( ids.length / 20 ),
					counts: { all: ids.length, sent: ids.length, failed: 0 },
				};
			} );
		};
		const click = ( element ) =>
			act( async () => {
				element.click();
			} );
		const findButton = ( text, root = document ) =>
			[ ...root.querySelectorAll( 'button' ) ].find(
				( button ) => text === button.textContent
			);
		const deleteSelected = async ( container ) => {
			await click(
				findButton(
					'Delete',
					container.querySelector( '.dataviews-bulk-actions' )
				)
			);
			await click( document.querySelector( 'form [type="submit"]' ) );
		};
		const checkboxes = ( container ) =>
			container.querySelectorAll( 'tbody input[type="checkbox"]' );
		const getDeletes = () =>
			apiFetch.mock.calls.filter(
				( [ { method } ] ) => 'DELETE' === method
			);

		it( 'deletes the selected entries and refreshes the list', async () => {
			mockLog( 3 );
			const { container, unmount } = await render();

			try {
				await click( checkboxes( container )[ 0 ] );
				await click( checkboxes( container )[ 1 ] );
				await deleteSelected( container );

				expect( getDeletes() ).toEqual( [
					[
						{
							path: '/smtp/v1/logs',
							method: 'DELETE',
							data: { ids: [ 3, 2 ] },
						},
					],
				] );
				expect( document.querySelector( 'form' ) ).toBeNull();
				expect( container.textContent ).toContain( 'Mail 1.' );
				expect( container.textContent ).not.toContain( 'Mail 3.' );
				expect( container.textContent ).toContain( '(1)' );
				expect(
					container.querySelector( '[role="status"]' ).textContent
				).toBe( '2 log entries deleted.' );
			} finally {
				await unmount();
			}
		} );

		it( 'announces a second delete with the same count', async () => {
			mockLog( 3 );
			const { container, unmount } = await render();
			const getNotice = () =>
				container.querySelector( '[role="status"] .notice' );

			try {
				await click( checkboxes( container )[ 0 ] );
				await deleteSelected( container );
				const first = getNotice();

				await click( checkboxes( container )[ 0 ] );
				await deleteSelected( container );

				expect( getDeletes() ).toHaveLength( 2 );
				expect( getNotice().textContent ).toBe(
					'1 log entry deleted.'
				);
				expect( getNotice() ).not.toBe( first );
			} finally {
				await unmount();
			}
		} );

		it( 'goes to the last page left when a whole page is deleted', async () => {
			mockLog( 21 );
			const { container, unmount } = await render();

			try {
				await click(
					container.querySelector( '[aria-label="Next page"]' )
				);
				expect( container.textContent ).toContain( 'Mail 1.' );

				await click( checkboxes( container )[ 0 ] );
				await deleteSelected( container );

				expect( apiFetch ).toHaveBeenLastCalledWith( {
					path: '/smtp/v1/logs?page=1&per_page=20',
				} );
				expect( container.textContent ).toContain( 'Mail 21.' );
				expect( container.textContent ).toContain( '(20)' );
			} finally {
				await unmount();
			}
		} );

		it( 'keeps the entries and shows the error when a delete fails', async () => {
			mockLog( 2, { failDelete: true } );
			const { container, unmount } = await render();

			try {
				await click( checkboxes( container )[ 0 ] );
				await deleteSelected( container );

				expect(
					document.querySelector( 'form [role="alert"]' ).textContent
				).toBe( 'Not deleted.' );
				expect(
					document.querySelector( 'form [type="submit"]' ).disabled
				).toBe( false );
				expect( container.textContent ).toContain( 'Mail 2.' );
				expect( container.textContent ).toContain( '(2)' );
			} finally {
				await unmount();
			}
		} );
	} );
} );
