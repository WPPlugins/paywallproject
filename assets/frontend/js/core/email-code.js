(function () {
	'use strict';

	// Email-code way past a failed CAPTCHA, shared by the paywall/checkout
	// forms (paywall.js) and the gift checkout (gifts.js).
	//
	// When a protected form fails the CAPTCHA (a low score, Google's script
	// blocked), the server says so with data.fallback = 'email_code'. Instead
	// of a dead end, the reader is emailed a 6-digit code, and the form is
	// sent again with the confirmed code's token, which the server takes in
	// place of the CAPTCHA for that email.

	var __ = window.wp.i18n.__;
	var sprintf = window.wp.i18n.sprintf;

	window.ppaccessCore = window.ppaccessCore || {};

	function escHtml(str) {
		return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
	}

	function postJSON(cfg, path, payload, opts) {
		return window.ppaccessCore.api.postJSON(cfg, path, payload, opts);
	}

	function wants(res) {
		return !!(res && !res.ok && res.body && res.body.data && res.body.data.fallback === 'email_code');
	}

	function key(email) {
		return String(email || '').trim().toLowerCase();
	}

	function removePanel(form) {
		var panel = form.querySelector('[data-ppaccess-email-code]');
		if (panel && panel.parentNode) { panel.parentNode.removeChild(panel); }
	}

	// Email the reader a code and show a box for it above the form's button.
	// While the box is open, submitting the form (the button, or Enter in the
	// box) confirms the code. Resolves with the confirmed code's token;
	// rejects with the reason when no code can be sent (a throwaway address,
	// too many codes).
	// ui: { ready(): button usable, busy(): button working, say(message, isError) }
	function ask(cfg, form, email, ui) {
		return postJSON(cfg, '/public/captcha-code', email ? { email: email } : {}, { skipToken: true }).then(function (res) {
			if (!res.ok || !res.body || !res.body.sent) {
				throw new Error((res.body && res.body.message) || __('We couldn’t send you a code. Please try again.', 'paywallproject'));
			}
			var to = res.body.email || email;
			removePanel(form);
			var panel = document.createElement('div');
			panel.className = 'ppaccess-email-code';
			panel.setAttribute('data-ppaccess-email-code', '');
			/* translators: %s: email address */
			var sentTo = __('We couldn’t confirm this automatically, so we’ve emailed a 6-digit code to %s.', 'paywallproject');
			panel.innerHTML =
				'<p class="ppaccess-email-code-title"><strong>' + escHtml(__('One more quick step', 'paywallproject')) + '</strong></p>' +
				'<p class="ppaccess-email-code-text">' + sprintf(escHtml(sentTo), '<strong>' + escHtml(to) + '</strong>') + '</p>' +
				'<label for="ppaccess-email-code-input">' + escHtml(__('Enter your code', 'paywallproject')) + '</label>' +
				'<input id="ppaccess-email-code-input" type="text" name="ppaccess_email_code" inputmode="numeric" maxlength="6" placeholder="123456" autocomplete="one-time-code">' +
				'<p class="ppaccess-email-code-status" role="status" aria-live="polite"></p>' +
				'<button type="button" class="ppaccess-link-button" data-ppaccess-email-code-resend>' + escHtml(__('Resend code', 'paywallproject')) + '</button>';
			var button = form.querySelector('[type="submit"]');
			if (button && button.parentNode) { button.parentNode.insertBefore(panel, button); } else { form.appendChild(panel); }
			var input = panel.querySelector('input');
			var status = panel.querySelector('.ppaccess-email-code-status');
			var say = function (message, isError) {
				status.classList.toggle('error', !!isError);
				status.textContent = message;
			};
			ui.say('', false);
			ui.ready();
			input.focus();

			panel.querySelector('[data-ppaccess-email-code-resend]').addEventListener('click', function () {
				say('', false);
				postJSON(cfg, '/public/captcha-code', { email: to }, { skipToken: true }).then(function (again) {
					say(again.ok ? __('We’ve sent a new code.', 'paywallproject') : ((again.body && again.body.message) || __('We couldn’t send you a code. Please try again.', 'paywallproject')), !again.ok);
				}, function () { say(__('Network error. Please try again.', 'paywallproject'), true); });
			});

			return new Promise(function (resolve) {
				// Capture phase on the document runs before the form's own
				// submit handlers, which would otherwise start over.
				var onSubmit = function (event) {
					if (event.target !== form) { return; }
					event.preventDefault();
					event.stopImmediatePropagation();
					var code = String(input.value || '').replace(/\D/g, '');
					if (code.length !== 6) {
						say(__('Please enter the 6-digit code.', 'paywallproject'), true);
						input.focus();
						return;
					}
					say('', false);
					ui.busy();
					postJSON(cfg, '/public/free-registration/verify-otp', { email: to, code: code }, { skipToken: true }).then(function (res) {
						if (!res.ok || !res.body || !res.body.otp_token) {
							ui.ready();
							say((res.body && res.body.message) || __('Incorrect code.', 'paywallproject'), true);
							input.focus();
							return;
						}
						document.removeEventListener('submit', onSubmit, true);
						// Kept for this form, so a retry (a declined card) is not asked again.
						form.ppaccessEmailCode = { email: key(email), token: res.body.otp_token };
						say(__('Email confirmed.', 'paywallproject'), false);
						resolve(res.body.otp_token);
					}, function () {
						ui.ready();
						say(__('Network error. Please try again.', 'paywallproject'), true);
					});
				};
				document.addEventListener('submit', onSubmit, true);
			});
		});
	}

	// Post a CAPTCHA-protected form. When the server turns it away with the
	// email-code offer, run that, then send the same body again with the
	// confirmed code's token. Resolves with the final response either way.
	// emailField: the body key holding the reader's email (default 'email').
	function post(cfg, form, path, body, ui, emailField) {
		var email = body[emailField || 'email'] || '';
		var held = form.ppaccessEmailCode;
		if (held && held.email === key(email)) { body.otp_token = held.token; }
		// A refused request did not use the stepped checkout's account token,
		// but sending it cleared it here; the second try needs it again.
		var checkoutToken = cfg.checkoutToken;
		return postJSON(cfg, path, body).then(function (res) {
			if (!wants(res)) { return res; }
			return ask(cfg, form, email, ui).then(function (token) {
				body.otp_token = token;
				if (checkoutToken) { cfg.checkoutToken = checkoutToken; }
				// The button is still working from confirming the code.
				return postJSON(cfg, path, body).then(function (again) {
					if (!again.ok) { removePanel(form); }
					return again;
				});
			}, function (err) {
				return { ok: false, status: 0, body: { message: err.message } };
			});
		});
	}

	window.ppaccessCore.emailCode = {
		ask: ask,
		post: post,
		removePanel: removePanel
	};
})();
