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
 * Returns an admin URL with the selected status, preserving the other parameters.
 *
 * @param {string} currentUrl Current URL.
 * @param {string} status     Status filter, empty for All.
 * @return {string} Relative URL for history.replaceState().
 */
export function getStatusUrl( currentUrl, status ) {
	const url = new URL( currentUrl );

	if ( [ 'sent', 'failed' ].includes( status ) ) {
		url.searchParams.set( 'status', status );
	} else {
		url.searchParams.delete( 'status' );
	}

	return `${ url.pathname }${ url.search }${ url.hash }`;
}
