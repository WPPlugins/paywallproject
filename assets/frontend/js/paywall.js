(function () {
	'use strict';
	var cfg = window.ppaccessFrontend || {};
	// Strings go through wp.i18n (a script dependency). The plugin's JSON
	// translations are attached with wp_set_script_translations().
	var __ = window.wp.i18n.__;
	var sprintf = window.wp.i18n.sprintf;
	
	// Debug: Log config on load
	console.log('PaywallProject: Config loaded', {
		has_rest: !!cfg.rest,
		has_captcha_provider: !!cfg.captcha_provider,
		captcha_provider: cfg.captcha_provider,
		has_captcha_site_key: !!cfg.captcha_site_key
	});
	
	if (!cfg.rest) { return; }
	var core = window.ppaccessCore || {};

	// Refresh the nonce on page load so cached pages don't use a stale one.
	// The /public/nonce endpoint is uncached and always returns a fresh value.
	// We fire this immediately and queue any REST calls behind the promise.
	// Account token: stored locally so it never bleeds into non-account requests.
	// Seeded from the server-baked cfg.account_token (set in wp_localize_script
	// for logged-in users) and refreshed by each /public/nonce response.
	var accountToken = cfg.account_token || null;

	var nonceReady = Promise.race([
		fetch(
			(cfg.rest || '').replace(/\/$/, '') + '/public/nonce',
			{ method: 'GET', credentials: 'same-origin' }
		).then(function (r) {
			return r.ok ? r.json() : null;
		}).then(function (data) {
			if (data && data.nonce) { cfg.nonce = data.nonce; }
			if (data && data.account_token) { accountToken = data.account_token; }
		}).catch(function () { /* keep the page-load nonce as fallback */ }),
		// A refresh that never answers must not hold every checkout request:
		// after a few seconds go on with the page-load nonce.
		new Promise(function (resolve) { setTimeout(resolve, 6000); })
	]);

	function postJSON(path, body, opts) {
		// Wait for the nonce refresh before sending any authenticated request.
		return nonceReady.then(function () {
			return core.api.postJSON(cfg, path, body, opts);
		});
	}

	// The confirm step's "Your other subscriptions": what a plan change does
	// to each add-on the reader has. Empty when they have none.
	function otherSubscriptionsHtml(b) {
		var items = (b && b.other_subscriptions) || [];
		if (!items.length) { return ''; }
		var rows = items.map(function (it) {
			var line = '<strong>' + escHtml(it.name) + '</strong>, ' + escHtml(it.price) + ': ';
			if (it.effect === 'ends_now') {
				/* translators: %s: amount credited */
				line += escHtml(sprintf(__('ends now, as your new plan includes it. About %s of unused time is credited to your account and comes off your next payment.', 'paywallproject'), it.credit));
			} else if (it.effect === 'ends_at') {
				/* translators: %s: date */
				line += escHtml(sprintf(__('your new plan includes it, so it won’t renew after %s.', 'paywallproject'), it.date));
			} else if (it.effect === 'ending') {
				/* translators: %s: date */
				line += escHtml(sprintf(__('already set to end on %s.', 'paywallproject'), it.date));
			} else {
				line += escHtml(__('continues as it is.', 'paywallproject'));
			}
			return '<li style="margin:4px 0">' + line + '</li>';
		}).join('');
		return '<p style="margin:12px 0 4px"><strong>' + escHtml(__('Your other subscriptions', 'paywallproject')) + '</strong></p>'
			+ '<ul class="ppaccess-other-subscriptions" style="margin:0;padding-left:18px">' + rows + '</ul>';
	}

	function postJSONWithAccountToken(path, body) {
		// Like postJSON but sends X-PPAccess-Account-Token instead of X-WP-Nonce.
		// Used only for My Account actions so WP core's rest_cookie_check_errors
		// (which fires on any X-WP-Nonce header that fails verification) cannot
		// block the request before our permission_callback runs.
		return nonceReady.then(function () {
			return core.api.postJSON(cfg, path, body, { accountToken: accountToken });
		});
	}

	function addLoginToken(url, token) {
		if (!token || !url) { return url; }
		var sep = url.indexOf('?') >= 0 ? '&' : '?';
		return url + sep + 'ppaccess_login=' + encodeURIComponent(token);
	}

	function setResult(form, success, message) {
		var box = form.querySelector('.ppaccess-form-result');
		if (!box) { return; }
		box.classList.remove('success', 'error');
		box.classList.add(success ? 'success' : 'error');
		box.textContent = message;
	}

	function addCaptcha(form, body, action) {
		// Ensure hidden input exists for reCAPTCHA v3
		if (cfg && cfg.captcha_provider === 'recaptcha_v3' && cfg.captcha_site_key) {
			var input = form.querySelector('input[name="captcha_token"]');
			if (!input) {
				input = document.createElement('input');
				input.type = 'hidden';
				input.name = 'captcha_token';
				form.appendChild(input);
			}
		}
		
		return core.captcha.add(cfg, form, body, action).then(function (result) {
			// Debug: log captcha result
			if (cfg && cfg.captcha_provider !== 'none') {
				console.log('PaywallProject Captcha: Result for action "' + action + '":', {
					has_token: !!(result && (result.captcha_token || result['g-recaptcha-response'] || result['cf-turnstile-response'])),
					provider: cfg.captcha_provider
				});
			}
			return result;
		});
	}

	function formatMoney(cents, currency) {
		return core.money.format(cfg.currency_format || {}, cents, currency);
	}

	function discountedAmountCents(coupon, amountCents, currency) {
		return core.coupon.discountedAmountCents(coupon, amountCents, currency);
	}

	function amountTargets(form) {
		var roots = [form];
		var section = form.closest ? form.closest('.ppaccess-subscribe') : null;
		var standalone = form.closest ? form.closest('.ppaccess-standalone-page') : null;
		if (section) { roots.push(section); }
		if (standalone) { roots.push(standalone); }

		var targets = [];
		roots.forEach(function (root) {
			if (!root || !root.querySelectorAll) { return; }
			root.querySelectorAll('[data-ppaccess-amount-due]').forEach(function (target) {
				if (targets.indexOf(target) === -1) {
					targets.push(target);
				}
			});
		});
		return targets;
	}

	function setAmountDue(form, amountCents) {
		// If a plan-change preview owns the display (e.g. "no charge today"),
		// don't let coupon validation or resets overwrite it.
		if (form.getAttribute('data-ppaccess-amount-locked')) { return; }
		var currency = form.getAttribute('data-currency') || cfg.currency || 'usd';
		// If this subscriber has Stripe credit on account, apply it automatically
		// to every price update so the displayed amount is always the net charge.
		var creditCents = parseInt(form.getAttribute('data-ppaccess-credit-cents') || '0', 10);
		if (creditCents > 0) {
			amountCents = Math.max(0, amountCents - creditCents);
		}
		amountTargets(form).forEach(function (target) {
			target.textContent = formatMoney(amountCents, currency);
		});
		// The plan's charge today, for the add-ons total (extras.js).
		form.setAttribute('data-ppaccess-amount-cents', String(amountCents));
		if (window.ppaccessExtrasTotals) { window.ppaccessExtrasTotals(form); }

		if (form.getAttribute('data-mode') === 'inline' && form.getAttribute('data-recurring') !== '1') {
			var button = form.querySelector('.ppaccess-subscribe-button');
			if (button) {
				/* translators: %s: amount to pay, such as $5.00 */
				button.textContent = sprintf(__('Pay %s', 'paywallproject'), formatMoney(amountCents, currency));
			}
		}
	}

	function couponStatus(input) {
		var parent = input.parentNode;
		if (!parent) { return null; }
		var status = parent.querySelector('[data-ppaccess-coupon-status]');
		if (status) { return status; }
		status = document.createElement('p');
		status.className = 'ppaccess-coupon-status';
		status.setAttribute('data-ppaccess-coupon-status', '');
		status.setAttribute('role', 'status');
		status.setAttribute('aria-live', 'polite');
		input.insertAdjacentElement('afterend', status);
		return status;
	}

	function setCouponStatus(input, message, state) {
		var status = couponStatus(input);
		if (!status) { return; }
		status.classList.toggle('is-error', state === 'error');
		status.classList.toggle('is-pending', state === 'pending');
		status.textContent = message || '';

		// Also show a compact applied badge next to the first amount-due element
		// (the "Due today" price in the order summary above the form).
		var form = input.closest('form');
		if (!form) { return; }
		var root = (form.closest && (form.closest('.ppaccess-standalone-page') || form.closest('.ppaccess-subscribe'))) || form;
		var priceEl = root.querySelector('[data-ppaccess-amount-due]');
		if (!priceEl) { return; }
		var badge = priceEl.parentNode.querySelector('.ppaccess-coupon-badge');
		if (state === 'success' && message) {
			if (!badge) {
				badge = document.createElement('span');
				badge.className = 'ppaccess-coupon-badge';
				badge.style.cssText = 'display:inline-block;margin-left:8px;font-size:12px;font-weight:600;color:#15803d;background:#dcfce7;border-radius:4px;padding:2px 7px;vertical-align:middle';
				priceEl.insertAdjacentElement('afterend', badge);
			}
			badge.textContent = message;
		} else if (badge) {
			badge.remove();
		}
	}

	function normalizeCouponCode(code) {
		return core.coupon.normalizeCode(code);
	}

	function initCouponPricing(form) {
		var input = form.querySelector('input[name="coupon"]');
		if (!input) { return; }

		var levelId = parseInt(form.getAttribute('data-level-id') || '0', 10);
		var currency = form.getAttribute('data-currency') || cfg.currency || 'usd';
		if (!levelId) { return; }

		// Read dynamically so that the surcharge notice can update data-amount
		// before coupons are applied on top.
		function baseAmount() {
			return parseInt(form.getAttribute('data-amount') || '0', 10);
		}

		var timer = null;
		var requestId = 0;
		var lastCheckedCode = null;

		function resetCoupon() {
			requestId++;
			lastCheckedCode = null;
			// If a plan-change preview has locked the amount (e.g. "no charge today"),
			// don't reset back to the base price — the preview owns the display.
			if (!form.getAttribute('data-ppaccess-amount-locked')) {
				setAmountDue(form, baseAmount());
			}
			setCouponStatus(input, '', '');
			// Re-run the plan-change preview so it reflects the removed coupon.
			if (typeof form._ppRunPreview === 'function') { form._ppRunPreview(); }
		}

		function validateCoupon() {
			var code = (input.value || '').trim();
			var normalizedCode = normalizeCouponCode(code);
			if (!normalizedCode) {
				resetCoupon();
				return;
			}
			if (normalizedCode === lastCheckedCode) {
				return;
			}

			var thisRequest = ++requestId;
			setCouponStatus(input, __('Checking coupon...', 'paywallproject'), 'pending');
			postJSON('/public/check-coupon', {
				code: code,
				level_id: levelId
			}, { skipToken: true }).then(function (res) {
				if (thisRequest !== requestId) { return; }
				if (!res.ok || !res.body || !res.body.valid) {
					lastCheckedCode = normalizedCode;
					setAmountDue(form, baseAmount());
					setCouponStatus(input, (res.body && res.body.message) || __('That coupon is not valid.', 'paywallproject'), 'error');
					return;
				}

				var amount = discountedAmountCents(res.body, baseAmount(), currency);
				var saved = Math.max(0, baseAmount() - amount);
				var appliedCode = res.body.code || code.toUpperCase();
				input.value = appliedCode;
				lastCheckedCode = normalizeCouponCode(appliedCode);
				setAmountDue(form, amount);
				/* translators: 1: coupon code, 2: amount saved */
				setCouponStatus(input, sprintf(__('Coupon %1$s applied. You saved %2$s.', 'paywallproject'), appliedCode, formatMoney(saved, currency)), 'success');
				// Re-run the plan-change preview so it accounts for the newly applied coupon.
				if (typeof form._ppRunPreview === 'function') { form._ppRunPreview(); }
			}).catch(function () {
				if (thisRequest !== requestId) { return; }
				setAmountDue(form, baseAmount());
				setCouponStatus(input, __('Could not check that coupon.', 'paywallproject'), 'error');
			});
		}

		input.addEventListener('input', function () {
			window.clearTimeout(timer);
			if (!(input.value || '').trim()) {
				resetCoupon();
				return;
			}
			if (normalizeCouponCode(input.value) !== lastCheckedCode) {
				requestId++;
			}
			timer = window.setTimeout(validateCoupon, 450);
		});
		input.addEventListener('blur', function () {
			window.clearTimeout(timer);
			validateCoupon();
		});

		// Auto-apply if the input was pre-filled from a URL parameter.
		if ((input.value || '').trim()) {
			validateCoupon();
		}

		// Return a handle so other initializers (e.g. surcharge) can reset or
		// re-validate the coupon total after changing data-amount.
		return {
			resetCoupon: resetCoupon,
			revalidate: function () {
				lastCheckedCode = null; // force re-check against new base amount
				validateCoupon();
			}
		};
	}

	// Donation / pay-what-you-want levels: keep the form's data-amount and the
	// displayed total in sync with the amount the buyer types, clamped to the
	// level's configured range. The server re-clamps authoritatively.
	function initCustomAmount(form, couponHandle) {
		var input = form.querySelector('input[name="custom_amount"]');
		if (!input) { return; }

		function clampCents() {
			var value = parseFloat(input.value);
			if (isNaN(value) || value < 0) { value = 0; }
			var cents = Math.round(value * 100);
			var minAttr = parseFloat(input.getAttribute('min'));
			var maxAttr = parseFloat(input.getAttribute('max'));
			if (!isNaN(minAttr) && minAttr > 0 && cents < Math.round(minAttr * 100)) {
				cents = Math.round(minAttr * 100);
			}
			if (!isNaN(maxAttr) && maxAttr > 0 && cents > Math.round(maxAttr * 100)) {
				cents = Math.round(maxAttr * 100);
			}
			return cents;
		}

		function apply(revalidateCoupon) {
			var cents = clampCents();
			form.setAttribute('data-amount', String(cents));
			// revalidate() re-applies any coupon against the new base and also
			// refreshes the displayed amount-due; without a coupon handle just
			// update the total directly.
			if (revalidateCoupon && couponHandle && typeof couponHandle.revalidate === 'function') {
				couponHandle.revalidate();
			} else {
				setAmountDue(form, cents);
			}
		}

		// Live total while typing (cheap); re-check the coupon on commit (network).
		input.addEventListener('input', function () { apply(false); });
		input.addEventListener('change', function () {
			// Snap the visible field to the clamped value so it's clear the minimum
			// (or maximum) was applied — e.g. typing 9 under a $10 minimum shows 10.
			var cents = clampCents();
			var snapped = cents / 100;
			var formatted = (cents % 100 === 0) ? String(snapped) : snapped.toFixed(2);
			if (input.value !== '' && input.value !== formatted) {
				input.value = formatted;
			}
			apply(true);
		});
		apply(false);
	}

	function bindForm(selector, path, transformBody, loadingText, minLoadingMs) {
		document.addEventListener('submit', function (event) {
			var form = event.target;
			if (!form || !form.matches || !form.matches(selector)) { return; }
			event.preventDefault();
			var submitBtn = form.querySelector('[type="submit"]');
			var data = new FormData(form);
			var body = {};
			data.forEach(function (value, key) { body[key] = value; });
			if (typeof transformBody === 'function') { body = transformBody(body); }
			if (!core.captcha.hasAnswer(cfg, form)) { setResult(form, false, tickBoxMessage()); return; }
			setBtnLoading(submitBtn, true, loadingText);
			// Hold the loading state for a minimum time so a fast response still reads
			// as deliberate; the result (and any notice below) is delayed to match.
			var started = Date.now();
			function settle(done) {
				var wait = Math.max(0, (minLoadingMs || 0) - (Date.now() - started));
				if (wait > 0) { setTimeout(done, wait); } else { done(); }
			}
			addCaptcha(form, body, 'ppaccess_' + path.replace(/[^a-z0-9]+/gi, '_')).then(function (bodyWithCaptcha) {
				// A failed CAPTCHA (register) offers an emailed code instead of a dead end.
				return postProtected(form, path, bodyWithCaptcha, {
					ready: function () { setBtnLoading(submitBtn, false); },
					busy: function () { setBtnLoading(submitBtn, true, loadingText); },
					say: function (message, isError) {
						var result = form.querySelector('.ppaccess-form-result');
						if (!message && result) { result.classList.remove('success', 'error'); result.textContent = ''; return; }
						setResult(form, !isError, message);
					}
				});
			}).then(function (res) {
				settle(function () {
					if (!res.ok) {
						setBtnLoading(submitBtn, false);
						setResult(form, false, (res.body && res.body.message) || __('Request failed.', 'paywallproject'));
						return;
					}
					setResult(form, true, (res.body && res.body.message) || __('Success.', 'paywallproject'));
					// On redirect, keep the spinner spinning through navigation; otherwise restore.
					if (res.body && res.body.redirect) { window.location = res.body.redirect; return; }
					setBtnLoading(submitBtn, false);
				});
			}).catch(function () {
				settle(function () {
					setBtnLoading(submitBtn, false);
					setResult(form, false, __('Network error.', 'paywallproject'));
				});
			});
		});
	}

	bindForm('#ppaccess-register-form', '/public/register');
	bindForm('#ppaccess-login-form', '/public/login', null, __('Signing in…', 'paywallproject'));
	bindForm('#ppaccess-lostpassword-form', '/public/lost-password', null, __('Sending…', 'paywallproject'), 1200);
	bindForm('#ppaccess-resetpass-form', '/public/reset-password', null, __('Saving…', 'paywallproject'));

	// Markup for the "account already exists — sign in" step shown in the free
	// registration slide-up. Shared by both entry points (the check-email answer
	// and the post-OTP user_exists fallback) so they stay in sync. Includes a
	// passwordless "email me a sign-in link" fallback for people who don't
	// remember their password — the link works in any browser/device (it's a
	// self-contained, server-validated token, not tied to this session).
	function existingAccountLoginHtml(email) {
		return '<p style="margin:0 0 12px;font-size:14px">' + escHtml(__('An account with that email already exists. Sign in to continue:', 'paywallproject')) + '</p>' +
			'<form class="ppaccess-form ppaccess-login-inline" style="margin:0">' +
				'<input type="hidden" name="email" value="' + escHtml(email) + '">' +
				'<div class="ppaccess-form-row"><label>' + escHtml(__('Password', 'paywallproject')) + '</label>' +
					'<input type="password" name="password" required autocomplete="current-password">' +
				'</div>' +
				'<button type="submit" class="ppaccess-button" style="width:100%">' + escHtml(__('Sign in', 'paywallproject')) + '</button>' +
				'<div class="ppaccess-form-result" role="status" aria-live="polite"></div>' +
			'</form>' +
			'<p class="ppaccess-inline-forgot-wrap" style="margin:10px 0 0;font-size:13px;text-align:center">' +
				'<a href="#" class="ppaccess-inline-forgot" data-email="' + escHtml(email) + '">' + escHtml(__('Forgot your password? Email me a sign-in link', 'paywallproject')) + '</a>' +
			'</p>' +
			'<p style="margin:6px 0 0;font-size:13px;text-align:center">' +
				'<a href="#" class="ppaccess-inline-change-email">' + escHtml(__('Use a different email', 'paywallproject')) + '</a>' +
			'</p>';
	}

	// Show a step of the free-registration form (code entry or sign-in) in
	// place of the email form. The email form is only hidden, not removed, so
	// "Use a different email" can bring it back with its CAPTCHA widget intact.
	// Pass the step being replaced, if any, to swap one step for the next.
	function showGateStep(emailForm, html, previousStep) {
		if (!emailForm.hasAttribute('data-ppaccess-css')) {
			emailForm.setAttribute('data-ppaccess-css', emailForm.style.cssText);
		}
		var step = document.createElement('div');
		step.className = emailForm.className;
		step.style.cssText = emailForm.getAttribute('data-ppaccess-css');
		step.setAttribute('data-ppaccess-gate-step', '1');
		step.ppaccessEmailForm = emailForm;
		step.innerHTML = html;
		emailForm.parentNode.insertBefore(step, (previousStep || emailForm).nextSibling);
		emailForm.style.display = 'none';
		if (previousStep && previousStep.parentNode) { previousStep.parentNode.removeChild(previousStep); }
		return step;
	}

	// Shown when the reader presses the button before ticking the CAPTCHA box.
	function tickBoxMessage() {
		return __('Please tick the security check box first.', 'paywallproject');
	}

	// ── Email-code way past a failed CAPTCHA ─────────────────────────────
	// Lives in core/email-code.js, shared with the gift checkout.
	function postProtected(form, path, body, ui) {
		return core.emailCode.post(cfg, form, path, body, ui);
	}

	// Ask whether an email already has an account. Resolves 'exists' or 'new',
	// or 'unknown' when the check could not answer (rate limit, network): the
	// caller then sends a code, as it did before this check existed, so a
	// failed check never blocks the reader. A failed CAPTCHA is still answered.
	function checkFreeGateEmail(form, email) {
		// The CAPTCHA step has its own time limits (core/captcha.js) and then
		// sends without a token, which the server still answers. So only the
		// request itself is timed here: a slow CAPTCHA must not make an
		// existing reader look new and get emailed a code.
		return addCaptcha(form, { email: email }, 'ppaccess_free_registration_check').then(function (body) {
			// skipToken: a public lookup must not consume a pending checkout token.
			var sent = postJSON('/public/free-registration/check-email', body, { skipToken: true });
			// The check spent the v2 answer; "Use a different email" needs a new one.
			sent.then(function () { core.captcha.reset(cfg, form); }, function () { core.captcha.reset(cfg, form); });
			var lookup = sent.then(function (res) {
				if (!res.ok || !res.body || typeof res.body.exists !== 'boolean') { return 'unknown'; }
				return res.body.exists ? 'exists' : 'new';
			}, function () { return 'unknown'; });
			var slow = new Promise(function (resolve) { setTimeout(function () { resolve('unknown'); }, 10000); });
			return Promise.race([lookup, slow]);
		}, function () { return 'unknown'; });
	}

	// A paywall the resolver fetched arrives after the CAPTCHA script has
	// rendered the page's widgets, so render the ones it brought.
	document.addEventListener('ppaccess:paywall_shown', function () {
		core.captcha.render(cfg, document);
	});

	// "Use a different email": drop the current step and show the email form again.
	document.addEventListener('click', function (event) {
		var link = event.target && event.target.closest ? event.target.closest('.ppaccess-inline-change-email') : null;
		if (!link) { return; }
		event.preventDefault();
		var step = link.closest('[data-ppaccess-gate-step]');
		var emailForm = step && step.ppaccessEmailForm;
		if (!emailForm || !emailForm.isConnected) { window.location.reload(); return; }
		step.parentNode.removeChild(step);
		emailForm.style.cssText = emailForm.getAttribute('data-ppaccess-css') || '';
		emailForm.removeAttribute('data-ppaccess-css');
		setResult(emailForm, true, '');
		var emailField = emailForm.querySelector('[name=email]');
		if (emailField) { emailField.focus(); emailField.select(); }
	});

	// Passwordless "email me a sign-in link" fallback in the existing-account step.
	document.addEventListener('click', function (event) {
		var link = event.target && event.target.closest ? event.target.closest('.ppaccess-inline-forgot') : null;
		if (!link) { return; }
		event.preventDefault();
		if (link.getAttribute('data-ppaccess-busy')) { return; }
		var email = link.getAttribute('data-email') || '';
		if (!email) { return; }
		link.setAttribute('data-ppaccess-busy', '1');
		var original = link.textContent;
		link.textContent = __('Sending…', 'paywallproject');
		function restoreLink() {
			link.removeAttribute('data-ppaccess-busy');
			link.textContent = __('Could not send the link. Try again', 'paywallproject');
			setTimeout(function () { link.textContent = original; }, 3000);
		}
		// Return the user to the article they were on after they click the link.
		// skipToken: a public endpoint — must not consume a pending checkout token.
		postJSON('/public/passwordless', { email: email, redirect: window.location.href }, { skipToken: true })
			.then(function (res) {
				if (!res.ok) { restoreLink(); return; }
				var wrap = link.closest('.ppaccess-inline-forgot-wrap') || link;
				wrap.textContent = __('Check your email for a link to sign in. The link expires in 30 minutes.', 'paywallproject');
			})
			.catch(restoreLink);
	});

	// Inline login form injected when a free-registration email already exists.
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || !form.matches || !form.matches('.ppaccess-login-inline')) { return; }
		event.preventDefault();
		var data = new FormData(form);
		var body = { email: data.get('email') || '', password: data.get('password') || '' };
		var submit = form.querySelector('button[type=submit]');
		if (submit) { submit.disabled = true; submit.textContent = __('Signing in…', 'paywallproject'); }
		addCaptcha(form, body, 'ppaccess_login').then(function (b) {
			return postJSON('/public/login', b);
		}).then(function (res) {
			if (!res.ok) {
				if (submit) { submit.disabled = false; submit.textContent = __('Sign in', 'paywallproject'); }
				setResult(form, false, (res.body && res.body.message) || __('Invalid email or password.', 'paywallproject'));
				return;
			}
			// Reload so the restriction resolver re-runs with the authenticated session.
			window.location.reload();
		}).catch(function () {
			if (submit) { submit.disabled = false; submit.textContent = __('Sign in', 'paywallproject'); }
			setResult(form, false, __('Network error.', 'paywallproject'));
		});
	});

	// Free registration.
	// Step 1: email submitted → check-email. An existing account goes straight
	//         to the sign-in step; a new (or unknown) email gets a code.
	// Step 2: code submitted → verify OTP → final registration submit.
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || !form.matches) { return; }

		// ── Step 1: initial email form ──────────────────────────────────────
		if (form.matches('.ppaccess-quick-register')) {
			event.preventDefault();
			var emailInput = form.querySelector('[name=email]');
			var email = emailInput ? emailInput.value.trim() : '';
			if (!email) { setResult(form, false, __('Please enter your email.', 'paywallproject')); return; }
			if (!core.captcha.hasAnswer(cfg, form)) { setResult(form, false, tickBoxMessage()); return; }

			var btn = form.querySelector('[type=submit]');
			if (btn && !btn.hasAttribute('data-ppaccess-label')) { btn.setAttribute('data-ppaccess-label', btn.textContent); }
			var resetBtn = function () {
				if (btn) { btn.disabled = false; btn.textContent = btn.getAttribute('data-ppaccess-label'); }
			};
			if (btn) { btn.disabled = true; btn.textContent = __('Checking…', 'paywallproject'); }
			setResult(form, true, '');

			checkFreeGateEmail(form, email).then(function (account) {
				if (account === 'exists') {
					// No code is sent: the reader signs in, or asks for a sign-in link.
					var signIn = showGateStep(form, existingAccountLoginHtml(email));
					resetBtn();
					var password = signIn.querySelector('[name=password]');
					if (password) { password.focus(); }
					return;
				}
				if (btn) { btn.textContent = __('Sending code…', 'paywallproject'); }
				// 'unknown' still sends a code; submit then answers user_exists for
				// an existing account, so the button must not promise a new one.
				var isNew = account === 'new';
				var verifyLabel = isNew ? __('Verify & create account', 'paywallproject') : __('Verify & continue', 'paywallproject');
				return postJSON('/public/free-registration/request-otp', { email: email }).then(function (res) {
					if (!res.ok) {
						resetBtn();
						setResult(form, false, (res.body && res.body.message) || __('Could not send code.', 'paywallproject'));
						return;
					}
					// Collect any extra hidden fields (level, source_post_id, etc.)
					var hiddenFields = '';
					var inputs = form.querySelectorAll('input[type=hidden]');
					for (var i = 0; i < inputs.length; i++) {
						// Not the CAPTCHA's fields: the code step has its own.
						if (!inputs[i].name || /^(captcha_token|cf-turnstile-response|g-recaptcha-response)$/.test(inputs[i].name)) { continue; }
						hiddenFields += '<input type="hidden" name="' + escHtml(inputs[i].name) + '" value="' + escHtml(inputs[i].value) + '">';
					}
					var codeStep = showGateStep(form,
						/* translators: %s: email address */
						'<p style="margin:0 0 12px;font-size:14px">' + sprintf(escHtml(__('We sent a 6-digit code to %s. Enter it below to verify your email.', 'paywallproject')), '<strong>' + escHtml(email) + '</strong>') + '</p>' +
						'<form class="ppaccess-form ppaccess-otp-verify" style="margin:0" autocomplete="off" data-ppaccess-new-account="' + (isNew ? '1' : '0') + '">' +
							'<input type="hidden" name="email" value="' + escHtml(email) + '">' +
							hiddenFields +
							'<div class="ppaccess-form-row">' +
								'<label for="ppaccess-otp-code">' + escHtml(__('Verification code', 'paywallproject')) + '</label>' +
								'<input id="ppaccess-otp-code" type="text" name="otp_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="123456" required autocomplete="one-time-code">' +
							'</div>' +
							// No CAPTCHA here: the confirmed code is the proof.
							'<button type="submit" class="ppaccess-button" style="width:100%">' + escHtml(verifyLabel) + '</button>' +
							'<div class="ppaccess-form-result" role="status" aria-live="polite"></div>' +
						'</form>' +
						'<p style="margin:10px 0 0;font-size:13px;text-align:center">' +
							'<a href="#" class="ppaccess-otp-resend" data-email="' + escHtml(email) + '">' + escHtml(__('Resend code', 'paywallproject')) + '</a>' +
						'</p>'
					);
					core.captcha.render(cfg, codeStep);
					resetBtn();
				});
			}).catch(function () {
				resetBtn();
				setResult(form, false, __('Network error. Please try again.', 'paywallproject'));
			});
			return;
		}

		// ── Step 2: OTP verify + final submit ───────────────────────────────
		if (form.matches('.ppaccess-otp-verify')) {
			event.preventDefault();
			var otpEmail = (form.querySelector('[name=email]') || {}).value || '';
			var otpCode  = (form.querySelector('[name=otp_code]') || {}).value || '';
			if (!otpCode || otpCode.replace(/\D/g, '').length !== 6) {
				setResult(form, false, __('Please enter the 6-digit code.', 'paywallproject'));
				return;
			}
			var otpBtn = form.querySelector('[type=submit]');
			var otpIsNew = form.getAttribute('data-ppaccess-new-account') === '1';
			var otpLabel = otpIsNew ? __('Verify & create account', 'paywallproject') : __('Verify & continue', 'paywallproject');
			if (otpBtn) { otpBtn.disabled = true; otpBtn.textContent = __('Verifying…', 'paywallproject'); }
			setResult(form, true, '');

			postJSON('/public/free-registration/verify-otp', { email: otpEmail, code: otpCode.replace(/\D/g, '') })
				.then(function (res) {
					if (!res.ok) {
						if (otpBtn) { otpBtn.disabled = false; otpBtn.textContent = otpLabel; }
						setResult(form, false, (res.body && res.body.message) || __('Incorrect code.', 'paywallproject'));
						return;
					}
					// Code verified — collect all fields and submit registration.
					if (otpBtn) { otpBtn.textContent = otpIsNew ? __('Creating account…', 'paywallproject') : __('Continuing…', 'paywallproject'); }
					var formData = new FormData(form);
					var body = {};
					formData.forEach(function (value, key) { body[key] = value; });
					body.otp_code = otpCode.replace(/\D/g, '');
					// Single-use proof from verify-otp that THIS browser verified the code.
					body.otp_token = (res.body && res.body.otp_token) || '';
					// The token is the proof the server takes in place of a CAPTCHA.
					return postJSON('/public/free-registration/submit', body).then(function (submitRes) {
						if (!submitRes.ok) {
							if (otpBtn) { otpBtn.disabled = false; otpBtn.textContent = otpLabel; }
							setResult(form, false, (submitRes.body && submitRes.body.message) || __('Registration failed.', 'paywallproject'));
							return;
						}
						if (submitRes.body && submitRes.body.user_exists) {
							// The email check could not answer earlier (or the account
							// appeared since): show the same sign-in step now.
							var otpStep = form.closest('[data-ppaccess-gate-step]');
							if (otpStep && otpStep.ppaccessEmailForm) {
								showGateStep(otpStep.ppaccessEmailForm, existingAccountLoginHtml(otpEmail), otpStep);
							} else {
								var wrapper2 = document.createElement('div');
								wrapper2.className = 'ppaccess-form ppaccess-quick-register';
								wrapper2.innerHTML = existingAccountLoginHtml(otpEmail);
								var otpParent = form.closest('.ppaccess-quick-register') || form.parentNode;
								otpParent.parentNode.replaceChild(wrapper2, otpParent);
							}
							return;
						}
						document.cookie = 'ppaccess_nag_loc=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/; SameSite=Lax';
						if (submitRes.body && submitRes.body.redirect) {
							window.location = submitRes.body.redirect;
						} else {
							window.location.reload();
						}
					});
				})
				.catch(function () {
					if (otpBtn) { otpBtn.disabled = false; otpBtn.textContent = otpLabel; }
					setResult(form, false, __('Network error. Please try again.', 'paywallproject'));
				});
			return;
		}
	});

	// Resend OTP code link.
	document.addEventListener('click', function (event) {
		var link = event.target;
		if (!link || !link.matches || !link.matches('.ppaccess-otp-resend')) { return; }
		event.preventDefault();
		var email = link.getAttribute('data-email') || '';
		if (!email) { return; }
		link.textContent = __('Sending…', 'paywallproject');
		postJSON('/public/free-registration/request-otp', { email: email })
			.then(function (res) {
				link.textContent = res.ok ? __('Code resent!', 'paywallproject') : __('Could not resend. Try again.', 'paywallproject');
				setTimeout(function () { link.textContent = __('Resend code', 'paywallproject'); }, 4000);
			})
			.catch(function () {
				link.textContent = __('Could not resend. Try again.', 'paywallproject');
				setTimeout(function () { link.textContent = __('Resend code', 'paywallproject'); }, 4000);
			});
	});

	function initShippingSurchargeNotice(form, couponHandle) {
		var surchargeAmountCents = parseInt(form.getAttribute('data-surcharge-amount') || '0', 10);
		if (!surchargeAmountCents) { return; }
		var localCodes = (form.getAttribute('data-surcharge-postal-codes') || '')
			.split(',').map(function (c) { return c.trim().toUpperCase().replace(/\s+/g, ''); }).filter(Boolean);
		var postalInput = form.querySelector('[name="shipping_postal_code"]');
		if (!postalInput) { return; }

		var originalAmountCents = parseInt(form.getAttribute('data-amount') || '0', 10);
		var currency = form.getAttribute('data-currency') || cfg.currency || 'usd';

		var notice = document.createElement('p');
		notice.className = 'ppaccess-surcharge-notice';
		notice.style.cssText = 'display:none;margin-top:6px;color:#92400e;background:#fef3c7;border:1px solid #fde68a;border-radius:4px;padding:6px 10px;font-size:13px';
		postalInput.parentNode.appendChild(notice);

		function update() {
			var code = postalInput.value.trim().toUpperCase().replace(/\s+/g, '');
			var applies = code && (localCodes.length === 0 || localCodes.indexOf(code) === -1);

			var newBase = applies ? originalAmountCents + surchargeAmountCents : originalAmountCents;
			form.setAttribute('data-amount', String(newBase));

			if (applies) {
				/* translators: %s: surcharge amount */
				notice.textContent = sprintf(__('A shipping surcharge of %s per billing period has been added for your area.', 'paywallproject'), formatMoney(surchargeAmountCents, currency));
				notice.style.display = 'block';
			} else {
				notice.style.display = 'none';
			}

			// Re-validate the coupon against the new base so a pre-filled coupon
			// isn't cleared when the postal code changes.
			if (couponHandle) { couponHandle.revalidate(); }
			else { setAmountDue(form, newBase); }
		}

		postalInput.addEventListener('input', update);
		postalInput.addEventListener('change', update);
	}

	// A level open only to some postal codes (or to all but some) asks for the
	// postal code first, in a one-field step in front of the form, so a reader
	// it refuses finds out before filling anything in and is pointed at the
	// plan they can take. The form keeps a live check too, in case the code is
	// changed there. The server makes the real decision on submit.
	function initPostalEligibility(form) {
		var mode = form.getAttribute('data-postal-mode');
		if (mode !== 'only' && mode !== 'except') { return; }
		var normalize = function (c) { return String(c || '').trim().toUpperCase().replace(/\s+/g, ''); };
		var codes = (form.getAttribute('data-postal-codes') || '').split(',').map(normalize).filter(Boolean);
		if (!codes.length) { return; }
		var postalInput = form.querySelector('[name="shipping_postal_code"]');
		if (!postalInput) { return; }
		var message = form.getAttribute('data-postal-message') || '';
		var altUrl = form.getAttribute('data-postal-alt-url');
		var altLabel = form.getAttribute('data-postal-alt-label') || altUrl;

		function listed(code) {
			if (codes.indexOf(code) !== -1) { return true; }
			var dash = code.indexOf('-');
			return dash > 0 && codes.indexOf(code.slice(0, dash)) !== -1;
		}
		function allowed(code) {
			return code !== '' && (mode === 'only' ? listed(code) : !listed(code));
		}
		// The other plan, carrying the code so its own step is already answered.
		function altHref(code) {
			if (!altUrl) { return ''; }
			return altUrl + (altUrl.indexOf('?') >= 0 ? '&' : '?') + 'ppaccess_postal=' + encodeURIComponent(code);
		}
		function refusal(code, asButton) {
			var box = document.createDocumentFragment();
			box.appendChild(document.createTextNode(message));
			var href = altHref(code);
			if (href) {
				var link = document.createElement('a');
				link.href = href;
				link.textContent = altLabel;
				if (asButton) {
					link.className = 'ppaccess-button';
					box.appendChild(document.createElement('br'));
				} else {
					link.style.cssText = 'display:inline-block;margin-left:4px;font-weight:600;color:inherit;text-decoration:underline';
					box.appendChild(document.createTextNode(' '));
				}
				box.appendChild(link);
			}
			return box;
		}

		// Live check on the form's own postal code field.
		var notice = document.createElement('p');
		notice.className = 'ppaccess-postal-notice';
		notice.setAttribute('role', 'status');
		notice.style.cssText = 'display:none;margin-top:6px;color:#92400e;background:#fef3c7;border:1px solid #fde68a;border-radius:4px;padding:6px 10px;font-size:13px';
		postalInput.parentNode.appendChild(notice);
		function update() {
			var code = normalize(postalInput.value);
			var refused = code !== '' && !allowed(code);
			notice.textContent = '';
			if (refused) { notice.appendChild(refusal(code, false)); }
			notice.style.display = refused ? 'block' : 'none';
		}
		postalInput.addEventListener('input', update);
		postalInput.addEventListener('change', update);

		// The postal-code step.
		var formId = form.getAttribute('id');
		var gate = formId ? document.querySelector('[data-postal-gate-for="' + formId + '"]') : null;
		var ok = formId ? document.querySelector('[data-postal-gate-ok="' + formId + '"]') : null;
		var gateInput = gate ? gate.querySelector('[data-postal-gate-input]') : null;
		var gateButton = gate ? gate.querySelector('[data-postal-gate-check]') : null;
		var gateRefused = gate ? gate.querySelector('[data-postal-gate-refused]') : null;
		if (!gate || !gateInput || !gateButton || !gateRefused) { update(); return; }

		function showGate() {
			gate.hidden = false;
			if (ok) { ok.hidden = true; }
			form.style.display = 'none';
		}
		function showForm(code) {
			gate.hidden = true;
			gateRefused.hidden = true;
			form.style.display = '';
			if (postalInput.value !== code) {
				postalInput.value = code;
				// Let the surcharge, tax and other listeners see the new code.
				postalInput.dispatchEvent(new Event('input', { bubbles: true }));
				postalInput.dispatchEvent(new Event('change', { bubbles: true }));
			}
			if (ok) {
				var value = ok.querySelector('[data-postal-gate-value]');
				if (value) { value.textContent = code; }
				ok.hidden = false;
			}
			update();
		}
		function check() {
			var raw = String(gateInput.value || '').trim();
			var code = normalize(raw);
			if (!code) { gateInput.focus(); return; }
			if (allowed(code)) { showForm(raw); return; }
			gateRefused.textContent = '';
			gateRefused.appendChild(refusal(raw, true));
			gateRefused.hidden = false;
		}
		gateButton.addEventListener('click', check);
		gateInput.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); check(); }
		});
		gateInput.addEventListener('input', function () { gateRefused.hidden = true; });
		if (ok) {
			var change = ok.querySelector('[data-postal-gate-change]');
			if (change) {
				change.addEventListener('click', function () {
					gateInput.value = postalInput.value;
					showGate();
					gateInput.focus();
				});
			}
		}

		// Arriving from the other plan's refusal, or back with the field already
		// filled: skip the step when the code is one this plan takes.
		var carried = '';
		try { carried = new URLSearchParams(window.location.search).get('ppaccess_postal') || ''; } catch (e) { carried = ''; }
		var start = String(postalInput.value || carried).trim();
		if (start && allowed(normalize(start))) {
			showForm(start);
		} else {
			gateInput.value = start;
			showGate();
		}
	}

	// Stripe requires a customer name whenever a shipping address is sent, so as
	// soon as the shopper types any shipping field, the first/last name inputs
	// become required (and revert when every shipping field is cleared again).
	function initShippingNameRequirement(form) {
		var shippingInputs = form.querySelectorAll('[name^="shipping_"]');
		if (!shippingInputs.length) { return; }
		var nameInputs = [];
		['first_name', 'last_name'].forEach(function (key) {
			var el = form.querySelector('[name="' + key + '"]');
			if (el) { nameInputs.push(el); }
		});
		if (!nameInputs.length) { return; }

		function hasShipping() {
			for (var i = 0; i < shippingInputs.length; i++) {
				if ((shippingInputs[i].value || '').trim() !== '') { return true; }
			}
			return false;
		}

		function update() {
			var required = hasShipping();
			nameInputs.forEach(function (el) {
				if (required) { el.setAttribute('required', 'required'); }
				else if (!el.hasAttribute('data-ppaccess-req-locked')) { el.removeAttribute('required'); }
			});
		}

		// Remember inputs the level already marks required so we never un-require them.
		nameInputs.forEach(function (el) {
			if (el.hasAttribute('required')) { el.setAttribute('data-ppaccess-req-locked', '1'); }
		});
		shippingInputs.forEach(function (el) {
			el.addEventListener('input', update);
			el.addEventListener('change', update);
		});
		update();
	}

	function checkTosAccepted(form) {
		var cb = form ? form.querySelector('input[name="tos_accepted"]') : null;
		return !cb || cb.checked;
	}

	var subscribeForm = document.getElementById('ppaccess-subscribe-form');
	if (subscribeForm) {
		var mode = subscribeForm.getAttribute('data-mode') || cfg.checkout_mode || 'redirect';
		var couponHandle = initCouponPricing(subscribeForm);
		initShippingSurchargeNotice(subscribeForm, couponHandle);
		initShippingNameRequirement(subscribeForm);
		initPostalEligibility(subscribeForm);
		initCustomAmount(subscribeForm, couponHandle);

		// Check if the logged-in user already has a recurring subscription.
		// If so, show a proration preview before they submit.
		// Skip for non-recurring levels.
		var levelSlug = subscribeForm.getAttribute('data-level') || '';
		var levelIsRecurring = subscribeForm.getAttribute('data-recurring') === '1';
		var levelHasTrial = subscribeForm.getAttribute('data-has-trial') === '1';
		var levelIsAddon = subscribeForm.getAttribute('data-addon') === '1';
		if (levelSlug && levelIsRecurring && !levelHasTrial && !levelIsAddon && cfg.nonce && document.body.classList.contains('logged-in')) {
			initPlanChangePreview(subscribeForm, levelSlug, mode);
		}

		if ('inline' === mode && (cfg.payment_gateway === 'authorizenet' || typeof Stripe !== 'undefined')) {
			initInlineSubscribe(subscribeForm);
		} else {
			var existingStep = bindExistingAccountStep(subscribeForm);
			var sendLead = bindLeadCapture(subscribeForm, true);
			subscribeForm.addEventListener('submit', function (event) {
				event.preventDefault();
				sendLead();
				var box = subscribeForm.querySelector('.ppaccess-form-result');
				var submit = subscribeForm.querySelector('button[type=submit]');
				if (existingStep && existingStep.isActive()) {
					existingStep.signIn();
					return;
				}
				if (!checkTosAccepted(subscribeForm)) {
					if (box) { box.classList.add('error'); box.textContent = __('Please agree to the terms above before continuing.', 'paywallproject'); }
					return;
				}
				var data = new FormData(subscribeForm);
				var body = { level: subscribeForm.getAttribute('data-level') || data.get('level') || '' };
				['email', 'password', 'coupon', 'custom_amount', 'source_post_id'].forEach(function (k) {
					var v = data.get(k);
					if (v) { body[k] = v; }
				});
				body.redirect_to = window.location.href;
				if (window.ppaccessExtrasPicks) {
					body.extras = window.ppaccessExtrasPicks(subscribeForm);
					body.extras_ship_to = window.ppaccessExtrasShipTo(subscribeForm);
				}
				if (!core.captcha.hasAnswer(cfg, subscribeForm)) {
					if (box) { box.classList.remove('success'); box.classList.add('error'); box.textContent = tickBoxMessage(); }
					return;
				}
				if (submit) { submit.disabled = true; }
				if (box) { box.classList.remove('success', 'error'); box.textContent = __('Redirecting to Stripe…', 'paywallproject'); }
				addCaptcha(subscribeForm, body, 'ppaccess_subscribe').then(function (bodyWithCaptcha) {
					// A failed CAPTCHA offers an emailed code instead of a dead end.
					return postProtected(subscribeForm, '/public/subscribe', bodyWithCaptcha, {
						ready: function () { if (submit) { submit.disabled = false; } },
						busy: function () {
							if (submit) { submit.disabled = true; }
							if (box) { box.classList.remove('success', 'error'); box.textContent = __('Redirecting to Stripe…', 'paywallproject'); }
						},
						say: function (message, isError) {
							if (!box) { return; }
							box.classList.remove('success', 'error');
							if (isError) { box.classList.add('error'); }
							box.textContent = message;
						}
					});
				}).then(function (res) {
					if (!res.ok || !res.body || !res.body.redirect) {
						if (submit) { submit.disabled = false; }
						if (existingStep && existingStep.handleRefusal(res.body, box)) { return; }
						if (box) { box.classList.add('error'); box.textContent = (res.body && res.body.message) || __('Could not start checkout.', 'paywallproject'); }
						return;
					}
					window.location = res.body.redirect;
				}).catch(function () {
					if (submit) { submit.disabled = false; }
					if (box) { box.classList.add('error'); box.textContent = __('Network error.', 'paywallproject'); }
				});
			});
		}
	}

	// Default and hosted layouts: when a signed-out reader types an email
	// that already has an account, they sign in before anything else, as the
	// stepped layout's account step does. The email is looked up when the
	// reader leaves the field, so the step shows before any card is typed;
	// checkout refusing the email (ppaccess_email_exists) is the fallback.
	// The step sits right under the email field: a password with its own
	// Sign in button, a sign-in link by email, and a way back to a different
	// email. Everything after the email (payment, coupon, total, Subscribe)
	// is put away until the reader signs in or changes the email.
	// Returns null where the step does not apply.
	function bindExistingAccountStep(form) {
		if (form.getAttribute('data-layout') === 'stepped' || form.getAttribute('data-logged-in') === '1') { return null; }
		var emailField = form.querySelector('[name="email"]');
		if (!emailField) { return null; }
		var panel = null;
		var held = [];
		var activeEmail = '';
		var checkedEmail = '';
		var checkTimer = null;
		var checkSeq = 0;
		var defaultHint = __('You already have an account with this email. Enter your password to sign in.', 'paywallproject');

		function current() { return (emailField.value || '').trim(); }
		function emailRow() { return emailField.closest('.ppaccess-form-field, .ppaccess-form-row') || emailField; }
		function part(name) { return panel.querySelector('[data-ppaccess-existing-' + name + ']'); }

		function setHint(message, isError) {
			var hint = part('hint');
			hint.classList.toggle('error', !!isError);
			hint.textContent = message;
		}

		function buildPanel() {
			panel = document.createElement('div');
			panel.className = 'ppaccess-form-field ppaccess-full ppaccess-existing-account';
			panel.setAttribute('data-ppaccess-existing-account-step', '');
			panel.innerHTML =
				'<p class="ppaccess-account-hint" role="status" aria-live="polite" data-ppaccess-existing-hint></p>' +
				'<label for="ppaccess-signin-password">' + escHtml(__('Password', 'paywallproject')) + ' <span aria-hidden="true">*</span></label>' +
				'<input type="password" id="ppaccess-signin-password" name="ppaccess_signin_password" autocomplete="current-password" data-ppaccess-existing-password>' +
				'<button type="button" class="ppaccess-button ppaccess-step-button" data-ppaccess-existing-sign-in>' + escHtml(__('Sign in', 'paywallproject')) + '</button>' +
				'<p class="ppaccess-account-forgot ppaccess-existing-account-links">' +
					'<button type="button" class="ppaccess-link-button" data-ppaccess-existing-link>' + escHtml(__('Forgot your password? Email me a sign-in link', 'paywallproject')) + '</button>' +
					'<button type="button" class="ppaccess-link-button" data-ppaccess-existing-reset>' + escHtml(__('Use a different email', 'paywallproject')) + '</button>' +
				'</p>';
			emailRow().insertAdjacentElement('afterend', panel);

			part('sign-in').addEventListener('click', signIn);
			part('password').addEventListener('keydown', function (event) {
				if (event.key === 'Enter') { event.preventDefault(); signIn(); }
			});
			var linkButton = part('link');
			linkButton.addEventListener('click', function () {
				linkButton.disabled = true;
				setHint(__('Sending your sign-in link...', 'paywallproject'), false);
				sendSignInLink(form, current()).then(function (message) {
					linkButton.disabled = false;
					setHint(message, false);
				}).catch(function () {
					linkButton.disabled = false;
					setHint(__('Could not send the sign-in link. Please try again.', 'paywallproject'), true);
				});
			});
			part('reset').addEventListener('click', function () {
				leave();
				emailField.value = '';
				checkedEmail = '';
				emailField.focus();
			});
		}

		// Put away everything after the email's top-level block. Only what
		// this step hid is shown again.
		function hold() {
			var top = emailRow();
			while (top.parentNode && top.parentNode !== form) { top = top.parentNode; }
			for (var el = top.nextElementSibling; el; el = el.nextElementSibling) {
				if (el === panel || el.hidden || el.type === 'hidden') { continue; }
				el.hidden = true;
				held.push(el);
			}
		}

		function enter(email) {
			if (!panel) { buildPanel(); }
			activeEmail = email.toLowerCase();
			form.setAttribute('data-ppaccess-existing-account', '1');
			panel.hidden = false;
			if (!held.length) { hold(); }
			part('password').value = '';
			part('sign-in').disabled = false;
			setHint(defaultHint, false);
			part('password').focus();
		}

		function leave() {
			activeEmail = '';
			form.removeAttribute('data-ppaccess-existing-account');
			if (panel) { panel.hidden = true; }
			held.forEach(function (el) { el.hidden = false; });
			held = [];
		}

		function check() {
			var email = current();
			var key = email.toLowerCase();
			if (!email || !emailField.checkValidity() || key === checkedEmail || key === activeEmail) { return; }
			checkedEmail = key;
			var seq = ++checkSeq;
			postJSON('/public/check-account-email', { email: email }, { skipToken: true }).then(function (res) {
				if (seq !== checkSeq || current().toLowerCase() !== key) { return; }
				// Throttled: don't ask again for this email. Checkout goes on, and
				// refuses the order if the email has an account (handleRefusal).
				if (!res.ok && res.body && res.body.code === 'ppaccess_email_check_throttled') { return; }
				if (!res.ok || !res.body) { checkedEmail = ''; return; }
				if (res.body.exists && !res.body.logged_in) { enter(email); }
			}).catch(function () { checkedEmail = ''; });
		}

		function scheduleCheck() {
			clearTimeout(checkTimer);
			checkTimer = setTimeout(check, 250);
		}

		emailField.addEventListener('blur', scheduleCheck);
		emailField.addEventListener('change', scheduleCheck);
		emailField.addEventListener('input', function () {
			clearTimeout(checkTimer);
			var key = current().toLowerCase();
			// Forget the last lookup once the email changes, so restoring it
			// looks it up again and reopens the sign-in step.
			if (key !== checkedEmail) { checkedEmail = ''; checkSeq++; }
			if (activeEmail && key !== activeEmail) { leave(); }
		});

		// Sign in with the password typed, then reload this checkout signed in.
		function signIn() {
			var password = part('password').value;
			if (!password) {
				setHint(__('Enter your password to sign in.', 'paywallproject'), true);
				part('password').focus();
				return;
			}
			var button = part('sign-in');
			button.disabled = true;
			setHint(__('Signing in...', 'paywallproject'), false);
			// No CAPTCHA: the server checks none on /public/login, and hold()
			// hides the checkout's widget, so an interactive one would never
			// produce a token. The login throttle guards this endpoint.
			postJSON('/public/login', { email: current(), password: password }, { skipToken: true }).then(function (res) {
				if (res.ok) {
					window.location.reload();
					return;
				}
				button.disabled = false;
				setHint((res.body && res.body.message) || __('Invalid email or password.', 'paywallproject'), true);
			}).catch(function () {
				button.disabled = false;
				setHint(__('Network error. Please try again.', 'paywallproject'), true);
			});
		}

		return {
			isActive: function () { return !!activeEmail; },
			signIn: signIn,
			// Checkout refused the email: show the step. Returns false for
			// any other reply.
			handleRefusal: function (resBody, box) {
				if (!resBody || resBody.code !== 'ppaccess_email_exists') { return false; }
				if (box) { box.classList.remove('success', 'error'); box.textContent = ''; }
				checkedEmail = current().toLowerCase();
				enter(current());
				return true;
			}
		};
	}

	// Email a sign-in link that returns the reader to this checkout. Resolves
	// to the message to show; the server sends the same one whatever happened.
	function sendSignInLink(form, email) {
		var body = { email: email, redirect: window.location.href, level: form.getAttribute('data-level') || '' };
		var coupon = form.querySelector('[name="coupon"]');
		if (coupon && coupon.value) { body.coupon = coupon.value; }
		// skipToken: a public endpoint — must not consume a pending checkout token.
		return postJSON('/public/passwordless', body, { skipToken: true }).then(function (res) {
			/* translators: %s: email address the link was sent to. */
			return (res.body && res.body.message) || sprintf(__('Check your inbox. We sent a sign-in link to %s.', 'paywallproject'), email);
		});
	}

	// Abandoned-checkout leads: a signed-out reader's email is sent once it
	// is valid, so a reader who leaves before paying can still be reminded.
	// Nothing is shown; the server answers the same whatever it kept.
	// Default and hosted layouts send when the email field changes. The
	// stepped layout sends once its account check finds no account for the
	// email (on blur or change), and again on the account step's Continue.
	// Every layout sends again at submit, when the reminder checkbox is
	// changed, and when the page is hidden or closed (a keepalive request,
	// so it outlives the page). No layout sends while the email belongs to
	// an existing account; the server refuses those too.
	function bindLeadCapture(form, onField) {
		if (form.getAttribute('data-logged-in') === '1') { return function () {}; }
		var emailField = form.querySelector('[name="email"]');
		if (!emailField) { return function () {}; }
		var consentField = form.querySelector('[name="ppaccess_reminder_consent"]');
		var sentKey = '';
		var timer = null;

		function send(leaving) {
			var email = (emailField.value || '').trim();
			if (!email || !emailField.checkValidity()) { return; }
			if (form.getAttribute('data-ppaccess-existing-account') === '1') { return; }
			var consent = !!(consentField && consentField.checked);
			var key = email.toLowerCase() + '|' + (consent ? '1' : '0');
			if (key === sentKey) { return; }
			sentKey = key;
			var url = window.location.href.replace(/([?&])ppaccess_lead=[^&#]*&?/, '$1').replace(/[?&]$/, '');
			postJSON('/public/checkout-lead', {
				email: email,
				level_id: parseInt(form.getAttribute('data-level-id') || '0', 10),
				return_url: url,
				consent: consent
			}, { skipToken: true, keepalive: true }).catch(function () { sentKey = ''; });
		}

		function leave() {
			clearTimeout(timer);
			send(true);
		}

		function later() {
			clearTimeout(timer);
			timer = setTimeout(send, 600);
		}

		if (onField) {
			emailField.addEventListener('blur', later);
			emailField.addEventListener('change', later);
		}
		if (consentField) {
			consentField.addEventListener('change', function () { if (sentKey) { send(); } });
		}
		window.addEventListener('pagehide', leave);
		document.addEventListener('visibilitychange', function () {
			if (document.visibilityState === 'hidden') { leave(); }
		});
		return send;
	}

	function formatMoneyCents(cents, currency) {
		var abs = Math.abs(cents);
		var dollars = (abs / 100).toFixed(2);
		var symbol = currency === 'EUR' ? '€' : currency === 'GBP' ? '£' : '$';
		return (cents < 0 ? '-' : '') + symbol + dollars + ' ' + currency.toUpperCase();
	}

	function initPlanChangePreview(form, levelSlug, mode) {
		var box = form.querySelector('.ppaccess-form-result');
		var submit = form.querySelector('button[type=submit]');
		var banner = document.createElement('div');
		banner.className = 'ppaccess-plan-change-preview';
		banner.style.cssText = 'display:none;background:#f0f4ff;border:1px solid #c7d2fe;border-radius:6px;padding:14px 16px;margin:12px 0;font-size:14px;line-height:1.5';

		var reviewStep = form.querySelector('[data-ppaccess-step="review"] .ppaccess-checkout-step-body');
		var insertTarget = reviewStep || (submit && submit.parentNode ? submit.parentNode : null);
		if (insertTarget) {
			if (reviewStep && submit && submit.parentNode === reviewStep) {
				reviewStep.insertBefore(banner, submit);
			} else if (reviewStep) {
				reviewStep.insertBefore(banner, reviewStep.firstChild);
			} else if (submit && submit.parentNode) {
				submit.parentNode.insertBefore(banner, submit);
			}
		}

		// Wire up postal code input to re-fetch the preview when the code changes,
		// so that adding a surcharge-triggering postal code updates the banner live.
		var postalEl = form ? form.querySelector('[name="shipping_postal_code"]') : null;
		var postalDebounce;
		if (postalEl) {
			postalEl.addEventListener('change', function () {
				clearTimeout(postalDebounce);
				postalDebounce = setTimeout(function () {
					// Clear the amount lock so the re-fetch can update prices.
					form.removeAttribute('data-ppaccess-amount-locked');
					runPreview(postalEl.value.trim());
				}, 400);
			});
		}

		var previewSeq = 0; // incremented on each call; stale responses are ignored
		function runPreview(postalCode, attempt) {
		attempt = attempt || 1;
		var maxAttempts = 3;
		var seq = ++previewSeq;
		// The quote behind the current confirm button is about to be superseded;
		// a fresh preview re-enables it with its own quote.
		if (form._ppConfirmButton) { form._ppConfirmButton.disabled = true; }
		// Retry a transient failure (e.g. a brief Stripe blip surfaced as a 5xx)
		// with a short backoff, as long as no newer request has superseded us.
		function retryIfTransient() {
			if (seq === previewSeq && attempt < maxAttempts) {
				setTimeout(function () { runPreview(postalCode, attempt + 1); }, 600 * attempt);
				return true;
			}
			return false;
		}
		var previewPayload = { level: levelSlug };
		if (postalCode) {
			previewPayload.shipping_postal_code = postalCode;
		}
		var couponEl = form ? form.querySelector('input[name="coupon"]') : null;
		var couponCode = (couponEl ? (couponEl.value || '') : (form ? (form.getAttribute('data-prefill-coupon') || '') : '')).trim();
		if (couponCode) {
			previewPayload.coupon = couponCode;
		}
		postJSON('/public/account/preview-plan-change', previewPayload, { preserveToken: true })
			.then(function (res) {
				if (seq !== previewSeq) { return; } // a newer request is in flight — discard
				if (!res.ok || !res.body) {
					if (!retryIfTransient() && box) {
						box.classList.remove('success');
						box.classList.add('error');
						box.textContent = (res.body && res.body.message) || __('Could not preview the plan change. Please reload and try again.', 'paywallproject');
					}
					return;
				}
				var b = res.body;

				// Current sub is trialing (or target has a trial): backend will cancel
				// and start fresh — show a neutral notice, no confirmation needed.
				if (b.cancel_and_recheckout) {
					banner.style.display = 'block';
					var currentNote = b.current_is_trial
						? __('Your current trial will be cancelled and a new subscription will start today.', 'paywallproject')
						: __('Your current subscription will be cancelled and a new subscription will start today.', 'paywallproject');
					/* translators: %s: plan name */
					banner.innerHTML = '<p style="margin:0 0 4px"><strong>' + escHtml(sprintf(__('Switching to %s', 'paywallproject'), b.level_name)) + '</strong></p>'
						+ '<p style="margin:0">' + escHtml(currentNote) + '</p>';
					if (mode !== 'inline' && submit) {
						// Redirect mode: go straight to checkout page; backend cancels on arrival.
						var recheckoutBtn = document.createElement('button');
						recheckoutBtn.type = 'button';
						recheckoutBtn.className = submit.className;
						recheckoutBtn.textContent = __('Continue to checkout', 'paywallproject');
						submit.parentNode.replaceChild(recheckoutBtn, submit);
						recheckoutBtn.addEventListener('click', function () {
							recheckoutBtn.disabled = true;
							window.location = b.checkout_url || window.location.href;
						});
					}
					// Inline mode: submit button is untouched — normal handler runs.
					return;
				}

				// Fresh checkout (no active Stripe subscription). If the customer has a
				// Stripe credit balance, Stripe will apply it automatically — show the
				// effective amount due rather than the full plan price.
				if (b.fresh_checkout) {
					// Stripe customer balance: negative value = credit on account.
					// Store it on the form so setAmountDue always nets it out,
					// regardless of whether a coupon is also applied.
					var freshCreditCents = b.customer_balance_cents ? -b.customer_balance_cents : 0;
					if (freshCreditCents > 0) {
						form.setAttribute('data-ppaccess-credit-cents', freshCreditCents);
						// Re-run setAmountDue with current displayed price to apply credit now.
						// Use level_price_cents as the base; coupon validation will also call
						// setAmountDue if a coupon is active, which will apply credit too.
						setAmountDue(form, b.level_price_cents || 0);
						// Show a badge so the subscriber knows credit is being applied.
						var freshCreditRoot = (form.closest && (form.closest('.ppaccess-standalone-page') || form.closest('.ppaccess-subscribe'))) || form;
						var freshPriceEl = freshCreditRoot.querySelector('[data-ppaccess-amount-due]');
						if (freshPriceEl) {
							var freshBadge = freshPriceEl.parentNode.querySelector('.ppaccess-coupon-badge');
							if (!freshBadge) {
								freshBadge = document.createElement('span');
								freshBadge.className = 'ppaccess-coupon-badge';
								freshBadge.style.cssText = 'display:inline-block;margin-left:8px;font-size:12px;font-weight:600;color:#15803d;background:#dcfce7;border-radius:4px;padding:2px 7px;vertical-align:middle';
								freshPriceEl.insertAdjacentElement('afterend', freshBadge);
							}
							/* translators: %s: credit amount */
							freshBadge.textContent = sprintf(__('%s credit applied', 'paywallproject'), formatMoneyCents(freshCreditCents, b.currency));
						}
					}
					return;
				}

				// Switching to a non-recurring plan: cancel sub + redirect to one-time checkout.
				if (b.non_recurring) {
					banner.style.display = 'block';
					/* translators: %s: plan name */
					banner.innerHTML = '<p style="margin:0 0 8px"><strong>' + escHtml(sprintf(__('Switching to %s', 'paywallproject'), b.level_name)) + '</strong></p>'
						+ '<p style="margin:0">' + escHtml(__('Your recurring subscription will be cancelled and you\'ll complete a one-time purchase instead.', 'paywallproject')) + '</p>';
					if (submit) {
						var confirmBtn = document.createElement('button');
						confirmBtn.type = 'button';
						confirmBtn.className = submit.className;
						confirmBtn.textContent = __('Cancel subscription & continue', 'paywallproject');
						submit.parentNode.replaceChild(confirmBtn, submit);
						confirmBtn.addEventListener('click', function () {
							confirmBtn.disabled = true;
							if (box) { box.classList.remove('success', 'error'); box.textContent = __('Cancelling subscription…', 'paywallproject'); }
							var couponInputNR = form.querySelector('input[name="coupon"]');
							postJSON('/public/account/change-plan', { level: levelSlug, coupon: couponInputNR ? (couponInputNR.value || '') : '' })
								.then(function (res2) {
									if (!res2.ok || !res2.body || !res2.body.redirect) {
										confirmBtn.disabled = false;
										if (box) { box.classList.add('error'); box.textContent = (res2.body && res2.body.message) || __('Could not cancel your subscription.', 'paywallproject'); }
										return;
									}
									window.location = res2.body.redirect;
								}).catch(function () {
									confirmBtn.disabled = false;
									if (box) { box.classList.add('error'); box.textContent = __('Network error.', 'paywallproject'); }
								});
						});
					}
					return;
				}

				var amountText;
				var headingText;
				if (b.same_plan) {
					/* translators: %s: plan name */
					headingText = escHtml(sprintf(__('Updating your %s subscription', 'paywallproject'), b.level_name));
					if (b.amount_due > 0) {
						// A surcharge is being added — write the display first, then lock
						// so the concurrent coupon revalidation (triggered by the postal
						// code change event) can't race in and overwrite with the
						// coupon-discounted plan price.
						/* translators: %s: amount charged today */
						amountText = sprintf(escHtml(__('A prorated shipping surcharge of %s will be charged today.', 'paywallproject')), '<strong>' + escHtml(formatMoneyCents(b.amount_due, b.currency)) + '</strong>');
						amountTargets(form).forEach(function (el) { el.textContent = formatMoneyCents(b.amount_due, b.currency); });
						form.setAttribute('data-ppaccess-amount-locked', '1');
					} else {
						amountText = escHtml(__('No charge today — any changes (such as a coupon) will apply on your next renewal.', 'paywallproject'));
						// Lock the amount display so resetCoupon() can't overwrite it.
						form.setAttribute('data-ppaccess-amount-locked', '1');
						// Set all amount-due elements (including the order summary "Due today"
						// and the review panel) to "—". Both show today's charge, which is $0.
						// Use amountTargets() so we reach the review panel, which lives outside
						// the <form> tag in the checkout steps sibling div.
						amountTargets(form).forEach(function (el) { el.textContent = '—'; });
					}
				} else {
					/* translators: %s: plan name */
					headingText = escHtml(sprintf(__('Switching to %s', 'paywallproject'), b.level_name));
					var prorationTotal = typeof b.proration_total === 'number' ? b.proration_total : b.amount_due;
					if (b.billing_mode === 'full_price') {
						/* translators: %s: amount charged today */
						amountText = sprintf(escHtml(__('You pay %s today for the new plan. No credit is given for unused time on your old plan. Your billing period restarts today.', 'paywallproject')), '<strong>' + escHtml(formatMoneyCents(b.amount_due, b.currency)) + '</strong>');
						if (b.starting_balance < 0 && prorationTotal > 0) {
							amountText += ' ' + escHtml(__('Your existing account credit is applied to this charge.', 'paywallproject'));
						}
						if (b.renewal_date) {
							/* translators: %s: next renewal date */
							amountText += ' ' + sprintf(escHtml(__('Your next renewal is %s.', 'paywallproject')), escHtml(b.renewal_date));
						}
						amountTargets(form).forEach(function (el) { el.textContent = formatMoneyCents(b.amount_due, b.currency); });
						form.setAttribute('data-ppaccess-amount-locked', '1');
					} else if (prorationTotal < 0) {
						// Downgrade: the unused time on the old plan exceeds the new plan
						// cost — Stripe will add the difference as credit to the account.
						var creditBack = -prorationTotal;
						/* translators: %s: credit amount */
						amountText = sprintf(escHtml(__('No charge today — you\'ll receive a %s credit applied to your next invoice.', 'paywallproject')), '<strong>' + escHtml(formatMoneyCents(creditBack, b.currency)) + '</strong>');
						amountTargets(form).forEach(function (el) { el.textContent = '—'; });
						form.setAttribute('data-ppaccess-amount-locked', '1');
					} else if (b.amount_due <= 0) {
						if (b.starting_balance < 0) {
							// Credit on account fully covers the prorated charge.
							amountText = escHtml(__('No charge today — your account credit covers the cost of switching plans.', 'paywallproject'));
							amountTargets(form).forEach(function (el) { el.textContent = '—'; });
							form.setAttribute('data-ppaccess-amount-locked', '1');
						} else {
							// $0 proration with no credit (a coupon that covers it, or a $0 plan).
							amountText = escHtml(__('No charge today.', 'paywallproject'));
							amountTargets(form).forEach(function (el) { el.textContent = '—'; });
							form.setAttribute('data-ppaccess-amount-locked', '1');
						}
					} else {
						// b.amount_due is the actual charge today (prorated), not the
						// plan renewal price. Write directly then lock so coupon
						// revalidation can't reset it to the full plan price.
						var chargeHtml = '<strong>' + escHtml(formatMoneyCents(b.amount_due, b.currency)) + '</strong>';
						if (b.starting_balance < 0) {
							/* translators: 1: amount charged now, 2: account credit used */
							amountText = sprintf(escHtml(__('You\'ll be charged %1$s now (prorated for the remainder of your billing period, including %2$s account credit).', 'paywallproject')), chargeHtml, '<strong>' + escHtml(formatMoneyCents(-b.starting_balance, b.currency)) + '</strong>');
						} else {
							/* translators: %s: amount charged now */
							amountText = sprintf(escHtml(__('You\'ll be charged %s now (prorated for the remainder of your billing period).', 'paywallproject')), chargeHtml);
						}
						amountTargets(form).forEach(function (el) { el.textContent = formatMoneyCents(b.amount_due, b.currency); });
						form.setAttribute('data-ppaccess-amount-locked', '1');
					}
				}

				banner.style.display = 'block';
				banner.innerHTML = '<p style="margin:0 0 8px"><strong>' + headingText + '</strong></p>'
					+ '<p style="margin:0">' + amountText + '</p>'
					+ otherSubscriptionsHtml(b);

				// Append a tax estimate line when Stripe Tax is enabled and there is a
				// charge today (prorated amount > 0).
				if (form.getAttribute('data-tax-enabled') === '1' && b.amount_due > 0) {
					var cardPostal = (function () {
						var el = form.querySelector('[name="card_postal_code"]');
						return el ? el.value.trim() : '';
					}());
					var rest = String((cfg && cfg.rest) || '').replace(/\/$/, '');
					fetch(rest + '/public/nonce', { credentials: 'same-origin' })
						.then(function (r) { return r.json().catch(function () { return {}; }); })
						.then(function (data) { if (data && data.nonce) { cfg.nonce = data.nonce; } })
						.catch(function () {})
						.then(function () {
							return postJSON('/public/calculate-tax', {
								level_id:            parseInt(form.getAttribute('data-level-id') || '0', 10),
								amount_cents:        b.amount_due,
								address_postal_code: cardPostal,
								address_country:     cardPostal ? 'US' : '',
							});
						})
						.then(function (res) {
							if (res && res.ok && res.body && res.body.tax_display) {
								var taxP = document.createElement('p');
								taxP.style.cssText = 'margin:6px 0 0';
								/* translators: %s: tax amount */
								taxP.innerHTML = sprintf(escHtml(__('Includes %s in estimated sales tax.', 'paywallproject')), '<strong>' + escHtml(res.body.tax_display) + '</strong>');
								banner.appendChild(taxP);
							}
						})
						.catch(function () {});
				}

				if (mode !== 'inline' || b.billing_mode === 'full_price') {
					// Mark the form so the normal submit handler skips Stripe redirect.
					form._ppPlanChange = true;

					var currentButton = form._ppConfirmButton || submit;
					if (currentButton && !b.quote_id) {
						// Nothing to commit (same plan, no coupon): no quote, so no confirm button.
						currentButton.style.display = 'none';
					} else if (currentButton) {
						// Capture source_post_id before replacing the submit button.
						var hiddenPid = form.querySelector('input[name="source_post_id"]');
						var sourcePid = hiddenPid ? (parseInt(hiddenPid.value, 10) || 0) : 0;

						// Replace the submit button with a plain button to avoid form submit entirely.
						var confirmBtn = document.createElement('button');
						confirmBtn.type = 'button';
						confirmBtn.className = submit ? submit.className : currentButton.className;
						/* translators: %s: plan name */
						confirmBtn.textContent = sprintf(__('Confirm switch to %s', 'paywallproject'), b.level_name);
						currentButton.parentNode.replaceChild(confirmBtn, currentButton);
						form._ppConfirmButton = confirmBtn;

						confirmBtn.addEventListener('click', function () {
							confirmBtn.disabled = true;
							if (box) { box.classList.remove('success', 'error'); box.textContent = __('Switching plan…', 'paywallproject'); }
							var payload = { level: levelSlug, quote_id: b.quote_id };
							if (postalEl && postalEl.value.trim()) { payload.shipping_postal_code = postalEl.value.trim(); }
							if (sourcePid) { payload.source_post_id = sourcePid; }
							postJSON('/public/account/change-plan', payload)
								.then(function (res2) {
									if (!res2.ok || !res2.body) {
										var code = res2.body && res2.body.code ? String(res2.body.code) : '';
										if (code.indexOf('ppaccess_quote_') === 0) {
											// The quote is gone (used, expired, or stale): quote again before another try.
											if (box) { box.classList.add('error'); box.textContent = (res2.body.message || __('The quote expired.', 'paywallproject')) + ' ' + __('Refreshing the quote…', 'paywallproject'); }
											runPreview(postalCode);
											return;
										}
										confirmBtn.disabled = false;
										if (box) { box.classList.add('error'); box.textContent = (res2.body && res2.body.message) || __('Could not switch plans.', 'paywallproject'); }
										return;
									}
									if (box) { box.classList.add('success'); box.textContent = __('Plan switched! Redirecting…', 'paywallproject'); }
									setTimeout(function () {
										window.location = res2.body.redirect || window.location.href;
									}, 800);
								}).catch(function () {
									confirmBtn.disabled = false;
									if (box) { box.classList.add('error'); box.textContent = __('Network error.', 'paywallproject'); }
								});
						});
					}
				}
			}).catch(function (err) {
				if (retryIfTransient()) { return; }
				console.error('Plan change preview error:', err);
				if (box) { box.classList.remove('success'); box.classList.add('error'); box.textContent = __('Could not preview the plan change. Please reload and try again.', 'paywallproject'); }
			});
		} // end runPreview

		// Expose runPreview so initCouponPricing can re-trigger the preview when a
		// coupon is applied or removed manually (i.e. not via a URL parameter).
		form._ppRunPreview = function () {
			form.removeAttribute('data-ppaccess-amount-locked');
			runPreview(postalEl ? postalEl.value.trim() : '');
		};

		runPreview(postalEl ? postalEl.value.trim() : '');
	}

	function escHtml(str) {
		return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
	}

	function initTaxEstimate(form) {
		var reviewPanel = form.querySelector('.ppaccess-review-panel');
		if (!reviewPanel) { return null; }

		function val(name) {
			var el = form.querySelector('[name="' + name + '"]');
			return el ? el.value.trim() : '';
		}

		function checked(name) {
			return Array.prototype.map.call(form.querySelectorAll('[name="' + name + '"]:checked'), function (el) { return parseInt(el.value, 10) || 0; });
		}

		function upsertTaxRow(taxDisplay, totalDisplay) {
			var existing = reviewPanel.querySelector('[data-ppaccess-tax-row]');
			if (taxDisplay) {
				if (!existing) {
					existing = document.createElement('div');
					existing.setAttribute('data-ppaccess-tax-row', '1');
					var amountRow = reviewPanel.querySelector('[data-ppaccess-amount-due]');
					var insertBefore = amountRow ? amountRow.parentNode : null;
					if (insertBefore && insertBefore.parentNode === reviewPanel) {
						reviewPanel.insertBefore(existing, insertBefore);
					} else {
						reviewPanel.appendChild(existing);
					}
				}
				existing.innerHTML = '<span>' + escHtml(__('Sales tax', 'paywallproject')) + '</span><strong>' + escHtml(taxDisplay) + '</strong>';
				var amountEl = reviewPanel.querySelector('[data-ppaccess-amount-due]');
				if (amountEl && totalDisplay) { amountEl.textContent = totalDisplay; }
			} else if (existing) {
				existing.remove();
			}
		}

		return function fetchTaxEstimate() {
			// Refresh the nonce before calling calculate-tax so guest sessions
			// with a stale page-baked nonce don't get a 403.
			var rest = String((cfg && cfg.rest) || '').replace(/\/$/, '');
			fetch(rest + '/public/nonce', { credentials: 'same-origin' })
				.then(function (r) { return r.json().catch(function () { return {}; }); })
				.then(function (data) { if (data && data.nonce) { cfg.nonce = data.nonce; } })
				.catch(function () {})
				.then(function () {
					var cardPostalForTax = val('card_postal_code');
					// Billing address fields → shipping address fields → nothing.
					var postal  = cardPostalForTax || val('address_postal_code') || val('shipping_postal_code');
					var country = val('address_country') || (cardPostalForTax ? 'US' : '') || val('shipping_country');
					if (!postal && !country) { return; }
					return postJSON('/public/calculate-tax', {
				level_id:             parseInt(form.getAttribute('data-level-id') || '0', 10),
				address_line1:        val('address_line1'),
				address_city:         val('address_city'),
				address_state:        val('address_state'),
				address_postal_code:  postal,
				address_country:      country,
				shipping_line1:       val('shipping_line1'),
				shipping_city:        val('shipping_city'),
				shipping_state:       val('shipping_state'),
				shipping_postal_code: val('shipping_postal_code'),
				shipping_country:     val('shipping_country'),
				// Ticked add-ons and products are taxed too.
				addon_level_ids:      checked('ppaccess_addon_levels[]'),
				extra_ids:            checked('ppaccess_extras[]'),
				}, { skipToken: true }).then(function (res) {
					if (res.ok && res.body) {
						upsertTaxRow(res.body.tax_display || '', res.body.total_display || '');
					} else {
						console.error('[ppaccess] Tax calculation failed:', res.body);
					}
				}).catch(function (err) { console.error('[ppaccess] Tax calculation error:', err); });
				});
		};
	}

	function initInlineSubscribe(form) {
		var box = form.querySelector('.ppaccess-form-result');
		var submit = form.querySelector('button[type=submit]');
		function setLoading(on) {
			if (!submit) { return; }
			submit.disabled = on;
			if (on) {
				submit.dataset.originalText = submit.textContent;
				submit.innerHTML = '<span class="ppaccess-btn-spinner" aria-hidden="true"></span>' + escHtml(__('Processing…', 'paywallproject'));
				submit.classList.add('ppaccess-button--loading');
			} else {
				submit.classList.remove('ppaccess-button--loading');
				if (submit.dataset.originalText) {
					submit.textContent = submit.dataset.originalText;
					delete submit.dataset.originalText;
				}
			}
		}
		var isAuthorizeNet = cfg.payment_gateway === 'authorizenet';
		var elementType = isAuthorizeNet ? 'card' : (form.getAttribute('data-element-type') || 'card');
		var usePaymentElement = !isAuthorizeNet && elementType === 'payment';
		var mountTarget = form.querySelector(usePaymentElement ? '#ppaccess-payment-element' : '#ppaccess-card-element');
		var errorTarget = form.querySelector('#ppaccess-card-errors');
		var layout = form.getAttribute('data-layout') || 'default';
		var isStepped = layout === 'stepped';
		var accountComplete = form.getAttribute('data-account-complete') === '1';
		var cardComplete = false;

		if (!mountTarget) { return; }
		// Shared object populated by the Address Element change event so that
		var fetchTaxEstimate = initTaxEstimate(form) || function () {};

		// Declare before bindSteppedCheckout() so setStep('payment') can set
		// paymentStepVisible = true without it being reset by a later var declaration.
		var paymentElementSetup = null;
		var paymentElementMounted = false;
		var paymentStepVisible = false;
		var anetCard = null;
		var stripe = null;
		var card = null;

		bindSteppedCheckout();
		var existingStep = bindExistingAccountStep(form);
		var sendLead = bindLeadCapture(form, !isStepped);

		if (isAuthorizeNet) {
			if (!cfg.authorizenet_login_id || !cfg.authorizenet_client_key || !core.authorizeNetCard) {
				setStatus(__('Authorize.net is not configured.', 'paywallproject'), true);
				return;
			}
			anetCard = core.authorizeNetCard.create(cfg, mountTarget, errorTarget);
			anetCard.on('change', function (event) {
				cardComplete = !!event.complete;
			});
		} else {
			if (!cfg.publishable_key) {
				setStatus(__('Stripe is not configured.', 'paywallproject'), true);
				return;
			}

			// A site charging through the PaywallProject platform makes payments on
			// its own connected account, and Stripe.js has to be told so — without
			// it Elements builds a payment for the platform's account, which holds
			// none of this publisher's customers.
			stripe = cfg.stripe_account
				? Stripe(cfg.publishable_key, { stripeAccount: cfg.stripe_account })
				: Stripe(cfg.publishable_key);
		}

		function mountPaymentElement() {
			if (paymentElementMounted || !paymentElementSetup || !paymentStepVisible) { return; }
			paymentElementMounted = true;
			mountTarget.innerHTML = '';
			paymentElementSetup.paymentElement.mount(mountTarget);
			paymentElementSetup.paymentElement.on('change', function (event) {
				cardComplete = !!event.complete;
				if (errorTarget) {
					errorTarget.textContent = event.error ? event.error.message : '';
				}
			});
		}

		if (!isAuthorizeNet && usePaymentElement) {
			// Mark payment step as visible immediately for non-stepped layouts.
			if (!isStepped) { paymentStepVisible = true; }

			// No intent yet (deferred mode): the server makes one only after
			// the CAPTCHA, in create-subscription-intent.
			try {
				var elements = core.stripePaymentElement.createElements(stripe, form.getAttribute('data-currency') || 'usd');
				var pe = elements.create('payment');
				paymentElementSetup = {
					elements: elements,
					paymentElement: pe,
					isComplete: function () { return cardComplete; }
				};
				// Mount immediately if the payment step is already visible
				// (non-stepped layout, or logged-in user who skipped the account step).
				mountPaymentElement();
			} catch (e) {
				setStatus(__('Could not initialise payment form.', 'paywallproject'), true);
			}
		} else if (!isAuthorizeNet) {
			// Classic card element.
			var cardSetup = core.stripeCard.create(stripe, mountTarget, errorTarget);
			card = cardSetup.card;
			card.on('change', function (event) {
				cardComplete = !!event.complete;
			});
		}

		function setStatus(message, isError) {
			if (!box) { return; }
			box.classList.remove('success', 'error');
			if (isError) { box.classList.add('error'); }
			box.textContent = message;
		}

		function val(name) {
			var els = form.querySelectorAll('[name="' + name + '"]');
			for (var i = 0; i < els.length; i++) {
				if (!els[i].disabled) { return (els[i].value || '').trim(); }
			}
			return '';
		}

		function validateRequired(container) {
			var required = Array.prototype.slice.call((container || form).querySelectorAll('input[required], textarea[required], select[required]'));
			for (var i = 0; i < required.length; i++) {
				if (!required[i].checkValidity()) {
					required[i].reportValidity();
					return false;
				}
			}
			return true;
		}

		function stepSection(name) {
			return form.querySelector('[data-ppaccess-step="' + name + '"]');
		}

		function setStep(name) {
			if (!isStepped) { return; }
			var order = ['account', 'payment', 'billing', 'review'];
			var activeIndex = order.indexOf(name);
			var sections = form.querySelectorAll('[data-ppaccess-step]');
			sections.forEach(function (section) {
				var stepName = section.getAttribute('data-ppaccess-step');
				var stepIndex = order.indexOf(stepName);
				section.classList.toggle('is-active', stepName === name);
				section.classList.toggle('is-complete', stepIndex >= 0 && stepIndex < activeIndex);
				section.classList.toggle('is-locked', stepIndex > activeIndex);
				var marker = section.querySelector('.ppaccess-step-marker');
				if (marker && stepIndex >= 0) {
					marker.textContent = stepIndex < activeIndex ? '✓' : String(stepIndex + 1);
				}
			});
			// Mount Payment Element now that the payment step is visible in the DOM.
			// Defer one rAF so the browser has a chance to apply the is-active CSS
			// (display:none → display:block) before Stripe measures the container.
			if (name === 'payment' && usePaymentElement) {
				paymentStepVisible = true;
				requestAnimationFrame(function () { mountPaymentElement(); });
			}
		}

		function setAccountSummary(email) {
			var summary = form.querySelector('[data-ppaccess-account-summary]');
			if (summary) { summary.textContent = email || __('Account ready.', 'paywallproject'); }
		}

		function setAccountHint(message, isError) {
			var hint = form.querySelector('[data-ppaccess-account-hint]');
			if (!hint) { return; }
			hint.classList.toggle('error', !!isError);
			hint.textContent = message;
		}

		function lockAccount(email) {
			accountComplete = true;
			form.setAttribute('data-account-complete', '1');
			setAccountSummary(email);
			var emailField = form.querySelector('[name="email"]');
			if (emailField) { emailField.readOnly = true; }
			setStep('payment');
		}

		function bindSteppedCheckout() {
			if (!isStepped) { return; }

			setStep(accountComplete ? 'payment' : 'account');
			if (accountComplete) {
				setAccountSummary(val('email'));
			}

			var emailField = form.querySelector('[name="email"]');
			var passwordField = form.querySelector('[name="password"]');
			var passwordWrap = form.querySelector('[data-ppaccess-password-field]');
			var accountButton = form.querySelector('[data-ppaccess-account-continue]');
			var forgotWrap = form.querySelector('[data-ppaccess-forgot]');
			var forgotButton = form.querySelector('[data-ppaccess-passwordless]');
			var accountMode = '';

			function showPasswordField(mode) {
				if (!passwordWrap || !passwordField) { return; }
				passwordWrap.hidden = false;
				passwordField.disabled = false;
				passwordField.setAttribute('autocomplete', mode === 'existing' ? 'current-password' : 'new-password');
				// Offer the sign-in-link recovery only for existing accounts.
				if (forgotWrap) { forgotWrap.hidden = mode !== 'existing'; }
			}

			function hidePasswordField() {
				if (!passwordWrap || !passwordField) { return; }
				passwordField.value = '';
				passwordField.disabled = true;
				passwordWrap.hidden = true;
				if (forgotWrap) { forgotWrap.hidden = true; }
			}

			if (forgotButton) {
				forgotButton.addEventListener('click', function () {
					var email = val('email');
					if (!emailField || !emailField.checkValidity()) {
						if (emailField) { emailField.reportValidity(); }
						return;
					}
					forgotButton.disabled = true;
					setAccountHint(__('Sending your sign-in link...', 'paywallproject'), false);
					// Bake the current checkout URL in so the emailed link returns
					// the user right back here, logged in, to finish paying.
					sendSignInLink(form, email).then(function (message) {
						forgotButton.disabled = false;
						setAccountHint(message, false);
					}).catch(function () {
						forgotButton.disabled = false;
						setAccountHint(__('Could not send the sign-in link. Please try again.', 'paywallproject'), true);
					});
				});
			}

			function checkEmail() {
				var email = val('email');
				if (!emailField || !emailField.checkValidity()) {
					return Promise.resolve(false);
				}
				setAccountHint(__('Checking account...', 'paywallproject'), false);
				return postJSON('/public/check-account-email', { email: email }).then(function (res) {
					// Throttled: carry on as a new account. Checkout itself
					// refuses an email that has one (ppaccess_email_exists).
					var throttled = !res.ok && res.body && res.body.code === 'ppaccess_email_check_throttled';
					if ((!res.ok || !res.body) && !throttled) {
						setAccountHint((res.body && res.body.message) || __('Could not check that email.', 'paywallproject'), true);
						return false;
						}
						accountMode = !throttled && res.body.exists ? 'existing' : 'new';
						if (accountMode === 'existing') {
							form.setAttribute('data-ppaccess-existing-account', '1');
						} else {
							form.removeAttribute('data-ppaccess-existing-account');
							// No account yet: keep the email as a lead now, so a
							// reader who leaves before Continue is still reminded.
							sendLead();
						}
						showPasswordField(accountMode);
						setAccountHint(
							accountMode === 'existing' ? __('Enter your password to sign in.', 'paywallproject') : __('Create a password to finish your account.', 'paywallproject'),
							false
						);
					return true;
				}).catch(function () {
					setAccountHint(__('Network error while checking email.', 'paywallproject'), true);
					return false;
				});
			}

				if (emailField && !accountComplete) {
					emailField.addEventListener('blur', checkEmail);
					emailField.addEventListener('input', function () {
						accountMode = '';
						form.removeAttribute('data-ppaccess-existing-account');
						hidePasswordField();
						setAccountHint(__('We will check whether this email already has an account.', 'paywallproject'), false);
					});
				}

				if (accountButton) {
					accountButton.addEventListener('click', function () {
						var account = stepSection('account');
						if (!accountMode) {
							if (!emailField || !emailField.checkValidity()) {
								if (emailField) { emailField.reportValidity(); }
								return;
							}
							accountButton.disabled = true;
							checkEmail().then(function (ok) {
								accountButton.disabled = false;
								if (ok && passwordField) { passwordField.focus(); }
							});
							return;
						}
						if (!validateRequired(account)) { return; }
						// For new accounts, just validate and move forward.
						// Account will be created on payment submission (like default checkout).
						// The email is kept now as a lead, so leaving here still brings a reminder.
						if (accountMode === 'new') { sendLead(); }
						if (accountMode === 'existing') {
							// Existing user: verify password via API
							accountButton.disabled = true;
							setAccountHint(__('Signing in...', 'paywallproject'), false);
							postJSON('/public/checkout-account', {
								email: val('email'),
								password: val('password')
							}).then(function (res) {
								accountButton.disabled = false;
								if (!res.ok || !res.body) {
									setAccountHint((res.body && res.body.message) || __('Could not continue.', 'paywallproject'), true);
									return;
								}
								if (res.body.nonce) { cfg.nonce = res.body.nonce; }
								if (res.body.checkout_token) { cfg.checkoutToken = res.body.checkout_token; }
								lockAccount(res.body.email || val('email'));
								setStatus('', false);
								if (res.body.has_recurring_sub && levelIsRecurring && !levelHasTrial && form.getAttribute('data-addon') !== '1') {
									initPlanChangePreview(form, levelSlug, mode);
								}
							}).catch(function () {
								accountButton.disabled = false;
								setAccountHint(__('Network error.', 'paywallproject'), true);
							});
						} else {
							// New account: just validate and proceed, account created on payment
							lockAccount(val('email'));
							setStatus('', false);
						}
					});
				}

			form.querySelectorAll('[data-ppaccess-edit-step]').forEach(function (button) {
				button.addEventListener('click', function () {
					var emailField = form.querySelector('[name="email"]');
					if (emailField) { emailField.readOnly = false; }
					accountComplete = false;
					form.setAttribute('data-account-complete', '0');
					setStep(button.getAttribute('data-ppaccess-edit-step') || 'account');
				});
			});

			form.querySelectorAll('[data-ppaccess-next-step]').forEach(function (button) {
				button.addEventListener('click', function () {
					var next = button.getAttribute('data-ppaccess-next-step') || '';
					if (next === 'billing' && !cardComplete) {
						setStatus(__('Please enter your card details.', 'paywallproject'), true);
						return;
					}
					if (next === 'review' && !validateRequired(stepSection('billing'))) {
						return;
					}
					setStatus('', false);
					setStep(next);
					if (next === 'review' && form.getAttribute('data-tax-enabled') === '1') {
						fetchTaxEstimate();
					}
				});
			});
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			sendLead();
			if (existingStep && existingStep.isActive()) {
				existingStep.signIn();
				return;
			}
			if (isStepped && !accountComplete) {
				setStatus(__('Please complete the account step first.', 'paywallproject'), true);
				setStep('account');
				return;
			}
			if (!cardComplete) {
				setStatus(__('Please enter your card details.', 'paywallproject'), true);
				if (isStepped) { setStep('payment'); }
				return;
			}
			if (!checkTosAccepted(form)) {
				setStatus(__('Please agree to the terms above before continuing.', 'paywallproject'), true);
				return;
			}

			var firstName = val('first_name');
			var lastName = val('last_name');
			var email = val('email');
			if (!email) {
				setStatus(__('Email is required.', 'paywallproject'), true);
				if (isStepped) { setStep('account'); }
				return;
			}
			if (isStepped && !validateRequired(stepSection('billing'))) {
				setStep('billing');
				return;
			}
			if (!isStepped && !validateRequired(form)) {
				return;
			}
			if (!core.captcha.hasAnswer(cfg, form)) {
				setStatus(tickBoxMessage(), true);
				return;
			}

			setLoading(true);
			setStatus('', false);

			var payerName = (firstName + ' ' + lastName).trim();
			var billingDetails = { email: email };
			if (payerName) { billingDetails.name = payerName; }
			if (val('phone')) { billingDetails.phone = val('phone'); }
			var addressLine1   = val('address_line1');
			var cardPostal     = val('card_postal_code');
			var addressPostal  = val('address_postal_code');
			var addressCountry = val('address_country');
			if (addressLine1 || cardPostal || addressPostal || addressCountry) {
				billingDetails.address = {
					line1:       addressLine1 || undefined,
					line2:       val('address_line2') || undefined,
					city:        val('address_city')  || undefined,
					state:       val('address_state') || undefined,
					postal_code: cardPostal || addressPostal || undefined,
					country:     addressCountry || undefined
				};
			}

			// Shared body sent to create-subscription-intent after we have a payment_method id.
			function buildSubscribeBody(paymentMethodId) {
				return {
					level: form.getAttribute('data-level') || '',
					payment_method: paymentMethodId,
					email: email,
					first_name: firstName,
					last_name: lastName,
					phone: val('phone'),
					company: val('company'),
					password: val('password'),
					address_line1: val('address_line1'),
					address_line2: val('address_line2'),
					address_city: val('address_city'),
					address_state: val('address_state'),
					address_postal_code: val('address_postal_code'),
					address_country: val('address_country'),
					shipping_line1: val('shipping_line1'),
					shipping_line2: val('shipping_line2'),
					shipping_city: val('shipping_city'),
					shipping_state: val('shipping_state'),
					shipping_postal_code: val('shipping_postal_code'),
					shipping_country: val('shipping_country'),
					card_postal_code: val('card_postal_code'),
					coupon: val('coupon'),
					custom_amount: val('custom_amount'),
					source_post_id: val('source_post_id'),
					redirect_to: window.location.href,
					// Extras ticked on this form; charged once the plan is paid.
					extras: window.ppaccessExtras && window.ppaccessExtrasPicks ? window.ppaccessExtrasPicks(form) : [],
					extras_ship_to: window.ppaccessExtrasShipTo ? window.ppaccessExtrasShipTo(form) : {}
				};
			}

			// Extras charged after the plan: confirm any card check, report a
			// failure, then let the redirect go ahead. Never blocks the plan.
			function finishExtras(extras) {
				if (!extras || !window.ppaccessExtrasFinish) { return Promise.resolve(); }
				return window.ppaccessExtrasFinish(stripe, extras, setStatus);
			}

			// Shared: send the body to the server, handle 3DS / finalize redirect.
			function submitToServer(paymentMethodId) {
				var body = buildSubscribeBody(paymentMethodId);
				return addCaptcha(form, body, 'ppaccess_inline_subscribe').then(function (bodyWithCaptcha) {
					// A failed CAPTCHA offers an emailed code instead of a dead
					// end. The card is saved with Stripe but not charged until
					// this request is accepted.
					return postProtected(form, '/public/create-subscription-intent', bodyWithCaptcha, {
						ready: function () { setLoading(false); },
						busy: function () { setLoading(true); },
						say: setStatus
					});
				}).then(function (res) {
					// The account may exist now even though payment failed; retry as it.
					var retryToken = res.body && (res.body.retry_token || (res.body.data && res.body.data.retry_token));
					if (!res.ok || !res.body) {
						if (retryToken) { cfg.checkoutToken = retryToken; }
						setLoading(false);
						if (existingStep && existingStep.handleRefusal(res.body, box)) { return; }
						setStatus((res.body && res.body.message) || __('Could not start subscription.', 'paywallproject'), true);
						return;
					}
					if (res.body.status === 'succeeded') {
						setStatus(__('Subscribed.', 'paywallproject'), false);
						var dest = res.body.redirect || cfg.return_url || window.location.href;
						return finishExtras(res.body.extras).then(function () {
							window.location = addLoginToken(dest, res.body.login_token);
						});
					}
					if (res.body.client_secret) {
						var fn = res.body.intent_type === 'setup_intent' ? 'confirmCardSetup' : 'confirmCardPayment';
						return stripe[fn](res.body.client_secret, { payment_method: paymentMethodId })
							.then(function (confirmResult) {
								if (confirmResult.error) {
									if (retryToken) { cfg.checkoutToken = retryToken; }
									setStatus(confirmResult.error.message || __('Payment failed.', 'paywallproject'), true);
									setLoading(false);
									return;
								}
								var finalizeBody = buildSubscribeBody(paymentMethodId);
								return postJSON('/public/finalize-subscription', {
									subscription_id: res.body.subscription_id,
									payment_intent_id: res.body.subscription_id ? undefined : res.body.payment_intent_id,
									finalize_token: res.body.finalize_token,
									payment_method: paymentMethodId,
									extras: finalizeBody.extras,
									extras_ship_to: finalizeBody.extras_ship_to
								})
									.then(function (fin) {
										setStatus(__('Subscribed.', 'paywallproject'), false);
										return finishExtras(fin && fin.body && fin.body.extras).then(function () {
											window.location = addLoginToken(cfg.return_url || window.location.href, fin && fin.body && fin.body.login_token);
										});
									});
							});
					}
				});
			}

			var submitPromise;

			if (isAuthorizeNet && anetCard) {
				submitPromise = anetCard.createPaymentMethod().then(function (pmResult) {
					if (pmResult.error || !pmResult.paymentMethod) {
						setStatus((pmResult.error && pmResult.error.message) || __('Card was declined.', 'paywallproject'), true);
						setLoading(false);
						return;
					}
					return submitToServer(pmResult.paymentMethod.id);
				});
			} else if (usePaymentElement && paymentElementSetup) {
				// Payment Element: turn the card into a PaymentMethod (Stripe does
				// not ask the bank yet), then hand its id to create-subscription-
				// intent, which checks the CAPTCHA before any charge or card check,
				// identically to the classic card element.
				var pmPromise = paymentElementSetup.elements.submit().then(function (checked) {
					if (checked.error) {
						setStatus(checked.error.message || __('Payment failed.', 'paywallproject'), true);
						setLoading(false);
						return null;
					}
					return stripe.createPaymentMethod({
						elements: paymentElementSetup.elements,
						params: { billing_details: billingDetails }
					}).then(function (result) {
						if (result.error || !result.paymentMethod) {
							setStatus((result.error && result.error.message) || __('Card was declined.', 'paywallproject'), true);
							setLoading(false);
							return null;
						}
						return result.paymentMethod.id;
					});
				});
				submitPromise = pmPromise.then(function (pmId) {
					if (!pmId) { return; }
					return submitToServer(pmId);
				});
			} else {
				// Classic card element: create payment method then submit.
				submitPromise = stripe.createPaymentMethod({
					type: 'card',
					card: card,
					billing_details: billingDetails
				}).then(function (pmResult) {
					if (pmResult.error) {
						setStatus(pmResult.error.message || __('Card was declined.', 'paywallproject'), true);
						setLoading(false);
						return;
					}
					return submitToServer(pmResult.paymentMethod.id);
				});
			}

			submitPromise.catch(function (err) {
				setStatus((err && err.message) || __('Network error.', 'paywallproject'), true);
				setLoading(false);
			});
		});
	}

	// Free-for-your-organization offer on the paid checkout.
	//
	// Nothing here runs until an address is typed, and nothing is shown unless
	// the server says that address qualifies. A buyer whose domain is not
	// listed sees the checkout exactly as it was — no extra step, no notice,
	// no change of any kind.
	var subscribeForm = document.getElementById('ppaccess-subscribe-form');
	if (subscribeForm &&
		subscribeForm.getAttribute('data-domain-offer') === '1' &&
		subscribeForm.getAttribute('data-logged-in') !== '1') {
		var domainEmail  = subscribeForm.querySelector('[name="email"]');
		var domainLevel  = subscribeForm.getAttribute('data-level') || '';
		var domainPanel  = null;
		var domainAsked  = '';
		// The address the visible offer belongs to. The offer sends a code to
		// this address and claims the level for it, so it must never outlive
		// the address still being in the email field.
		var domainOfferEmail = '';
		var domainHidden = [];

		// Someone who is not paying should not be asked to build a paid
		// account. Showing the offer puts the password, its hint and the
		// Continue button away, and choosing to pay brings them all back.
		var paidAccountFields = function () {
			var password = subscribeForm.querySelector('#ppaccess-password');
			return [
				subscribeForm.querySelector('[data-ppaccess-password-field]') ||
					(password ? password.closest('.ppaccess-form-field') : null),
				subscribeForm.querySelector('[data-ppaccess-account-hint]'),
				subscribeForm.querySelector('[data-ppaccess-account-continue]'),
				subscribeForm.querySelector('button[type=submit]')
			];
		};

		var domainObserver = null;

		var hidePaidAccountFields = function () {
			var password = subscribeForm.querySelector('#ppaccess-password');
			// Disabled as well as hidden: a hidden required field would block
			// submission, and nothing typed in it should be posted.
			if (password) {
				domainHidden.push({ el: password, disabled: password.disabled });
				password.disabled = true;
			}
			paidAccountFields().forEach(function (el) {
				if (el && !el.hidden) {
					domainHidden.push({ el: el, hidden: false });
					el.hidden = true;
				}
			});

			// The checkout runs its own account lookup on the same blur, and
			// reveals the password field when it answers. That answer can land
			// after this one, so keep the paid fields down for as long as the
			// offer is on screen rather than hiding them once and hoping.
			if (domainObserver || typeof MutationObserver === 'undefined') { return; }
			domainObserver = new MutationObserver(function () {
				if (!domainPanel) { return; }
				var pw = subscribeForm.querySelector('#ppaccess-password');
				if (pw && !pw.disabled) { pw.disabled = true; }
				paidAccountFields().forEach(function (el) {
					if (el && !el.hidden) { el.hidden = true; }
				});
			});
			domainObserver.observe(subscribeForm, {
				attributes: true,
				subtree: true,
				attributeFilter: ['hidden', 'disabled']
			});
		};

		var restorePaidAccountFields = function () {
			if (domainObserver) {
				domainObserver.disconnect();
				domainObserver = null;
			}
			domainHidden.forEach(function (entry) {
				if (Object.prototype.hasOwnProperty.call(entry, 'disabled')) {
					entry.el.disabled = entry.disabled;
				} else {
					entry.el.hidden = entry.hidden;
				}
			});
			domainHidden = [];
		};

		// Take the offer down and hand the checkout back exactly as it was.
		var closeDomainOffer = function () {
			if (!domainPanel) { return; }
			domainPanel.remove();
			domainPanel      = null;
			domainOfferEmail = '';
			restorePaidAccountFields();
		};

		var showDomainOffer = function (email) {
			if (domainPanel) { return; }
			domainOfferEmail = email;
			domainPanel = document.createElement('div');
			domainPanel.className = 'ppaccess-domain-offer';
			// The size is set here rather than left to the theme, which styles
			// checkout paragraphs large enough that this notice shouted.
			domainPanel.style.cssText =
				'margin:12px 0;padding:12px;border:1px solid #cbd5e1;border-radius:6px;' +
				'font-size:14px;line-height:1.5';
			domainPanel.innerHTML =
				'<p style="margin:0 0 4px;font-size:15px;font-weight:600">' +
				escHtml(__('You\'re eligible for free access', 'paywallproject')) + '</p>' +
				// Says nothing about where the address is from: it may be a
				// school, an employer, a membership or anything else the
				// publisher has an arrangement with.
				'<p style="margin:0 0 8px;font-size:14px" data-ppaccess-domain-intro>' +
				escHtml(__('This email address qualifies for this plan at no cost. To check that the address is yours, we\'ll send it a 6-digit code.', 'paywallproject')) + '</p>' +
				'<button type="button" class="ppaccess-button" data-ppaccess-domain-start>' +
				escHtml(__('Send the code to this email', 'paywallproject')) + '</button>' +
				'<div class="ppaccess-domain-result" role="status" aria-live="polite" style="margin-top:8px;font-size:14px"></div>' +
				'<p style="margin:8px 0 0;font-size:13px">' +
				'<button type="button" class="ppaccess-link-button" data-ppaccess-domain-pay>' +
				escHtml(__('No thanks, I will pay for this plan', 'paywallproject')) + '</button></p>';
			domainEmail.parentNode.insertBefore(domainPanel, domainEmail.nextSibling);
			hidePaidAccountFields();

			var result = domainPanel.querySelector('.ppaccess-domain-result');
			var intro  = domainPanel.querySelector('[data-ppaccess-domain-intro]');
			var say    = function (message) { if (result) { result.textContent = message; } };

			domainPanel.addEventListener('click', function (event) {
				var startBtn = event.target.closest('[data-ppaccess-domain-start]');
				var claimBtn = event.target.closest('[data-ppaccess-domain-claim]');
				var payBtn   = event.target.closest('[data-ppaccess-domain-pay]');

				// Back to the ordinary checkout, exactly as it was. The blur is
				// re-fired so the checkout's own account lookup decides what the
				// account step should show, rather than this code guessing.
				if (payBtn) {
					closeDomainOffer();
					if (domainEmail) { domainEmail.dispatchEvent(new Event('blur')); }
					return;
				}

				if (startBtn) {
					startBtn.disabled = true;
					say(__('Sending a code…', 'paywallproject'));
					postJSON('/public/free-registration/request-otp', { email: email })
						.then(function (res) {
							if (!res.ok) {
								startBtn.disabled = false;
								say((res.body && res.body.message) || __('Could not send a code.', 'paywallproject'));
								return;
							}
							startBtn.remove();
							if (intro) {
								/* translators: %s: email address */
								intro.textContent = sprintf(__('We sent a 6-digit code to %s. Enter it below and your free access starts right away.', 'paywallproject'), email);
							}
							var box = document.createElement('div');
							box.innerHTML =
								'<label for="ppaccess-domain-code" style="font-size:14px">' + escHtml(__('Enter your code', 'paywallproject')) + '</label> ' +
								'<input id="ppaccess-domain-code" type="text" inputmode="numeric" pattern="[0-9]{6}" ' +
								'maxlength="6" placeholder="123456" autocomplete="one-time-code"> ' +
								'<button type="button" class="ppaccess-button" data-ppaccess-domain-claim>' + escHtml(__('Activate free access', 'paywallproject')) + '</button>';
							domainPanel.insertBefore(box, result);
							say('');
						})
						.catch(function () { startBtn.disabled = false; say(__('Network error.', 'paywallproject')); });
					return;
				}

				if (claimBtn) {
					var codeField = domainPanel.querySelector('#ppaccess-domain-code');
					var code = ((codeField && codeField.value) || '').replace(/\D/g, '');
					if (code.length !== 6) { say(__('Please enter the 6-digit code.', 'paywallproject')); return; }
					if (!core.captcha.hasAnswer(cfg, subscribeForm)) { say(tickBoxMessage()); return; }
					claimBtn.disabled = true;
					say(__('Confirming…', 'paywallproject'));
					postJSON('/public/free-registration/verify-otp', { email: email, code: code })
						.then(function (res) {
							if (!res.ok) {
								claimBtn.disabled = false;
								say((res.body && res.body.message) || __('Incorrect code.', 'paywallproject'));
								return;
							}
							// The token ties the confirmed address to this browser;
							// the claim refuses a confirmation without it.
							var body = { level: domainLevel, email: email, otp_token: (res.body && res.body.otp_token) || '' };
							['first_name', 'last_name', 'phone', 'company'].forEach(function (name) {
								var field = subscribeForm.querySelector('[name="' + name + '"]');
								if (field && field.value) { body[name] = field.value; }
							});
							return addCaptcha(subscribeForm, body, 'ppaccess_claim_free')
								.then(function (withCaptcha) { return postJSON('/public/claim-free', withCaptcha); })
								.then(function (claimRes) {
									if (!claimRes.ok || !claimRes.body || claimRes.body.status !== 'succeeded') {
										claimBtn.disabled = false;
										say((claimRes.body && claimRes.body.message) || __('Could not activate.', 'paywallproject'));
										return;
									}
									say(__('Done. Redirecting…', 'paywallproject'));
									window.location = claimRes.body.redirect || window.location.href;
								});
						})
						.catch(function () { claimBtn.disabled = false; say(__('Network error.', 'paywallproject')); });
				}
			});
		};

		var checkDomainOffer = function () {
			var email = (domainEmail.value || '').trim();

			// An offer belongs to the address it was raised for. The moment the
			// field holds a different address the old offer is wrong — it would
			// mail the code to the previous address and create the account
			// there — so it comes down before anything else, whether or not the
			// new address turns out to qualify. Leaving it up on a "no" would
			// also strand the buyer: the password and Continue stay hidden.
			if (domainPanel && email !== domainOfferEmail) { closeDomainOffer(); }

			if (!email || email === domainAsked || !domainEmail.checkValidity()) { return; }
			domainAsked = email;
			postJSON('/public/domain-eligibility', { level: domainLevel, email: email })
				.then(function (res) {
					// A slow answer for an address the buyer has since replaced
					// must not raise an offer for it.
					if (email !== domainAsked) { return; }
					if (res.ok && res.body && res.body.eligible) { showDomainOffer(email); }
				})
				.catch(function () { /* Offer simply does not appear. */ });
		};

		if (domainEmail) {
			domainEmail.addEventListener('blur', checkDomainOffer);
			domainEmail.addEventListener('change', checkDomainOffer);
		}
	}

	var freeForm = document.getElementById('ppaccess-claim-free');
	if (freeForm) {
		initPostalEligibility(freeForm);
		var freeSubmit = freeForm.querySelector('button[type=submit]');
		var freeSubmitLabel = freeSubmit ? freeSubmit.textContent : '';
		var freeEmailField = freeForm.querySelector('[name=email]');

		// The code belongs to the address it was sent to. Once the reader edits
		// the email, the code field comes down and the next submit sends a new
		// code to the new address.
		var clearFreeCodeStep = function () {
			var row = freeForm.querySelector('[data-ppaccess-free-code]');
			if (!row) { return; }
			row.parentNode.removeChild(row);
			if (freeSubmit) { freeSubmit.textContent = freeSubmitLabel; }
			// A new address is checked again, so its widget comes back.
			var widget = freeForm.querySelector('.cf-turnstile, .g-recaptcha');
			if (widget) { widget.style.display = ''; }
			var box = freeForm.querySelector('.ppaccess-form-result');
			if (box) { box.classList.remove('success', 'error'); box.textContent = ''; }
		};
		if (freeEmailField) { freeEmailField.addEventListener('input', clearFreeCodeStep); }

		freeForm.addEventListener('submit', function (event) {
			event.preventDefault();
			var box = freeForm.querySelector('.ppaccess-form-result');
			var submit = freeSubmit;
			function setStatus(message, isError) {
				if (!box) { return; }
				box.classList.remove('success', 'error');
				if (isError) { box.classList.add('error'); }
				box.textContent = message;
			}
			var data = new FormData(freeForm);
			var body = { level: freeForm.getAttribute('data-level') || '' };
			// Send every field the form rendered (email, name, password, phone,
			// company, billing + shipping address) so the level's configured
			// fields all reach the claim endpoint.
			data.forEach(function (v, k) {
				if (v !== '' && v !== null && k !== 'otp_code') { body[k] = v; }
			});
			// Don't send the current (subscribe) page as the redirect — the
			// server decides where to land (the source article, or home), so
			// the user isn't bounced back onto the subscribe form.
			if (submit) { submit.disabled = true; }

			// An address that already has an account signs in instead. The
			// form is only hidden, so "Use a different email" brings it back.
			var showSignIn = function () {
				if (submit) { submit.disabled = false; }
				setStatus('', false);
				var step = showGateStep(freeForm, existingAccountLoginHtml(body.email || ''));
				var password = step.querySelector('[name=password]');
				if (password) { password.focus(); }
			};

			// A level can ask for proof of the address before the account is
			// created — always so for a plan limited to certain email domains.
			// The first submit sends a code and adds a field for it; the
			// second checks the code and claims. Other free plans claim on the
			// first submit as before.
			var domainRequired = freeForm.getAttribute('data-domain-required') === '1';
			var otpRequired = domainRequired || freeForm.getAttribute('data-otp-required') === '1';
			var codeField = freeForm.querySelector('[name=otp_code]');

			var sendCode = function () {
				return postJSON('/public/free-registration/request-otp', { email: body.email || '' })
					.then(function (otpRes) {
						if (submit) { submit.disabled = false; }
						if (!otpRes.ok) {
							setStatus((otpRes.body && otpRes.body.message) || __('Could not send a code to that address.', 'paywallproject'), true);
							return;
						}
						var row = document.createElement('div');
						row.className = 'ppaccess-form-field ppaccess-full';
						row.setAttribute('data-ppaccess-free-code', '1');
						row.innerHTML =
							'<label for="ppaccess-free-otp">' + escHtml(__('Enter your code', 'paywallproject')) + '</label>' +
							'<input id="ppaccess-free-otp" type="text" name="otp_code" inputmode="numeric" ' +
							'pattern="[0-9]{6}" maxlength="6" placeholder="123456" required autocomplete="one-time-code">';
						(freeForm.querySelector('.ppaccess-form-grid') || freeForm).appendChild(row);
						if (submit) { submit.textContent = __('Activate free access', 'paywallproject'); }
						/* translators: %s: email address */
						var sentTo = __('We sent a 6-digit code to %s.', 'paywallproject');
						setStatus(body.email ? sprintf(sentTo, body.email) : __('We sent a 6-digit code to your email.', 'paywallproject'), false);
						// Checked once already, and the code is the proof from here:
						// hide the widget so it does not ask again.
						var widget = freeForm.querySelector('.cf-turnstile, .g-recaptcha');
						if (widget) { widget.style.display = 'none'; }
						var input = row.querySelector('input');
						if (input) { input.focus(); }
					});
			};

			if (otpRequired && !codeField) {
				setStatus(__('Checking your email address…', 'paywallproject'), false);
				var precheck = domainRequired
					? postJSON('/public/domain-eligibility', { level: body.level, email: body.email || '' })
						.then(function (res) {
							if (!res.ok || !res.body || !res.body.eligible) {
								if (submit) { submit.disabled = false; }
								// The endpoint deliberately never says which of the two
								// it is, so that it cannot be used to discover which
								// addresses already have accounts here.
								setStatus(__('This plan is limited to specific organizations. Either this address is not one of them, or it already has an account — in which case please sign in.', 'paywallproject'), true);
								return;
							}
							return sendCode();
						})
					// No code for an address that already has an account: the
					// reader signs in instead. 'unknown' still sends one; the
					// claim then answers that the account exists.
					: checkFreeGateEmail(freeForm, body.email || '').then(function (account) {
						if (account === 'exists') { showSignIn(); return; }
						return sendCode();
					});
				precheck.catch(function () {
					if (submit) { submit.disabled = false; }
					setStatus(__('Network error.', 'paywallproject'), true);
				});
				return;
			}

			// With a code, the confirmed code is the proof; otherwise the
			// claim runs the CAPTCHA, so a box the reader must tick comes first.
			if (!otpRequired && !core.captcha.hasAnswer(cfg, freeForm)) {
				if (submit) { submit.disabled = false; }
				setStatus(tickBoxMessage(), true);
				return;
			}

			var claim = function () {
				if (body.otp_token) {
					return postJSON('/public/claim-free', body);
				}
				return addCaptcha(freeForm, body, 'ppaccess_claim_free').then(function (bodyWithCaptcha) {
					// A failed CAPTCHA offers an emailed code instead of a dead end.
					return postProtected(freeForm, '/public/claim-free', bodyWithCaptcha, {
						ready: function () { if (submit) { submit.disabled = false; } },
						busy: function () {
							if (submit) { submit.disabled = true; }
							setStatus(__('Activating…', 'paywallproject'), false);
						},
						say: setStatus
					});
				});
			};

			setStatus(__('Activating…', 'paywallproject'), false);
			var claimRequest = otpRequired
				? postJSON('/public/free-registration/verify-otp', {
					email: body.email || '',
					code: String(codeField.value || '').replace(/\D/g, '')
				}).then(function (res) {
					if (!res.ok || !res.body || !res.body.otp_token) {
						return { ok: false, body: (res.body || { message: __('Incorrect code.', 'paywallproject') }) };
					}
					// Ties the confirmed address to this browser: the claim
					// refuses a confirmation it is not holding the token for.
					body.otp_token = res.body.otp_token;
					return claim();
				})
				: claim();

			claimRequest.then(function (res) {
				if (!res.ok || !res.body || res.body.status !== 'succeeded') {
					if (res.body && res.body.code === 'ppaccess_email_exists') { showSignIn(); return; }
					core.captcha.reset(cfg, freeForm);
					setStatus((res.body && res.body.message) || __('Could not activate.', 'paywallproject'), true);
					if (submit) { submit.disabled = false; }
					return;
				}
				setStatus(__('Done. Redirecting…', 'paywallproject'), false);
				window.location = res.body.redirect || window.location.href;
			}).catch(function () {
				setStatus(__('Network error.', 'paywallproject'), true);
				if (submit) { submit.disabled = false; }
			});
		});
	}

	// Re-fetch a fresh nonce immediately before any account action so that
	// cached pages (where the baked-in nonce may be stale or belong to a
	// different session) never trigger rest_cookie_invalid_nonce.  This is
	// the same root problem that was solved for checkout via checkout_token;
	// for account actions (which require check_logged_in_with_nonce) we must
	// ensure the nonce matches the current logged-in session.
	function refreshNonceForAccountAction() {
		return fetch(
			(cfg.rest || '').replace(/\/$/, '') + '/public/nonce',
			{ method: 'GET', credentials: 'same-origin' }
		).then(function (r) {
			return r.ok ? r.json() : null;
		}).then(function (data) {
			if (data && data.nonce) { cfg.nonce = data.nonce; }
			if (data && data.account_token) { accountToken = data.account_token; }
		}).catch(function () { /* keep existing token/nonce as fallback */ });
	}

	function setBtnLoading(button, on, loadingText) {
		if (!button) { return; }
		button.disabled = on;
		if (on) {
			button.dataset.originalHtml = button.innerHTML;
			button.innerHTML = '<span class="ppaccess-btn-spinner" aria-hidden="true"></span>' + escHtml(loadingText || __('Processing…', 'paywallproject'));
			button.classList.add('ppaccess-button--loading');
		} else {
			button.classList.remove('ppaccess-button--loading');
			if (button.dataset.originalHtml) {
				button.innerHTML = button.dataset.originalHtml;
				delete button.dataset.originalHtml;
			}
		}
	}

	function openCancelModal(triggerBtn, name) {
		var accountEl = triggerBtn.closest('.ppaccess-account');
		var modal = accountEl ? accountEl.querySelector('[data-ppaccess-modal="' + (name || 'cancel') + '"]') : null;
		if (!modal) { return; }
		// One dialog confirms every add-on: a level (data-addon-id) or a
		// product (data-extra-order-id). Carry over whichever this one is.
		var addonId = triggerBtn.getAttribute('data-addon-id');
		var orderId = triggerBtn.getAttribute('data-extra-order-id');
		modal.querySelectorAll('[data-ppaccess-account-action]').forEach(function (confirm) {
			confirm.removeAttribute('data-addon-id');
			confirm.removeAttribute('data-extra-order-id');
			if (addonId) { confirm.setAttribute('data-addon-id', addonId); }
			if (orderId) { confirm.setAttribute('data-extra-order-id', orderId); }
		});
		modal.hidden = false;
		document.body.style.overflow = 'hidden';
		var focusBtn = modal.querySelector('.ppaccess-button--danger') || modal.querySelector('[data-ppaccess-modal-close]');
		if (focusBtn) { focusBtn.focus(); }
	}

	function closeAccountModals() {
		document.querySelectorAll('[data-ppaccess-modal]').forEach(function (m) { m.hidden = true; });
		document.body.style.overflow = '';
	}

	document.querySelectorAll('[data-ppaccess-account-action]').forEach(function (btn) {
		btn.addEventListener('click', function (e) {
			var action = btn.getAttribute('data-ppaccess-account-action');

			// Prevent anchor default navigation.
			if (btn.tagName === 'A') { e.preventDefault(); }

			// Copying the feed URL is purely client-side — no REST round-trip.
			if (action === 'copy-rss-feed') {
				var feedInput = document.getElementById('ppaccess-rss-feed-url');
				if (feedInput && navigator.clipboard) {
					navigator.clipboard.writeText(feedInput.value).then(function () {
						var original = btn.textContent;
						btn.textContent = __('Copied!', 'paywallproject');
						setTimeout(function () { btn.textContent = original; }, 1500);
					});
				}
				return;
			}

			var paths = {
				cancel: '/public/account/cancel',
				'cancel-addon': '/public/account/addons/cancel',
				'resume-addon': '/public/account/addons/resume',
				resume: '/public/account/resume',
				renew: '/public/account/resume',
				'billing-history': '/public/account/update-payment-method',
				'update-profile': '/public/account/update-profile',
				'update-shipping': '/public/account/update-shipping',
				'regenerate-rss-feed': '/public/account/rss-feed/regenerate'
			};
			if (!paths[action]) { return; }
			var path = paths[action];
			if (action === 'cancel-addon' && btn.getAttribute('data-extra-order-id')) {
				path = '/public/extras/cancel';
			}

			// Resume asks about add-ons set to end, when there are any.
			if (action === 'resume' && btn.getAttribute('data-ppaccess-confirmed') !== '1') {
				var resumeModal = btn.closest('.ppaccess-account');
				resumeModal = resumeModal ? resumeModal.querySelector('[data-ppaccess-modal="resume"]') : null;
				if (resumeModal) {
					openCancelModal(btn, 'resume');
					return;
				}
			}

			// Cancel requires explicit confirmation through the modal dialog.
			if (action === 'cancel' || action === 'cancel-addon') {
				if (btn.getAttribute('data-ppaccess-confirmed') !== '1') {
					openCancelModal(btn, action);
					return;
				}
				setBtnLoading(btn, true, __('Cancelling…', 'paywallproject'));
			}

			// Update-profile: collect fields from the account form.
			var payload = {};
			if (action === 'cancel-addon' && btn.getAttribute('data-extra-order-id')) {
				payload = { order_id: parseInt(btn.getAttribute('data-extra-order-id') || '0', 10) };
			} else if (action === 'cancel-addon' || action === 'resume-addon') {
				payload = { addon_id: parseInt(btn.getAttribute('data-addon-id') || '0', 10) };
			} else if (action === 'cancel') {
				var addonsBox = btn.closest('[data-ppaccess-modal]');
				addonsBox = addonsBox ? addonsBox.querySelector('[data-ppaccess-cancel-addons]') : null;
				if (addonsBox) { payload = { also_addons: !!addonsBox.checked }; }
			} else if (action === 'resume') {
				var keepBox = btn.closest('[data-ppaccess-modal]');
				keepBox = keepBox ? keepBox.querySelector('[data-ppaccess-resume-addons]') : null;
				if (keepBox) { payload = { also_addons: !!keepBox.checked }; }
			} else if (action === 'billing-history') {
				payload = { return_url: window.location.href };
			} else if (action === 'update-profile') {
				var accountEl = btn.closest('.ppaccess-account');
				['first_name', 'last_name', 'email', 'new_password', 'confirm_password'].forEach(function (field) {
					var input = accountEl ? accountEl.querySelector('[name="' + field + '"]') : null;
					if (input) { payload[field] = input.value; }
				});
			} else if (action === 'update-shipping') {
				var shipBox = btn.closest('[data-ppaccess-modal]');
				payload = { shipping: {} };
				['name', 'line1', 'line2', 'city', 'state', 'postal_code', 'country'].forEach(function (key) {
					var input = shipBox ? shipBox.querySelector('[name="ppaccess_ship_' + key + '"]') : null;
					if (input) { payload.shipping[key] = input.value; }
				});
			}

			// Profile saves show their progress on the button itself.
			if (action === 'update-profile' || action === 'update-shipping') {
				setBtnLoading(btn, true, __('Saving…', 'paywallproject'));
			}
			if (action === 'regenerate-rss-feed') {
				setBtnLoading(btn, true, __('Regenerating…', 'paywallproject'));
			}

			// Always fetch a fresh token before firing the account action so that
			// stale page-load nonces (e.g. from a CDN cache) don't cause a 403.
			refreshNonceForAccountAction().then(function () {
				return postJSONWithAccountToken(path, payload);
			}).then(function (res) {
				var accountEl = btn.closest('.ppaccess-account');
				var inDialog = btn.closest('[data-ppaccess-modal]');
				// Messages go in the dialog the button is in, or at the top of the page.
				var box = (inDialog && (action === 'update-profile' || action === 'update-shipping') && inDialog.querySelector('.ppaccess-form-result'))
					|| ( accountEl && ( accountEl.querySelector('[data-ppaccess-account-result]') || accountEl.querySelector('.ppaccess-form-result') ) );

				if (res.ok && res.body && res.body.url) {
					if (box) {
						box.textContent = __('Redirecting…', 'paywallproject');
						box.classList.remove('success', 'error');
						box.classList.add('success');
					}
					window.location = res.body.url;
					return;
				}
				if (res.ok) {
					if (action === 'resume' || action === 'renew' || action === 'cancel' || action === 'cancel-addon' || action === 'resume-addon') {
						window.location.reload();
						return;
					}
					if ((action === 'update-profile' || action === 'update-shipping') && inDialog) {
						// A profile dialog: the rows show the new values after a reload.
						window.location.reload();
						return;
					}
					if (action === 'update-profile') {
						// Clear the password fields after a successful save.
						['new_password', 'confirm_password'].forEach(function (field) {
							var input = accountEl ? accountEl.querySelector('[name="' + field + '"]') : null;
							if (input) { input.value = ''; }
						});
						// Confirm on the button itself, then revert after a moment.
						if (box) { box.textContent = ''; box.classList.remove('success', 'error'); }
						btn.classList.remove('ppaccess-button--loading');
						btn.classList.add('ppaccess-button--done');
						btn.innerHTML = escHtml(__('Done.', 'paywallproject'));
						setTimeout(function () {
							btn.classList.remove('ppaccess-button--done');
							setBtnLoading(btn, false);
						}, 1500);
						return;
					}
					if (action === 'regenerate-rss-feed') {
						var feedInput = document.getElementById('ppaccess-rss-feed-url');
						if (feedInput && res.body && res.body.feed_url) { feedInput.value = res.body.feed_url; }
						btn.classList.remove('ppaccess-button--loading');
						btn.classList.add('ppaccess-button--done');
						btn.innerHTML = escHtml(__('Done.', 'paywallproject'));
						setTimeout(function () {
							btn.classList.remove('ppaccess-button--done');
							setBtnLoading(btn, false);
						}, 1500);
						return;
					}
					if (box) {
						box.classList.remove('error');
						box.classList.add('success');
						box.textContent = __('Saved.', 'paywallproject');
					}
					return;
				}

				// Failure: close any open modal (a profile dialog stays open to fix
				// the field), restore the button, surface the message.
				if (!(inDialog && (action === 'update-profile' || action === 'update-shipping'))) { closeAccountModals(); }
				setBtnLoading(btn, false);
				if (box) {
					box.textContent = (res.body && res.body.message) || __('Failed.', 'paywallproject');
					box.classList.remove('success');
					box.classList.add('error');
				}
			}).catch(function () {
				closeAccountModals();
				setBtnLoading(btn, false);
				var accountEl = btn.closest('.ppaccess-account');
				var box = accountEl ? ( accountEl.querySelector('[data-ppaccess-account-result]') || accountEl.querySelector('.ppaccess-form-result') ) : null;
				if (box) {
					box.textContent = __('Network error. Please try again.', 'paywallproject');
					box.classList.remove('success');
					box.classList.add('error');
				}
			});
		});
	});

	// Profile photo: upload on file pick, remove on click. Uploads are multipart,
	// so they bypass postJSON but send the same account token header.
	document.querySelectorAll('[data-ppaccess-profile-photo]').forEach(function (wrap) {
		var input = wrap.querySelector('[data-ppaccess-photo-input]');
		var removeBtn = wrap.querySelector('[data-ppaccess-photo-remove]');
		var img = wrap.querySelector('.ppaccess-profile-photo-img');
		var initials = wrap.querySelector('.ppaccess-profile-photo-initials');
		var uploadLabel = wrap.querySelector('.ppaccess-profile-photo-upload');
		var labelUpload = wrap.querySelector('[data-ppaccess-photo-label-upload]');
		var labelChange = wrap.querySelector('[data-ppaccess-photo-label-change]');
		var errorBox = wrap.querySelector('.ppaccess-profile-photo-error');
		var maxBytes = 2 * 1024 * 1024;

		function showError(message) {
			if (!errorBox) { return; }
			errorBox.textContent = message || '';
			errorBox.hidden = !message;
		}

		function render(url) {
			var has = !!url;
			if (img) {
				if (has) { img.src = url; } else { img.removeAttribute('src'); }
				img.hidden = !has;
			}
			if (initials) { initials.hidden = has; }
			if (labelUpload) { labelUpload.hidden = has; }
			if (labelChange) { labelChange.hidden = !has; }
			if (removeBtn) { removeBtn.hidden = !has; }
		}

		function setBusy(on) {
			if (uploadLabel) { uploadLabel.classList.toggle('is-busy', on); }
			if (input) { input.disabled = on; }
			if (removeBtn) { removeBtn.disabled = on; }
		}

		if (input) {
			input.addEventListener('change', function () {
				var file = input.files && input.files[0];
				if (!file) { return; }
				showError('');
				if (file.size > maxBytes) {
					showError(__('Please choose an image under 2 MB.', 'paywallproject'));
					input.value = '';
					return;
				}
				var data = new FormData();
				data.append('photo', file);
				setBusy(true);
				refreshNonceForAccountAction().then(function () {
					var headers = {};
					if (accountToken) {
						headers['X-PPAccess-Account-Token'] = accountToken;
					} else {
						headers['X-WP-Nonce'] = cfg.nonce || '';
					}
					return fetch((cfg.rest || '').replace(/\/$/, '') + '/public/account/profile-photo', {
						method: 'POST',
						headers: headers,
						credentials: 'same-origin',
						body: data
					});
				}).then(function (response) {
					return response.json().catch(function () { return {}; }).then(function (body) {
						if (response.ok && body && body.url) {
							render(body.url);
						} else {
							showError((body && body.message) || __('The image could not be uploaded.', 'paywallproject'));
						}
					});
				}).catch(function () {
					showError(__('Network error. Please try again.', 'paywallproject'));
				}).then(function () {
					setBusy(false);
					input.value = '';
				});
			});
		}

		if (removeBtn) {
			removeBtn.addEventListener('click', function () {
				showError('');
				setBusy(true);
				refreshNonceForAccountAction().then(function () {
					return postJSONWithAccountToken('/public/account/profile-photo/remove', {});
				}).then(function (res) {
					if (res.ok) {
						render('');
					} else {
						showError((res.body && res.body.message) || __('The photo could not be removed.', 'paywallproject'));
					}
				}).catch(function () {
					showError(__('Network error. Please try again.', 'paywallproject'));
				}).then(function () {
					setBusy(false);
				});
			});
		}
	});

	document.querySelectorAll('[data-ppaccess-modal-close]').forEach(function (el) {
		el.addEventListener('click', function () { closeAccountModals(); });
	});

	// "Update" on a profile row opens its dialog.
	document.querySelectorAll('[data-ppaccess-open-modal]').forEach(function (el) {
		el.addEventListener('click', function () {
			var modal = document.querySelector('[data-ppaccess-modal="' + el.getAttribute('data-ppaccess-open-modal') + '"]');
			if (!modal) { return; }
			modal.hidden = false;
			document.body.style.overflow = 'hidden';
			var first = modal.querySelector('input');
			if (first) { first.focus(); }
		});
	});

	// Manage on a subscription opens its menu; a click anywhere else, a
	// choice in it, or Escape closes it.
	function closeMenus(except) {
		document.querySelectorAll('[data-ppaccess-menu]').forEach(function (menu) {
			if (menu === except) { return; }
			var list = menu.querySelector('.ppaccess-menu-list');
			var toggle = menu.querySelector('[data-ppaccess-menu-toggle]');
			if (list) { list.hidden = true; }
			if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
		});
	}
	document.querySelectorAll('[data-ppaccess-menu]').forEach(function (menu) {
		var toggle = menu.querySelector('[data-ppaccess-menu-toggle]');
		var list = menu.querySelector('.ppaccess-menu-list');
		if (!toggle || !list) { return; }
		toggle.addEventListener('click', function (e) {
			e.stopPropagation();
			var open = list.hidden;
			closeMenus(menu);
			list.hidden = !open;
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (open) {
				var first = list.querySelector('a, button');
				if (first) { first.focus(); }
			}
		});
		list.addEventListener('click', function () { closeMenus(); });
	});
	document.addEventListener('click', function (e) {
		if (!e.target.closest || !e.target.closest('[data-ppaccess-menu]')) { closeMenus(); }
	});
	document.addEventListener('keydown', function (e) {
		if ('Escape' === e.key) { closeMenus(); }
	});

	// My Account tabs: the tab row shows one section at a time.
	// The section is in the address (#billing), so links and reloads land on it.
	document.querySelectorAll('[data-ppaccess-account-tabs]').forEach(function (root) {
		var panels = Array.prototype.slice.call(root.querySelectorAll('[data-ppaccess-panel]'));
		if (panels.length < 2) { return; }
		var keys = panels.map(function (p) { return p.getAttribute('data-ppaccess-panel'); });
		// Older links (#ppaccess-add-ons, #ppaccess-billing) still land in the right place.
		var legacy = { 'ppaccess-add-ons': 'subscriptions', 'ppaccess-subscriptions': 'subscriptions', 'ppaccess-payment': 'subscriptions', 'ppaccess-billing': 'billing', 'ppaccess-orders': 'orders', 'ppaccess-gifts': 'gifts', 'ppaccess-profile': 'profile' };
		var main = root.querySelector('.ppaccess-account-main');
		// A short tab after a long one would make the browser pull the page
		// up to fit, so the page jumps. Hold only the room needed to stay
		// where the reader is scrolled, and give it back as they scroll up:
		// at the top of the page there's no extra space at all.
		var heldScroll = 0;
		function fitHeight() {
			if (!main) { return; }
			main.style.minHeight = '';
			var natural = main.offsetHeight;
			var docH = document.documentElement.scrollHeight;
			var need = Math.min(heldScroll, heldScroll + window.innerHeight - docH);
			if (need > 0) { main.style.minHeight = (natural + need) + 'px'; }
		}
		window.addEventListener('scroll', function () {
			if (!main || !main.style.minHeight) { return; }
			var y = window.scrollY || window.pageYOffset || 0;
			// Only ever give room back as the reader scrolls up.
			if (y < heldScroll) { heldScroll = y; fitHeight(); }
		}, { passive: true });
		function show(key, scroll, initial) {
			if (keys.indexOf(key) === -1) { key = keys[0]; }
			heldScroll = window.scrollY || window.pageYOffset || 0;
			panels.forEach(function (p) { p.hidden = p.getAttribute('data-ppaccess-panel') !== key; });
			if (scroll) {
				// A link further down the page (Billing history on the plan
				// card) is a jump the reader asked for: no room is held, the
				// page settles to its own height and the tab row comes into view.
				if (main) { main.style.minHeight = ''; }
			} else if (!initial) {
				fitHeight();
				// Reading the height may already have nudged the page; put it back.
				if ((window.scrollY || window.pageYOffset || 0) !== heldScroll) { window.scrollTo(0, heldScroll); }
			}
			root.querySelectorAll('[data-ppaccess-tab]').forEach(function (a) {
				if (a.getAttribute('data-ppaccess-tab') === key) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); }
			});
			// Switching tabs keeps the page where it is. A link further down
			// (Billing history on the plan card) brings the tab row back into
			// view only when it has scrolled off the top.
			if (scroll) {
				var nav = root.querySelector('.ppaccess-account-nav') || root;
				if (nav.getBoundingClientRect().top < 0) {
					nav.scrollIntoView({ block: 'start', behavior: 'smooth' });
				}
			}
		}
		function fromHash() {
			var hash = window.location.hash.replace(/^#/, '');
			return legacy[hash] || hash;
		}
		root.querySelectorAll('[data-ppaccess-tab], [data-ppaccess-tab-link]').forEach(function (a) {
			a.addEventListener('click', function (e) {
				e.preventDefault();
				var key = a.getAttribute('data-ppaccess-tab') || a.getAttribute('data-ppaccess-tab-link');
				if (window.history && window.history.pushState) { window.history.pushState(null, '', '#' + key); }
				show(key, a.hasAttribute('data-ppaccess-tab-link'));
			});
		});
		window.addEventListener('hashchange', function () { show(fromHash(), false); });
		window.addEventListener('popstate', function () { show(fromHash(), false); });
		// A notice from a form that reloaded the page (Group account:
		// member added) opens the tab it belongs to.
		var start = fromHash();
		if (keys.indexOf(start) === -1) {
			var notice = root.querySelector('[data-ppaccess-panel] [data-ppaccess-tab-notice]');
			if (notice) { start = notice.closest('[data-ppaccess-panel]').getAttribute('data-ppaccess-panel'); }
		}
		show(start, false, true);
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') { closeAccountModals(); }
	});

})();

// The failed-payment strip, on its own so nothing else on the page can stop it.
(function () {
	var KEY = 'ppaccess_pastdue_later';
	var DAY = 24 * 60 * 60 * 1000;
	function later() {
		try { return Date.now() - Number(window.localStorage.getItem(KEY) || 0) < DAY; } catch (e) { return false; }
	}
	function bind() {
		var strip = document.querySelector('[data-ppaccess-pastdue]');
		if (!strip) { return; }
		// "Not now" in the last day.
		if (later()) {
			strip.hidden = true;
			return;
		}
		// Printed from the footer by a theme without wp_body_open: to the top.
		if (strip.parentNode === document.body && document.body.firstElementChild !== strip) {
			document.body.insertBefore(strip, document.body.firstElementChild);
		}
		// Stays in view as the reader scrolls: once its place scrolls past
		// the top, it is pinned there and a spacer of its height holds the
		// place. Done here rather than with position: sticky, which themes
		// break by setting overflow on the body.
		var spacer = document.createElement('div');
		spacer.className = 'ppaccess-pastdue-spacer';
		spacer.hidden = true;
		strip.parentNode.insertBefore(spacer, strip);
		function offset() {
			var bar = document.getElementById('wpadminbar');
			return bar && 'fixed' === window.getComputedStyle(bar).position ? bar.offsetHeight : 0;
		}
		function pin() {
			var top = offset();
			var anchor = strip.classList.contains('is-pinned') ? spacer : strip;
			var pinned = anchor.getBoundingClientRect().top < top;
			if (pinned !== strip.classList.contains('is-pinned')) {
				spacer.style.height = strip.offsetHeight + 'px';
				spacer.hidden = !pinned;
				strip.classList.toggle('is-pinned', pinned);
			}
			strip.style.top = pinned ? top + 'px' : '';
		}
		window.addEventListener('scroll', pin, { passive: true });
		window.addEventListener('resize', pin);
		pin();
		var button = strip.querySelector('[data-ppaccess-pastdue-later]');
		if (button) {
			button.addEventListener('click', function () {
				strip.hidden = true;
				spacer.hidden = true;
				window.removeEventListener('scroll', pin);
				try { window.localStorage.setItem(KEY, String(Date.now())); } catch (e) { /* storage blocked */ }
			});
		}
	}
	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', bind);
	} else {
		bind();
	}
})();

// The promo bar: shown unless this reader closed this offer.
(function () {
	var KEY = 'ppaccess_promo_closed';
	function bind() {
		var bar = document.querySelector('[data-ppaccess-promo]');
		if (!bar) { return; }
		var offer = bar.getAttribute('data-ppaccess-promo') || '';
		// A cached page can outlast the bar's dates.
		var now = Date.now() / 1000;
		var starts = Number(bar.getAttribute('data-ppaccess-promo-starts') || 0);
		var ends = Number(bar.getAttribute('data-ppaccess-promo-ends') || 0);
		if ((starts && now < starts) || (ends && now >= ends)) { return; }
		var closed = '';
		try { closed = window.localStorage.getItem(KEY) || ''; } catch (e) { /* storage blocked */ }
		if (offer && closed === offer) { return; }
		// Printed from the footer by a theme without wp_body_open: to the top,
		// under the failed-payment strip if one is there.
		if (bar.parentNode === document.body) {
			var strip = document.querySelector('[data-ppaccess-pastdue]');
			var after = strip && strip.parentNode === document.body ? strip.nextSibling : document.body.firstChild;
			document.body.insertBefore(bar, after);
		}
		bar.hidden = false;
		var close = bar.querySelector('[data-ppaccess-promo-close]');
		if (close) {
			close.addEventListener('click', function () {
				bar.hidden = true;
				try { window.localStorage.setItem(KEY, offer); } catch (e) { /* storage blocked */ }
			});
		}
	}
	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', bind);
	} else {
		bind();
	}
})();
