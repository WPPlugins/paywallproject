/**
 * Extras: ticking them on checkout and in My Account, charging them after a
 * plan checkout succeeds, and cancelling or resuming recurring ones.
 *
 * Loaded only where an extras list or extras card is printed.
 */
( function () {
	'use strict';

	var cfg = window.ppaccessFrontend || {};
	var i18n = window.wp && window.wp.i18n ? window.wp.i18n : null;
	var __ = i18n ? i18n.__ : function ( s ) { return s; };
	var sprintf = i18n ? i18n.sprintf : function ( s ) { return s; };
	var ROWS = '[data-ppaccess-extra], [data-ppaccess-extra-level]';

	function post( path, body ) {
		return fetch( String( cfg.rest || '' ).replace( /\/$/, '' ) + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce || '' },
			body: JSON.stringify( body )
		} ).then( function ( res ) {
			return res.json().catch( function () { return {}; } ).then( function ( data ) {
				return { ok: res.ok, body: data };
			} );
		} );
	}

	function money( cents, currency ) {
		try {
			return new Intl.NumberFormat( document.documentElement.lang || undefined, { style: 'currency', currency: currency || 'USD' } ).format( cents / 100 );
		} catch ( e ) {
			return ( cents / 100 ).toFixed( 2 );
		}
	}

	/** The picks in a container: products as {id, size}, other levels as {level}. */
	function picks( root ) {
		var out = [];
		root.querySelectorAll( ROWS ).forEach( function ( row ) {
			var box = row.querySelector( 'input[type="checkbox"]' );
			if ( ! box || ! box.checked ) { return; }
			if ( row.hasAttribute( 'data-ppaccess-extra-level' ) ) {
				out.push( { level: parseInt( row.getAttribute( 'data-ppaccess-extra-level' ), 10 ) } );
				return;
			}
			var select = row.querySelector( 'select' );
			out.push( { id: parseInt( row.getAttribute( 'data-ppaccess-extra' ), 10 ), size: select ? select.value : '' } );
		} );
		return out;
	}

	function shipTo( root ) {
		var out = {};
		[ 'name', 'line1', 'line2', 'city', 'state', 'postal_code', 'country' ].forEach( function ( key ) {
			var input = root.querySelector( '[name="ppaccess_ship_' + key + '"]' );
			out[ key ] = input ? input.value : '';
		} );
		return out;
	}

	/** Keep the address, option pickers and total in step with the ticks. */
	function bindList( root ) {
		var address = root.querySelector( '[data-ppaccess-extras-address]' );
		var total = root.querySelector( '[data-ppaccess-extras-total]' );
		var renews = root.querySelector( '[data-ppaccess-extras-renews]' );
		function refresh() {
			var today = 0, monthly = 0, yearly = 0, other = false, ships = false, currency = 'USD';
			root.querySelectorAll( ROWS ).forEach( function ( row ) {
				var box = row.querySelector( 'input[type="checkbox"]' );
				var size = row.querySelector( '.ppaccess-extra-size' );
				var on = box && box.checked;
				row.classList.toggle( 'is-selected', !! on );
				if ( size ) { size.hidden = ! on; }
				if ( ! on ) { return; }
				var amount = parseInt( row.getAttribute( 'data-amount' ), 10 ) || 0;
				// On sale, the first charge is lower than what it renews at.
				var renews = row.hasAttribute( 'data-renews' ) ? ( parseInt( row.getAttribute( 'data-renews' ), 10 ) || 0 ) : amount;
				currency = row.getAttribute( 'data-currency' ) || currency;
				today += amount;
				if ( row.getAttribute( 'data-billing' ) === 'month' ) { monthly += renews; }
				if ( row.getAttribute( 'data-billing' ) === 'year' ) { yearly += renews; }
				if ( row.getAttribute( 'data-billing' ) === 'other' ) { other = true; }
				if ( row.getAttribute( 'data-physical' ) === '1' ) { ships = true; }
			} );
			if ( address ) { address.hidden = ! ships; }
			if ( renews ) { renews.hidden = ! ( monthly > 0 || yearly > 0 || other ); }
			if ( total ) {
				if ( today <= 0 ) {
					total.hidden = true;
				} else {
					var now = money( today, currency ), text;
					if ( root.hasAttribute( 'data-ppaccess-extras-gift' ) ) {
						/* translators: %s: amount the products add to the gift. */
						text = sprintf( __( 'Added to the gift: %s.', 'paywallproject' ), now );
					} else if ( monthly > 0 && yearly > 0 ) {
						/* translators: 1: amount charged today, 2: monthly amount, 3: yearly amount. */
						text = sprintf( __( 'Add-ons: %1$s today, then %2$s a month and %3$s a year.', 'paywallproject' ), now, money( monthly, currency ), money( yearly, currency ) );
					} else if ( monthly > 0 ) {
						/* translators: 1: amount charged today, 2: monthly amount. */
						text = sprintf( __( 'Add-ons: %1$s today, then %2$s a month.', 'paywallproject' ), now, money( monthly, currency ) );
					} else if ( yearly > 0 ) {
						/* translators: 1: amount charged today, 2: yearly amount. */
						text = sprintf( __( 'Add-ons: %1$s today, then %2$s a year.', 'paywallproject' ), now, money( yearly, currency ) );
					} else {
						/* translators: %s: amount charged today. */
						text = sprintf( __( 'Add-ons: %s today.', 'paywallproject' ), now );
					}
					total.textContent = text;
					total.hidden = false;
				}
			}
			var form = root.closest ? root.closest( '#ppaccess-subscribe-form' ) : null;
			if ( form ) {
				form.setAttribute( 'data-ppaccess-addons-cents', String( today ) );
				form.setAttribute( 'data-ppaccess-addons-currency', currency );
				window.ppaccessExtrasTotals( form );
			}
		}
		root.addEventListener( 'change', refresh );
		refresh();
	}

	/**
	 * The "Add-ons today" and "Total today" rows of the order summary and the
	 * review step: shown while add-ons are ticked, so the total says what the
	 * card is charged today (the plan after coupons and credit, plus add-ons).
	 */
	window.ppaccessExtrasTotals = function ( form ) {
		var addons = parseInt( form.getAttribute( 'data-ppaccess-addons-cents' ) || '0', 10 ) || 0;
		var currency = form.getAttribute( 'data-ppaccess-addons-currency' ) || form.getAttribute( 'data-currency' ) || 'USD';
		var plan = parseInt( form.getAttribute( 'data-ppaccess-amount-cents' ) || '', 10 );
		var roots = [ form ];
		var around = form.closest( '.ppaccess-subscribe' ) || form.closest( '.ppaccess-standalone-page' );
		if ( around ) { roots.push( around ); }
		var seen = [];
		roots.forEach( function ( root ) {
			root.querySelectorAll( '[data-ppaccess-addons-row], [data-ppaccess-total-row], [data-ppaccess-amount-label]' ).forEach( function ( el ) {
				if ( seen.indexOf( el ) !== -1 ) { return; }
				seen.push( el );
				if ( el.hasAttribute( 'data-ppaccess-amount-label' ) ) {
					if ( ! el.hasAttribute( 'data-label' ) ) { el.setAttribute( 'data-label', el.textContent ); }
					el.textContent = addons > 0 ? __( 'Plan', 'paywallproject' ) : el.getAttribute( 'data-label' );
					return;
				}
				var isTotal = el.hasAttribute( 'data-ppaccess-total-row' );
				// Without a known plan amount, show the add-ons alone rather than a wrong total.
				el.hidden = addons <= 0 || ( isTotal && isNaN( plan ) );
				var value = el.querySelector( isTotal ? '[data-ppaccess-total-today]' : '[data-ppaccess-addons-due]' );
				if ( value ) { value.textContent = money( isTotal ? plan + addons : addons, currency ); }
			} );
		} );
	};

	/** Confirm any card checks Stripe asked for, one after another. */
	function confirmAll( stripe, secrets ) {
		return secrets.reduce( function ( chain, secret ) {
			return chain.then( function ( failed ) {
				if ( failed ) { return failed; }
				return stripe.confirmCardPayment( secret ).then( function ( result ) {
					return result.error ? ( result.error.message || __( 'Payment failed.', 'paywallproject' ) ) : null;
				} );
			} );
		}, Promise.resolve( null ) );
	}

	function stripeClient() {
		var keys = window.ppaccessExtras || cfg;
		if ( typeof Stripe === 'undefined' || ! keys.publishable_key ) { return null; }
		return keys.stripe_account ? Stripe( keys.publishable_key, { stripeAccount: keys.stripe_account } ) : Stripe( keys.publishable_key );
	}

	/** Picks and address for checkout's request body (paywall.js). */
	window.ppaccessExtrasPicks = function ( form ) {
		var list = form ? form.querySelector( '[data-ppaccess-extras]' ) : null;
		return list ? picks( list ) : [];
	};
	window.ppaccessExtrasShipTo = function ( form ) {
		var list = form ? form.querySelector( '[data-ppaccess-extras]' ) : null;
		return list ? shipTo( list ) : {};
	};

	/**
	 * Finish the extras checkout charged with the plan: confirm any card
	 * checks, report a failure. Resolves either way; the plan already stands.
	 */
	window.ppaccessExtrasFinish = function ( stripe, extras, setStatus ) {
		var pause = function () { return new Promise( function ( resolve ) { setTimeout( resolve, 3500 ); } ); };
		if ( extras.status === 'failed' ) {
			setStatus( extras.message || __( 'Your subscription is active, but the add-ons were not added.', 'paywallproject' ), true );
			return pause();
		}
		var secrets = extras.client_secrets || [];
		if ( ! secrets.length ) { return Promise.resolve(); }
		setStatus( __( 'Confirming your add-ons…', 'paywallproject' ), false );
		return confirmAll( stripe || stripeClient(), secrets ).then( function ( failed ) {
			if ( failed ) {
				setStatus( failed, true );
				return pause();
			}
		} );
	};

	/**
	 * A Stripe Payment Element for one kind of payment method (a card or a
	 * bank account), set up before any SetupIntent exists, in the site's
	 * currency. save() saves it through a SetupIntent (with the authorization
	 * a bank debit needs) and resolves to its id.
	 */
	function paymentField( mountAt, currency, type ) {
		var extrasCfg = window.ppaccessExtras || {};
		var activeGw = extrasCfg.payment_gateway || cfg.payment_gateway || 'stripe';
		if ( activeGw === 'authorizenet' && window.ppaccessCore && window.ppaccessCore.authorizeNetCard ) {
			var anetCfg = {
				authorizenet_login_id: extrasCfg.authorizenet_login_id || cfg.authorizenet_login_id || '',
				authorizenet_client_key: extrasCfg.authorizenet_client_key || cfg.authorizenet_client_key || ''
			};
			var anet = window.ppaccessCore.authorizeNetCard.create( anetCfg, mountAt, null );
			return {
				stripe: null,
				element: { destroy: function () { if ( mountAt ) { mountAt.innerHTML = ''; } }, on: function () {} },
				save: function () {
					return anet.createPaymentMethod().then( function ( res ) {
						if ( res.error || ! res.paymentMethod ) {
							throw new Error( ( res.error && res.error.message ) || __( 'That payment method could not be used. Please try another.', 'paywallproject' ) );
						}
						return res.paymentMethod.id;
					} );
				}
			};
		}
		var stripe = stripeClient();
		if ( ! stripe ) { return null; }
		var finish = function ( result ) {
			if ( result.error ) { throw new Error( result.error.message || __( 'That payment method could not be used. Please try another.', 'paywallproject' ) ); }
			var si = result.setupIntent || {};
			if ( si.status === 'requires_action' ) {
				// A bank account Stripe confirms with two small deposits.
				throw new Error( __( 'Stripe will send two small deposits to confirm this bank account. Once you have confirmed them from Stripe’s email, come back and try again, or use a card now.', 'paywallproject' ) );
			}
			var pm = si.payment_method;
			return typeof pm === 'string' ? pm : ( pm && pm.id ) || '';
		};
		var intent = function () {
			return post( '/public/extras/setup-intent', {} ).then( function ( res ) {
				if ( ! res.ok || ! res.body || ! res.body.client_secret ) {
					throw new Error( ( res.body && res.body.message ) || __( 'Could not open the payment form. Please try again.', 'paywallproject' ) );
				}
				return res.body.client_secret;
			} );
		};
		if ( 'card' === ( type || 'card' ) ) {
			// One line: card number, MM/YY, CVC and postal code. No wallets,
			// no Link sign-up.
			var card = stripe.elements().create( 'card', { hidePostalCode: false, disableLink: true, style: { base: { fontSize: '16px', color: '#121212' } } } );
			card.mount( mountAt );
			return {
				stripe: stripe,
				element: card,
				save: function () {
					return intent().then( function ( secret ) {
						return stripe.confirmCardSetup( secret, { payment_method: { card: card } } );
					} ).then( finish );
				}
			};
		}
		// A bank account: Stripe's form, set up before any SetupIntent exists
		// in the site's currency, with the authorization a debit needs.
		var elements = stripe.elements( { mode: 'setup', currency: String( currency || 'usd' ).toLowerCase(), setupFutureUsage: 'off_session', paymentMethodTypes: [ type ] } );
		var element = elements.create( 'payment' );
		element.mount( mountAt );
		return {
			stripe: stripe,
			element: element,
			save: function () {
				return elements.submit().then( function ( checked ) {
					if ( checked.error ) { throw new Error( checked.error.message ); }
					return intent();
				} ).then( function ( secret ) {
					return stripe.confirmSetup( { elements: elements, clientSecret: secret, redirect: 'if_required', confirmParams: { return_url: window.location.href } } );
				} ).then( finish );
			}
		};
	}

	function openModal( modal ) {
		if ( ! modal ) { return; }
		modal.hidden = false;
		document.body.style.overflow = 'hidden';
	}

	function closeModal( modal ) {
		if ( ! modal ) { return; }
		modal.hidden = true;
		document.body.style.overflow = '';
	}

	/**
	 * "Update" (Payment information) and "Fix payment" (a box whose payment
	 * failed) open the payment dialog: the method on file with "Update with
	 * card" or "Use a bank account", then just that form. What is saved pays
	 * for every subscription, and anything owed is charged to it at once.
	 */
	function bindFixCard() {
		var modal = document.querySelector( '[data-ppaccess-fix-card-panel]' );
		if ( ! modal ) { return; }
		var choose = modal.querySelector( '[data-ppaccess-pay-step="choose"]' );
		var enter = modal.querySelector( '[data-ppaccess-pay-step="enter"]' );
		var mountAt = modal.querySelector( '[data-ppaccess-fix-card-element]' );
		var result = modal.querySelector( '[data-ppaccess-fix-card-result]' );
		var pay = modal.querySelector( '[data-ppaccess-fix-card-pay]' );
		var field = null;
		var say = function ( text, error ) {
			result.textContent = text;
			result.classList.toggle( 'is-error', !! error );
		};
		var step = function ( showEnter ) {
			choose.hidden = showEnter;
			enter.hidden = ! showEnter;
		};
		document.querySelectorAll( '[data-ppaccess-fix-card]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				step( false );
				say( '', false );
				openModal( modal );
			} );
		} );
		modal.querySelectorAll( '[data-ppaccess-pay-type]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				if ( field ) { field.element.destroy(); }
				field = paymentField( mountAt, modal.getAttribute( 'data-currency' ), button.getAttribute( 'data-ppaccess-pay-type' ) );
				if ( ! field ) { return; }
				if ( 'card' !== button.getAttribute( 'data-ppaccess-pay-type' ) ) {
					// A publisher who does not take bank debits in Stripe.
					field.element.on( 'loaderror', function () {
						say( __( 'That payment method is not available here. Please use a card.', 'paywallproject' ), true );
					} );
				}
				step( true );
			} );
		} );
		modal.querySelector( '[data-ppaccess-pay-back]' ).addEventListener( 'click', function () { step( false ); } );
		modal.querySelectorAll( '[data-ppaccess-modal-close]' ).forEach( function ( el ) {
			el.addEventListener( 'click', function () { closeModal( modal ); } );
		} );
		pay.addEventListener( 'click', function () {
			if ( ! field ) { return; }
			pay.disabled = true;
			say( __( 'Saving…', 'paywallproject' ), false );
			field.save().then( function ( pm ) {
				return post( '/public/extras/update-card', { payment_method: pm } );
			} ).then( function ( res ) {
				if ( ! res.ok ) { throw new Error( ( res.body && res.body.message ) || __( 'That payment method could not be used. Please try another.', 'paywallproject' ) ); }
				var secret = res.body && res.body.client_secret;
				return ( secret ? field.stripe.confirmCardPayment( secret ).then( function ( confirmed ) {
					if ( confirmed.error ) { throw new Error( confirmed.error.message ); }
				} ) : Promise.resolve() ).then( function () { return res.body || {}; } );
			} ).then( function ( body ) {
				// Said on the page it reloads into, where it can be read.
				say( __( 'Saved.', 'paywallproject' ), false );
				try { window.sessionStorage.setItem( NOTICE_KEY, JSON.stringify( body.notice || {} ) ); } catch ( e ) { /* storage blocked */ }
				// Drop ?ppaccess_fix_card=1 so the form does not open again.
				var url = new URL( window.location.href );
				if ( url.searchParams.has( 'ppaccess_fix_card' ) ) {
					url.searchParams.delete( 'ppaccess_fix_card' );
					window.location.replace( url.toString() );
				} else {
					window.location.reload();
				}
			} ).catch( function ( err ) {
				pay.disabled = false;
				say( err.message || __( 'Network error.', 'paywallproject' ), true );
			} );
		} );
	}

	var NOTICE_KEY = 'ppaccess_account_notice';

	/** After a card update: what happened, at the top of My Account. */
	function showSavedNotice() {
		var raw = null;
		try { raw = window.sessionStorage.getItem( NOTICE_KEY ); window.sessionStorage.removeItem( NOTICE_KEY ); } catch ( e ) { return; }
		var notice = null;
		try { notice = raw ? JSON.parse( raw ) : null; } catch ( e ) { return; }
		var main = document.querySelector( '.ppaccess-account-main' ) || document.querySelector( '.ppaccess-account' );
		if ( ! notice || ! notice.title || ! main ) { return; }
		var box = document.createElement( 'div' );
		box.className = 'ppaccess-account-notice';
		box.setAttribute( 'role', 'status' );
		var title = document.createElement( 'strong' );
		title.textContent = notice.title;
		box.appendChild( title );
		if ( notice.body ) { box.appendChild( document.createTextNode( ' ' + notice.body ) ); }
		main.insertBefore( box, main.firstChild );
	}

	/** "Add a subscription" opens its list in a dialog. */
	function bindAddDialog() {
		var modal = document.querySelector( '[data-ppaccess-modal="add-subscription"]' );
		if ( ! modal ) { return; }
		document.querySelectorAll( '[data-ppaccess-open-add]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () { openModal( modal ); } );
			// From the paywall's "Add …" button: open with that one ticked.
			if ( button.hasAttribute( 'data-ppaccess-open-now' ) ) { openModal( modal ); }
		} );
		modal.querySelectorAll( '[data-ppaccess-modal-close]' ).forEach( function ( el ) {
			el.addEventListener( 'click', function () { closeModal( modal ); } );
		} );
	}

	function bindAccount( card ) {
		var form = card.querySelector( '[data-ppaccess-extras-add]' );
		if ( form ) {
			bindList( form );
			// No card on file: a card field in the box, saved before buying.
			var cardBox = form.querySelector( '[data-ppaccess-add-card]' );
			var newCard = cardBox ? paymentField( cardBox.querySelector( '[data-ppaccess-add-card-element]' ), cardBox.getAttribute( 'data-currency' ), 'card' ) : null;
			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				var result = form.querySelector( '.ppaccess-form-result' );
				var button = form.querySelector( 'button[type="submit"]' );
				var say = function ( text, error ) {
					if ( ! result ) { return; }
					result.textContent = text;
					result.classList.toggle( 'is-error', !! error );
				};
				var chosen = picks( form );
				if ( ! chosen.length ) { say( __( 'Pick at least one.', 'paywallproject' ), true ); return; }
				button.disabled = true;
				say( __( 'Adding…', 'paywallproject' ), false );
				var expected = 0;
				form.querySelectorAll( ROWS ).forEach( function ( row ) {
					var box = row.querySelector( 'input[type="checkbox"]' );
					if ( box && box.checked ) { expected += parseInt( row.getAttribute( 'data-amount' ), 10 ) || 0; }
				} );
				if ( cardBox && ! newCard ) {
					button.disabled = false;
					say( __( 'Could not open the payment form. Please try again.', 'paywallproject' ), true );
					return;
				}
				var saved = newCard ? newCard.save() : Promise.resolve( '' );
				saved.then( function ( pm ) {
					var body = { extras: chosen, ship_to: shipTo( form ), expected_cents: expected };
					if ( pm ) { body.payment_method = pm; }
					return post( '/public/extras/purchase', body );
				} ).then( function ( res ) {
					if ( ! res.ok ) {
						button.disabled = false;
						say( ( res.body && res.body.message ) || __( 'Could not add the add-ons.', 'paywallproject' ), true );
						// A sale started or ended: show the new prices.
						if ( res.body && res.body.code === 'ppaccess_extra_price_changed' ) {
							setTimeout( function () { window.location.reload(); }, 4000 );
						}
						return;
					}
					var secrets = ( res.body && res.body.client_secrets ) || [];
					var done = secrets.length ? confirmAll( stripeClient(), secrets ) : Promise.resolve( null );
					return done.then( function ( failed ) {
						if ( failed ) { button.disabled = false; say( failed, true ); return; }
						if ( document.querySelector( '[data-ppaccess-from-promo]' ) && typeof window.minilytics === 'function' ) {
							window.minilytics( 'goal', 'promo_bar_purchase', { total: String( expected ) } );
						}
						say( ( res.body && res.body.message ) || __( 'Your add-ons were added.', 'paywallproject' ), false );
						window.location.reload();
					} );
				} ).catch( function ( err ) {
					button.disabled = false;
					say( ( err && err.message ) || __( 'Network error.', 'paywallproject' ), true );
				} );
			} );
		}
		card.querySelectorAll( '[data-ppaccess-extra-action]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				// Cancel goes through the account page's confirm dialog
				// (paywall.js); only Resume is handled here.
				var action = button.getAttribute( 'data-ppaccess-extra-action' );
				button.disabled = true;
				post( '/public/extras/' + action, { order_id: parseInt( button.getAttribute( 'data-order-id' ), 10 ) } ).then( function ( res ) {
					if ( ! res.ok ) {
						button.disabled = false;
						window.alert( ( res.body && res.body.message ) || __( 'Something went wrong. Please try again.', 'paywallproject' ) );
						return;
					}
					window.location.reload();
				} );
			} );
		} );
	}

	/**
	 * The gift form offers only the products the chosen level offers: the
	 * others are hidden and unticked, and the section hides when none fit.
	 */
	function bindGiftLevel( list ) {
		var form = list.closest( '[data-ppaccess-gift-form]' );
		var select = form ? form.querySelector( '[data-ppaccess-gift-level]' ) : null;
		if ( ! select ) { list.hidden = false; return; }
		function sync() {
			var slug = ' ' + ( select.value || '' ) + ' ';
			var shown = 0;
			list.querySelectorAll( '[data-ppaccess-gift-for]' ).forEach( function ( wrap ) {
				var fits = select.value !== '' && ( wrap.getAttribute( 'data-ppaccess-gift-for' ) || '' ).indexOf( slug ) !== -1;
				wrap.hidden = ! fits;
				if ( fits ) { shown++; return; }
				var box = wrap.querySelector( 'input[type="checkbox"]' );
				if ( box && box.checked ) {
					box.checked = false;
					box.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
			} );
			list.hidden = shown === 0;
		}
		select.addEventListener( 'change', sync );
		sync();
	}

	document.querySelectorAll( '#ppaccess-subscribe-form [data-ppaccess-extras], [data-ppaccess-gift-form] [data-ppaccess-extras]' ).forEach( bindList );
	document.querySelectorAll( '[data-ppaccess-gift-form] [data-ppaccess-extras-gift]' ).forEach( bindGiftLevel );
	document.querySelectorAll( '[data-ppaccess-extras-account]' ).forEach( bindAccount );
	bindFixCard();
	bindAddDialog();
	showSavedNotice();

	// From the failed-payment bar on any page: open the card form straight away.
	if ( /[?&]ppaccess_fix_card=1(&|$)/.test( window.location.search ) ) {
		var fix = document.querySelector( '[data-ppaccess-fix-card]' );
		if ( fix ) { fix.click(); }
	}
}() );
