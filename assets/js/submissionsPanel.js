/**
 * submissionsPanel.js  v2.2.0
 * Journal-Wide Editorial Analytics - Collapsible Ribbon for OJS Submissions.
 * Loaded via TemplateManager::display hook with backend context.
 *
 * DEBUG BUILD - verbose console logging enabled
 */
(function() {
    'use strict';
    var TAG = '[EA-SP]';
    var cfg = window.__eaSpCfg || {};
    var _chartsLoaded = false, _chartsLoading = false;
    var _chartInstances = [];
    var _leafletMap = null;
    var _syncTimer = null;
    var _chartsRendered = false;
    var _journalData = null;
    var _drawerOpen = false;

    console.log(TAG, 'v2.2.0 loaded');
    console.log(TAG, 'cfg =', JSON.stringify(cfg));
    console.log(TAG, 'document.readyState =', document.readyState);
    console.log(TAG, 'location.pathname =', location.pathname);

    if (document.readyState === 'loading') {
        console.log(TAG, 'Waiting for DOMContentLoaded...');
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        console.log(TAG, 'DOM already ready, calling boot()');
        boot();
    }

    /* ================================================================
       BOOT
       ================================================================ */
    function boot() {
        console.log(TAG, 'boot() called');

        // Primary: insert before .app__body (between header and body)
        var appBody = document.querySelector('.app__body');
        if (appBody && appBody.parentNode) {
            console.log(TAG, 'Found .app__body, inserting panel before it');
            insertPanel(appBody.parentNode, appBody);
            return;
        }

        // Fallback selectors
        var selectors = [
            'main.app__main',
            '.app__main',
            '#pkp_content_main',
            '.pkp_page_content',
            '#app > div'
        ];

        var target = null;
        for (var i = 0; i < selectors.length; i++) {
            var el = document.querySelector(selectors[i]);
            console.log(TAG, 'Trying selector "' + selectors[i] + '":', el ? 'FOUND' : 'not found');
            if (el && !target) target = el;
        }

        if (!target) {
            console.warn(TAG, 'No target found on first try, starting retry loop...');
            var retries = 0;
            var iv = setInterval(function() {
                retries++;
                var ab = document.querySelector('.app__body');
                if (ab && ab.parentNode) {
                    clearInterval(iv);
                    console.log(TAG, 'Retry #' + retries + ': found .app__body');
                    insertPanel(ab.parentNode, ab);
                    return;
                }
                for (var j = 0; j < selectors.length; j++) {
                    var el2 = document.querySelector(selectors[j]);
                    if (el2 && !target) {
                        console.log(TAG, 'Retry #' + retries + ': found "' + selectors[j] + '"');
                        target = el2;
                    }
                }
                if (target || retries > 30) {
                    clearInterval(iv);
                    if (!target) {
                        console.error(TAG, 'GAVE UP after 30 retries. Falling back to document.body');
                        target = document.body;
                    }
                    console.log(TAG, 'insertPanel() with target:', target.tagName, target.className || target.id || '');
                    insertPanel(target, null);
                }
            }, 300);
            return;
        }
        console.log(TAG, 'insertPanel() with target:', target.tagName, target.className || target.id || '');
        insertPanel(target, null);
    }

    /* ================================================================
       BUILD
       ================================================================ */
    function insertPanel(parent, beforeEl) {
        console.log(TAG, 'insertPanel() called, parent =', parent, ', beforeEl =', beforeEl);

        var panel = document.createElement('div');
        panel.id = 'ea-submissions-panel';
        if (beforeEl) parent.insertBefore(panel, beforeEl);
        else if (parent.firstChild) parent.insertBefore(panel, parent.firstChild);
        else parent.appendChild(panel);
        console.log(TAG, 'Panel div inserted into DOM');

        var h = '';

        /* Ribbon bar */
        h += '<div class="ea-ribbon" id="ea-ribbon">';
        h += '  <svg class="ea-ribbon-icon" viewBox="0 0 24 24" fill="none" stroke="#006798" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 16l4-8 4 4 5-9"/></svg>';
        h += '  <span class="ea-ribbon-title">Editorial Analytics</span>';
        h += '  <div class="ea-ribbon-kpis">';
        h += chip('ea-kpi-subs', '\u2014', 'Submissions');
        h += chip('ea-kpi-authors', '\u2014', 'Authors');
        h += chip('ea-kpi-countries', '\u2014', 'Countries');
        h += chip('ea-kpi-inst', '\u2014', 'Institutions');
        h += chip('ea-kpi-h', '\u2014', 'Avg h-index');
        h += '  </div>';
        h += '  <div class="ea-ribbon-toggle" id="ea-toggle"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M6 9l6 6 6-6"/></svg></div>';
        h += '</div>';

        /* Progress */
        h += '<div class="ea-progress" id="ea-progress"><div class="ea-bar-wrap"><div class="ea-bar" id="ea-bar"></div></div><span class="ea-bar-label" id="ea-bar-label">Syncing\u2026</span></div>';

        /* Drawer */
        h += '<div class="ea-drawer" id="ea-drawer"><div class="ea-drawer-inner">';

        /* Action bar */
        h += '<div class="ea-action-bar">';
        h += '  <span class="ea-sync-status" id="ea-sync-status"></span>';
        h += '  <button type="button" class="ea-btn ea-btn-primary" id="ea-sync">Sync</button>';
        h += '  <button type="button" class="ea-btn" id="ea-full-sync">Full Sync</button>';
        if (cfg.exportUrl) h += '<a href="' + esc(cfg.exportUrl) + '" class="ea-btn" target="_blank">CSV</a>';
        if (cfg.exportPdfUrl) h += '<a href="' + esc(cfg.exportPdfUrl) + '" class="ea-btn" target="_blank">PDF</a>';
        h += '</div>';

        /* Chart grid */
        h += '<div class="ea-chart-grid">';
        h += card('Author Credibility (h-index)', 'ea-chart-cred', '<path d="M3 3v18h18"/><path d="M7 16l4-8 4 4 5-9"/>');
        h += card('Geographic Distribution', 'ea-chart-map', '<circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10A15.3 15.3 0 0112 2z"/>', true);
        h += card('Keyword Frequency', 'ea-chart-kw', '<circle cx="12" cy="12" r="4"/><circle cx="4" cy="4" r="2"/><circle cx="20" cy="8" r="3"/>');
        h += card('Institutional Mix', 'ea-chart-inst', '<path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5M2 12l10 5 10-5"/>');
        h += card('Submission Trend', 'ea-chart-trend', '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>');
        h += card('Repeat Authors', 'ea-chart-repeat', '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/>');
        h += '</div>';

        h += '<div class="ea-no-data" id="ea-no-data">No data yet \u2014 click "Sync" to import submissions.</div>';
        h += '</div></div>';

        console.log(TAG, 'Setting innerHTML (' + h.length + ' chars)');
        panel.innerHTML = h;

        var ribbonEl = document.getElementById('ea-ribbon');
        var syncEl = document.getElementById('ea-sync');
        var fullSyncEl = document.getElementById('ea-full-sync');

        console.log(TAG, 'DOM check: ea-ribbon =', !!ribbonEl, ', ea-sync =', !!syncEl, ', ea-full-sync =', !!fullSyncEl);
        console.log(TAG, 'Panel offsetHeight =', panel.offsetHeight, ', display =', getComputedStyle(panel).display);

        if (ribbonEl) {
            ribbonEl.addEventListener('click', toggleDrawer);
            console.log(TAG, 'Ribbon click listener attached');
        } else {
            console.error(TAG, 'CRITICAL: ea-ribbon element not found after innerHTML!');
        }
        if (syncEl) syncEl.addEventListener('click', function(e) { e.stopPropagation(); startSync(false); });
        if (fullSyncEl) fullSyncEl.addEventListener('click', function(e) { e.stopPropagation(); startSync(true); });

        console.log(TAG, 'Calling loadData()...');
        loadData();
        console.log(TAG, 'Panel initialized successfully');
    }

    /* -- Helpers -- */
    function esc(s) { var d = document.createElement('div'); d.appendChild(document.createTextNode(s || '')); return d.innerHTML; }
    function fmt(n) { return n != null ? Number(n).toLocaleString() : '\u2014'; }
    function chip(id, val, lbl) {
        return '<span class="ea-chip"><span class="ea-chip-val" id="' + id + '">' + val + '</span><span class="ea-chip-lbl">' + lbl + '</span></span>';
    }
    function card(title, id, svgPath, isMap) {
        var cls = isMap ? 'ea-chart-area ea-map' : 'ea-chart-area';
        return '<div class="ea-chart-card"><div class="ea-chart-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' + svgPath + '</svg>' + esc(title) + '</div><div id="' + id + '" class="' + cls + '"></div></div>';
    }
    function setText(id, val) { var el = document.getElementById(id); if (el) el.textContent = val; }

    /* ================================================================
       DRAWER TOGGLE
       ================================================================ */
    function toggleDrawer() {
        console.log(TAG, 'toggleDrawer() called, current _drawerOpen =', _drawerOpen);
        var drawer = document.getElementById('ea-drawer');
        var toggle = document.getElementById('ea-toggle');
        if (!drawer) { console.error(TAG, 'ea-drawer not found!'); return; }
        _drawerOpen = !_drawerOpen;
        console.log(TAG, 'Drawer now:', _drawerOpen ? 'OPENING' : 'CLOSING');
        if (_drawerOpen) {
            drawer.classList.add('ea-drawer-open');
            if (toggle) toggle.classList.add('ea-open');
            if (!_chartsRendered && _journalData) {
                console.log(TAG, 'Charts not rendered yet, loading chart libs...');
                loadChartsIfNeeded(function() { renderCharts(_journalData); _chartsRendered = true; });
            }
        } else {
            drawer.classList.remove('ea-drawer-open');
            if (toggle) toggle.classList.remove('ea-open');
        }
    }

    /* ================================================================
       DATA LOADING
       ================================================================ */
    function fetchJSON(url, opts, label) {
        console.log(TAG, 'fetchJSON:', label, url);
        return fetch(url, Object.assign({ credentials: 'same-origin' }, opts || {}))
            .then(function(r) {
                console.log(TAG, 'fetchJSON', label, 'status:', r.status);
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(function(txt) {
                console.log(TAG, 'fetchJSON', label, 'response length:', txt.length);
                try { return JSON.parse(txt); }
                catch (e) { console.error(TAG, 'JSON parse error', label, txt.substring(0, 300)); throw new Error('Invalid JSON from ' + label); }
            });
    }

    function loadData() {
        console.log(TAG, 'loadData() called');
        if (!cfg.dashboardDataUrl) {
            console.warn(TAG, 'No dashboardDataUrl in cfg! cfg =', JSON.stringify(cfg));
            return;
        }
        console.log(TAG, 'Fetching dashboard data from:', cfg.dashboardDataUrl);
        fetchJSON(cfg.dashboardDataUrl, {}, 'dashboardData')
            .then(function(d) {
                console.log(TAG, 'dashboardData received, keys:', Object.keys(d));
                console.log(TAG, 'summary:', JSON.stringify(d.summary || null));
                _journalData = d;
                renderKPIs(d);
                if (_drawerOpen) {
                    console.log(TAG, 'Drawer is open, rendering charts immediately');
                    loadChartsIfNeeded(function() { renderCharts(d); _chartsRendered = true; });
                } else {
                    console.log(TAG, 'Drawer is closed, charts deferred until open');
                }
            })
            .catch(function(err) {
                console.error(TAG, 'loadData() FAILED:', err.message, err);
                var nd = document.getElementById('ea-no-data');
                if (nd) { nd.textContent = 'Failed: ' + err.message; nd.style.display = ''; }
            });
    }

    function renderKPIs(d) {
        console.log(TAG, 'renderKPIs() called');
        if (!d || !d.summary) { console.warn(TAG, 'No summary data for KPIs'); return; }
        setText('ea-kpi-subs', fmt(d.summary.total_submissions));
        setText('ea-kpi-authors', fmt(d.summary.total_authors));
        setText('ea-kpi-countries', fmt(d.summary.distinct_countries));
        setText('ea-kpi-inst', fmt(d.summary.distinct_institutions));
        setText('ea-kpi-h', d.summary.avg_h_index != null ? parseFloat(d.summary.avg_h_index).toFixed(1) : '\u2014');
        console.log(TAG, 'KPIs rendered: subs=' + d.summary.total_submissions +
            ' authors=' + d.summary.total_authors +
            ' countries=' + d.summary.distinct_countries +
            ' inst=' + d.summary.distinct_institutions);
        var el = document.getElementById('ea-sync-status');
        if (el && d.last_sync) el.innerHTML = 'Last sync: <strong>' + esc(d.last_sync) + '</strong>';
    }

    /* ================================================================
       CHART LIBRARY LOADING
       ================================================================ */
    function loadChartsIfNeeded(cb) {
        console.log(TAG, 'loadChartsIfNeeded() _chartsLoaded=' + _chartsLoaded + ' _chartsLoading=' + _chartsLoading);
        if (_chartsLoaded) { cb(); return; }
        if (_chartsLoading) { var iv = setInterval(function() { if (_chartsLoaded) { clearInterval(iv); cb(); } }, 100); return; }
        _chartsLoading = true;
        var scripts = ['https://cdn.jsdelivr.net/npm/apexcharts', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js'];
        if (!document.querySelector('link[href*="leaflet"]')) {
            var lnk = document.createElement('link'); lnk.rel = 'stylesheet';
            lnk.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
            document.head.appendChild(lnk);
            console.log(TAG, 'Leaflet CSS link added');
        }
        var loaded = 0;
        scripts.forEach(function(src) {
            if (src.indexOf('apexcharts') !== -1 && window.ApexCharts) { console.log(TAG, 'ApexCharts already present'); loaded++; chk(); return; }
            if (src.indexOf('leaflet') !== -1 && window.L) { console.log(TAG, 'Leaflet already present'); loaded++; chk(); return; }
            console.log(TAG, 'Loading script:', src);
            var s = document.createElement('script'); s.src = src;
            s.onload = function() { console.log(TAG, 'Loaded:', src); loaded++; chk(); };
            s.onerror = function() { console.error(TAG, 'FAILED to load:', src); loaded++; chk(); };
            document.head.appendChild(s);
        });
        function chk() { if (loaded >= scripts.length) { _chartsLoaded = true; _chartsLoading = false; console.log(TAG, 'All chart libs loaded'); cb(); } }
    }

    /* ================================================================
       CHART RENDERING
       ================================================================ */
    function renderCharts(d) {
        console.log(TAG, 'renderCharts() called');
        _chartInstances.forEach(function(c) { try { c.destroy(); } catch (e) {} });
        _chartInstances = [];
        if (_leafletMap) { try { _leafletMap.remove(); } catch (e) {} _leafletMap = null; }

        rCred(d.credibility);
        rMap(d.geography);
        rKw(d.keywords);
        rInst(d.institutions);
        rTrend(d.trend);
        rRepeat(d.repeat_authors);
        console.log(TAG, 'All charts rendered');
    }

    /* --- Author Credibility (bar) --- */
    function rCred(b) {
        console.log(TAG, 'rCred() data:', b ? b.length + ' items' : 'null/empty');
        var el = document.getElementById('ea-chart-cred');
        if (!el || !b || !b.length) return;
        el.innerHTML = '';
        var c = new ApexCharts(el, {
            chart: { type: 'bar', height: 280, toolbar: { show: false },
                     background: 'transparent', foreColor: '#555' },
            theme: { mode: 'light' },
            series: [{ name: 'Authors', data: b.map(function(x) { return x.count; }) }],
            xaxis: { categories: b.map(function(x) { return x.bucket; }) },
            colors: ['#006798'],
            plotOptions: { bar: { borderRadius: 6, columnWidth: '55%' } },
            dataLabels: { enabled: false },
            grid: { borderColor: '#e0e0e0' },
            yaxis: { title: { text: 'Authors' } },
            tooltip: { theme: 'light', y: { formatter: function(v) { return v + ' authors'; } } }
        });
        c.render(); _chartInstances.push(c);
    }

    /* --- Geographic Distribution (Leaflet) --- */
    function rMap(geo) {
        console.log(TAG, 'rMap() data:', geo ? (geo.countries ? geo.countries.length + ' countries' : 'no countries') : 'null');
        var el = document.getElementById('ea-chart-map');
        if (!el || !geo || !geo.countries || !geo.countries.length) return;
        if (!window.L) { console.error(TAG, 'Leaflet not loaded, skipping map'); return; }
        el.innerHTML = '';
        el.style.height = '320px';
        var map = L.map(el, { scrollWheelZoom: false, zoomControl: true, attributionControl: false })
                   .setView([20, 0], 2);
        _leafletMap = map;
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors'
        }).addTo(map);
        var cc = cCentres();
        geo.countries.forEach(function(c) {
            var pos = cc[c.country_code]; if (!pos) return;
            var r = Math.max(5, Math.min(25, Math.sqrt(c.count) * 6));
            L.circleMarker(pos, {
                radius: r, fillColor: '#006798', color: '#004465',
                weight: 1.5, fillOpacity: 0.7
            }).bindPopup('<strong>' + (c.country_name || c.country_code) + '</strong><br>' + c.count + ' authors')
              .addTo(map);
        });
        setTimeout(function() { map.invalidateSize(); }, 600);
        setTimeout(function() { map.invalidateSize(); }, 1200);
        var drawer = document.getElementById('ea-drawer');
        if (drawer) {
            var onTEnd = function() { map.invalidateSize(); drawer.removeEventListener('transitionend', onTEnd); };
            drawer.addEventListener('transitionend', onTEnd);
        }
    }

    /* --- Keyword Frequency (bubble cloud) --- */
    function rKw(kws) {
        console.log(TAG, 'rKw() data:', kws ? kws.length + ' keywords' : 'null/empty');
        var el = document.getElementById('ea-chart-kw');
        if (!el) return;
        el.innerHTML = '';
        if (!kws || !kws.length) {
            el.innerHTML = '<div style="text-align:center;color:#999;padding:40px;font-size:.82rem">No keyword data. Run a sync first.</div>';
            return;
        }
        var top = kws.slice(0, 20);
        var maxCount = top[0].count;

        var cloud = document.createElement('div');
        cloud.className = 'ea-bubble-cloud';

        var palette = ['#fbbf24','#f59e0b','#d97706','#b45309','#92400e','#78350f',
                       '#065f46','#047857','#059669','#10b981','#34d399','#6ee7b7',
                       '#a78bfa','#8b5cf6','#7c3aed','#6d28d9','#5b21b6','#4c1d95',
                       '#2563eb','#3b82f6'];

        top.forEach(function(kw, i) {
            var ratio = kw.count / maxCount;
            var size = Math.max(52, Math.round(ratio * 130));
            var fontSize = Math.max(9, Math.round(ratio * 14));
            var color = palette[i % palette.length];
            var satTag = kw.saturated ? ' \u26A0 Saturated!' : '';

            var bubble = document.createElement('div');
            bubble.className = 'ea-bubble';
            bubble.style.cssText = 'width:' + size + 'px;height:' + size + 'px;font-size:' + fontSize + 'px;'
                + 'background:radial-gradient(circle at 35% 35%,' + hexAlpha(color, 0.9) + ',' + hexAlpha(color, 0.5) + ');'
                + 'color:#fff;border:2px solid ' + hexAlpha(color, 0.6) + ';'
                + 'box-shadow:0 0 ' + Math.round(ratio * 20) + 'px ' + hexAlpha(color, 0.3) + ';'
                + 'animation:eaFadeIn .5s ease ' + (i * 0.04) + 's both;';
            bubble.textContent = kw.keyword;

            var tip = document.createElement('div');
            tip.className = 'ea-bubble-tip';
            tip.innerHTML = '<strong>' + esc(kw.keyword) + '</strong>: ' + kw.count
                + ' (' + (kw.percentage || 0) + '%)' + satTag;
            bubble.appendChild(tip);
            cloud.appendChild(bubble);
        });

        if (!document.getElementById('ea-kf-fadein')) {
            var style = document.createElement('style');
            style.id = 'ea-kf-fadein';
            style.textContent = '@keyframes eaFadeIn{from{opacity:0;transform:scale(.5)}to{opacity:1;transform:scale(1)}}';
            document.head.appendChild(style);
        }

        el.appendChild(cloud);
    }

    function hexAlpha(hex, a) {
        var r = parseInt(hex.slice(1, 3), 16) || 0;
        var g = parseInt(hex.slice(3, 5), 16) || 0;
        var b = parseInt(hex.slice(5, 7), 16) || 0;
        return 'rgba(' + r + ',' + g + ',' + b + ',' + a + ')';
    }

    /* --- Institutional Mix (donut + legend) --- */
    function rInst(inst) {
        console.log(TAG, 'rInst() data:', inst ? inst.length + ' institutions' : 'null/empty');
        var el = document.getElementById('ea-chart-inst');
        if (!el || !inst || !inst.length) return;
        el.innerHTML = '';

        var top = inst.slice(0, 10);
        var otherCount = 0;
        for (var i = 10; i < inst.length; i++) otherCount += inst[i].count;
        if (otherCount > 0) top.push({ institution: 'Other', count: otherCount });

        var colors = ['#fbbf24','#f59e0b','#34d399','#2dd4bf','#60a5fa','#a78bfa',
                      '#fb923c','#f87171','#c084fc','#38bdf8','#64748b'];

        var wrap = document.createElement('div');
        wrap.className = 'ea-inst-wrap';

        var chartDiv = document.createElement('div');
        chartDiv.className = 'ea-inst-chart';
        wrap.appendChild(chartDiv);

        var legend = document.createElement('div');
        legend.className = 'ea-inst-legend';
        top.forEach(function(item, idx) {
            var row = document.createElement('div');
            row.className = 'ea-inst-legend-item';
            row.innerHTML = '<span class="ea-inst-legend-dot" style="background:' + colors[idx % colors.length] + '"></span>'
                + '<span class="ea-inst-legend-name" title="' + esc(item.institution || 'Unknown') + '">' + esc(item.institution || 'Unknown') + '</span>'
                + '<span class="ea-inst-legend-count">' + item.count + '</span>';
            legend.appendChild(row);
        });
        wrap.appendChild(legend);
        el.appendChild(wrap);

        var c = new ApexCharts(chartDiv, {
            chart: { type: 'donut', height: 280, background: 'transparent', foreColor: '#555' },
            theme: { mode: 'light' },
            series: top.map(function(x) { return x.count; }),
            labels: top.map(function(x) { return x.institution || 'Unknown'; }),
            colors: colors.slice(0, top.length),
            plotOptions: {
                pie: {
                    donut: {
                        size: '62%',
                        labels: {
                            show: true,
                            name: { show: true, fontSize: '13px', color: '#333' },
                            value: { show: true, fontSize: '18px', fontWeight: 700, color: '#222' },
                            total: { show: true, label: 'Total', color: '#777',
                                formatter: function(w) {
                                    return w.globals.seriesTotals.reduce(function(a, b) { return a + b; }, 0);
                                }
                            }
                        }
                    }
                }
            },
            dataLabels: { enabled: false },
            legend: { show: false },
            stroke: { width: 2, colors: ['#f5f7f9'] },
            tooltip: { theme: 'light' }
        });
        c.render(); _chartInstances.push(c);
    }

    /* --- Submission Trend (area) --- */
    function rTrend(trend) {
        console.log(TAG, 'rTrend() data:', trend ? trend.length + ' months' : 'null/empty');
        var el = document.getElementById('ea-chart-trend');
        if (!el || !trend || !trend.length) return;
        el.innerHTML = '';
        var c = new ApexCharts(el, {
            chart: { type: 'area', height: 280, toolbar: { show: false },
                     background: 'transparent', foreColor: '#555', sparkline: { enabled: false } },
            theme: { mode: 'light' },
            series: [{ name: 'Submissions', data: trend.map(function(t) { return t.count; }) }],
            xaxis: {
                categories: trend.map(function(t) { return t.month; }),
                labels: { rotate: -45, rotateAlways: false, trim: true, maxHeight: 80, style: { fontSize: '11px' } },
                tickAmount: Math.min(trend.length, 12)
            },
            colors: ['#006798'],
            fill: { type: 'gradient', gradient: { shadeIntensity: 1, opacityFrom: 0.45, opacityTo: 0.05 } },
            stroke: { curve: 'smooth', width: 2.5 },
            grid: { borderColor: '#e0e0e0' },
            dataLabels: { enabled: false },
            yaxis: { title: { text: 'Count' } },
            tooltip: { theme: 'light' }
        });
        c.render(); _chartInstances.push(c);
    }

    /* --- Repeat Authors (leaderboard) --- */
    function rRepeat(ra) {
        console.log(TAG, 'rRepeat() data:', ra ? ra.length + ' authors' : 'null/empty');
        var el = document.getElementById('ea-chart-repeat');
        if (!el) return;
        el.innerHTML = '';
        if (!ra || !ra.length) {
            el.innerHTML = '<div style="text-align:center;color:#999;padding:40px;font-size:.82rem">No repeat authors yet.</div>';
            return;
        }
        var top = ra.slice(0, 12);
        var maxCount = top[0].count;

        var board = document.createElement('div');
        board.className = 'ea-leaders';

        var barColors = ['#006798', '#94a3b8', '#0088c6', '#999', '#bbb',
                         '#bbb', '#bbb', '#bbb', '#bbb', '#bbb', '#bbb', '#bbb'];
        var rankClasses = ['ea-gold', 'ea-silver', 'ea-bronze'];

        top.forEach(function(a, i) {
            var pct = Math.round((a.count / maxCount) * 100);
            var rankCls = i < 3 ? rankClasses[i] : 'ea-other';
            var barColor = barColors[i] || '#475569';

            var row = document.createElement('div');
            row.className = 'ea-leader-row';
            row.style.cssText = 'animation:eaSlideIn .4s ease ' + (i * 0.06) + 's both;';
            row.innerHTML = '<div class="ea-leader-rank ' + rankCls + '">' + (i + 1) + '</div>'
                + '<div class="ea-leader-info"><div class="ea-leader-name">' + esc(a.name) + '</div>'
                + (a.email ? '<div class="ea-leader-email">' + esc(a.email) + '</div>' : '') + '</div>'
                + '<div class="ea-leader-bar-wrap"><div class="ea-leader-bar" style="width:' + pct + '%;background:' + barColor + '"></div></div>'
                + '<div class="ea-leader-count">' + a.count + '</div>';
            board.appendChild(row);
        });

        if (!document.getElementById('ea-kf-slidein')) {
            var style = document.createElement('style');
            style.id = 'ea-kf-slidein';
            style.textContent = '@keyframes eaSlideIn{from{opacity:0;transform:translateX(-16px)}to{opacity:1;transform:translateX(0)}}';
            document.head.appendChild(style);
        }

        el.appendChild(board);
    }

    /* --- Country centres --- */
    function cCentres() {
        return {US:[39,-98],GB:[54,-2],CN:[35,105],JP:[36,138],DE:[51,10],FR:[47,2],IN:[22,78],BR:[-10,-55],CA:[56,-106],AU:[-25,134],IT:[42,12],ES:[40,-4],KR:[36,128],NL:[52,5],SE:[62,15],CH:[47,8],RU:[61,100],MX:[23,-102],TR:[39,35],SA:[24,45],AE:[24,54],EG:[27,30],ZA:[-30,25],NG:[10,8],KE:[-1,38],PK:[30,70],BD:[24,90],ID:[-5,120],MY:[4,109],TH:[15,100],VN:[16,108],PH:[13,122],SG:[1.3,103.8],TW:[23.5,121],IR:[32,53],IQ:[33,44],JO:[31,36],LB:[33.9,35.5],PL:[52,20],CZ:[49.8,15.5],AT:[47.3,13.3],BE:[50.8,4.4],DK:[56,10],FI:[64,26],NO:[62,10],PT:[39.5,-8],GR:[39,22],IE:[53.4,-8],IL:[31.5,34.8],CL:[-35,-71],AR:[-38,-64],CO:[4,-72],PE:[-10,-76],HK:[22.3,114.2],NZ:[-42,174],UA:[49,32],RO:[46,25],HU:[47,20],OM:[21,57],QA:[25.3,51.2],KW:[29.3,47.6],BH:[26,50.5],MA:[32,-5],TN:[34,9],DZ:[28,2],LY:[27,17],SD:[16,32],ET:[9,38],GH:[8,-1.5],TZ:[-6,35],UG:[1,32],LK:[7.9,80.8],NP:[28,84],MM:[22,98],AM:[40,45],AZ:[40.5,50],GE:[42,43.5],BY:[53.9,27.6],BA:[44,18],HR:[45.2,15.5],CY:[35,33],EE:[59,26],LV:[57,25],LT:[55.9,23.9],LU:[49.8,6.1],MT:[35.9,14.4],RS:[44.8,20.5],SK:[48.7,19.7],SI:[46.1,14.5],AL:[41,20],MK:[41.5,21.5],ME:[42.5,19.3],MD:[47,29],MN:[47.9,106.9],KZ:[48.2,66.9],UZ:[41.3,64.6],KG:[41.2,74.8],TJ:[38.6,68.8],TM:[38.9,59.6]};
    }

    /* ================================================================
       CHUNKED SYNC
       ================================================================ */
    function startSync(full) {
        console.log(TAG, 'startSync(' + (full ? 'FULL' : 'incremental') + ')');
        if (_syncTimer) { console.log(TAG, 'Sync already running, ignoring'); return; }
        var syncBtn = document.getElementById('ea-sync'), fullBtn = document.getElementById('ea-full-sync');
        if (syncBtn) syncBtn.disabled = true;
        if (fullBtn) fullBtn.disabled = true;
        var prog = document.getElementById('ea-progress'), bar = document.getElementById('ea-bar'), lbl = document.getElementById('ea-bar-label');
        if (prog) prog.style.display = 'block';
        if (bar) bar.style.width = '5%';
        if (lbl) lbl.textContent = 'Starting sync\u2026';

        var startUrl = cfg.syncStartUrl || cfg.syncUrl;
        console.log(TAG, 'Sync start URL:', startUrl);
        fetchJSON(startUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: 'full=' + (full ? '1' : '0')
        }, 'syncStart')
        .then(function(res) {
            console.log(TAG, 'syncStart response:', JSON.stringify(res));
            if (!res.sync_id) { if (lbl) lbl.textContent = 'Sync failed: no sync_id'; enableBtns(); return; }
            var syncId = res.sync_id, total = res.total || 0, offset = res.offset || 0;
            console.log(TAG, 'Sync started: id=' + syncId + ' total=' + total);
            if (total === 0) { if (bar) bar.style.width = '100%'; if (lbl) lbl.textContent = 'No submissions to sync.'; enableBtns(); return; }
            if (lbl) lbl.textContent = 'Processing ' + offset + ' / ' + total + '\u2026';
            if (bar) bar.style.width = Math.max(5, Math.round(offset / total * 100)) + '%';
            pollChunk(syncId, total);
        }).catch(function(err) {
            console.error(TAG, 'syncStart error:', err);
            if (lbl) lbl.textContent = 'Sync error: ' + err.message;
            enableBtns();
        });

        function enableBtns() {
            console.log(TAG, 'enableBtns() called');
            if (syncBtn) syncBtn.disabled = false;
            if (fullBtn) fullBtn.disabled = false;
            _syncTimer = null;
            setTimeout(function() { if (prog) prog.style.display = 'none'; }, 5000);
        }

        function pollChunk(syncId, total) {
            var chunkUrl = cfg.syncChunkUrl || cfg.syncUrl;
            _syncTimer = setTimeout(function() {
                console.log(TAG, 'pollChunk sync_id=' + syncId);
                fetchJSON(chunkUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: 'sync_id=' + syncId
                }, 'syncChunk')
                .then(function(res) {
                    var done = res.done || false, offset = res.offset || 0, enriched = res.enriched || 0, pending = res.pending || 0;
                    var pct = total > 0 ? Math.round(offset / total * 100) : 100;
                    console.log(TAG, 'syncChunk: offset=' + offset + '/' + total + ' (' + pct + '%) done=' + done);
                    if (bar) bar.style.width = pct + '%';
                    if (lbl) lbl.textContent = 'Processing ' + offset + ' / ' + total + ' (' + pct + '%)';
                    if (done) {
                        console.log(TAG, 'Sync COMPLETE: ' + total + ' submissions, ' + enriched + ' enriched, ' + pending + ' pending');
                        if (bar) bar.style.width = '100%';
                        if (lbl) lbl.textContent = 'Sync complete: ' + total + ' submissions, ' + enriched + ' enriched' + (pending > 0 ? ', ' + pending + ' pending' : '');
                        _syncTimer = null;
                        _chartsRendered = false;
                        console.log(TAG, '_chartsRendered reset to false, reloading data...');
                        enableBtns();
                        loadData();
                    } else {
                        pollChunk(syncId, total);
                    }
                }).catch(function(err) {
                    console.error(TAG, 'Chunk error:', err);
                    if (lbl) lbl.textContent = 'Chunk error: ' + err.message + ' (retrying\u2026)';
                    pollChunk(syncId, total);
                });
            }, 1500);
        }
    }

})();
