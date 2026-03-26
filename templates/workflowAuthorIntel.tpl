{**
 * templates/workflowAuthorIntel.tpl
 *
 * v2.2.0 — Author Intelligence top-level workflow tab.
 * Premium card-grid layout with composite quality score,
 * confidence rings, monogram avatars, keyword comparison,
 * and staggered entrance animations.
 *}
<tab id="ea-author-intel" label="Author Intelligence">
    <div id="ea-intel-root"
         data-submission-id="{$eaSubmissionId|escape}"
         data-panel-url="{$eaPanelUrl|escape}"
         data-confirm-url="{$eaConfirmMatchUrl|escape}"
         data-reject-url="{$eaRejectMatchUrl|escape}"
         data-disambiguate-url="{$eaDisambiguateUrl|escape}"
         data-research-url="{$eaResearchAuthorUrl|escape}">
        <div class="ea-intel-loading">
            <span class="pkp_spinner"></span>
            Analyzing author profiles&hellip;
        </div>
    </div>
</tab>

<script>
{literal}
(function() {
    'use strict';

    var TAG = '[EA-INTEL]';
    var VERSION = '2.2.0';
    console.log(TAG, 'v' + VERSION + ' Author Intelligence tab loaded');

    /* ── State ── */
    var _data        = null;
    var _config      = null;
    var _fetching    = false;
    var _renders     = 0;
    var _errHTML     = null;

    /* ── Utilities ── */
    function esc(s) {
        if (!s) return '';
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }
    function fmt(n) {
        if (n == null) return '\u2014';
        return typeof n === 'number' ? n.toLocaleString() : String(n);
    }

    function fetchJSON(url, opts, label) {
        console.log(TAG, 'FETCH', label || url);
        return fetch(url, Object.assign({
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }, opts))
        .then(function(r) {
            return r.text().then(function(t) {
                if (!r.ok) { var e = new Error('HTTP ' + r.status); e.responseText = t; throw e; }
                try { return JSON.parse(t); }
                catch(pe) { var e2 = new Error('Invalid JSON'); e2.responseText = t; throw e2; }
            });
        });
    }

    function readConfig(el) {
        return {
            submissionId: el.getAttribute('data-submission-id'),
            panelUrl:     el.getAttribute('data-panel-url'),
            confirmUrl:   el.getAttribute('data-confirm-url'),
            rejectUrl:    el.getAttribute('data-reject-url'),
            disambigUrl:  el.getAttribute('data-disambiguate-url'),
            researchUrl:  el.getAttribute('data-research-url'),
        };
    }

    /* ── Avatar colors (deterministic from name) ── */
    var AVATAR_COLORS = [
        '#006798','#0284c7','#0d9488','#059669','#6d28d9',
        '#7c3aed','#be185d','#b91c1c','#c2410c','#a16207',
        '#4f46e5','#2563eb','#0891b2','#65a30d','#9333ea'
    ];
    function avatarColor(name) {
        var h = 0;
        for (var i = 0; i < (name||'').length; i++) h = ((h << 5) - h + name.charCodeAt(i)) | 0;
        return AVATAR_COLORS[Math.abs(h) % AVATAR_COLORS.length];
    }
    function initials(given, family) {
        var g = (given||'').charAt(0).toUpperCase();
        var f = (family||'').charAt(0).toUpperCase();
        return g + f || '?';
    }

    /* ── SVG ring helper ── */
    function svgRing(pct, size, stroke, colorFn) {
        var r = (size - stroke) / 2;
        var circ = 2 * Math.PI * r;
        var offset = circ * (1 - pct / 100);
        var color = colorFn ? colorFn(pct) : (pct >= 75 ? '#166534' : pct >= 40 ? '#a16207' : '#991b1b');
        return '<svg width="' + size + '" height="' + size + '" viewBox="0 0 ' + size + ' ' + size + '">' +
            '<circle class="ea-score-ring-bg" cx="' + (size/2) + '" cy="' + (size/2) + '" r="' + r + '" stroke-width="' + stroke + '"/>' +
            '<circle class="ea-score-ring-fill" cx="' + (size/2) + '" cy="' + (size/2) + '" r="' + r + '" stroke-width="' + stroke + '" ' +
            'stroke="' + color + '" stroke-dasharray="' + circ + '" stroke-dashoffset="' + offset + '"/>' +
            '</svg>';
    }

    /* ── Composite quality score ── */
    function computeScore(authors, stats) {
        if (!authors || !authors.length) return 0;
        var score = 0;
        var total = authors.length;

        /* 1. Match rate (0-35 pts) */
        var matched = authors.filter(function(a) {
            return a.openalex_match_status === 'auto' || a.openalex_match_status === 'confirmed';
        }).length;
        score += (matched / total) * 35;

        /* 2. Average h-index component (0-25 pts, logarithmic) */
        var avgH = stats.avg_h_index || 0;
        if (avgH > 0) score += Math.min(25, Math.log2(avgH + 1) * 5);

        /* 3. Country diversity (0-15 pts) */
        var cc = stats.country_count || 0;
        score += Math.min(15, cc * 5);

        /* 4. Institution diversity (0-15 pts) */
        var ic = stats.institution_count || 0;
        score += Math.min(15, ic * 5);

        /* 5. No pending authors bonus (0-10 pts) */
        var pending = stats.pending_count || 0;
        if (pending === 0) score += 10;
        else score += Math.max(0, 10 - pending * 3);

        return Math.min(100, Math.round(score));
    }

    function scoreColor(s) {
        if (s >= 75) return '#166534';
        if (s >= 50) return '#a16207';
        return '#991b1b';
    }

    function scoreLabel(s) {
        if (s >= 80) return 'Excellent author profile';
        if (s >= 60) return 'Good author profile \u2014 some authors may need verification';
        if (s >= 40) return 'Fair \u2014 several authors pending or unmatched';
        return 'Needs attention \u2014 most authors unverified';
    }

    /* ── Status helpers ── */
    function statusClass(s) {
        switch (s) {
            case 'auto': return 'matched';
            case 'confirmed': return 'confirmed';
            case 'pending': return 'pending';
            case 'rejected': return 'rejected';
            default: return 'notfound';
        }
    }
    function statusText(s) {
        switch (s) {
            case 'auto': return '\u2713 Matched';
            case 'confirmed': return '\u2713 Confirmed';
            case 'pending': return '\u25CB Pending';
            case 'not_found': case 'not_searched': return '\u2715 Not Found';
            case 'rejected': return '\u2715 Rejected';
            default: return s || 'Unknown';
        }
    }

    /* ── Advisory Flag Icons (SVG) ── */
    var FLAG_ICONS = {
        globe: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10A15.3 15.3 0 0 1 12 2z"/></svg>',
        building: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V7l8-4v18M19 21V11l-6-4M9 9v.01M9 13v.01M9 17v.01"/></svg>',
        star: '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>',
        citation: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 17l2-5H3V6h6v6l-2 5H6zm11 0l2-5h-5V6h6v6l-2 5h-1z"/></svg>',
        orcid: '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1.5 4.5c.55 0 1 .45 1 1s-.45 1-1 1-1-.45-1-1 .45-1 1-1zm-1 3h2v7h-2v-7zm4 0h2.5c2.5 0 3.5 1.5 3.5 3.5S18.5 16.5 16 16.5h-2.5v-7zm2 5.5h.5c1.38 0 1.5-1.12 1.5-1.5s-.12-1.5-1.5-1.5H15.5v3z"/></svg>',
        'new': '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>',
        alert: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
        info: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>',
        shield: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>'
    };
    function flagIcon(name) { return FLAG_ICONS[name] || FLAG_ICONS.info; }

    /* ── Advisory Panel Renderer ── */
    function renderAdvisoryPanel(flags) {
        var positive = flags.filter(function(f) { return f.type === 'positive'; });
        var caution  = flags.filter(function(f) { return f.type === 'caution'; });

        var h = '<div class="ea-advisory-panel">';

        /* Header */
        h += '<div class="ea-advisory-header">';
        h += '<div class="ea-advisory-title">';
        h += flagIcon('shield');
        h += '<span>Submission Advisory</span>';
        h += '</div>';
        h += '<div class="ea-advisory-summary">';
        if (positive.length > 0) h += '<span class="ea-advisory-count ea-advisory-count--positive">' + positive.length + ' positive</span>';
        if (caution.length > 0) h += '<span class="ea-advisory-count ea-advisory-count--caution">' + caution.length + ' caution</span>';
        h += '</div>';
        h += '</div>';

        /* Disclaimer */
        h += '<div class="ea-advisory-disclaimer">';
        h += flagIcon('info');
        h += '<span>Advisory only \u2014 These signals are computed from journal and OpenAlex data to help editors assess submission diversity and author credibility. They do not represent official Scopus, DOAJ, or any indexing body\u2019s evaluation criteria. Editorial judgment should always prevail.</span>';
        h += '</div>';

        /* Positive signals */
        if (positive.length > 0) {
            h += '<div class="ea-advisory-section ea-advisory-section--positive">';
            h += '<div class="ea-advisory-section-head">';
            h += '<span class="ea-advisory-section-icon ea-advisory-section-icon--positive">\u2714</span>';
            h += '<span>Positive Signals</span>';
            h += '</div>';
            h += '<div class="ea-advisory-flags">';
            positive.forEach(function(f, i) {
                h += '<div class="ea-advisory-flag ea-advisory-flag--positive" style="animation-delay:' + (i * 60) + 'ms">';
                h += '<div class="ea-advisory-flag-icon">' + flagIcon(f.icon || 'star') + '</div>';
                h += '<div class="ea-advisory-flag-body">';
                h += '<div class="ea-advisory-flag-msg">' + esc(f.message) + '</div>';
                h += '<div class="ea-advisory-flag-cat">' + esc(f.category) + '</div>';
                h += '</div>';
                h += '</div>';
            });
            h += '</div></div>';
        }

        /* Caution signals */
        if (caution.length > 0) {
            h += '<div class="ea-advisory-section ea-advisory-section--caution">';
            h += '<div class="ea-advisory-section-head">';
            h += '<span class="ea-advisory-section-icon ea-advisory-section-icon--caution">\u26A0</span>';
            h += '<span>Caution Signals</span>';
            h += '</div>';
            h += '<div class="ea-advisory-flags">';
            caution.forEach(function(f, i) {
                h += '<div class="ea-advisory-flag ea-advisory-flag--caution" style="animation-delay:' + (i * 60) + 'ms">';
                h += '<div class="ea-advisory-flag-icon">' + flagIcon(f.icon || 'alert') + '</div>';
                h += '<div class="ea-advisory-flag-body">';
                h += '<div class="ea-advisory-flag-msg">' + esc(f.message) + '</div>';
                h += '<div class="ea-advisory-flag-cat">' + esc(f.category) + '</div>';
                h += '</div>';
                h += '</div>';
            });
            h += '</div></div>';
        }

        h += '</div>';
        return h;
    }

    /* ======================================================
       MAIN RENDER
       ====================================================== */

    function render(root, d, cfg) {
        var authors = d.authors || [];
        var stats   = d.stats || {};
        var subKw   = d.submission_keywords || [];
        var freq    = d.author_frequency || {};
        var score   = computeScore(authors, stats);

        var h = '<div class="ea-intel-wrap" data-ea-intel-rendered="' + (++_renders) + '">';

        /* ── Synced notice ── */
        if (d.was_synced) {
            h += '<div class="ea-intel-synced">\u2713 Authors enriched via OpenAlex</div>';
        }

        /* ── Quality Score Banner ── */
        h += '<div class="ea-score-banner">';
        h += '<div class="ea-score-ring">';
        h += svgRing(score, 80, 6, scoreColor);
        h += '<div class="ea-score-ring-label">' + score + '<small>Score</small></div>';
        h += '</div>';
        h += '<div class="ea-score-body">';
        h += '<h2>Submission Quality Score</h2>';
        h += '<p>' + esc(scoreLabel(score)) + '</p>';
        h += '</div>';
        h += '</div>';

        /* ── Submission Advisory Panel ── */
        var flags = d.advisory_flags || [];
        if (flags.length > 0) {
            h += renderAdvisoryPanel(flags);
        }

        /* ── Stat Pills ── */
        h += '<div class="ea-stat-pills">';
        h += statPill('\uD83D\uDC64', 'blue', fmt(stats.author_count), 'Authors');
        h += statPill('\uD83C\uDF0D', 'green', fmt(stats.country_count), 'Countries');
        h += statPill('\uD83C\uDFDB', 'purple', fmt(stats.institution_count), 'Institutions');
        h += statPill('\uD83D\uDCCA', 'amber', stats.avg_h_index != null ? String(stats.avg_h_index) : '\u2014', 'Avg h-index');
        if (stats.pending_count > 0) {
            h += statPill('\u26A0', 'rose', String(stats.pending_count), 'Pending');
        }
        h += '</div>';

        /* ── Submission Keywords ── */
        if (subKw.length > 0) {
            h += '<div class="ea-intel-sub-keywords">';
            h += '<div class="ea-intel-sub-keywords-title">Submission Keywords</div>';
            h += '<div class="ea-intel-sub-keywords-list">';
            subKw.forEach(function(kw) {
                h += '<span class="ea-intel-sub-kw">' + esc(kw) + '</span>';
            });
            h += '</div></div>';
        }

        /* ── Section Head ── */
        h += '<div class="ea-section-head">';
        h += '<h3>Author Profiles</h3>';
        h += '<span class="ea-count">' + authors.length + '</span>';
        h += '</div>';

        /* ── Author Cards ── */
        if (!authors.length) {
            h += '<div class="ea-intel-empty">';
            h += '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0"/></svg>';
            h += '<div>No author data available for this submission.</div>';
            h += '</div>';
        } else {
            h += '<div class="ea-intel-grid">';
            authors.forEach(function(a) {
                h += authorCard(a, subKw, freq);
            });
            h += '</div>';
        }

        /* ── CTA ── */
        h += '<div class="ea-intel-cta">';
        h += '<p>Review complete? Continue to the editorial workflow.</p>';
        h += '<button class="ea-intel-cta-btn" id="ea-intel-go-workflow">Continue to Workflow \u2192</button>';
        h += '</div>';

        h += '</div>';
        root.innerHTML = h;

        /* Bind actions */
        bindActions(root, cfg);

        /* CTA: switch to workflow tab */
        var ctaBtn = root.querySelector('#ea-intel-go-workflow');
        if (ctaBtn) {
            ctaBtn.addEventListener('click', function(e) {
                e.preventDefault();
                var allBtns = document.querySelectorAll('button[role="tab"], .pkpTabs__button');
                for (var i = 0; i < allBtns.length; i++) {
                    if (/workflow/i.test(allBtns[i].textContent) && !/author/i.test(allBtns[i].textContent) && !/intel/i.test(allBtns[i].textContent)) {
                        allBtns[i].click(); return;
                    }
                }
            });
        }

        console.log(TAG, 'Rendered', authors.length, 'authors, score=' + score);
    }

    /* ── Stat Pill ── */
    function statPill(icon, cls, val, label) {
        return '<div class="ea-stat-pill">' +
            '<div class="ea-stat-pill-icon ' + cls + '">' + icon + '</div>' +
            '<div><div class="ea-stat-pill-val">' + esc(val) + '</div>' +
            '<div class="ea-stat-pill-lbl">' + esc(label) + '</div></div>' +
            '</div>';
    }

    /* ── Author Card ── */
    function authorCard(a, subKw, freq) {
        var isPending = a.openalex_match_status === 'pending';
        var cls = 'ea-intel-card' + (isPending ? ' ea-intel-card--pending' : '');
        var name = (a.given_name || '') + ' ' + (a.family_name || a.full_name || '');

        var h = '<div class="' + cls + '">';

        /* Header: avatar + name + confidence ring */
        h += '<div class="ea-intel-card-head">';
        h += '<div class="ea-intel-avatar" style="background:' + avatarColor(name) + '">' + esc(initials(a.given_name, a.family_name || a.full_name)) + '</div>';
        h += '<div class="ea-intel-name">' + esc(name.trim());
        h += ' <span class="ea-intel-status ea-intel-status--' + statusClass(a.openalex_match_status) + '">' + statusText(a.openalex_match_status) + '</span>';

        /* Frequency badge */
        var aid = a.ojs_author_id || a.author_id || 0;
        var f = freq[aid] || freq[String(aid)] || 0;
        if (f > 1) h += ' <span class="ea-intel-freq">' + f + ' subs</span>';

        h += '<small>' + esc(a.parsed_institution || a.raw_affiliation || '\u2014') + '</small>';
        h += '</div>';

        /* Confidence ring */
        if (a.confidence_score != null) {
            var pct = Math.round(a.confidence_score * 100);
            h += '<div class="ea-conf-ring">';
            h += '<svg width="34" height="34" viewBox="0 0 34 34"><circle class="ea-conf-ring-bg" cx="17" cy="17" r="14" stroke-width="3"/>';
            var circ = 2 * Math.PI * 14;
            var off = circ * (1 - pct / 100);
            var cc = pct >= 75 ? '#166534' : pct >= 40 ? '#a16207' : '#991b1b';
            h += '<circle class="ea-conf-ring-fill" cx="17" cy="17" r="14" stroke-width="3" stroke="' + cc + '" stroke-dasharray="' + circ.toFixed(1) + '" stroke-dashoffset="' + off.toFixed(1) + '" style="transform:rotate(-90deg);transform-origin:center"/>';
            h += '</svg>';
            h += '<div class="ea-conf-ring-pct">' + pct + '%</div>';
            h += '</div>';
        }

        h += '</div>';

        /* ORCID */
        if (a.orcid) {
            h += '<div class="ea-intel-orcid">\uD83C\uDD98 ' + esc(a.orcid) + '</div>';
        }

        /* Metrics */
        if (a.openalex_author_id) {
            h += '<div class="ea-intel-metrics">';
            h += metricBox(a.h_index, 'h-index');
            h += metricBox(a.works_count, 'Works');
            h += metricBox(a.cited_by_count, 'Citations');
            h += '</div>';
        }

        /* Detail rows */
        h += '<div class="ea-intel-details">';
        h += detailRow('Country', a.parsed_country_name || a.parsed_country_code || '\u2014');
        if (a.openalex_author_id) {
            h += detailRow('OpenAlex', '<span style="font-size:.65rem;opacity:.7">' + esc(a.openalex_author_id) + '</span>');
        }
        h += '</div>';

        /* Keywords */
        var oaKw = parseKeywords(a.openalex_keywords_json);
        if (oaKw.length > 0) {
            h += keywordSection(oaKw, subKw);
        }

        /* Actions */
        h += '<div class="ea-intel-actions">';
        if (isPending && a.openalex_author_id) {
            h += '<button class="ea-intel-btn ea-intel-btn--confirm ea-act-confirm" data-author="' + (a.ojs_author_id || a.author_id || '') + '" data-openalex="' + esc(a.openalex_author_id) + '">\u2713 Confirm</button>';
            h += '<button class="ea-intel-btn ea-intel-btn--reject ea-act-reject" data-author="' + (a.ojs_author_id || a.author_id || '') + '">\u2715 Reject</button>';
        }
        h += '<button class="ea-intel-btn ea-intel-btn--search ea-act-disambig" data-author="' + (a.ojs_author_id || a.author_id || '') + '" data-name="' + esc(name.trim()) + '" data-aff="' + esc(a.raw_affiliation || '') + '" data-orcid="' + esc(a.orcid || '') + '">\uD83D\uDD0D Search OpenAlex</button>';
        h += '</div>';

        h += '</div>';
        return h;
    }

    function metricBox(val, label) {
        return '<div class="ea-intel-metric">' +
            '<span class="ea-intel-metric-val">' + (val != null ? fmt(val) : '\u2014') + '</span>' +
            '<span class="ea-intel-metric-lbl">' + esc(label) + '</span>' +
            '</div>';
    }

    function detailRow(label, val) {
        return '<div class="ea-intel-detail"><span>' + esc(label) + '</span><span>' + val + '</span></div>';
    }

    function parseKeywords(json) {
        if (!json) return [];
        try {
            var p = typeof json === 'string' ? JSON.parse(json) : json;
            return Array.isArray(p) ? p : [];
        } catch(e) { return []; }
    }

    function keywordSection(oaKw, subKw) {
        var subLower = (subKw || []).map(function(k) { return k.toLowerCase(); });
        var h = '<div class="ea-intel-keywords">';
        h += '<div class="ea-intel-kw-label">Research Topics</div>';
        h += '<div class="ea-intel-kw-list">';
        var overlap = 0;
        oaKw.slice(0, 10).forEach(function(kw) {
            var isMatch = subLower.length > 0 && subLower.some(function(sk) {
                return kw.toLowerCase().indexOf(sk) !== -1 || sk.indexOf(kw.toLowerCase()) !== -1;
            });
            if (isMatch) overlap++;
            h += '<span class="ea-intel-kw' + (isMatch ? ' ea-intel-kw--match' : '') + '">' + esc(kw) + '</span>';
        });
        h += '</div>';
        if (subLower.length > 0) {
            var cls = overlap >= 2 ? 'good' : overlap >= 1 ? 'warn' : 'bad';
            var icon = overlap >= 1 ? '\u2714' : '\u26A0';
            h += '<div class="ea-intel-kw-overlap ' + cls + '">' + icon + ' ' + overlap + ' keyword overlap' + (overlap !== 1 ? 's' : '') + '</div>';
        }
        h += '</div>';
        return h;
    }

    /* ======================================================
       ACTIONS
       ====================================================== */

    function bindActions(root, cfg) {
        root.querySelectorAll('.ea-act-confirm').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                var aid = btn.getAttribute('data-author');
                var oaId = btn.getAttribute('data-openalex');
                btn.disabled = true; btn.textContent = 'Saving\u2026';
                fetchJSON(cfg.confirmUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: 'ojs_author_id=' + encodeURIComponent(aid) + '&openalex_id=' + encodeURIComponent(oaId)
                }, 'confirmMatch').then(function() { refetch(); })
                .catch(function() { btn.textContent = 'Error'; });
            });
        });

        root.querySelectorAll('.ea-act-reject').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                var aid = btn.getAttribute('data-author');
                btn.disabled = true; btn.textContent = 'Saving\u2026';
                fetchJSON(cfg.rejectUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: 'ojs_author_id=' + encodeURIComponent(aid)
                }, 'rejectMatch').then(function() { refetch(); })
                .catch(function() { btn.textContent = 'Error'; });
            });
        });

        root.querySelectorAll('.ea-act-disambig').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.preventDefault(); e.stopPropagation();
                var aid = btn.getAttribute('data-author');
                var name = btn.getAttribute('data-name');
                var aff = btn.getAttribute('data-aff');
                var orcid = btn.getAttribute('data-orcid');
                openDisambigModal(aid, name, aff, orcid, cfg);
            });
        });
    }

    function refetch() {
        _data     = null;
        _fetching = false;
        _errHTML  = null;
        var root = document.getElementById('ea-intel-root');
        if (root) {
            root.innerHTML = '<div class="ea-intel-loading"><span class="pkp_spinner"></span> Refreshing\u2026</div>';
        }
    }

    /* ── Disambiguation Modal ── */
    function openDisambigModal(authorId, name, aff, orcid, cfg) {
        var _orcid = orcid || '';
        var overlay = document.createElement('div');
        overlay.className = 'ea-modal';
        overlay.innerHTML = '<div class="ea-modal-content">' +
            '<div class="ea-modal-header"><h2>Search OpenAlex</h2><button class="ea-modal-close">&times;</button></div>' +
            '<div class="ea-modal-body">' +
            '<div style="margin-bottom:12px">' +
            '<label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:4px;color:#1B2A4A">Author Name</label>' +
            '<input type="text" id="ea-intel-disambig-name" value="' + esc(name || '') + '" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.9rem" />' +
            '</div>' +
            '<div style="margin-bottom:12px">' +
            '<label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:4px;color:#1B2A4A">Affiliation (optional)</label>' +
            '<input type="text" id="ea-intel-disambig-aff" value="' + esc(aff || '') + '" style="width:100%;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.9rem" />' +
            '</div>' +
            '<button type="button" id="ea-intel-disambig-search" class="pkp_button" style="background:#006798;border-color:#006798;color:#fff;padding:6px 16px;border-radius:6px;font-size:.85rem;cursor:pointer;margin-bottom:12px">Search</button>' +
            '<div id="ea-intel-disambig-results"><div class="ea-intel-loading"><span class="pkp_spinner"></span> Searching\u2026</div></div>' +
            '</div></div>';
        document.body.appendChild(overlay);
        overlay.querySelector('.ea-modal-close').addEventListener('click', function() { overlay.remove(); });
        overlay.addEventListener('click', function(e) { if (e.target === overlay) overlay.remove(); });

        function doSearch() {
            var sn = (document.getElementById('ea-intel-disambig-name') || {}).value || '';
            var sa = (document.getElementById('ea-intel-disambig-aff') || {}).value || '';
            var rd = document.getElementById('ea-intel-disambig-results');
            if (!sn.trim()) { if (rd) rd.innerHTML = '<div style="color:#991b1b;padding:8px">Enter a name.</div>'; return; }
            if (rd) rd.innerHTML = '<div class="ea-intel-loading"><span class="pkp_spinner"></span> Searching\u2026</div>';

            var url = cfg.disambigUrl + (cfg.disambigUrl.indexOf('?') !== -1 ? '&' : '?') +
                      'name=' + encodeURIComponent(sn.trim()) + '&affiliation=' + encodeURIComponent(sa.trim()) +
                      (_orcid ? '&orcid=' + encodeURIComponent(_orcid) : '');

            fetchJSON(url, {}, 'disambiguate')
                .then(function(d) {
                    var cands = d.candidates || [];
                    if (!cands.length) { rd.innerHTML = '<div style="text-align:center;color:#64748b;padding:16px">No candidates found.</div>'; return; }
                    var ch = '';
                    cands.forEach(function(c) {
                        ch += '<div class="ea-candidate">';
                        ch += '<div class="ea-candidate-name">' + esc(c.display_name || '') + '</div>';
                        var inst = (c.last_known_institutions && c.last_known_institutions[0]) ? c.last_known_institutions[0].display_name : '';
                        var cntry = (c.last_known_institutions && c.last_known_institutions[0] && c.last_known_institutions[0].country_code) ? c.last_known_institutions[0].country_code : '';
                        if (inst) ch += '<div class="ea-candidate-meta">' + esc(inst) + (cntry ? ' (' + esc(cntry) + ')' : '') + '</div>';
                        ch += '<div class="ea-candidate-meta">h-index: ' + (c.summary_stats ? c.summary_stats.h_index : '?') +
                             ' | Works: ' + (c.works_count || '?') + ' | Citations: ' + (c.cited_by_count || '?') + '</div>';
                        ch += '<div class="ea-candidate-actions"><button class="ea-pick ea-intel-btn ea-intel-btn--confirm" data-oa="' + esc(c.id || '') + '">Select</button></div>';
                        ch += '</div>';
                    });
                    rd.innerHTML = ch;
                    rd.querySelectorAll('.ea-pick').forEach(function(btn) {
                        btn.addEventListener('click', function() {
                            var oaId = btn.getAttribute('data-oa');
                            btn.disabled = true; btn.textContent = 'Confirming\u2026';
                            fetchJSON(cfg.confirmUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                                body: 'ojs_author_id=' + encodeURIComponent(authorId) + '&openalex_id=' + encodeURIComponent(oaId)
                            }, 'confirmMatch').then(function() { overlay.remove(); refetch(); })
                            .catch(function() { btn.textContent = 'Error'; });
                        });
                    });
                })
                .catch(function(err) {
                    rd.innerHTML = '<div class="ea-intel-error"><strong>Search failed</strong> ' + esc(err.message) + '</div>';
                });
        }

        overlay.querySelector('#ea-intel-disambig-search').addEventListener('click', function(e) { e.preventDefault(); doSearch(); });
        overlay.querySelectorAll('#ea-intel-disambig-name, #ea-intel-disambig-aff').forEach(function(input) {
            input.addEventListener('keydown', function(e) { if (e.key === 'Enter') { e.preventDefault(); doSearch(); } });
        });
        doSearch();
    }

    /* ======================================================
       WATCHER (same pattern as workflowTab)
       ====================================================== */

    function tick() {
        var root = document.getElementById('ea-intel-root');
        if (!root) return;
        var cfg = readConfig(root);
        if (!cfg.submissionId || !cfg.panelUrl) return;
        if (!_config) _config = cfg;

        /* Already rendered? */
        if (root.querySelector('[data-ea-intel-rendered]')) return;

        /* Error cached? */
        if (_errHTML) { root.innerHTML = _errHTML; return; }

        /* Have data? Re-render */
        if (_data) {
            render(root, _data, cfg);
            return;
        }

        /* Fetch */
        if (!_fetching) {
            _fetching = true;
            var url = cfg.panelUrl + (cfg.panelUrl.indexOf('?') !== -1 ? '&' : '?') + 'submissionId=' + cfg.submissionId;
            fetchJSON(url, {}, 'submissionPanel')
                .then(function(d) {
                    if (d.error) {
                        _errHTML = '<div class="ea-intel-error" data-ea-intel-rendered="err"><strong>Error:</strong> ' + esc(d.message || d.detail || 'Unknown error') + '</div>';
                        root.innerHTML = _errHTML;
                        return;
                    }
                    _data = d;
                    render(root, d, cfg);
                })
                .catch(function(err) {
                    _errHTML = '<div class="ea-intel-error" data-ea-intel-rendered="err"><strong>Error:</strong> ' + esc(err.message) +
                        (err.responseText ? '<pre>' + esc(err.responseText.substring(0, 500)) + '</pre>' : '') + '</div>';
                    root.innerHTML = _errHTML;
                });
        }
    }

    setInterval(tick, 400);
    tick();
    console.log(TAG, 'Watcher started');

    /* Auto-switch to Author Intelligence tab as default AND reorder tab buttons */
    setTimeout(function() {
        /* 1. Reorder tab buttons: move Author Intelligence to first position */
        var tabList = document.querySelector('[role="tablist"], .pkpTabs__buttons');
        if (tabList) {
            var allBtns = tabList.querySelectorAll('button[role="tab"], .pkpTabs__button');
            var aiBtn = null;
            for (var i = 0; i < allBtns.length; i++) {
                if (/author\s*intel/i.test(allBtns[i].textContent)) { aiBtn = allBtns[i]; break; }
            }
            if (aiBtn && aiBtn !== tabList.firstElementChild) {
                tabList.insertBefore(aiBtn, tabList.firstElementChild);
                console.log(TAG, 'Tab button reordered: Author Intelligence moved to first position');
            }
        }

        /* 2. Auto-switch to Author Intelligence tab */
        if (!window.location.hash || window.location.hash === '#' || window.location.hash === '#workflow') {
            if (typeof pkp !== 'undefined' && pkp.eventBus) {
                pkp.eventBus.$emit('open-tab', 'ea-author-intel');
            }
        }
    }, 300);
})();
{/literal}
</script>
