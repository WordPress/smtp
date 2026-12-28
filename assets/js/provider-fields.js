/**
 * Shows the fields and the description of the selected provider and hides the others, without saving.
 *
 * The fields of the other providers are disabled, so they are not submitted. Fields locked by a
 * constant stay disabled.
 */
( function () {
	var select = document.getElementById( 'smtp-provider' );
	if ( ! select ) {
		return;
	}

	var inputs = document.querySelectorAll( '[data-smtp-provider]' );
	var descriptions = document.querySelectorAll( '[data-smtp-provider-description]' );

	var update = function () {
		inputs.forEach( function ( input ) {
			var selected = input.getAttribute( 'data-smtp-provider' ) === select.value;
			var row = input.closest( 'tr' );

			if ( row ) {
				row.classList.toggle( 'hidden', ! selected );
			}
			input.disabled = ! selected || '1' === input.getAttribute( 'data-smtp-locked' );
		} );

		descriptions.forEach( function ( description ) {
			description.classList.toggle( 'hidden', description.getAttribute( 'data-smtp-provider-description' ) !== select.value );
		} );
	};

	select.addEventListener( 'change', update );
	update();
} )();
