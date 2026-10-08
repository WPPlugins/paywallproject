/**
 * Subscribers admin enhancements.
 *
 * 1. List table: debounced "realtime" search — the filter form auto-submits a
 *    short moment after the admin stops typing, so there is no need to click
 *    the Search button. After the reload the caret is restored to the search
 *    field so typing feels continuous.
 * 2. Detail page: a quick-jump autocomplete that searches subscribers by name,
 *    email or ID and links straight to another subscriber's detail page, so
 *    there is no need to bounce back to the list in between.
 *
 * @package PaywallProjectAccess
 */
( function () {
	'use strict';

	function debounce( fn, wait ) {
		var timer;
		return function () {
			var ctx = this;
			var args = arguments;
			clearTimeout( timer );
			timer = setTimeout( function () {
				fn.apply( ctx, args );
			}, wait );
		};
	}

	/**
	 * List table: auto-submit the filter form a beat after typing stops.
	 */
	function initListSearch() {
		var input = document.getElementById( 'ppaccess-subscriber-search-input' );
		if ( ! input ) {
			return;
		}
		var form = input.form || input.closest( 'form' );
		if ( ! form ) {
			return;
		}

		input.setAttribute( 'placeholder', input.getAttribute( 'placeholder' ) || 'Search name, email, or ID' );

		var submit = debounce( function () {
			form.submit();
		}, 450 );

		input.addEventListener( 'input', submit );
		// Native clear ("x") on type=search fires a "search" event — react at once.
		input.addEventListener( 'search', function () {
			form.submit();
		} );

		// After a typing-triggered reload, put focus + caret back at the end.
		if ( '' !== input.value ) {
			input.focus();
			var value = input.value;
			input.value = '';
			input.value = value;
		}
	}

	/**
	 * Detail page: quick-jump autocomplete.
	 */
	function initQuickJump() {
		var input = document.getElementById( 'ppaccess-subscriber-jump' );
		if ( ! input || 'undefined' === typeof window.ppaccessSubscribers ) {
			return;
		}
		var results = document.getElementById( 'ppaccess-subscriber-jump-results' );
		if ( ! results ) {
			return;
		}
		var cfg = window.ppaccessSubscribers;
		var controller = null;

		function hide() {
			results.innerHTML = '';
			results.style.display = 'none';
		}

		function render( items ) {
			if ( ! items || ! items.length ) {
				results.innerHTML = '<div class="ppaccess-jump-empty">No matches</div>';
				results.style.display = 'block';
				return;
			}
			results.innerHTML = '';
			items.forEach( function ( item ) {
				var link = document.createElement( 'a' );
				link.href = cfg.detailBase + encodeURIComponent( item.id );
				link.className = 'ppaccess-jump-item';
				link.setAttribute( 'role', 'option' );

				var text = document.createElement( 'span' );
				text.className = 'ppaccess-jump-text';

				var name = document.createElement( 'span' );
				name.className = 'ppaccess-jump-name';
				name.textContent = item.name || item.email;
				text.appendChild( name );

				// Only show the email on its own line when there is a name above it.
				if ( item.name && item.email ) {
					var email = document.createElement( 'span' );
					email.className = 'ppaccess-jump-email';
					email.textContent = item.email;
					text.appendChild( email );
				}

				link.appendChild( text );

				if ( item.status ) {
					var status = document.createElement( 'span' );
					status.className = 'ppaccess-jump-status ppaccess-status-badge ppaccess-status-' + String( item.status ).replace( /[^a-z0-9_-]/gi, '' );
					status.textContent = item.status;
					link.appendChild( status );
				}

				results.appendChild( link );
			} );
			results.style.display = 'block';
		}

		var lookup = debounce( function () {
			var term = input.value.trim();
			if ( term.length < 2 ) {
				hide();
				return;
			}
			if ( controller && controller.abort ) {
				controller.abort();
			}
			controller = ( 'undefined' !== typeof AbortController ) ? new AbortController() : null;

			var url = cfg.ajaxUrl +
				'?action=ppaccess_subscriber_search' +
				'&nonce=' + encodeURIComponent( cfg.nonce ) +
				'&term=' + encodeURIComponent( term );

			fetch( url, {
				credentials: 'same-origin',
				signal: controller ? controller.signal : undefined
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( payload ) {
					if ( payload && payload.success && payload.data && payload.data.results ) {
						render( payload.data.results );
					} else {
						hide();
					}
				} )
				.catch( function () {
					/* aborted or network error — ignore */
				} );
		}, 250 );

		input.addEventListener( 'input', lookup );
		input.addEventListener( 'focus', function () {
			if ( input.value.trim().length >= 2 ) {
				lookup();
			}
		} );
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				var first = results.querySelector( '.ppaccess-jump-item' );
				if ( first ) {
					event.preventDefault();
					window.location.href = first.href;
				}
			} else if ( 'Escape' === event.key ) {
				hide();
			}
		} );

		document.addEventListener( 'click', function ( event ) {
			if ( event.target !== input && ! results.contains( event.target ) ) {
				hide();
			}
		} );
	}

	/**
	 * List table: level filter checkbox dropdown (a styled <details> element).
	 * The control works without JS; this adds close-on-outside-click/Escape,
	 * keeps aria-expanded in sync, and live-updates the toggle label.
	 */
	function initLevelFilter() {
		var filters = document.querySelectorAll( 'details.ppaccess-level-filter' );
		if ( ! filters.length ) {
			return;
		}

		Array.prototype.forEach.call( filters, function ( details ) {
			var summary = details.querySelector( 'summary' );
			var label = details.querySelector( '.ppaccess-level-filter__label' );

			function refreshLabel() {
				if ( ! label ) {
					return;
				}
				var checked = details.querySelectorAll( 'input[type="checkbox"]:checked' );
				if ( 0 === checked.length ) {
					label.textContent = label.getAttribute( 'data-all-label' ) || '';
				} else if ( 1 === checked.length ) {
					label.textContent = ( checked[ 0 ].closest( 'label' ) || checked[ 0 ].parentNode ).textContent.trim();
				} else {
					var template = label.getAttribute( 'data-count-label' ) || '%d levels';
					label.textContent = template.replace( '%d', String( checked.length ) );
				}
			}

			details.addEventListener( 'toggle', function () {
				if ( summary ) {
					summary.setAttribute( 'aria-expanded', details.open ? 'true' : 'false' );
				}
			} );

			details.addEventListener( 'change', refreshLabel );

			initLevelPresets( details, refreshLabel );
		} );

		document.addEventListener( 'click', function ( event ) {
			Array.prototype.forEach.call( filters, function ( details ) {
				if ( details.open && ! details.contains( event.target ) ) {
					details.open = false;
				}
			} );
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' !== event.key ) {
				return;
			}
			Array.prototype.forEach.call( filters, function ( details ) {
				if ( details.open ) {
					details.open = false;
					var summary = details.querySelector( 'summary' );
					if ( summary ) {
						summary.focus();
					}
				}
			} );
		} );
	}

	/**
	 * Saved level-filter presets (JS enhancement inside the dropdown panel).
	 * Applying a preset just checks its boxes; save/delete go through
	 * admin-ajax and re-render the preset rows from the JSON response.
	 */
	function initLevelPresets( details, refreshLabel ) {
		var cfg = window.ppaccessSubscribers;
		var presetsBox = details.querySelector( '.ppaccess-level-filter__presets' );
		var saveBox = details.querySelector( '.ppaccess-level-filter__save' );
		if ( ! presetsBox || ! saveBox || ! cfg || ! cfg.presetsNonce ) {
			return;
		}
		var list = presetsBox.querySelector( '.ppaccess-level-filter__preset-list' );
		var nameInput = saveBox.querySelector( '.ppaccess-level-filter__save-name' );
		var saveButton = saveBox.querySelector( '.ppaccess-level-filter__save-button' );
		var deleteLabel = presetsBox.getAttribute( 'data-delete-label' ) || 'Delete preset "%s"';

		saveBox.removeAttribute( 'hidden' );
		togglePresetsBox();

		function togglePresetsBox() {
			if ( list.children.length ) {
				presetsBox.removeAttribute( 'hidden' );
			} else {
				presetsBox.setAttribute( 'hidden', '' );
			}
		}

		function checkedIds() {
			var checked = details.querySelectorAll( 'input[type="checkbox"][name="ppaccess_level[]"]:checked' );
			return Array.prototype.map.call( checked, function ( box ) {
				return box.value;
			} );
		}

		function refreshSaveState() {
			saveButton.disabled = ! checkedIds().length || '' === nameInput.value.trim();
		}
		refreshSaveState();
		details.addEventListener( 'change', refreshSaveState );
		nameInput.addEventListener( 'input', refreshSaveState );

		function applyPreset( ids ) {
			var boxes = details.querySelectorAll( 'input[type="checkbox"][name="ppaccess_level[]"]' );
			Array.prototype.forEach.call( boxes, function ( box ) {
				box.checked = -1 !== ids.indexOf( box.value );
			} );
			refreshLabel();
			refreshSaveState();
		}

		function renderPresets( presets ) {
			list.innerHTML = '';
			presets.forEach( function ( preset ) {
				var row = document.createElement( 'div' );
				row.className = 'ppaccess-level-filter__preset';

				var apply = document.createElement( 'button' );
				apply.type = 'button';
				apply.className = 'ppaccess-level-filter__preset-apply';
				apply.setAttribute( 'data-level-ids', preset.level_ids.join( ',' ) );
				apply.textContent = preset.name;

				var del = document.createElement( 'button' );
				del.type = 'button';
				del.className = 'ppaccess-level-filter__preset-delete';
				del.setAttribute( 'data-name', preset.name );
				del.setAttribute( 'aria-label', deleteLabel.replace( '%s', preset.name ) );
				del.innerHTML = '&times;';

				row.appendChild( apply );
				row.appendChild( del );
				list.appendChild( row );
			} );
			togglePresetsBox();
		}

		function post( action, params, done ) {
			var body = new URLSearchParams();
			body.set( 'action', action );
			body.set( 'nonce', cfg.presetsNonce );
			Object.keys( params ).forEach( function ( key ) {
				if ( Array.isArray( params[ key ] ) ) {
					params[ key ].forEach( function ( value ) {
						body.append( key + '[]', value );
					} );
				} else {
					body.set( key, params[ key ] );
				}
			} );
			window.fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} ).then( function ( response ) {
				return response.json();
			} ).then( function ( payload ) {
				if ( payload && payload.success && payload.data && payload.data.presets ) {
					done( payload.data.presets );
				} else if ( payload && payload.data && payload.data.message ) {
					window.alert( payload.data.message );
				}
			} ).catch( function () {} );
		}

		saveButton.addEventListener( 'click', function () {
			var name = nameInput.value.trim();
			var ids = checkedIds();
			if ( '' === name || ! ids.length ) {
				return;
			}
			post( 'ppaccess_save_level_preset', { name: name, level_ids: ids }, function ( presets ) {
				nameInput.value = '';
				refreshSaveState();
				renderPresets( presets );
			} );
		} );

		nameInput.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				saveButton.click();
			}
		} );

		presetsBox.addEventListener( 'click', function ( event ) {
			var apply = event.target.closest( '.ppaccess-level-filter__preset-apply' );
			if ( apply ) {
				applyPreset( ( apply.getAttribute( 'data-level-ids' ) || '' ).split( ',' ) );
				return;
			}
			var del = event.target.closest( '.ppaccess-level-filter__preset-delete' );
			if ( del ) {
				post( 'ppaccess_delete_level_preset', { name: del.getAttribute( 'data-name' ) || '' }, renderPresets );
			}
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		initListSearch();
		initQuickJump();
		initLevelFilter();
	} );
}() );
