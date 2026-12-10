(function () {
	'use strict';

	window.ppaccessCore = window.ppaccessCore || {};

	var i18n = window.wp && window.wp.i18n ? window.wp.i18n : null;
	var __ = i18n ? i18n.__ : function (s) { return s; };

	function detectBrand(digits) {
		if (/^4/.test(digits)) { return 'Visa'; }
		if (/^(5[1-5]|2[2-7])/.test(digits)) { return 'Mastercard'; }
		if (/^3[47]/.test(digits)) { return 'Amex'; }
		if (/^(6011|65|64[4-9])/.test(digits)) { return 'Discover'; }
		return '';
	}

	function formatCardNumber(value) {
		var digits = String(value || '').replace(/\D+/g, '').slice(0, 19);
		return digits.replace(/(\d{4})(?=\d)/g, '$1 ');
	}

	function formatExpiry(value) {
		var digits = String(value || '').replace(/\D+/g, '').slice(0, 4);
		if (digits.length >= 3) {
			return digits.slice(0, 2) + ' / ' + digits.slice(2);
		}
		return digits;
	}

	function parseExpiry(value) {
		var digits = String(value || '').replace(/\D+/g, '');
		if (digits.length !== 4 && digits.length !== 6) {
			return null;
		}
		var month = digits.slice(0, 2);
		var year = digits.slice(2);
		var m = parseInt(month, 10);
		if (isNaN(m) || m < 1 || m > 12) {
			return null;
		}
		if (year.length === 2) {
			year = '20' + year;
		}
		return { month: month, year: year };
	}

	/**
	 * Inline Authorize.net Accept.js card form.
	 *
	 * Inputs deliberately omit `name` attributes so raw card numbers can never
	 * be serialized into a form POST to WordPress. Accept.js tokenizes the card
	 * directly in the browser and returns opaqueData (dataDescriptor + dataValue).
	 */
	window.ppaccessCore.authorizeNetCard = {
		create: function (cfg, mountTarget, errorTarget) {
			var listeners = [];
			var state = { complete: false, error: null };

			var wrap = document.createElement('div');
			wrap.className = 'ppaccess-anet-fields';

			var numRow = document.createElement('div');
			numRow.className = 'ppaccess-anet-row ppaccess-anet-row--number';
			var numLabel = document.createElement('label');
			numLabel.className = 'ppaccess-anet-label';
			numLabel.textContent = __('Card number', 'paywallproject');
			var numWrap = document.createElement('div');
			numWrap.className = 'ppaccess-anet-input-wrap';
			var numInput = document.createElement('input');
			numInput.type = 'text';
			numInput.inputMode = 'numeric';
			numInput.autocomplete = 'cc-number';
			numInput.placeholder = '1234 5678 9012 3456';
			numInput.className = 'ppaccess-anet-input ppaccess-anet-number';
			numInput.setAttribute('data-ppaccess-anet', 'number');
			var brandBadge = document.createElement('span');
			brandBadge.className = 'ppaccess-anet-brand';
			brandBadge.setAttribute('aria-hidden', 'true');
			numWrap.appendChild(numInput);
			numWrap.appendChild(brandBadge);
			numRow.appendChild(numLabel);
			numRow.appendChild(numWrap);

			var metaRow = document.createElement('div');
			metaRow.className = 'ppaccess-anet-row ppaccess-anet-row--meta';

			var expField = document.createElement('div');
			expField.className = 'ppaccess-anet-col';
			var expLabel = document.createElement('label');
			expLabel.className = 'ppaccess-anet-label';
			expLabel.textContent = __('Expiration', 'paywallproject');
			var expInput = document.createElement('input');
			expInput.type = 'text';
			expInput.inputMode = 'numeric';
			expInput.autocomplete = 'cc-exp';
			expInput.placeholder = 'MM / YY';
			expInput.className = 'ppaccess-anet-input ppaccess-anet-exp';
			expInput.setAttribute('data-ppaccess-anet', 'exp');
			expField.appendChild(expLabel);
			expField.appendChild(expInput);

			var cvcField = document.createElement('div');
			cvcField.className = 'ppaccess-anet-col';
			var cvcLabel = document.createElement('label');
			cvcLabel.className = 'ppaccess-anet-label';
			cvcLabel.textContent = __('Security code', 'paywallproject');
			var cvcInput = document.createElement('input');
			cvcInput.type = 'text';
			cvcInput.inputMode = 'numeric';
			cvcInput.autocomplete = 'cc-csc';
			cvcInput.placeholder = '123';
			cvcInput.maxLength = 4;
			cvcInput.className = 'ppaccess-anet-input ppaccess-anet-cvc';
			cvcInput.setAttribute('data-ppaccess-anet', 'cvc');
			cvcField.appendChild(cvcLabel);
			cvcField.appendChild(cvcInput);

			var zipField = document.createElement('div');
			zipField.className = 'ppaccess-anet-col';
			var zipLabel = document.createElement('label');
			zipLabel.className = 'ppaccess-anet-label';
			zipLabel.textContent = __('ZIP / Postal code', 'paywallproject');
			var zipInput = document.createElement('input');
			zipInput.type = 'text';
			zipInput.autocomplete = 'postal-code';
			zipInput.placeholder = '12345';
			zipInput.className = 'ppaccess-anet-input ppaccess-anet-zip';
			zipInput.setAttribute('data-ppaccess-anet', 'zip');
			zipField.appendChild(zipLabel);
			zipField.appendChild(zipInput);

			metaRow.appendChild(expField);
			metaRow.appendChild(cvcField);
			metaRow.appendChild(zipField);

			wrap.appendChild(numRow);
			wrap.appendChild(metaRow);

			if (mountTarget) {
				mountTarget.innerHTML = '';
				mountTarget.appendChild(wrap);
			}

			var postalMirror = mountTarget && mountTarget.parentNode
				? mountTarget.parentNode.querySelector('[name="card_postal_code"]')
				: null;

			function notify() {
				var digits = numInput.value.replace(/\D+/g, '');
				var exp = parseExpiry(expInput.value);
				var cvc = cvcInput.value.replace(/\D+/g, '');
				brandBadge.textContent = detectBrand(digits);

				state.complete = digits.length >= 13 && !!exp && cvc.length >= 3;
				if (postalMirror) {
					postalMirror.value = zipInput.value.trim();
				}
				if (errorTarget && state.complete) {
					errorTarget.textContent = '';
				}
				listeners.forEach(function (fn) {
					fn({ complete: state.complete, error: state.error, value: { postalCode: zipInput.value.trim() } });
				});
			}

			numInput.addEventListener('input', function () {
				numInput.value = formatCardNumber(numInput.value);
				notify();
			});
			expInput.addEventListener('input', function () {
				expInput.value = formatExpiry(expInput.value);
				notify();
			});
			cvcInput.addEventListener('input', function () {
				cvcInput.value = cvcInput.value.replace(/\D+/g, '').slice(0, 4);
				notify();
			});
			zipInput.addEventListener('input', notify);

			function tokenize() {
				return new Promise(function (resolve) {
					var digits = numInput.value.replace(/\D+/g, '');
					var exp = parseExpiry(expInput.value);
					var cvc = cvcInput.value.replace(/\D+/g, '');
					var zip = zipInput.value.trim();

					if (digits.length < 13) {
						var msgNum = __('Enter a valid card number.', 'paywallproject');
						if (errorTarget) { errorTarget.textContent = msgNum; }
						resolve({ error: { message: msgNum } });
						return;
					}
					if (!exp) {
						var msgExp = __('Enter a valid expiration date (MM / YY).', 'paywallproject');
						if (errorTarget) { errorTarget.textContent = msgExp; }
						resolve({ error: { message: msgExp } });
						return;
					}
					if (cvc.length < 3) {
						var msgCvc = __('Enter a valid security code.', 'paywallproject');
						if (errorTarget) { errorTarget.textContent = msgCvc; }
						resolve({ error: { message: msgCvc } });
						return;
					}
					if (!window.Accept || typeof window.Accept.dispatchData !== 'function') {
						var msgLoad = __('Authorize.net payment script did not load. Please reload the page and try again.', 'paywallproject');
						if (errorTarget) { errorTarget.textContent = msgLoad; }
						resolve({ error: { message: msgLoad } });
						return;
					}

					var secureData = {
						authData: {
							clientKey: String(cfg.authorizenet_client_key || ''),
							apiLoginID: String(cfg.authorizenet_login_id || '')
						},
						cardData: {
							cardNumber: digits,
							month: exp.month,
							year: exp.year,
							cardCode: cvc
						}
					};
					if (zip) {
						secureData.cardData.zip = zip;
					}

					window.Accept.dispatchData(secureData, function (response) {
						if (!response || !response.messages || response.messages.resultCode === 'Error') {
							var first = response && response.messages && response.messages.message && response.messages.message[0];
							var errMsg = (first && first.text) || __('Card could not be verified. Please check your details.', 'paywallproject');
							if (errorTarget) { errorTarget.textContent = errMsg; }
							resolve({ error: { message: errMsg } });
							return;
						}
						var od = response.opaqueData || {};
						if (!od.dataDescriptor || !od.dataValue) {
							var missingMsg = __('Authorize.net did not return a payment token.', 'paywallproject');
							if (errorTarget) { errorTarget.textContent = missingMsg; }
							resolve({ error: { message: missingMsg } });
							return;
						}
						if (errorTarget) { errorTarget.textContent = ''; }
						resolve({
							paymentMethod: {
								id: 'anet:' + od.dataDescriptor + '|' + od.dataValue
							},
							opaqueData: od
						});
					});
				});
			}

			return {
				on: function (event, fn) {
					if (event === 'change' && typeof fn === 'function') {
						listeners.push(fn);
					}
				},
				isComplete: function () { return state.complete; },
				createPaymentMethod: tokenize,
				clear: function () {
					numInput.value = '';
					expInput.value = '';
					cvcInput.value = '';
					zipInput.value = '';
					notify();
				}
			};
		}
	};
})();
