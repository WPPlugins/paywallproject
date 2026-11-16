(function () {
	'use strict';

	window.ppaccessCore = window.ppaccessCore || {};

	// Classic combined card element (card number + expiry + CVC + ZIP).
	window.ppaccessCore.stripeCard = {
		create: function (stripe, mountTarget, errorTarget) {
			var elements = stripe.elements();
			var card = elements.create('card', {
				hidePostalCode: false,
				style: {
					base: {
						fontSize: '15px',
						color: '#1f2937',
						'::placeholder': { color: '#9ca3af' },
						fontFamily: 'system-ui, -apple-system, sans-serif'
					},
					invalid: { color: '#b91c1c' }
				}
			});
			if (mountTarget) {
				mountTarget.innerHTML = '';
				card.mount(mountTarget);
			}

			// Mirror the postal code into a hidden input so the tax estimate
			// can read it without touching the iframe.  The input is a sibling of
			// the mount target (not inside it) so Stripe's innerHTML wipe doesn't
			// destroy it.
			var postalInput = mountTarget && mountTarget.parentNode
				? mountTarget.parentNode.querySelector('[name="card_postal_code"]')
				: null;

			card.on('change', function (event) {
				if (errorTarget) {
					errorTarget.textContent = event.error ? event.error.message : '';
				}
				if (postalInput && event.value && event.value.postalCode !== undefined) {
					postalInput.value = event.value.postalCode;
				}
			});

			return {
				elements: elements,
				card: card
			};
		}
	};

	// Modern Payment Element, cards only (see create-subscription-intent).
	// Mounting is handled by the caller after the container is visible in the DOM.
	//
	// Deferred mode: no SetupIntent exists until the reader submits. The
	// browser turns the card into a PaymentMethod (Stripe does not ask the bank
	// at that point), and the server checks the CAPTCHA before it asks Stripe
	// to check the card. Creating an intent on page load let anyone test
	// stolen cards against Stripe without passing the CAPTCHA.
	window.ppaccessCore.stripePaymentElement = {
		createElements: function (stripe, currency) {
			return stripe.elements({
				mode: 'setup',
				currency: String(currency || 'usd').toLowerCase(),
				paymentMethodTypes: ['card'],
				paymentMethodCreation: 'manual',
				appearance: {
					theme: 'stripe',
					variables: {
						fontFamily: 'system-ui, -apple-system, sans-serif',
						fontSizeBase: '15px',
						colorText: '#1f2937',
						colorDanger: '#b91c1c'
					}
				}
			});
		}
	};
})();
