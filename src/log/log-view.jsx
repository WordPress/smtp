import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { DataViews } from '@wordpress/dataviews/wp';
import { __ } from '@wordpress/i18n';
import { getFields } from './fields';
import { buildQuery } from './query';

/**
 * Status tabs of the log.
 */
const STATUS_TABS = [
	{ value: '', label: __( 'All', 'smtp' ) },
	{ value: 'sent', label: __( 'Sent', 'smtp' ) },
	{ value: 'failed', label: __( 'Failed', 'smtp' ) },
];

/**
 * Empty result of the log endpoint.
 */
const EMPTY_RESULT = {
	items: [],
	total: 0,
	total_pages: 0,
	counts: { all: 0, sent: 0, failed: 0 },
	providers: [],
};

/**
 * Returns the result only when it belongs to the current query.
 *
 * Rows of another query must never be shown, for example after a filter changed
 * and its request failed, so an empty result is returned instead.
 *
 * @param {Object} result   Result of the endpoint, with the key of its query.
 * @param {string} queryKey Key of the current query.
 * @return {Object} Result to display.
 */
export function resolveResult( result, queryKey ) {
	return result.key === queryKey ? result : EMPTY_RESULT;
}

/**
 * Returns whether the log is narrowed by a status or a filter value.
 *
 * A primary filter is always in the view, so only a set value counts.
 *
 * @param {string}   status  Status filter, empty for all.
 * @param {Object[]} filters Active DataViews filters.
 * @return {boolean} Whether a filter narrows the log.
 */
export function hasActiveFilters( status, filters = [] ) {
	if ( '' !== status ) {
		return true;
	}

	return filters.some( ( { value } ) => {
		if ( Array.isArray( value ) ) {
			return value.some(
				( bound ) =>
					bound !== undefined && bound !== null && bound !== ''
			);
		}

		return value !== undefined && value !== null && value !== '';
	} );
}

/**
 * Returns the empty state message of the log.
 *
 * @param {string}   status  Status filter, empty for all.
 * @param {Object[]} filters Active DataViews filters.
 * @return {string} Message.
 */
export function getEmptyMessage( status, filters ) {
	return hasActiveFilters( status, filters )
		? __( 'No emails match the selected filters.', 'smtp' )
		: __( 'No emails logged yet.', 'smtp' );
}

/**
 * Primary filters of the log, shown as chips in the toolbar.
 */
const PRIMARY_FILTERS = [
	{ field: 'date', operator: 'between', value: undefined },
	{ field: 'provider', operator: 'is', value: undefined },
];

/**
 * Returns the filters of a view with the primary filters always present.
 *
 * DataViews shows a primary filter as a chip, but it only renders the chip
 * content when the field has an entry in view.filters. It also drops the entry
 * when the filter is reset, so the entry is restored here.
 *
 * @param {Object[]} filters Filters of the view.
 * @return {Object[]} Filters with both primary filters present.
 */
export function withPrimaryFilters( filters = [] ) {
	return PRIMARY_FILTERS.map(
		( primary ) =>
			filters.find( ( filter ) => filter.field === primary.field ) ?? {
				...primary,
			}
	);
}

/**
 * Renders the email log with DataViews.
 *
 * @param {Object} props        Component props.
 * @param {Object} props.config Configuration localized by PHP.
 * @return {Object} Rendered log.
 */
export default function LogView( { config } ) {
	const perPage = Number( config.perPage ) || 20;
	const showConnection = Boolean( config.showConnection );
	const [ view, setView ] = useState( () => ( {
		type: 'table',
		page: 1,
		perPage,
		filters: withPrimaryFilters(),
		// DataViews renders only the ids in view.fields, so all columns are listed.
		fields: getFields( { showConnection } ).map( ( field ) => field.id ),
	} ) );
	const [ status, setStatus ] = useState( '' );
	const [ result, setResult ] = useState( {
		...EMPTY_RESULT,
		key: '',
	} );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	const providers = result.providers ?? [];
	const fields = getFields( { showConnection, providers } );
	const queryKey = JSON.stringify( {
		page: view.page,
		perPage: view.perPage,
		status,
		filters: view.filters,
	} );
	const path = `${ config.restPath }?${ buildQuery( {
		page: view.page,
		perPage: view.perPage,
		status,
		filters: view.filters,
	} ) }`;

	useEffect( () => {
		let cancelled = false;

		setIsLoading( true );

		apiFetch( { path } )
			.then( ( response ) => {
				if ( cancelled ) {
					return;
				}

				setResult( { ...response, key: queryKey } );
				setError( '' );
			} )
			.catch( ( requestError ) => {
				if ( cancelled ) {
					return;
				}

				setError(
					requestError?.message ||
						__( 'The email log could not be loaded.', 'smtp' )
				);
				setResult( ( current ) =>
					current.key === queryKey
						? current
						: { ...EMPTY_RESULT, key: queryKey }
				);
			} )
			.finally( () => {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ path, queryKey ] );

	const onChangeView = useCallback(
		( nextView ) => {
			const nextFilters = withPrimaryFilters( nextView.filters );
			const filtersChanged =
				JSON.stringify( nextFilters ) !==
				JSON.stringify( view.filters ?? [] );

			setView(
				filtersChanged
					? { ...nextView, filters: nextFilters, page: 1 }
					: { ...nextView, filters: nextFilters }
			);
		},
		[ view.filters ]
	);

	const selectStatus = ( nextStatus ) => {
		setStatus( nextStatus );
		setView( ( current ) => ( { ...current, page: 1 } ) );
	};

	const visible = resolveResult( result, queryKey );
	const counts = visible.counts;

	return (
		<>
			<nav
				className="nav-tab-wrapper"
				aria-label={ __( 'Status filter', 'smtp' ) }
			>
				{ STATUS_TABS.map( ( tab ) => {
					const isCurrent = tab.value === status;

					return (
						<button
							key={ tab.value || 'all' }
							type="button"
							className={ `nav-tab${
								isCurrent ? ' nav-tab-active' : ''
							}` }
							aria-current={ isCurrent ? 'page' : undefined }
							onClick={ () => selectStatus( tab.value ) }
						>
							{ tab.label }{ ' ' }
							<span className="count">
								({ counts[ tab.value || 'all' ] ?? 0 })
							</span>
						</button>
					);
				} ) }
			</nav>

			{ error && (
				<div className="notice notice-error inline">
					<p>{ error }</p>
				</div>
			) }

			<DataViews
				data={ visible.items }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				defaultLayouts={ { table: {} } }
				paginationInfo={ {
					totalItems: visible.total,
					totalPages: Math.max( 1, visible.total_pages ),
				} }
				getItemId={ ( item ) => String( item.id ) }
				isLoading={ isLoading }
				search={ false }
				config={ { perPageSizes: [ perPage ] } }
				empty={ <p>{ getEmptyMessage( status, view.filters ) }</p> }
			/>
		</>
	);
}
