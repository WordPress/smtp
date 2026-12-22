import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { DataViews } from '@wordpress/dataviews/wp';
import { __ } from '@wordpress/i18n';
import { Tabs } from '@wordpress/ui';
import { ClearLog, getLogActions } from './actions';
import { getFields } from './fields';
import { buildQuery, getStatusUrl } from './query';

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
 * @param {string}   status  Status filter, empty for all.
 * @param {Object[]} filters Active DataViews filters.
 * @return {string} Message.
 */
export function getEmptyMessage( status, filters ) {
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

	const fields = getFields( { showConnection } );
	const actions = useMemo( () => getLogActions( config ), [ config ] );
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
			const filtersChanged =
				JSON.stringify( nextView.filters ?? [] ) !==
				JSON.stringify( view.filters ?? [] );

			setView( filtersChanged ? { ...nextView, page: 1 } : nextView );
		},
		[ view.filters ]
	);

	const selectStatus = ( nextStatus ) => {
		if ( typeof window !== 'undefined' && window.history?.replaceState ) {
			window.history.replaceState(
				window.history.state,
				'',
				getStatusUrl( window.location.href, nextStatus )
			);
		}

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
				search={ false }
				config={ { perPageSizes: [ perPage ] } }
				empty={ <p>{ getEmptyMessage( status, view.filters ) }</p> }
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
							<DataViews.FiltersToggle />
							<ClearLog config={ config } total={ total } />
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
