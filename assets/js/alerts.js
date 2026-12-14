/**
 * Shows the fields of the alert channels that are switched on and hides the others.
 */
( function () {
	document.querySelectorAll( '[data-smtp-alert-switch]' ).forEach( function ( box ) {
		var group = document.querySelector( '[data-smtp-alert-channel="' + box.getAttribute( 'data-smtp-alert-switch' ) + '"]' );
		if ( ! group ) {
			return;
		}
		var toggle = function () {
			group.hidden = ! box.checked;
		};
		box.addEventListener( 'change', toggle );
		toggle();
	} );
} )();
