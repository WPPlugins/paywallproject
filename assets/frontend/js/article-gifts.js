/**
 * Gift-article control: mints a single-use link for the current post.
 *
 * Reads its REST config from ppaccessFrontend (localized by FrontendAssets for
 * the main paywall script), so this file stays standalone and depends only on
 * that script having loaded first.
 */
(function () {
	'use strict';

	var cfg = window.ppaccessFrontend || {};
	// Strings go through wp.i18n (a script dependency).
	var __ = window.wp.i18n.__;
	var sprintf = window.wp.i18n.sprintf;
	var restBase = (cfg.rest || '').replace(/\/$/, '');

	function post(path, body) {
		var headers = { 'Content-Type': 'application/json' };
		if (cfg.account_token) {
			headers['X-PPAccess-Account-Token'] = cfg.account_token;
		} else if (cfg.nonce) {
			headers['X-WP-Nonce'] = cfg.nonce;
		}
		return fetch(restBase + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers,
			body: JSON.stringify(body)
		}).then(function (response) {
			return response.json().catch(function () { return {}; }).then(function (data) {
				return { ok: response.ok, body: data };
			});
		});
	}

	function setMessage(root, text, isError) {
		var box = root.querySelector('[data-ppaccess-agift-message]');
		if (!box) { return; }
		box.textContent = text || '';
		box.classList.toggle('is-error', !!isError);
	}

	function updateQuota(root, quota) {
		if (!quota) { return; }
		var label = root.querySelector('.ppaccess-agift-quota');
		if (label) {
			label.textContent = quota.remaining > 0
				/* translators: 1: gifts left, 2: monthly gift allowance */
				? sprintf(__('%1$d of %2$d gifts left this month', 'paywallproject'), quota.remaining, quota.quota)
				: __('No gifts left this month', 'paywallproject');
		}
		if (quota.remaining <= 0) {
			var trigger = root.querySelector('[data-ppaccess-agift-open]');
			if (trigger) { trigger.disabled = true; }
		}
	}

	function showLink(root, url) {
		var result = root.querySelector('[data-ppaccess-agift-result]');
		var field = root.querySelector('[data-ppaccess-agift-url]');
		if (!result || !field) { return; }
		field.value = url;
		result.hidden = false;
		field.focus();
		field.select();
	}

	function createGift(root, button) {
		var postId = parseInt(root.getAttribute('data-post-id'), 10) || 0;
		var emailField = root.querySelector('[data-ppaccess-agift-email]');
		var payload = { post_id: postId };
		if (emailField && emailField.value.trim()) {
			payload.recipient_email = emailField.value.trim();
		}

		button.disabled = true;
		setMessage(root, '');

		post('/public/article-gifts', payload).then(function (res) {
			button.disabled = false;
			if (!res.ok) {
				setMessage(root, (res.body && res.body.message) || __('Could not create the gift link.', 'paywallproject'), true);
				updateQuota(root, res.body && res.body.quota ? res.body : null);
				return;
			}
			showLink(root, res.body.url);
			updateQuota(root, res.body.quota);
			setMessage(
				root,
				res.body.emailed
					? __('Gift sent. The link is below if you want to share it yourself too.', 'paywallproject')
					: __('Gift link ready. It works once, for whoever opens it first.', 'paywallproject')
			);
			if (emailField) { emailField.value = ''; }
		}).catch(function () {
			button.disabled = false;
			setMessage(root, __('Network error. Please try again.', 'paywallproject'), true);
		});
	}

	function copyLink(root, button) {
		var field = root.querySelector('[data-ppaccess-agift-url]');
		if (!field || !field.value) { return; }
		field.focus();
		field.select();

		var done = function () {
			var original = button.textContent;
			button.textContent = __('Copied', 'paywallproject');
			setTimeout(function () { button.textContent = original; }, 2000);
		};

		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(field.value).then(done).catch(function () {
				setMessage(root, __('Press Ctrl/Cmd+C to copy the link.', 'paywallproject'), false);
			});
			return;
		}
		// Older browsers: the field is already selected, so nudge the reader.
		setMessage(root, __('Press Ctrl/Cmd+C to copy the link.', 'paywallproject'), false);
	}

	document.addEventListener('click', function (event) {
		var target = event.target;
		if (!target || !target.closest) { return; }

		var trigger = target.closest('[data-ppaccess-agift-open]');
		if (trigger) {
			var openRoot = trigger.closest('[data-ppaccess-agift-root]');
			var panel = openRoot ? openRoot.querySelector('[data-ppaccess-agift-panel]') : null;
			if (panel) {
				panel.hidden = !panel.hidden;
				if (!panel.hidden) {
					var email = panel.querySelector('[data-ppaccess-agift-email]');
					if (email) { email.focus(); }
				}
			}
			return;
		}

		var createBtn = target.closest('[data-ppaccess-agift-create]');
		if (createBtn) {
			var createRoot = createBtn.closest('[data-ppaccess-agift-root]');
			if (createRoot) { createGift(createRoot, createBtn); }
			return;
		}

		var copyBtn = target.closest('[data-ppaccess-agift-copy]');
		if (copyBtn) {
			var copyRoot = copyBtn.closest('[data-ppaccess-agift-root]');
			if (copyRoot) { copyLink(copyRoot, copyBtn); }
			return;
		}

		var revokeBtn = target.closest('[data-ppaccess-agift-revoke]');
		if (revokeBtn) {
			var giftId = parseInt(revokeBtn.getAttribute('data-gift-id'), 10) || 0;
			if (!giftId) { return; }
			revokeBtn.disabled = true;
			post('/public/article-gifts/revoke', { gift_id: giftId }).then(function (res) {
				if (res.ok) {
					window.location.reload();
					return;
				}
				revokeBtn.disabled = false;
				var row = revokeBtn.closest('[data-ppaccess-agift-row]');
				if (row) {
					var cell = row.querySelector('[data-ppaccess-agift-row-status]');
					if (cell) { cell.textContent = (res.body && res.body.message) || __('Could not revoke.', 'paywallproject'); }
				}
			}).catch(function () {
				revokeBtn.disabled = false;
			});
		}
	});
}());
