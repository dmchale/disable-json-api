/**
 * Disable REST API settings page. Plain JS, no jQuery. Every form works without this file;
 * it only adds conveniences on top.
 */
( function () {
	'use strict';

	// A form with data-dra-confirm asks before it submits.
	document.addEventListener( 'submit', function ( event ) {
		var message = event.target.getAttribute( 'data-dra-confirm' );
		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );
}() );
