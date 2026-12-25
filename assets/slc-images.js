/* Speedlane Cache - image conversion screen (WordPress admin, Images tab). */
(function () {
	'use strict';
	var C = window.SLC_IMG;
	if (!C) { return; }

	function post(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', C.nonce);
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) {
			return r.text().then(function (t) {
				try {
					return JSON.parse(t);
				} catch (e) {
					var hint = r.status === 403 ? ' Blocked by a firewall (Imunify360 / ModSecurity / Cloudflare) - whitelist admin-ajax.php.' :
						(r.status === 502 || r.status === 503 || r.status === 504 || r.status === 524) ? ' The server timed out or restarted while converting.' :
						r.status >= 500 ? ' PHP crashed (likely out of memory) - check the PHP error log.' :
						' The server sent a web page instead of JSON (login redirect, security page or a PHP error).';
					throw new Error('Server error (HTTP ' + r.status + ').' + hint);
				}
			});
		});
	}

	function init() {
		var el = {}, running = false, stop = false;
		['run', 'force', 'stop', 'test', 'delete', 'progress', 'done', 'todo', 'webp', 'avif', 'bar'].forEach(function (k) { el[k] = document.getElementById('slc-img-' + k); });
		if (!el.run) { return; }

		function say(msg, bad) { el.progress.textContent = msg; el.progress.classList.toggle('is-bad', !!bad); }
		function setRunning(on) {
			running = on;
			['run', 'force', 'test', 'delete'].forEach(function (k) { el[k].disabled = on; });
			el.stop.disabled = !on;
			if (!on && typeof loadList === 'function') { loadList(); }
		}

		// ---- Image list: converted / not converted ----
		var L = { filter: 'all', page: 1, pages: 1 };
		var rowsEl = document.getElementById('slc-img-rows');
		var prevEl = document.getElementById('slc-img-prev');
		var nextEl = document.getElementById('slc-img-next');
		var infoEl = document.getElementById('slc-img-pageinfo');
		var filterBtns = document.querySelectorAll('#slc-img-filters [data-filter]');

		function loadList() {
			if (!rowsEl) { return; }
			post('slc_img_list', { filter: L.filter, page: L.page }).then(function (j) {
				if (!j.success) { rowsEl.innerHTML = '<tr><td colspan="6">Could not load the list.</td></tr>'; return; }
				var d = j.data;
				L.page = d.page; L.pages = d.pages;
				rowsEl.innerHTML = d.rows;
				infoEl.textContent = d.total + ' images - page ' + d.page + ' of ' + d.pages;
				prevEl.disabled = d.page <= 1;
				nextEl.disabled = d.page >= d.pages;
			}).catch(function () { rowsEl.innerHTML = '<tr><td colspan="6">Could not load the list.</td></tr>'; });
		}
		Array.prototype.forEach.call(filterBtns, function (b) {
			b.addEventListener('click', function () {
				L.filter = b.getAttribute('data-filter'); L.page = 1;
				Array.prototype.forEach.call(filterBtns, function (x) { x.classList.toggle('is-on', x === b); });
				loadList();
			});
		});
		if (prevEl) { prevEl.addEventListener('click', function () { if (L.page > 1) { L.page--; loadList(); } }); }
		if (nextEl) { nextEl.addEventListener('click', function () { if (L.page < L.pages) { L.page++; loadList(); } }); }
		loadList();
		function showCounts(d) {
			el.done.textContent = d.done;
			el.todo.textContent = d.todo;
			el.webp.textContent = d.webp;
			el.avif.textContent = d.avif;
			var all = d.done + d.todo;
			el.bar.style.width = (all ? Math.round(100 * d.done / all) : 0) + '%';
		}
		function fail(e) { setRunning(false); say(e && e.message ? e.message : 'Request failed. Try again.', true); }

		// Asks the site for a converted image like a browser does. Run by hand ("Test serving") and
		// automatically after a conversion; the server side fixes the usual cause by itself.
		function runTest(prefix) {
			say(prefix + 'Testing how images are served...');
			return post('slc_img_test').then(function (j) {
				if (!j.success) { say(prefix ? prefix.trim() : (j.data && j.data.message ? j.data.message : 'Test failed.'), !prefix); return; }
				say(prefix + j.data.message, !j.data.ok);
				if (j.data.counts) { showCounts(j.data.counts); }
			}).catch(fail);
		}

		function loop(force, total, tries) {
			tries = tries || 0;
			if (stop) { setRunning(false); say('Stopped. ' + total + ' images done in this run.'); return; }
			post('slc_img_batch', force ? { force: 1 } : {}).then(function (j) {
				if (!j.success) { fail(j.data); return; }
				total += j.data.processed;
				showCounts(j.data);
				if (j.data.todo > 0 && j.data.processed > 0) {
					say('Converting... ' + j.data.todo + ' left');
					loop(force, total, 0);
				} else {
					setRunning(false);
					var done = 'Finished. ' + total + ' images processed in this run. ';
					say(done);
					if (total > 0) { runTest(done); }
				}
			}).catch(function (e) {
				// The image that crashed is already marked as tried, so the next request skips it.
				if (tries < 2) {
					say('Server hiccup, retrying (' + (tries + 1) + '/2)...');
					setTimeout(function () { loop(force, total, tries + 1); }, 1500);
				} else {
					fail(e);
				}
			});
		}
		function start(force) {
			if (running) { return; }
			stop = false;
			setRunning(true);
			say('Starting...');
			if (force) {
				post('slc_img_reset').then(function (j) { if (!j.success) { fail(j.data); return; } showCounts(j.data); loop(true, 0, 0); }).catch(fail);
			} else {
				loop(false, 0, 0);
			}
		}

		el.run.addEventListener('click', function () { start(false); });
		el.force.addEventListener('click', function () { if (window.confirm('Convert every image again with the current quality settings? This can take a while on a big library.')) { start(true); } });
		el.stop.addEventListener('click', function () { stop = true; say('Stopping after the current batch...'); });
		el.test.addEventListener('click', function () { runTest(''); });
		el['delete'].addEventListener('click', function () {
			if (!window.confirm('Delete every .webp / .avif copy of your images? Visitors get the original JPEG/PNG again until you convert.')) { return; }
			setRunning(true);
			say('Deleting...');
			post('slc_img_delete_all').then(function (j) {
				setRunning(false);
				if (!j.success) { say('Failed.', true); return; }
				showCounts(j.data);
				say('Deleted ' + j.data.deleted + ' files.');
			}).catch(fail);
		});
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
