import { Notice } from '@wordpress/components';
import { Fragment } from '@wordpress/element';
import { getDetailFields } from './fields';

/**
 * Shows every stored field of one log entry, with the hint of a failed one.
 *
 * After the fields of the table come the details of the email, when the entry has them.
 *
 * @param {Object}   props        Component props.
 * @param {Object}   props.item   Log entry.
 * @param {Object[]} props.fields Fields of the log, for the labels and displayed values.
 * @return {Object} Rendered details.
 */
export default function LogDetails( { item, fields } ) {
	const details = getDetailFields().filter(
		( { id } ) =>
			item[ id ] !== null && item[ id ] !== undefined && item[ id ] !== ''
	);

	return (
		<>
			{ item.hint && (
				<Notice status="info" isDismissible={ false }>
					{ item.hint }
				</Notice>
			) }
			<dl className="smtp-log-details">
				{ [ ...fields, ...details ].map(
					( { id, label, render, getValue } ) => (
						<Fragment key={ id }>
							<dt>{ label }</dt>
							<dd>
								{ render?.( { item } ) ??
									getValue?.( { item } ) ??
									item[ id ] }
							</dd>
						</Fragment>
					)
				) }
			</dl>
		</>
	);
}
