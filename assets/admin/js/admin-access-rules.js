(function () {
	'use strict';

	function init(scope) {
		var table = scope.querySelector('[data-rules-table]');
		if (!table) { return; }
		var body = table.querySelector('[data-rules-body]');
		var template = scope.querySelector('[data-rules-template]');
		var addBtn = scope.querySelector('[data-rules-add]');
		var form = table.closest('form');
		var addon = form ? form.querySelector('input[name="addon"]') : null;

		function allowEmpty() {
			return table.hasAttribute('data-rules-allow-empty') || !!(addon && addon.checked);
		}

		function nextIndex() {
			var i = 0;
			body.querySelectorAll('[data-rules-row]').forEach(function (row) {
				row.querySelectorAll('select, input').forEach(function (field) {
					var m = (field.name || '').match(/(?:access_rules|content_restrictions)\[(\d+)\]/);
					if (m) { i = Math.max(i, parseInt(m[1], 10) + 1); }
				});
			});
			return i;
		}

		function syncTaxonomy(row) {
			var termSelect = row.querySelector('[data-rule-term]');
			var hidden = row.querySelector('[data-rule-taxonomy]');
			if (!termSelect || !hidden) { return; }
			var opt = termSelect.options[termSelect.selectedIndex];
			hidden.value = (opt && opt.dataset && opt.dataset.tax) ? opt.dataset.tax : '';
		}

		function refreshTermOptions(row) {
			var pt = row.querySelector('[data-rule-post-type]');
			var termSelect = row.querySelector('[data-rule-term]');
			if (!pt || !termSelect) { return; }
			Array.from(termSelect.querySelectorAll('optgroup')).forEach(function (og) {
				og.style.display = '';
			});
			// Show only optgroups whose taxonomy is bound to this post type. The PHP-rendered options
			// are global; the visibility filter is best-effort.
			syncTaxonomy(row);
		}

		function syncAllowed(row) {
			var mode  = row.querySelector('[data-allowed-mode]');
			var count = row.querySelector('[data-allowed-count]');
			var hidden = row.querySelector('[data-allowed-value]');
			if (!hidden) { return; }
			if (!mode) {
				// Restrictions table on Settings page uses a plain int input; nothing to sync.
				return;
			}
			if (mode.value === 'unlimited') {
				hidden.value = '-1';
				if (count) { count.style.display = 'none'; }
			} else {
				if (count) {
					count.style.display = '';
					var n = parseInt(count.value, 10);
					if (isNaN(n) || n < 0) { n = 1; }
					hidden.value = String(n);
				} else {
					hidden.value = '1';
				}
			}
		}

		function bindRow(row) {
			row.querySelector('[data-rules-remove]')?.addEventListener('click', function () {
				if (allowEmpty() || body.querySelectorAll('[data-rules-row]').length > 1) {
					row.remove();
				} else {
					var inputs = row.querySelectorAll('select, input');
					inputs.forEach(function (i) {
						if (i.tagName === 'SELECT') {
							i.selectedIndex = 0;
						} else {
							i.value = '';
						}
					});
					syncTaxonomy(row);
					syncAllowed(row);
				}
			});
			var termSelect = row.querySelector('[data-rule-term]');
			if (termSelect) {
				termSelect.addEventListener('change', function () { syncTaxonomy(row); });
			}
			var pt = row.querySelector('[data-rule-post-type]');
			if (pt) {
				pt.addEventListener('change', function () { refreshTermOptions(row); });
			}
			var allowedMode = row.querySelector('[data-allowed-mode]');
			if (allowedMode) {
				allowedMode.addEventListener('change', function () { syncAllowed(row); });
			}
			var allowedCount = row.querySelector('[data-allowed-count]');
			if (allowedCount) {
				allowedCount.addEventListener('input', function () { syncAllowed(row); });
			}
			syncTaxonomy(row);
			syncAllowed(row);
		}

		body.querySelectorAll('[data-rules-row]').forEach(bindRow);

		if (addon) {
			// An add-on starts with no rules, so the prefilled open-posts row goes
			// when the box is ticked. A row the admin changed is theirs and stays.
			body.addEventListener('change', function (event) {
				var row = event.target.closest('[data-rules-row]');
				if (row) { row.removeAttribute('data-rules-prefilled'); }
			});
			addon.addEventListener('change', function () {
				if (addon.checked) {
					body.querySelectorAll('[data-rules-prefilled]').forEach(function (row) { row.remove(); });
				} else if (!body.querySelector('[data-rules-row]') && addBtn) {
					addBtn.click();
				}
			});
		}

		if (addBtn && template) {
			addBtn.addEventListener('click', function () {
				var html = template.innerHTML.replace(/__INDEX__/g, String(nextIndex()));
				var wrap = document.createElement('tbody');
				wrap.innerHTML = html.trim();
				var row = wrap.firstElementChild;
				body.appendChild(row);
				bindRow(row);
			});
		}
	}

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.ppaccess-access-rules, .ppaccess-restrictions').forEach(function (scope) {
			init(scope);
		});
	});
})();
