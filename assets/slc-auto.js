/* Speedlane Cache - automatic critical / unused CSS, one page at a time, in an administrator's open wp-admin tab. */
(function (w) {
	'use strict';
	var C = w.SLC_AUTO, core = w.SLC_CC_Core;
	if (!C || !core) { return; }
	var token = Math.random().toString(36).slice(2, 12), handled = 0;

	function post(action, data) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', C.nonce);
		fd.append('token', token);
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(C.ajax, { method: 'POST', credentials: 'same-origin', body: fd }).then(function (r) { return r.json(); });
	}
	function later(ms) { setTimeout(step, ms); }
	function step() {
		if (handled >= 50) { return; }
		// Hidden tabs slow their timers and may not lay the page out: wait until this one is visible.
		if (w.document.hidden) { later(10000); return; }
		post('slc_css_next').then(function (j) {
			var job = j && j.success && j.data.job;
			if (!job) { return; }
			handled++;
			var critical = job.mode === 'critical';
			return core.generate(job.url, 'slc_cc', job.safelist, job.mode, critical && !!C.split).then(function (res) {
				if (critical ? !res.css : !res.parts.length) { throw new Error('No CSS could be read from the page.'); }
				var data = critical ? { url: job.url, css: res.css, css_desktop: res.desktop || '', css_mobile: res.mobile || '' } : { url: job.url, data: JSON.stringify({ parts: res.parts, before: res.before }) };
				return post(critical ? 'slc_critical_save' : 'slc_unused_save', data).then(function (s) {
					if (!s.success) { throw new Error((s.data && s.data.message) || 'Saving failed.'); }
				});
			}).then(function () { return ''; }, function (e) { return e.message || 'Failed.'; }).then(function (error) {
				return post('slc_css_done', { url: job.url, mode: job.mode, error: error }).then(function () { later(3000); });
			});
		}).catch(function () { /* logged out or offline: the next admin page tries again */ });
	}
	later(4000);
})(window);
