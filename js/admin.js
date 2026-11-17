/**
 * Disable REST API settings page. Plain JS, no jQuery. Every form works without this file;
 * it only adds conveniences on top.
 */
( function () {
	'use strict';

	// A form, or the button that submits it, with data-dra-confirm asks first. Notices' forms are
	// js/notices.js's, so they don't ask twice.
	document.addEventListener( 'submit', function ( event ) {
		var button = event.submitter && event.submitter.hasAttribute( 'data-dra-confirm' ) ? event.submitter : event.target;
		var message = ! event.target.closest( '.dra-notice' ) && button.getAttribute( 'data-dra-confirm' );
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

	// Quick Edit style panels (History's Restore, Start over's Reset): the link opens its panel in place
	// and becomes Close; Cancel closes it too. Without JS both are links that reload in the same state.
	function setQuick( link, open ) {
		var label = link.querySelector( '.dra-quick-label' );
		var row = link.closest( 'tr' );
		document.getElementById( link.getAttribute( 'data-dra-quick' ) ).hidden = ! open;
		if ( row ) {
			row.classList.toggle( 'is-open', open );
		}
		link.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		label.textContent = label.getAttribute( open ? 'data-dra-close' : 'data-dra-open' );
	}
	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest( 'a[data-dra-quick]' );
		var close = event.target.closest( '[data-dra-quick-close]' );
		var open;
		if ( link ) {
			event.preventDefault();
			open = 'true' !== link.getAttribute( 'aria-expanded' );
			// One open at a time, like Quick Edit.
			document.querySelectorAll( 'a[data-dra-quick][aria-expanded="true"]' ).forEach( function ( other ) {
				setQuick( other, false );
			} );
			setQuick( link, open );
			if ( open ) {
				document.getElementById( link.getAttribute( 'data-dra-quick' ) ).querySelector( 'h3' ).focus();
			}
		} else if ( close ) {
			event.preventDefault();
			link = document.querySelector( 'a[data-dra-quick="' + close.closest( '.dra-quick' ).id + '"]' );
			setQuick( link, false );
			link.focus();
		}
	} );

	// A form with data-dra-guard has the browser ask before leaving the page while it has unsaved changes.
	function changed( guarded ) {
		return Array.prototype.some.call( guarded.elements, function ( field ) {
			if ( 'checkbox' === field.type || 'radio' === field.type ) {
				return field.checked !== field.defaultChecked;
			}
			if ( field.options ) {
				return Array.prototype.some.call( field.options, function ( option ) {
					return option.selected !== option.defaultSelected;
				} );
			}
			// Buttons have a value but no default, so only fields that have one count.
			return 'defaultValue' in field && field.value !== field.defaultValue;
		} );
	}
	// A guarded form's unsaved-changes note (e.g. beside Preferences' Save) shows only while something changed.
	function noteChanges( guarded ) {
		var note = guarded.querySelector( '[data-dra-unsaved-note]' );
		if ( note ) {
			note.textContent = changed( guarded ) ? note.getAttribute( 'data-dra-unsaved-note' ) : '';
		}
	}
	[ 'input', 'change', 'reset' ].forEach( function ( type ) {
		document.addEventListener( type, function ( event ) {
			var guarded = event.target.closest && event.target.closest( 'form[data-dra-guard]' );
			if ( guarded ) {
				// The reset event fires before the fields go back, so wait a tick.
				window.setTimeout( function () {
					noteChanges( guarded );
				} );
			}
		} );
	} );
	var leaving = false;
	document.addEventListener( 'submit', function ( event ) {
		leaving = leaving || ( ! event.defaultPrevented && event.target.hasAttribute( 'data-dra-guard' ) );
	} );
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! leaving && Array.prototype.some.call( document.querySelectorAll( 'form[data-dra-guard]' ), changed ) ) {
			event.preventDefault();
			event.returnValue = ''; // Older browsers need this; every browser shows its own wording.
		}
	} );
	// Coming back with the Back button can restore this page as it was, mid-submit.
	window.addEventListener( 'pageshow', function () {
		leaving = false;
	} );

	// Rules tab: picking a role switches to it right away, after confirming if changes would be lost.
	var chooser = document.getElementById( 'dra-role' );
	if ( chooser ) {
		var saved = chooser.value;
		chooser.addEventListener( 'change', function () {
			var dirty = document.querySelector( '.dra-savebar.is-dirty' );
			if ( dirty && ! window.confirm( window.wp.i18n.__( 'You have unsaved changes. Switch anyway and lose them?', 'disable-json-api' ) ) ) {
				chooser.value = saved;
				return;
			}
			leaving = true; // Already confirmed; submit() fires no submit event, so say so here.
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
	var ready = false;
	var shown = 6; // Then "and N more changes" (Rules tab details).

	function labelText( input ) {
		var label = input && form.querySelector( 'label[for="' + input.id + '"]' );
		// Only the label's own text, not a tag inside it such as "Recommended".
		return label ? label.firstChild.textContent.trim() : '';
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

	// The choice picked in a rule's radio group, or null for "Default".
	function picked( set ) {
		var radio = set && set.querySelector( 'input:checked' );
		return radio && 'default' !== radio.value ? radio.value : null;
	}

	// Writes one rule's status (the markup Rules_Tab::status() prints) and marks it if changed.
	function paint( set, value, why, changedSets ) {
		var changed = changedSets.indexOf( set ) !== -1;
		var row = set.closest( '.dra-ep' );
		form.querySelectorAll( '[data-dra-eff="' + set.id + '"]' ).forEach( function ( eff ) {
			var note = document.createElement( 'span' );
			eff.className = 'dra-eff ' + ( 'allow' === value ? 'is-allow' : 'is-block' );
			note.textContent = '· ' + why;
			eff.replaceChildren( 'allow' === value ? i18n.__( 'Allowed', 'disable-json-api' ) : i18n.__( 'Blocked', 'disable-json-api' ), ' ', note );
			if ( changed ) {
				var badge = document.createElement( 'span' );
				badge.className = 'dra-unsaved';
				badge.textContent = i18n.__( 'Unsaved', 'disable-json-api' );
				eff.append( badge );
			}
		} );
		if ( row ) {
			row.classList.toggle( 'is-changed', changed );
		}
	}

	// Most specific wins, as in Rule_Evaluator: endpoint, then family, then group, then the saved default.
	// shortcut: ignores deeper stored prefixes the page doesn't show (none can be made here); the server's statuses do count them.
	function refresh( found ) {
		var panes = form.querySelector( '.dra-panes' );
		if ( ! panes ) {
			return;
		}
		var sets = found.map( function ( change ) {
			return change.set;
		} );
		var rule = i18n.__( 'rule', 'disable-json-api' );
		/* translators: %s: family or group name */
		var from = i18n.__( 'from %s', 'disable-json-api' );
		panes.querySelectorAll( '.dra-detail' ).forEach( function ( section ) {
			var base = [ panes.getAttribute( 'data-dra-default' ), i18n.__( 'default', 'disable-json-api' ) ];
			var group = section.querySelector( 'fieldset[data-dra-level="group"]' );
			var families = {};
			if ( group ) {
				var value = picked( group );
				paint( group, value || base[ 0 ], value ? rule : base[ 1 ], sets );
				base = value ? [ value, i18n.sprintf( from, section.getAttribute( 'data-dra-group' ) ) ] : base;
			}
			section.querySelectorAll( 'fieldset[data-dra-level="family"]' ).forEach( function ( set ) {
				var own = picked( set );
				paint( set, own || base[ 0 ], own ? rule : base[ 1 ], sets );
				families[ set.id ] = own ? [ own, i18n.sprintf( from, set.getAttribute( 'data-dra-name' ) ) ] : base;
			} );
			// What each endpoint gets, for the whole group and by family id, for the summaries below.
			var all = [];
			var byFamily = {};
			section.querySelectorAll( 'fieldset[data-dra-level="route"]' ).forEach( function ( set ) {
				var own = picked( set );
				var family = set.getAttribute( 'data-dra-in' );
				var inherited = families[ family ] || base;
				paint( set, own || inherited[ 0 ], own ? rule : inherited[ 1 ], sets );
				all.push( own || inherited[ 0 ] );
				if ( family ) {
					( byFamily[ family ] = byFamily[ family ] || [] ).push( own || inherited[ 0 ] );
				}
			} );

			// The group in the list and each family's header: their summary, and where the pending changes are.
			var link = panes.querySelector( '.dra-groups a[data-dra-show="' + section.id + '"]' );
			summarize( link.querySelector( '.dra-eff' ), all );
			count( link.querySelector( '.dra-gmeta' ), null, pendingIn( section, sets ) );
			section.querySelectorAll( '.dra-fam' ).forEach( function ( family ) {
				var summary = family.querySelector( 'summary' );
				var famrule = family.querySelector( 'fieldset[data-dra-level="family"]' );
				summarize( summary.querySelector( '.dra-eff' ), byFamily[ famrule.id ] || [] );
				count( summary, summary.querySelector( '.dra-eff' ), pendingIn( family, sets ) );
			} );
		} );
	}

	// Writes a group's or family's summary (the markup Rules_Tab::summary() prints): Allowed, Blocked or Partly allowed.
	function summarize( eff, values ) {
		var allow = values.indexOf( 'allow' ) !== -1;
		var block = values.indexOf( 'block' ) !== -1;
		eff.className = 'dra-eff ' + ( allow && block ? 'is-mixed' : ( allow ? 'is-allow' : 'is-block' ) );
		if ( allow && block ) {
			eff.textContent = i18n.__( 'Partly allowed', 'disable-json-api' );
		} else {
			eff.textContent = allow ? i18n.__( 'Allowed', 'disable-json-api' ) : i18n.__( 'Blocked', 'disable-json-api' );
		}
	}

	// How many of the changed radio groups sit inside an element.
	function pendingIn( element, sets ) {
		return sets.filter( function ( set ) {
			return element.contains( set );
		} ).length;
	}

	// Shows "N unsaved changes" in an element (before `before`, or at the end), or hides it at zero.
	function count( element, before, number ) {
		var note = element.querySelector( '.dra-count' );
		if ( ! note ) {
			note = document.createElement( 'span' );
			note.className = 'dra-count';
			element.insertBefore( note, before );
		}
		note.hidden = ! number;
		note.textContent = i18n.sprintf(
			/* translators: %s: number of changes */
			i18n._n( '%s unsaved change', '%s unsaved changes', number, 'disable-json-api' ),
			number
		);
	}

	// Group list: every group is already on the page, so switching just shows another one.
	var groupField = form.querySelector( 'input[name="group"]' );
	form.querySelectorAll( '.dra-groups a[data-dra-show]' ).forEach( function ( link ) {
		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			form.querySelectorAll( '.dra-detail' ).forEach( function ( section ) {
				section.hidden = section.id !== link.getAttribute( 'data-dra-show' );
			} );
			form.querySelectorAll( '.dra-groups a' ).forEach( function ( other ) {
				other.removeAttribute( 'aria-current' );
			} );
			link.setAttribute( 'aria-current', 'page' );
			groupField.value = link.getAttribute( 'data-dra-slug' );
			window.history.replaceState( null, '', link.href );
		} );
	} );

	// Send only the rules that changed: unchanged ones are left out (disabled fields aren't posted), and a
	// rule that isn't posted stays as stored. Keeps a save far below max_input_vars.
	form.addEventListener( 'submit', function () {
		var sets = changes().map( function ( change ) {
			return change.set;
		} );
		form.querySelectorAll( 'fieldset.dra-seg' ).forEach( function ( set ) {
			set.disabled = sets.indexOf( set ) === -1;
		} );
	} );
	// The server disables hidden groups' rules for saving without JavaScript; here every group can be edited.
	// Also runs when Back restores the page as it was at submit time.
	function enableAll() {
		form.querySelectorAll( 'fieldset.dra-seg' ).forEach( function ( set ) {
			set.disabled = false;
		} );
	}
	enableAll();
	window.addEventListener( 'pageshow', enableAll );

	function update() {
		var found = changes();
		if ( ready ) {
			refresh( found );
		}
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
	toggle.hidden = false;
	update();
	ready = true; // From now on statuses follow the choices; until then the server's (more exact) ones stay.
}() );
