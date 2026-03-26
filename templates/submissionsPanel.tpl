{**
 * templates/submissionsPanel.tpl
 *
 * v1.7.2 — Journal-Wide Editorial Analytics panel injected on the Submissions page.
 *
 * Injected via addHeader() into <head>. Contains ONLY <style> + <script>.
 * The <script> creates the panel <div> dynamically and inserts it into the page body.
 *}

{* ── Early diagnostic: proves addHeader() injection worked ── *}
<script>console.log('[EA-SP] HEAD INJECTION OK — script executing in <head>');console.log('[EA-SP] document.readyState=', document.readyState);</script>

{* ── Pass Smarty URLs to JS via a config object ── *}
<script>window.__eaSpCfg={
  dashboardDataUrl:"{$eaDashboardDataUrl|escape:'javascript'}",
  syncUrl:"{$eaSyncUrl|escape:'javascript'}",
  syncStartUrl:"{$eaSyncStartUrl|escape:'javascript'}",
  syncChunkUrl:"{$eaSyncChunkUrl|escape:'javascript'}",
  exportUrl:"{$eaExportUrl|escape:'javascript'}",
  exportPdfUrl:"{$eaExportPdfUrl|escape:'javascript'}"
};</script>
<script>console.log('[EA-SP] Config loaded:', JSON.stringify(window.__eaSpCfg));</script>

{* ── Scoped CSS ── *}
<style>
#ea-submissions-panel {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 20px 24px;
    margin: 0 0 24px;
    box-shadow: 0 1px 3px rgba(0,0,0,.06);
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
}
#ea-submissions-panel .ea-sp-header {
    display: flex; justify-content: space-between; align-items: center;
    flex-wrap: wrap; gap: 10px; margin-bottom: 16px;
}
#ea-submissions-panel .ea-sp-title {
    font-size: 1.1rem; font-weight: 700; color: #1B2A4A; margin: 0;
    display: flex; align-items: center; gap: 8px;
}
#ea-submissions-panel .ea-sp-title svg { width: 22px; height: 22px; }
#ea-submissions-panel .ea-sp-actions { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
#ea-submissions-panel .ea-sp-btn {
    font-size: .78rem; padding: 5px 14px; border-radius: 6px; cursor: pointer;
    border: 1px solid #1B2A4A; background: #fff; color: #1B2A4A; font-weight: 500;
    transition: background .2s, color .2s; text-decoration: none; display: inline-block;
}
#ea-submissions-panel .ea-sp-btn:hover { background: #f1f5f9; }
#ea-submissions-panel .ea-sp-btn.ea-sp-primary {
    background: #B8860B; border-color: #B8860B; color: #fff;
}
#ea-submissions-panel .ea-sp-btn.ea-sp-primary:hover { background: #9a7209; }
#ea-submissions-panel .ea-sp-btn:disabled { opacity: .5; cursor: not-allowed; }
#ea-submissions-panel .ea-sp-kpi-row {
    display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 16px;
}
#ea-submissions-panel .ea-sp-kpi {
    flex: 1 1 120px; text-align: center; padding: 10px 8px;
    background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;
}
#ea-submissions-panel .ea-sp-kpi-val {
    font-size: 1.3rem; font-weight: 700; color: #1B2A4A;
}
#ea-submissions-panel .ea-sp-kpi-lbl {
    font-size: .72rem; color: #6B7280; margin-top: 2px;
}
#ea-submissions-panel .ea-sp-progress {
    display: none; margin-bottom: 12px;
}
#ea-submissions-panel .ea-sp-bar-wrap {
    height: 6px; border-radius: 3px; background: #e2e8f0; overflow: hidden;
}
#ea-submissions-panel .ea-sp-bar {
    height: 100%; background: linear-gradient(90deg, #B8860B, #d4a017);
    border-radius: 3px; width: 0; transition: width .4s;
}
#ea-submissions-panel .ea-sp-bar-label {
    font-size: .78rem; color: #6B7280; margin-top: 4px; display: block;
}
#ea-submissions-panel .ea-sp-chart-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
    gap: 14px; margin-top: 14px;
}
#ea-submissions-panel .ea-sp-chart-card {
    background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px;
    padding: 14px;
}
#ea-submissions-panel .ea-sp-chart-title {
    font-size: .82rem; font-weight: 600; color: #1B2A4A; margin: 0 0 8px;
}
#ea-submissions-panel .ea-sp-chart-area { min-height: 260px; }
#ea-submissions-panel .ea-sp-chart-area.ea-sp-map { min-height: 300px; }
#ea-submissions-panel .ea-sp-no-data {
    display: none; text-align: center; padding: 2rem; color: #6B7280; font-size: .85rem;
}
#ea-submissions-panel .ea-sp-toggle {
    display: flex; align-items: center; gap: 8px; background: none;
    border: 1px solid #e2e8f0; color: #6B7280; padding: 6px 14px;
    border-radius: 6px; cursor: pointer; font-size: .78rem; font-weight: 500;
    margin-top: 8px; transition: background .2s;
}
#ea-submissions-panel .ea-sp-toggle:hover { background: #f1f5f9; }
#ea-submissions-panel .ea-sp-collapse { display: none; margin-top: 14px; }
#ea-submissions-panel .ea-sp-last-sync { font-size: .78rem; color: #6B7280; }
</style>

{* ── Main script: creates panel in the DOM after page loads ── *}
<script>
{literal}
document.addEventListener('DOMContentLoaded', function() {
    'use strict';
    var TAG = '[EA-SP]';
    var cfg = window.__eaSpCfg || {};
    var _chartsLoaded = false, _chartsLoading = false;
    var _chartInstances = [];
    var _syncTimer = null;

    console.log(TAG, 'boot(): looking for insertion point…');
    console.log(TAG, 'Selectors check:', {
        pkp_page_content: !!document.querySelector('.pkp_page_content'),
        app__body: !!document.querySelector('.app__body'),
        pkp_content_main: !!document.querySelector('#pkp_content_main'),
        app__main: !!document.querySelector('.app__main'),
        app: !!document.querySelector('#app'),
        body: !!document.body
    });

    /* ---- Create and insert the panel container ---- */
    var panel = document.createElement('div');
    panel.id = 'ea-submissions-panel';

    // Try multiple selectors used by OJS 3.4
    var target = document.querySelector('.pkp_page_content')
              || document.querySelector('.app__body')
              || document.querySelector('#pkp_content_main')
              || document.querySelector('.app__main')
              || document.querySelector('#app')
              || document.body;

    if (target.firstChild) {
        target.insertBefore(panel, target.firstChild);
    } else {
        target.appendChild(panel);
    }
    console.log(TAG, 'Inserted panel into', target.tagName + (target.className ? '.' + target.className.split(' ')[0] : ''));

    /* ---- Build inner HTML ---- */
    var html = '';
    html += '<div class="ea-sp-header">';
    html += '  <h3 class="ea-sp-title">';
    html += '    <svg viewBox="0 0 24 24" fill="none" stroke="#1B2A4A" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 16l4-8 4 4 5-9"/></svg>';
    html += '    Editorial Analytics';
    html += '  </h3>';
    html += '  <div class="ea-sp-actions">';
    html += '    <span id="ea-sp-last-sync" class="ea-sp-last-sync"></span>';
    html += '    <button type="button" id="ea-sp-sync" class="ea-sp-btn ea-sp-primary">Sync</button>';
    html += '    <button type="button" id="ea-sp-full-sync" class="ea-sp-btn">Full Sync</button>';
    html += '    <a href="' + esc(cfg.exportUrl || '') + '" class="ea-sp-btn" target="_blank">CSV</a>';
    html += '    <a href="' + esc(cfg.exportPdfUrl || '') + '" class="ea-sp-btn" target="_blank">PDF</a>';
    html += '  </div>';
    html += '</div>';

    /* Progress bar */
    html += '<div id="ea-sp-progress" class="ea-sp-progress">';
    html += '  <div class="ea-sp-bar-wrap"><div id="ea-sp-bar" class="ea-sp-bar"></div></div>';
    html += '  <span id="ea-sp-bar-label" class="ea-sp-bar-label">Syncing\u2026</span>';
    html += '</div>';

    /* KPIs */
    html += '<div class="ea-sp-kpi-row">';
    html += kpi('ea-sp-kpi-subs', '\u2014', 'Submissions');
    html += kpi('ea-sp-kpi-authors', '\u2014', 'Authors');
    html += kpi('ea-sp-kpi-countries', '\u2014', 'Countries');
    html += kpi('ea-sp-kpi-inst', '\u2014', 'Institutions');
    html += kpi('ea-sp-kpi-h', '\u2014', 'Avg h-index');
    html += '</div>';

    /* Toggle charts */
    html += '<button type="button" id="ea-sp-toggle-charts" class="ea-sp-toggle">';
    html += '  <span id="ea-sp-toggle-arrow">\u25B6</span> Show Charts';
    html += '</button>';

    /* Collapsible chart section */
    html += '<div id="ea-sp-charts-section" class="ea-sp-collapse">';
    html += '  <div class="ea-sp-chart-grid">';
    html += chartCard('Author Credibility (h-index)', 'ea-sp-chart-cred');
    html += chartCard('Geographic Distribution', 'ea-sp-chart-map', true);
    html += chartCard('Keyword Frequency', 'ea-sp-chart-kw');
    html += chartCard('Institutional Mix', 'ea-sp-chart-inst');
    html += chartCard('Submission Trend', 'ea-sp-chart-trend');
    html += chartCard('Repeat Authors', 'ea-sp-chart-repeat');
    html += '  </div>';
    html += '</div>';

    html += '<div id="ea-sp-no-data" class="ea-sp-no-data">No data yet \u2014 click "Sync" to import submissions.</div>';

    panel.innerHTML = html;

    /* ---- Bind sync buttons ---- */
    var syncBtn = document.getElementById('ea-sp-sync');
    if (syncBtn) syncBtn.addEventListener('click', function(e) { e.preventDefault(); startSync(false); });
    var fullBtn = document.getElementById('ea-sp-full-sync');
    if (fullBtn) fullBtn.addEventListener('click', function(e) { e.preventDefault(); startSync(true); });

    /* ---- Auto-load data ---- */
    loadData();
    console.log(TAG, 'Panel initialized, cfg keys:', Object.keys(cfg).join(', '));

    /* ---- Helpers ---- */
    function esc(s) { var d = document.createElement('div'); d.appendChild(document.createTextNode(s || '')); return d.innerHTML; }
    function fmt(n) { return n != null ? Number(n).toLocaleString() : '\u2014'; }
    function kpi(id, val, lbl) {
        return '<div class="ea-sp-kpi"><div class="ea-sp-kpi-val" id="' + id + '">' + val + '</div><div class="ea-sp-kpi-lbl">' + lbl + '</div></div>';
    }
    function chartCard(title, id, isMap) {
        var cls = isMap ? 'ea-sp-chart-area ea-sp-map' : 'ea-sp-chart-area';
        return '<div class="ea-sp-chart-card"><div class="ea-sp-chart-title">' + esc(title) + '</div><div id="' + id + '" class="' + cls + '"></div></div>';
    }
    function setText(id, val) { var el = document.getElementById(id); if (el) el.textContent = val; }

    /* ---- Fetch helper ---- */
    function fetchJSON(url, opts, label) {
        console.log(TAG, 'FETCH', label, url);
        return fetch(url, Object.assign({ credentials: 'same-origin' }, opts || {}))
            .then(function(r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.text();
            })
            .then(function(txt) {
                try { return JSON.parse(txt); }
                catch(e) {
                    console.error(TAG, 'JSON parse error for', label, txt.substring(0, 200));
                    throw new Error('Invalid JSON from ' + label);
                }
            });
    }

    /* ---- Load data ---- */
    function loadData() {
        if (!cfg.dashboardDataUrl) { console.warn(TAG, 'No dashboardDataUrl — skipping load'); return; }
        console.log(TAG, 'Loading journal-wide data…');
        fetchJSON(cfg.dashboardDataUrl, {}, 'dashboardData')
            .then(function(d) {
                renderKPIs(d);
                bindChartToggle(d);
                console.log(TAG, 'Dashboard data loaded OK');
            })
            .catch(function(err) {
                console.error(TAG, 'Load error:', err);
                var nd = document.getElementById('ea-sp-no-data');
                if (nd) { nd.textContent = 'Failed to load: ' + err.message; nd.style.display = ''; }
            });
    }

    function renderKPIs(d) {
        if (!d || !d.summary) return;
        setText('ea-sp-kpi-subs', fmt(d.summary.total_submissions));
        setText('ea-sp-kpi-authors', fmt(d.summary.total_authors));
        setText('ea-sp-kpi-countries', fmt(d.summary.distinct_countries));
        setText('ea-sp-kpi-inst', fmt(d.summary.distinct_institutions));
        setText('ea-sp-kpi-h', d.summary.avg_h_index != null ? parseFloat(d.summary.avg_h_index).toFixed(1) : '\u2014');
        var el = document.getElementById('ea-sp-last-sync');
        if (el && d.last_sync) el.innerHTML = 'Last sync: <strong>' + esc(d.last_sync) + '</strong>';
    }

    /* ---- Charts toggle ---- */
    var _chartsRendered = false;
    var _journalData = null;

    function bindChartToggle(d) {
        _journalData = d;
        var btn = document.getElementById('ea-sp-toggle-charts');
        if (!btn) return;
        btn.addEventListener('click', function(e) {
            e.preventDefault(); e.stopPropagation();
            var sec = document.getElementById('ea-sp-charts-section');
            var arrow = document.getElementById('ea-sp-toggle-arrow');
            if (!sec) return;
            var open = sec.style.display === 'block';
            sec.style.display = open ? 'none' : 'block';
            if (arrow) arrow.textContent = open ? '\u25B6' : '\u25BC';
            if (!open && !_chartsRendered && _journalData) {
                loadChartsIfNeeded(function() { renderCharts(_journalData); _chartsRendered = true; });
            }
        });
    }

    /* ---- Dynamic chart loader ---- */
    function loadChartsIfNeeded(cb) {
        if (_chartsLoaded) { cb(); return; }
        if (_chartsLoading) {
            var iv = setInterval(function() { if (_chartsLoaded) { clearInterval(iv); cb(); } }, 100);
            return;
        }
        _chartsLoading = true;
        var scripts = [
            'https://cdn.jsdelivr.net/npm/apexcharts',
            'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js'
        ];
        if (!document.querySelector('link[href*="leaflet"]')) {
            var lnk = document.createElement('link');
            lnk.rel = 'stylesheet';
            lnk.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
            document.head.appendChild(lnk);
        }
        var loaded = 0;
        scripts.forEach(function(src) {
            if (src.indexOf('apexcharts') !== -1 && window.ApexCharts) { loaded++; check(); return; }
            if (src.indexOf('leaflet') !== -1 && window.L) { loaded++; check(); return; }
            var s = document.createElement('script');
            s.src = src;
            s.onload = function() { loaded++; check(); };
            s.onerror = function() { console.error(TAG, 'Failed to load', src); loaded++; check(); };
            document.head.appendChild(s);
        });
        function check() { if (loaded >= scripts.length) { _chartsLoaded = true; _chartsLoading = false; cb(); } }
    }

    /* ---- Chart renderers ---- */
    function renderCharts(d) {
        _chartInstances.forEach(function(c) { try { c.destroy(); } catch(e){} });
        _chartInstances = [];
        renderCredibility(d.credibility);
        renderMap(d.geography);
        renderKeywords(d.keywords);
        renderInstitutions(d.institutions);
        renderTrend(d.trend);
        renderRepeatAuthors(d.repeat_authors);
        console.log(TAG, 'All charts rendered');
    }

    function renderCredibility(buckets) {
        var el = document.getElementById('ea-sp-chart-cred');
        if (!el || !buckets || !buckets.length) return;
        var c = new ApexCharts(el, {
            chart: { type: 'bar', height: 260, toolbar: { show: false } },
            series: [{ name: 'Authors', data: buckets.map(function(b) { return b.count; }) }],
            xaxis: { categories: buckets.map(function(b) { return b.bucket; }) },
            colors: ['#1B2A4A'],
            plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
            dataLabels: { enabled: false },
            yaxis: { title: { text: 'Authors' } },
            tooltip: { y: { formatter: function(v) { return v + ' authors'; } } }
        });
        c.render(); _chartInstances.push(c);
    }

    function renderKeywords(kws) {
        var el = document.getElementById('ea-sp-chart-kw');
        if (!el) return;
        if (!kws || !kws.length) {
            el.innerHTML = '<div style="text-align:center;color:#6B7280;padding:40px;font-size:.85rem">No keyword data available. Run a sync first.</div>';
            return;
        }
        var top = kws.slice(0, 15);
        var c = new ApexCharts(el, {
            chart: { type: 'bar', height: 300, toolbar: { show: false } },
            series: [{ name: 'Count', data: top.map(function(k) { return k.count; }) }],
            xaxis: { categories: top.map(function(k) { return k.keyword; }), labels: { rotate: -45, style: { fontSize: '10px' }, maxHeight: 100 } },
            colors: ['#B8860B'],
            plotOptions: { bar: { borderRadius: 3, columnWidth: '60%' } },
            dataLabels: { enabled: true, style: { fontSize: '10px' } },
            tooltip: {
                custom: function(opts) {
                    var kw = top[opts.dataPointIndex];
                    if (!kw) return '';
                    var tag = kw.saturated ? ' <span style="color:#991b1b;font-weight:600;">\u26A0 saturated</span>' : '';
                    return '<div style="padding:6px 10px;font-size:13px"><strong>' + kw.keyword + '</strong>: ' + kw.count + ' (' + (kw.percentage || 0) + '%)' + tag + '</div>';
                }
            }
        });
        c.render(); _chartInstances.push(c);
    }

    function renderInstitutions(institutions) {
        var el = document.getElementById('ea-sp-chart-inst');
        if (!el || !institutions || !institutions.length) return;
        var top = institutions.slice(0, 20);
        var c = new ApexCharts(el, {
            chart: { type: 'treemap', height: 260, toolbar: { show: false } },
            series: [{ data: top.map(function(i) { return { x: i.institution || 'Unknown', y: i.count }; }) }],
            colors: ['#1B2A4A', '#2d4a7a', '#3d5a8a', '#4d6a9a', '#B8860B'],
            plotOptions: { treemap: { distributed: true } },
            dataLabels: { style: { fontSize: '12px' } }
        });
        c.render(); _chartInstances.push(c);
    }

    function renderTrend(trend) {
        var el = document.getElementById('ea-sp-chart-trend');
        if (!el || !trend || !trend.length) return;
        var c = new ApexCharts(el, {
            chart: { type: 'area', height: 260, toolbar: { show: false } },
            series: [{ name: 'Submissions', data: trend.map(function(t) { return t.count; }) }],
            xaxis: { categories: trend.map(function(t) { return t.month; }) },
            colors: ['#1B2A4A'],
            fill: { type: 'gradient', gradient: { shadeIntensity: 1, opacityFrom: 0.45, opacityTo: 0.05 } },
            stroke: { curve: 'smooth', width: 2 },
            dataLabels: { enabled: false },
            yaxis: { title: { text: 'Count' } }
        });
        c.render(); _chartInstances.push(c);
    }

    function renderRepeatAuthors(repeatAuthors) {
        var el = document.getElementById('ea-sp-chart-repeat');
        if (!el || !repeatAuthors || !repeatAuthors.length) {
            if (el) el.innerHTML = '<div style="text-align:center;color:#6B7280;padding:40px;font-size:.85rem">No repeat authors detected yet.</div>';
            return;
        }
        var top = repeatAuthors.slice(0, 15);
        var c = new ApexCharts(el, {
            chart: { type: 'bar', height: 260, toolbar: { show: false } },
            series: [{ name: 'Submissions', data: top.map(function(a) { return a.count; }) }],
            xaxis: { categories: top.map(function(a) { return a.name; }), labels: { rotate: -45, style: { fontSize: '10px' }, maxHeight: 100 } },
            colors: ['#1e40af'],
            plotOptions: { bar: { borderRadius: 3, columnWidth: '60%' } },
            dataLabels: { enabled: true, style: { fontSize: '10px' } },
            yaxis: { title: { text: 'Submissions' } },
            tooltip: { y: { formatter: function(v) { return v + ' submissions'; } } }
        });
        c.render(); _chartInstances.push(c);
    }

    function renderMap(geo) {
        var el = document.getElementById('ea-sp-chart-map');
        if (!el || !geo || !geo.countries || !geo.countries.length) return;
        el.innerHTML = '';
        var map = L.map(el, { scrollWheelZoom: false, zoomControl: true }).setView([20, 0], 2);
        L.tileLayer('https://{s}.basemaps.cartocdn.com/light_nolabels/{z}/{x}/{y}{r}.png', {
            attribution: '\u00A9 <a href="https://carto.com/">CARTO</a>', maxZoom: 18
        }).addTo(map);
        var centres = countryCentres();
        geo.countries.forEach(function(c) {
            var pos = centres[c.country_code];
            if (!pos) return;
            var r = Math.max(5, Math.min(25, Math.sqrt(c.count) * 6));
            L.circleMarker(pos, { radius: r, fillColor: '#B8860B', color: '#1B2A4A', weight: 1, fillOpacity: 0.7 })
                .bindPopup('<strong>' + (c.country_name || c.country_code) + '</strong><br>' + c.count + ' authors')
                .addTo(map);
        });
        setTimeout(function() { map.invalidateSize(); }, 400);
    }

    function countryCentres() {
        return {
            US:[39,-98],GB:[54,-2],CN:[35,105],JP:[36,138],DE:[51,10],FR:[47,2],IN:[22,78],
            BR:[-10,-55],CA:[56,-106],AU:[-25,134],IT:[42,12],ES:[40,-4],KR:[36,128],NL:[52,5],
            SE:[62,15],CH:[47,8],RU:[61,100],MX:[23,-102],TR:[39,35],SA:[24,45],AE:[24,54],
            EG:[27,30],ZA:[-30,25],NG:[10,8],KE:[-1,38],PK:[30,70],BD:[24,90],ID:[-5,120],
            MY:[4,109],TH:[15,100],VN:[16,108],PH:[13,122],SG:[1.3,103.8],TW:[23.5,121],
            IR:[32,53],IQ:[33,44],JO:[31,36],LB:[33.9,35.5],PL:[52,20],CZ:[49.8,15.5],
            AT:[47.3,13.3],BE:[50.8,4.4],DK:[56,10],FI:[64,26],NO:[62,10],PT:[39.5,-8],
            GR:[39,22],IE:[53.4,-8],IL:[31.5,34.8],CL:[-35,-71],AR:[-38,-64],CO:[4,-72],
            PE:[-10,-76],HK:[22.3,114.2],NZ:[-42,174],UA:[49,32],RO:[46,25],HU:[47,20],
            OM:[21,57],QA:[25.3,51.2],KW:[29.3,47.6],BH:[26,50.5],MA:[32,-5],TN:[34,9],
            DZ:[28,2],LY:[27,17],SD:[16,32],ET:[9,38],GH:[8,-1.5],TZ:[-6,35],UG:[1,32],
            LK:[7.9,80.8],NP:[28,84],MM:[22,98],AM:[40,45],AZ:[40.5,50],GE:[42,43.5],
            BY:[53.9,27.6],BA:[44,18],HR:[45.2,15.5],CY:[35,33],EE:[59,26],LV:[57,25],
            LT:[55.9,23.9],LU:[49.8,6.1],MT:[35.9,14.4],RS:[44.8,20.5],SK:[48.7,19.7],
            SI:[46.1,14.5],AL:[41,20],MK:[41.5,21.5],ME:[42.5,19.3],MD:[47,29],MN:[47.9,106.9],
            KZ:[48.2,66.9],UZ:[41.3,64.6],KG:[41.2,74.8],TJ:[38.6,68.8],TM:[38.9,59.6]
        };
    }

    /* ====== CHUNKED SYNC ====== */
    function startSync(full) {
        if (_syncTimer) { console.log(TAG, 'Sync already running'); return; }
        var syncBtn = document.getElementById('ea-sp-sync');
        var fullBtn = document.getElementById('ea-sp-full-sync');
        if (syncBtn) syncBtn.disabled = true;
        if (fullBtn) fullBtn.disabled = true;

        var prog = document.getElementById('ea-sp-progress');
        var bar  = document.getElementById('ea-sp-bar');
        var lbl  = document.getElementById('ea-sp-bar-label');
        if (prog) prog.style.display = 'block';
        if (bar) bar.style.width = '5%';
        if (lbl) lbl.textContent = 'Starting sync\u2026';

        var startUrl = cfg.syncStartUrl || cfg.syncUrl;
        fetchJSON(startUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: 'full=' + (full ? '1' : '0')
        }, 'syncStart')
        .then(function(res) {
            if (!res.sync_id) { if (lbl) lbl.textContent = 'Sync failed: no sync_id'; enableBtns(); return; }
            var syncId = res.sync_id, total = res.total || 0, offset = res.offset || 0;
            console.log(TAG, 'Sync started: id=' + syncId + ' total=' + total);
            if (total === 0) { if (bar) bar.style.width = '100%'; if (lbl) lbl.textContent = 'No submissions to sync.'; enableBtns(); return; }
            if (lbl) lbl.textContent = 'Processing ' + offset + ' / ' + total + '\u2026';
            if (bar) bar.style.width = Math.max(5, Math.round(offset / total * 100)) + '%';
            pollChunk(syncId, total);
        })
        .catch(function(err) {
            console.error(TAG, 'syncStart error:', err);
            if (lbl) lbl.textContent = 'Sync error: ' + err.message;
            enableBtns();
        });

        function enableBtns() {
            if (syncBtn) syncBtn.disabled = false;
            if (fullBtn) fullBtn.disabled = false;
            setTimeout(function() { if (prog) prog.style.display = 'none'; }, 5000);
        }

        function pollChunk(syncId, total) {
            var chunkUrl = cfg.syncChunkUrl || cfg.syncUrl;
            _syncTimer = setTimeout(function() {
                fetchJSON(chunkUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
                    body: 'sync_id=' + syncId
                }, 'syncChunk')
                .then(function(res) {
                    var done = res.done || false, offset = res.offset || 0;
                    var enriched = res.enriched || 0, pending = res.pending || 0;
                    var pct = total > 0 ? Math.round(offset / total * 100) : 100;
                    if (bar) bar.style.width = pct + '%';
                    if (lbl) lbl.textContent = 'Processing ' + offset + ' / ' + total + ' (' + pct + '%)';
                    if (done) {
                        if (bar) bar.style.width = '100%';
                        if (lbl) lbl.textContent = 'Sync complete: ' + total + ' submissions, ' + enriched + ' enriched' + (pending > 0 ? ', ' + pending + ' pending' : '');
                        _syncTimer = null;
                        enableBtns();
                        loadData(); /* reload data */
                    } else {
                        pollChunk(syncId, total);
                    }
                })
                .catch(function(err) {
                    console.error(TAG, 'Chunk error:', err);
                    if (lbl) lbl.textContent = 'Chunk error: ' + err.message + ' (retrying\u2026)';
                    pollChunk(syncId, total);
                });
            }, 1500);
        }
    }
});
{/literal}
</script>
