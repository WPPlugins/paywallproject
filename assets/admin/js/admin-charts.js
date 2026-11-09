(function () {
	'use strict';

	var __ = window.wp.i18n.__;

	function rowsFrom(id) {
		var el = document.getElementById(id);
		if (!el) { return null; }
		var raw = el.getAttribute('data-series') || '[]';
		try {
			return { el: el, rows: JSON.parse(raw) || [] };
		} catch (_e) {
			return { el: el, rows: [] };
		}
	}

	function empty(el) {
		while (el.firstChild) {
			el.removeChild(el.firstChild);
		}
	}

	function svg(tag, attrs, text) {
		var node = document.createElementNS('http://www.w3.org/2000/svg', tag);
		Object.keys(attrs || {}).forEach(function (key) {
			node.setAttribute(key, attrs[key]);
		});
		// Callers pass label text as a third argument. Without this the legend's
		// <text> nodes were created empty, which is why it rendered as three bare
		// colour swatches with nothing next to them.
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	/**
	 * Chart palette.
	 *
	 * Hue only earns full chroma where it carries meaning. In a multi-series
	 * chart the colour IS the legend, so those keep distinct (muted) hues. A
	 * single-series bar list has nothing to distinguish, so it uses one soft
	 * accent — full-chroma decoration is most of what made these charts read
	 * louder than the rest of the admin.
	 */
	var PALETTE = (function () {
		// Read from the stylesheet so the PHP-rendered count labels above each
		// chart and the SVG below it cannot drift apart. Fallbacks cover the
		// case where this script runs before the stylesheet has applied.
		var css = window.getComputedStyle(document.documentElement);
		var read = function (name, fallback) {
			var value = (css.getPropertyValue('--ppaccess-chart-' + name) || '').trim();
			return value || fallback;
		};
		return {
			accent: read('accent', '#6E9BD6'),
			revenue: read('revenue', '#5FA37E'),
			paid: read('paid', '#D9946A'),
			converted: read('converted', '#6FBF95'),
			free: read('free', '#8FB4E3')
		};
	}());

	/**
	 * Axis steps on the 1 / 2 / 2.5 / 5 progression, at any magnitude.
	 *
	 * The old version walked a hardcoded list that stopped at 1000, so anything
	 * larger fell through to max/4 and produced axes like $90 / $68 / $45 / $23.
	 * Deriving the step from the magnitude keeps them round at every scale.
	 *
	 * @param {number} max          Largest value to cover.
	 * @param {number} preferred    Roughly how many gridlines to aim for.
	 * @param {boolean} wholeOnly   Never step by a fraction (counts, not money).
	 * @return {{step:number,count:number}}
	 */
	function niceTicks(max, preferred, wholeOnly) {
		var target = Math.max(1, preferred || 4);
		var raw = (max || 1) / target;
		var mag = Math.pow(10, Math.floor(Math.log(raw) / Math.LN10));
		var norm = raw / mag;
		var step = (norm <= 1 ? 1 : norm <= 2 ? 2 : norm <= 2.5 ? 2.5 : norm <= 5 ? 5 : 10) * mag;
		if (wholeOnly) {
			step = Math.max(1, Math.round(step));
		}
		return { step: step, count: Math.max(1, Math.ceil((max || 1) / step)) };
	}

	function maxValue(values) {
		return values.reduce(function (max, value) {
			return Math.max(max, parseFloat(value) || 0);
		}, 0) || 1;
	}

	function formatCurrency(value) {
		return '$' + (parseFloat(value) || 0).toFixed(0);
	}

	function formatCount(value) {
		return String(Math.round(parseFloat(value) || 0));
	}

	/**
	 * Darken a hex colour toward black by a factor.
	 *
	 * Bar hover used to switch to a fixed blue, which meant hovering a green
	 * revenue bar or an orange one changed its hue rather than its emphasis.
	 * Shading the series colour keeps the legend meaningful under the cursor.
	 *
	 * @param {string} hex    Colour as #rrggbb.
	 * @param {number} factor Multiplier below 1 to darken.
	 * @return {string} Shaded colour.
	 */
	function shade(hex, factor) {
		var channel = function (start) {
			var v = Math.round(parseInt(hex.slice(start, start + 2), 16) * factor);
			return ('0' + Math.max(0, Math.min(255, v)).toString(16)).slice(-2);
		};
		return '#' + channel(1) + channel(3) + channel(5);
	}

	function dateRangeText(labels) {
		if (!labels || !labels.length) { return ''; }
		return labels[0] + ' – ' + labels[labels.length - 1];
	}

	function labelForPoint(options, label, value) {
		return (label || __('Data point', 'paywallproject')) + ': ' + (options.formatter || formatCount)(value);
	}

	function dateText(label) {
		if (!label) { return __('Data point', 'paywallproject'); }
		var parts = label.split('-');
		if (parts.length !== 3) { return label; }
		return parts[1] + '/' + parts[2] + '/' + parts[0];
	}

	function totalValue(values) {
		return values.reduce(function (sum, value) {
			return sum + (parseFloat(value) || 0);
		}, 0);
	}

	function renderSummary(el, text, range) {
		var summary = document.createElement('div');
		summary.style.display = 'flex';
		summary.style.justifyContent = 'space-between';
		summary.style.gap = '12px';
		summary.style.margin = '-8px 0 8px';
		summary.style.color = '#6b7280';
		summary.style.fontSize = '12px';
		summary.style.lineHeight = '1.4';

		var value = document.createElement('strong');
		value.style.color = '#1f2937';
		value.style.fontSize = '13px';
		value.textContent = text;
		summary.appendChild(value);

		if (range) {
			var dates = document.createElement('span');
			dates.textContent = range;
			summary.appendChild(dates);
		}

		el.appendChild(summary);
	}

	function renderEmptyState(el, message) {
		var emptyState = document.createElement('p');
		emptyState.className = 'ppaccess-dashboard-empty';
		emptyState.textContent = message;
		el.appendChild(emptyState);
	}

	function createTooltip(el) {
		el.style.position = 'relative';
		var tooltip = document.createElement('div');
		tooltip.style.position = 'absolute';
		tooltip.style.zIndex = '20';
		tooltip.style.display = 'none';
		tooltip.style.minWidth = '132px';
		tooltip.style.padding = '8px 10px';
		tooltip.style.borderRadius = '10px';
		tooltip.style.background = '#1e2747';
		tooltip.style.boxShadow = '0 6px 20px rgba(15, 23, 42, .14)';
		tooltip.style.color = '#ffffff';
		tooltip.style.fontSize = '12px';
		tooltip.style.lineHeight = '1.4';
		tooltip.style.pointerEvents = 'none';
		tooltip.style.transform = 'translate(-50%, calc(-100% - 10px))';
		el.appendChild(tooltip);
		return tooltip;
	}

	function showTooltip(el, tooltip, x, y, heading, value) {
		tooltip.innerHTML = '<strong style="display:block;font-size:12px;margin-bottom:2px">' + heading + '</strong><span style="color:#d1d5db">' + value + '</span>';
		tooltip.style.left = Math.min(Math.max(x, 72), Math.max(el.clientWidth - 72, 72)) + 'px';
		tooltip.style.top = y + 'px';
		tooltip.style.display = 'block';
	}

	function hideTooltip(tooltip) {
		tooltip.style.display = 'none';
	}

	function appendGrid(chart, width, height, padX, padY, max, formatter, wholeNumbers) {
		var chartHeight = height - padY * 2;
		// Every axis gets round values now, not just the whole-number ones —
		// currency charts used to divide the max by four and label whatever fell
		// out, which is where $68 and $23 came from.
		var ticks = niceTicks(max, 4, !!wholeNumbers);
		var gridCount = ticks.count;
		for (var i = 0; i <= gridCount; i++) {
			var y = padY + (chartHeight / gridCount) * i;
			var gridValue = ticks ? ticks.step * (gridCount - i) : max * (1 - i / gridCount);
			chart.appendChild(svg('line', {
				x1: padX, y1: y, x2: width - padX, y2: y,
				stroke: '#eceff4', 'stroke-width': '1', 'stroke-dasharray': '4,4'
			}));

			var label = svg('text', {
				x: padX - 6, y: y + 3,
				fill: '#6b7280', 'text-anchor': 'end'
			});
			label.textContent = formatter(gridValue);
			chart.appendChild(label);
		}
		// Rounding the axis up to a whole-number tick also raises the top of the
		// plot, so the caller has to scale its bars against this, not the raw max,
		// or the tallest bar overshoots its own gridline.
		return ticks ? ticks.step * ticks.count : max;
	}

	function appendDateLabels(chart, labels, width, height, padX) {
		if (!labels || !labels.length) { return; }
		var chartWidth = width - padX * 2;
		var step = labels.length > 1 ? chartWidth / (labels.length - 1) : 0;
		[0, Math.floor(labels.length / 2), labels.length - 1].forEach(function (idx) {
			if (!labels[idx]) { return; }
			var parts = labels[idx].split('-');
			var labelText = parts.length === 3 ? parts[1] + '/' + parts[2] : labels[idx];
			var label = svg('text', {
				x: padX + step * idx, y: height - 4,
				fill: '#6b7280', 'text-anchor': idx === 0 ? 'start' : (idx === labels.length - 1 ? 'end' : 'middle')
			});
			label.textContent = labelText;
			chart.appendChild(label);
		});
	}

	/**
	 * Swatch-and-label legend, laid out left to right by measured text width so
	 * entries never overlap regardless of how long the labels are.
	 */
	function appendLegend(chart, padX, entries) {
		var legend = svg('g', { transform: 'translate(' + padX + ', 8)' });
		var x = 0;
		entries.forEach(function (entry) {
			legend.appendChild(svg('rect', { x: x, y: 0, width: 11, height: 11, rx: 2, fill: entry.color }));
			legend.appendChild(svg('text', {
				x: x + 16, y: 10, fill: '#475569', style: 'font-size:11px;font-weight:500'
			}, entry.label));
			// ~6px per character is close enough for an 11px system font, and
			// erring wide only adds spacing.
			x += 16 + entry.label.length * 6 + 16;
		});
		chart.appendChild(legend);
	}

	function appendTooltipTitle(node, text) {
		var title = svg('title');
		title.textContent = text;
		node.appendChild(title);
	}

	function appendFocusStyles(node, normalAttrs, activeAttrs, onShow, onHide) {
		node.addEventListener('mouseenter', function () {
			Object.keys(activeAttrs).forEach(function (key) {
				node.setAttribute(key, activeAttrs[key]);
			});
			if (onShow) { onShow(); }
		});
		node.addEventListener('mouseleave', function () {
			Object.keys(normalAttrs).forEach(function (key) {
				node.setAttribute(key, normalAttrs[key]);
			});
			if (onHide) { onHide(); }
		});
		node.addEventListener('focus', function () {
			Object.keys(activeAttrs).forEach(function (key) {
				node.setAttribute(key, activeAttrs[key]);
			});
			if (onShow) { onShow(); }
		});
		node.addEventListener('blur', function () {
			Object.keys(normalAttrs).forEach(function (key) {
				node.setAttribute(key, normalAttrs[key]);
			});
			if (onHide) { onHide(); }
		});
	}

	/**
	 * Monotone cubic tangents (Fritsch–Carlson).
	 *
	 * A plain cardinal spline overshoots around a spike, which on these charts
	 * means a revenue curve that dips below zero between two real points or
	 * arcs above a peak that never happened. Monotone interpolation is the
	 * variant that cannot invent a value outside the data it was given.
	 *
	 * @param {Array<Array<number>>} pts Points as [x, y], x ascending.
	 * @return {Array<number>} Tangent per point.
	 */
	function monotoneTangents(pts) {
		var n = pts.length;
		var slopes = [];
		var i;
		for (i = 0; i < n - 1; i++) {
			var dx = pts[i + 1][0] - pts[i][0];
			slopes.push(dx === 0 ? 0 : (pts[i + 1][1] - pts[i][1]) / dx);
		}
		var m = [slopes[0]];
		for (i = 1; i < n - 1; i++) {
			m.push(slopes[i - 1] * slopes[i] <= 0 ? 0 : (slopes[i - 1] + slopes[i]) / 2);
		}
		m.push(slopes[n - 2]);
		for (i = 0; i < n - 1; i++) {
			if (slopes[i] === 0) {
				m[i] = 0;
				m[i + 1] = 0;
				continue;
			}
			var a = m[i] / slopes[i];
			var b = m[i + 1] / slopes[i];
			var h = a * a + b * b;
			if (h > 9) {
				var t = 3 / Math.sqrt(h);
				m[i] = t * a * slopes[i];
				m[i + 1] = t * b * slopes[i];
			}
		}
		return m;
	}

	/**
	 * Build a smooth `d` attribute through the given points.
	 *
	 * @param {Array<Array<number>>} pts Points as [x, y].
	 * @return {string} Path data.
	 */
	// How far the bezier control points reach along each segment, as a fraction
	// of the textbook third. Full strength looks right on a dense series, but
	// these reports are often eight points with a flat run in them — and there
	// monotone tangents go to zero at both ends of the run and draw a tabletop
	// with cliffs either side, a shape the data does not have. Half reads as a
	// softened corner on the real line instead of an invented curve.
	var CURVE = 0.5;

	function smoothPath(pts) {
		if (pts.length < 3) {
			return pts.map(function (p, i) {
				return (i === 0 ? 'M' : 'L') + p[0] + ',' + p[1];
			}).join(' ');
		}
		var m = monotoneTangents(pts);
		var d = 'M' + pts[0][0] + ',' + pts[0][1];
		for (var i = 0; i < pts.length - 1; i++) {
			var dx = (pts[i + 1][0] - pts[i][0]) / 3 * CURVE;
			d += ' C' + (pts[i][0] + dx) + ',' + (pts[i][1] + m[i] * dx) +
				' ' + (pts[i + 1][0] - dx) + ',' + (pts[i + 1][1] - m[i + 1] * dx) +
				' ' + pts[i + 1][0] + ',' + pts[i + 1][1];
		}
		return d;
	}

	var gradientSeq = 0;

	/**
	 * Register a vertical fade from the series colour to transparent and return
	 * the url() reference for it. Each chart gets its own id so two charts on
	 * one page in different colours cannot share a definition.
	 *
	 * @param {Element} chart SVG root.
	 * @param {string}  color Series colour.
	 * @return {string} Fill reference.
	 */
	function areaGradient(chart, color) {
		gradientSeq += 1;
		var id = 'ppaccess-area-' + gradientSeq;
		var defs = svg('defs');
		var grad = svg('linearGradient', { id: id, x1: '0', y1: '0', x2: '0', y2: '1' });
		grad.appendChild(svg('stop', { offset: '0%', 'stop-color': color, 'stop-opacity': '0.18' }));
		grad.appendChild(svg('stop', { offset: '100%', 'stop-color': color, 'stop-opacity': '0' }));
		defs.appendChild(grad);
		chart.appendChild(defs);
		return 'url(#' + id + ')';
	}

	function renderLine(el, values, labels, height, color, options) {
		options = options || {};
		empty(el);
		if (!values.some(function (value) { return (parseFloat(value) || 0) > 0; })) {
			renderEmptyState(el, options.emptyMessage || __('No data recorded for this period.', 'paywallproject'));
			return;
		}
		var width = Math.max(el.clientWidth || 640, 320);
		var tooltip = createTooltip(el);
		var max = maxValue(values);
		var padX = 48;
		var padY = 24;
		var chartHeight = height - padY * 2;
		var chartWidth = width - padX * 2;
		var chart = svg('svg', { viewBox: '0 0 ' + width + ' ' + height, width: '100%', height: height, role: 'img', style: 'font-family: system-ui, -apple-system, sans-serif; font-size: 11px;' });
		appendGrid(chart, width, height, padX, padY, max, options.formatter || formatCurrency);
		var step = values.length > 1 ? chartWidth / (values.length - 1) : 0;
		var pointsArr = values.map(function (value, index) {
			var x = padX + step * index;
			var y = padY + chartHeight - ((parseFloat(value) || 0) / max) * chartHeight;
			return [x, y];
		});
		var linePath = smoothPath(pointsArr);

		// Fill area under line if requested
		if (options.fillArea && pointsArr.length > 0) {
			var baseline = padY + chartHeight;
			chart.appendChild(svg('path', {
				d: linePath +
					' L' + pointsArr[pointsArr.length - 1][0] + ',' + baseline +
					' L' + pointsArr[0][0] + ',' + baseline + ' Z',
				fill: areaGradient(chart, color), stroke: 'none'
			}));
		}

		chart.appendChild(svg('path', { d: linePath, fill: 'none', stroke: color, 'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }));
		if (options.axisLabel) {
			chart.appendChild(svg('text', {
				transform: 'translate(12, ' + (padY + chartHeight / 2) + ') rotate(-90)',
				fill: '#6b7280', 'text-anchor': 'middle', style: 'font-size:11px'
			}, options.axisLabel));
		}
		values.forEach(function (value, index) {
			var x = padX + step * index;
			var y = padY + chartHeight - ((parseFloat(value) || 0) / max) * chartHeight;
			var hitArea = svg('circle', {
				cx: x, cy: y, r: '8',
				fill: 'transparent',
				stroke: 'transparent',
				tabindex: '0',
				role: 'img',
				'aria-label': labelForPoint(options, labels[index], value)
			});
			var marker = svg('circle', {
				cx: x, cy: y, r: '3',
				fill: color,
				stroke: '#ffffff',
				'stroke-width': '2',
				'pointer-events': 'none'
			});
			appendTooltipTitle(hitArea, labelForPoint(options, labels[index], value));
			appendFocusStyles(
				hitArea,
				{ r: '8', stroke: 'transparent' },
				{ r: '10', stroke: color, 'stroke-width': '2' },
				function () {
					showTooltip(el, tooltip, x, y, dateText(labels[index]), (options.valueLabel || __('Value', 'paywallproject')) + ': ' + (options.formatter || formatCurrency)(value));
				},
				function () {
					hideTooltip(tooltip);
				}
			);
			chart.appendChild(hitArea);
			chart.appendChild(marker);
		});
		appendDateLabels(chart, labels, width, height, padX);
		var title = svg('title');
		title.textContent = dateRangeText(labels) + ' | ' + (options.summaryLabel || __('Total', 'paywallproject')) + ': ' + (options.formatter || formatCurrency)(totalValue(values));
		chart.appendChild(title);
		el.appendChild(chart);
	}

	function renderBars(el, values, labels, height, color, options) {
		options = options || {};
		empty(el);
		if (!values.some(function (value) { return (parseFloat(value) || 0) > 0; })) {
			renderEmptyState(el, options.emptyMessage || __('No data recorded for this period.', 'paywallproject'));
			return;
		}
		var width = Math.max(el.clientWidth || 640, 320);
		var tooltip = createTooltip(el);
		var max = maxValue(values);
		var padX = 48;
		var padY = 24;
		var chartHeight = height - padY * 2;
		var chartWidth = width - padX * 2;
		var gap = 4;
		var barWidth = Math.max(2, (chartWidth / Math.max(1, values.length)) - gap);
		var chart = svg('svg', { viewBox: '0 0 ' + width + ' ' + height, width: '100%', height: height, role: 'img', style: 'font-family: system-ui, -apple-system, sans-serif; font-size: 11px;' });
		appendGrid(chart, width, height, padX, padY, max, options.formatter || formatCount);
		values.forEach(function (value, index) {
			var h = ((parseFloat(value) || 0) / max) * chartHeight;
			var bar = svg('rect', {
				x: padX + index * (barWidth + gap),
				y: padY + chartHeight - h,
				width: barWidth,
				height: h,
				rx: '3',
				fill: color,
				tabindex: '0',
				role: 'img',
				'aria-label': labelForPoint(options, labels[index], value)
			});
			appendTooltipTitle(bar, labelForPoint(options, labels[index], value));
			appendFocusStyles(
				bar,
				{ fill: color },
				{ fill: shade(color, 0.78) },
				function () {
					showTooltip(el, tooltip, padX + index * (barWidth + gap) + barWidth / 2, padY + chartHeight - h, dateText(labels[index]), (options.valueLabel || __('Value', 'paywallproject')) + ': ' + (options.formatter || formatCount)(value));
				},
				function () {
					hideTooltip(tooltip);
				}
			);
			chart.appendChild(bar);
		});
		appendDateLabels(chart, labels, width, height, padX);
		var title = svg('title');
		title.textContent = dateRangeText(labels) + ' | ' + (options.summaryLabel || __('Total', 'paywallproject')) + ': ' + (options.formatter || formatCount)(totalValue(values));
		chart.appendChild(title);
		el.appendChild(chart);
	}

	function renderRevenueChart(id) {
		var data = rowsFrom(id);
		if (!data) { return; }
		renderLine(data.el, data.rows.map(function (r) { return r.total; }), data.rows.map(function (r) { return r.day; }), 260, PALETTE.revenue, { summaryLabel: __('30-day revenue', 'paywallproject'), valueLabel: __('Revenue', 'paywallproject'), formatter: formatCurrency, emptyMessage: __('No revenue recorded in the last 30 days.', 'paywallproject'), fillArea: true });
	}

	function renderSparkline(id) {
		var data = rowsFrom(id);
		if (!data) { return; }
		renderLine(data.el, data.rows.map(function (r) { return r.total; }), data.rows.map(function (r) { return r.day; }), 80, PALETTE.revenue);
	}

	function renderDualChart(id) {
		var data = rowsFrom(id);
		if (!data) { return; }
		renderComboChart(data.el, data.rows.map(function (r) {
			return {
				day: r.day,
				revenue: r.revenue || 0,
				free: r.free || 0,
				paid: r.paid || 0,
				conversions: r.conversions || 0
			};
		}), 320, __('No revenue or signups in this range.', 'paywallproject'));
	}

	function renderSignupsChart(id) {
		var data = rowsFrom(id);
		if (!data) { return; }
		renderDualSignupsChart(data.el, data.rows, 260, __('No new signups recorded in the last 30 days.', 'paywallproject'));
	}

	/**
	 * Axis steps forced to a given number of gridlines.
	 *
	 * A combined chart has two scales sharing one set of gridlines, so the
	 * second axis cannot pick its own tick count — it has to land on the same
	 * lines as the first or the two sets of labels drift apart down the frame.
	 *
	 * @param {number}  max       Largest value to cover.
	 * @param {number}  count     Gridline count to match.
	 * @param {boolean} wholeOnly Never step by a fraction.
	 * @return {{step:number,count:number,top:number}}
	 */
	function alignedTicks(max, count, wholeOnly) {
		var raw = (max || 1) / count;
		var mag = Math.pow(10, Math.floor(Math.log(raw) / Math.LN10));
		var norm = raw / mag;
		var step = (norm <= 1 ? 1 : norm <= 2 ? 2 : norm <= 2.5 ? 2.5 : norm <= 5 ? 5 : 10) * mag;
		if (wholeOnly) {
			step = Math.max(1, Math.round(step));
		}
		return { step: step, count: count, top: step * count };
	}

	/**
	 * Signups and revenue in one frame, on two scales.
	 *
	 * Two charts side by side made the reader do the correlation themselves —
	 * "was that spike the day the revenue landed?" is the actual question and
	 * it needed both cards in view at once. Bars carry the signup breakdown
	 * rather than being collapsed into a second line, so nothing that was
	 * visible before is lost in the merge.
	 *
	 * @param {Element} el           Container.
	 * @param {Array}   rows         [{day, revenue, paid, free, conversions}]
	 * @param {number}  height       Chart height.
	 * @param {string}  emptyMessage Shown when every series is empty.
	 * @return {void}
	 */
	function renderComboChart(el, rows, height, emptyMessage) {
		empty(el);
		if (!rows || !rows.length) {
			renderEmptyState(el, emptyMessage);
			return;
		}
		var counts = rows.map(function (r) {
			return (parseInt(r.paid, 10) || 0) + (parseInt(r.free, 10) || 0) + (parseInt(r.conversions, 10) || 0);
		});
		var revenues = rows.map(function (r) { return parseFloat(r.revenue) || 0; });
		if (!counts.some(function (v) { return v > 0; }) && !revenues.some(function (v) { return v > 0; })) {
			renderEmptyState(el, emptyMessage);
			return;
		}

		var width = Math.max(el.clientWidth || 720, 320);
		var padL = 46;
		var padR = 58;
		var padY = 30;
		var chartHeight = height - padY * 2;
		var chartWidth = width - padL - padR;
		var tooltip = createTooltip(el);
		var chart = svg('svg', {
			viewBox: '0 0 ' + width + ' ' + height, width: '100%', height: height,
			role: 'img', style: 'font-family: system-ui, -apple-system, sans-serif; font-size: 11px;'
		});

		var left = niceTicks(Math.max.apply(Math, counts) || 1, 4, true);
		var right = alignedTicks(Math.max.apply(Math, revenues) || 1, left.count, false);
		var topCount = left.step * left.count;

		for (var i = 0; i <= left.count; i++) {
			var gy = padY + (chartHeight / left.count) * i;
			chart.appendChild(svg('line', {
				x1: padL, y1: gy, x2: width - padR, y2: gy,
				stroke: '#eceff4', 'stroke-width': '1', 'stroke-dasharray': '4,4'
			}));
			chart.appendChild(svg('text', {
				x: padL - 8, y: gy + 3, fill: '#6b7280', 'text-anchor': 'end'
			}, formatCount(left.step * (left.count - i))));
			chart.appendChild(svg('text', {
				x: width - padR + 8, y: gy + 3, fill: '#6b7280'
			}, formatCurrency(right.step * (right.count - i))));
		}

		// Painted in three passes: revenue area, then bars, then the revenue
		// stroke. Filling after the bars tints them, which reads as a fourth
		// colour that means nothing.
		var points = rows.map(function (row, index) {
			return [
				padL + index * (chartWidth / rows.length) + (chartWidth / rows.length) / 2,
				padY + chartHeight - ((parseFloat(row.revenue) || 0) / right.top) * chartHeight
			];
		});
		var linePath = smoothPath(points);
		chart.appendChild(svg('path', {
			d: linePath + ' L' + points[points.length - 1][0] + ',' + (padY + chartHeight) +
				' L' + points[0][0] + ',' + (padY + chartHeight) + ' Z',
			fill: areaGradient(chart, PALETTE.revenue), stroke: 'none'
		}));

		var gap = rows.length > 60 ? 1 : (rows.length > 30 ? 2 : 4);
		var barWidth = Math.max(2, (chartWidth / Math.max(1, rows.length)) - gap);
		rows.forEach(function (row, index) {
			var paid = parseInt(row.paid, 10) || 0;
			var free = parseInt(row.free, 10) || 0;
			var conv = parseInt(row.conversions, 10) || 0;
			var x = padL + index * (chartWidth / rows.length) + (chartWidth / rows.length - barWidth) / 2;
			var y = padY + chartHeight;
			[[paid, PALETTE.paid], [conv, PALETTE.converted], [free, PALETTE.free]].forEach(function (seg) {
				if (seg[0] <= 0) { return; }
				var h = (seg[0] / topCount) * chartHeight;
				y -= h;
				chart.appendChild(svg('rect', { x: x, y: y, width: barWidth, height: h, rx: '3', fill: seg[1] }));
			});
		});

		chart.appendChild(svg('path', {
			d: linePath, fill: 'none', stroke: PALETTE.revenue,
			'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round'
		}));

		appendDateLabels(chart, rows.map(function (r) { return r.day; }), width, height, padL);
		appendLegend(chart, padL, [
			{ color: PALETTE.revenue, label: __('Revenue', 'paywallproject') },
			{ color: PALETTE.paid, label: __('Paid', 'paywallproject') },
			{ color: PALETTE.converted, label: __('Converted', 'paywallproject') },
			{ color: PALETTE.free, label: __('Free', 'paywallproject') }
		]);

		// One hit target per day covering the full height, so the tooltip answers
		// for both series at once — the whole reason for merging the charts.
		rows.forEach(function (row, index) {
			var slot = chartWidth / rows.length;
			var hit = svg('rect', {
				x: padL + index * slot, y: padY, width: slot, height: chartHeight,
				fill: 'transparent', style: 'cursor:pointer'
			});
			hit.addEventListener('mouseenter', function () {
				var paid = parseInt(row.paid, 10) || 0;
				var free = parseInt(row.free, 10) || 0;
				var conv = parseInt(row.conversions, 10) || 0;
				var html = '<div style="font-weight:600;margin-bottom:4px">' + dateText(row.day) + '</div>';
				html += '<div>Revenue: ' + formatCurrency(row.revenue) + '</div>';
				if (paid > 0) { html += '<div>Paid: ' + paid + '</div>'; }
				if (conv > 0) { html += '<div>Converted: ' + conv + '</div>'; }
				if (free > 0) { html += '<div>Free: ' + free + '</div>'; }
				tooltip.innerHTML = html;
				tooltip.style.left = Math.min(Math.max(padL + index * slot + slot / 2, 80), Math.max(width - 80, 80)) + 'px';
				tooltip.style.top = padY + 'px';
				tooltip.style.display = 'block';
			});
			hit.addEventListener('mouseleave', function () { hideTooltip(tooltip); });
			chart.appendChild(hit);
		});

		el.appendChild(chart);
	}

	function renderDualSignupsChart(el, rows, height, emptyMessage) {
		empty(el);
		var width = Math.max(el.clientWidth || 640, 320);
		if (!rows.some(function (r) { return (parseInt(r.paid, 10) || 0) + (parseInt(r.free, 10) || 0) + (parseInt(r.conversions, 10) || 0) > 0; })) {
			renderEmptyState(el, emptyMessage || __('No new signups recorded in this period.', 'paywallproject'));
			return;
		}
		var tooltip = createTooltip(el);
		var values = rows.map(function (r) { return (parseInt(r.paid, 10) || 0) + (parseInt(r.free, 10) || 0) + (parseInt(r.conversions, 10) || 0); });
		var padX = 48;
		var padY = 36;
		var chartHeight = height - padY * 2;
		var chartWidth = width - padX * 2;
		var chart = svg('svg', { viewBox: '0 0 ' + width + ' ' + height, width: '100%', height: height, role: 'img', style: 'font-family: system-ui, -apple-system, sans-serif; font-size: 11px;' });
		// Signups are whole people, so the axis has to be whole numbers.
		var max = appendGrid(chart, width, height, padX, padY, Math.max.apply(Math, values) || 1, formatCount, true);
		// Over a 90-day range a fixed 4px gap leaves 1px slivers with more space
		// between them than in them. Shrink the gap as the range grows so the bars
		// stay the thing you actually see.
		var gap = rows.length > 60 ? 1 : (rows.length > 30 ? 2 : 4);
		var barWidth = Math.max(2, (chartWidth / Math.max(1, rows.length)) - gap);
		rows.forEach(function (row, index) {
			var paid = parseInt(row.paid, 10) || 0;
			var free = parseInt(row.free, 10) || 0;
			var conversions = parseInt(row.conversions, 10) || 0;
			var total = paid + free + conversions;
			var h = (total / max) * chartHeight;
			var x = padX + index * (barWidth + gap);
			var y = height - padY - h;
			var barGroup = svg('g');
			var currentY = y;
			// Order: paid at top, then conversions, then free at bottom
			if (paid > 0) {
				var paidH = (paid / max) * chartHeight;
				barGroup.appendChild(svg('rect', { x: x, y: currentY, width: barWidth, height: paidH, rx: '3', fill: PALETTE.paid }));
				currentY += paidH;
			}
			if (conversions > 0) {
				var convH = (conversions / max) * chartHeight;
				barGroup.appendChild(svg('rect', { x: x, y: currentY, width: barWidth, height: convH, rx: '3', fill: PALETTE.converted }));
				currentY += convH;
			}
			if (free > 0) {
				var freeH = (free / max) * chartHeight;
				barGroup.appendChild(svg('rect', { x: x, y: currentY, width: barWidth, height: freeH, rx: '3', fill: PALETTE.free }));
			}
			var hit = svg('rect', { x: x - gap/2, y: padY, width: barWidth + gap, height: chartHeight, fill: 'transparent', style: 'cursor:pointer' });
			hit.addEventListener('mouseenter', function () {
				var tooltipY = padY + chartHeight - h;
				var tooltipHtml = '<div style="font-weight:600;margin-bottom:4px">' + dateText(rows[index].day) + '</div>';
				if (paid > 0) tooltipHtml += '<div style="display:flex;align-items:center;gap:6px;margin:2px 0"><span style="width:8px;height:8px;background:' + PALETTE.paid + ';border-radius:2px;display:inline-block"></span> Paid: ' + paid + '</div>';
				if (conversions > 0) tooltipHtml += '<div style="display:flex;align-items:center;gap:6px;margin:2px 0"><span style="width:8px;height:8px;background:' + PALETTE.converted + ';border-radius:2px;display:inline-block"></span> Converted: ' + conversions + '</div>';
				if (free > 0) tooltipHtml += '<div style="display:flex;align-items:center;gap:6px;margin:2px 0"><span style="width:8px;height:8px;background:' + PALETTE.free + ';border-radius:2px;display:inline-block"></span> Free: ' + free + '</div>';
				tooltipHtml += '<div style="margin-top:4px;padding-top:4px;border-top:1px solid rgba(255,255,255,0.2);font-weight:500">Total: ' + total + '</div>';
				tooltip.innerHTML = tooltipHtml;
				tooltip.style.left = (x + barWidth/2) + 'px';
				tooltip.style.top = tooltipY + 'px';
				tooltip.style.display = 'block';
				barGroup.querySelectorAll('rect:not([fill="transparent"])').forEach(function (r) { r.setAttribute('opacity', '0.8'); });
			});
			hit.addEventListener('mouseleave', function () {
				hideTooltip(tooltip);
				barGroup.querySelectorAll('rect:not([fill="transparent"])').forEach(function (r) { r.removeAttribute('opacity'); });
			});
			barGroup.appendChild(hit);
			chart.appendChild(barGroup);
		});
		appendDateLabels(chart, rows.map(function (r) { return r.day; }), width, height, padX);
		appendLegend(chart, padX, [
			{ color: PALETTE.paid, label: __('Paid', 'paywallproject') },
			{ color: PALETTE.converted, label: __('Converted', 'paywallproject') },
			{ color: PALETTE.free, label: __('Free', 'paywallproject') }
		]);
		// Name the axis, so a column of bare numbers is not the only clue as to
		// what is being counted.
		chart.appendChild(svg('text', {
			transform: 'translate(12, ' + (padY + chartHeight / 2) + ') rotate(-90)',
			fill: '#6b7280', 'text-anchor': 'middle', style: 'font-size:11px'
		}, __('New signups', 'paywallproject')));

		el.appendChild(chart);
	}

	function init() {
		renderDualChart('ppaccess-combo-chart');
		renderRevenueChart('ppaccess-revenue-chart');
		renderSparkline('ppaccess-revenue-spark');
		renderDualChart('ppaccess-analytics-dual-chart');
		renderSignupsChart('ppaccess-signups-chart');
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
