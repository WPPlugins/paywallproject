(function () {
	'use strict';

	function moveNotices() {
		var area = document.querySelector('.ppaccess-admin-notice-area');
		if (!area) {
			return;
		}
		var notices = document.querySelectorAll('#wpbody-content > .notice, #wpbody-content > .updated, #wpbody-content > .error');
		notices.forEach(function (notice) {
			area.appendChild(notice);
		});
	}

	function fallbackCopyText(text, onSuccess, onError) {
		var tmp = document.createElement('textarea');
		tmp.value = text;
		tmp.setAttribute('readonly', 'readonly');
		tmp.style.position = 'fixed';
		tmp.style.top = '-9999px';
		document.body.appendChild(tmp);
		tmp.select();
		try {
			document.execCommand('copy');
			onSuccess();
		} catch (err) {
			onError(err);
		} finally {
			tmp.remove();
		}
	}

	function copyText(text, onSuccess, onError) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(onSuccess).catch(function () {
				fallbackCopyText(text, onSuccess, onError);
			});
			return;
		}

		fallbackCopyText(text, onSuccess, onError);
	}

	function bindCopyLinks() {
		document.querySelectorAll('[data-ppaccess-copy-link]').forEach(function (button) {
			button.addEventListener('click', function () {
				var wrap = button.closest('.ppaccess-direct-link-cell');
				var input = wrap ? wrap.querySelector('[data-ppaccess-direct-link]') : null;
				var text = input ? input.value : '';
				if (!text) {
					return;
				}
				var copyLabel = button.getAttribute('data-copy-label') || 'Copy link';
				var copiedLabel = button.getAttribute('data-copied-label') || 'Copied';
				copyText(text, function () {
					button.textContent = copiedLabel;
					window.clearTimeout(button._ppaccessCopyTimer);
					button._ppaccessCopyTimer = window.setTimeout(function () {
						button.textContent = copyLabel;
					}, 1600);
				}, function () {
					if (input) {
						input.focus();
						input.select();
					}
				});
			});
		});
	}

	function init() {
		moveNotices();
		bindCopyLinks();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
