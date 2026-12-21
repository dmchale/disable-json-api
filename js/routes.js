/**
 * Disable REST API: refreshes the stored endpoint list (Route_Catalog) by asking the REST index for it,
 * as the signed-in admin. Plain JS, no jQuery. Without this file the screens fall back to what an
 * admin page can see, and say so.
 */
( function () {
	'use strict';

	var settings = window.draRoutes;
	if ( ! settings || ! window.fetch ) {
		return;
	}
	var marker = 'dra-routes=1';

	function refresh() {
		return window.fetch( settings.url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': settings.nonce } } )
			.then( function ( response ) {
				return response.ok ? response.json() : Promise.reject( response.status );
			} )
			.then( function ( data ) {
				// The full index instead of our summary: something else answered, nothing was stored.
				return data && 'number' === typeof data.routes ? data : Promise.reject( 'not stored' );
			} );
	}

	function failed() {
		document.querySelectorAll( '.dra-routes-incomplete' ).forEach( function ( notice ) {
			notice.classList.add( 'is-failed' );
		} );
	}

	// Reloads once with the marker, so a list that still isn't current afterwards can't loop.
	function reload() {
		var url = window.location.href.replace( /#.*$/, '' );
		window.location.replace( url + ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + marker + window.location.hash );
	}

	if ( settings.auto ) {
		if ( -1 !== window.location.search.indexOf( marker ) ) {
			failed();
		} else {
			refresh().then( function () {
				if ( settings.reload ) {
					reload();
				}
			}, failed );
		}
	}

	// The Rules tab's "Refresh the list".
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-dra-routes-refresh]' );
		if ( ! button ) {
			return;
		}
		// The Rules tab's status line after the button: says so when the refresh fails, since the
		// warning above only shows while the stored list is incomplete.
		var status = button.parentNode.querySelector( '[data-dra-routes-failed]' );
		if ( status ) {
			status.textContent = '';
		}
		button.disabled = true;
		refresh().then( function () {
			window.location.reload();
		}, function () {
			button.disabled = false;
			if ( document.activeElement === document.body ) {
				button.focus(); // Disabling it dropped focus to the page; if it has moved elsewhere since, leave it.
			}
			failed();
			if ( status ) {
				status.textContent = status.getAttribute( 'data-dra-routes-failed' );
			}
		} );
	} );
}() );
