/**
 * My Account "Newsletters" card.
 *
 * Loads the reader's choices after the page renders, then saves each
 * checkbox the moment it changes. Built with DOM methods and textContent
 * throughout: list and topic names come from Newsletter Glue, so they are
 * never treated as HTML.
 *
 * Reads its REST config from ppaccessFrontend, like the other account
 * scripts, so it only depends on that script having loaded first.
 */
(function () {
	'use strict';

	var cfg = window.ppaccessFrontend || {};
	var prefs = window.ppaccessNewsletterPrefs || {};
	var i18n = prefs.i18n || {};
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
			body: JSON.stringify(body || {})
		}).then(function (response) {
			return response.json().catch(function () { return {}; }).then(function (data) {
				return { ok: response.ok, body: data };
			});
		});
	}

	function setMessage(card, text, isError) {
		var box = card.querySelector('[data-ppaccess-newsletter-prefs-message]');
		if (!box) { return; }
		box.textContent = text || '';
		box.classList.toggle('is-error', !!isError);
	}

	function checkbox(id, label, checked, disabled) {
		var wrap = document.createElement('label');
		wrap.className = 'ppaccess-newsletter-prefs__option';
		wrap.setAttribute('for', id);
		var input = document.createElement('input');
		input.type = 'checkbox';
		input.id = id;
		input.checked = !!checked;
		input.disabled = !!disabled;
		var text = document.createElement('span');
		text.textContent = label;
		wrap.appendChild(input);
		wrap.appendChild(text);
		return { wrap: wrap, input: input };
	}

	function renderList(card, list) {
		var item = document.createElement('div');
		item.className = 'ppaccess-newsletter-prefs__list';
		item.setAttribute('data-list-id', list.id);

		var main = checkbox('ppaccess-nl-' + list.id, list.name, list.subscribed, false);
		main.wrap.classList.add('ppaccess-newsletter-prefs__option--list');
		item.appendChild(main.wrap);

		if (list.description) {
			var desc = document.createElement('p');
			desc.className = 'ppaccess-field-hint';
			desc.textContent = list.description;
			item.appendChild(desc);
		}
		if (list.blocked) {
			var blocked = document.createElement('p');
			blocked.className = 'ppaccess-field-hint is-error';
			blocked.textContent = i18n.blocked || '';
			item.appendChild(blocked);
		}

		var topicInputs = [];
		if (list.topics && list.topics.length) {
			var group = document.createElement('fieldset');
			group.className = 'ppaccess-newsletter-prefs__topics';
			var legend = document.createElement('legend');
			legend.className = 'screen-reader-text';
			legend.textContent = (i18n.topics || 'Topics') + ': ' + list.name;
			group.appendChild(legend);
			list.topics.forEach(function (topic) {
				// Topics belong to the newsletter, so they wait until the reader
				// is subscribed to it.
				var box = checkbox('ppaccess-nl-' + list.id + '-' + topic.id, topic.name, topic.subscribed, !list.subscribed);
				box.input.setAttribute('data-topic-id', topic.id);
				topicInputs.push(box.input);
				group.appendChild(box.wrap);
			});
			item.appendChild(group);
		}

		function save(topics) {
			var all = [main.input].concat(topicInputs);
			all.forEach(function (el) { el.disabled = true; });
			setMessage(card, i18n.saving || '', false);
			post('/public/account/newsletters/update', {
				list_id: list.id,
				subscribed: main.input.checked,
				topics: topics || {}
			}).then(function (res) {
				if (res.ok && res.body && res.body.list) {
					item.replaceWith(renderList(card, res.body.list));
					setMessage(card, res.body.list.notice || i18n.saved || '', false);
					return;
				}
				// Put the checkboxes back as they were; nothing changed.
				item.replaceWith(renderList(card, list));
				setMessage(card, (res.body && res.body.message) || i18n.saveFailed || '', true);
			}).catch(function () {
				item.replaceWith(renderList(card, list));
				setMessage(card, i18n.saveFailed || '', true);
			});
		}

		main.input.addEventListener('change', function () { save({}); });
		topicInputs.forEach(function (input) {
			input.addEventListener('change', function () {
				var topics = {};
				topics[input.getAttribute('data-topic-id')] = input.checked;
				save(topics);
			});
		});

		return item;
	}

	function load(card) {
		var container = card.querySelector('[data-ppaccess-newsletter-prefs-list]');
		if (!container) { return; }
		post('/public/account/newsletters', {}).then(function (res) {
			container.setAttribute('aria-busy', 'false');
			if (!res.ok || !res.body || !Array.isArray(res.body.lists)) {
				container.textContent = '';
				setMessage(card, (res.body && res.body.message) || i18n.loadFailed || '', true);
				return;
			}
			container.textContent = '';
			res.body.lists.forEach(function (list) {
				container.appendChild(renderList(card, list));
			});
		}).catch(function () {
			container.setAttribute('aria-busy', 'false');
			container.textContent = '';
			setMessage(card, i18n.loadFailed || '', true);
		});
	}

	function init() {
		document.querySelectorAll('[data-ppaccess-newsletter-prefs]').forEach(load);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
