/*
 * Speedlane Cache - critical CSS and unused CSS generator (runs in the WordPress admin, Critical CSS tab).
 *
 * Critical mode: for every page, load it in a hidden same-origin frame at a desktop and a phone size, collect the
 * elements that are visible without scrolling, keep every CSS rule of the page's stylesheets that matches one of
 * them, merge the two results in the ORIGINAL rule order (so the cascade does not change) and post the CSS to the
 * server.
 *
 * Unused mode: the same frames, but the whole page counts, not only the first screen. The frame is scrolled to
 * the bottom first so styles that scripts add on the way (sticky header, entrance animations) show up. Every
 * stylesheet that is in the page's own HTML is reduced to the rules the page can use and posted as one part per
 * stylesheet, so the server can put each part back exactly where its stylesheet was and the cascade never changes.
 */
(function (root) {
	'use strict';

	var DEVICES = [
		{ name: 'desktop', w: 1440, h: 900 },
		{ name: 'mobile', w: 390, h: 844 }
	];
	var FOLD_EXTRA = 100; // px below the viewport that still count as "above the fold".

	/* ---------------------------------------------------------------
	 * Extraction (pure functions on a document, testable without WordPress)
	 * ------------------------------------------------------------- */

	var STATE_PSEUDO = /:(?:hover|focus|focus-within|focus-visible|active|visited|target|any-link|link)(?![\w-])/gi;
	var ELEMENT_PSEUDO = /::?(?:before|after|first-line|first-letter|selection|placeholder|backdrop|marker|cue|file-selector-button|-[a-z-]+)(?:\([^)]*\))?/gi;

	function splitSelectors(text) {
		var out = [], depth = 0, quote = '', cur = '', i, c;
		for (i = 0; i < text.length; i++) {
			c = text.charAt(i);
			if (quote) {
				cur += c;
				if (c === '\\') { cur += text.charAt(++i); } else if (c === quote) { quote = ''; }
				continue;
			}
			if (c === '"' || c === "'") { quote = c; cur += c; continue; }
			if (c === '(' || c === '[') { depth++; } else if (c === ')' || c === ']') { depth--; }
			if (c === ',' && depth === 0) { out.push(cur); cur = ''; continue; }
			cur += c;
		}
		if (cur.trim()) { out.push(cur); }
		return out;
	}

	function normalizeSelector(sel) {
		sel = sel.replace(STATE_PSEUDO, '').replace(ELEMENT_PSEUDO, '').trim();
		if (sel === '') { return '*'; }
		if (/[>+~]$/.test(sel)) { sel += '*'; }
		return sel;
	}

	/*
	 * Unused mode only. Styles that a script adds after the page loaded (a class like "is-open") would never match
	 * what is in the page right now, so a selector that does not match gets a second chance with those classes and
	 * with aria / open / hidden attributes taken out. Taking them out only ever keeps more rules, never fewer.
	 */
	var STATE_WORDS = 'active|actived|open|opened|opening|closing|close|closed|show|shown|showing|visible|hidden|expanded|collapsed|collapse|sticky|stuck|fixed|pinned|current|selected|checked|disabled|enabled|loading|loaded|animated|animating|error|invalid|valid|success|sent|failed|submitting|sending|focused|dragging|dragover|empty|filled|scrolled|scrolling|inview|hide|on|off|in|out|ready|toggled|clicked|touch|hovered|hover|focus';
	var STATE_CLASS = new RegExp('\\.(?:[\\w-]*[-_])?(?:' + STATE_WORDS + ')(?:--?[\\w-]+)?(?![\\w-])', 'gi');
	var STATE_ATTR = /\[\s*(?:aria-[\w-]+|open|hidden|inert|disabled|checked|selected)\s*(?:[~|^$*]?=\s*(?:"[^"]*"|'[^']*'|[^\]]*))?\]/gi;

	function relaxSelector(sel) {
		var base = normalizeSelector(sel);
		var out = base.replace(STATE_ATTR, '').replace(STATE_CLASS, '').trim();
		if (out === base) { return null; }
		if (out === '') { return '*'; }
		if (/^[>+~]/.test(out)) { out = '*' + out; }
		if (/[>+~]$/.test(out)) { out += '*'; }
		return out;
	}

	var CLASS_ID_TOKEN = /[.#]((?:[\w-]|\\.)+)/g;

	/** True when every class and id named in the selector appears somewhere in the page (markup, inline scripts, settings). */
	function allMentioned(sel, tokens) {
		var m, n = 0;
		CLASS_ID_TOKEN.lastIndex = 0;
		while ((m = CLASS_ID_TOKEN.exec(sel))) {
			n++;
			if (!tokens.has(m[1].replace(/\\(.)/g, '$1'))) { return false; }
		}
		return n > 0;
	}

	/** Elements that are rendered and start above the fold. */
	function criticalElements(doc, win, fold) {
		var set = new Set();
		var all = doc.documentElement.getElementsByTagName('*');
		set.add(doc.documentElement);
		var i, el, r, rects;
		for (i = 0; i < all.length; i++) {
			el = all[i];
			if (el.tagName === 'SCRIPT' || el.tagName === 'STYLE' || el.tagName === 'META' || el.tagName === 'LINK' || el.tagName === 'TITLE' || el.tagName === 'NOSCRIPT' || el.tagName === 'TEMPLATE') {
				continue;
			}
			rects = el.getClientRects();
			if (rects.length === 0) {
				// display:none is skipped, display:contents has no box but its rules still apply.
				if (el.parentNode && el.ownerDocument.defaultView.getComputedStyle(el).display === 'contents') {
					set.add(el);
				}
				continue;
			}
			r = rects[0];
			if (r.top < fold && (r.bottom > -1 || r.height === 0)) {
				set.add(el);
			}
		}
		return set;
	}

	function absolutizeUrls(text, base) {
		if (!base) { return text; }
		return text.replace(/url\(\s*(['"]?)([^'")]+?)\1\s*\)/g, function (m, q, u) {
			if (/^(?:[a-z][a-z0-9+.-]*:|\/\/|#)/i.test(u)) { return m; }
			try { return 'url(' + q + new URL(u, base).href + q + ')'; } catch (e) { return m; }
		});
	}

	function sortedKeys(obj) {
		return Object.keys(obj).map(Number).sort(function (a, b) { return a - b; });
	}

	/** One merged result for a page: sheets in document order, each a tree that mirrors the stylesheet's rule indexes. */
	function Collector() {
		this.order = [];
		this.sheets = {};
		this.skipped = {};
	}
	Collector.prototype.sheet = function (key, media) {
		if (!this.sheets[key]) {
			this.sheets[key] = { media: media, root: { kids: {} } };
		}
		return this.sheets[key];
	};
	Collector.prototype.ensureOrder = function (key) {
		if (this.order.indexOf(key) === -1) { this.order.push(key); }
	};
	function nodeAt(root, path, headers) {
		var n = root, i;
		for (i = 0; i < path.length; i++) {
			if (!n.kids[path[i]]) { n.kids[path[i]] = { kids: {} }; }
			n = n.kids[path[i]];
			if (headers && headers[i] !== undefined) { n.header = headers[i]; }
		}
		return n;
	}
	function emitKids(n) {
		return sortedKeys(n.kids).map(function (k) { return emitNode(n.kids[k]); }).join('');
	}
	function emitNode(n) {
		if (n.text !== undefined) { return n.text; }
		var inner = emitKids(n);
		return inner && n.header ? n.header + '{' + inner + '}' : '';
	}
	Collector.prototype.css = function () {
		var self = this;
		return this.order.map(function (key) {
			var s = self.sheets[key];
			var inner = emitKids(s.root);
			if (!inner) { return ''; }
			if (s.media && !/^\s*(all)?\s*$/i.test(s.media)) { return '@media ' + s.media + '{' + inner + '}'; }
			return inner;
		}).join('');
	};

	/**
	 * Unused mode: one Collector per stylesheet link in the page, so each part can be put back where its
	 * stylesheet was. An @import-ed sheet belongs to the part of the stylesheet that imports it.
	 */
	function PartSet() {
		this.parts = {};
		this.order = [];
		this.bad = {};
		this.cur = null;
		this.skipped = {};
	}
	PartSet.prototype.begin = function (href) {
		if (!this.parts[href]) {
			this.parts[href] = new Collector();
			this.order.push(href);
		}
		this.cur = this.parts[href];
	};
	PartSet.prototype.sheet = function (key, media) { return this.cur.sheet(key, media); };
	PartSet.prototype.ensureOrder = function (key) { this.cur.ensureOrder(key); };
	PartSet.prototype.result = function () {
		var self = this;
		return this.order.filter(function (h) { return !self.bad[h]; }).map(function (h) {
			return { href: h, css: self.parts[h].css() };
		});
	};

	function headerOf(rule) {
		var t = rule.cssText;
		return t.slice(0, t.indexOf('{')).trim();
	}

	/**
	 * Add what is critical (mode "critical") or what the page can use at all (mode "unused") for one loaded
	 * document to the collector.
	 * opts: { fold, safelist: [string], mode, staticHrefs: [string] (unused mode: stylesheets in the page's own HTML) }
	 * Returns, in unused mode, the size in characters of the style rules that were looked at.
	 */
	function extract(doc, win, opts, collector) {
		var unused = opts.mode === 'unused';
		var critical = unused ? null : criticalElements(doc, win, opts.fold);
		var cache = new Map();
		var safelist = opts.safelist || [];
		var kept = [];        // rule texts kept on this pass, used to decide about @font-face / @keyframes
		var deferred = [];    // { node, name(s) }
		var seen = 0;
		var tokens = null;
		var inlineCss = '';

		if (unused) {
			tokens = new Set(doc.documentElement.outerHTML.match(/[\w-]+/g) || []);
			Array.prototype.forEach.call(doc.querySelectorAll('style'), function (el) { inlineCss += el.textContent + '\n'; });
		}

		function anyMatch(sel) {
			var list = doc.querySelectorAll(sel), j;
			if (unused) { return list.length > 0; }
			for (j = 0; j < list.length; j++) {
				if (critical.has(list[j])) { return true; }
			}
			return false;
		}

		function selectorMatches(selectorText) {
			if (cache.has(selectorText)) { return cache.get(selectorText); }
			var hit = false, i, parts = splitSelectors(selectorText);
			for (i = 0; i < safelist.length && !hit; i++) {
				if (safelist[i] && selectorText.indexOf(safelist[i]) !== -1) { hit = true; }
			}
			for (i = 0; i < parts.length && !hit; i++) {
				var sel = normalizeSelector(parts[i]);
				try {
					hit = anyMatch(sel);
					if (!hit && unused) {
						var relaxed = relaxSelector(parts[i]);
						if (relaxed && relaxed !== sel) { hit = anyMatch(relaxed); }
						if (!hit && allMentioned(parts[i], tokens)) { hit = true; }
					}
				} catch (e) {
					hit = true; // cannot evaluate (nesting, unusual syntax): keep, it is safe
				}
			}
			cache.set(selectorText, hit);
			return hit;
		}

		function walkRules(rules, path, headers, root, base, sheetKey) {
			var i, rule, text, node, p;
			for (i = 0; i < rules.length; i++) {
				rule = rules[i];
				p = path.concat(i);
				var t = rule.type;
				if (t === 1) { // style rule
					if (selectorMatches(rule.selectorText)) {
						text = absolutizeUrls(rule.cssText, base);
						nodeAt(root, p, headers).text = text;
						kept.push(text);
					}
				} else if (t === 3) { // @import: its sheet is handled as a sheet of its own, placed before this one
					if (rule.styleSheet) { processSheet(rule.styleSheet, rule.href); }
				} else if (t === 5) { // @font-face
					if (unused) {
						// Cheap (the browser only downloads a font that is used) and a font may be named by a script or an inline style.
						nodeAt(root, p, headers).text = absolutizeUrls(rule.cssText, base);
					} else {
						deferred.push({ root: root, path: p, headers: headers, kind: 'font', rule: rule, base: base });
					}
				} else if (t === 7) { // @keyframes
					if (unused) {
						// Always kept: a stylesheet that changes later may start to use an animation that another one defines.
						nodeAt(root, p, headers).text = absolutizeUrls(rule.cssText, base);
					} else {
						deferred.push({ root: root, path: p, headers: headers, kind: 'anim', rule: rule, base: base });
					}
				} else if (t === 10 || t === 6 || t === 2) {
					// Checked before the grouping rules: newer browsers give @page a cssRules list too.
					if (unused && t !== 2) { nodeAt(root, p, headers).text = rule.cssText; } // @namespace, @page
					continue; // @charset is never needed in an inline style
				} else if (t === 4 || t === 12 || (rule.cssRules && t !== 1)) {
					// @media, @supports, @layer {...}, @container...
					var h = headerOf(rule);
					if (!unused && /^@media\s+print\b/i.test(h) && h.indexOf(',') === -1) { continue; }
					walkRules(rule.cssRules, p, headers.concat(h), root, base, sheetKey);
				} else if (rule.cssText && (unused || /^@(?:property|layer[^{]*;)/i.test(rule.cssText.trim()))) {
					nodeAt(root, p, headers).text = rule.cssText; // @property, @layer a, b; and in unused mode any other at-rule
				}
			}
		}

		function processSheet(sheet, href) {
			var key = sheet.href || href;
			if (!key) { return; }
			var media = sheet.media ? sheet.media.mediaText : '';
			if (/^\s*print\s*$/i.test(media) || sheet.disabled) { return; }
			var rules;
			try { rules = sheet.cssRules; } catch (e) { collector.skipped[key] = true; return; }
			if (!rules) { collector.skipped[key] = true; return; }
			var s = collector.sheet(key, media);
			if (unused) {
				// Size of the stylesheet as the server will compare it: whitespace collapsed like the saved result.
				for (var r = 0; r < rules.length; r++) {
					seen += rules[r].cssText.replace(/\s+/g, ' ').replace(/ ?([{};,>]) ?/g, '$1').length;
				}
			}
			walkRules(rules, [], [], s.root, key, key);
			collector.ensureOrder(key);
		}

		var sheets = doc.styleSheets, i, owner;
		if (unused) {
			var statics = opts.staticHrefs || [];
			for (i = 0; i < sheets.length; i++) {
				var sh = sheets[i];
				owner = sh.ownerNode;
				if (!owner || owner.tagName !== 'LINK' || !sh.href || sh.disabled) { continue; }
				if (statics.indexOf(sh.href) === -1) { continue; } // added by a script after the page loaded: it stays as it is
				if (!/^\s*(?:all|screen)?\s*$/i.test(sh.media ? sh.media.mediaText : '')) { continue; }
				var skippedBefore = Object.keys(collector.skipped).length;
				collector.begin(sh.href);
				processSheet(sh);
				if (Object.keys(collector.skipped).length > skippedBefore) { collector.bad[sh.href] = true; } // part of it could not be read: keep the stylesheet whole
			}
		} else {
			for (i = 0; i < sheets.length; i++) {
				owner = sheets[i].ownerNode;
				if (owner && owner.tagName === 'LINK' && sheets[i].href) {
					processSheet(sheets[i]);
				}
			}
		}

		// Critical mode: @font-face and @keyframes only when the kept rules mention them (unused mode keeps both always).
		var haystack = kept.join('\n') + (unused ? '\n' + inlineCss : '');
		deferred.forEach(function (d) {
			var name, ok = false;
			if (d.kind === 'font') {
				name = (d.rule.style.getPropertyValue('font-family') || '').replace(/^["'\s]+|["'\s]+$/g, '');
				ok = name && haystack.indexOf(name) !== -1;
			} else {
				name = d.rule.name;
				ok = name && (haystack.indexOf(name) !== -1 || (tokens && tokens.has(name)));
			}
			if (ok) {
				var node = nodeAt(d.root, d.path, d.headers);
				node.text = absolutizeUrls(d.rule.cssText, d.base);
			}
		});
		return seen;
	}

	/* ---------------------------------------------------------------
	 * Loading pages in a hidden frame
	 * ------------------------------------------------------------- */

	function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

	function loadFrame(url, dev) {
		return new Promise(function (resolve, reject) {
			var f = document.createElement('iframe');
			f.setAttribute('aria-hidden', 'true');
			f.tabIndex = -1;
			// The page may not navigate the admin away, open windows or dialogs, or take the keyboard.
			f.setAttribute('sandbox', 'allow-same-origin allow-scripts');
			f.setAttribute('inert', '');
			f.style.cssText = 'position:fixed;left:-30000px;top:0;border:0;opacity:0;pointer-events:none;width:' + dev.w + 'px;height:' + dev.h + 'px';
			var timer = setTimeout(function () { f.remove(); reject(new Error('The page took longer than 40 seconds to load.')); }, 40000);
			f.onload = function () {
				clearTimeout(timer);
				var doc, win;
				try { doc = f.contentDocument; win = f.contentWindow; doc.documentElement.tagName; } catch (e) {
					f.remove();
					reject(new Error('The browser blocked access to the page. Open this admin screen on the same address as the site (same www / https).'));
					return;
				}
				if (!doc || !doc.body || !doc.styleSheets) { f.remove(); reject(new Error('The page could not be displayed in a frame (blocked by the site or the server).')); return; }
				var fonts = doc.fonts && doc.fonts.ready ? Promise.race([doc.fonts.ready, sleep(4000)]) : Promise.resolve();
				fonts.then(function () { return sleep(1500); }).then(function () { resolve({ frame: f, doc: doc, win: win }); });
			};
			f.src = url;
			document.body.appendChild(f);
		});
	}

	function withParam(url, param, phone) {
		// slc_dev=mobile asks the site to build the page for a phone (see SLC_Critical::boot), as the phone copy will be.
		return url + (url.indexOf('?') === -1 ? '?' : '&') + param + '=' + Date.now() + (phone ? '&slc_dev=mobile' : '');
	}

	/** Scroll the frame to the bottom in steps, so lazy content and scroll-driven classes appear. */
	function exercise(win, doc) {
		return new Promise(function (resolve) {
			var y = 0, n = 0, step = Math.max(300, (win.innerHeight || 800) - 100);
			function height() { return Math.max(doc.documentElement.scrollHeight, doc.body ? doc.body.scrollHeight : 0); }
			(function next() {
				if (y >= height() || n > 60) {
					win.scrollTo(0, height());
					setTimeout(resolve, 700);
					return;
				}
				win.scrollTo(0, y);
				y += step;
				n++;
				setTimeout(next, 120);
			})();
		});
	}

	/** The stylesheets that are in the page's own HTML (not added later by a script), as absolute addresses. */
	function staticHrefs(requestUrl, pageUrl) {
		return fetch(requestUrl, { credentials: 'same-origin' }).then(function (r) {
			if (!r.ok) { throw new Error('The page answered with error ' + r.status + '.'); }
			return r.text();
		}).then(function (html) {
			var d = new DOMParser().parseFromString(html, 'text/html'), out = [];
			Array.prototype.forEach.call(d.querySelectorAll('link[rel~="stylesheet"][href]'), function (a) {
				if (a.closest('noscript')) { return; }
				try { out.push(new URL(a.getAttribute('href'), pageUrl).href); } catch (e) { /* not a usable address */ }
			});
			return out;
		});
	}

	/**
	 * CSS for one page.
	 * mode "critical" (default): resolves { css, skipped:[hrefs] }.
	 * mode "unused": resolves { css, parts:[{ href, css }], before, skipped:[hrefs] }; css is all parts joined (empty = nothing found).
	 */
	function generate(url, param, safelist, mode, split) {
		var unused = mode === 'unused';
		var collector = unused ? new PartSet() : new Collector();
		// Critical mode with a separate phone copy: the same pass also fills one collector per device.
		var perDevice = (!unused && split) ? { desktop: new Collector(), mobile: new Collector() } : null;
		var chain = Promise.resolve();
		var statics = [], before = 0;
		if (unused) {
			chain = chain.then(function () { return staticHrefs(withParam(url, param), url); }).then(function (h) { statics = h; });
		}
		DEVICES.forEach(function (dev) {
			chain = chain.then(function () {
				return loadFrame(withParam(url, param, !!perDevice && dev.name === 'mobile'), dev).then(function (r) {
					var o = { fold: dev.h + FOLD_EXTRA, safelist: safelist, mode: unused ? 'unused' : 'critical', staticHrefs: statics };
					var work;
					try {
						before = Math.max(before, extract(r.doc, r.win, o, collector) || 0);
						if (perDevice && perDevice[dev.name]) { extract(r.doc, r.win, o, perDevice[dev.name]); }
						// Unused mode looks twice: as the page loads, and again after scrolling to the bottom.
						work = unused ? exercise(r.win, r.doc).then(function () { before = Math.max(before, extract(r.doc, r.win, o, collector) || 0); }) : Promise.resolve();
					} catch (e) {
						r.frame.remove();
						throw e;
					}
					return work.then(function () { r.frame.remove(); }, function (e) { r.frame.remove(); throw e; });
				});
			});
		});
		return chain.then(function () {
			if (!unused) {
				var out = { css: collector.css(), skipped: Object.keys(collector.skipped) };
				if (perDevice) { out.desktop = perDevice.desktop.css(); out.mobile = perDevice.mobile.css(); }
				return out;
			}
			var parts = collector.result();
			return { css: parts.map(function (p) { return p.css; }).join(''), parts: parts, before: before, skipped: Object.keys(collector.skipped) };
		});
	}

	/* Exposed for tests. */
	root.SLC_CC_Core = { extract: extract, Collector: Collector, PartSet: PartSet, splitSelectors: splitSelectors, normalizeSelector: normalizeSelector, relaxSelector: relaxSelector, generate: generate };

	/* ---------------------------------------------------------------
	 * Admin screen: one panel for critical CSS (ids "slc-cc-*") and one for unused CSS (ids "slc-uc-*").
	 * Only one page is worked on at a time, across both panels.
	 * ------------------------------------------------------------- */

	var C = root.SLC_CC;
	if (!C || !root.document) { return; }

	function post(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', C.nonce);
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); });
	}

	var MODES = {
		critical: { prefix: 'cc', safelistId: 'slc_critical_safelist', save: 'slc_critical_save', del: 'slc_critical_delete', clear: 'slc_critical_clear', noun: 'critical CSS', builtin: [] },
		unused: { prefix: 'uc', safelistId: 'slc_unused_safelist', save: 'slc_unused_save', del: 'slc_unused_delete', clear: 'slc_unused_clear', noun: 'unused CSS removal', builtin: (C.unused && C.unused.builtin) || [] }
	};
	var panels = [], running = false;

	function setRunningAll(on) {
		running = on;
		panels.forEach(function (p) { p.setRunning(on); });
	}

	function makePanel(mode) {
		var M = MODES[mode];
		var table = document.getElementById('slc-' + M.prefix + '-table');
		var progress = document.getElementById('slc-' + M.prefix + '-progress');
		if (!table || !progress) { return; }
		var buttons = {}, stopFlag = false;
		['missing', 'all', 'stop', 'clear', 'add'].forEach(function (k) { buttons[k] = document.getElementById('slc-' + M.prefix + '-' + k); });
		var urlInput = document.getElementById('slc-' + M.prefix + '-url');

		function safelist() {
			var el = document.getElementById(M.safelistId);
			var mine = el ? el.value.split(/\r?\n/).map(function (s) { return s.trim(); }).filter(Boolean) : [];
			return M.builtin.concat(mine);
		}
		function say(msg, bad) {
			progress.textContent = msg;
			progress.classList.toggle('is-bad', !!bad);
		}
		function rowFor(url) {
			var rows = table.tBodies[0].rows, i;
			for (i = 0; i < rows.length; i++) { if (rows[i].getAttribute('data-url') === url) { return rows[i]; } }
			var tr = table.tBodies[0].insertRow(0);
			tr.setAttribute('data-url', url);
			tr.setAttribute('data-done', '0');
			tr.innerHTML = '<td></td><td class="slc-cc-status"></td><td class="slc-cc-size"></td><td><button type="button" class="button-link" data-act="gen">Generate</button> &nbsp; <button type="button" class="button-link" data-act="del">Delete</button></td>';
			var a = document.createElement('a');
			a.href = url; a.target = '_blank'; a.rel = 'noopener';
			try { a.textContent = new URL(url).pathname || '/'; } catch (e) { a.textContent = url; }
			tr.cells[0].appendChild(a);
			return tr;
		}
		function setRow(tr, status, size, done) {
			tr.querySelector('.slc-cc-status').textContent = status;
			if (size !== null) { tr.querySelector('.slc-cc-size').textContent = size; }
			if (done !== null) { tr.setAttribute('data-done', done ? '1' : '0'); }
		}
		function doneText(d) {
			return 'Generated ' + d.ago + (d.saved ? ', ' + d.saved + '% smaller' : '');
		}

		function runOne(url) {
			var tr = rowFor(url);
			setRow(tr, 'Working...', null, null);
			return generate(url, C.param, safelist(), mode, mode === 'critical' && !!C.split).then(function (res) {
				if (!res.css && mode === 'critical') { throw new Error('No CSS found. Is the page empty?'); }
				if (mode === 'unused' && !res.parts.length) { throw new Error('No stylesheet of this page could be read by the browser, so nothing can be removed.'); }
				var data = mode === 'unused' ? { url: url, data: JSON.stringify({ parts: res.parts, before: res.before }) } : { url: url, css: res.css, css_desktop: res.desktop || '', css_mobile: res.mobile || '' };
				return post(M.save, data).then(function (j) {
					if (!j.success) { throw new Error(j.data && j.data.message ? j.data.message : 'Saving failed.'); }
					setRow(tr, doneText(j.data), j.data.size, true);
					return res.skipped.length;
				});
			}).catch(function (e) {
				setRow(tr, 'Failed: ' + e.message, null, null);
				throw e;
			});
		}

		function runQueue(urls) {
			if (running || !urls.length) { return; }
			setRunningAll(true);
			stopFlag = false;
			var done = 0, failed = 0, skippedSheets = 0, lastError = '';
			var chain = Promise.resolve();
			urls.forEach(function (url) {
				chain = chain.then(function () {
					if (stopFlag) { return; }
					say('Generating ' + (done + failed + 1) + ' of ' + urls.length + ': ' + url);
					return runOne(url).then(function (s) { done++; skippedSheets += s; }, function (e) { failed++; lastError = e.message; });
				});
			});
			chain.then(function () {
				setRunningAll(false);
				var msg = (stopFlag ? 'Stopped. ' : 'Finished. ') + done + ' generated' + (failed ? ', ' + failed + ' failed (' + lastError + ')' : '') + '.';
				if (skippedSheets) { msg += ' Some external stylesheets could not be read by the browser; they stay as they are.'; }
				say(msg, failed > 0 && done === 0);
			});
		}

		function allUrls(onlyMissing) {
			var out = [];
			Array.prototype.forEach.call(table.tBodies[0].rows, function (tr) {
				if (!onlyMissing || tr.getAttribute('data-done') !== '1') { out.push(tr.getAttribute('data-url')); }
			});
			return out;
		}

		buttons.missing.addEventListener('click', function () {
			var u = allUrls(true);
			if (!u.length) { say('Every listed page already has ' + M.noun + '.'); return; }
			runQueue(u);
		});
		buttons.all.addEventListener('click', function () { runQueue(allUrls(false)); });
		buttons.stop.addEventListener('click', function () { stopFlag = true; say('Stopping after the current page...'); });
		buttons.add.addEventListener('click', function () {
			var u = urlInput.value.trim();
			if (!/^https?:\/\//i.test(u)) { say('Enter a full URL starting with http:// or https://', true); return; }
			runQueue([u]);
		});
		buttons.clear.addEventListener('click', function () {
			var q = mode === 'unused'
				? 'Delete all generated unused CSS data? Pages will load their full style files again until you generate it again.'
				: 'Delete all generated critical CSS? Pages will load their CSS normally until you generate it again.';
			if (!root.confirm(q)) { return; }
			post(M.clear).then(function () {
				Array.prototype.forEach.call(table.tBodies[0].rows, function (tr) { setRow(tr, 'Not generated', '', false); });
				say('Deleted.');
			});
		});
		table.addEventListener('click', function (e) {
			var b = e.target.closest('button[data-act]');
			if (!b || running) { return; }
			var tr = b.closest('tr'), url = tr.getAttribute('data-url');
			if (b.getAttribute('data-act') === 'gen') {
				runQueue([url]);
			} else {
				post(M.del, { url: url }).then(function (j) {
					if (j.success) { setRow(tr, 'Not generated', '', false); }
				});
			}
		});

		panels.push({
			setRunning: function (on) {
				['missing', 'all', 'clear', 'add'].forEach(function (k) { buttons[k].disabled = on; });
				buttons.stop.disabled = !on;
				table.querySelectorAll('button').forEach(function (b) { b.disabled = on; });
			}
		});
	}

	function init() {
		makePanel('critical');
		makePanel('unused');
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})(typeof window !== 'undefined' ? window : this);
