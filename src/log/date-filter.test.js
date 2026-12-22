// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import LogView from './log-view.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
// jsdom lacks these, which DataViews and its popovers use.
globalThis.ResizeObserver = class {
	observe() {}
	unobserve() {}
	disconnect() {}
};
window.matchMedia = () => ( {
	matches: false,
	addEventListener() {},
	removeEventListener() {},
	addListener() {},
	removeListener() {},
} );

vi.mock( '@wordpress/api-fetch', () => ( { default: vi.fn() } ) );

describe( 'Date filter', () => {
	it( 'gets its date inputs from DataViews', async () => {
		apiFetch.mockResolvedValue( {
			items: [],
			total: 0,
			total_pages: 0,
			counts: { all: 0, sent: 0, failed: 0 },
			providers: [],
		} );

		const container = document.createElement( 'div' );
		document.body.appendChild( container );
		const root = createRoot( container );

		await act( async () => {
			root.render(
				createElement( LogView, {
					config: { restPath: '/smtp/v1/logs' },
				} )
			);
		} );

		const click = async ( label ) => {
			const target = [
				...document.querySelectorAll( 'button, [role="button"]' ),
			].find( ( button ) =>
				( button.textContent || button.ariaLabel || '' ).includes(
					label
				)
			);
			await act( async () => {
				target.click();
			} );
		};

		if ( ! document.body.textContent.includes( 'Add filter' ) ) {
			await click( 'Filter' );
		}
		await click( 'Date' );

		expect(
			document.querySelectorAll( 'input[type="date"]' )
		).toHaveLength( 2 );

		await act( async () => {
			root.unmount();
		} );
		container.remove();
	} );
} );
