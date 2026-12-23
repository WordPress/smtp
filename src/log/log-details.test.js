import { describe, expect, it, vi } from 'vitest';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { getFields } from './fields';
import LogDetails from './log-details.jsx';

vi.mock( '@wordpress/components', () => ( {
	Notice: ( { children } ) =>
		createElement( 'div', { role: 'note' }, children ),
} ) );

const item = {
	id: 1,
	date: '2026-12-15 10:00:00',
	date_formatted: 'December 15, 2026 10:00 am',
	recipient: 'to@example.org',
	subject: '<b>Hello</b>',
	status: 'failed',
	status_label: 'Failed',
	error: 'SMTP Error: Could not authenticate.',
	provider: 'smtp',
	provider_label: 'Other SMTP',
	connection_label: 'Sponsors team',
	hint: 'The server rejected the login.',
	cc: 'Cc Person <cc@example.org>',
	bcc: '',
	reply_to: 'Reply Person <reply@example.org>',
	from_address: 'WordPress <wordpress@example.org>',
	content_type: 'text/html',
	message_id: '<abc123@example.org>',
	duration_ms: 245,
	initiator: 'core|plugin:woocommerce',
	initiator_label: 'WordPress core, via WooCommerce',
};

function render( entry, showConnection = true ) {
	return renderToStaticMarkup(
		createElement( LogDetails, {
			item: entry,
			fields: getFields( { showConnection } ),
		} )
	);
}

describe( 'LogDetails', () => {
	it( 'lists every field with its label and displayed value', () => {
		const html = render( item );

		[
			[ 'Date', item.date_formatted ],
			[ 'To', item.recipient ],
			[ 'Subject', '&lt;b&gt;Hello&lt;/b&gt;' ],
			[ 'Error', item.error ],
			[ 'Provider', item.provider_label ],
			[ 'Connection', item.connection_label ],
		].forEach( ( [ label, value ] ) => {
			expect( html ).toContain(
				`<dt>${ label }</dt><dd>${ value }</dd>`
			);
		} );
		expect( html ).toContain(
			'<dt>Status</dt><dd><span class="smtp-log-status smtp-log-status--failed">Failed</span></dd>'
		);
	} );

	it( 'shows the hint of a failed entry', () => {
		expect( render( item ) ).toContain( `<div role="note">${ item.hint }` );
	} );

	it( 'shows no hint when there is none', () => {
		expect( render( { ...item, hint: '' } ) ).not.toContain(
			'role="note"'
		);
	} );

	it( 'shows the details of the email that were stored', () => {
		const html = render( item );

		[
			[ 'Source', 'WordPress core, via WooCommerce' ],
			[ 'From', 'WordPress &lt;wordpress@example.org&gt;' ],
			[ 'Reply-To', 'Reply Person &lt;reply@example.org&gt;' ],
			[ 'Cc', 'Cc Person &lt;cc@example.org&gt;' ],
			[ 'Content type', 'text/html' ],
			[ 'Message ID', '&lt;abc123@example.org&gt;' ],
			[ 'Duration', '245 ms' ],
		].forEach( ( [ label, value ] ) => {
			expect( html ).toContain(
				`<dt>${ label }</dt><dd>${ value }</dd>`
			);
		} );
	} );

	it( 'leaves out the details that are empty', () => {
		const html = render( item );

		expect( html ).not.toContain( '<dt>Bcc</dt>' );
	} );

	it( 'shows no detail for an entry logged before they were stored', () => {
		const html = render( {
			...item,
			cc: '',
			reply_to: '',
			from_address: '',
			content_type: '',
			message_id: '',
			duration_ms: null,
			initiator: '',
			initiator_label: '',
		} );

		[
			'Source',
			'From',
			'Reply-To',
			'Cc',
			'Content type',
			'Message ID',
			'Duration',
		].forEach( ( label ) => {
			expect( html ).not.toContain( `<dt>${ label }</dt>` );
		} );
		expect( html ).toContain( '<dt>Subject</dt>' );
	} );
} );
