import { describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { ClearLog, getLogActions } from './actions';

vi.mock( '@wordpress/components', () => ( {
	Button: ( { children, variant, isDestructive, ...props } ) =>
		createElement(
			'button',
			{
				'data-variant': variant,
				'data-destructive': isDestructive,
				...props,
			},
			children
		),
	Modal: ( { children } ) => createElement( 'div', null, children ),
} ) );

const config = {
	logUrl: 'https://example.org/wp-admin/tools.php?page=smtp&tab=log',
	deleteNonce: 'nonce',
};

describe( 'log delete actions', () => {
	it( 'offers delete for one or several entries', () => {
		const action = getLogActions( config, () => {} )[ 0 ];
		const html = ( items ) =>
			renderToStaticMarkup(
				createElement( action.RenderModal, {
					items,
					closeModal: () => {},
				} )
			);

		expect( action.id ).toBe( 'delete' );
		expect( action.supportsBulk ).toBe( true );
		expect( html( [ { id: 1 } ] ) ).toContain( 'Delete this log entry?' );
		expect( html( [ { id: 1 }, { id: 2 } ] ) ).toContain(
			'Delete 2 log entries?'
		);
	} );

	it( 'hides Clear log when the log is empty', () => {
		expect(
			renderToStaticMarkup(
				createElement( ClearLog, { config, total: 0 } )
			)
		).toBe( '' );
		expect(
			renderToStaticMarkup(
				createElement( ClearLog, { config, total: 2 } )
			)
		).toContain( 'Clear log' );
	} );
} );
