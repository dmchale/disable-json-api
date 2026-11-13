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

	// Chips: a tap or click keeps the detail open (hover and focus are CSS); a click elsewhere closes it.
	document.addEventListener( 'click', function ( event ) {
		var chip = event.target.closest( '.dra-chip' );
		document.querySelectorAll( '.dra-chip[aria-expanded="true"]' ).forEach( function ( open ) {
			if ( open !== chip ) {
				open.setAttribute( 'aria-expanded', 'false' );
			}
		} );
		if ( chip ) {
			chip.setAttribute( 'aria-expanded', 'true' === chip.getAttribute( 'aria-expanded' ) ? 'false' : 'true' );
		}
	} );

	// Rules tab: picking a role switches to it right away, after confirming if changes would be lost.
	var chooser = document.getElementById( 'dra-role' );
	if ( chooser ) {
		var saved = chooser.value;
		document.querySelector( '.dra-switch-button' ).hidden = true;
		chooser.addEventListener( 'change', function () {
			var dirty = document.querySelector( '.dra-savebar.is-dirty' );
			if ( dirty && ! window.confirm( window.wp.i18n.__( 'You have unsaved changes. Switch anyway and lose them?', 'disable-json-api' ) ) ) {
				chooser.value = saved;
				return;
			}
			chooser.form.submit();
		} );
	}

	// Rules tab: the save bar shows only while something has changed, and lists the changes.
	var form = document.querySelector( '.dra-rules' );
	if ( ! form ) {
		return;
	}
	var i18n = window.wp.i18n;
	var bar = form.querySelector( '.dra-savebar' );
	var list = bar.querySelector( '.dra-pending' );
	var toggle = bar.querySelector( '.dra-toggle' );
	var shown = 6; // Then "and N more changes" (Rules tab details).

	function labelText( input ) {
		var label = input && form.querySelector( 'label[for="' + input.id + '"]' );
		return label ? label.textContent : '';
	}

	// Each radio group marked data-dra-change whose choice differs from the saved one.
	function changes() {
		var found = [];
		form.querySelectorAll( 'fieldset[data-dra-change]' ).forEach( function ( set ) {
			var was = null;
			var now = null;
			set.querySelectorAll( 'input[type="radio"]' ).forEach( function ( radio ) {
				was = radio.defaultChecked ? radio : was;
				now = radio.checked ? radio : now;
			} );
			if ( was !== now ) {
				found.push( { set: set, was: was, now: now } );
			}
		} );
		return found;
	}

	function update() {
		var found = changes();
		bar.classList.toggle( 'is-dirty', found.length > 0 );
		toggle.textContent = i18n.sprintf(
			/* translators: 1: number of changes, 2: role name, or "Logged-out visitors" */
			i18n._n( '%1$s unsaved change for %2$s', '%1$s unsaved changes for %2$s', found.length, 'disable-json-api' ),
			found.length,
			bar.getAttribute( 'data-dra-who' )
		);
		list.replaceChildren();
		found.slice( 0, shown ).forEach( function ( change ) {
			var item = document.createElement( 'li' );
			var text = document.createElement( 'span' );
			var name = document.createElement( 'strong' );
			var was = document.createElement( 'del' );
			var now = document.createElement( 'ins' );
			var undo = document.createElement( 'button' );
			// Like a revision diff: old struck through in red, new in green. Old/new, not bad/good.
			name.textContent = change.set.getAttribute( 'data-dra-change' );
			was.textContent = labelText( change.was ) || change.set.getAttribute( 'data-dra-none' );
			now.textContent = labelText( change.now );
			text.append( name, ' · ', was, ' → ', now );
			undo.type = 'button';
			undo.className = 'button-link';
			undo.textContent = i18n.__( 'Undo', 'disable-json-api' );
			undo.addEventListener( 'click', function () {
				if ( change.was ) {
					change.was.checked = true;
				} else {
					change.now.checked = false;
				}
				update();
			} );
			item.append( text, undo );
			list.append( item );
		} );
		if ( found.length > shown ) {
			var more = document.createElement( 'li' );
			more.className = 'dra-more';
			more.textContent = i18n.sprintf(
				/* translators: %s: number of changes not listed */
				i18n._n( 'and %s more change', 'and %s more changes', found.length - shown, 'disable-json-api' ),
				found.length - shown
			);
			list.append( more );
		}
	}

	toggle.addEventListener( 'click', function () {
		var open = 'true' !== toggle.getAttribute( 'aria-expanded' );
		toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		list.hidden = ! open;
	} );
	form.addEventListener( 'change', update );
	// The reset event fires before the fields go back, so wait a tick.
	form.addEventListener( 'reset', function () {
		window.setTimeout( update );
	} );
	form.classList.add( 'dra-js' );
	toggle.hidden = false;
	update();
}() );
