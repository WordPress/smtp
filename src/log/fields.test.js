import { describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { getFields } from './fields';

describe( 'getFields', () => {
	it( 'lists the columns of the log', () => {
		expect( getFields().map( ( field ) => field.id ) ).toEqual( [
			'date',
			'recipient',
			'subject',
			'status',
			'error',
			'provider',
		] );
	} );

	it( 'adds the connection column only when there are several connections', () => {
		expect(
			getFields( { showConnection: true } ).map( ( field ) => field.id )
		).toContain( 'connection' );
	} );

	it( 'offers only the providers that appear in the log', () => {
		const providers = [
			{ value: 'default', label: 'WordPress default' },
			{ value: 'smtp', label: 'Generic SMTP' },
		];

		const field = getFields( { providers } ).find(
			( candidate ) => candidate.id === 'provider'
		);

		expect( field.elements ).toEqual( providers );
		expect( field.filterBy ).toEqual( {
			operators: [ 'is' ],
			isPrimary: true,
		} );
	} );

	it( 'filters the date by a range', () => {
		const field = getFields().find(
			( candidate ) => candidate.id === 'date'
		);

		expect( field.filterBy ).toEqual( {
			operators: [ 'between' ],
			isPrimary: true,
		} );
	} );

	it( 'lets the long values wrap', () => {
		const fields = Object.fromEntries(
			getFields().map( ( field ) => [ field.id, field ] )
		);

		[ 'recipient', 'subject', 'error' ].forEach( ( id ) => {
			expect(
				renderToStaticMarkup(
					fields[ id ].render( { item: { [ id ]: 'a <b>' } } )
				)
			).toBe( '<span class="smtp-log-wrap">a &lt;b&gt;</span>' );
		} );
	} );

	it( 'renders the labels computed by the server', () => {
		const fields = Object.fromEntries(
			getFields( { showConnection: true } ).map( ( field ) => [
				field.id,
				field,
			] )
		);
		const item = {
			date: '2026-12-13 10:00:00',
			date_formatted: 'December 13, 2026 10:00',
			status: 'failed',
			status_label: 'Failed',
			provider: 'smtp',
			provider_label: 'Generic SMTP',
			connection_label: 'Default',
		};

		expect( fields.date.render( { item } ) ).toBe(
			'December 13, 2026 10:00'
		);
		expect( renderToStaticMarkup( fields.status.render( { item } ) ) ).toBe(
			'<span class="smtp-log-status smtp-log-status--failed">Failed</span>'
		);
		expect( fields.provider.render( { item } ) ).toBe( 'Generic SMTP' );
		expect( fields.connection.getValue( { item } ) ).toBe( 'Default' );
	} );
} );
