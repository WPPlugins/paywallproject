/**
 * PPAccess restriction resolver.
 *
 * Server ships full content (hidden via inline visibility:hidden CSS for
 * non-subscribers), this script reads viewed_content from localStorage, asks
 * the REST endpoint for a
	 * decision, then either reveals the container or replaces it with the paywall prompt.
	 *
	 * Two layouts are supported:
	 *   - inline: paywall prompt replaces the article container (default).
	 *   - modal:  paywall prompt mounts in a fixed-position overlay; the article stays
 *             visible behind the modal and JS locks page scroll.
 *
 * @package PaywallProjectAccess
 */
(function () {
	'use strict';

	var cfg = window.ppaccessResolver || {};
	if (!cfg.rest_url) { return; }

	// Refresh nonce on load so cached pages don't send a stale one.
	// Only needed for logged-in users; anonymous requests skip the nonce anyway.
	// resolve() waits for this: the server treats a cookie-authenticated request
	// with a stale nonce as logged out (CSRF protection), so a member must send
	// a nonce that matches their session.
	var nonceReady = Promise.resolve();
	if (document.body && document.body.classList.contains('logged-in') && cfg.nonce) {
		var nonceBase = cfg.rest_url.replace(/\/public\/.*$/, '');
		nonceReady = fetch(nonceBase + '/public/nonce', { method: 'GET', credentials: 'same-origin' })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (d) { if (d && d.nonce) { cfg.nonce = d.nonce; } })
			.catch(function () {});
	}

	var STORAGE_KEY = 'ppaccess_viewed_content';

	function getPostIdFromBody() {
		var body = document.body;
		if (!body) { return null; }
		var classes = body.className.split(/\s+/);
		for (var i = 0; i < classes.length; i++) {
			var cls = classes[i];
			if (cls.indexOf('postid-') === 0) {
				var pid = parseInt(cls.substring(7), 10);
				if (pid > 0) { return pid; }
			}
			if (cls.indexOf('page-id-') === 0) {
				var pageId = parseInt(cls.substring(8), 10);
				if (pageId > 0) { return pageId; }
			}
		}
		return null;
	}

	function getViewedContent() {
		try {
			var raw = localStorage.getItem(STORAGE_KEY);
			if (raw) { return JSON.parse(raw) || {}; }
		} catch (e) { /* unavailable / corrupt */ }
		return {};
	}

	function saveViewedContent(content) {
		try { localStorage.setItem(STORAGE_KEY, JSON.stringify(content || {})); }
		catch (e) { /* unavailable */ }
	}

	function cleanExpired(content) {
		var now = Math.floor(Date.now() / 1000);
		var changed = false;
		for (var pt in content) {
			if (!Object.prototype.hasOwnProperty.call(content, pt)) { continue; }
			var bucket = content[pt];
			for (var pid in bucket) {
				if (Object.prototype.hasOwnProperty.call(bucket, pid) && bucket[pid] < now) {
					delete bucket[pid];
					changed = true;
				}
			}
			if (Object.keys(bucket).length === 0) {
				delete content[pt];
				changed = true;
			}
		}
		if (changed) { saveViewedContent(content); }
		return content;
	}

	function getContainers() {
		var body = document.body;
		var selector;
		if (body && body.className.indexOf('page-id-') !== -1) {
			selector = cfg.page_container || '';
		} else {
			selector = cfg.post_container || '';
		}
		if (!selector) { return []; }
		var selectors = selector.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
		var nodes = [];
		selectors.forEach(function (sel) {
			var found = document.querySelectorAll(sel);
			// A theme can match more than one selector with the same element
			// (a post content block inside an <article>); handle each once.
			for (var i = 0; i < found.length; i++) { if (nodes.indexOf(found[i]) === -1) { nodes.push(found[i]); } }
		});
		return nodes;
	}

	// Trim a node's children to a remaining word budget, mirroring the server's
	// truncate_to_lead_in so the teaser matches and doesn't shift on load. Text
	// nodes consume the budget; the node it runs out on is cut at a word boundary
	// and everything after is removed. remaining is a one-element array (by ref).
	function truncateNodeToWords(node, remaining) {
		var children = Array.prototype.slice.call(node.childNodes);
		for (var i = 0; i < children.length; i++) {
			var child = children[i];
			if (remaining[0] <= 0) { node.removeChild(child); continue; }
			if (child.nodeType === 3) { // text node
				var words = (child.textContent || '').split(/\s+/).filter(Boolean);
				if (words.length <= remaining[0]) {
					remaining[0] -= words.length;
				} else {
					child.textContent = words.slice(0, remaining[0]).join(' ') + '…';
					remaining[0] = 0;
				}
			} else if (child.nodeType === 1) { // element
				truncateNodeToWords(child, remaining);
			}
		}
	}

	function leadInHtml(container, n) {
		if (!n || n <= 0) { return ''; }
		var clone = container.cloneNode(true);
		var printBar = clone.querySelector('[data-ppaccess-print-bar]');
		if (printBar) { printBar.remove(); }
		truncateNodeToWords(clone, [n]);
		return clone.innerHTML;
	}

	function reveal(containers) {
		containers.forEach(function (c) { c.style.visibility = 'visible'; });
	}

	// Assign HTML and re-run any <script> tags it contains. innerHTML never
	// executes injected scripts, so inline initializers delivered in
	// full_content (map tokens, data-table setup, embeds) would otherwise stay
	// dead — leaving loading skeletons and "x is not defined" errors. Cloning
	// each script into a fresh element makes the browser execute it in order.
	function setHtmlWithScripts(container, html) {
		container.innerHTML = html;
		var scripts = container.querySelectorAll('script');
		for (var i = 0; i < scripts.length; i++) {
			var old = scripts[i];
			var s = document.createElement('script');
			for (var j = 0; j < old.attributes.length; j++) {
				s.setAttribute(old.attributes[j].name, old.attributes[j].value);
			}
			s.text = old.textContent || '';
			old.parentNode.replaceChild(s, old);
		}
	}

	function isSlideupPaywall(paywallHtml) {
		return paywallHtml.indexOf('ppaccess-paywall--slideup') !== -1;
	}

	function showInlinePaywall(containers, paywallHtml) {
		var leadCount = parseInt(cfg.lead_in_words, 10);
		if (isNaN(leadCount)) { leadCount = 75; }
		var fade      = cfg.fade_color || '#ffffff';
		containers.forEach(function (c, idx) {
			if (containers.length > 1 && idx > 0) {
				c.innerHTML = '';
			} else {
				var leadHtml = leadInHtml(c, leadCount);
				// Wrap lead-in so a gradient overlay can fade the last paragraph
				// into the page background. Color is admin-configurable so it
				// matches the theme — important for sites with off-white or
				// dark backgrounds.
				var wrapped = leadHtml
					? '<div class="ppaccess-paywall-leadin" style="--ppaccess-fade-color:' + fade + '">' + leadHtml + '</div>'
					: '';
					c.innerHTML = wrapped + paywallHtml;
			}
			c.style.visibility = 'visible';
		});
	}

	function showSlideupPaywall(containers, paywallHtml) {
		// Bottom-sheet pattern: article stays behind the locked offer.
		reveal(containers);

		var existing = document.querySelector('.ppaccess-slideup-root');
		if (existing && existing.parentNode) {
			existing.parentNode.removeChild(existing);
		}

		var root = document.createElement('div');
		root.className = 'ppaccess-slideup-root';
		root.innerHTML = '<div class="ppaccess-slideup-mask" aria-hidden="true"></div><div class="ppaccess-slideup-portal">' + paywallHtml + '</div>';
		document.body.classList.add('ppaccess-slideup-open');
		document.documentElement.classList.add('ppaccess-slideup-open');
		document.body.appendChild(root);

		// Show the sheet immediately in its starting position.
		root.classList.add('is-visible');
		root.classList.add('is-active');

		var slideupEl = root.querySelector('.ppaccess-paywall--slideup');
		// Resolve the resting top to pixels. The CSS var may be in vh (mobile)
		// or px (desktop); parseInt('38vh') would wrongly yield 38px and trap
		// the sheet near the top when sliding back down. The element's computed
		// `top` is always resolved to px, so prefer that, with a vh-aware
		// fallback on the raw custom property.
		var startTop = slideupEl ? parseInt(getComputedStyle(slideupEl).top, 10) : NaN;
		if (!startTop || isNaN(startTop)) {
			var rawTop = getComputedStyle(root).getPropertyValue('--ppaccess-slideup-top').trim();
			startTop = rawTop.indexOf('vh') !== -1
				? Math.round(parseFloat(rawTop) * window.innerHeight / 100)
				: (parseInt(rawTop, 10) || 350);
		}
		var currentTop = startTop;

		// Drive the fade color from the panel's real background so the article
		// fades into whatever color the panel is — white, a preset (e.g. the
		// ft-classic cream), or a custom Box background color.
		if (slideupEl) {
			var panelBg = getComputedStyle(slideupEl).backgroundColor;
			if (panelBg && panelBg !== 'rgba(0, 0, 0, 0)' && panelBg !== 'transparent') {
				root.style.setProperty('--ppaccess-slideup-bg', panelBg);
			}
		}

		// Disable CSS transition so gesture-driven movement is instant.
		if (slideupEl) { slideupEl.style.transition = 'none'; }

		function setTop(t) {
			currentTop = Math.max(0, Math.min(startTop, t));
			if (slideupEl) { slideupEl.style.top = currentTop + 'px'; }
		}

		// The page is locked, so a scroll gesture first raises the sheet to the
		// top of the window, then scrolls the sheet's own content (it has
		// overflow-y:auto). Scrolling back up does the reverse: the content
		// returns to its top, then the sheet slides back down.
		function insideSheet(target) {
			return !!(slideupEl && target && target.nodeType === 1 && slideupEl.contains(target));
		}
		// delta > 0: the reader scrolls down. Returns true when the sheet moved,
		// so the caller stops the browser from also scrolling its content.
		function moveSheet(delta, target) {
			if (!slideupEl || !delta) { return false; }
			if (delta > 0 && currentTop > 0) {
				setTop(currentTop - delta);
				return true;
			}
			if (delta < 0 && currentTop < startTop && !(insideSheet(target) && slideupEl.scrollTop > 0)) {
				setTop(currentTop - delta);
				return true;
			}
			return false;
		}

		window.addEventListener('wheel', function (e) {
			if (e.ctrlKey) { return; } // pinch zoom
			var delta = e.deltaMode === 1 ? e.deltaY * 16 : (e.deltaMode === 2 ? e.deltaY * window.innerHeight : e.deltaY);
			if (moveSheet(delta, e.target) && e.cancelable) { e.preventDefault(); }
		}, { passive: false });

		var touchStartY = null;
		window.addEventListener('touchstart', function (e) {
			touchStartY = e.touches[0].clientY;
		}, { passive: true });
		window.addEventListener('touchmove', function (e) {
			if (touchStartY === null) { return; }
			var delta = touchStartY - e.touches[0].clientY;
			touchStartY = e.touches[0].clientY;
			if (moveSheet(delta, e.target) && e.cancelable) { e.preventDefault(); }
		}, { passive: false });
		window.addEventListener('touchend', function () { touchStartY = null; }, { passive: true });
	}

	function showModalPaywall(containers, paywallHtml) {
		// Reveal the article behind the modal — modal layout does not hide content.
		reveal(containers);

		var root = document.createElement('div');
		root.className = 'ppaccess-modal-root';
			root.innerHTML = paywallHtml;
		document.body.appendChild(root);

		var modal = root.querySelector('.ppaccess-paywall-modal');
		if (!modal) { return; }

		var trigger = modal.getAttribute('data-trigger') || 'load';
		var delay   = parseInt(modal.getAttribute('data-delay'), 10) || 0;

		function open() {
			modal.removeAttribute('hidden');
			document.body.classList.add('ppaccess-modal-open');
		}
		function close() {
			modal.setAttribute('hidden', 'hidden');
			document.body.classList.remove('ppaccess-modal-open');
		}

		// Dismiss via backdrop click. The Escape key is intentionally not wired
		// since this is a paywall — letting users dismiss with Esc would defeat
		// the purpose. Backdrop dismiss exists so a user who already subscribed
		// can re-read without page reload.
		root.addEventListener('click', function (ev) {
			if (ev.target && ev.target.hasAttribute('data-ppaccess-modal-close')) { close(); }
		});

		if ('load' === trigger) {
			if (delay > 0) { setTimeout(open, delay * 1000); }
			else { open(); }
			return;
		}

		if ('scroll' === trigger) {
			var fired = false;
			var onScroll = function () {
				if (fired) { return; }
				var docH  = document.documentElement.scrollHeight - window.innerHeight;
				var ratio = docH > 0 ? (window.scrollY / docH) : 0;
				if (ratio >= 0.4) {
					fired = true;
					window.removeEventListener('scroll', onScroll);
					open();
				}
			};
			window.addEventListener('scroll', onScroll, { passive: true });
			return;
		}

		if ('exit' === trigger) {
			var fired2 = false;
			document.addEventListener('mouseleave', function (ev) {
				if (fired2) { return; }
				if (ev.clientY <= 0) {
					fired2 = true;
					open();
				}
			});
			return;
		}
	}

	function dispatch(name, detail) {
		var ev;
		try { ev = new CustomEvent(name, { detail: detail, bubbles: true, cancelable: true }); }
		catch (e) { return; }
		document.dispatchEvent(ev);
	}

	function getGiftToken() {
		try {
			var value = new URLSearchParams(window.location.search).get('ppgift') || '';
			return value.replace(/[^A-Za-z0-9]/g, '');
		} catch (e) {
			return '';
		}
	}

	function resolve(postId) {
		// When IP metering is enabled (cfg.ip_meter), always send empty viewed_content
		// so the server IP meter is the sole gate — localStorage can be bypassed
		// by clearing browser data or opening incognito, so we never rely on it.
		var viewed = cfg.ip_meter ? {} : cleanExpired(getViewedContent());
		var headers = { 'Content-Type': 'application/json' };

		// Match LP's behavior: only send the nonce for logged-in users.
		// Anonymous visitors hitting a cached page may have a stale nonce that
		// would 403 the request — omitting it lets the public endpoint succeed.
		// The header is added below, once the nonce refresh has finished.

		var payload = { post_id: postId, viewed_content: viewed };

		// Gift links carry their token in the query string. Read it from the live
		// URL rather than from localized config: this page may have been served
		// from a full-page cache, and a token baked into that HTML would belong
		// to whoever populated the cache, not to the person reading now.
		var giftToken = getGiftToken();
		if (giftToken) { payload.gift_token = giftToken; }

		nonceReady
			.then(function () {
				if (cfg.nonce && document.body.classList.contains('logged-in')) {
					headers['X-WP-Nonce'] = cfg.nonce;
				}
				return fetch(cfg.rest_url, {
					method: 'POST',
					headers: headers,
					credentials: 'same-origin',
					body: JSON.stringify(payload)
				});
			})
			.then(function (r) {
				if (!r.ok) { throw new Error('resolve_failed_' + r.status); }
				return r.json();
			})
			.then(function (data) {
				var containers = getContainers();

					var paywallContent = data ? data.paywall_content : '';
					if (data && data.show_paywall && paywallContent) {
						setNagLocCookie(postId);
						var layout = (data.layout || cfg.layout || 'inline');
						if (!containers.length) {
							// No matching container - custom post type template. Fall back to
							// slideup overlay so the paywall still appears.
							showSlideupPaywall([], paywallContent);
						} else if (isSlideupPaywall(paywallContent)) {
							showSlideupPaywall(containers, paywallContent);
						} else if ('modal' === layout) {
							showModalPaywall(containers, paywallContent);
						} else {
							showInlinePaywall(containers, paywallContent);
						}
					if (data.gift_notice) { showGiftNotice(data.gift_notice); }
					dispatch('ppaccess:paywall_shown', { postId: postId, layout: layout, response: data });
					return;
				}

				if (!containers.length) { return; }
				if (data && data.full_content) {
					containers.forEach(function (c) { setHtmlWithScripts(c, data.full_content); });
				}
				reveal(containers);
				clearNagLocCookie();
				if (data && data.viewed_content && !cfg.ip_meter) { saveViewedContent(data.viewed_content); }
				dispatch('ppaccess:access_granted', { postId: postId, response: data });
			})
			.catch(function () {
				// On error, reveal so we never silently hide content.
				reveal(getContainers());
			});
	}

	// A gift or staff link that no longer works: tell the reader why the
	// paywall is there, at the top of the paywall card.
	function showGiftNotice(text) {
		var card = document.querySelector('.ppaccess-paywall-card');
		if (!card) { return; }
		var note = document.createElement('p');
		note.className = 'ppaccess-gift-notice';
		note.setAttribute('role', 'status');
		note.textContent = text;
		card.insertBefore(note, card.firstChild);
	}

	function setNagLocCookie(postId) {
		if (!postId) { return; }
		var expires = new Date(Date.now() + 30 * 60 * 1000).toUTCString();
		document.cookie = 'ppaccess_nag_loc=' + encodeURIComponent(postId) + '; expires=' + expires + '; path=/; SameSite=Lax';
	}

	function clearNagLocCookie() {
		document.cookie = 'ppaccess_nag_loc=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/; SameSite=Lax';
	}

	function init() {
		var postId = cfg.post_id || getPostIdFromBody();
		if (!postId) { return; }
		resolve(postId);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
