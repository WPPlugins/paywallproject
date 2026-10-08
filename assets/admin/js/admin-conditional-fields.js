(function () {
	'use strict';

	function applyConditionals() {
		var triggers = document.querySelectorAll('[data-ppaccess-toggle]');
		triggers.forEach(function (trigger) {
			var target = document.querySelector(trigger.getAttribute('data-ppaccess-toggle'));
			if (!target) {
				return;
			}
			var sync = function () {
				var on = trigger.type === 'checkbox' ? trigger.checked : !!trigger.value;
				target.style.display = on ? '' : 'none';
			};
			trigger.addEventListener('change', sync);
			sync();
		});
	}

	function applyValueConditionals() {
		var targets = document.querySelectorAll(
			'[data-ppaccess-show-when-name][data-ppaccess-show-when-value]'
		);
		targets.forEach(function (target) {
			var fieldName = target.getAttribute('data-ppaccess-show-when-name');
			var expected = target.getAttribute('data-ppaccess-show-when-value');
			var inputs = Array.prototype.slice.call(document.getElementsByName(fieldName || ''));
			if (!inputs.length) {
				return;
			}

			var sync = function () {
				var visible = inputs.some(function (input) {
					if (input.type === 'radio' || input.type === 'checkbox') {
						return input.checked && input.value === expected;
					}
					return input.value === expected;
				});

				target.style.display = visible ? '' : 'none';
			};

			inputs.forEach(function (input) {
				input.addEventListener('change', sync);
			});
			sync();
		});
	}

	function init() {
		applyConditionals();
		applyValueConditionals();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
