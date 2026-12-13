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
