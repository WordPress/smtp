/**
 * Hides the dots that fill a password field with a saved value while the field has focus or a new value.
 *
 * The dots are a background image set on fields with `data-smtp-saved-secret`, so the saved secret is
 * never in the page. Without this script the dots stay, and a new value is typed over them.
 */
( function () {
	var fields = document.querySelectorAll( '[data-smtp-saved-secret]' );

	Array.prototype.forEach.call( fields, function ( input ) {
		var image = input.style.backgroundImage;

		var update = function () {
			var show = '' === input.value && document.activeElement !== input;
			input.style.backgroundImage = show ? image : 'none';
		};

		input.addEventListener( 'focus', update );
		input.addEventListener( 'blur', update );
		input.addEventListener( 'input', update );
		update();
	} );
} )();
