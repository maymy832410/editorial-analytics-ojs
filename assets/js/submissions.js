/**
 * Editorial Analytics — Submissions Intelligence JS
 *
 * Reads window.eaConfig (set by submissions.tpl) for endpoint URLs.
 * Manages paginated submission list, detail panel, author carousel,
 * and disambiguation modal.
 */
(function () {
	'use strict';

	var cfg = window.eaConfig || {};
	var currentPage = 1;
	var perPage = 25;
	var searchTimeout = null;

	/* ── helpers ── */
	function $(sel, ctx) { return (ctx || document).querySelector(sel); }
	function $$(sel, ctx) { return Array.from((ctx || document).querySelectorAll(sel)); }

	function fetchJSON(url, opts) {
		return fetch(url, Object.assign({ headers: { 'X-Requested-With': 'XMLHttpRequest' } }, opts))
			.then(function (r) { return r.json(); });
	}

	function esc(s) {
		if (!s) return '';
		var d = document.createElement('div');
		d.textContent = s;
		return d.innerHTML;
	}

	/* ==========================================================
	   Submission List
	   ========================================================== */
	function loadSubmissions(page, search) {
		currentPage = page || 1;
		var url = cfg.submissionsDataUrl + '&page=' + currentPage + '&per_page=' + perPage;
		if (search) url += '&search=' + encodeURIComponent(search);

		var list = $('#ea-sub-list');
		if (list) list.innerHTML = '<div class="ea-loading">Loading…</div>';

		fetchJSON(url)
			.then(function (d) {
				renderList(d.submissions || []);
				renderPagination(d.total || 0, d.page || 1);
			})
			.catch(function (err) {
				if (list) list.innerHTML = '<div class="ea-no-data">Error loading submissions</div>';
				console.error('EA submissions error:', err);
			});
	}

	function renderList(items) {
		var list = $('#ea-sub-list');
		if (!list) return;

		if (!items.length) {
			list.innerHTML = '<div class="ea-no-data">No submissions found</div>';
			return;
		}

		var html = '';
		items.forEach(function (s) {
			var badges = '';
			if (s.pending_count > 0) {
				badges += '<span class="ea-badge ea-badge-warning">' + s.pending_count + ' pending</span>';
			}
			if (s.country_count > 0) {
				badges += '<span class="ea-badge ea-badge-info">' + s.country_count + ' countries</span>';
			}
			if (s.author_count > 0) {
				badges += '<span class="ea-badge ea-badge-muted">' + s.author_count + ' authors</span>';
			}

			html += '<div class="ea-sub-item" data-id="' + s.ojs_submission_id + '">' +
				'<div class="ea-sub-item-title">' + esc(s.title) + '</div>' +
				'<div class="ea-sub-item-meta">' + esc(s.section_name || '') +
				(s.status ? ' · ' + esc(s.status) : '') + '</div>' +
				(badges ? '<div class="ea-sub-item-badges">' + badges + '</div>' : '') +
				'</div>';
		});

		list.innerHTML = html;

		/* Attach click handlers */
		$$('.ea-sub-item', list).forEach(function (el) {
			el.addEventListener('click', function () {
				$$('.ea-sub-item.active', list).forEach(function (a) { a.classList.remove('active'); });
				el.classList.add('active');
				loadDetail(el.getAttribute('data-id'));
			});
		});
	}

	function renderPagination(total, page) {
		var pag = $('#ea-pagination');
		if (!pag) return;

		var pages = Math.ceil(total / perPage);
		if (pages <= 1) { pag.innerHTML = ''; return; }

		var html = '';
		html += '<button ' + (page <= 1 ? 'disabled' : '') + ' data-page="' + (page - 1) + '">&laquo;</button>';
		for (var i = 1; i <= pages; i++) {
			if (pages > 7 && Math.abs(i - page) > 2 && i !== 1 && i !== pages) {
				if (i === 2 || i === pages - 1) html += '<button disabled>…</button>';
				continue;
			}
			html += '<button data-page="' + i + '"' + (i === page ? ' class="active"' : '') + '>' + i + '</button>';
		}
		html += '<button ' + (page >= pages ? 'disabled' : '') + ' data-page="' + (page + 1) + '">&raquo;</button>';

		pag.innerHTML = html;

		$$('button[data-page]', pag).forEach(function (btn) {
			btn.addEventListener('click', function () {
				var p = parseInt(btn.getAttribute('data-page'), 10);
				if (p >= 1 && p <= pages) {
					var search = ($('#ea-sub-search') || {}).value || '';
					loadSubmissions(p, search);
				}
			});
		});
	}

	/* ==========================================================
	   Submission Detail
	   ========================================================== */
	function loadDetail(ojsId) {
		var panel = $('#ea-sub-detail');
		if (!panel) return;
		panel.innerHTML = '<div class="ea-loading">Loading…</div>';

		var url = cfg.submissionDetailBaseUrl + '&ojs_submission_id=' + ojsId;
		fetchJSON(url)
			.then(function (d) { renderDetail(d, panel); })
			.catch(function (err) {
				panel.innerHTML = '<div class="ea-no-data">Error loading details</div>';
				console.error('EA detail error:', err);
			});
	}

	function renderDetail(d, panel) {
		var sub = d.submission || {};
		var authors = d.authors || [];

		var html = '';
		html += '<div class="ea-detail-title">' + esc(sub.title) + '</div>';

		if (sub.abstract) {
			html += '<div class="ea-detail-abstract">' + esc(sub.abstract) + '</div>';
		}

		/* Keywords */
		if (sub.keywords) {
			var kws = sub.keywords.split(',');
			html += '<div class="ea-detail-section"><h4>Keywords</h4><div class="ea-detail-keywords">';
			kws.forEach(function (k) {
				html += '<span class="ea-tag">' + esc(k.trim()) + '</span>';
			});
			html += '</div></div>';
		}

		/* Authors carousel */
		html += '<div class="ea-detail-section"><h4>Authors (' + authors.length + ')</h4>';
		html += '<div class="ea-author-carousel">';
		authors.forEach(function (a) {
			var isPending = a.match_status === 'pending';
			html += '<div class="ea-author-card' + (isPending ? ' pending' : '') + '">';
			html += '<div class="ea-author-name">' + esc(a.given_name) + ' ' + esc(a.family_name) + '</div>';

			if (a.orcid) {
				html += '<div class="ea-author-role" style="color:#a6761d">ORCID: ' + esc(a.orcid) + '</div>';
			}

			html += '<div class="ea-author-row"><span>Institution</span><span>' + esc(a.parsed_institution || a.raw_affiliation || '—') + '</span></div>';
			html += '<div class="ea-author-row"><span>Country</span><span>' + esc(a.country_name || a.country_code || '—') + '</span></div>';

			if (a.openalex_id) {
				html += '<div class="ea-author-row"><span>h-index</span><span>' + (a.h_index != null ? a.h_index : '—') + '</span></div>';
				html += '<div class="ea-author-row"><span>Works</span><span>' + (a.works_count != null ? a.works_count : '—') + '</span></div>';
				html += '<div class="ea-author-row"><span>Citations</span><span>' + (a.cited_by_count != null ? a.cited_by_count : '—') + '</span></div>';
			}

			html += '<div class="ea-author-row"><span>Status</span><span>';
			if (a.match_status === 'auto') html += '<span class="ea-badge ea-badge-success">Matched</span>';
			else if (a.match_status === 'confirmed') html += '<span class="ea-badge ea-badge-success">Confirmed</span>';
			else if (a.match_status === 'pending') html += '<span class="ea-badge ea-badge-warning">Pending</span>';
			else if (a.match_status === 'rejected') html += '<span class="ea-badge ea-badge-danger">Rejected</span>';
			else html += '<span class="ea-badge ea-badge-muted">' + esc(a.match_status || 'not_found') + '</span>';
			html += '</span></div>';

			/* Actions for pending authors */
			if (isPending) {
				html += '<div class="ea-author-action">';
				if (a.openalex_id) {
					html += '<button class="ea-btn-confirm" data-author="' + a.ojs_author_id + '" data-openalex="' + esc(a.openalex_id) + '">✓ Confirm</button>';
					html += '<button class="ea-btn-reject" data-author="' + a.ojs_author_id + '">✕ Reject</button>';
				}
				html += '<button class="ea-btn-disambig" data-author="' + a.ojs_author_id + '" data-name="' + esc(a.given_name + ' ' + a.family_name) + '" data-aff="' + esc(a.raw_affiliation || '') + '">🔍 Disambiguate</button>';
				html += '</div>';
			}
			html += '</div>';
		});
		html += '</div></div>';

		panel.innerHTML = html;

		/* Bind action buttons */
		$$('.ea-btn-confirm', panel).forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				confirmMatch(btn.getAttribute('data-author'), btn.getAttribute('data-openalex'), sub.ojs_submission_id);
			});
		});

		$$('.ea-btn-reject', panel).forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				rejectMatch(btn.getAttribute('data-author'), sub.ojs_submission_id);
			});
		});

		$$('.ea-btn-disambig', panel).forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				openDisambiguation(
					btn.getAttribute('data-author'),
					btn.getAttribute('data-name'),
					btn.getAttribute('data-aff'),
					sub.ojs_submission_id
				);
			});
		});
	}

	/* ==========================================================
	   Confirm / Reject matches
	   ========================================================== */
	function confirmMatch(authorId, openalexId, submissionId) {
		fetchJSON(cfg.confirmMatchUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
			body: 'ojs_author_id=' + encodeURIComponent(authorId) + '&openalex_id=' + encodeURIComponent(openalexId)
		}).then(function () {
			loadDetail(submissionId);
		}).catch(function (err) { alert('Error confirming match: ' + err.message); });
	}

	function rejectMatch(authorId, submissionId) {
		fetchJSON(cfg.rejectMatchUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
			body: 'ojs_author_id=' + encodeURIComponent(authorId)
		}).then(function () {
			loadDetail(submissionId);
		}).catch(function (err) { alert('Error rejecting match: ' + err.message); });
	}

	/* ==========================================================
	   Disambiguation modal
	   ========================================================== */
	function openDisambiguation(authorId, name, affiliation, submissionId) {
		var modal = $('#ea-disambig-modal');
		var body = $('#ea-disambig-body');
		if (!modal || !body) return;

		body.innerHTML = '<div class="ea-loading">Searching OpenAlex…</div>';
		modal.style.display = '';

		/* Use the handler's disambiguate endpoint via search params */
		var url = cfg.submissionDetailBaseUrl.replace(/op=submissionDetail/, 'op=disambiguate') +
			'&ojs_author_id=' + encodeURIComponent(authorId) +
			'&name=' + encodeURIComponent(name) +
			'&affiliation=' + encodeURIComponent(affiliation);

		fetchJSON(url)
			.then(function (d) {
				renderCandidates(d.candidates || [], authorId, submissionId, body);
			})
			.catch(function (err) {
				body.innerHTML = '<div class="ea-no-data">Search failed: ' + esc(err.message) + '</div>';
			});
	}

	function renderCandidates(candidates, authorId, submissionId, body) {
		if (!candidates.length) {
			body.innerHTML = '<div class="ea-no-data">No candidates found on OpenAlex</div>';
			return;
		}

		var html = '';
		candidates.forEach(function (c) {
			html += '<div class="ea-candidate">';
			html += '<div class="ea-candidate-name">' + esc(c.display_name) + '</div>';
			if (c.last_known_institutions && c.last_known_institutions.length) {
				html += '<div class="ea-candidate-meta">' + esc(c.last_known_institutions[0].display_name || '') + '</div>';
			}
			html += '<div class="ea-candidate-meta">h-index: ' + (c.summary_stats ? c.summary_stats.h_index : '?') +
				' · Works: ' + (c.works_count || '?') +
				' · Citations: ' + (c.cited_by_count || '?') + '</div>';
			if (c.score != null) {
				html += '<div class="ea-candidate-score" style="color:' + (c.score >= 80 ? '#166534' : c.score >= 40 ? '#92400e' : '#991b1b') + '">Confidence: ' + c.score + '%</div>';
			}
			html += '<div class="ea-candidate-actions">';
			html += '<button class="ea-btn-confirm" data-openalex="' + esc(c.id) + '">✓ Select this author</button>';
			html += '</div></div>';
		});

		body.innerHTML = html;

		$$('.ea-btn-confirm', body).forEach(function (btn) {
			btn.addEventListener('click', function () {
				var openalexId = btn.getAttribute('data-openalex');
				confirmMatch(authorId, openalexId, submissionId);
				$('#ea-disambig-modal').style.display = 'none';
			});
		});
	}

	/* Close modal */
	document.addEventListener('click', function (e) {
		if (e.target.classList.contains('ea-modal-close') || e.target.classList.contains('ea-modal')) {
			var modal = $('#ea-disambig-modal');
			if (modal) modal.style.display = 'none';
		}
	});

	/* ==========================================================
	   Search
	   ========================================================== */
	function initSearch() {
		var input = $('#ea-sub-search');
		if (!input) return;
		input.addEventListener('input', function () {
			clearTimeout(searchTimeout);
			searchTimeout = setTimeout(function () {
				loadSubmissions(1, input.value);
			}, 400);
		});
	}

	/* ── init ── */
	document.addEventListener('DOMContentLoaded', function () {
		loadSubmissions(1, '');
		initSearch();
	});
})();
