(function () {
	'use strict';

	window.ppaccessCore = window.ppaccessCore || {};

	window.ppaccessCore.captcha = {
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
