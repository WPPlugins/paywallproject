/**
 * Tools → Import subscribers wizard.
 *
 * Reads another platform's readers, either from its export file in the
 * browser or straight from its data on the server (a plugin's tables on this
 * site, or an API), maps plans and statuses, then sends the converted rows in
 * chunks to the same preview and import the MCP tools use. Each previewed
 * chunk returns a token; Import sends those tokens back one at a time.
 */
( function () {
	'use strict';

	var C = window.ppaccessImport;
	var root = document.getElementById( 'ppaccess-import' );
	if ( ! C || ! root ) {
		return;
	}
	var L = C.i18n;

	function fmt( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( s ).replace( /%(?:(\d+)\$)?[sd]/g, function ( m, pos ) {
			var v = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	}
	function $( id ) {
		return document.getElementById( id );
	}
	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function lc( s ) {
		return String( s == null ? '' : s ).trim().toLowerCase();
	}
	function truthy( v ) {
		v = lc( v );
		return v === 'yes' || v === 'true' || v === '1' || v === 'y' || v === 'active';
	}

	/* ---------- fields, statuses, presets ---------- */

	var FIELDS = [ 'email', 'first_name', 'last_name', 'full_name', 'plan', 'status', 'expires', 'expires_alt', 'customer_id', 'subscription_id', 'gateway_raw', 'phone', 'shipping_name', 'shipping_line1', 'shipping_line2', 'shipping_city', 'shipping_state', 'shipping_postal_code', 'shipping_country', 'old_id' ];
	var STATUSES = [ 'active', 'trialing', 'pending_cancel', 'past_due', 'canceled', 'expired', 'pending_confirmation', 'skip' ];
	var GENERIC = {
		email: [ 'email', 'e-mail', 'email address', 'user_email', 'user email', 'customer email', 'member_email', 'billing_email' ],
		first_name: [ 'first_name', 'first name', 'firstname', 'given name' ],
		last_name: [ 'last_name', 'last name', 'lastname', 'surname', 'family name' ],
		full_name: [ 'name', 'full name', 'full_name', 'customer name', 'display name' ],
		plan: [ 'plan', 'plan name', 'level', 'level_id', 'membership', 'membership level', 'product', 'tier', 'tiers' ],
		status: [ 'status', 'subscription status', 'membership status' ],
		expires: [ 'expires', 'expiration', 'expiration date', 'expires at', 'expiry', 'end date', 'current period end (utc)', 'next payment date' ],
		expires_alt: [],
		customer_id: [ 'customer_id', 'customer id', 'stripe customer id', 'stripe_customer_id' ],
		subscription_id: [ 'subscription_id', 'subscription id' ],
		gateway_raw: [ 'gateway', 'payment gateway', 'payment method' ],
		phone: [ 'phone', 'phone number', 'telephone' ],
		shipping_name: [ 'shipping_name', 'shipping name' ],
		shipping_line1: [ 'address', 'address 1', 'address line 1', 'shipping_line1', 'street' ],
		shipping_line2: [ 'address 2', 'address line 2', 'address2', 'shipping_line2' ],
		shipping_city: [ 'city', 'shipping_city' ],
		shipping_state: [ 'state', 'region', 'province', 'shipping_state' ],
		shipping_postal_code: [ 'zip', 'postal code', 'postcode', 'zip code', 'zip / postal', 'shipping_postal_code' ],
		shipping_country: [ 'country', 'shipping_country' ],
		old_id: [ 'id', 'member id', 'user id' ]
	};
	var RULES = {
		paywallproject: {
			stripe: 'optional',
			alias: { email: [ 'email' ], first_name: [ 'first_name' ], last_name: [ 'last_name' ], plan: [ 'level_id', 'level' ], status: [ 'status' ], expires: [ 'expires' ], customer_id: [ 'customer_id' ], subscription_id: [ 'subscription_id' ], gateway_raw: [ 'gateway' ], phone: [ 'phone' ], shipping_name: [ 'shipping_name' ], shipping_line1: [ 'shipping_line1' ], shipping_line2: [ 'shipping_line2' ], shipping_city: [ 'shipping_city' ], shipping_state: [ 'shipping_state' ], shipping_postal_code: [ 'shipping_postal_code' ], shipping_country: [ 'shipping_country' ], old_id: [ 'ref', 'old_id' ] },
			statusMap: { active: 'active', trialing: 'trialing', pending_cancel: 'pending_cancel', past_due: 'past_due', canceled: 'canceled', expired: 'expired', pending_confirmation: 'pending_confirmation' },
			gateway: 'as-is'
		},
		stripe: {
			stripe: 'none',
			alias: { email: [ 'customer email', 'email' ], full_name: [ 'customer name', 'name' ], plan: [ 'product', 'product name', 'plan', 'plan name', 'price id', 'plan id', 'price' ], status: [ '(computed) stripe status' ], expires: [ 'current period end (utc)', 'current period end' ], expires_alt: [ 'cancel at (utc)', 'ended at (utc)', 'canceled at (utc)' ], customer_id: [ 'customer id', 'customer' ], subscription_id: [ 'id', 'subscription id' ], old_id: [] },
			virtual: {
				'(computed) Stripe status': function ( r, g ) {
					var s = lc( g( 'Status' ) );
					return s === 'active' && truthy( g( 'Cancel At Period End' ) ) ? 'active, cancels at period end' : s;
				}
			},
			statusMap: { active: 'active', 'active, cancels at period end': 'pending_cancel', trialing: 'trialing', past_due: 'past_due', unpaid: 'canceled', canceled: 'skip', incomplete: 'skip', incomplete_expired: 'skip', paused: 'skip' },
			gateway: 'stripe-ids'
		},
		memberpress: {
			stripe: 'optional',
			alias: { email: [ 'user_email', 'email' ], first_name: [ 'first_name' ], last_name: [ 'last_name' ], plan: [ 'product_name', 'membership' ], status: [ 'status' ], expires: [ 'expires_at', 'expires at' ], customer_id: [ '_mepr_stripe_customer_id*' ], subscription_id: [ 'subscr_id', 'subscription' ], gateway_raw: [], old_id: [ 'id' ] },
			statusMap: { active: 'active', enabled: 'active', suspended: 'past_due', paused: 'past_due', cancelled: 'canceled', stopped: 'canceled', pending: 'skip', complete: 'active', confirmed: 'active' },
			gateway: 'stripe-ids'
		},
		pmpro: {
			stripe: 'recommended',
			alias: { email: [ 'email' ], first_name: [ 'firstname' ], last_name: [ 'lastname' ], plan: [ 'membership' ], status: [ '(computed) pmpro member type' ], expires: [ 'expires' ], expires_alt: [ 'next_payment_date' ], subscription_id: [ 'subscription_transaction_id' ], old_id: [ 'id' ] },
			virtual: {
				'(computed) PMPro member type': function ( r, g, h ) {
					return h.indexOf( 'ended' ) >= 0 && g( 'ended' ) ? 'old member (ended)' : 'current member';
				}
			},
			statusMap: { 'current member': 'active', 'old member (ended)': 'skip' },
			gateway: 'stripe-ids'
		},
		rcp: {
			stripe: 'optional',
			alias: { email: [ 'user email', 'email' ], first_name: [ 'first name' ], last_name: [ 'last name' ], plan: [ 'membership level name', 'membership level id' ], status: [ 'status' ], expires: [ 'expiration date' ], customer_id: [ 'gateway customer id' ], subscription_id: [ 'gateway subscription id' ], gateway_raw: [ 'gateway' ], old_id: [ 'membership id' ] },
			statusMap: { active: 'active', cancelled: 'canceled', canceled: 'canceled', expired: 'expired', pending: 'skip', free: 'active', inactive: 'skip' },
			gateway: 'stripe-ids'
		},
		leaky: {
			stripe: 'optional',
			alias: { email: [ 'user_email', 'email' ], first_name: [ 'first_name' ], last_name: [ 'last_name' ], plan: [ '(computed) leaky paywall level' ], status: [ 'payment_status' ], expires: [ 'expires' ], customer_id: [ 'subscriber_id' ], subscription_id: [ 'plan' ], gateway_raw: [ 'payment_gateway' ], shipping_line1: [ 'address' ], shipping_line2: [ 'address2' ], shipping_city: [ 'city' ], shipping_state: [ 'state' ], shipping_postal_code: [ 'zip' ], shipping_country: [ 'country' ], old_id: [ 'user_id' ] },
			virtual: {
				'(computed) Leaky Paywall level': function ( r, g ) {
					var id = g( 'level_id' ), d = g( 'description' );
					return ( id !== '' ? 'Level ' + id : '' ) + ( d ? ( id !== '' ? ' – ' : '' ) + d : '' );
				}
			},
			statusMap: { active: 'active', trial: 'trialing', trialing: 'trialing', pending_cancel: 'pending_cancel', past_due: 'past_due', canceled: 'canceled', cancelled: 'canceled', deactivated: 'canceled', expired: 'expired', pending: 'skip' },
			gateway: 'stripe-ids'
		},
		woosubs: {
			stripe: 'none',
			alias: { email: [ 'billing_email', 'customer_email' ], first_name: [ 'billing_first_name' ], last_name: [ 'billing_last_name' ], plan: [ '(computed) woocommerce product' ], status: [ 'subscription_status' ], expires: [ 'next_payment_date' ], expires_alt: [ 'end_date' ], subscription_id: [ 'subscription_id' ], gateway_raw: [ 'payment_method' ], phone: [ 'billing_phone' ], shipping_name: [ '(computed) shipping name' ], shipping_line1: [ 'shipping_address_1' ], shipping_line2: [ 'shipping_address_2' ], shipping_city: [ 'shipping_city' ], shipping_state: [ 'shipping_state' ], shipping_postal_code: [ 'shipping_postcode' ], shipping_country: [ 'shipping_country' ], old_id: [ 'subscription_id' ] },
			virtual: {
				'(computed) WooCommerce product': function ( r, g ) {
					var v = g( 'order_items' );
					var m = /(?:^|\|)name:([^|;]*)/.exec( v );
					if ( m ) {
						return m[ 1 ].trim();
					}
					m = /product_id:(\d+)/.exec( v );
					return m ? 'Product ' + m[ 1 ] : v;
				},
				'(computed) Shipping name': function ( r, g ) {
					return ( g( 'shipping_first_name' ) + ' ' + g( 'shipping_last_name' ) ).trim();
				}
			},
			statusMap: { active: 'active', 'on-hold': 'past_due', 'pending-cancel': 'pending_cancel', cancelled: 'canceled', expired: 'expired', pending: 'skip', switched: 'skip', trash: 'skip' },
			gateway: 'woocommerce'
		},
		woomem: {
			stripe: 'none',
			alias: { email: [ 'member_email' ], first_name: [ 'member_first_name' ], last_name: [ 'member_last_name' ], plan: [ 'membership_plan', 'membership_plan_slug', 'membership_plan_id' ], status: [ 'membership_status' ], expires: [ 'membership_expiration' ], subscription_id: [ 'subscription_id' ], old_id: [ 'user_membership_id' ] },
			statusMap: { active: 'active', complimentary: 'active', free_trial: 'trialing', pending: 'pending_cancel', paused: 'past_due', delayed: 'skip', expired: 'expired', cancelled: 'canceled' },
			gateway: 'woo-membership'
		},
		memberful: {
			stripe: 'none',
			alias: { email: [ 'email' ], full_name: [ 'full name' ], plan: [ 'plan' ], status: [ '(computed) memberful status' ], expires: [ 'expiration date' ], phone: [ 'phone number' ], shipping_line1: [ 'address' ], shipping_city: [ 'city' ], shipping_state: [ 'state' ], shipping_postal_code: [ 'zip / postal', 'zip' ], shipping_country: [ 'country' ], old_id: [ 'memberful id' ] },
			virtual: {
				'(computed) Memberful status': function ( r, g ) {
					if ( ! truthy( g( 'Active' ) ) ) {
						return 'not active';
					}
					return truthy( g( 'Auto-renew' ) ) ? 'active, auto-renews' : 'active, does not renew';
				}
			},
			statusMap: { 'active, auto-renews': 'active', 'active, does not renew': 'pending_cancel', 'not active': 'skip' },
			gateway: 'manual'
		},
		ghost: {
			stripe: 'recommended',
			alias: { email: [ 'email' ], full_name: [ 'name' ], plan: [ 'tiers' ], status: [ '(computed) ghost member type' ], customer_id: [ 'stripe_customer_id' ], old_id: [ 'id' ] },
			virtual: {
				'(computed) Ghost member type': function ( r, g ) {
					if ( truthy( g( 'complimentary_plan' ) ) ) {
						return 'comped';
					}
					return g( 'stripe_customer_id' ) ? 'paid' : 'free';
				}
			},
			statusMap: { paid: 'active', comped: 'active', free: 'skip' },
			gateway: 'stripe-ids'
		},
		substack: {
			stripe: 'recommended',
			alias: { email: [ 'email' ], plan: [ 'plan', 'subscription type' ], status: [ '(computed) substack type' ], expires: [ 'expiry', 'expires' ], customer_id: [ 'stripe_connected_customer_id', 'stripe customer id' ] },
			virtual: {
				'(computed) Substack type': function ( r, g ) {
					var t = lc( g( 'type' ) );
					if ( t ) {
						return t;
					}
					var a = lc( g( 'active_subscription' ) );
					if ( a ) {
						return truthy( a ) ? 'paid' : 'free';
					}
					return 'unknown';
				}
			},
			statusMap: { paid: 'active', comp: 'active', gift: 'active', founding: 'active', ios_app: 'skip', free: 'skip', unknown: 'skip' },
			gateway: 'stripe-ids'
		},
		other: {
			stripe: 'optional',
			alias: {},
			statusMap: { active: 'active', trialing: 'trialing', canceled: 'canceled', cancelled: 'canceled', expired: 'expired' },
			gateway: 'stripe-ids'
		}
	};
	var STRIPE_STATUS = { active: 'active', 'active, cancels at period end': 'pending_cancel', trialing: 'trialing', past_due: 'past_due', unpaid: 'canceled', canceled: 'canceled', incomplete: 'skip', incomplete_expired: 'skip', paused: 'skip' };
	// A direct source's records already carry their plan, status, gateway, and IDs.
	var DIRECT_RULES = { stripe: 'none', alias: {}, statusMap: {}, gateway: 'record' };
	/**
	 * Headers that only one platform's export has, to choose its settings for
	 * a file dropped in with the default settings. Checked in order.
	 */
	var SIGNATURES = [
		[ 'substack', [ 'active_subscription' ], [ 'stripe_connected_customer_id' ] ],
		[ 'ghost', [ 'complimentary_plan' ], [ 'subscribed_to_emails' ] ],
		[ 'memberful', [ 'memberful id' ], [ 'auto-renew' ] ],
		[ 'memberpress', [ 'subscr_id', 'product_name' ], [ 'sub_type' ] ],
		[ 'pmpro', [ 'membership', 'joined' ], [] ],
		[ 'rcp', [ 'membership level name' ], [ 'gateway subscription id' ] ],
		[ 'leaky', [ 'payment_status', 'subscriber_id' ], [] ],
		[ 'woosubs', [ 'subscription_status', 'order_items' ], [] ],
		[ 'woomem', [ 'membership_plan', 'member_email' ], [] ],
		[ 'stripe', [ 'current period end (utc)' ], [ 'cancel at period end' ] ]
	];

	var S = { step: 'source', lpDiff: [], mode: 'file', source: null, records: [], directStatus: {}, directLevel: {}, preset: C.presets[ 0 ], rules: RULES[ C.presets[ 0 ].id ], f1: null, f1name: '', f2: null, useStripe: true, map: {}, levels: {}, statuses: {}, rows: [], out: [], warn: {}, plan: null, result: null, busy: false };

	/* ---------- CSV ---------- */

	function parseCSV( text ) {
		if ( text.charCodeAt( 0 ) === 0xfeff ) {
			text = text.slice( 1 );
		}
		var first = text.split( /\r?\n/, 1 )[ 0 ] || '';
		var delim = ',', best = -1;
		[ ',', ';', '\t' ].forEach( function ( d ) {
			var n = first.split( d ).length;
			if ( n > best ) {
				best = n;
				delim = d;
			}
		} );
		var rows = [], row = [], f = '', q = false, c;
		for ( var i = 0; i < text.length; i++ ) {
			c = text[ i ];
			if ( q ) {
				if ( c === '"' ) {
					if ( text[ i + 1 ] === '"' ) {
						f += '"';
						i++;
					} else {
						q = false;
					}
				} else {
					f += c;
				}
			} else if ( c === '"' && f === '' ) {
				q = true;
			} else if ( c === delim ) {
				row.push( f );
				f = '';
			} else if ( c === '\n' || c === '\r' ) {
				if ( c === '\r' && text[ i + 1 ] === '\n' ) {
					i++;
				}
				row.push( f );
				f = '';
				if ( row.length > 1 || row[ 0 ].trim() !== '' ) {
					rows.push( row );
				}
				row = [];
			} else {
				f += c;
			}
		}
		if ( f !== '' || row.length ) {
			row.push( f );
			if ( row.length > 1 || row[ 0 ].trim() !== '' ) {
				rows.push( row );
			}
		}
		if ( ! rows.length ) {
			return { headers: [], rows: [] };
		}
		return {
			headers: rows[ 0 ].map( function ( h ) {
				return h.replace( /^﻿/, '' ).trim();
			} ),
			rows: rows.slice( 1 )
		};
	}
	function csvCell( v ) {
		v = v == null ? '' : String( v );
		// A leading = + - @ would run as a formula in a spreadsheet.
		if ( /^[=+\-@\t\r]/.test( v ) ) {
			v = "'" + v;
		}
		return /[",\r\n]/.test( v ) || /^\s|\s$/.test( v ) ? '"' + v.replace( /"/g, '""' ) + '"' : v;
	}

	/* ---------- columns ---------- */

	function norm( h ) {
		return lc( h ).replace( /\s+/g, ' ' ).replace( /^"|"$/g, '' );
	}
	function findCol( headers, aliases ) {
		var nh = headers.map( norm );
		for ( var a = 0; a < aliases.length; a++ ) {
			var al = norm( aliases[ a ] );
			if ( al.slice( -1 ) === '*' ) {
				var p = al.slice( 0, -1 );
				for ( var i = 0; i < nh.length; i++ ) {
					if ( nh[ i ].indexOf( p ) === 0 ) {
						return headers[ i ];
					}
				}
			} else {
				var j = nh.indexOf( al );
				if ( j >= 0 ) {
					return headers[ j ];
				}
			}
		}
		return '';
	}
	function getter( file, row ) {
		var idx = {};
		file.headers.forEach( function ( h, i ) {
			if ( ! ( norm( h ) in idx ) ) {
				idx[ norm( h ) ] = i;
			}
		} );
		return function ( name ) {
			var i = idx[ norm( name ) ];
			return i == null ? '' : String( row[ i ] == null ? '' : row[ i ] ).trim();
		};
	}
	function headersWithVirtual() {
		var h = S.f1 ? S.f1.headers.slice() : [];
		if ( S.rules.virtual ) {
			Object.keys( S.rules.virtual ).forEach( function ( k ) {
				h.push( k );
			} );
		}
		return h;
	}
	function autoMap() {
		var H = headersWithVirtual(), m = {};
		FIELDS.forEach( function ( k ) {
			var al = S.rules.alias && S.rules.alias[ k ];
			var col = al ? findCol( H, al ) : '';
			if ( ! col && ( ! al || S.preset.id === 'other' ) ) {
				col = findCol( H, GENERIC[ k ] || [] );
			}
			m[ k ] = col;
		} );
		S.map = m;
	}

	/* ---------- dates ---------- */

	var NEVER = [ '', 'n/a', 'na', 'none', 'never', 'null', '0', 'unlimited', 'lifetime', '-', '—', '0000-00-00', '0000-00-00 00:00:00', 'false' ];
	var MONTHS = { jan: 1, feb: 2, mar: 3, apr: 4, may: 5, jun: 6, jul: 7, aug: 8, sep: 9, sept: 9, oct: 10, nov: 11, dec: 12 };
	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}
	function day( y, m, d ) {
		return { v: y + '-' + pad( +m ) + '-' + pad( +d ), ok: true };
	}
	function iso( d ) {
		if ( isNaN( d.getTime() ) ) {
			return { v: '', ok: false };
		}
		return { v: d.getUTCFullYear() + '-' + pad( d.getUTCMonth() + 1 ) + '-' + pad( d.getUTCDate() ) + 'T' + pad( d.getUTCHours() ) + ':' + pad( d.getUTCMinutes() ) + ':' + pad( d.getUTCSeconds() ) + 'Z', ok: true };
	}
	/**
	 * A date-only value goes to the server as YYYY-MM-DD, which ends access
	 * at the end of that day in the site's time zone; a date with a time goes
	 * as UTC ISO 8601.
	 */
	function parseDate( v ) {
		var s = lc( v ), m;
		if ( NEVER.indexOf( s ) >= 0 ) {
			return { v: '', ok: true, never: true };
		}
		if ( /^\d{9,11}$/.test( s ) ) {
			return iso( new Date( parseInt( s, 10 ) * 1000 ) );
		}
		if ( ( m = /^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ t](\d{1,2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?)?\s*(z|utc|[+-]\d{2}:?\d{2})?$/.exec( s ) ) ) {
			if ( m[ 4 ] == null || ( +m[ 4 ] === 23 && +m[ 5 ] === 59 ) ) {
				return day( m[ 1 ], m[ 2 ], m[ 3 ] );
			}
			var d2 = new Date( Date.UTC( +m[ 1 ], +m[ 2 ] - 1, +m[ 3 ], +m[ 4 ], +m[ 5 ], +( m[ 6 ] || 0 ) ) );
			if ( m[ 7 ] && m[ 7 ] !== 'z' && m[ 7 ] !== 'utc' ) {
				var o = m[ 7 ].replace( ':', '' );
				var mins = ( +o.slice( 1, 3 ) ) * 60 + ( +o.slice( 3, 5 ) );
				d2 = new Date( d2.getTime() - ( o[ 0 ] === '+' ? 1 : -1 ) * mins * 60000 );
			}
			return iso( d2 );
		}
		if ( ( m = /^(\d{1,2})\/(\d{1,2})\/(\d{2,4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?)?$/.exec( s ) ) ) {
			var y = +m[ 3 ];
			if ( y < 100 ) {
				y += 2000;
			}
			var hh = m[ 4 ] != null ? +m[ 4 ] : null;
			if ( hh != null && m[ 7 ] === 'pm' && hh < 12 ) {
				hh += 12;
			}
			if ( hh != null && m[ 7 ] === 'am' && hh === 12 ) {
				hh = 0;
			}
			var r = hh == null ? day( y, m[ 1 ], m[ 2 ] ) : iso( new Date( Date.UTC( y, +m[ 1 ] - 1, +m[ 2 ], hh, +m[ 5 ], +( m[ 6 ] || 0 ) ) ) );
			r.us = true;
			return r;
		}
		if ( ( m = /^([a-z]{3,4})[a-z]*\.? (\d{1,2}),? (\d{4})(?:,? (\d{1,2}):(\d{2})\s*(am|pm)?)?/.exec( s ) ) && MONTHS[ m[ 1 ] ] ) {
			var h3 = m[ 4 ] != null ? +m[ 4 ] : null;
			if ( h3 != null && m[ 6 ] === 'pm' && h3 < 12 ) {
				h3 += 12;
			}
			if ( h3 != null && m[ 6 ] === 'am' && h3 === 12 ) {
				h3 = 0;
			}
			return h3 == null ? day( m[ 3 ], MONTHS[ m[ 1 ] ], m[ 2 ] ) : iso( new Date( Date.UTC( +m[ 3 ], MONTHS[ m[ 1 ] ] - 1, +m[ 2 ], h3, +m[ 5 ] ) ) );
		}
		if ( ( m = /^(\d{1,2}) ([a-z]{3,4})[a-z]*\.? (\d{4})/.exec( s ) ) && MONTHS[ m[ 2 ] ] ) {
			return day( m[ 3 ], MONTHS[ m[ 2 ] ], m[ 1 ] );
		}
		var t = Date.parse( v );
		return isNaN( t ) ? { v: '', ok: false } : iso( new Date( t ) );
	}
	function endTime( v ) {
		if ( ! v ) {
			return 0;
		}
		return Date.parse( v.length === 10 ? v + 'T23:59:59Z' : v );
	}

	var EMAIL = /^[^\s@,;<>"]+@[^\s@,;<>"]+\.[a-z]{2,}$/i;
	var COUNTRIES = { 'united states': 'US', 'united states of america': 'US', usa: 'US', 'u.s.': 'US', 'u.s.a.': 'US', canada: 'CA', 'united kingdom': 'GB', uk: 'GB', 'great britain': 'GB', england: 'GB', australia: 'AU', 'new zealand': 'NZ', ireland: 'IE', germany: 'DE', france: 'FR', spain: 'ES', mexico: 'MX', india: 'IN', netherlands: 'NL', italy: 'IT', philippines: 'PH', indonesia: 'ID', japan: 'JP', brazil: 'BR', 'south africa': 'ZA' };
	function country( v ) {
		var s = lc( v );
		if ( ! s ) {
			return '';
		}
		if ( /^[a-z]{2}$/.test( s ) ) {
			return s.toUpperCase();
		}
		return COUNTRIES[ s ] || String( v ).trim();
	}
	function rank( st ) {
		return { active: 6, trialing: 5, pending_cancel: 4, past_due: 3, canceled: 2, expired: 1 }[ st ] || 0;
	}

	/* ---------- Stripe export ---------- */

	function stripeIndex( file ) {
		if ( ! file ) {
			return null;
		}
		var H = file.headers;
		var c = { id: findCol( H, [ 'id', 'subscription id' ] ), cus: findCol( H, [ 'customer id', 'customer' ] ), email: findCol( H, [ 'customer email', 'email' ] ), status: findCol( H, [ 'status' ] ), cape: findCol( H, [ 'cancel at period end' ] ), end: findCol( H, [ 'current period end (utc)', 'current period end', 'current period end*' ] ), plan: findCol( H, [ 'product', 'product name', 'plan', 'plan name', 'price id', 'plan id', 'price' ] ) };
		var idx = { bySub: {}, byCus: {}, byEmail: {}, count: 0 };
		function better( a, b ) {
			return ! a || rank( STRIPE_STATUS[ b.status ] || '' ) > rank( STRIPE_STATUS[ a.status ] || '' );
		}
		file.rows.forEach( function ( r ) {
			var g = getter( file, r );
			var id = g( c.id );
			if ( id.indexOf( 'sub_' ) !== 0 ) {
				return;
			}
			var st = lc( g( c.status ) );
			if ( st === 'active' && truthy( g( c.cape ) ) ) {
				st = 'active, cancels at period end';
			}
			var rec = { id: id, cus: g( c.cus ), email: lc( g( c.email ) ), status: st, end: g( c.end ), plan: g( c.plan ) };
			idx.count++;
			idx.bySub[ id ] = rec;
			if ( rec.cus && better( idx.byCus[ rec.cus ], rec ) ) {
				idx.byCus[ rec.cus ] = rec;
			}
			if ( rec.email && better( idx.byEmail[ rec.email ], rec ) ) {
				idx.byEmail[ rec.email ] = rec;
			}
		} );
		return idx;
	}

	/* ---------- convert ---------- */

	/**
	 * A direct source's records as rows of the shape a file's rows take, so
	 * the plan and status tables, the preview, and the report treat them the
	 * same. The source suggests a status and a level for each.
	 */
	function fromRecords() {
		S.rows = S.records.map( function ( r, i ) {
			var ship = r.shipping || {};
			var o = {
				line: i + 1,
				email: lc( r.email ),
				first_name: r.first_name || '',
				last_name: r.last_name || '',
				full_name: '',
				plan: r.plan_label || '',
				status: r.status_label || '',
				expires: r.expires || '',
				expires_alt: '',
				customer_id: r.customer_id || '',
				subscription_id: r.subscription_id || '',
				gateway_raw: r.gateway || '',
				phone: r.phone || '',
				shipping_name: ship.name || '',
				shipping_line1: ship.line1 || '',
				shipping_line2: ship.line2 || '',
				shipping_city: ship.city || '',
				shipping_state: ship.state || '',
				shipping_postal_code: ship.postal_code || '',
				shipping_country: ship.country || '',
				old_id: r.ref || '',
				direct: r,
				stripe: null
			};
			o.statusKey = o.status || L.emptyStatus;
			o.planKey = o.plan;
			if ( ! ( o.statusKey in S.directStatus ) ) {
				S.directStatus[ o.statusKey ] = r.status || 'skip';
			}
			if ( r.level_hint && ! ( o.planKey in S.directLevel ) ) {
				S.directLevel[ o.planKey ] = String( r.level_hint );
			}
			return o;
		} );
	}
	function extract() {
		if ( S.mode === 'direct' ) {
			fromRecords();
			return;
		}
		var f = S.f1, H = f.headers, rules = S.rules, si = S.useStripe ? stripeIndex( S.f2 ) : null;
		S.rows = f.rows.map( function ( r, i ) {
			var g = getter( f, r );
			var gv = function ( col ) {
				if ( ! col ) {
					return '';
				}
				if ( rules.virtual && rules.virtual[ col ] ) {
					return String( rules.virtual[ col ]( r, g, H.map( norm ) ) || '' ).trim();
				}
				return g( col );
			};
			var o = { line: i + 2 };
			FIELDS.forEach( function ( k ) {
				o[ k ] = gv( S.map[ k ] );
			} );
			o.email = lc( o.email );
			if ( ! o.first_name && ! o.last_name && o.full_name ) {
				var parts = o.full_name.split( /\s+/ );
				o.first_name = parts.shift() || '';
				o.last_name = parts.join( ' ' );
			}
			var cm = /cus_[A-Za-z0-9_]+/.exec( o.customer_id );
			o.customer_id = cm ? cm[ 0 ] : '';
			var sub = o.subscription_id;
			if ( rules.gateway === 'woocommerce' || rules.gateway === 'woo-membership' ) {
				sub = /^\d+$/.test( sub ) ? sub : '';
			} else {
				var sm = /sub_[A-Za-z0-9_]+/.exec( sub );
				sub = sm ? sm[ 0 ] : '';
			}
			o.subscription_id = sub;
			o.statusKey = lc( o.status ).replace( /^wc-/, '' ) || L.emptyStatus;
			o.planKey = o.plan || '';
			o.stripe = null;
			if ( si && rules.gateway !== 'woocommerce' && rules.gateway !== 'manual' ) {
				o.stripe = ( sub && si.bySub[ sub ] ) || ( o.customer_id && si.byCus[ o.customer_id ] ) || ( o.email && si.byEmail[ o.email ] ) || null;
			}
			return o;
		} );
	}
	function keyStatus( o ) {
		return o.stripe ? fmt( L.stripePrefix, o.stripe.status ) : o.statusKey;
	}
	function keyPlan( o ) {
		return o.planKey || ( o.stripe && o.stripe.plan ) || L.noPlan;
	}
	function defaultStatus( k ) {
		if ( S.mode === 'direct' ) {
			return STATUSES.indexOf( S.directStatus[ k ] ) >= 0 ? S.directStatus[ k ] : 'skip';
		}
		var stripeLabel = fmt( L.stripePrefix, '' );
		if ( k.indexOf( stripeLabel ) === 0 ) {
			return STRIPE_STATUS[ k.slice( stripeLabel.length ) ] || 'skip';
		}
		var m = S.rules.statusMap || {};
		if ( k in m ) {
			return m[ k ];
		}
		return STATUSES.indexOf( k ) >= 0 ? k : 'skip';
	}
	function defaultLevel( plan ) {
		var p = lc( plan ), found = '';
		if ( S.mode === 'direct' && S.directLevel[ plan ] ) {
			C.levels.forEach( function ( l ) {
				if ( String( l.id ) === S.directLevel[ plan ] ) {
					found = String( l.id );
				}
			} );
			if ( found ) {
				return found;
			}
		}
		C.levels.forEach( function ( l ) {
			if ( ! found && ( lc( l.name ) === p || lc( l.slug ) === p || String( l.id ) === p ) ) {
				found = String( l.id );
			}
		} );
		return found;
	}
	function statusOf( o ) {
		var k = keyStatus( o );
		if ( ! ( k in S.statuses ) ) {
			S.statuses[ k ] = defaultStatus( k );
		}
		return S.statuses[ k ];
	}
	function levelOf( o ) {
		var k = keyPlan( o );
		if ( ! ( k in S.levels ) ) {
			S.levels[ k ] = defaultLevel( k );
		}
		return S.levels[ k ];
	}
	function collect() {
		var plans = {}, sts = {};
		S.rows.forEach( function ( o ) {
			var sk = keyStatus( o );
			sts[ sk ] = ( sts[ sk ] || 0 ) + 1;
			if ( statusOf( o ) === 'skip' ) {
				return;
			}
			var pk = keyPlan( o );
			levelOf( o );
			plans[ pk ] = ( plans[ pk ] || 0 ) + 1;
		} );
		return { plans: plans, sts: sts };
	}
	function finalize() {
		var out = [], seen = {}, w = { noEmail: 0, noLevel: 0, skipped: 0, dupes: 0, badDate: 0, usDate: 0, matched: 0, nonStripe: 0, resub: 0 };
		S.rows.forEach( function ( o ) {
			if ( ! EMAIL.test( o.email ) ) {
				w.noEmail++;
				return;
			}
			var st = statusOf( o );
			if ( st === 'skip' ) {
				w.skipped++;
				return;
			}
			var lvl = levelOf( o );
			if ( ! lvl ) {
				w.noLevel++;
				return;
			}
			var cus = o.customer_id, sub = o.subscription_id, gw = '';
			var d = parseDate( o.expires || o.expires_alt );
			if ( ! d.ok && o.expires_alt ) {
				d = parseDate( o.expires_alt );
			}
			if ( o.expires && parseDate( o.expires ).never && o.expires_alt ) {
				var d2 = parseDate( o.expires_alt );
				if ( d2.ok && d2.v ) {
					d = d2;
				}
			}
			if ( o.stripe ) {
				w.matched++;
				sub = o.stripe.id;
				cus = o.stripe.cus || cus;
				var ds = parseDate( o.stripe.end );
				if ( ds.ok && ds.v ) {
					d = ds;
				}
			}
			if ( ! d.ok ) {
				w.badDate++;
				d = { v: '' };
			}
			if ( d.us ) {
				w.usDate++;
			}
			var raw = lc( o.gateway_raw );
			var g = S.rules.gateway;
			// Marks a reader whose old system keeps the billing, so they are
			// reminded to subscribe again here before their access ends.
			var resub = false;
			if ( g === 'record' ) {
				gw = o.direct.gateway || ( cus || sub ? 'stripe' : 'manual' );
				resub = !! o.direct.resubscribe;
				if ( resub ) {
					w.resub++;
				}
			} else if ( g === 'woocommerce' ) {
				gw = 'woocommerce';
				cus = '';
			} else if ( g === 'woo-membership' ) {
				gw = sub ? 'woocommerce' : 'manual';
				cus = '';
			} else if ( g === 'manual' ) {
				gw = 'manual';
				cus = '';
				sub = '';
				// Memberful charges its readers itself; nothing moves to Stripe.
				resub = S.preset.id === 'memberful';
				if ( resub ) {
					w.resub++;
				}
			} else if ( g === 'as-is' ) {
				gw = raw || ( cus || sub ? 'stripe' : '' );
			} else {
				// A row the old system bills through Stripe stays a Stripe row even
				// without IDs, so the preview can warn that renewals won't reach it.
				gw = cus || sub || raw.indexOf( 'stripe' ) >= 0 ? 'stripe' : 'manual';
				if ( ! cus && ! sub && raw && raw.indexOf( 'stripe' ) < 0 && raw !== 'manual' && raw !== 'free' ) {
					w.nonStripe++;
					resub = true;
				}
			}
			var row = {
				ref: o.old_id || 'line ' + o.line,
				email: o.email,
				first_name: o.first_name,
				last_name: o.last_name,
				level_id: lvl,
				status: st,
				expires: d.v,
				customer_id: cus,
				subscription_id: sub,
				gateway: gw,
				phone: o.phone,
				shipping_name: o.shipping_name,
				shipping_line1: o.shipping_line1,
				shipping_line2: o.shipping_line2,
				shipping_city: o.shipping_city,
				shipping_state: o.shipping_state,
				shipping_postal_code: o.shipping_postal_code,
				shipping_country: country( o.shipping_country ),
				resubscribe: resub ? '1' : '',
				note: o.direct && o.direct.note ? o.direct.note : ''
			};
			if ( ! row.shipping_name && ( row.shipping_line1 || row.shipping_city ) ) {
				row.shipping_name = ( row.first_name + ' ' + row.last_name ).trim();
			}
			if ( row.email in seen ) {
				w.dupes++;
				var prev = out[ seen[ row.email ] ];
				if ( rank( row.status ) > rank( prev.status ) || ( rank( row.status ) === rank( prev.status ) && endTime( row.expires ) > endTime( prev.expires ) ) ) {
					out[ seen[ row.email ] ] = row;
				}
				return;
			}
			seen[ row.email ] = out.length;
			out.push( row );
		} );
		S.out = out;
		S.warn = w;
	}

	/* ---------- steps ---------- */

	/**
	 * One step on screen at a time. Every step before "confirm" only reads
	 * and previews; the red button on "confirm" is the only thing that writes.
	 */
	var PANELS = [ 'source', 'get', 'plans', 'statuses', 'lp', 'review', 'confirm', 'done' ];
	function activeSteps() {
		return PANELS.filter( function ( k ) {
			return k !== 'done' && ( k !== 'lp' || isLeaky() );
		} );
	}
	function stepLabel( k ) {
		if ( k === 'get' ) {
			if ( S.mode !== 'direct' ) {
				return L.steps.upload;
			}
			return S.source && S.source.kind === 'key' ? L.steps.connect : L.steps.read;
		}
		return L.steps[ k ];
	}
	function todo( p ) {
		return p ? p.totals.create + p.totals.update : 0;
	}
	/** A preview's tokens last C.tokenTtl seconds; leave a minute to import. */
	function fresh( p ) {
		return !! p && Date.now() - p.at < ( C.tokenTtl - 60 ) * 1000;
	}
	/** Why the current step can't go on yet, or '' when it can. */
	function gate( k ) {
		if ( k === 'get' ) {
			if ( S.mode === 'direct' ) {
				if ( S.records.length ) {
					return '';
				}
				return S.source && S.source.kind === 'key' && ! S.source.connected ? L.needConnect : L.needRead;
			}
			if ( ! S.f1 || ! S.f1.rows.length ) {
				return L.needFile;
			}
			return S.map.email ? '' : L.needEmail;
		}
		if ( k === 'plans' || k === 'statuses' || k === 'lp' ) {
			return S.out.length || isLeaky() ? '' : L.msgNothing;
		}
		if ( k === 'review' ) {
			return S.plan && ( todo( S.plan ) || lpChosen() ) ? '' : L.importNone;
		}
		return '';
	}
	function renderNav() {
		var steps = activeSteps(), i = steps.indexOf( S.step ), done = S.step === 'done';
		$( 'ppi-steps' ).innerHTML = steps.map( function ( k, n ) {
			var state = done || n < i ? 'done' : ( n === i ? 'current' : 'todo' );
			return '<li class="is-' + state + '"' + ( state === 'current' ? ' aria-current="step"' : '' ) + '><span class="ppaccess-import__dot" aria-hidden="true">' + ( state === 'done' ? '✓' : n + 1 ) + '</span><span class="ppaccess-import__step-name">' + esc( stepLabel( k ) ) + '</span>' + ( state === 'done' ? '<span class="screen-reader-text"> ' + esc( L.stepDone ) + '</span>' : '' ) + '</li>';
		} ).join( '' );
		$( 'ppi-stepcount' ).textContent = done ? '' : fmt( L.stepOf, i + 1, steps.length ) + ' · ' + stepLabel( S.step );
		$( 'ppi-safe' ).hidden = S.step === 'confirm' || done;
		$( 'ppi-tag' ).hidden = S.step === 'confirm' || done;
		$( 'ppi-nav' ).hidden = done;
		var to = steps[ i + 1 ], why = gate( S.step ), next = $( 'ppi-next' ), go = $( 'ppi-import' );
		$( 'ppi-back' ).hidden = i <= 0;
		$( 'ppi-back' ).disabled = S.busy;
		next.hidden = S.step === 'confirm';
		next.textContent = to ? fmt( L.nextTo, stepLabel( to ) ) : '';
		next.disabled = S.busy || !! why;
		go.hidden = S.step !== 'confirm';
		go.disabled = S.busy || ! $( 'ppi-confirm' ).checked;
		var hint = '';
		if ( ! S.busy && S.step !== 'review' ) {
			if ( why ) {
				hint = why;
			} else if ( [ 'plans', 'statuses', 'lp' ].indexOf( S.step ) >= 0 ) {
				hint = fmt( L.previewHint, S.out.length );
			} else if ( S.step === 'confirm' && go.disabled ) {
				hint = L.needCheck;
			}
		}
		$( 'ppi-next-hint' ).textContent = hint;
	}
	/** Show one step, and move focus to its heading so keyboard and screen reader users land there. */
	function go( k, focus ) {
		S.step = k;
		root.setAttribute( 'data-step', k );
		PANELS.forEach( function ( id ) {
			$( 'ppi-step-' + id ).hidden = id !== k;
		} );
		var box = $( 'ppi-rows-box' );
		if ( k === 'review' || k === 'done' ) {
			$( 'ppi-rows-slot-' + k ).appendChild( box );
			box.hidden = false;
		} else {
			box.hidden = true;
		}
		if ( k !== 'confirm' ) {
			$( 'ppi-confirm' ).checked = false;
		}
		$( 'ppi-error' ).hidden = true;
		renderNav();
		if ( focus !== false ) {
			var top = root.getBoundingClientRect().top + window.pageYOffset - 48;
			window.scrollTo( 0, Math.max( 0, top ) );
			$( 'ppi-h-' + k ).focus( { preventScroll: true } );
		}
	}
	function next() {
		var steps = activeSteps(), to = steps[ steps.indexOf( S.step ) + 1 ];
		if ( ! to || S.busy || gate( S.step ) ) {
			return;
		}
		if ( to === 'review' || ( to === 'confirm' && ! fresh( S.plan ) ) ) {
			if ( fresh( S.plan ) ) {
				go( 'review' );
				return;
			}
			runPreview( function () {
				go( 'review' );
			} );
			return;
		}
		if ( to === 'confirm' ) {
			renderConfirm();
		}
		go( to );
	}
	function back() {
		var steps = activeSteps(), i = steps.indexOf( S.step );
		if ( i > 0 && ! S.busy ) {
			go( steps[ i - 1 ] );
		}
	}

	/* ---------- render: choose and read ---------- */

	function opt( v, l, sel ) {
		return '<option value="' + esc( v ) + '"' + ( sel ? ' selected' : '' ) + '>' + esc( l ) + '</option>';
	}
	function renderPlatform() {
		var direct = S.mode === 'direct';
		$( 'ppi-direct' ).hidden = ! direct;
		$( 'ppi-file-box' ).hidden = direct;
		$( 'ppi-h-get' ).textContent = direct ? fmt( L.readTitle, S.source.label ) : L.fileTitle;
		if ( direct ) {
			renderSource();
			return;
		}
		$( 'ppi-platform-help' ).textContent = S.preset.help;
		$( 'ppi-csv-help' ).hidden = S.preset.id !== 'paywallproject';
		// The Stripe export sits in the step when it's recommended, under More options when it's optional.
		var box = $( 'ppi-stripe-box' );
		box.hidden = S.rules.stripe === 'none';
		$( S.rules.stripe === 'recommended' ? 'ppi-stripe-slot' : 'ppi-stripe-slot-more' ).appendChild( box );
		$( 'ppi-stripe-need' ).textContent = S.rules.stripe === 'recommended' ? L.recommended : L.optional;
		$( 'ppi-stripe-why' ).textContent = S.rules.stripe === 'recommended' ? L.stripeWhyRec : L.stripeWhyOpt;
		renderMore();
	}
	/** More options holds the column matches once there's a file, and an optional Stripe export. */
	function renderMore() {
		$( 'ppi-step-columns' ).hidden = ! S.f1;
		$( 'ppi-more' ).hidden = ! S.f1 && S.rules.stripe !== 'optional';
	}
	/** Step 2 for a direct source: what it reads, a key form if it needs one, and the read button. */
	function renderSource() {
		var s = S.source, key = s.kind === 'key';
		$( 'ppi-platform-help' ).textContent = s.kind === 'site' ? fmt( L.foundHelp, s.label ) : '';
		$( 'ppi-direct-about' ).textContent = s.about;
		$( 'ppi-direct-warning' ).hidden = ! s.warning;
		$( 'ppi-direct-warning' ).textContent = s.warning || '';
		$( 'ppi-key-box' ).hidden = ! key || s.connected;
		$( 'ppi-key-url-label' ).textContent = s.urlLabel || '';
		$( 'ppi-key-url' ).placeholder = s.urlHint || '';
		$( 'ppi-read' ).hidden = key && ! s.connected;
		$( 'ppi-read' ).textContent = S.records.length ? L.readAgain : ( s.kind === 'stripe' ? L.readStripe : L.readMembers );
		$( 'ppi-read' ).className = 'ppaccess-button' + ( S.records.length ? ' ppaccess-button--secondary' : '' );
		$( 'ppi-forget' ).hidden = ! key || ! s.connected;
	}
	function sourceOption( s ) {
		if ( s.kind === 'site' ) {
			return fmt( L.directSite, s.label, s.members );
		}
		return s.kind === 'stripe' ? L.directStripe : fmt( L.directKey, s.label );
	}
	function renderPlatformSelect() {
		var direct = C.sources || [], html = '';
		if ( direct.length ) {
			html += '<optgroup label="' + esc( L.groupDirect ) + '">' + direct.map( function ( s ) {
				return opt( 'direct:' + s.id, sourceOption( s ), false );
			} ).join( '' ) + '</optgroup>';
		}
		html += '<optgroup label="' + esc( L.groupFile ) + '">' + C.presets.map( function ( p, i ) {
			return opt( 'file:' + i, p.label, false );
		} ).join( '' ) + '</optgroup>';
		$( 'ppi-platform' ).innerHTML = html;
		var site = direct.filter( function ( s ) {
			return s.kind === 'site';
		} );
		if ( site.length ) {
			$( 'ppi-found' ).hidden = false;
			$( 'ppi-found' ).textContent = fmt( L.foundIntro, site.map( function ( s ) {
				return fmt( L.foundItem, s.label, s.members );
			} ).join( ', ' ) );
		}
		// A link can ask for a source, such as the retired Leaky Paywall importer's.
		if ( C.select ) {
			var asked = direct.filter( function ( s ) {
				return s.id === C.select;
			} )[ 0 ];
			if ( asked ) {
				return 'direct:' + asked.id;
			}
			var file = { leakypaywall: 'leaky' }[ C.select ] || C.select;
			for ( var p = 0; p < C.presets.length; p++ ) {
				if ( C.presets[ p ].id === file ) {
					return 'file:' + p;
				}
			}
		}
		return site.length ? 'direct:' + site[ 0 ].id : 'file:0';
	}
	/** Switch between a direct source and an export file's settings. */
	function choose( value ) {
		var parts = String( value ).split( ':' );
		root.removeAttribute( 'data-source' );
		S.records = [];
		S.directStatus = {};
		S.directLevel = {};
		S.levels = {};
		S.statuses = {};
		S.rows = [];
		S.out = [];
		$( 'ppi-read-status' ).textContent = '';
		resetLpSettings();
		invalidate();
		if ( parts[ 0 ] === 'direct' ) {
			S.mode = 'direct';
			S.source = ( C.sources || [] ).filter( function ( s ) {
				return s.id === parts[ 1 ];
			} )[ 0 ];
			S.rules = DIRECT_RULES;
			S.preset = { id: 'direct-' + S.source.id, label: S.source.label, help: '' };
			renderPlatform();
			renderNav();
			// Data on this site is read at once; an API is read when asked.
			if ( S.source.kind === 'site' ) {
				readSource();
			}
			return;
		}
		S.mode = 'file';
		S.source = null;
		S.preset = C.presets[ +parts[ 1 ] ] || C.presets[ 0 ];
		S.rules = RULES[ S.preset.id ] || RULES.other;
		S.f2 = null;
		$( 'ppi-stripe-status' ).textContent = '';
		renderPlatform();
		if ( S.f1 ) {
			S.map = {};
			autoMap();
			all();
		}
		renderNav();
	}
	function isLeaky() {
		return S.mode === 'direct' && !! S.source && S.source.id === 'leakypaywall';
	}
	function firstValue( col ) {
		if ( ! col || ! S.f1.rows.length ) {
			return '';
		}
		var r = S.f1.rows[ 0 ], g = getter( S.f1, r );
		return S.rules.virtual && S.rules.virtual[ col ] ? S.rules.virtual[ col ]( r, g, S.f1.headers.map( norm ) ) : g( col );
	}
	function renderColumns() {
		var H = headersWithVirtual(), missing = [];
		// With a Stripe export, plans and statuses can come from Stripe instead.
		var fromStripe = !! ( S.f2 && S.useStripe );
		$( 'ppi-columns' ).tBodies[ 0 ].innerHTML = FIELDS.map( function ( k ) {
			var cur = S.map[ k ] || '';
			if ( ! cur && ( k === 'email' || ( ! fromStripe && ( k === 'plan' || k === 'status' ) ) ) ) {
				missing.push( L.fields[ k ].replace( / \(.*$/, '' ) );
			}
			var sel = '<select data-col="' + k + '" aria-label="' + esc( L.fields[ k ] ) + '">' + opt( '', L.notInFile, ! cur ) + H.map( function ( h ) {
				return opt( h, h, h === cur );
			} ).join( '' ) + '</select>';
			return '<tr><td>' + esc( L.fields[ k ] ) + '</td><td>' + sel + '</td><td class="ppaccess-import__muted">' + esc( String( firstValue( cur ) ).slice( 0, 60 ) ) + '</td></tr>';
		} ).join( '' );
		var found = FIELDS.filter( function ( k ) {
			return S.map[ k ];
		} ).length;
		var summary = $( 'ppi-col-summary' );
		summary.textContent = fmt( L.colsFound, found ) + ( missing.length ? ' ' + fmt( L.colsMissing, missing.join( ', ' ) ) : '' );
		summary.className = 'ppaccess-import__summary' + ( missing.length ? ' is-missing' : '' );
		renderMore();
		if ( missing.length ) {
			$( 'ppi-more' ).open = true;
		}
	}
	function levelOptions( current ) {
		return opt( '', L.leaveOut, ! current ) + C.levels.map( function ( l ) {
			return opt( String( l.id ), l.name + ' (' + l.slug + ')', String( l.id ) === String( current ) );
		} ).join( '' );
	}
	function renderTables() {
		var c = collect();
		var pk = Object.keys( c.plans ).sort();
		$( 'ppi-plans' ).tBodies[ 0 ].innerHTML = pk.length ? pk.map( function ( k ) {
			return '<tr><td>' + esc( k ) + '</td><td class="ppaccess-import__num">' + c.plans[ k ] + '</td><td><select data-plan="' + esc( k ) + '" aria-label="' + esc( k ) + '">' + levelOptions( S.levels[ k ] ) + '</select></td></tr>';
		} ).join( '' ) : '<tr><td colspan="3" class="ppaccess-import__muted">' + esc( L.noPlans ) + '</td></tr>';
		$( 'ppi-statuses' ).tBodies[ 0 ].innerHTML = Object.keys( c.sts ).sort().map( function ( k ) {
			return '<tr><td>' + esc( k ) + '</td><td class="ppaccess-import__num">' + c.sts[ k ] + '</td><td><select data-status="' + esc( k ) + '" aria-label="' + esc( k ) + '">' + STATUSES.map( function ( s ) {
				return opt( s, L.statuses[ s ], s === S.statuses[ k ] );
			} ).join( '' ) + '</select></td></tr>';
		} ).join( '' );
	}
	function stat( n, label ) {
		return '<div class="ppaccess-import__stat"><b>' + esc( n ) + '</b><span>' + esc( label ) + '</span></div>';
	}
	function msg( type, text ) {
		return '<div class="ppaccess-import__msg ppaccess-import__msg--' + type + '">' + esc( text ) + '</div>';
	}
	function bullets( cls, title, items ) {
		if ( ! items.length ) {
			return '';
		}
		return ( title ? '<h3 class="ppaccess-import__subhead">' + esc( title ) + '</h3>' : '' ) + '<ul class="ppaccess-import__list ' + cls + '">' + items.map( function ( t ) {
			return '<li>' + esc( t ) + '</li>';
		} ).join( '' ) + '</ul>';
	}
	function renderConvert() {
		finalize();
		renderNav();
	}
	/** Any change to the input throws away a preview made from the old input. */
	function invalidate() {
		S.plan = null;
		S.result = null;
		$( 'ppi-error' ).hidden = true;
		$( 'ppi-confirm' ).checked = false;
		root.setAttribute( 'data-ready', root.getAttribute( 'data-ready' ) === '0' ? '0' : '1' );
	}
	function all() {
		if ( S.mode === 'direct' ? ! S.records.length : ! S.f1 ) {
			renderNav();
			return;
		}
		invalidate();
		extract();
		if ( S.mode !== 'direct' ) {
			renderColumns();
		}
		renderTables();
		renderConvert();
	}

	/* ---------- files ---------- */

	function readFile( input, cb ) {
		var file = input.files && input.files[ 0 ];
		if ( ! file ) {
			return;
		}
		var fr = new FileReader();
		fr.onload = function () {
			cb( parseCSV( String( fr.result ) ), file.name );
		};
		fr.readAsText( file );
	}
	function setF1( parsed, name ) {
		var status = $( 'ppi-file-status' );
		if ( ! parsed.headers.length ) {
			status.className = 'ppaccess-import__file is-error';
			status.textContent = L.fileEmpty;
			return;
		}
		S.f1 = parsed;
		S.f1name = name;
		S.map = {};
		S.levels = {};
		S.statuses = {};
		var note = '';
		var found = detectPreset( parsed.headers );
		if ( found >= 0 && C.presets[ found ].id !== S.preset.id ) {
			if ( S.preset.id === 'paywallproject' || S.preset.id === 'other' ) {
				// Dropped in with the default settings: use the platform the headers belong to.
				S.preset = C.presets[ found ];
				S.rules = RULES[ S.preset.id ] || RULES.other;
				$( 'ppi-platform' ).value = 'file:' + found;
				renderPlatform();
				note = '. ' + fmt( L.detectedUsed, S.preset.label );
			} else {
				note = '. ' + fmt( L.detectedOther, C.presets[ found ].label );
			}
		}
		autoMap();
		status.className = 'ppaccess-import__file is-ok';
		status.textContent = fmt( L.fileRead, name, parsed.rows.length, parsed.headers.length ) + note;
		all();
	}
	/** The index of the file preset whose export has these headers, or -1. */
	function detectPreset( headers ) {
		var have = {};
		headers.forEach( function ( h ) {
			have[ norm( h ) ] = true;
		} );
		var every = function ( list ) {
			return list.length > 0 && list.every( function ( h ) {
				return have[ h ];
			} );
		};
		for ( var i = 0; i < SIGNATURES.length; i++ ) {
			if ( every( SIGNATURES[ i ][ 1 ] ) || every( SIGNATURES[ i ][ 2 ] ) ) {
				for ( var p = 0; p < C.presets.length; p++ ) {
					if ( C.presets[ p ].id === SIGNATURES[ i ][ 0 ] ) {
						return p;
					}
				}
			}
		}
		return -1;
	}
	function setF2( parsed, name ) {
		var idx = stripeIndex( parsed );
		var status = $( 'ppi-stripe-status' );
		if ( ! idx || ! idx.count ) {
			S.f2 = null;
			status.className = 'ppaccess-import__file is-error';
			status.textContent = fmt( L.stripeNone, name );
		} else {
			S.f2 = parsed;
			status.className = 'ppaccess-import__file is-ok';
			status.textContent = fmt( L.stripeRead, name, idx.count );
		}
		S.statuses = {};
		all();
	}

	/* ---------- direct sources ---------- */

	function errText( err ) {
		return err && err.message ? err.message : String( err );
	}
	/** Read every page of the chosen source. Reading changes nothing. */
	function readSource() {
		var s = S.source;
		if ( ! s || S.busy ) {
			return;
		}
		var cursor = '', total = null, status = $( 'ppi-read-status' ), records = [];
		S.records = [];
		S.rows = [];
		S.out = [];
		invalidate();
		busy( true );
		root.setAttribute( 'data-source', 'reading' );
		status.className = 'ppaccess-import__file';
		status.textContent = L.reading;
		var stale = function () {
			return S.source !== s || S.mode !== 'direct';
		};
		var page = function () {
			return post( 'ppaccess_import_source_read', { source: s.id, cursor: cursor } ).then( function ( data ) {
				records = records.concat( data.records || [] );
				if ( data.total != null ) {
					total = data.total;
				}
				status.textContent = total ? fmt( L.readProgress, records.length, total ) : fmt( L.readSoFar, records.length );
				if ( data.done || ! data.next_cursor || stale() ) {
					return;
				}
				cursor = data.next_cursor;
				return page();
			} );
		};
		page().then( function () {
			if ( stale() ) {
				busy( false );
				return;
			}
			S.records = records;
			S.directStatus = {};
			S.directLevel = {};
			S.levels = {};
			S.statuses = {};
			status.className = 'ppaccess-import__file ' + ( records.length ? 'is-ok' : 'is-error' );
			status.textContent = records.length ? fmt( L.readDone, records.length, s.label ) : fmt( L.readNone, s.label );
			all();
			busy( false );
			renderSource();
			if ( isLeaky() ) {
				loadLpSettings( false );
			}
			root.setAttribute( 'data-source', 'read' );
		} ).catch( function ( err ) {
			busy( false );
			if ( stale() ) {
				return;
			}
			status.className = 'ppaccess-import__file is-error';
			status.textContent = fmt( L.requestFailed, errText( err ) );
			renderSource();
			root.setAttribute( 'data-source', 'failed' );
		} );
	}
	/** Check a pasted Ghost or Memberful key on the server, then read with it. */
	function connectSource() {
		var s = S.source, status = $( 'ppi-read-status' );
		busy( true );
		status.className = 'ppaccess-import__file';
		status.textContent = L.connecting;
		post( 'ppaccess_import_source_connect', { source: s.id, url: $( 'ppi-key-url' ).value, key: $( 'ppi-key' ).value } ).then( function ( entry ) {
			// The key stays on the server; don't keep it on the page.
			$( 'ppi-key' ).value = '';
			s.connected = true;
			busy( false );
			renderSource();
			status.className = 'ppaccess-import__file is-ok';
			status.textContent = entry.summary || '';
			readSource();
		} ).catch( function ( err ) {
			busy( false );
			renderSource();
			status.className = 'ppaccess-import__file is-error';
			status.textContent = fmt( L.requestFailed, errText( err ) );
		} );
	}
	function forgetSource() {
		var s = S.source;
		busy( true );
		post( 'ppaccess_import_source_forget', { source: s.id } ).then( function () {
			s.connected = false;
			S.records = [];
			S.rows = [];
			S.out = [];
			invalidate();
			busy( false );
			renderSource();
			$( 'ppi-read-status' ).className = 'ppaccess-import__file';
			$( 'ppi-read-status' ).textContent = L.forgotten;
		} ).catch( function ( err ) {
			busy( false );
			fail( err );
		} );
	}

	/* ---------- server ---------- */

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', C.nonce );
		Object.keys( data ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		return fetch( C.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then(
			function ( res ) {
				return res.json().catch( function () {
					return { success: false, data: { message: 'HTTP ' + res.status } };
				} );
			},
			function () {
				return { success: false, data: { message: L.networkError } };
			}
		).then( function ( json ) {
			if ( ! json || ! json.success ) {
				var m = json && json.data && json.data.message ? json.data.message : L.networkError;
				throw new Error( m );
			}
			return json.data;
		} );
	}
	function progress( done, total, text ) {
		$( 'ppi-progress' ).hidden = false;
		$( 'ppi-progress-bar' ).max = total;
		$( 'ppi-progress-bar' ).value = done;
		$( 'ppi-progress-text' ).textContent = text;
	}
	function busy( on ) {
		S.busy = on;
		root.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		Array.prototype.forEach.call( root.querySelectorAll( 'select, input, button' ), function ( el ) {
			el.disabled = on;
		} );
		if ( ! on ) {
			renderConvert();
		}
	}
	function fail( err ) {
		$( 'ppi-error' ).hidden = false;
		$( 'ppi-error' ).textContent = fmt( L.requestFailed, errText( err ) );
	}

	/** Check every row on the server. This saves nothing; it returns a token per chunk for the import. */
	function runPreview( then ) {
		invalidate();
		var rows = S.out.slice(), size = C.chunk, chunks = [];
		for ( var i = 0; i < rows.length; i += size ) {
			chunks.push( rows.slice( i, i + size ) );
		}
		var plan = { rows: [], tokens: [], totals: { create: 0, update: 0, skip: 0, warnings: 0 }, at: Date.now() };
		busy( true );
		var step = Promise.resolve();
		chunks.forEach( function ( chunk, n ) {
			step = step.then( function () {
				var from = n * size;
				progress( from, rows.length, fmt( L.checking, from + 1, from + chunk.length, rows.length ) );
				return post( 'ppaccess_import_preview', { rows: JSON.stringify( chunk ) } ).then( function ( data ) {
					data.rows.forEach( function ( r ) {
						r.sent = chunk[ r.index ];
						plan.rows.push( r );
					} );
					if ( data.import_token ) {
						plan.tokens.push( {
							token: data.import_token,
							rows: data.rows.filter( function ( r ) {
								return r.action !== 'skip';
							} )
						} );
					}
					[ 'create', 'update', 'skip', 'warnings' ].forEach( function ( k ) {
						plan.totals[ k ] += data.totals[ k ] || 0;
					} );
				} );
			} );
		} );
		step.then( function () {
			$( 'ppi-progress' ).hidden = true;
			S.plan = plan;
			busy( false );
			renderPlan();
			then();
		} ).catch( function ( err ) {
			$( 'ppi-progress' ).hidden = true;
			busy( false );
			fail( err );
		} );
	}

	/** The only writes: readers, then Leaky Paywall's groups and payments, then its settings if chosen. */
	function runImport() {
		var plan = S.plan;
		if ( ! plan || S.busy || ! $( 'ppi-confirm' ).checked ) {
			return;
		}
		if ( ! fresh( plan ) ) {
			runPreview( function () {
				go( 'review' );
			} );
			return;
		}
		var result = { rows: [], totals: { created: 0, updated: 0, skipped: 0, warnings: 0 }, failed: 0, settings: null };
		var sentByRef = {};
		plan.rows.forEach( function ( r ) {
			sentByRef[ r.email + '|' + r.ref ] = r.sent;
		} );
		busy( true );
		root.setAttribute( 'data-ready', 'importing' );
		var step = Promise.resolve();
		plan.tokens.forEach( function ( t, n ) {
			step = step.then( function () {
				progress( n, plan.tokens.length, fmt( L.importing, n + 1, plan.tokens.length ) );
				return post( 'ppaccess_import_apply', { import_token: t.token } ).then( function ( data ) {
					data.rows.forEach( function ( r ) {
						r.sent = sentByRef[ r.email + '|' + r.ref ];
						result.rows.push( r );
					} );
					[ 'created', 'updated', 'skipped', 'warnings' ].forEach( function ( k ) {
						result.totals[ k ] += data.totals[ k ] || 0;
					} );
				}, function ( err ) {
					result.failed++;
					t.rows.forEach( function ( r ) {
						result.rows.push( { ref: r.ref, email: r.email, action: 'skipped', user_id: r.user_id, skip_reason: 'import_failed', message: errText( err ), warnings: r.warnings, sent: r.sent } );
						result.totals.skipped++;
					} );
				} );
			} );
		} );
		step.then( function () {
			$( 'ppi-progress' ).hidden = true;
			// Rows the preview skipped are part of the record too.
			plan.rows.forEach( function ( r ) {
				if ( r.action === 'skip' ) {
					result.rows.push( { ref: r.ref, email: r.email, action: 'skipped', user_id: r.user_id, skip_reason: r.skip_reason, message: r.message, warnings: r.warnings, sent: r.sent } );
					result.totals.skipped++;
				}
			} );
			S.result = result;
			var after = Promise.resolve();
			if ( lpExtras() && plan.tokens.length ) {
				after = runHistory( result );
			}
			if ( lpChosen() ) {
				after = after.then( function () {
					return applyLpSettings( result );
				} );
			}
			return after;
		} ).then( function () {
			busy( false );
			renderResult();
		} );
	}

	/* ---------- Leaky Paywall: group accounts, payments, settings ---------- */

	/** Leaky Paywall's group accounts and payments, when it has any. */
	function lpExtras() {
		var ex = isLeaky() && S.source.extras;
		return ex && ( ex.groups || ex.payments ) ? ex : null;
	}
	/** Whether the last step also replaces the paywall settings. */
	function lpChosen() {
		return isLeaky() && $( 'ppi-lp-settings' ).checked && S.lpDiff.length > 0;
	}
	/** Old plan key → the level its readers were matched to, for groups and payments. */
	function lpPlanMap() {
		var map = {};
		S.rows.forEach( function ( o ) {
			var key = o.direct && o.direct.plan_key;
			if ( key && ! ( key in map ) ) {
				map[ key ] = levelOf( o ) || '';
			}
		} );
		return map;
	}
	/** After the readers are in: recreate group accounts, then add payments a page at a time. */
	function runHistory( result ) {
		var ex = lpExtras(), plan = JSON.stringify( lpPlanMap() );
		result.history = { groups: null, payments: 0, failed: '' };
		var payments = function ( offset ) {
			return post( 'ppaccess_import_lp_history', { phase: 'payments', offset: offset, plan_map: plan } ).then( function ( data ) {
				result.history.payments += data.recorded || 0;
				progress( data.next_offset, data.total || 1, fmt( L.paymentsWorking, data.next_offset, data.total ) );
				return data.done ? null : payments( data.next_offset );
			} );
		};
		var step = Promise.resolve();
		if ( ex.groups ) {
			step = step.then( function () {
				progress( 0, 1, L.groupsWorking );
				return post( 'ppaccess_import_lp_history', { phase: 'groups', plan_map: plan } ).then( function ( data ) {
					result.history.groups = data;
				} );
			} );
		}
		if ( ex.payments ) {
			step = step.then( function () {
				return payments( 0 );
			} );
		}
		return step.catch( function ( err ) {
			result.history.failed = errText( err );
		} ).then( function () {
			$( 'ppi-progress' ).hidden = true;
		} );
	}
	function applyLpSettings( result ) {
		progress( 0, 1, L.settingsWorking );
		return post( 'ppaccess_import_lp_settings_apply', {} ).then( function ( data ) {
			result.settings = { changed: data.changed };
			root.setAttribute( 'data-lp-settings', 'applied' );
		}, function ( err ) {
			result.settings = { failed: errText( err ) };
		} ).then( function () {
			$( 'ppi-progress' ).hidden = true;
		} );
	}
	function resetLpSettings() {
		S.lpDiff = [];
		$( 'ppi-lp-settings' ).checked = false;
		$( 'ppi-lp-settings-box' ).hidden = true;
		$( 'ppi-lp-undo-box' ).hidden = true;
		setStatus( $( 'ppi-lp-note' ), '', '' );
		$( 'ppi-lp-diff' ).tBodies[ 0 ].innerHTML = '';
	}
	function setStatus( el, type, text ) {
		el.className = 'ppaccess-import__file' + ( type ? ' is-' + type : '' );
		el.textContent = text;
	}
	/** Ask what bringing over Leaky Paywall's settings would change; show the table when the box is ticked. */
	function loadLpSettings( show ) {
		if ( show ) {
			setStatus( $( 'ppi-lp-note' ), '', L.lpLoading );
		}
		return post( 'ppaccess_import_lp_settings', {} ).then( function ( data ) {
			$( 'ppi-lp-undo-box' ).hidden = ! data.backup;
			$( 'ppi-lp-undo' ).hidden = false;
			if ( data.backup ) {
				setStatus( $( 'ppi-lp-status' ), 'ok', fmt( L.lpBackup, data.backup ) );
			}
			if ( ! show ) {
				return;
			}
			S.lpDiff = data.diff || [];
			$( 'ppi-lp-diff' ).tBodies[ 0 ].innerHTML = S.lpDiff.map( function ( d ) {
				return '<tr data-setting="' + esc( d.key ) + '"><td>' + esc( d.label ) + '</td><td>' + esc( d.now ) + '</td><td>' + esc( d.after ) + '</td></tr>';
			} ).join( '' );
			$( 'ppi-lp-settings-box' ).hidden = ! S.lpDiff.length || ! $( 'ppi-lp-settings' ).checked;
			setStatus( $( 'ppi-lp-note' ), S.lpDiff.length ? '' : 'ok', S.lpDiff.length ? '' : L.lpSame );
			renderNav();
		} ).catch( function ( err ) {
			setStatus( $( 'ppi-lp-note' ), 'error', fmt( L.requestFailed, errText( err ) ) );
		} );
	}
	/** Put the settings saved before Leaky Paywall's back. */
	function undoLpSettings( status, button ) {
		busy( true );
		post( 'ppaccess_import_lp_settings_undo', {} ).then( function ( data ) {
			busy( false );
			if ( S.step !== 'done' ) {
				// Stripe's mode may have changed, so a preview made before is stale.
				invalidate();
			}
			button.hidden = true;
			setStatus( status, 'ok', fmt( L.lpUndone, data.restored ) + ( data.kept && data.kept.length ? ' ' + fmt( L.lpKept, data.kept.join( ', ' ) ) : '' ) );
			root.setAttribute( 'data-lp-settings', 'undone' );
			if ( $( 'ppi-lp-settings' ).checked ) {
				loadLpSettings( true );
			}
		} ).catch( function ( err ) {
			busy( false );
			setStatus( status, 'error', fmt( L.requestFailed, errText( err ) ) );
		} );
	}

	/* ---------- render: review, confirm, results ---------- */

	function stripeCell( r ) {
		if ( r.action === 'skip' || r.action === 'skipped' ) {
			return L.none;
		}
		if ( r.stripe && r.stripe.subscription_status ) {
			return fmt( L.stripeStatus, r.stripe.subscription_status );
		}
		if ( r.stripe && r.stripe.checked ) {
			return L.stripeCustomer;
		}
		var sent = r.sent || {};
		if ( r.action === 'created' || r.action === 'updated' ) {
			return shortId( r.subscription_id || r.customer_id ) || L.none;
		}
		return sent.customer_id || sent.subscription_id ? L.stripeUnchecked : L.none;
	}
	/** sub_1UYzX4CgxOWS1li100hHDEHz → sub_…HDEHz; the report keeps the full ID. */
	function shortId( id ) {
		id = String( id || '' );
		return id.length > 16 ? id.slice( 0, 4 ) + '…' + id.slice( -5 ) : id;
	}
	function notes( r ) {
		var parts = [];
		if ( r.message ) {
			parts.push( '<span>' + esc( r.message ) + '</span>' );
		}
		( r.warnings || [] ).forEach( function ( w ) {
			parts.push( '<span class="ppaccess-import__warn">' + esc( w.message ) + '</span>' );
		} );
		if ( r.stripe_action_needed ) {
			parts.push( '<span class="ppaccess-import__warn">' + esc( r.stripe_action_needed ) + '</span>' );
		}
		return parts.join( '' );
	}
	function levelName( id ) {
		var name = String( id || '' );
		C.levels.forEach( function ( l ) {
			if ( String( l.id ) === String( id ) ) {
				name = l.name;
			}
		} );
		return name || L.none;
	}
	function renderRows( rows ) {
		var filter = $( 'ppi-filter' ).value || 'all';
		var shown = rows.filter( function ( r ) {
			if ( filter === 'all' ) {
				return true;
			}
			if ( filter === 'warnings' ) {
				return ( r.warnings && r.warnings.length ) || r.stripe_action_needed;
			}
			return r.action === filter;
		} );
		var max = 200;
		$( 'ppi-rows-summary' ).textContent = fmt( L.rowsSummary, rows.length );
		$( 'ppi-rows' ).tBodies[ 0 ].innerHTML = shown.slice( 0, max ).map( function ( r ) {
			var sent = r.sent || {};
			return '<tr class="is-' + esc( r.action ) + '"><td>' + esc( r.ref ) + '</td><td>' + esc( r.email ) + '</td><td><span class="ppaccess-import__action ppaccess-import__action--' + esc( r.action ) + '">' + esc( L.actions[ r.action ] || r.action ) + '</span></td><td>' + esc( levelName( r.level_id || sent.level_id ) ) + '</td><td>' + esc( r.status || sent.status || L.none ) + '</td><td title="' + esc( r.subscription_id || r.customer_id || '' ) + '">' + esc( stripeCell( r ) ) + '</td><td class="ppaccess-import__notes">' + notes( r ) + '</td></tr>';
		} ).join( '' );
		$( 'ppi-rows-more' ).textContent = shown.length > max ? fmt( L.rowsMore, max, shown.length ) : '';
	}
	function setFilter( actions ) {
		var sel = $( 'ppi-filter' );
		sel.innerHTML = opt( 'all', L.filterAll, true ) + actions.map( function ( a ) {
			return opt( a, L.actions[ a ], false );
		} ).join( '' ) + opt( 'warnings', L.filterWarn, false );
	}
	function plural( pair, n ) {
		return fmt( pair[ n === 1 ? 0 : 1 ], n );
	}
	/** Step 5: totals first, then warnings grouped in plain words, then every row on request. */
	function renderPlan() {
		var p = S.plan, t = p.totals, w = S.warn, warn = [], info = [];
		$( 'ppi-review-stats' ).innerHTML = stat( t.create, L.statCreate ) + stat( t.update, L.statUpdate ) + stat( t.skip, L.statSkip ) + stat( t.warnings, L.statWarn );
		$( 'ppi-review-msgs' ).innerHTML = todo( p ) ? msg( 'ok', L.reviewNote ) : ( p.rows.length ? msg( 'warn', L.importNone ) : '' );
		[ [ 'noLevel', L.msgNoLevel ], [ 'noEmail', L.msgNoEmail ], [ 'badDate', L.msgBadDate ], [ 'usDate', L.msgUsDate ], [ 'nonStripe', L.msgNonStripe ], [ 'resub', L.msgResub ] ].forEach( function ( m ) {
			if ( w[ m[ 0 ] ] ) {
				warn.push( fmt( m[ 1 ], w[ m[ 0 ] ] ) );
			}
		} );
		// The server's warnings, one line per kind with how many rows share it.
		var groups = {}, order = [], unchanged = 0;
		p.rows.forEach( function ( r ) {
			if ( r.action === 'skip' && r.skip_reason === 'unchanged' ) {
				unchanged++;
			} else if ( r.action === 'skip' && r.message ) {
				var sk = 'skip:' + ( r.skip_reason || r.message );
				if ( ! groups[ sk ] ) {
					groups[ sk ] = { text: fmt( L.skippedBecause, r.message ), n: 0 };
					order.push( sk );
				}
				groups[ sk ].n++;
			}
			( r.warnings || [] ).forEach( function ( x ) {
				var k = x.code || x.message;
				if ( ! groups[ k ] ) {
					groups[ k ] = { text: x.message, n: 0 };
					order.push( k );
				}
				groups[ k ].n++;
			} );
		} );
		order.forEach( function ( k ) {
			warn.push( groups[ k ].text + ( groups[ k ].n > 1 ? ' ' + fmt( L.moreLike, groups[ k ].n - 1 ) : '' ) );
		} );
		if ( w.matched ) {
			info.push( fmt( L.msgMatched, w.matched ) );
		}
		var ex = lpExtras();
		if ( ex ) {
			info.push( fmt( L.msgLpExtras, ex.groups, ex.payments ) );
		}
		if ( unchanged ) {
			info.push( fmt( L.msgUnchanged, unchanged ) );
		}
		if ( w.skipped ) {
			info.push( fmt( L.msgSkipped, w.skipped ) );
		}
		if ( w.dupes ) {
			info.push( fmt( L.msgDupes, w.dupes ) );
		}
		$( 'ppi-review-warnings' ).innerHTML = bullets( 'ppaccess-import__list--warn', L.warnTitle, warn );
		$( 'ppi-review-notes' ).innerHTML = bullets( 'ppaccess-import__list--calm', L.infoTitle, info );
		setFilter( [ 'create', 'update', 'skip' ] );
		renderRows( p.rows );
		$( 'ppi-rows-box' ).open = false;
		root.setAttribute( 'data-ready', 'preview' );
	}
	/** Step 6: exactly what the red button does, and what it doesn't. */
	function renderConfirm() {
		var p = S.plan, t = p.totals, n = todo( p ), fields = {}, links = 0, resub = 0, will = [], wont = [];
		p.rows.forEach( function ( r ) {
			if ( r.action === 'skip' ) {
				return;
			}
			var changes = r.changes || [];
			if ( r.action === 'update' ) {
				changes.forEach( function ( c ) {
					fields[ c ] = true;
				} );
			}
			if ( r.gateway === 'stripe' && /^sub_/.test( r.subscription_id || '' ) && ( r.action === 'create' || changes.indexOf( 'subscription_id' ) >= 0 ) ) {
				links++;
			}
			if ( r.sent && r.sent.resubscribe ) {
				resub++;
			}
		} );
		var changed = Object.keys( L.changes ).filter( function ( k ) {
			return fields[ k ];
		} ).map( function ( k ) {
			return L.changes[ k ];
		} ).join( L.listJoin );
		if ( t.create ) {
			will.push( plural( L.confirmCreate, t.create ) );
		}
		if ( t.update ) {
			will.push( fmt( L.confirmUpdate[ t.update === 1 ? 0 : 1 ], t.update, changed ) );
		}
		if ( links ) {
			will.push( plural( L.confirmLink, links ) );
		}
		if ( resub ) {
			will.push( fmt( L.confirmResub, resub ) );
		}
		var ex = lpExtras();
		if ( ex && n ) {
			will.push( fmt( L.confirmLpExtras, ex.groups, ex.payments ) );
		}
		if ( lpChosen() ) {
			will.push( fmt( L.confirmLpSettings, S.lpDiff.length ) );
		}
		wont.push( L.wontCharge, L.wontEmail );
		if ( S.mode !== 'direct' ) {
			wont.push( L.wontOldFile );
		} else if ( S.source.kind !== 'stripe' ) {
			wont.push( fmt( L.wontOld, S.source.label ) );
		}
		if ( ! lpChosen() ) {
			wont.push( L.wontSettings );
		}
		$( 'ppi-confirm-will' ).innerHTML = will.map( function ( x ) {
			return '<li>' + esc( x ) + '</li>';
		} ).join( '' );
		$( 'ppi-confirm-wont' ).innerHTML = wont.map( function ( x ) {
			return '<li>' + esc( x ) + '</li>';
		} ).join( '' );
		$( 'ppi-confirm-undo' ).textContent = n ? L.confirmUndo : '';
		$( 'ppi-confirm-label' ).textContent = n ? L.confirmCheck : L.confirmCheckLp;
		$( 'ppi-import' ).textContent = n ? plural( L.importButton, n ) : L.replaceButton;
	}
	function renderResult() {
		var r = S.result, t = r.totals, h = r.history, extra = '', notesHtml = '', next = [], resub = 0, fixes = 0;
		if ( h ) {
			if ( h.groups ) {
				extra += stat( h.groups.created, L.statGroups ) + stat( h.groups.members, L.statMembers );
				if ( h.groups.skipped && h.groups.skipped.length ) {
					notesHtml += msg( 'warn', fmt( L.msgGroupsSkipped, h.groups.skipped.length ) );
				}
			}
			extra += lpExtras() && lpExtras().payments ? stat( h.payments, L.statPayments ) : '';
			notesHtml += h.failed ? msg( 'err', fmt( L.historyFailed, h.failed ) ) : '';
		}
		$( 'ppi-result-stats' ).innerHTML = r.rows.length ? stat( t.created, L.statCreated ) + stat( t.updated, L.statUpdated ) + stat( t.skipped, L.statSkipped ) + stat( t.warnings, L.statWarn ) + extra : '';
		if ( r.settings && r.settings.failed ) {
			notesHtml += msg( 'err', fmt( L.settingsFailed, r.settings.failed ) );
		}
		$( 'ppi-result-msgs' ).innerHTML = ( r.failed ? msg( 'err', L.partialNote ) : '' ) + notesHtml + ( r.rows.length ? msg( 'ok', L.doneNote ) : '' );
		var applied = !! ( r.settings && ! r.settings.failed );
		$( 'ppi-done-undo-box' ).hidden = ! applied;
		$( 'ppi-done-undo' ).hidden = false;
		if ( applied ) {
			setStatus( $( 'ppi-done-lp-status' ), 'ok', fmt( L.lpApplied, r.settings.changed ) );
		}
		r.rows.forEach( function ( x ) {
			if ( x.action !== 'created' && x.action !== 'updated' ) {
				return;
			}
			if ( x.sent && x.sent.resubscribe ) {
				resub++;
			}
			if ( x.stripe_action_needed ) {
				fixes++;
			}
		} );
		if ( t.created || t.updated ) {
			next.push( L.nextCheck, L.nextTell );
			if ( resub ) {
				next.push( fmt( L.nextStop, resub ) );
			}
			if ( fixes ) {
				next.push( fmt( L.nextStripe, fixes ) );
			}
		}
		if ( r.rows.length ) {
			next.push( L.nextKeep );
		}
		$( 'ppi-next-title' ).hidden = ! next.length;
		$( 'ppi-next-steps' ).innerHTML = next.map( function ( x ) {
			return '<li>' + esc( x ) + '</li>';
		} ).join( '' );
		setFilter( [ 'created', 'updated', 'skipped' ] );
		renderRows( r.rows );
		$( 'ppi-done-report' ).hidden = ! r.rows.length;
		go( 'done' );
		$( 'ppi-rows-box' ).hidden = ! r.rows.length;
		root.setAttribute( 'data-ready', 'done' );
	}
	function downloadReport() {
		var rows = S.result ? S.result.rows : ( S.plan ? S.plan.rows : [] );
		var head = L.reportHead;
		var lines = [ head.join( ',' ) ].concat( rows.map( function ( r ) {
			var sent = r.sent || {};
			var values = [ r.ref, r.email, r.action, r.user_id == null ? '' : r.user_id, r.skip_reason || '', r.message || '', ( r.warnings || [] ).map( function ( w ) {
				return w.message;
			} ).join( ' | ' ), r.stripe_action_needed || '', r.level_id || sent.level_id || '', r.status || sent.status || '', r.expires_at || sent.expires || '', r.customer_id || sent.customer_id || '', r.subscription_id || sent.subscription_id || '', r.gateway || sent.gateway || '' ];
			return values.map( csvCell ).join( ',' );
		} ) );
		var blob = new Blob( [ '﻿' + lines.join( '\r\n' ) + '\r\n' ], { type: 'text/csv;charset=utf-8' } );
		var d = new Date();
		var a = document.createElement( 'a' );
		a.href = URL.createObjectURL( blob );
		a.download = 'paywallproject-import-' + ( S.result ? 'results' : 'preview' ) + '-' + d.getFullYear() + pad( d.getMonth() + 1 ) + pad( d.getDate() ) + '.csv';
		document.body.appendChild( a );
		a.click();
		setTimeout( function () {
			URL.revokeObjectURL( a.href );
			a.remove();
		}, 1000 );
	}

	/* ---------- events ---------- */

	root.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( t.dataset.col != null ) {
			S.map[ t.dataset.col ] = t.value;
			S.statuses = {};
			all();
		} else if ( t.dataset.plan != null ) {
			S.levels[ t.dataset.plan ] = t.value;
			invalidate();
			renderConvert();
		} else if ( t.dataset.status != null ) {
			S.statuses[ t.dataset.status ] = t.value;
			invalidate();
			renderTables();
			renderConvert();
		} else if ( t.id === 'ppi-use-stripe' ) {
			S.useStripe = t.checked;
			S.statuses = {};
			all();
		} else if ( t.id === 'ppi-lp-settings' ) {
			$( 'ppi-lp-settings-box' ).hidden = true;
			if ( t.checked ) {
				loadLpSettings( true );
			} else {
				setStatus( $( 'ppi-lp-note' ), '', '' );
			}
			renderNav();
		} else if ( t.id === 'ppi-filter' ) {
			renderRows( S.result ? S.result.rows : S.plan.rows );
		} else if ( t.id === 'ppi-confirm' ) {
			renderNav();
		}
	} );
	var initial = renderPlatformSelect();
	$( 'ppi-platform' ).value = initial;
	$( 'ppi-platform' ).addEventListener( 'change', function () {
		choose( this.value );
	} );
	$( 'ppi-file' ).addEventListener( 'change', function () {
		readFile( this, setF1 );
	} );
	$( 'ppi-stripe-file' ).addEventListener( 'change', function () {
		readFile( this, setF2 );
	} );
	$( 'ppi-read' ).addEventListener( 'click', readSource );
	$( 'ppi-connect' ).addEventListener( 'click', connectSource );
	$( 'ppi-forget' ).addEventListener( 'click', forgetSource );
	$( 'ppi-next' ).addEventListener( 'click', next );
	$( 'ppi-back' ).addEventListener( 'click', back );
	$( 'ppi-import' ).addEventListener( 'click', runImport );
	$( 'ppi-report' ).addEventListener( 'click', downloadReport );
	$( 'ppi-done-report' ).addEventListener( 'click', downloadReport );
	$( 'ppi-lp-undo' ).addEventListener( 'click', function () {
		undoLpSettings( $( 'ppi-lp-status' ), this );
	} );
	$( 'ppi-done-undo' ).addEventListener( 'click', function () {
		undoLpSettings( $( 'ppi-done-lp-status' ), this );
	} );

	choose( initial );
	go( 'source', false );
	root.setAttribute( 'data-ready', '1' );

	window.ppaccessImportWizard = { state: S, parseCSV: parseCSV, parseDate: parseDate, detectPreset: detectPreset };
}() );
