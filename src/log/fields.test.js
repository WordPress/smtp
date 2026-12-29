import { describe, expect, it } from 'vitest';
import { renderToStaticMarkup } from 'react-dom/server';
import { createElement } from '@wordpress/element';
import { Badge } from '@wordpress/ui';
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
		const badge = ( intent, label ) =>
			renderToStaticMarkup( createElement( Badge, { intent }, label ) );

		expect( renderToStaticMarkup( fields.status.render( { item } ) ) ).toBe(
			badge( 'high', 'Failed' )
		);
		expect(
			renderToStaticMarkup(
				fields.status.render( {
					item: { ...item, status: 'sent', status_label: 'Sent' },
				} )
			)
		).toBe( badge( 'stable', 'Sent' ) );
		expect( badge( 'high', 'Failed' ) ).not.toBe(
			badge( 'stable', 'Failed' )
		);
		expect( fields.provider.render( { item } ) ).toBe( 'Generic SMTP' );
		expect( fields.connection.getValue( { item } ) ).toBe( 'Default' );
	} );
} );
