(function () {
	'use strict';

	var __ = window.wp.i18n.__;

	window.ppaccessCore = window.ppaccessCore || {};

	window.ppaccessCore.api = {
		postJSON: function (cfg, path, payload, opts) {
			var rest = String((cfg && cfg.rest) || '').replace(/\/$/, '');
			// When a checkout or account token is present, omit X-WP-Nonce entirely.
			// WP core's rest_cookie_check_errors hook rejects requests where
			// X-WP-Nonce is present but fails verification — it fires before our
			// permission_callback, so we must not send a stale nonce alongside
			// the token or WP will 403 before we can validate the token ourselves.
			var skipToken = (opts && opts.skipToken) || false; // set true for public endpoints that must not consume the checkout token
			var preserveToken = (opts && opts.preserveToken) || false; // send token but keep it in cfg for a subsequent call
			var checkoutToken = !skipToken && cfg && cfg.checkoutToken;
			if (checkoutToken && !preserveToken) { delete cfg.checkoutToken; } // consume: send once only
			var accountToken = (opts && opts.accountToken) || null; // per-request only
			var headers = { 'Content-Type': 'application/json' };
			if (checkoutToken) {
				headers['X-PPAccess-Checkout-Token'] = checkoutToken;
			} else if (accountToken) {
				headers['X-PPAccess-Account-Token'] = accountToken;
			} else {
				headers['X-WP-Nonce'] = (cfg && cfg.nonce) || '';
			}
			return fetch(rest + path, {
				method: 'POST',
				headers: headers,
				credentials: 'same-origin',
				keepalive: !!(opts && opts.keepalive), // lets a request sent as the page closes finish
				body: JSON.stringify(payload || {})
			}).then(function (response) {
				return response.json().catch(function () { return {}; }).then(function (body) {
					return { ok: response.ok, body: body };
				});
			});
		},

		postJSONOrThrow: function (cfg, path, payload) {
			return this.postJSON(cfg, path, payload).then(function (result) {
				if (result.ok) {
					return result.body;
				}
				var message = result.body && result.body.message ? result.body.message : __('Request failed.', 'paywallproject');
				var error = new Error(message);
				error.data = result.body || {};
				throw error;
			});
		}
	};
})();
