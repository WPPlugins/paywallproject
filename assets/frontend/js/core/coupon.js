(function () {
	'use strict';

	window.ppaccessCore = window.ppaccessCore || {};

	window.ppaccessCore.coupon = {
		normalizeCode: function (code) {
			return (code || '').trim().toUpperCase();
		},

		discountedAmountCents: function (coupon, amountCents, currency) {
			var type = coupon && coupon.type ? String(coupon.type) : 'percent';
			var value = coupon && coupon.value ? parseFloat(coupon.value) : 0;
			var discount = 0;
			if (type === 'fixed') {
				var couponCurrency = coupon && coupon.currency ? String(coupon.currency).toUpperCase() : '';
				if (couponCurrency && couponCurrency !== String(currency || '').toUpperCase()) {
					return amountCents;
				}
				discount = Math.round(Math.max(0, value) * 100);
			} else {
				discount = Math.round(amountCents * (Math.min(100, Math.max(0, value)) / 100));
			}
			return Math.max(0, amountCents - discount);
		}
	};
})();
