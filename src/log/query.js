/**
 * Builds the query string of the log request.
 *
 * @param {Object} options         Query options.
 * @param {number} options.page    Page number.
 * @param {number} options.perPage Entries per page.
 * @param {string} options.status  Status filter, empty for all.
 * @return {string} Query string.
 */
export function buildQuery( { page, perPage, status } ) {
	const params = new URLSearchParams();

	params.set( 'page', String( Math.max( 1, Number( page ) || 1 ) ) );
	params.set( 'per_page', String( Math.max( 1, Number( perPage ) || 20 ) ) );

	if ( status ) {
		params.set( 'status', status );
	}

	return params.toString();
}
