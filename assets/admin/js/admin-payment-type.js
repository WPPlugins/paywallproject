(function () {
	'use strict';

	function show(list, on) {
		list.forEach(function (el) { el.style.display = on ? '' : 'none'; });
	}

	function applyToggle() {
		var select = document.querySelector('[data-ppaccess-payment-type]');
		if (!select) { return; }
		var customBilling = document.querySelector('[data-ppaccess-custom-billing]');

		var pricedRows   = document.querySelectorAll('[data-ppaccess-priced-row]');   // fixed price + currency
		var freeRows     = document.querySelectorAll('[data-ppaccess-free-only]');
		var intervalRows = document.querySelectorAll('[data-ppaccess-interval-row]'); // billing interval
		var lengthRows   = document.querySelectorAll('[data-ppaccess-length-row]');   // one-time access length
		var customRows   = document.querySelectorAll('[data-ppaccess-custom-only]');
		var recurringRows = document.querySelectorAll('[data-ppaccess-recurring-only]'); // trial (pure recurring)

		function update() {
			var v = select.value;
			var isCustom = v === 'custom_amount';
			var billing = (isCustom && customBilling) ? customBilling.value : 'one_time';
			var effRecurring = v === 'recurring' || (isCustom && billing === 'recurring');

			// Fixed price + currency only apply to the non-custom paid types;
			// custom levels charge a buyer-entered amount in the site currency.
			show(pricedRows, v === 'one_time' || v === 'recurring');
			show(freeRows, v === 'free');
			// Billing interval shows for any recurring billing (incl. custom recurring).
			show(intervalRows, effRecurring);
			// Access length only applies to a fixed one-time payment; custom
			// one-time donations grant lifetime access (no length field).
			show(lengthRows, v === 'one_time');
			show(customRows, isCustom);
			// Trials are only offered on pure recurring levels.
			show(recurringRows, v === 'recurring');
		}

		select.addEventListener('change', update);
		if (customBilling) { customBilling.addEventListener('change', update); }
		update();
	}

	function applySubscriptionLength() {
		var mode  = document.querySelector('[data-ppaccess-length-mode]');
		if (!mode) { return; }
		var count = document.querySelector('[data-ppaccess-length-count]');
		var unit  = document.querySelector('[data-ppaccess-length-unit]');

		function sync() {
			var limited = mode.value === 'limited';
			if (count) { count.style.display = limited ? '' : 'none'; }
			if (unit)  { unit.style.display  = limited ? '' : 'none'; }
		}
		mode.addEventListener('change', sync);
		sync();
	}

	function applyFreeDuration() {
		var mode  = document.querySelector('[data-ppaccess-free-length-mode]');
		if (!mode) { return; }
		var count = document.querySelector('[data-ppaccess-free-length-count]');
		var unit  = document.querySelector('[data-ppaccess-free-length-unit]');

		function sync() {
			var limited = mode.value === 'limited';
			if (count) { count.style.display = limited ? '' : 'none'; }
			if (unit)  { unit.style.display  = limited ? '' : 'none'; }
		}
		mode.addEventListener('change', sync);
		sync();
	}

	function applyTrial() {
		var toggle = document.querySelector('[data-ppaccess-trial-toggle]');
		var fields = document.querySelector('[data-ppaccess-trial-fields]');
		var typeSelect = document.querySelector('[data-ppaccess-trial-type]');
		if (!toggle || !fields) { return; }

		function syncEnabled() {
			fields.style.display = toggle.checked ? '' : 'none';
		}
		function syncType() {
			if (!typeSelect) { return; }
			var v = typeSelect.value;
			document.querySelectorAll('[data-ppaccess-trial-pane]').forEach(function (pane) {
				var active = pane.getAttribute('data-ppaccess-trial-pane') === v;
				pane.style.display = active ? '' : 'none';
				// Disable inputs in inactive panes so duplicate-named fields
				// (e.g. trial_period_count appears in both paid_delay and
				// paid_discount panes) don't both submit and clobber each other.
				pane.querySelectorAll('input, select, textarea').forEach(function (el) {
					el.disabled = !active;
				});
			});
		}
		toggle.addEventListener('change', syncEnabled);
		if (typeSelect) { typeSelect.addEventListener('change', syncType); }
		syncEnabled();
		syncType();
	}

	function init() {
		applyToggle();
		applySubscriptionLength();
		applyFreeDuration();
		applyTrial();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
