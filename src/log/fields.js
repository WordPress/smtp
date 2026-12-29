import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Renders a long value so it wraps. DataViews keeps a cell on one line and lets the text run over
 * the next column.
 *
 * @param {string} value Log value.
 * @return {Object} Element.
 */
const renderWrapped = ( value ) =>
	createElement( 'span', { className: 'smtp-log-wrap' }, value );

/**
 * Returns the columns of the email log.
 *
 * @param {Object}  options                Options.
 * @param {boolean} options.showConnection Whether to add the Connection column.
 * @return {Object[]} DataViews fields.
 */
export function getFields( { showConnection = false } = {} ) {
	const fields = [
		{
			id: 'date',
			label: __( 'Date', 'smtp' ),
			type: 'date',
			enableSorting: true,
			enableHiding: false,
			enableGlobalSearch: false,
			filterBy: false,
			getValue: ( { item } ) => item.date,
			render: ( { item } ) => item.date_formatted,
		},
		{
			id: 'recipient',
			label: __( 'To', 'smtp' ),
			type: 'text',
			enableSorting: false,
			enableGlobalSearch: false,
			filterBy: false,
			render: ( { item } ) => renderWrapped( item.recipient ),
		},
		{
			id: 'subject',
			label: __( 'Subject', 'smtp' ),
			type: 'text',
			enableSorting: false,
			enableGlobalSearch: false,
			filterBy: false,
			render: ( { item } ) => renderWrapped( item.subject ),
		},
		{
			id: 'status',
			label: __( 'Status', 'smtp' ),
			type: 'text',
			enableSorting: true,
			enableGlobalSearch: false,
			filterBy: false,
			render: ( { item } ) =>
				createElement(
					'span',
					{
						className: `smtp-log-status smtp-log-status--${ item.status }`,
					},
					item.status_label
				),
		},
		{
			id: 'error',
			label: __( 'Error', 'smtp' ),
			type: 'text',
			enableSorting: false,
			enableGlobalSearch: false,
			filterBy: false,
			render: ( { item } ) => renderWrapped( item.error ),
		},
		{
			id: 'provider',
			label: __( 'Provider', 'smtp' ),
			type: 'text',
			enableSorting: false,
			enableGlobalSearch: false,
			filterBy: false,
			render: ( { item } ) => item.provider_label,
		},
	];

	// Single connection sites keep the columns they always had.
	if ( showConnection ) {
		fields.push( {
			id: 'connection',
			label: __( 'Connection', 'smtp' ),
			type: 'text',
			enableSorting: false,
			enableGlobalSearch: false,
			filterBy: false,
			getValue: ( { item } ) => item.connection_label,
		} );
	}

	return fields;
}

/**
 * Returns the details of an email that only the single entry view shows.
 *
 * They are not columns of the table: most of them are empty for entries logged before the details
 * were stored, and the view leaves out the empty ones.
 *
 * @return {Object[]} Fields, with an `id` that is the key of the log entry.
 */
export function getDetailFields() {
	return [
		{ id: 'from_address', label: __( 'From', 'smtp' ) },
		{ id: 'reply_to', label: __( 'Reply-To', 'smtp' ) },
		{ id: 'cc', label: __( 'Cc', 'smtp' ) },
		{ id: 'bcc', label: __( 'Bcc', 'smtp' ) },
		{ id: 'content_type', label: __( 'Content type', 'smtp' ) },
		{ id: 'message_id', label: __( 'Message ID', 'smtp' ) },
		{
			id: 'duration_ms',
			label: __( 'Duration', 'smtp' ),
			render: ( { item } ) =>
				sprintf(
					/* translators: %d: time in milliseconds */
					__( '%d ms', 'smtp' ),
					item.duration_ms
				),
		},
	];
}
