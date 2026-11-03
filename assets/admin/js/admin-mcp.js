/**
 * One-click MCP setup.
 *
 * Install the Adapter, connect, revoke, and test. The new Application
 * Password lives only in this page's memory and in the snippets shown; it is
 * never written to storage. A reload forgets it.
 *
 * @package PaywallProjectAccess
 */
( function () {
	'use strict';

	var cfg = window.ppaccessMcp;
	if ( ! cfg ) {
		return;
	}
	var i18n = cfg.i18n || {};
	var current = null;

	function $( selector, root ) {
		return ( root || document ).querySelector( selector );
	}

	function $$( selector, root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( selector ) );
	}

	function post( action, fields ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', cfg.nonce );
		Object.keys( fields || {} ).forEach( function ( key ) {
			body.set( key, fields[ key ] );
		} );
		return window
			.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json().catch( function () {
					return { success: false, data: { message: i18n.failed } };
				} );
			} )
			.catch( function () {
				return { success: false, data: { message: i18n.failed } };
			} );
	}

	function show( el, message, state ) {
		if ( ! el ) {
			return;
		}
		el.textContent = message || '';
		el.classList.toggle( 'is-ok', 'ok' === state );
		el.classList.toggle( 'is-error', 'error' === state );
	}

	function busy( button, on ) {
		if ( on ) {
			button.dataset.label = button.textContent;
			button.textContent = i18n.working;
		} else if ( button.dataset.label ) {
			button.textContent = button.dataset.label;
		}
		button.disabled = on;
	}

	/* Step 1: install and activate the Adapter. */
	var install = $( '[data-ppaccess-mcp-install]' );
	if ( install ) {
		install.addEventListener( 'click', function () {
			var result = $( '[data-ppaccess-mcp-install-result]' );
			busy( install, true );
			show( result, '' );
			post( 'ppaccess_mcp_install' ).then( function ( json ) {
				if ( json.success ) {
					show( result, i18n.installed, 'ok' );
					window.location.reload();
					return;
				}
				busy( install, false );
				show( result, ( json.data && json.data.message ) || i18n.failed, 'error' );
				if ( json.data && json.data.manualUrl ) {
					var link = document.createElement( 'a' );
					link.href = json.data.manualUrl;
					link.target = '_blank';
					link.rel = 'noopener noreferrer';
					link.textContent = i18n.manual;
					result.appendChild( document.createTextNode( ' ' ) );
					result.appendChild( link );
				}
			} );
		} );
	}

	/* Step 2: connections. */
	function renderConnections( list ) {
		var table = $( '[data-ppaccess-mcp-connections] tbody' );
		if ( ! table ) {
			return;
		}
		table.textContent = '';
		if ( ! list.length ) {
			var empty = table.insertRow();
			empty.className = 'ppaccess-mcp-empty';
			var cell = empty.insertCell();
			cell.colSpan = 3;
			cell.textContent = i18n.none;
			return;
		}
		list.forEach( function ( item ) {
			var row = table.insertRow();
			row.dataset.uuid = item.uuid;
			row.insertCell().textContent = item.name;
			row.insertCell().textContent = item.last_used
				? i18n.lastUsed + ' ' + new Date( item.last_used * 1000 ).toLocaleDateString()
				: i18n.never;
			var actions = row.insertCell();
			actions.style.textAlign = 'right';
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'ppaccess-button ppaccess-button--danger';
			button.dataset.ppaccessMcpRevoke = item.uuid;
			button.textContent = i18n.revoke;
			actions.appendChild( button );
		} );
	}

	function selectTab( slug ) {
		$$( '[data-ppaccess-mcp-tab]' ).forEach( function ( tab ) {
			var on = tab.dataset.ppaccessMcpTab === slug;
			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			var panel = document.getElementById( tab.getAttribute( 'aria-controls' ) );
			if ( panel ) {
				panel.hidden = ! on;
			}
		} );
	}

	function forget() {
		current = null;
		var setup = $( '[data-ppaccess-mcp-setup]' );
		if ( setup ) {
			setup.hidden = true;
		}
		$$( '[data-ppaccess-mcp-snippet]' ).forEach( function ( pre ) {
			pre.textContent = '';
		} );
		var waiting = $( '[data-ppaccess-mcp-waiting]' );
		if ( waiting ) {
			waiting.hidden = false;
		}
	}

	var connect = $( '[data-ppaccess-mcp-connect]' );
	if ( connect ) {
		connect.addEventListener( 'click', function () {
			var client = $( '[data-ppaccess-mcp-client]' ).value;
			var result = $( '[data-ppaccess-mcp-connect-result]' );
			busy( connect, true );
			show( result, '' );
			post( 'ppaccess_mcp_connect', { client: client } ).then( function ( json ) {
				busy( connect, false );
				if ( ! json.success ) {
					show( result, ( json.data && json.data.message ) || i18n.failed, 'error' );
					return;
				}
				current = json.data;
				renderConnections( current.connections );
				Object.keys( current.snippets ).forEach( function ( key ) {
					$$( '[data-ppaccess-mcp-snippet="' + key + '"]' ).forEach( function ( pre ) {
						pre.textContent = current.snippets[ key ];
					} );
				} );
				var deeplink = $( '[data-ppaccess-mcp-deeplink]' );
				if ( deeplink ) {
					deeplink.href = current.snippets.cursor_deeplink;
				}
				$( '[data-ppaccess-mcp-waiting]' ).hidden = true;
				$( '[data-ppaccess-mcp-setup]' ).hidden = false;
				show( $( '[data-ppaccess-mcp-test-result]' ), '' );
				show( result, current.name, 'ok' );
				selectTab( client );
				$( '#ppaccess-mcp-clients' ).scrollIntoView( { behavior: 'smooth', block: 'start' } );
			} );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var revoke = event.target.closest( '[data-ppaccess-mcp-revoke]' );
		if ( revoke ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( i18n.confirm ) ) {
				return;
			}
			var uuid = revoke.dataset.ppaccessMcpRevoke;
			busy( revoke, true );
			post( 'ppaccess_mcp_revoke', { uuid: uuid } ).then( function ( json ) {
				if ( ! json.success ) {
					busy( revoke, false );
					show( $( '[data-ppaccess-mcp-connect-result]' ), ( json.data && json.data.message ) || i18n.failed, 'error' );
					return;
				}
				renderConnections( json.data.connections );
				if ( current && current.uuid === uuid ) {
					forget();
					show( $( '[data-ppaccess-mcp-connect-result]' ), i18n.testRevoked, 'error' );
				}
			} );
			return;
		}

		var tab = event.target.closest( '[data-ppaccess-mcp-tab]' );
		if ( tab ) {
			selectTab( tab.dataset.ppaccessMcpTab );
			return;
		}

		var copy = event.target.closest( '[data-ppaccess-mcp-copy]' );
		if ( copy && current ) {
			var text = current.snippets[ copy.dataset.ppaccessMcpCopy ] || '';
			var done = function () {
				copy.textContent = i18n.copied;
				setTimeout( function () {
					copy.textContent = i18n.copy;
				}, 1500 );
			};
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( done );
			} else {
				var area = document.createElement( 'textarea' );
				area.value = text;
				document.body.appendChild( area );
				area.select();
				document.execCommand( 'copy' );
				area.remove();
				done();
			}
			return;
		}

		if ( event.target.closest( '[data-ppaccess-mcp-download]' ) && current ) {
			var blob = new Blob( [ current.snippets.claude_desktop + '\n' ], { type: 'application/json' } );
			var url = URL.createObjectURL( blob );
			var a = document.createElement( 'a' );
			a.href = url;
			a.download = i18n.downloadName;
			document.body.appendChild( a );
			a.click();
			a.remove();
			setTimeout( function () {
				URL.revokeObjectURL( url );
			}, 0 );
			return;
		}

		var test = event.target.closest( '[data-ppaccess-mcp-test]' );
		if ( test && current ) {
			var result = $( '[data-ppaccess-mcp-test-result]' );
			busy( test, true );
			show( result, '' );
			post( 'ppaccess_mcp_test', { uuid: current.uuid, password: current.password } ).then( function ( json ) {
				busy( test, false );
				if ( ! json.success ) {
					show( result, ( json.data && json.data.message ) || i18n.failed, 'error' );
					return;
				}
				show( result, json.data.message, json.data.ok ? 'ok' : 'error' );
			} );
		}
	} );

	var deeplink = $( '[data-ppaccess-mcp-deeplink]' );
	if ( deeplink ) {
		deeplink.addEventListener( 'click', function ( event ) {
			if ( ! current ) {
				event.preventDefault();
			}
		} );
	}
} )();
