import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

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
 * @param {Object}   options                Options.
 * @param {boolean}  options.showConnection Whether to add the Connection column.
 * @param {Object[]} options.providers      Providers that appear in the log.
 * @return {Object[]} DataViews fields.
 */
export function getFields( { showConnection = false, providers = [] } = {} ) {
	const fields = [
		{
			id: 'date',
			label: __( 'Date', 'smtp' ),
			type: 'date',
			enableSorting: true,
			enableHiding: false,
			enableGlobalSearch: false,
			filterBy: {
				operators: [ 'between' ],
				isPrimary: true,
			},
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
			elements: providers,
			filterBy: {
				operators: [ 'is' ],
				isPrimary: true,
			},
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
