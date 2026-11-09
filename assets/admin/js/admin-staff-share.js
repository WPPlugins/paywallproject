/**
 * Staff "Share free link" control in wp-admin: creates a free link for an
 * article and copies it in the same click.
 *
 * Used in the post editor's "Share free link" box, and under a post list row
 * when staff click the row action (the form comes from the
 * #ppaccess-staff-share-template the list prints once). Config comes from
 * ppaccessStaffShare (StaffShareUi::enqueue).
 */
(function () {
	'use strict';

	var cfg = window.ppaccessStaffShare || {};
	var t = cfg.i18n || {};

	function setMessage(root, text, isError) {
		var box = root.querySelector('[data-ppaccess-staff-share-message]');
		if (!box) { return; }
		box.textContent = text || '';
		box.classList.toggle('is-error', !!isError);
	}

	function copy(field) {
		if (!field || !field.value) { return Promise.reject(new Error('empty')); }
		field.focus();
		field.select();
		if (navigator.clipboard && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(field.value);
		}
		return Promise.reject(new Error('no_clipboard'));
	}

	function create(root, button) {
		var postId = parseInt(root.getAttribute('data-post-id'), 10) || 0;
		var expiry = root.querySelector('[data-ppaccess-staff-share-expiry]');
		var maxField = root.querySelector('[data-ppaccess-staff-share-max]');
		var raw = maxField ? maxField.value.trim() : '';
		var maxOpens = 0;
		if (raw !== '') {
			if (!/^\d+$/.test(raw) || parseInt(raw, 10) < 1) {
				setMessage(root, t.maxOpens, true);
				return;
			}
			maxOpens = parseInt(raw, 10);
		}

		button.disabled = true;
		setMessage(root, '');
		fetch(cfg.rest, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce || '' },
			body: JSON.stringify({
				post_id: postId,
				expiry_days: expiry ? parseInt(expiry.value, 10) || 0 : 7,
				max_opens: maxOpens
			})
		}).then(function (response) {
			return response.json().catch(function () { return {}; }).then(function (body) {
				return { ok: response.ok, body: body };
			});
		}).then(function (res) {
			button.disabled = false;
			if (!res.ok || !res.body || !res.body.url) {
				setMessage(root, (res.body && res.body.message) || t.failed, true);
				return;
			}
			var result = root.querySelector('[data-ppaccess-staff-share-result]');
			var field = root.querySelector('[data-ppaccess-staff-share-url]');
			if (field) { field.value = res.body.url; }
			if (result) { result.hidden = false; }
			copy(field).then(function () {
				setMessage(root, t.copied);
			}).catch(function () {
				setMessage(root, t.ready + ' ' + t.copyHint);
			});
		}).catch(function () {
			button.disabled = false;
			setMessage(root, t.network, true);
		});
	}

	var ROW = 'ppaccess-staff-share-row';

	// The form row under a post list row, if it is open.
	function formRow(row) {
		var next = row.nextElementSibling;
		if (next && next.classList.contains('hidden')) { next = next.nextElementSibling; }
		return next && next.classList.contains(ROW) ? next : null;
	}

	function closeRow(row, trigger) {
		var open = formRow(row);
		if (!open) { return; }
		var spacer = open.previousElementSibling;
		if (spacer && spacer.classList.contains('hidden') && spacer.getAttribute('data-ppaccess-staff-share-spacer') !== null) {
			spacer.parentNode.removeChild(spacer);
		}
		open.parentNode.removeChild(open);
		if (trigger) {
			trigger.setAttribute('aria-expanded', 'false');
			trigger.focus();
		}
	}

	// Opens the form under the post's row, as Quick Edit does. A hidden spacer
	// row keeps the table's stripes in step.
	function openRow(trigger) {
		var row = trigger.closest('tr');
		var template = document.getElementById('ppaccess-staff-share-template');
		var postId = trigger.getAttribute('data-ppaccess-staff-share-row');
		if (!row || !template || !postId) { return false; }
		if (formRow(row)) {
			closeRow(row, trigger);
			return true;
		}
		var html = template.innerHTML.split(cfg.placeholder || '__PPACCESS_POST__').join(postId);
		var spacer = document.createElement('tr');
		spacer.className = 'hidden';
		spacer.setAttribute('data-ppaccess-staff-share-spacer', '');
		var tr = document.createElement('tr');
		tr.className = ROW + ' inline-edit-row';
		var td = document.createElement('td');
		td.colSpan = row.cells.length || 1;
		td.innerHTML = html;
		tr.appendChild(td);
		row.parentNode.insertBefore(spacer, row.nextSibling);
		row.parentNode.insertBefore(tr, spacer.nextSibling);
		trigger.setAttribute('aria-expanded', 'true');
		var first = tr.querySelector('select, input');
		if (first) { first.focus(); }
		return true;
	}

	document.addEventListener('click', function (event) {
		var target = event.target;
		if (!target || !target.closest) { return; }
		var trigger = target.closest('[data-ppaccess-staff-share-row]');
		if (trigger) {
			// Without the template (scripts off), the link opens the editor box.
			if (openRow(trigger)) { event.preventDefault(); }
			return;
		}
		var root = target.closest('[data-ppaccess-staff-share-root]');
		if (!root) { return; }

		if (target.closest('[data-ppaccess-staff-share-close]')) {
			event.preventDefault();
			var formTr = root.closest('tr');
			var postRow = formTr ? formTr.previousElementSibling : null;
			if (postRow && postRow.classList.contains('hidden')) { postRow = postRow.previousElementSibling; }
			if (postRow) {
				closeRow(postRow, postRow.querySelector('[data-ppaccess-staff-share-row]'));
			}
			return;
		}
		var createBtn = target.closest('[data-ppaccess-staff-share-create]');
		if (createBtn) {
			event.preventDefault();
			create(root, createBtn);
			return;
		}
		var copyBtn = target.closest('[data-ppaccess-staff-share-copy]');
		if (copyBtn) {
			event.preventDefault();
			var field = root.querySelector('[data-ppaccess-staff-share-url]');
			copy(field).then(function () {
				var original = copyBtn.textContent;
				copyBtn.textContent = t.copyDone;
				setTimeout(function () { copyBtn.textContent = original; }, 2000);
			}).catch(function () {
				setMessage(root, t.copyHint);
			});
		}
	});
}());
