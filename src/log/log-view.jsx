import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { DataViews } from '@wordpress/dataviews/wp';
import { __, _n, sprintf } from '@wordpress/i18n';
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

	const hasFilters = '' !== status || ( filters?.length ?? 0 ) > 0;

	return hasFilters
		? __( 'No emails match the selected filters.', 'smtp' )
		: __( 'No emails logged yet.', 'smtp' );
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
		filters: [],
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
	const [ notice, setNotice ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );

	const fields = getFields( { showConnection } );
	const { search, sort } = view;
	// Clear log posts to the URL of the current view, so the redirect comes back to it.
	const actionConfig = useMemo(
		() => ( {
			...config,
			logUrl:
				config.logUrl &&
				getViewUrl( config.logUrl, { status, search, sort } ),
		} ),
		[ config, status, search, sort ]
	);
	const onDeleted = useCallback( ( count, ids ) => {
		setNotice(
			sprintf(
				/* translators: %d: number of deleted log entries */
				_n(
					'%d log entry deleted.',
					'%d log entries deleted.',
					count,
					'smtp'
				),
				count
			)
		);
		// The rows go right away. The request brings the counts and the entries that take their place.
		setResult( ( current ) => ( {
			...current,
			items: current.items.filter(
				( item ) => ! ids.includes( item.id )
			),
		} ) );
		setReload( ( current ) => current + 1 );
	}, [] );
	const actions = useMemo(
		() => getLogActions( config, onDeleted ),
		[ config, onDeleted ]
	);
	const path = `${ config.restPath }?${ buildQuery( {
		page: view.page,
		perPage: view.perPage,
		status,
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

				// The last page is gone, for example after all its entries were deleted.
				const lastPage = Math.max( 1, response.total_pages );

				if ( view.page > lastPage ) {
					setView( ( current ) => ( {
						...current,
						page: lastPage,
					} ) );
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
	}, [ path, queryKey, view.page, reload ] );

	const onChangeView = useCallback(
		( nextView ) => {
			const changed = [ 'filters', 'search', 'sort' ].some(
				( key ) =>
					JSON.stringify( nextView[ key ] ) !==
					JSON.stringify( view[ key ] )
			);

			setView( changed ? { ...nextView, page: 1 } : nextView );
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
			{ /* Always in the page, so screen readers announce the notice when it is added. */ }
			<div role="status">
				{ notice && (
					<div
						// A second delete can have the same text. A new element makes it announced again.
						key={ reload }
						className="notice notice-success inline"
					>
						<p>{ notice }</p>
					</div>
				) }
			</div>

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
