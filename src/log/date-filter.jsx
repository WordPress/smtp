import { TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Returns the two ends of a date range.
 *
 * @param {string[]|undefined} value Value of the filter, normally an array of two dates.
 * @return {string[]} Start and end date, empty when not set.
 */
export function getRange( value ) {
	const range = Array.isArray( value ) ? value : [];

	return [ range[ 0 ] ?? '', range[ 1 ] ?? '' ];
}

/**
 * Returns a date range with one end changed.
 *
 * @param {string[]|undefined} value Value of the filter.
 * @param {number}             index End to change, 0 for the start and 1 for the end.
 * @param {string}             next  New date.
 * @return {string[]} Updated range.
 */
export function setRange( value, index, next ) {
	const range = getRange( value );
	range[ index ] = next;

	return range;
}

/**
 * Renders the start and end date of the Date filter.
 *
 * DataViews renders no filter input without an Edit control, so the field
 * brings its own two date inputs.
 *
 * @param {Object}                 props          Component props.
 * @param {Object}                 props.data     Values of the active filters.
 * @param {Object}                 props.field    Field of the filter.
 * @param {(data: Object) => void} props.onChange Receives the updated filter values.
 * @return {Object} Date range inputs.
 */
export default function DateRangeFilter( { data, field, onChange } ) {
	const [ after, before ] = getRange( data?.[ field.id ] );

	const update = ( index, next ) => {
		onChange( {
			...data,
			[ field.id ]: setRange( data?.[ field.id ], index, next ),
		} );
	};

	return (
		<div className="smtp-log-date-filter">
			<TextControl
				label={ __( 'From', 'smtp' ) }
				type="date"
				value={ after }
				onChange={ ( next ) => update( 0, next ) }
			/>
			<TextControl
				label={ __( 'To', 'smtp' ) }
				type="date"
				value={ before }
				onChange={ ( next ) => update( 1, next ) }
			/>
		</div>
	);
}
