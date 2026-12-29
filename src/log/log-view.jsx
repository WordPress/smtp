import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { DataViews } from '@wordpress/dataviews/wp';
import { __ } from '@wordpress/i18n';
import { Tabs } from '@wordpress/ui';
import { ClearLog, getLogActions } from './actions';
import { getFields } from './fields';
import { buildQuery, getViewFromUrl, getViewUrl } from './query';

/**
 * Status tabs of the log.
 */
const STATUS_TABS = [
	{ value: '', label: __( 'All', 'smtp' ) },
	{ value: 'sent', label: __( 'Sent', 'smtp' ) },
	{ value: 'failed', label: __( 'Failed', 'smtp' ) },
];

/**
 * Returns the status filter from a URL query string.
 *
 * @param {string} search Query string, including the leading question mark.
 * @return {string} `sent`, `failed`, or an empty string for All.
 */
export function getInitialStatus( search ) {
	const status = new URLSearchParams( search ).get( 'status' );

	return STATUS_TABS.some(
		( tab ) => '' !== tab.value && tab.value === status
	)
		? status
		: '';
}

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
 * Returns whether the result belongs to another query and is still loading.
 *
 * DataViews must treat this state as loading, or its page clamp sees a total of zero
 * and resets pagination before the request for the next page starts.
 *
 * @param {Object} result   Result of the endpoint, with the key of its query.
 * @param {string} queryKey Key of the current query.
 * @return {boolean} Whether a result for the current query is still pending.
 */
export function isQueryPending( result, queryKey ) {
	return result.key !== queryKey;
}

/**
 * Returns the empty state message of the log.
 *
 * @param {Object}   options         State of the view.
 * @param {string}   options.status  Status filter, empty for all.
 * @param {Object[]} options.filters Active DataViews filters.
 * @param {string}   options.search  Search text.
 * @param {boolean}  options.failed  Whether the request failed.
 * @return {string} Message.
 */
export function getEmptyMessage( { status, filters, search, failed } ) {
	// A failed request says nothing about what the log holds.
	if ( failed ) {
		return __( 'The email log could not be loaded.', 'smtp' );
	}

	if ( search?.trim() ) {
		return __( 'No emails match your search.', 'smtp' );
	}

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
		...getViewFromUrl(
			typeof window === 'undefined' ? '' : window.location.search
		),
		// DataViews renders only the ids in view.fields, so all columns are listed.
		fields: getFields( { showConnection } ).map( ( field ) => field.id ),
	} ) );
	const [ status, setStatus ] = useState( () =>
		getInitialStatus(
			typeof window === 'undefined' ? '' : window.location.search
		)
	);
	const [ result, setResult ] = useState( {
		...EMPTY_RESULT,
		key: '',
	} );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	// The last providers stay while a request is pending, so the Provider filter keeps its options.
	const fields = getFields( {
		showConnection,
		providers: result.providers ?? [],
	} );
	const { search, sort } = view;
	// A delete posts to the URL of the current view, so the redirect comes back to it.
	const actionConfig = useMemo(
		() => ( {
			...config,
			logUrl:
				config.logUrl &&
				getViewUrl( config.logUrl, { status, search, sort } ),
		} ),
		[ config, status, search, sort ]
	);
	const actions = useMemo(
		() => getLogActions( actionConfig ),
		[ actionConfig ]
	);
	const path = `${ config.restPath }?${ buildQuery( {
		page: view.page,
		perPage: view.perPage,
		status,
		filters: view.filters,
		search,
		sort,
	} ) }`;
	const queryKey = JSON.stringify( { path, filters: view.filters } );

	// The address bar follows the view, so a reload shows the same list.
	useEffect( () => {
		window.history.replaceState(
			window.history.state,
			'',
			getViewUrl( window.location.href, { status, search, sort } )
		);
	}, [ status, search, sort ] );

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
				// The totals stay: with one page DataViews would leave the failed page, and the
				// request of page 1 would then clear the error.
				setResult( ( current ) =>
					current.key === queryKey
						? current
						: {
								...current,
								items: [],
								key: queryKey,
							}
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
			const changed =
				JSON.stringify( nextFilters ) !==
					JSON.stringify( view.filters ?? [] ) ||
				[ 'search', 'sort' ].some(
					( key ) =>
						JSON.stringify( nextView[ key ] ) !==
						JSON.stringify( view[ key ] )
				);

			setView(
				changed
					? { ...nextView, filters: nextFilters, page: 1 }
					: { ...nextView, filters: nextFilters }
			);
		},
		[ view ]
	);

	const selectStatus = ( nextStatus ) => {
		setStatus( nextStatus );
		setView( ( current ) => ( { ...current, page: 1 } ) );
	};

	const queryPending = isQueryPending( result, queryKey );
	const visible = resolveResult( result, queryKey );
	// The last counts and total stay while a request is pending, so the tabs and Clear log do not flash.
	const { counts, total } = result;

	return (
		<>
			{ error && (
				<div className="notice notice-error inline" role="alert">
					<p>{ error }</p>
				</div>
			) }

			<DataViews
				data={ visible.items }
				fields={ fields }
				view={ view }
				onChangeView={ onChangeView }
				actions={ actions }
				defaultLayouts={ { table: {} } }
				paginationInfo={ {
					totalItems: visible.total,
					totalPages: Math.max( 1, visible.total_pages ),
				} }
				getItemId={ ( item ) => String( item.id ) }
				isLoading={ isLoading || queryPending }
				config={ { perPageSizes: [ perPage ] } }
				empty={
					<p>
						{ getEmptyMessage( {
							status,
							filters: view.filters,
							search,
							failed: '' !== error,
						} ) }
					</p>
				}
			>
				<Tabs.Root
					value={ status || 'all' }
					onValueChange={ ( value ) =>
						selectStatus( 'all' === value ? '' : value )
					}
				>
					<div className="smtp-log-toolbar">
						<Tabs.List
							variant="minimal"
							aria-label={ __( 'Status filter', 'smtp' ) }
						>
							{ STATUS_TABS.map( ( tab ) => (
								<Tabs.Tab
									key={ tab.value || 'all' }
									value={ tab.value || 'all' }
								>
									{ tab.label }{ ' ' }
									<span className="smtp-log-count">
										({ counts[ tab.value || 'all' ] ?? 0 })
									</span>
								</Tabs.Tab>
							) ) }
						</Tabs.List>
						<div className="smtp-log-toolbar-end">
							<DataViews.Search
								label={ __( 'Search emails', 'smtp' ) }
							/>
							<DataViews.FiltersToggle />
							<ClearLog config={ actionConfig } total={ total } />
							<DataViews.ViewConfig />
						</div>
					</div>

					{ /* Every tab needs its own panel. Only the selected one mounts its content. */ }
					{ STATUS_TABS.map( ( tab ) => (
						<Tabs.Panel
							key={ tab.value || 'all' }
							value={ tab.value || 'all' }
						>
							<DataViews.FiltersToggled />
							<DataViews.Layout />
							<DataViews.Footer />
						</Tabs.Panel>
					) ) }
				</Tabs.Root>
			</DataViews>
		</>
	);
}
