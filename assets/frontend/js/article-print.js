/**
 * Printable articles.
 *
 * - Marks everything outside the article with .ppaccess-print-hidden, so print
 *   shows only the story whatever the theme's wrappers are called. Inside the
 *   article it does the same for blocks beside the story that hold no
 *   headline, byline or featured image: side columns with related stories or
 *   author boxes (WPZOOM's .entry-details), author bios, tag lists. These
 *   classes only have an effect in print (print.css); the screen never changes.
 * - Marks every wrapper around the story with .ppaccess-print-chain, so print
 *   can drop the theme's column widths and offsets on them.
 * - Prints the headline above the featured image when the theme shows the
 *   image first.
 * - Moves the print footer (URL, site, date) to just after the article and
 *   fills in today's date.
 * - Marks a locked article so print shows the subscribe line.
 * - Wires the optional Print button.
 *
 * Config: ppaccessPrint (ArticlePrint::enqueue).
 */
(function () {
	'use strict';

	var cfg = window.ppaccessPrint || {};
	var printBar;
	var printHome;
	var HIDDEN = 'ppaccess-print-hidden';
	var CONTENT = cfg.container || 'article .entry-content';
	var FALLBACK_CONTENT = '.entry-content, .wp-block-post-content, .post-content, .article-content, .entry-body';
	var CHAIN = 'ppaccess-print-chain';
	var STACK = 'ppaccess-print-stack';
	var LEAD = 'ppaccess-print-lead';
	var FEATURED = 'ppaccess-print-featured';
	var KEEP = 'h1, .entry-title, .wp-block-post-title, .hero-section, .entry-header, .post-thumbnail, .wp-block-post-featured-image, .featured-media, .ppaccess-print-featured, .ppaccess-print-footer';
	// Inside the article, a block beside the story stays only if it is, or
	// holds, one of these: headline, featured image, byline, date, kicker,
	// standfirst, the paywall teaser or the plugin's print additions.
	var KEEP_INSIDE = KEEP + ', .ppaccess-print-caption, .ppaccess-paywall-leadin, .entry-meta, .byline, .posted-on, .cat-links, .entry-categories, .entry-date, time, .wp-block-post-date, .wp-block-post-author, .wp-block-post-author-name, .wp-block-post-terms, .ct-meta-element, .post-meta, .entry-subtitle, .subtitle, .entry-summary, .wp-block-post-excerpt';
	var BYLINE = '.wp-block-post-author, .wp-block-post-author-name, .wp-block-post-terms, .wp-block-post-date';
	var TITLE = 'h1.entry-title, .entry-title, .wp-block-post-title, h1';
	var CHROME = '.site-header, #masthead, #header, .ct-header, header.wp-block-template-part, [role="banner"], nav, footer, [role="contentinfo"], .site-footer, #colophon';
	var LOCKED = '.ppaccess-paywall-card, .ppaccess-paywall-leadin, .ppaccess-paywall-modal, .ppaccess-slideup-root';

	function query(selector) {
		try { return document.querySelector(selector); } catch (e) { return null; }
	}

	function contentElement() {
		var found = query(CONTENT) || query(FALLBACK_CONTENT);
		if (found && found.closest && found.closest(CHROME)) { return query(FALLBACK_CONTENT); }
		return found;
	}

	function articleRoot(content) {
		if (!content) { return null; }
		var id = cfg.post_id ? '#post-' + cfg.post_id + ', .post-' + cfg.post_id + ', ' : '';
		return content.closest(id + 'article, .hentry, [itemtype*="Article"], main') || content;
	}

	function keeps(node) {
		if (!node.matches) { return true; }
		if (node.matches('script, style, link, template, noscript')) { return true; }
		if (node.matches('.ppaccess-print-footer')) { return true; }
		// A wrapper outside the article that holds the headline or featured
		// image (Blocksy's full-width hero, for one) stays. Site headers and
		// footers never do, even when a theme puts an h1 in them.
		if (node.matches(CHROME)) { return false; }
		return !!node.querySelector(KEEP);
	}

	function matches(node, selector) {
		try { return !!(node.matches && node.matches(selector)); } catch (e) { return false; }
	}

	function holds(node, selector) {
		try { return !!(node.querySelector && node.querySelector(selector)); } catch (e) { return false; }
	}

	function skip(node) {
		return matches(node, 'script, style, link, template, noscript');
	}

	// Hides every part of a block that holds nothing worth printing, so a side
	// column keeps the byline it holds but loses the related stories next to it.
	function prune(node) {
		if (skip(node) || matches(node, KEEP_INSIDE)) { return; }
		if (!holds(node, KEEP_INSIDE)) {
			node.classList.add(HIDDEN);
			return;
		}
		var row = isBylineRow(node);
		Array.prototype.forEach.call(node.children, function (child) {
			if (row && isBylineWord(child)) { return; }
			prune(child);
		});
	}

	// Block themes build the byline from separate blocks: Twenty Twenty-Five
	// writes "Written by", the author, "in", the categories, each its own
	// block in one row. The plain words hold no byline block themselves, so
	// they were hidden and the printed byline read "Jane Doe Local News" (#344).
	function isBylineRow(node) {
		return Array.prototype.some.call(node.children, function (child) { return matches(child, BYLINE); });
	}

	function isBylineWord(node) {
		return matches(node, 'p, span') && !node.children.length && node.textContent.trim().length <= 40;
	}

	// Blocks beside the story inside the article: related posts, author boxes,
	// tag lists, theme ads. Anything that holds the headline, byline or
	// featured image stays, minus the parts of it that hold none of them.
	function isolateInside(content, root) {
		if (!content || content === root || !root.contains(content)) { return; }
		for (var node = content; node && node !== root && node.parentNode; node = node.parentNode) {
			Array.prototype.forEach.call(node.parentNode.children, function (sibling) {
				if (sibling !== node) { prune(sibling); }
			});
		}
	}

	// Every wrapper from the story up to <body>: print drops their columns.
	function markChain(content) {
		for (var node = content; node && node !== document.body; node = node.parentNode) {
			if (node.classList) { node.classList.add(CHAIN); }
		}
	}

	// Themes that show the featured image above the headline print the
	// headline first, as a newspaper would. Only when the two sit in sibling
	// blocks, so the rest of the layout keeps its order.
	function orderHeadline(root) {
		var title = null;
		try { title = root.querySelector(TITLE); } catch (e) { title = null; }
		var image = root.querySelector('.' + FEATURED);
		if (!title || !image) { return; }
		var parent = title.parentNode;
		while (parent && parent !== root.parentNode && !parent.contains(image)) { parent = parent.parentNode; }
		if (!parent || parent === document.body || !parent.contains(image)) { return; }
		var head = title;
		while (head.parentNode !== parent) { head = head.parentNode; }
		var media = image;
		while (media.parentNode !== parent) { media = media.parentNode; }
		if (head === media || !(media.compareDocumentPosition(head) & Node.DOCUMENT_POSITION_FOLLOWING)) { return; }
		parent.classList.add(STACK);
		head.classList.add(LEAD);
	}

	// A thumbnail that links to another page is a related story, not this
	// article's photo. A link to the image file itself is fine.
	function linksAway(img) {
		var link = img.closest('a[href]');
		if (!link) { return false; }
		var href = link.href.split('#')[0];
		if (/\.(jpe?g|png|gif|webp|avif)(\?|$)/i.test(href)) { return false; }
		return href !== window.location.href.split('#')[0];
	}

	// The article's own featured image: the first post thumbnail before the
	// story. Related-post and widget thumbnails carry the same class.
	function featuredImage(content) {
		var root = articleRoot(content) || document.body;
		var images = root.querySelectorAll('img.wp-post-image');
		for (var i = 0; i < images.length; i++) {
			if (!content || !(images[i].compareDocumentPosition(content) & Node.DOCUMENT_POSITION_FOLLOWING)) { continue; }
			if (images[i].closest(CHROME) || images[i].closest('li, aside') || linksAway(images[i])) { continue; }
			return images[i];
		}
		return null;
	}

	function reset() {
		[HIDDEN, CHAIN, STACK, LEAD, FEATURED].forEach(function (name) {
			Array.prototype.forEach.call(document.querySelectorAll('.' + name), function (node) {
				node.classList.remove(name);
			});
		});
	}

	function isolate() {
		var content = contentElement();
		var root = articleRoot(content);
		if (!root) { return; }

		reset();
		var featured = featuredImage(content);
		if (featured) {
			featured.classList.add(FEATURED);
			// Its figure too, so the caption under it stays.
			var box = featured.closest('figure, .wp-caption');
			if (box && root.contains(box) && !box.contains(content)) { box.classList.add(FEATURED); }
		}

		// Every sibling of the article and of each wrapper around it.
		for (var node = root; node && node !== document.body && node.parentNode; node = node.parentNode) {
			Array.prototype.forEach.call(node.parentNode.children, function (sibling) {
				if (sibling !== node && !keeps(sibling)) { sibling.classList.add(HIDDEN); }
			});
		}

		// Rails and asides inside the article, but not pull quotes in the story.
		Array.prototype.forEach.call(root.querySelectorAll('aside'), function (aside) {
			if (content && (content.contains(aside) || aside.contains(content))) { return; }
			if (aside.querySelector(KEEP)) { return; }
			aside.classList.add(HIDDEN);
		});

		isolateInside(content, root);
		markChain(content);
		orderHeadline(root);
		placeFooter(root);
		markLocked();
	}

	function placeFooter(root) {
		var footer = document.querySelector('[data-ppaccess-print-footer]');
		if (!footer || !root.parentNode) { return; }
		if (footer.previousElementSibling !== root) {
			root.parentNode.insertBefore(footer, root.nextSibling);
		}
	}

	function markLocked() {
		document.body.classList.toggle('ppaccess-print-is-locked', !!query(LOCKED));
	}

	function stampDate() {
		var slot = document.querySelector('[data-ppaccess-print-date]');
		if (!slot) { return; }
		try {
			slot.textContent = new Date().toLocaleDateString(document.documentElement.lang || undefined, { year: 'numeric', month: 'long', day: 'numeric' });
		} catch (e) { /* keep the server date */ }
	}

	// Lazy images below the fold may not have loaded yet when printing.
	function loadImages() {
		Array.prototype.forEach.call(document.querySelectorAll('img[loading="lazy"]'), function (img) {
			img.loading = 'eager';
		});
	}

	// Keep the bar in the story's layout so the theme aligns it with the
	// text column. Reattach it after the access resolver replaces the story.
	// The server puts the bar in the story, so a bar that is on the page is
	// left where it is; only one the resolver detached is put back.
	function placeButton() {
		var live = document.querySelector('[data-ppaccess-print-bar]');
		if (live) {
			printBar = live;
			printHome = live.parentNode;
			return;
		}
		var home = printHome && printHome.isConnected ? printHome : contentElement();
		if (home && printBar) {
			home.insertBefore(printBar, home.firstChild);
		}
	}

	// Many themes show the featured image without its caption. Add the
	// caption under it for print only, unless the theme already shows one.
	function addCaption() {
		if (!cfg.caption || document.querySelector('[data-ppaccess-print-caption]')) { return; }
		var img = featuredImage(contentElement());
		if (!img) { return; }
		var box = img.closest('figure, .post-thumbnail, .wp-block-post-featured-image, .ct-featured-image, .ct-media-container, .featured-media') || img.parentNode;
		if (!box || !box.parentNode || box.querySelector('figcaption, .wp-caption-text, .wp-element-caption')) { return; }
		var caption = document.createElement('div');
		caption.className = 'ppaccess-print-caption';
		caption.setAttribute('data-ppaccess-print-caption', '');
		caption.textContent = cfg.caption;
		box.parentNode.insertBefore(caption, box.nextSibling);
	}

	function prepare() {
		placeButton();
		addCaption();
		isolate();
		stampDate();
	}

	document.addEventListener('click', function (event) {
		var button = event.target && event.target.closest ? event.target.closest('[data-ppaccess-print]') : null;
		if (!button) { return; }
		event.preventDefault();
		prepare();
		loadImages();
		window.print();
	});

	window.addEventListener('beforeprint', function () {
		prepare();
		loadImages();
	});

	// The paywall resolver swaps the article body after load.
	document.addEventListener('ppaccess:paywall_shown', prepare);
	document.addEventListener('ppaccess:access_granted', prepare);

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', prepare);
	} else {
		prepare();
	}
}());
