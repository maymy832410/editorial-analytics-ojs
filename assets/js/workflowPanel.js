/**
 * Editorial Analytics — Workflow Panel JS
 *
 * Renders author analytics inside the Publication tab of the
 * submission workflow. Auto-enriches on first view.
 *
 * Reads data attributes from #ea-workflow-panel set by workflowTab.tpl.
 */
(function () {
	'use strict';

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

	/* ── Wait for the panel element (Vue may mount tabs lazily) ── */
	function waitForPanel(cb, attempts) {
		var panel = $('#ea-workflow-panel');
		if (panel) return cb(panel);
		if ((attempts || 0) > 50) return; // give up after ~5s
		setTimeout(function () { waitForPanel(cb, (attempts || 0) + 1); }, 100);
	}

	/* ── Init ── */
	document.addEventListener('DOMContentLoaded', function () {
		waitForPanel(function (panel) {
			initPanel(panel);
		});
	});

	// Also try on tab click (OJS lazy-renders tab content)
	document.addEventListener('click', function (e) {
		var tab = e.target.closest('[role="tab"]');
		if (tab && (tab.textContent || '').indexOf('Author Analytics') !== -1) {
			setTimeout(function () { waitForPanel(function (p) { initPanel(p); }); }, 200);
		}
	});

	var panelLoaded = false;

	function initPanel(panel) {
		if (panelLoaded) return;
		panelLoaded = true;

		var submissionId = panel.getAttribute('data-submission-id');
		var panelUrl     = panel.getAttribute('data-panel-url');
		var confirmUrl   = panel.getAttribute('data-confirm-url');
		var rejectUrl    = panel.getAttribute('data-reject-url');
		var disambigUrl  = panel.getAttribute('data-disambiguate-url');
		var dashboardUrl = panel.getAttribute('data-dashboard-url');

		if (!submissionId || !panelUrl) {
			panel.innerHTML = '<div class="ea-no-data">Configuration error</div>';
			return;
		}

		loadPanel(panel, submissionId, panelUrl, confirmUrl, rejectUrl, disambigUrl, dashboardUrl);
	}

	/* ── Load submission panel data ── */
	function loadPanel(panel, subId, panelUrl, confirmUrl, rejectUrl, disambigUrl, dashboardUrl) {
		panel.innerHTML = '<div class="ea-loading"><span class="pkp_spinner"></span> Analyzing authors…</div>';

		var url = panelUrl + (panelUrl.indexOf('?') !== -1 ? '&' : '?') + 'submissionId=' + subId;

		fetchJSON(url)
			.then(function (d) {
				renderPanel(panel, d, subId, confirmUrl, rejectUrl, disambigUrl, dashboardUrl);
			})
			.catch(function (err) {
				panel.innerHTML = '<div class="ea-no-data">Error loading analytics: ' + esc(err.message) + '</div>';
			});
	}

	/* ── Render the panel ── */
	function renderPanel(panel, d, subId, confirmUrl, rejectUrl, disambigUrl, dashboardUrl) {
		var authors = d.authors || [];
		var stats = d.stats || {};
		var html = '';

		// ── Header with mini-stats
		html += '<div class="ea-wf-header">';
		html += '<h3 class="ea-wf-title">Author Analytics</h3>';
		if (dashboardUrl) {
			html += '<a href="' + esc(dashboardUrl) + '" class="pkp_button ea-btn-outline" style="font-size:.78rem" target="_blank">Full Dashboard →</a>';
		}
		html += '</div>';

		if (d.was_synced) {
			html += '<div class="ea-wf-notice">Authors were just enriched via OpenAlex for this submission.</div>';
		}

		// ── Mini KPIs
		html += '<div class="ea-wf-kpis">';
		html += kpiCard(stats.author_count, 'Authors');
		html += kpiCard(stats.country_count, 'Countries');
		html += kpiCard(stats.institution_count, 'Institutions');
		html += kpiCard(stats.avg_h_index != null ? stats.avg_h_index : '—', 'Avg h-index');
		if (stats.pending_count > 0) {
			html += kpiCard(stats.pending_count, 'Pending', true);
		}
		html += '</div>';

		// ── Author cards
		if (!authors.length) {
			html += '<div class="ea-no-data">No author data available</div>';
		} else {
			html += '<div class="ea-wf-authors">';
			authors.forEach(function (a) {
				html += authorCard(a, subId, confirmUrl, rejectUrl, disambigUrl);
			});
			html += '</div>';
		}

		panel.innerHTML = html;

		// ── Bind actions
		bindActions(panel, subId, confirmUrl, rejectUrl, disambigUrl, dashboardUrl, panel.getAttribute('data-panel-url'));
	}

	function kpiCard(value, label, warn) {
		return '<div class="ea-wf-kpi' + (warn ? ' ea-wf-kpi--warn' : '') + '">' +
			'<div class="ea-wf-kpi-val">' + esc(String(value != null ? value : '—')) + '</div>' +
			'<div class="ea-wf-kpi-lbl">' + esc(label) + '</div>' +
			'</div>';
	}

	function authorCard(a, subId, confirmUrl, rejectUrl, disambigUrl) {
		var isPending = a.openalex_match_status === 'pending';
		var isNotFound = a.openalex_match_status === 'not_found' || a.openalex_match_status === 'not_searched';

		var html = '<div class="ea-wf-author' + (isPending ? ' ea-wf-author--pending' : '') + '">';

		// Name & status badge
		html += '<div class="ea-wf-author-head">';
		html += '<strong>' + esc(a.given_name || '') + ' ' + esc(a.family_name || '') + '</strong>';
		html += statusBadge(a.openalex_match_status);
		html += '</div>';

		// ORCID
		if (a.orcid) {
			html += '<div class="ea-wf-author-orcid">ORCID: ' + esc(a.orcid) + '</div>';
		}

		// Metrics row
		if (a.openalex_author_id) {
			html += '<div class="ea-wf-metrics">';
			html += metric('h-index', a.h_index);
			html += metric('Works', a.works_count);
			html += metric('Citations', a.cited_by_count);
			html += '</div>';
		}

		// Institution & Country
		html += '<div class="ea-wf-detail-row"><span>Institution</span><span>' + esc(a.parsed_institution || a.raw_affiliation || '—') + '</span></div>';
		html += '<div class="ea-wf-detail-row"><span>Country</span><span>' + esc(a.parsed_country_name || a.parsed_country_code || '—') + '</span></div>';

		if (a.confidence_score != null) {
			var pct = Math.round(a.confidence_score * 100);
			html += '<div class="ea-wf-detail-row"><span>Confidence</span><span style="color:' +
				(pct >= 80 ? '#166534' : pct >= 40 ? '#92400e' : '#991b1b') + '">' + pct + '%</span></div>';
		}

		// Actions for pending / not found
		if (isPending || isNotFound) {
			html += '<div class="ea-wf-actions">';
			if (isPending && a.openalex_author_id) {
				html += '<button class="ea-btn-confirm ea-wf-act" data-author="' + a.ojs_author_id + '" data-openalex="' + esc(a.openalex_author_id) + '">✓ Confirm</button>';
				html += '<button class="ea-btn-reject ea-wf-act" data-author="' + a.ojs_author_id + '">✕ Reject</button>';
			}
			html += '<button class="ea-btn-disambig ea-wf-act" data-author="' + a.ojs_author_id + '" data-name="' + esc((a.given_name || '') + ' ' + (a.family_name || '')) + '" data-aff="' + esc(a.raw_affiliation || '') + '">🔍 Search OpenAlex</button>';
			html += '</div>';
		}

		html += '</div>';
		return html;
	}

	function statusBadge(status) {
		var cls = 'ea-badge-muted';
		var label = status || 'unknown';
		if (status === 'auto' || status === 'confirmed') { cls = 'ea-badge-success'; label = status === 'auto' ? 'Matched' : 'Confirmed'; }
		else if (status === 'pending') { cls = 'ea-badge-warning'; label = 'Pending'; }
		else if (status === 'not_found' || status === 'not_searched') { cls = 'ea-badge-danger'; label = 'Not found'; }
		else if (status === 'rejected') { cls = 'ea-badge-danger'; label = 'Rejected'; }
		return ' <span class="ea-badge ' + cls + '">' + label + '</span>';
	}

	function metric(label, val) {
		return '<div class="ea-wf-metric"><span class="ea-wf-metric-val">' + (val != null ? val : '—') + '</span><span class="ea-wf-metric-lbl">' + label + '</span></div>';
	}

	/* ── Bind action buttons ── */
	function bindActions(panel, subId, confirmUrl, rejectUrl, disambigUrl, dashboardUrl, panelUrl) {
		// Confirm
		$$('.ea-btn-confirm', panel).forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				var authorId = btn.getAttribute('data-author');
				var openalexId = btn.getAttribute('data-openalex');
				fetchJSON(confirmUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
					body: 'ojs_author_id=' + encodeURIComponent(authorId) + '&openalex_id=' + encodeURIComponent(openalexId)
				}).then(function () { panelLoaded = false; loadPanel(panel, subId, panelUrl, confirmUrl, rejectUrl, disambigUrl, dashboardUrl); });
			});
		});

		// Reject
		$$('.ea-btn-reject', panel).forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				var authorId = btn.getAttribute('data-author');
				fetchJSON(rejectUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
					body: 'ojs_author_id=' + encodeURIComponent(authorId)
				}).then(function () { panelLoaded = false; loadPanel(panel, subId, panelUrl, confirmUrl, rejectUrl, disambigUrl, dashboardUrl); });
			});
		});

		// Disambiguate
		$$('.ea-btn-disambig', panel).forEach(function (btn) {
			btn.addEventListener('click', function (e) {
				e.stopPropagation();
				var authorId = btn.getAttribute('data-author');
				var name = btn.getAttribute('data-name');
				var aff = btn.getAttribute('data-aff');
				openDisambigModal(authorId, name, aff, subId, disambigUrl, confirmUrl, panel, panelUrl, rejectUrl, dashboardUrl);
			});
		});
	}

	/* ── Disambiguation Modal ── */
	function openDisambigModal(authorId, name, aff, subId, disambigUrl, confirmUrl, panel, panelUrl, rejectUrl, dashboardUrl) {
		// Create modal overlay
		var overlay = document.createElement('div');
		overlay.className = 'ea-modal';
		overlay.innerHTML = '<div class="ea-modal-content">' +
			'<div class="ea-modal-header"><h2>Disambiguate: ' + esc(name) + '</h2><button type="button" class="ea-modal-close">&times;</button></div>' +
			'<div class="ea-modal-body"><div class="ea-loading"><span class="pkp_spinner"></span> Searching OpenAlex…</div></div>' +
			'</div>';
		document.body.appendChild(overlay);

		// Close handlers
		overlay.querySelector('.ea-modal-close').addEventListener('click', function () { overlay.remove(); });
		overlay.addEventListener('click', function (e) { if (e.target === overlay) overlay.remove(); });

		// Fetch candidates
		var url = disambigUrl + (disambigUrl.indexOf('?') !== -1 ? '&' : '?') +
			'name=' + encodeURIComponent(name) + '&affiliation=' + encodeURIComponent(aff);

		fetchJSON(url).then(function (d) {
			var body = overlay.querySelector('.ea-modal-body');
			var candidates = d.candidates || [];

			if (!candidates.length) {
				body.innerHTML = '<div class="ea-no-data">No candidates found on OpenAlex</div>';
				return;
			}

			var html = '';
			candidates.forEach(function (c) {
				html += '<div class="ea-candidate">';
				html += '<div class="ea-candidate-name">' + esc(c.display_name || '') + '</div>';
				var inst = (c.last_known_institutions && c.last_known_institutions[0]) ? c.last_known_institutions[0].display_name : '';
				if (inst) html += '<div class="ea-candidate-meta">' + esc(inst) + '</div>';
				html += '<div class="ea-candidate-meta">h-index: ' + (c.summary_stats ? c.summary_stats.h_index : '?') +
					' · Works: ' + (c.works_count || '?') + ' · Citations: ' + (c.cited_by_count || '?') + '</div>';
				html += '<div class="ea-candidate-actions"><button class="ea-btn-confirm" data-oa="' + esc(c.id || '') + '">✓ Select</button></div>';
				html += '</div>';
			});
			body.innerHTML = html;

			$$('.ea-btn-confirm', body).forEach(function (btn) {
				btn.addEventListener('click', function () {
					var oaId = btn.getAttribute('data-oa');
					fetchJSON(confirmUrl, {
						method: 'POST',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
						body: 'ojs_author_id=' + encodeURIComponent(authorId) + '&openalex_id=' + encodeURIComponent(oaId)
					}).then(function () {
						overlay.remove();
						panelLoaded = false;
						loadPanel(panel, subId, panelUrl, confirmUrl, rejectUrl, disambigUrl, dashboardUrl);
					});
				});
			});
		}).catch(function (err) {
			overlay.querySelector('.ea-modal-body').innerHTML = '<div class="ea-no-data">Search failed: ' + esc(err.message) + '</div>';
		});
	}
})();
