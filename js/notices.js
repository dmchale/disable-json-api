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

	// Core's × (added by WordPress's own script) only hides the notice; this remembers the dismissal too.
	document.addEventListener( 'click', function ( event ) {
		var notice = event.target.closest( '.dra-notice[data-dra-dismiss]' );
		var url = notice && event.target.closest( '.notice-dismiss' ) && notice.getAttribute( 'data-dra-dismiss' );
		if ( ! url ) {
			return;
		}
		if ( ! window.fetch || ! window.ajaxurl ) {
			window.location.href = url;
			return;
		}
		window.fetch( window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URL( url, window.location.href ).searchParams
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( response.status );
			}
		} ).catch( function () {
			// Fall back to the plain link, which reloads the page.
			window.location.href = url;
		} );
	} );
}() );
