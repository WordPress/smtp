/**
 * Sortable field ids, mapped to the column names of the endpoint.
 */
const SORT_COLUMNS = { date: 'created_at', status: 'status' };

/**
 * Sort order of an untouched log: newest first.
 */
export const DEFAULT_SORT = { field: 'date', direction: 'desc' };

/**
 * Returns the search and sort order from a URL query string.
 *
 * The parameter names are the ones `Log_Actions::get_log_url()` keeps after a delete.
 *
 * @param {string} query Query string, including the leading question mark.
 * @return {{search: string, sort: Object}} Search text and DataViews sort.
 */
export function getViewFromUrl( query ) {
	const params = new URLSearchParams( query );
	const orderby = params.get( 'orderby' );
	const field = Object.keys( SORT_COLUMNS ).find(
		( id ) => SORT_COLUMNS[ id ] === orderby
	);

	return {
		search: ( params.get( 's' ) ?? '' ).trim(),
		sort: field
			? {
					field,
					direction:
						'desc' === params.get( 'order' ) ? 'desc' : 'asc',
				}
			: DEFAULT_SORT,
	};
}

/**
 * Returns whether a sort differs from the default one.
 *
 * @param {Object|undefined} sort DataViews sort.
 * @return {boolean} Whether the sort has to be sent.
 */
function isCustomSort( sort ) {
	return (
		Boolean( SORT_COLUMNS[ sort?.field ] ) &&
		( sort.field !== DEFAULT_SORT.field ||
			sort.direction !== DEFAULT_SORT.direction )
	);
}

/**
 * Builds the query string of the log request.
 *
 * @param {Object}   options         Query options.
 * @param {number}   options.page    Page number.
 * @param {number}   options.perPage Entries per page.
 * @param {string}   options.status  Status filter, empty for all.
 * @param {Object[]} options.filters DataViews filters.
 * @param {string}   options.search  Search text, empty for none.
 * @param {Object}   options.sort    DataViews sort.
 * @return {string} Query string.
 */
export function buildQuery( {
	page,
	perPage,
	status,
	filters = [],
	search,
	sort,
} ) {
	const params = new URLSearchParams();

	params.set( 'page', String( Math.max( 1, Number( page ) || 1 ) ) );
	params.set( 'per_page', String( Math.max( 1, Number( perPage ) || 20 ) ) );

	if ( status ) {
		params.set( 'status', status );
	}

	Object.entries( filtersToQuery( filters ) ).forEach( ( [ key, value ] ) => {
		params.set( key, value );
	} );

	if ( search?.trim() ) {
		params.set( 'search', search.trim() );
	}

	if ( isCustomSort( sort ) ) {
		params.set( 'orderby', SORT_COLUMNS[ sort.field ] );
		params.set( 'order', 'asc' === sort.direction ? 'asc' : 'desc' );
	}

	return params.toString();
}

/**
 * Maps the DataViews filters to the parameters of the endpoint.
 *
 * @param {Object[]} filters DataViews filters.
 * @return {Object} Query parameters.
 */
export function filtersToQuery( filters = [] ) {
	const query = {};

	filters.forEach( ( { field, operator, value } ) => {
		if (
			field === 'date' &&
			operator === 'between' &&
			Array.isArray( value )
		) {
			let [ after, before ] = value;

			// A reversed range would match nothing, so read it the other way round.
			if ( after && before && after > before ) {
				[ after, before ] = [ before, after ];
			}

			if ( after ) {
				query.after = after;
			}

			if ( before ) {
				query.before = before;
			}
		}

		if ( field === 'provider' && operator === 'is' && value ) {
			query.provider = value;
		}
	} );

	return query;
}

/**
 * Returns an admin URL of the current view, preserving the other parameters.
 *
 * @param {string} currentUrl     URL to start from.
 * @param {Object} options        View.
 * @param {string} options.status Status filter, empty for All.
 * @param {string} options.search Search text, empty for none.
 * @param {Object} options.sort   DataViews sort.
 * @return {string} Relative URL for history.replaceState() or a form action.
 */
export function getViewUrl( currentUrl, { status, search, sort } ) {
	const url = new URL( currentUrl );
	const custom = isCustomSort( sort );
	const values = {
		status: [ 'sent', 'failed' ].includes( status ) ? status : '',
		s: search?.trim() ?? '',
		orderby: custom ? SORT_COLUMNS[ sort.field ] : '',
		order: custom ? sort.direction : '',
	};

	Object.entries( values ).forEach( ( [ key, value ] ) => {
		if ( value ) {
			url.searchParams.set( key, value );
		} else {
			url.searchParams.delete( key );
		}
	} );

	return `${ url.pathname }${ url.search }${ url.hash }`;
}
