/* Speedlane Cache admin screens: dependent rows, unsaved-changes bar, copy buttons. */
(function () {
	'use strict';

	var app = document.querySelector('.slc-app');
	if (!app) { return; }

	/* Import preview (Tools): "Tick all / none" for one group of settings. */
	app.addEventListener('click', function (e) {
		var btn = e.target.closest && e.target.closest('.slc-tick-group');
		if (!btn) { return; }
		var group = btn.closest('tbody');
		if (!group) { return; }
		var boxes = group.querySelectorAll('input[type="checkbox"]');
		var all = Array.prototype.every.call(boxes, function (b) { return b.checked; });
		Array.prototype.forEach.call(boxes, function (b) { b.checked = !all; });
	});

	/* A setting that only matters when another is on is hidden while that one is off. It is still saved. */
	function updateDepends(scope) {
		var root = scope || app;
		var rows = root.querySelectorAll('.slc-row[data-depends]');
		Array.prototype.forEach.call(rows, function (row) {
			var keys = row.getAttribute('data-depends').split(',');
			var found = false;
			var anyOn = keys.some(function (k) {
				var box = document.getElementById('slc_' + k);
				if (!box) { return false; }
				found = true;
				/* A parent that is itself switched off by its own parent does not count. */
				var parent = document.getElementById('slc-row-' + k);
				return box.checked && !(parent && parent.classList.contains('is-off'));
			});
			/* No parent on this page: keep the row visible rather than hide it for good. */
			row.classList.toggle('is-off', found && !anyOn);
		});
		/* A section, or the whole Advanced fold, with nothing left to show is hidden too. */
		Array.prototype.forEach.call(root.querySelectorAll('.slc-card, details.slc-advanced'), function (box) {
			if (!box.querySelector('.slc-row')) { return; }
			var shown = box.querySelector('.slc-row:not(.slc-simple-hide):not(.is-off), .slc-row.is-revealed');
			box.classList.toggle('is-empty', !shown);
		});
	}

	var form = app.querySelector('form.slc-form');
	var bar = form ? form.querySelector('.slc-savebar') : null;
	var dirty = false;
	var submitting = false;

	function setDirty(on) {
		dirty = on;
		if (bar) { bar.classList.toggle('is-dirty', on); }
	}

	if (form) {
		form.addEventListener('input', function () { setDirty(true); updateDepends(form); });
		form.addEventListener('change', function () { setDirty(true); updateDepends(form); });
		form.addEventListener('submit', function () { submitting = true; });
		/* The "Quick add" buttons fill a box without firing input events. */
		form.addEventListener('click', function (e) {
			if (e.target.closest && e.target.closest('.slc-preset')) { setDirty(true); }
		});
		var discard = form.querySelector('.slc-discard');
		if (discard) {
			discard.addEventListener('click', function () {
				form.reset();
				setDirty(false);
				updateDepends(form);
			});
		}
		window.addEventListener('beforeunload', function (e) {
			if (dirty && !submitting) {
				e.preventDefault();
				e.returnValue = '';
			}
		});
	}

	updateDepends(app);

	/* Copy buttons: <button data-copy="text"> or <button data-copy-from="#id">. */
	app.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('[data-copy], [data-copy-from]') : null;
		if (!btn) { return; }
		var text = btn.getAttribute('data-copy');
		if (null === text) {
			var src = document.querySelector(btn.getAttribute('data-copy-from'));
			text = src ? src.textContent : '';
		}
		var done = function () {
			var old = btn.textContent;
			btn.textContent = 'Copied';
			setTimeout(function () { btn.textContent = old; }, 1500);
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () {});
		} else {
			var ta = document.createElement('textarea');
			ta.value = text;
			document.body.appendChild(ta);
			ta.select();
			try { document.execCommand('copy'); done(); } catch (err) { /* ignore */ }
			document.body.removeChild(ta);
		}
	});
})();

/* Settings search (one box, every page) and "jump to this setting" from search results and next-step links. */
(function () {
	'use strict';

	var app = document.querySelector('.slc-app');
	var dataEl = document.getElementById('slc-search-data');
	var input = document.getElementById('slc-search-input');
	var list = document.getElementById('slc-search-list');
	var none = document.getElementById('slc-search-none');
	if (!app) { return; }

	/* ---- Jump to a setting: scroll to it, flash it, put the cursor in it. */
	var flashTimer = null;
	function reveal() {
		var hash = window.location.hash || '';
		if (hash.indexOf('#slc-row-') !== 0) { return; }
		var row = document.getElementById(hash.slice(1));
		if (!row) { return; }
		/* A linked setting is shown even if Simple view, the Advanced fold or its switch being off hides it. */
		row.classList.add('is-revealed');
		for (var el = row; el && el !== app; el = el.parentElement) {
			el.classList.remove('slc-simple-hide', 'is-empty');
			if (el.classList.contains('slc-advanced')) { el.open = true; }
		}
		var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		if (row.scrollIntoView) { row.scrollIntoView({ block: 'center', behavior: calm ? 'auto' : 'smooth' }); }
		row.classList.remove('is-found');
		void row.offsetWidth; /* restart the flash if the same row is picked twice */
		row.classList.add('is-found');
		clearTimeout(flashTimer);
		flashTimer = setTimeout(function () { row.classList.remove('is-found'); }, 2600);
		var field = row.querySelector('input:not([type=hidden]), select, textarea');
		if (field && field.focus) { try { field.focus({ preventScroll: true }); } catch (e) { field.focus(); } }
	}
	window.addEventListener('hashchange', reveal);
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', reveal); } else { reveal(); }

	if (!dataEl || !input || !list) { return; }
	var items = [];
	var broken = false;
	try { items = JSON.parse(dataEl.textContent) || []; } catch (e) { items = []; broken = true; }
	if (!items.length) { broken = true; }
	items.forEach(function (it) {
		it._l = (it.l || '').toLowerCase();
		it._m = ((it.s || '') + ' ' + (it.t || '')).toLowerCase();
		it._h = (it.h || '').toLowerCase();
		it._x = (it.x || '').toLowerCase();
		it._a = (it.a || '').toLowerCase();
	});

	var active = -1;
	var shown = [];

	function forms(token) {
		/* "images" should also find "image"; "faster" finds "fast". */
		var out = [token];
		if (token.length > 3 && /s$/.test(token)) { out.push(token.replace(/e?s$/, '')); }
		if (token.length > 4 && /(er|ed)$/.test(token)) { out.push(token.replace(/(er|ed)$/, '')); }
		if (token.length > 5 && /ing$/.test(token)) { out.push(token.replace(/ing$/, '')); }
		return out;
	}

	function score(it, tokens) {
		var total = 0;
		for (var i = 0; i < tokens.length; i++) {
			var best = 0;
			var fs = forms(tokens[i]);
			for (var j = 0; j < fs.length; j++) {
				var f = fs[j];
				if (it._l.indexOf(f) !== -1) { best = Math.max(best, new RegExp('(^|[^a-z0-9])' + f.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).test(it._l) ? 5 : 3); }
				else if (it._m.indexOf(f) !== -1) { best = Math.max(best, 2); }
				else if (it._h.indexOf(f) !== -1) { best = Math.max(best, 1); }
				else if (it._a.indexOf(f) !== -1) { best = Math.max(best, 1.5); }
				else if (it._x.indexOf(f) !== -1) { best = Math.max(best, 0.5); }
			}
			if (!best) { return 0; }
			total += best;
		}
		return total;
	}

	function close() {
		list.hidden = true;
		none.hidden = true;
		input.setAttribute('aria-expanded', 'false');
		input.removeAttribute('aria-activedescendant');
		active = -1;
	}

	function setActive(n) {
		var lis = list.children;
		if (!lis.length) { return; }
		active = (n + lis.length) % lis.length;
		for (var i = 0; i < lis.length; i++) {
			lis[i].classList.toggle('is-active', i === active);
			lis[i].setAttribute('aria-selected', i === active ? 'true' : 'false');
		}
		input.setAttribute('aria-activedescendant', lis[active].id);
		if (lis[active].scrollIntoView) { lis[active].scrollIntoView({ block: 'nearest' }); }
	}

	function go(it) {
		close();
		var target = new URL(it.u, window.location.href);
		var here = new URL(window.location.href);
		var same = target.searchParams.get('page') === here.searchParams.get('page') && target.searchParams.get('tab') === here.searchParams.get('tab');
		if (same && target.hash) {
			if (window.location.hash === target.hash) { reveal(); } else { window.location.hash = target.hash; }
		} else {
			window.location.href = it.u;
		}
	}

	function render() {
		if (broken) {
			none.textContent = 'Search could not load its list of settings. Reload the page; if this stays, use the section menu on the left.';
			none.hidden = !input.value.trim();
			return;
		}
		var q = input.value.toLowerCase().replace(/\s+/g, ' ').trim();
		list.textContent = '';
		shown = [];
		if (!q) { close(); return; }
		var tokens = q.split(' ');
		var hits = [];
		items.forEach(function (it, idx) {
			var sc = score(it, tokens);
			if (sc) { hits.push({ it: it, sc: sc + (it.h ? 0.1 : 0), i: idx }); }
		});
		hits.sort(function (a, b) { return b.sc - a.sc || a.i - b.i; });
		shown = hits.slice(0, 8).map(function (h) { return h.it; });
		if (!shown.length) {
			list.hidden = true;
			none.hidden = false;
			input.setAttribute('aria-expanded', 'false');
			return;
		}
		none.hidden = true;
		shown.forEach(function (it, n) {
			var li = document.createElement('li');
			li.id = 'slc-search-opt-' + n;
			li.setAttribute('role', 'option');
			li.setAttribute('aria-selected', 'false');
			var t = document.createElement('strong');
			t.textContent = it.l;
			var where = document.createElement('span');
			where.className = 'slc-search-where';
			where.textContent = it.s ? it.t + ' \u203A ' + it.s : it.t;
			li.appendChild(t);
			li.appendChild(where);
			if (it.h) {
				var h = document.createElement('span');
				h.className = 'slc-search-help';
				h.textContent = it.h.length > 120 ? it.h.slice(0, 117).replace(/\s+\S*$/, '') + '\u2026' : it.h;
				li.appendChild(h);
			}
			/* mousedown, not click: it fires before the input loses focus and closes the list. */
			li.addEventListener('mousedown', function (e) { e.preventDefault(); go(it); });
			list.appendChild(li);
		});
		list.hidden = false;
		input.setAttribute('aria-expanded', 'true');
		setActive(0);
	}

	input.addEventListener('input', render);
	input.addEventListener('focus', function () { if (input.value.trim()) { render(); } });
	input.addEventListener('keydown', function (e) {
		if (e.key === 'ArrowDown') { e.preventDefault(); if (list.hidden) { render(); } else { setActive(active + 1); } }
		else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
		else if (e.key === 'Enter') { if (!list.hidden && shown[active]) { e.preventDefault(); go(shown[active]); } else { e.preventDefault(); } }
		else if (e.key === 'Escape') { if (input.value) { input.value = ''; } close(); }
	});
	document.addEventListener('mousedown', function (e) {
		if (!e.target.closest || !e.target.closest('.slc-search')) { close(); }
	});
	/* Press / anywhere on the page to start searching. */
	document.addEventListener('keydown', function (e) {
		if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) { return; }
		var el = document.activeElement;
		var tag = el && el.tagName ? el.tagName.toLowerCase() : '';
		if (tag === 'input' || tag === 'textarea' || tag === 'select' || (el && el.isContentEditable)) { return; }
		e.preventDefault();
		input.focus();
		input.select();
	});
})();

/* Test tab: its own block, so it does not depend on the search box being on the page. */
(function () {
	'use strict';
	var app = document.querySelector('.slc-app');
	if (!app) { return; }
	/* Test tab: three tabs, filter chips, expand / collapse all groups, ticks, and open the row a link points at. */
	(function () {
		var wrap = app.querySelector('.slc-tpage');
		if (!wrap) { return; }
		var chips = wrap.querySelectorAll('[data-tfilter]');
		var rows = wrap.querySelectorAll('.slc-trow');
		var groups = wrap.querySelectorAll('.slc-tgroup');
		var empty = wrap.querySelector('.slc-tempty');
		var tabs = wrap.querySelectorAll('[data-ttab]');
		var panels = wrap.querySelectorAll('[data-tpanel]');
		var KEY = 'slc-ttab';
		function each(list, fn) { Array.prototype.forEach.call(list, fn); }
		function show(name, remember) {
			each(tabs, function (b) {
				var on = b.getAttribute('data-ttab') === name;
				b.classList.toggle('is-on', on);
				b.setAttribute('aria-selected', on ? 'true' : 'false');
				b.tabIndex = on ? 0 : -1;
			});
			each(panels, function (p) { p.hidden = p.getAttribute('data-tpanel') !== name; });
			if (remember) { try { window.sessionStorage.setItem(KEY, name); } catch (err) { /* storage can be blocked */ } }
		}
		function apply(filter) {
			each(chips, function (c) {
				var on = c.getAttribute('data-tfilter') === filter;
				c.classList.toggle('is-on', on);
				c.setAttribute('aria-pressed', on ? 'true' : 'false');
			});
			var shown = 0;
			each(rows, function (r) {
				var show_row = filter === 'all' || r.getAttribute('data-state') === filter;
				r.hidden = !show_row;
				if (show_row) { shown++; }
			});
			each(groups, function (g) {
				var visible = g.querySelectorAll('.slc-trow:not([hidden])').length;
				g.hidden = visible === 0;
				if (filter !== 'all' && visible) { g.open = true; }
			});
			if (empty) { empty.hidden = shown > 0; }
		}
		function reveal(id) {
			var row = document.getElementById(id);
			if (!row || !row.classList.contains('slc-trow')) { return; }
			show('tests', true);
			if (row.hidden) { apply('all'); }
			row.open = true;
			var group = row.closest('.slc-tgroup');
			if (group) { group.open = true; }
			if (row.scrollIntoView) { row.scrollIntoView({ block: 'center' }); }
		}
		wrap.addEventListener('click', function (e) {
			var tab = e.target.closest ? e.target.closest('[data-ttab]') : null;
			if (tab) { show(tab.getAttribute('data-ttab'), true); return; }
			var chip = e.target.closest ? e.target.closest('[data-tfilter]') : null;
			if (chip) { show('tests', true); apply(chip.getAttribute('data-tfilter')); return; }
			var tick = e.target.closest ? e.target.closest('.slc-tick') : null;
			if (tick) {
				e.preventDefault();
				var id = (tick.getAttribute('href') || '').slice(1);
				if (window.location.hash === '#' + id) { reveal(id); } else { window.location.hash = id; }
				return;
			}
			var all = e.target.closest ? e.target.closest('[data-tgroups]') : null;
			if (all) {
				var open = all.getAttribute('data-tgroups') === 'open';
				each(groups, function (g) { if (!g.hidden) { g.open = open; } });
			}
		});
		/* Arrow keys move between the tabs. */
		wrap.addEventListener('keydown', function (e) {
			var tab = e.target.closest ? e.target.closest('[data-ttab]') : null;
			if (!tab || (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft')) { return; }
			var list = Array.prototype.slice.call(tabs);
			var next = list[(list.indexOf(tab) + (e.key === 'ArrowRight' ? 1 : list.length - 1)) % list.length];
			e.preventDefault();
			show(next.getAttribute('data-ttab'), true);
			next.focus();
		});
		function openLinked() {
			var hash = window.location.hash || '';
			if (hash.indexOf('#slc-test-') !== 0) { return false; }
			reveal(hash.slice(1));
			return true;
		}
		window.addEventListener('hashchange', openLinked);
		/* Start on the tab that was open before (a button on a check sends the page back here), unless a link points at a row. */
		var saved = 'tests';
		try { saved = window.sessionStorage.getItem(KEY) || 'tests'; } catch (err) { saved = 'tests'; }
		if (!wrap.querySelector('[data-tpanel="' + saved + '"]')) { saved = 'tests'; }
		show(saved, false);
		openLinked();
	})();
})();

/* Test > How it works: the search box. Live results in a dropdown, like the settings search. Picking one jumps to it. */
(function () {
	'use strict';
	var app = document.querySelector('.slc-app');
	if (!app) { return; }
	var panel = app.querySelector('[data-tpanel="guide"]');
	var input = panel ? panel.querySelector('[data-gsearch]') : null;
	var list = panel ? panel.querySelector('[data-gsearch-list]') : null;
	if (!panel || !input || !list) { return; }
	var status = panel.querySelector('[data-gsearch-status]');
	var none = panel.querySelector('[data-gsearch-none]');
	var secs = panel.querySelectorAll('.slc-guide-sec');
	var LEAF = 'tbody tr, li, p.slc-guide-p, p.slc-guide-note, figure.slc-guide-code, pre.slc-guide-pre';
	var STOP = ' a an and are as at be by can do does for from how i in is it its just my of on or so that the this to was what when where which who why will with you your cache page pages saved site plugin speedlane ';
	var index = null;
	var active = -1;
	var shown = [];
	var timer = null;
	var flashTimer = null;
	function each(items, fn) { Array.prototype.forEach.call(items, fn); }
	function clean(s) { return (s || '').replace(/\s+/g, ' ').replace(/^\s+|\s+$/g, ''); }
	/* The words to look for: no little words, and a plural matches its singular. */
	function words(q) {
		var raw = q.toLowerCase().split(/[\s,;:!()"]+/).map(function (w) { return w.replace(/[?.]+$/, ''); }).filter(Boolean);
		var kept = raw.filter(function (w) { return STOP.indexOf(' ' + w + ' ') === -1; });
		return (kept.length ? kept : raw).map(function (w) {
			return w.length > 3 && /[^s]s$/.test(w) ? w.slice(0, -1) : w;
		});
	}
	/* A word is found when it starts a word of the text, so "hit" is not found inside "which". */
	function at(t, w) {
		var pos = t.indexOf(w), before;
		while (pos !== -1) {
			before = pos === 0 ? ' ' : t.charAt(pos - 1);
			if (!/[a-z0-9]/.test(before)) { return pos; }
			pos = t.indexOf(w, pos + 1);
		}
		return -1;
	}
	function count(t, list) {
		var n = 0;
		for (var i = 0; i < list.length; i++) { if (at(t, list[i]) !== -1) { n++; } }
		return n;
	}

	/* The list of things to find, made once from the page: one result per section, heading or fold, with the text under it. */
	function build() {
		var out = [];
		each(secs, function (sec) {
			var headEl = sec.querySelector('.slc-card-head');
			var body = sec.querySelector('.slc-guide');
			var h3 = headEl ? headEl.querySelector('h3') : null;
			var secTitle = clean(h3 ? h3.textContent : '');
			var groups = {};
			var order = [];
			var uid = 0;
			function group(key, title, trail, target) {
				if (!groups[key]) {
					groups[key] = { title: title, where: trail.join(' \u203A '), target: target, tl: title.toLowerCase(), leaves: [] };
					order.push(key);
				}
				return groups[key];
			}
			var top = group('sec', secTitle, ['How it works'], sec);
			var descEl = headEl ? headEl.querySelector('p') : null;
			if (descEl) { top.leaves.push({ t: clean(descEl.textContent), l: clean(descEl.textContent).toLowerCase() }); }
			if (body) {
				var heading = null;
				each(body.querySelectorAll('h4.slc-howto-title, ' + LEAF), function (el) {
					if (el.matches('h4.slc-howto-title')) {
						heading = { text: clean(el.textContent), el: el, g: null };
						return;
					}
					var text = clean(el.textContent);
					if (!text) { return; }
					var fold = el.closest('details.slc-proof');
					var summary = fold ? fold.querySelector('summary') : null;
					var g;
					if (fold && summary) {
						/* One result per fold, however many rows it holds. */
						g = fold._slcG;
						if (!g) {
							var trail = ['How it works', secTitle];
							if (heading) { trail.push(heading.text); }
							g = group('f' + (uid++), clean(summary.textContent), trail, fold);
							fold._slcG = g;
						}
					} else if (heading) {
						if (!heading.g) { heading.g = group('h' + (uid++), heading.text, ['How it works', secTitle], heading.el); }
						g = heading.g;
					} else {
						g = top;
					}
					g.leaves.push({ t: text, l: text.toLowerCase() });
				});
			}
			order.forEach(function (key) {
				var g = groups[key];
				if (g.leaves.length || key === 'sec') { out.push(g); }
			});
		});
		return out;
	}
	function snippet(text, list) {
		var lower = text.toLowerCase(), first = -1, i, p;
		for (i = 0; i < list.length; i++) {
			p = at(lower, list[i]);
			if (p !== -1 && (first === -1 || p < first)) { first = p; }
		}
		if (text.length <= 120) { return text; }
		var start = first > 40 ? first - 40 : 0;
		var piece = text.slice(start, start + 120).replace(/\s+\S*$/, '');
		if (start > 0) { piece = piece.replace(/^\S*\s+/, ''); }
		return (start > 0 ? '\u2026' : '') + piece + '\u2026';
	}

	function find(list, need) {
		var hits = [];
		index.forEach(function (g, idx) {
			var best = 0, bestLeaf = null, titleHits = count(g.tl, list);
			g.leaves.forEach(function (leaf) {
				var n = count(leaf.l, list);
				if (n > best) { best = n; bestLeaf = leaf; }
			});
			var n = Math.max(best, titleHits);
			if (n < need) { return; }
			hits.push({ g: g, sc: n * 2 + titleHits * 3 + (best === list.length ? 1 : 0), i: idx, leaf: bestLeaf });
		});
		hits.sort(function (a, b) { return b.sc - a.sc || a.i - b.i; });
		return hits;
	}

	function say(msg) { if (status) { status.textContent = msg; } }
	function close() {
		list.hidden = true;
		if (none) { none.hidden = true; }
		input.setAttribute('aria-expanded', 'false');
		input.removeAttribute('aria-activedescendant');
		active = -1;
	}
	function setActive(n) {
		var lis = list.children;
		if (!lis.length) { return; }
		active = (n + lis.length) % lis.length;
		for (var i = 0; i < lis.length; i++) {
			lis[i].classList.toggle('is-active', i === active);
			lis[i].setAttribute('aria-selected', i === active ? 'true' : 'false');
		}
		input.setAttribute('aria-activedescendant', lis[active].id);
		if (lis[active].scrollIntoView) { lis[active].scrollIntoView({ block: 'nearest' }); }
	}

	/* Jump to a result: open the folds around it, scroll to it, flash it. */
	function go(hit) {
		var target = hit.g.target;
		close();
		for (var d = target.tagName === 'DETAILS' ? target : (target.closest ? target.closest('details') : null); d; d = d.parentElement ? d.parentElement.closest('details') : null) { d.open = true; }
		var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		if (target.scrollIntoView) { target.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' }); }
		target.classList.remove('is-gfound');
		void target.offsetWidth; /* restart the flash if the same result is picked twice */
		target.classList.add('is-gfound');
		window.clearTimeout(flashTimer);
		flashTimer = window.setTimeout(function () { target.classList.remove('is-gfound'); }, 2600);
	}

	function render() {
		var q = clean(input.value);
		list.textContent = '';
		shown = [];
		if (!q) { close(); say(''); return; }
		if (!index) { index = build(); }
		var words_ = words(q);
		var need = words_.length;
		var hits = find(words_, need);
		var partial = false;
		/* Nothing has all the words: accept results that have most of them, then fewer, until something matches. */
		while (!hits.length && need > 1) {
			need--;
			hits = find(words_, need);
			partial = hits.length > 0;
		}
		shown = hits.slice(0, 8);
		if (!shown.length) {
			list.hidden = true;
			if (none) { none.hidden = false; }
			input.setAttribute('aria-expanded', 'false');
			say('');
			return;
		}
		if (none) { none.hidden = true; }
		shown.forEach(function (hit, n) {
			var li = document.createElement('li');
			li.id = 'slc-gsearch-opt-' + n;
			li.setAttribute('role', 'option');
			li.setAttribute('aria-selected', 'false');
			var t = document.createElement('strong');
			t.textContent = hit.g.title;
			var where = document.createElement('span');
			where.className = 'slc-search-where';
			where.textContent = hit.g.where;
			li.appendChild(t);
			if (hit.g.where) { li.appendChild(where); }
			if (hit.leaf && hit.leaf.t && hit.leaf.t !== hit.g.title) {
				var h = document.createElement('span');
				h.className = 'slc-search-help';
				h.textContent = snippet(hit.leaf.t, words_);
				li.appendChild(h);
			}
			/* mousedown, not click: it fires before the input loses focus and closes the list. */
			li.addEventListener('mousedown', function (e) { e.preventDefault(); go(hit); });
			list.appendChild(li);
		});
		list.hidden = false;
		input.setAttribute('aria-expanded', 'true');
		setActive(0);
		var tpl = input.getAttribute(partial ? 'data-t-partial' : 'data-t-found') || '';
		say(tpl.replace('{n}', shown.length));
	}

	input.addEventListener('input', function () {
		if (timer) { window.clearTimeout(timer); }
		timer = window.setTimeout(render, 60);
	});
	input.addEventListener('search', render);
	input.addEventListener('focus', function () { if (clean(input.value)) { render(); } });
	input.addEventListener('keydown', function (e) {
		if (e.key === 'ArrowDown') { e.preventDefault(); if (list.hidden) { render(); } else { setActive(active + 1); } }
		else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
		else if (e.key === 'Enter') { e.preventDefault(); if (timer) { window.clearTimeout(timer); render(); } if (!list.hidden && shown[active]) { go(shown[active]); } }
		else if (e.key === 'Escape') { if (input.value) { input.value = ''; } close(); say(''); e.stopPropagation(); }
	});
	document.addEventListener('mousedown', function (e) {
		if (!e.target.closest || !e.target.closest('.slc-guide-searchbar')) { close(); }
	});
})();

/* Test > How it works: the parts of the script fold out one by one. Open all / close all, and the contents links open their part. */
(function () {
	'use strict';
	var app = document.querySelector('.slc-app');
	if (!app) { return; }
	function openAround(el) {
		for (var d = el.tagName === 'DETAILS' ? el : (el.closest ? el.closest('details') : null); d; d = d.parentElement ? d.parentElement.closest('details') : null) { d.open = true; }
	}
	function jump(id) {
		var target = id ? document.getElementById(id) : null;
		if (!target || !/^slc-part-/.test(id)) { return false; }
		openAround(target);
		var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		if (target.scrollIntoView) { target.scrollIntoView({ block: 'start', behavior: calm ? 'auto' : 'smooth' }); }
		return true;
	}
	app.addEventListener('click', function (e) {
		var el = e.target.closest ? e.target.closest('[data-gparts], .slc-gparts-link') : null;
		if (!el) { return; }
		if (el.hasAttribute('data-gparts')) {
			var open = el.getAttribute('data-gparts') === 'open';
			Array.prototype.forEach.call(app.querySelectorAll('details.slc-gpart'), function (d) { d.open = open; });
			return;
		}
		if (jump((el.getAttribute('href') || '').replace(/^#/, ''))) { e.preventDefault(); }
	});
	window.addEventListener('hashchange', function () { jump(window.location.hash.replace(/^#/, '')); });
	if (window.location.hash) { jump(window.location.hash.replace(/^#/, '')); }
})();
