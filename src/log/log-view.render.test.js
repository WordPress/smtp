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

async function render() {
	const container = document.createElement( 'div' );
	document.body.appendChild( container );
	const root = createRoot( container );

	await act( async () => {
		root.render( createElement( LogView, { config } ) );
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
} );
