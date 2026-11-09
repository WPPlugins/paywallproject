(function () {
	'use strict';

	window.ppaccessCore = window.ppaccessCore || {};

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
							? window.turnstile.render(el, { sitekey: key })
							: window.grecaptcha.render(el, { sitekey: key });
						if (id !== undefined && id !== null) { el.setAttribute('data-widget-id', String(id)); }
					} catch (e) {
						console.warn('PaywallProject Captcha: could not render the widget', e);
					}
				}
			});
		},

		// Whether a form's v2 widget has an answer. Always true for other
		// providers, whose token is fetched at submit time.
		hasAnswer: function (cfg, form) {
			if (!cfg || cfg.captcha_provider !== 'recaptcha_v2' || !cfg.captcha_site_key || !form) { return true; }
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
					function executeWhenReady() {
						// Wait for the onload callback to fire (ppaccessRecaptchaLoaded flag)
						if (typeof window.ppaccessRecaptchaLoaded === 'undefined' || !window.ppaccessRecaptchaLoaded) {
							console.log('PaywallProject Captcha: Waiting for reCAPTCHA v3 to be ready...');
							setTimeout(executeWhenReady, 100);
							return;
						}
						// Now use grecaptcha.ready() which ensures internal initialization is complete
						grecaptcha.ready(function () {
							grecaptcha.execute(siteKey, { action: action || 'ppaccess_signup' }).then(function (token) {
								body.captcha_token = token;
								var input = form.querySelector('[name="captcha_token"]');
								if (input) { input.value = token; }
								console.log('PaywallProject Captcha: Token generated successfully (length: ' + token.length + ')');
								resolve(body);
							}).catch(function (err) {
								console.error('PaywallProject Captcha: reCAPTCHA execute failed', err);
								resolve(body);
							});
						});
					}
					executeWhenReady();
				});
			}

			// Handle Turnstile: tokens are single-use. Reset the widget to get a
			// fresh token rather than reusing one from a prior submission.
			if (provider === 'turnstile') {
				if (typeof turnstile === 'undefined') {
					console.warn('PaywallProject Captcha: Turnstile not loaded');
					return Promise.resolve(body);
				}
				return new Promise(function (resolve) {
					var widgetEl = form.querySelector('.cf-turnstile');
					var widgetId = widgetEl ? widgetEl.getAttribute('data-widget-id') : null;
					function waitForToken() {
						var turnstileInput = form.querySelector('[name="cf-turnstile-response"]');
						if (turnstileInput && turnstileInput.value) {
							body['cf-turnstile-response'] = turnstileInput.value;
							resolve(body);
						} else {
							setTimeout(waitForToken, 100);
						}
					}
					try {
						if (widgetId) {
							turnstile.reset(widgetId);
						} else if (widgetEl) {
							turnstile.reset(widgetEl);
						}
					} catch (e) {
						console.warn('PaywallProject Captcha: Turnstile reset failed', e);
					}
					waitForToken();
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
