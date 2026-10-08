(function () {
	'use strict';

	function applyCheckoutMode() {
		var checked = document.querySelector('input[name="stripe_checkout_mode"]:checked');
		var inlineOptions = document.querySelector('[data-ppaccess-inline-checkout-options]');
		var redirectNote = document.querySelector('[data-ppaccess-redirect-checkout-note]');
		var isInline = checked && checked.value === 'inline';

		if (inlineOptions) {
			inlineOptions.style.display = isInline ? '' : 'none';
		}

		if (redirectNote) {
			redirectNote.style.display = isInline ? 'none' : '';
		}
	}

	function bindCheckoutMode() {
		document.querySelectorAll('input[name="stripe_checkout_mode"]').forEach(function (input) {
			input.addEventListener('change', applyCheckoutMode);
		});
		applyCheckoutMode();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', bindCheckoutMode);
	} else {
		bindCheckoutMode();
	}
})();
