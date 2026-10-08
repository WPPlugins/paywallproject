(function () {
	'use strict';

	window.ppaccessCore = window.ppaccessCore || {};

	window.ppaccessCore.money = {
		format: function (formatConfig, cents, currency) {
			var amount = Math.max(0, parseInt(cents || 0, 10)) / 100;
			var normalizedCurrency = String(currency || 'usd').toUpperCase();
			var format = formatConfig || {};
			var decimals = parseInt(format.decimals, 10);
			if (isNaN(decimals)) {
				decimals = 2;
			}
			decimals = Math.max(0, Math.min(6, decimals));

			var parts = amount.toFixed(decimals).split('.');
			var thousand = typeof format.thousand_separator === 'string' ? format.thousand_separator : ',';
			var decimal = typeof format.decimal_separator === 'string' && format.decimal_separator !== '' ? format.decimal_separator : '.';
			if (thousand !== '') {
				parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousand);
			}
			var number = decimals > 0 ? parts[0] + decimal + parts[1] : parts[0];
			var symbols = format.symbols || {};
			var symbol = symbols[normalizedCurrency] || normalizedCurrency;

			switch (format.position) {
				case 'right':
					return number + symbol;
				case 'left_space':
					return symbol + ' ' + number;
				case 'right_space':
					return number + ' ' + symbol;
				default:
					return symbol + number;
			}
		}
	};
})();
