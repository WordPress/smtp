import { describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { ClearLog, getLogActions, LogDeleteForm } from './actions';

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

describe( 'log view action', () => {
	it( 'opens the details of one entry', () => {
		const action = getLogActions( config ).find(
			( { id } ) => 'view' === id
		);
		const html = renderToStaticMarkup(
			createElement( action.RenderModal, {
				items: [ { id: 1, subject: 'Hello' } ],
				closeModal: () => {},
			} )
		);

		expect( action.supportsBulk ).toBeFalsy();
		expect( html ).toContain( 'Hello' );
	} );
} );

describe( 'log delete actions', () => {
	it( 'offers bulk delete with a native POST form', () => {
		const action = getLogActions( config ).find(
			( { id } ) => 'delete' === id
		);
		const html = renderToStaticMarkup(
			createElement( action.RenderModal, {
				items: [ { id: 1 }, { id: 2 } ],
				closeModal: () => {},
			} )
		);

		expect( action.id ).toBe( 'delete' );
		expect( action.supportsBulk ).toBe( true );
		expect( html ).toContain( 'method="post"' );
		expect( html ).toContain(
			'action="https://example.org/wp-admin/tools.php?page=smtp&amp;tab=log"'
		);
		expect( html ).toContain( 'name="_wpnonce" value="nonce"' );
		expect( html ).toContain( 'name="action" value="delete"' );
		expect( html ).toContain( 'name="email[]" value="1"' );
		expect( html ).toContain( 'name="email[]" value="2"' );
		expect( html ).toContain( 'Delete 2 log entries?' );
	} );

	it( 'uses the singular confirmation for one entry', () => {
		const html = renderToStaticMarkup(
			createElement( LogDeleteForm, {
				config,
				items: [ { id: 1 } ],
				onCancel: () => {},
			} )
		);

		expect( html ).toContain( 'Delete this log entry?' );
	} );

	it( 'clears the log with its own POST field', () => {
		const html = renderToStaticMarkup(
			createElement( LogDeleteForm, {
				config,
				items: [],
				clear: true,
				onCancel: () => {},
			} )
		);

		expect( html ).toContain( 'name="smtp_clear_log" value="1"' );
		expect( html ).toContain( 'Delete every entry of the email log?' );
		expect( html ).not.toContain( 'name="email[]"' );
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
