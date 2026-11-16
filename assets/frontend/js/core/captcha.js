(function () {
	'use strict';

	window.ppaccessCore = window.ppaccessCore || {};

	// How long a submit waits for a fresh Turnstile token before sending
	// without one. Long enough for a reader to tick a checkbox Turnstile shows.
	var TURNSTILE_WAIT_MS = 30000;

	// How long a submit waits for a reCAPTCHA v3 token. v3 never asks the
	// reader anything, so a token that has not come by now is not coming.
	var RECAPTCHA_WAIT_MS = 10000;

	// When Turnstile last reported an error. With appearance interaction-only
	// an erroring widget (a hostname the key does not allow, a bad key,
	// Cloudflare down) shows the reader nothing, so a submit waiting for its
	// token stops at the error instead of sitting out the whole wait.
	// An error in the last 10s before the submit counts too: Cloudflare
	// retries a broken widget every few seconds, so it is still broken.
	// Widgets name this callback in data-error-callback; returning nothing
	// leaves Cloudflare's own retry in place.
	var turnstileErrorAt = 0;
	window.ppaccessTurnstileError = function (code) {
		turnstileErrorAt = Date.now();
		console.warn('PaywallProject Captcha: Turnstile error', code);
	};

	// When the provider's script is ready to render widgets by hand. Resolves
	// false if it never loads (blocked, offline), so callers don't hang.
	function apiReady(provider) {
		return new Promise(function (resolve) {
			var tries = 0;
			(function poll() {
				if (provider === 'turnstile' && window.turnstile && typeof window.turnstile.render === 'function') {
					resolve(true);
					return;
				}
				if (provider === 'recaptcha_v2' && window.grecaptcha && typeof window.grecaptcha.render === 'function') {
					resolve(true);
					return;
				}
				if (++tries > 300) { resolve(false); return; }
				setTimeout(poll, 100);
			})();
		});
	}

	// The reCAPTCHA v2 widget id of a widget element. Widgets rendered here
	// carry it in data-widget-id; for widgets Google rendered on page load,
	// its response field is #g-recaptcha-response (widget 0) or
	// #g-recaptcha-response-N.
	function recaptchaWidgetId(el) {
		if (!el) { return null; }
		var id = el.getAttribute('data-widget-id');
		if (id !== null && id !== '') { return parseInt(id, 10); }
		var field = el.querySelector('textarea[name="g-recaptcha-response"]');
		if (!field || !field.id) { return null; }
		var m = field.id.match(/^g-recaptcha-response(?:-(\d+))?$/);
		return m ? (m[1] ? parseInt(m[1], 10) : 0) : null;
	}

	window.ppaccessCore.captcha = {
		// Render the v2 / Turnstile widgets under root that are not rendered
		// yet. The providers only render widgets that are in the page when
		// their script loads, so markup added later (a paywall the resolver
		// fetched, a form step built in the browser) needs this.
		render: function (cfg, root) {
			var provider = (cfg && cfg.captcha_provider) || 'none';
			var siteKey = (cfg && cfg.captcha_site_key) || '';
			var selector = provider === 'turnstile' ? '.cf-turnstile' : (provider === 'recaptcha_v2' ? '.g-recaptcha' : '');
			if (!selector || !siteKey || !root) { return Promise.resolve(); }
			return apiReady(provider).then(function (ready) {
				if (!ready) { return; }
				var widgets = root.querySelectorAll(selector);
				for (var i = 0; i < widgets.length; i++) {
					var el = widgets[i];
					// Rendered already (by the provider on load, or here).
					if (el.getAttribute('data-widget-id') !== null || el.querySelector('iframe, input, textarea')) { continue; }
					try {
						var key = el.getAttribute('data-sitekey') || siteKey;
						var id = provider === 'turnstile'
							? window.turnstile.render(el, {
								sitekey: key,
								appearance: el.getAttribute('data-appearance') || 'interaction-only',
								'error-callback': window.ppaccessTurnstileError
							})
							: window.grecaptcha.render(el, { sitekey: key });
						if (id !== undefined && id !== null) { el.setAttribute('data-widget-id', String(id)); }
					} catch (e) {
						console.warn('PaywallProject Captcha: could not render the widget', e);
					}
				}
			});
		},

		// Whether a form's widget is ready to submit. False when the reader
		// still has to tick its box: a v2 checkbox without an answer, or a
		// Turnstile box on show (interaction-only shows it only when Cloudflare
		// needs a click) with no token yet. Callers ask before submitting, so
		// pressing the button first gets a prompt, not a long wait. True for
		// v3 and for a Turnstile widget that is hidden (still solving on its
		// own; the submit waits for it), erroring, or not loaded.
		hasAnswer: function (cfg, form) {
			if (!cfg || !cfg.captcha_site_key || !form) { return true; }
			if (cfg.captcha_provider === 'turnstile') {
				var box = form.querySelector('.cf-turnstile');
				if (!box || box.style.display === 'none' || typeof window.turnstile === 'undefined') { return true; }
				var tokenInput = box.querySelector('[name="cf-turnstile-response"]');
				if (tokenInput && tokenInput.value) { return true; }
				if (turnstileErrorAt && Date.now() - turnstileErrorAt < 10000) { return true; }
				return box.getBoundingClientRect().height < 5;
			}
			if (cfg.captcha_provider !== 'recaptcha_v2') { return true; }
			var el = form.querySelector('.g-recaptcha');
			if (!el) { return true; }
			var field = el.querySelector('textarea[name="g-recaptcha-response"]');
			return !!(field && field.value);
		},

		// Clear a form's v2 widget once its answer was sent: Google accepts
		// each answer once, so the next request needs a new one.
		reset: function (cfg, form) {
			if (!cfg || cfg.captcha_provider !== 'recaptcha_v2' || !form || !window.grecaptcha || typeof window.grecaptcha.reset !== 'function') { return; }
			var id = recaptchaWidgetId(form.querySelector('.g-recaptcha'));
			if (id === null) { return; }
			try { window.grecaptcha.reset(id); } catch (e) { /* widget gone */ }
		},

		add: function (cfg, form, body, action) {
			body = body || {};
			if (!form) { return Promise.resolve(body); }

			// Validate config
			if (!cfg) {
				console.warn('PaywallProject Captcha: No config provided');
				return Promise.resolve(body);
			}

			var provider = cfg.captcha_provider || 'none';
			var siteKey = cfg.captcha_site_key || '';

			if (provider === 'none' || !siteKey) {
				return Promise.resolve(body);
			}

			// Handle reCAPTCHA v3: always execute fresh — tokens are single-use and
			// expire after ~2 minutes. Never reuse a token cached in the hidden input
			// from a previous (possibly failed) submission.
			if (provider === 'recaptcha_v3') {
				return new Promise(function (resolve) {
					// Google's script can be blocked (an ad or privacy blocker, a
					// firewall) or slow. Past the limit, send without a token: the
					// server says the check could not run, instead of the reader
					// waiting on a spinner forever.
					var settled = false;
					var finish = function () {
						if (settled) { return; }
						settled = true;
						resolve(body);
					};
					var deadline = Date.now() + RECAPTCHA_WAIT_MS;
					setTimeout(function () {
						if (!settled) { console.warn('PaywallProject Captcha: no reCAPTCHA token in time; sending without one'); }
						finish();
					}, RECAPTCHA_WAIT_MS);
					function executeWhenReady() {
						if (settled) { return; }
						// Wait for the onload callback to fire (ppaccessRecaptchaLoaded flag)
						if (typeof window.ppaccessRecaptchaLoaded === 'undefined' || !window.ppaccessRecaptchaLoaded) {
							if (Date.now() < deadline) { setTimeout(executeWhenReady, 100); }
							return;
						}
						// Now use grecaptcha.ready() which ensures internal initialization is complete
						grecaptcha.ready(function () {
							grecaptcha.execute(siteKey, { action: action || 'ppaccess_signup' }).then(function (token) {
								if (settled) { return; }
								body.captcha_token = token;
								var input = form.querySelector('[name="captcha_token"]');
								if (input) { input.value = token; }
								finish();
							}).catch(function (err) {
								console.error('PaywallProject Captcha: reCAPTCHA execute failed', err);
								finish();
							});
						});
					}
					executeWhenReady();
				});
			}

			// Handle Turnstile. Tokens are single-use, so each one is sent once.
			if (provider === 'turnstile') {
				var widgetEl = form.querySelector('.cf-turnstile');
				// No widget in this form (sign-in, lost password, the paywall's
				// inline sign-in) or no Turnstile script (blocked, offline): send
				// without a token rather than wait for one that can never come.
				// Routes that need a token answer that it is missing, so the
				// reader sees a message instead of a spinner.
				if (!widgetEl || typeof turnstile === 'undefined') {
					if (widgetEl) { console.warn('PaywallProject Captcha: Turnstile not loaded'); }
					return Promise.resolve(body);
				}
				var tokenField = function () {
					return widgetEl.querySelector('[name="cf-turnstile-response"]') || form.querySelector('[name="cf-turnstile-response"]');
				};
				// Cloudflare accepts each token once. Once one is sent, reset the
				// widget straight away, so the next submit finds a new token (or
				// the reader sees a fresh checkbox) instead of reusing a spent one.
				var take = function (token) {
					body['cf-turnstile-response'] = token;
					var field = tokenField();
					if (field) { field.value = ''; }
					try {
						turnstile.reset(widgetEl.getAttribute('data-widget-id') || widgetEl);
					} catch (e) {
						console.warn('PaywallProject Captcha: Turnstile reset failed', e);
					}
					return body;
				};
				return new Promise(function (resolve) {
					// Long enough for a reader to tick a checkbox the widget is
					// showing; after that, send without a token so the form answers.
					var started = Date.now();
					var deadline = started + TURNSTILE_WAIT_MS;
					(function waitForToken() {
						var input = tokenField();
						var token = input ? input.value : '';
						if (token) {
							resolve(take(token));
						} else if (Date.now() > deadline || turnstileErrorAt >= started - 10000) {
							console.warn('PaywallProject Captcha: no Turnstile token; sending without one');
							resolve(body);
						} else {
							setTimeout(waitForToken, 100);
						}
					})();
				});
			}

			// Handle reCAPTCHA v2: the widget auto-clears its response after 2 minutes,
			// so reading from the input is correct — an empty value means the challenge
			// must be re-solved.
			if (provider === 'recaptcha_v2') {
				if (typeof grecaptcha === 'undefined') {
					console.warn('PaywallProject Captcha: reCAPTCHA v2 not loaded');
					return Promise.resolve(body);
				}
				var recaptchaInput = form.querySelector('[name="g-recaptcha-response"]');
				if (recaptchaInput && recaptchaInput.value) {
					body['g-recaptcha-response'] = recaptchaInput.value;
				}
				return Promise.resolve(body);
			}

			return Promise.resolve(body);
		}
	};
})();
