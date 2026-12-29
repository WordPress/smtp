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
};

function render( entry, showConnection = true ) {
	return renderToStaticMarkup(
		createElement( LogDetails, {
			item: entry,
			fields: getFields( { showConnection } ),
		} )
	);
}

const wrapped = ( value ) => `<span class="smtp-log-wrap">${ value }</span>`;

describe( 'LogDetails', () => {
	it( 'lists every field with its label and displayed value', () => {
		const html = render( item );

		[
			[ 'Date', item.date_formatted ],
			[ 'To', wrapped( item.recipient ) ],
			[ 'Subject', wrapped( '&lt;b&gt;Hello&lt;/b&gt;' ) ],
			[ 'Error', wrapped( item.error ) ],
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
} );
