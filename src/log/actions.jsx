import { Button, Modal } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { getFields } from './fields';
import LogDetails from './log-details';

/**
 * Renders a native POST form for the existing log delete handler.
 *
 * @param {Object}     props          Component props.
 * @param {Object}     props.config   Configuration localized by PHP.
 * @param {Object[]}   props.items    Log entries to delete.
 * @param {boolean}    props.clear    Whether to clear the whole log.
 * @param {() => void} props.onCancel Closes the confirmation.
 * @return {Object} Rendered confirmation form.
 */
export function LogDeleteForm( { config, items, clear = false, onCancel } ) {
	let message;

	if ( clear ) {
		message = __(
			'Delete every entry of the email log? This can not be undone.',
			'smtp'
		);
	} else if ( 1 === items.length ) {
		message = __(
			'Delete this log entry? This can not be undone.',
			'smtp'
		);
	} else {
		message = sprintf(
			/* translators: %d: number of log entries. */
			_n(
				'Delete %d log entry? This can not be undone.',
				'Delete %d log entries? This can not be undone.',
				items.length,
				'smtp'
			),
			items.length
		);
	}

	return (
		<form method="post" action={ config.logUrl }>
			<input type="hidden" name="_wpnonce" value={ config.deleteNonce } />
			{ clear ? (
				<input type="hidden" name="smtp_clear_log" value="1" />
			) : (
				<>
					<input type="hidden" name="action" value="delete" />
					{ items.map( ( item ) => (
						<input
							key={ item.id }
							type="hidden"
							name="email[]"
							value={ item.id }
						/>
					) ) }
				</>
			) }
			<p>{ message }</p>
			<div className="smtp-log-delete-buttons">
				<Button variant="tertiary" onClick={ onCancel }>
					{ __( 'Cancel', 'smtp' ) }
				</Button>
				<Button variant="primary" isDestructive type="submit">
					{ __( 'Delete', 'smtp' ) }
				</Button>
			</div>
		</form>
	);
}

/**
 * Returns the DataViews actions of the email log.
 *
 * @param {Object} config Configuration localized by PHP.
 * @return {Object[]} DataViews actions.
 */
export function getLogActions( config ) {
	return [
		{
			id: 'view',
			label: __( 'View', 'smtp' ),
			modalHeader: __( 'Email details', 'smtp' ),
			RenderModal: ( { items } ) => (
				<LogDetails
					item={ items[ 0 ] }
					fields={ getFields( config ) }
				/>
			),
		},
		{
			id: 'delete',
			label: __( 'Delete', 'smtp' ),
			supportsBulk: true,
			RenderModal: ( { items, closeModal } ) => (
				<LogDeleteForm
					config={ config }
					items={ items }
					onCancel={ closeModal }
				/>
			),
		},
	];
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
					<LogDeleteForm
						config={ config }
						items={ [] }
						clear
						onCancel={ () => setIsOpen( false ) }
					/>
				</Modal>
			) }
		</>
	);
}
