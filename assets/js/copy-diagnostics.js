/**
 * Copy diagnostics: the Copy button copies the block. Without JavaScript the button stays hidden and
 * the textarea can still be selected and copied by hand.
 */
( function () {
	const button = document.getElementById( 'perflinks-copy-diagnostics' );
	const text = document.getElementById( 'perflinks-diagnostics' );
	const message = document.getElementById( 'perflinks-diagnostics-copied' );
	if ( ! button || ! text || ! message || ! navigator.clipboard ) {
		return;
	}
	button.hidden = false;
	button.addEventListener( 'click', function () {
		navigator.clipboard.writeText( text.value ).then( function () {
			message.textContent = button.dataset.copied;
		} );
	} );
} )();
