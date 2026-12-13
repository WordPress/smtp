/**
 * Builds the query string of the log request.
 *
 * @param {Object}   options         Query options.
 * @param {number}   options.page    Page number.
 * @param {number}   options.perPage Entries per page.
 * @param {string}   options.status  Status filter, empty for all.
 * @param {Object[]} options.filters DataViews filters.
 * @return {string} Query string.
 */
export function buildQuery( { page, perPage, status, filters = [] } ) {
	const params = new URLSearchParams();

	params.set( 'page', String( Math.max( 1, Number( page ) || 1 ) ) );
	params.set( 'per_page', String( Math.max( 1, Number( perPage ) || 20 ) ) );

	if ( status ) {
		params.set( 'status', status );
	}

	Object.entries( filtersToQuery( filters ) ).forEach( ( [ key, value ] ) => {
		params.set( key, value );
	} );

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
			const [ after, before ] = value;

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
