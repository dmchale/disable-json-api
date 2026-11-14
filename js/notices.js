/**
 * Disable REST API notices, on any admin page. Plain JS, no jQuery. Everything works without this
 * file; it dismisses in place instead of reloading the page, and asks before a confirmed form submits.
 */
( function () {
	'use strict';

	// Same as the settings page's admin.js, which isn't loaded on other admin pages.
	document.addEventListener( 'submit', function ( event ) {
		var message = event.target.closest( '.dra-notice' ) && event.target.getAttribute( 'data-dra-confirm' );
		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest( 'a.dra-dismiss' );
		if ( ! link || ! window.fetch || ! window.ajaxurl ) {
			return;
		}
		event.preventDefault();
		window.fetch( window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URL( link.href ).searchParams
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( response.status );
			}
			link.closest( '.notice' ).remove();
		} ).catch( function () {
			// Fall back to the plain link, which reloads the page.
			window.location.href = link.href;
		} );
	} );
}() );
