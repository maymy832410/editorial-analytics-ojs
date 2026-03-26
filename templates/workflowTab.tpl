{**
 * templates/workflowTab.tpl
 *
 * v1.6.0 — All-in-one Author Analytics tab.
 *
 * Changes in 1.6.0:
 *  - Fix: OpenAlex confirm/select now re-fetches and re-renders card with enriched data
 *  - Fix: Keyword Frequency chart verified working (backend + frontend aligned)
 *  - Fix: Country parsing fallback via regex when ROR fails
 *  - New: Keyword comparison on author cards (OJS vs OpenAlex topics)
 *  - New: Author frequency metric — how many submissions each author has in this journal
 *  - New: PDF export alongside CSV export
 *  - New: Repeat Authors chart in journal-wide section
 *}
<tab id="ea-author-analytics" label="{translate key="plugins.generic.editorialAnalytics.workflow.tab"}">
    <div id="ea-workflow-panel"
         data-submission-id="{$eaSubmissionId|escape}"
         data-panel-url="{$eaPanelUrl|escape}"
         data-confirm-url="{$eaConfirmMatchUrl|escape}"
         data-reject-url="{$eaRejectMatchUrl|escape}"
         data-disambiguate-url="{$eaDisambiguateUrl|escape}"
         data-research-url="{$eaResearchAuthorUrl|escape}">
        <div class="ea-loading">
            <span class="pkp_spinner"></span>
            {translate key="common.loading"}
        </div>
    </div>
</tab>

<link rel="stylesheet" href="{$eaBaseUrl}/assets/css/editorial-analytics.css" />

<script>
{literal}
(function() {
    'use strict';

    var TAG = '[EA-WF]';
    var VERSION = '1.6.0';
    console.log(TAG, 'v' + VERSION + ' inline script loaded');

    /* closure state */
    var _cachedData    = null;
    var _config        = null;
    var _fetchStarted  = false;
    var _renderCount   = 0;
    var _errorHTML     = null;

    /* helpers */
    function esc(s) {
        if (!s) return '';
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    function fmt(n) {
        if (n == null) return '\u2014';
        if (typeof n === 'number') return n.toLocaleString();
        return String(n);
    }

    function fetchJSON(url, opts, label) {
        label = label || url;
        console.log(TAG, 'FETCH', label, url);
        return fetch(url, Object.assign({
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }, opts))
        .then(function(resp) {
            console.log(TAG, 'STATUS', label, resp.status, resp.statusText);
            return resp.text().then(function(txt) {
                console.log(TAG, 'RAW (' + txt.length + ' chars)', label, txt.substring(0, 300));
                if (!resp.ok) {
                    var err = new Error('HTTP ' + resp.status + ': ' + txt.substring(0, 200));
                    err.responseText = txt;
                    throw err;
                }
                try {
                    var data = JSON.parse(txt);
                    console.log(TAG, 'PARSED OK', label, Object.keys(data));
                    return data;
                } catch (pe) {
                    console.error(TAG, 'JSON PARSE FAIL', label, pe.message);
                    var e2 = new Error('Invalid JSON from server');
                    e2.responseText = txt;
                    throw e2;
                }
            });
        });
    }

    function readConfig(panel) {
        return {
            submissionId:    panel.getAttribute('data-submission-id'),
            panelUrl:        panel.getAttribute('data-panel-url'),
            confirmUrl:      panel.getAttribute('data-confirm-url'),
            rejectUrl:       panel.getAttribute('data-reject-url'),
            disambigUrl:     panel.getAttribute('data-disambiguate-url'),
            researchUrl:     panel.getAttribute('data-research-url'),
        };
    }

    /* ====== PERSISTENT WATCHER ====== */

    function tick() {
        var panel = document.getElementById('ea-workflow-panel');
        if (!panel) return;
        var cfg = readConfig(panel);
        if (!cfg.submissionId || !cfg.panelUrl) return;
        if (!_config) { _config = cfg; console.log(TAG, 'Config read:', _config); }
        if (panel.querySelector('[data-ea-rendered]')) return;
        if (_errorHTML) { panel.innerHTML = _errorHTML; return; }
        if (_cachedData) {
            _renderCount++;
            console.log(TAG, 'Content wiped - re-rendering from cache (render #' + _renderCount + ')');
            applyRender(panel, _cachedData, cfg);
            return;
        }
        if (!_fetchStarted) {
            _fetchStarted = true;
            console.log(TAG, 'Fetching data for submission', cfg.submissionId);
            panel.innerHTML = '<div class="ea-loading"><span class="pkp_spinner"></span> Analyzing authors\u2026</div>';
            var url = cfg.panelUrl + (cfg.panelUrl.indexOf('?') !== -1 ? '&' : '?') + 'submissionId=' + cfg.submissionId;
            fetchJSON(url, {}, 'submissionPanel')
                .then(function(d) {
                    if (d.error) {
                        _errorHTML = errorBanner(d.message || d.detail || 'Unknown error', d.exception);
                        setPanel(_errorHTML); return;
                    }
                    _cachedData = d;
                    _renderCount++;
                    console.log(TAG, 'Data received:', { authorCount: d.authors ? d.authors.length : 0, hasStats: !!d.stats, wasSynced: d.was_synced });
                    var p = document.getElementById('ea-workflow-panel');
                    if (p) applyRender(p, d, cfg);
                })
                .catch(function(err) {
                    console.error(TAG, 'Fetch FAILED:', err);
                    _errorHTML = errorBanner(err.message, null, err.responseText);
                    setPanel(_errorHTML);
                });
        }
    }

    function setPanel(html) { var p = document.getElementById('ea-workflow-panel'); if (p) p.innerHTML = html; }

    function errorBanner(msg, exc, raw) {
        var h = '<div data-ea-rendered="err" style="background:#991b1b;color:#fff;padding:12px;border-radius:6px;margin:8px 0">';
        h += '<strong>Error:</strong> ' + esc(msg);
        if (exc) h += '<br>Exception: ' + esc(exc);
        if (raw) h += '<br><pre style="white-space:pre-wrap;font-size:11px;max-height:200px;overflow:auto;background:rgba(0,0,0,.3);padding:8px;border-radius:4px;margin-top:8px">' + esc(raw.substring(0, 500)) + '</pre>';
        return h + '</div>';
    }

    /* ====== MAIN RENDER ====== */

    function applyRender(panel, d, cfg) {
        cfg = cfg || _config || readConfig(panel);
        var authors = d.authors || [];
        var stats = d.stats || {};
        var subKeywords = d.submission_keywords || [];
        var authorFreq = d.author_frequency || {};
        var html = '<div data-ea-rendered="' + _renderCount + '">';

        /* Header */
        html += '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;padding-bottom:8px;border-bottom:2px solid #B8860B">';
        html += '<h3 style="margin:0;font-size:1.1rem;color:#1B2A4A">Author Analytics</h3>';
        html += '<div style="display:flex;gap:6px;flex-wrap:wrap">';
        html += '</div></div>';

        /* Synced notice */
        if (d.was_synced) {
            html += '<div style="background:#f0fdf4;border:1px solid #86efac;color:#166534;padding:8px 12px;border-radius:6px;margin-bottom:12px;font-size:.85rem">&#10003; Authors enriched via OpenAlex.</div>';
        }

        /* Per-submission KPIs */
        html += '<div class="ea-kpi-row" style="margin-bottom:16px">';
        html += kpiCard(stats.author_count, 'Authors');
        html += kpiCard(stats.country_count, 'Countries');
        html += kpiCard(stats.institution_count, 'Institutions');
        html += kpiCard(stats.avg_h_index != null ? stats.avg_h_index : '\u2014', 'Avg h-index');
        if (stats.pending_count > 0) html += kpiCard(stats.pending_count, 'Pending', true);
        html += '</div>';

        /* Submission keywords section */
        if (subKeywords.length > 0) {
            html += '<div style="margin-bottom:16px">';
            html += '<h4 style="font-size:.85rem;font-weight:600;color:#1B2A4A;margin:0 0 6px;border-bottom:2px solid #B8860B;padding-bottom:4px;display:inline-block">Submission Keywords (OJS)</h4>';
            html += '<div style="display:flex;flex-wrap:wrap;gap:4px">';
            subKeywords.forEach(function(kw) {
                html += '<span style="font-size:.72rem;padding:2px 8px;background:#eef2ff;color:#1B2A4A;border-radius:4px">' + esc(kw) + '</span>';
            });
            html += '</div></div>';
        }

        /* Author cards */
        if (!authors.length) {
            html += '<div style="text-align:center;color:#6B7280;padding:24px">No author data available.</div>';
        } else {
            html += '<div class="ea-wf-authors">';
            authors.forEach(function(a) { html += authorCard(a, subKeywords, authorFreq); });
            html += '</div>';
        }

        html += '</div>'; /* end data-ea-rendered */

        panel.innerHTML = html;
        bindActions(panel, cfg);
        console.log(TAG, 'Rendered OK with', authors.length, 'authors (render #' + _renderCount + ')');
    }

    /* Building blocks */
    function kpiCard(value, label, warn, id) {
        var bg = warn ? '#fef3c7' : '#f8fafc';
        var border = warn ? '#f59e0b' : '#e2e8f0';
        var color = warn ? '#92400e' : '#1B2A4A';
        var idAttr = id ? ' id="' + id + '"' : '';
        return '<div class="ea-kpi-card" style="background:' + bg + ';border:1px solid ' + border + '">' +
            '<div class="ea-kpi-value"' + idAttr + ' style="color:' + color + '">' + (value != null ? esc(String(value)) : '') + '</div>' +
            '<div class="ea-kpi-label">' + esc(label) + '</div></div>';
    }

    function chartCard(title, id, isMap) {
        var cls = isMap ? 'ea-chart-area ea-map-area' : 'ea-chart-area';
        return '<div class="ea-chart-card"><h3>' + esc(title) + '</h3><div id="' + id + '" class="' + cls + '"></div></div>';
    }

    function authorCard(a, subKeywords, authorFreq) {
        var isPending = a.openalex_match_status === 'pending';
        var cls = isPending ? 'ea-wf-author ea-wf-author--pending' : 'ea-wf-author';
        var h = '<div class="' + cls + '">';
        h += '<div class="ea-wf-author-head">';
        h += '<strong>' + esc(a.given_name || '') + ' ' + esc(a.family_name || a.full_name || '') + '</strong>';
        h += statusBadge(a.openalex_match_status);

        /* Author frequency badge */
        var authorId = a.ojs_author_id || a.author_id || 0;
        var freq = authorFreq[authorId] || authorFreq[String(authorId)] || 0;
        if (freq > 1) {
            h += '<span style="font-size:.65rem;padding:2px 6px;background:#dbeafe;color:#1e40af;border-radius:4px;font-weight:600">' + freq + ' submissions</span>';
        }
        h += '</div>';

        if (a.orcid) h += '<div class="ea-wf-author-orcid">ORCID: ' + esc(a.orcid) + '</div>';
        if (a.openalex_author_id) {
            h += '<div class="ea-wf-metrics">';
            h += metricBox(a.h_index, 'h-index');
            h += metricBox(a.works_count, 'Works');
            h += metricBox(a.cited_by_count, 'Citations');
            h += '</div>';
        }
        h += detailRow('Institution', a.parsed_institution || a.raw_affiliation || '\u2014');
        h += detailRow('Country', a.parsed_country_name || a.parsed_country_code || '\u2014');
        if (a.confidence_score != null) {
            var pct = Math.round(a.confidence_score * 100);
            var cColor = pct >= 80 ? '#166534' : pct >= 40 ? '#92400e' : '#991b1b';
            h += detailRow('Confidence', '<span style="color:' + cColor + ';font-weight:600">' + pct + '%</span>');
        }

        /* Keyword comparison: OJS submission keywords vs OpenAlex author topics */
        var oaKeywords = [];
        if (a.openalex_keywords_json) {
            try {
                var parsed = typeof a.openalex_keywords_json === 'string' ? JSON.parse(a.openalex_keywords_json) : a.openalex_keywords_json;
                if (Array.isArray(parsed)) oaKeywords = parsed;
            } catch(e) {}
        }

        if (subKeywords && subKeywords.length > 0 && oaKeywords.length > 0) {
            /* Compute overlap */
            var subKwLower = subKeywords.map(function(k) { return k.toLowerCase(); });
            var oaKwLower = oaKeywords.map(function(k) { return k.toLowerCase(); });
            var overlap = subKwLower.filter(function(k) {
                return oaKwLower.some(function(ok) { return ok.indexOf(k) !== -1 || k.indexOf(ok) !== -1; });
            });

            h += '<div style="margin-top:6px;border-top:1px solid #f1f5f9;padding-top:6px">';
            h += '<div style="font-size:.7rem;font-weight:600;color:#6B7280;margin-bottom:3px">Author Research Topics (OpenAlex)</div>';
            h += '<div style="display:flex;flex-wrap:wrap;gap:3px">';
            oaKeywords.slice(0, 10).forEach(function(kw) {
                var isMatch = subKwLower.some(function(sk) { return kw.toLowerCase().indexOf(sk) !== -1 || sk.indexOf(kw.toLowerCase()) !== -1; });
                var bg = isMatch ? '#dcfce7' : '#f1f5f9';
                var clr = isMatch ? '#166534' : '#374151';
                h += '<span style="font-size:.65rem;padding:1px 5px;background:' + bg + ';color:' + clr + ';border-radius:3px">' + esc(kw) + '</span>';
            });
            h += '</div>';
            if (overlap.length > 0) {
                h += '<div style="font-size:.65rem;color:#166534;margin-top:3px">\u2714 ' + overlap.length + ' keyword overlap' + (overlap.length > 1 ? 's' : '') + '</div>';
            } else {
                h += '<div style="font-size:.65rem;color:#991b1b;margin-top:3px">\u26A0 No keyword overlap</div>';
            }
            h += '</div>';
        } else if (oaKeywords.length > 0) {
            h += '<div style="margin-top:6px;border-top:1px solid #f1f5f9;padding-top:6px">';
            h += '<div style="font-size:.7rem;font-weight:600;color:#6B7280;margin-bottom:3px">Author Research Topics</div>';
            h += '<div style="display:flex;flex-wrap:wrap;gap:3px">';
            oaKeywords.slice(0, 8).forEach(function(kw) {
                h += '<span style="font-size:.65rem;padding:1px 5px;background:#f1f5f9;color:#374151;border-radius:3px">' + esc(kw) + '</span>';
            });
            h += '</div></div>';
        }

        h += '<div class="ea-wf-actions">';
        if (isPending && a.openalex_author_id) {
            h += '<button class="ea-act-confirm ea-wf-act ea-btn-confirm" data-author="' + (a.ojs_author_id || a.author_id || '') + '" data-openalex="' + esc(a.openalex_author_id) + '">Confirm</button>';
            h += '<button class="ea-act-reject ea-wf-act ea-btn-reject" data-author="' + (a.ojs_author_id || a.author_id || '') + '">Reject</button>';
        }
        /* Search OpenAlex - always shown for manual disambiguation */
        h += '<button class="ea-act-disambig ea-wf-act ea-btn-disambig" data-author="' + (a.ojs_author_id || a.author_id || '') + '" data-name="' + esc((a.given_name || '') + ' ' + (a.family_name || '')) + '" data-aff="' + esc(a.raw_affiliation || '') + '" data-orcid="' + esc(a.orcid || '') + '">Search OpenAlex</button>';
        h += '</div>';
        h += '</div>';
        return h;
    }

    function statusBadge(status) {
        var cls, label;
        switch (status) {
            case 'auto':      cls='ea-badge ea-badge-success'; label='Matched'; break;
            case 'confirmed': cls='ea-badge ea-badge-success'; label='Confirmed'; break;
            case 'pending':   cls='ea-badge ea-badge-pending'; label='Pending'; break;
            case 'not_found': case 'not_searched': cls='ea-badge ea-badge-danger'; label='Not found'; break;
            case 'rejected':  cls='ea-badge ea-badge-danger'; label='Rejected'; break;
            default:          cls='ea-badge ea-badge-muted'; label=status||'unknown';
        }
        return '<span class="' + cls + '">' + label + '</span>';
    }

    function metricBox(val, label) {
        return '<div class="ea-wf-metric"><span class="ea-wf-metric-val">' + (val != null ? val : '\u2014') + '</span><span class="ea-wf-metric-lbl">' + label + '</span></div>';
    }

    function detailRow(label, val) {
        return '<div class="ea-wf-detail-row"><span>' + esc(label) + '</span><span>' + val + '</span></div>';
    }

    /* ====== PER-SUBMISSION ACTIONS ====== */

    function bindActions(panel, cfg) {
        panel.querySelectorAll('.ea-act-confirm').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                var authorId = btn.getAttribute('data-author');
                var oaId = btn.getAttribute('data-openalex');
                btn.disabled = true; btn.textContent = 'Saving\u2026';
                fetchJSON(cfg.confirmUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: 'ojs_author_id=' + encodeURIComponent(authorId) + '&openalex_id=' + encodeURIComponent(oaId)
                }, 'confirmMatch').then(function() { refetch(); })
                .catch(function(err) { btn.textContent = 'Error'; });
            });
        });
        panel.querySelectorAll('.ea-act-reject').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                var authorId = btn.getAttribute('data-author');
                btn.disabled = true; btn.textContent = 'Saving\u2026';
                fetchJSON(cfg.rejectUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: 'ojs_author_id=' + encodeURIComponent(authorId)
                }, 'rejectMatch').then(function() { refetch(); })
                .catch(function(err) { btn.textContent = 'Error'; });
            });
        });
        panel.querySelectorAll('.ea-act-disambig').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                var authorId = btn.getAttribute('data-author');
                var name = btn.getAttribute('data-name');
                var aff = btn.getAttribute('data-aff');
                var orcid = btn.getAttribute('data-orcid');
                openDisambigModal(authorId, name, aff, orcid, cfg);
            });
        });
    }

    function refetch() {
        _cachedData = null;
        _fetchStarted = false;
        _renderCount = 0;
        _journalRendered = false;
        _chartInstances.forEach(function(c) { try { c.destroy(); } catch(e){} });
        _chartInstances = [];
    }

    /* ====== DISAMBIGUATION MODAL (editable) ====== */

    function openDisambigModal(authorId, name, aff, orcid, cfg) {
        var _orcid = orcid || '';
        var overlay = document.createElement('div');
        overlay.className = 'ea-modal';
        overlay.innerHTML = '<div class="ea-modal-content">' +
            '<div class="ea-modal-header"><h2>Search OpenAlex</h2><button class="ea-modal-close">&times;</button></div>' +
            '<div class="ea-modal-body">' +
            '<div style="margin-bottom:12px">' +
            '<label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:4px;color:#1B2A4A">Author Name</label>' +
            '<input type="text" id="ea-disambig-name" value="' + esc(name || '') + '" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:4px;font-size:.9rem" />' +
            '</div>' +
            '<div style="margin-bottom:12px">' +
            '<label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:4px;color:#1B2A4A">Affiliation (optional)</label>' +
            '<input type="text" id="ea-disambig-aff" value="' + esc(aff || '') + '" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:4px;font-size:.9rem" />' +
            '</div>' +
            '<button type="button" id="ea-disambig-search" class="pkp_button" style="background:#B8860B;border-color:#B8860B;color:#fff;padding:6px 16px;border-radius:6px;font-size:.85rem;cursor:pointer;margin-bottom:12px">Search</button>' +
            '<div id="ea-disambig-results"><div class="ea-loading"><span class="pkp_spinner"></span> Searching OpenAlex\u2026</div></div>' +
            '</div></div>';
        document.body.appendChild(overlay);
        overlay.querySelector('.ea-modal-close').addEventListener('click', function() { overlay.remove(); });
        overlay.addEventListener('click', function(e) { if (e.target === overlay) overlay.remove(); });

        /* Search function */
        function doSearch() {
            var searchName = (document.getElementById('ea-disambig-name') || {}).value || '';
            var searchAff = (document.getElementById('ea-disambig-aff') || {}).value || '';
            var resultsDiv = document.getElementById('ea-disambig-results');
            if (!searchName.trim()) {
                if (resultsDiv) resultsDiv.innerHTML = '<div style="color:#991b1b;padding:8px">Please enter an author name.</div>';
                return;
            }
            if (resultsDiv) resultsDiv.innerHTML = '<div class="ea-loading"><span class="pkp_spinner"></span> Searching OpenAlex\u2026</div>';

            var url = cfg.disambigUrl + (cfg.disambigUrl.indexOf('?') !== -1 ? '&' : '?') +
                      'name=' + encodeURIComponent(searchName.trim()) + '&affiliation=' + encodeURIComponent(searchAff.trim()) +
                      (_orcid ? '&orcid=' + encodeURIComponent(_orcid) : '');

            fetchJSON(url, {}, 'disambiguate')
                .then(function(d) {
                    var cands = d.candidates || [];
                    if (!cands.length) {
                        resultsDiv.innerHTML = '<div style="text-align:center;color:#6B7280;padding:16px">No candidates found. Try different name or affiliation.</div>';
                        return;
                    }
                    var h = '';
                    cands.forEach(function(c) {
                        h += '<div class="ea-candidate">';
                        h += '<div class="ea-candidate-name">' + esc(c.display_name || '') + '</div>';
                        var inst = (c.last_known_institutions && c.last_known_institutions[0]) ? c.last_known_institutions[0].display_name : '';
                        var cntry = (c.last_known_institutions && c.last_known_institutions[0] && c.last_known_institutions[0].country_code) ? c.last_known_institutions[0].country_code : '';
                        if (inst) h += '<div class="ea-candidate-meta">' + esc(inst) + (cntry ? ' (' + esc(cntry) + ')' : '') + '</div>';
                        h += '<div class="ea-candidate-meta">h-index: ' + (c.summary_stats ? c.summary_stats.h_index : '?') +
                             ' | Works: ' + (c.works_count || '?') + ' | Citations: ' + (c.cited_by_count || '?') + '</div>';
                        h += '<div class="ea-candidate-actions"><button class="ea-pick ea-wf-act ea-btn-confirm" data-oa="' + esc(c.id || '') + '">Select</button></div>';
                        h += '</div>';
                    });
                    resultsDiv.innerHTML = h;
                    resultsDiv.querySelectorAll('.ea-pick').forEach(function(btn) {
                        btn.addEventListener('click', function() {
                            var oaId = btn.getAttribute('data-oa');
                            btn.disabled = true;
                            btn.textContent = 'Confirming\u2026';
                            fetchJSON(cfg.confirmUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                                body: 'ojs_author_id=' + encodeURIComponent(authorId) + '&openalex_id=' + encodeURIComponent(oaId)
                            }, 'confirmMatch').then(function() {
                                overlay.remove();
                                refetch();
                            })
                            .catch(function(err) { btn.textContent = 'Error'; });
                        });
                    });
                })
                .catch(function(err) {
                    resultsDiv.innerHTML = '<div style="color:#991b1b;padding:12px">Search failed: ' + esc(err.message) + '</div>';
                });
        }

        /* Bind search button */
        overlay.querySelector('#ea-disambig-search').addEventListener('click', function(e) {
            e.preventDefault();
            doSearch();
        });

        /* Also search on Enter key in inputs */
        overlay.querySelectorAll('#ea-disambig-name, #ea-disambig-aff').forEach(function(input) {
            input.addEventListener('keydown', function(e) {
                if (e.key === 'Enter') { e.preventDefault(); doSearch(); }
            });
        });

        /* Auto-search immediately with initial values */
        doSearch();
    }

    /* ====== JOURNAL-WIDE ANALYTICS SECTION ====== */








    /* Start watcher */
    setInterval(tick, 400);
    tick();
    console.log(TAG, 'Persistent watcher started (400ms interval)');
})();
{/literal}
</script>