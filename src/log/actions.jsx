import apiFetch from '@wordpress/api-fetch';
import { Button, Modal } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Renders the buttons of a delete confirmation.
 *
 * @param {Object}     props          Component props.
 * @param {boolean}    props.isBusy   Whether the entries are being deleted.
 * @param {() => void} props.onCancel Closes the confirmation.
 * @return {Object} Rendered buttons.
 */
function DeleteButtons( { isBusy = false, onCancel } ) {
	return (
		<div className="smtp-log-delete-buttons">
			<Button variant="tertiary" disabled={ isBusy } onClick={ onCancel }>
				{ __( 'Cancel', 'smtp' ) }
			</Button>
			<Button
				variant="primary"
				isDestructive
				isBusy={ isBusy }
				disabled={ isBusy }
				type="submit"
			>
				{ __( 'Delete', 'smtp' ) }
			</Button>
		</div>
	);
}

/**
 * Renders the confirmation that deletes log entries through the REST API.
 *
 * @param {Object}                  props            Component props.
 * @param {Object}                  props.config     Configuration localized by PHP.
 * @param {Object[]}                props.items      Log entries to delete.
 * @param {() => void}              props.closeModal Closes the confirmation.
 * @param {(number, Array) => void} props.onDeleted  Receives the number of deleted entries and their IDs.
 * @return {Object} Rendered confirmation form.
 */
export function DeleteEntriesForm( { config, items, closeModal, onDeleted } ) {
	const [ isBusy, setIsBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const onSubmit = async ( event ) => {
		event.preventDefault();

		const ids = items.map( ( item ) => item.id );

		setIsBusy( true );
		setError( '' );

		let response;

		try {
			response = await apiFetch( {
				path: config.restPath,
				method: 'DELETE',
				data: { ids },
			} );
		} catch ( requestError ) {
			setError(
				requestError?.message ||
					__( 'The log entries could not be deleted.', 'smtp' )
			);
			setIsBusy( false );
			return;
		}

		closeModal();
		onDeleted( response.deleted, ids );
	};

	return (
		<form onSubmit={ onSubmit }>
			{ error && (
				<div className="notice notice-error inline" role="alert">
					<p>{ error }</p>
				</div>
			) }
			<p>
				{ 1 === items.length
					? __(
							'Delete this log entry? This can not be undone.',
							'smtp'
						)
					: sprintf(
							/* translators: %d: number of log entries. */
							_n(
								'Delete %d log entry? This can not be undone.',
								'Delete %d log entries? This can not be undone.',
								items.length,
								'smtp'
							),
							items.length
						) }
			</p>
			<DeleteButtons isBusy={ isBusy } onCancel={ closeModal } />
		</form>
	);
}

/**
 * Returns the DataViews actions of the email log.
 *
 * @param {Object}                  config    Configuration localized by PHP.
 * @param {(number, Array) => void} onDeleted Receives the number of deleted entries and their IDs.
 * @return {Object[]} DataViews actions.
 */
export function getLogActions( config, onDeleted ) {
	return [
		{
			id: 'delete',
			label: __( 'Delete', 'smtp' ),
			supportsBulk: true,
			// DataViews does not pass onActionPerformed to the modal of a row action, so the view has its own callback.
			RenderModal: ( { items, closeModal } ) => (
				<DeleteEntriesForm
					config={ config }
					items={ items }
					closeModal={ closeModal }
					onDeleted={ onDeleted }
				/>
			),
		},
	];
}

/**
 * Renders a native POST form for the Clear log handler.
 *
 * @param {Object}     props          Component props.
 * @param {Object}     props.config   Configuration localized by PHP.
 * @param {() => void} props.onCancel Closes the confirmation.
 * @return {Object} Rendered confirmation form.
 */
function ClearLogForm( { config, onCancel } ) {
	return (
		<form method="post" action={ config.logUrl }>
			<input type="hidden" name="_wpnonce" value={ config.deleteNonce } />
			<input type="hidden" name="smtp_clear_log" value="1" />
			<p>
				{ __(
					'Delete every entry of the email log? This can not be undone.',
					'smtp'
				) }
			</p>
			<DeleteButtons onCancel={ onCancel } />
		</form>
	);
}

/**
 * Renders the Clear log control in the DataViews header.
 *
 * @param {Object} props        Component props.
 * @param {Object} props.config Configuration localized by PHP.
 * @param {number} props.total  Number of log entries.
 * @return {Object|null} Rendered control, or nothing when the log is empty.
 */
export function ClearLog( { config, total } ) {
	const [ isOpen, setIsOpen ] = useState( false );

	if ( ! total ) {
		return null;
	}

	return (
		<>
			<Button variant="tertiary" onClick={ () => setIsOpen( true ) }>
				{ __( 'Clear log', 'smtp' ) }
			</Button>
			{ isOpen && (
				<Modal
					title={ __( 'Clear log', 'smtp' ) }
					onRequestClose={ () => setIsOpen( false ) }
				>
					<ClearLogForm
						config={ config }
						onCancel={ () => setIsOpen( false ) }
					/>
				</Modal>
			) }
		</>
	);
}
