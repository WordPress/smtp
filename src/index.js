import { createRoot } from '@wordpress/element';
import './log/style.css';
import LogView from './log/log-view';

const container = document.getElementById( 'smtp-log-app' );

if ( container ) {
	createRoot( container ).render(
		<LogView config={ window.smtpLog ?? {} } />
	);
}
