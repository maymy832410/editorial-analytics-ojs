/**
 * Editorial Analytics — Dashboard JS  (v1.2.0)
 *
 * Reads window.eaConfig (set by dashboard.tpl) for endpoint URLs.
 * Renders KPIs, ApexCharts, Leaflet map, sync buttons.
 *
 * v1.2.0: robust fetchJSON with response validation, visible error
 *         banners, full console logging for every network call.
 */
(function () {
	'use strict';

	var TAG = '[EA]';
	var cfg = window.eaConfig || {};

	/* ── helpers ── */
	function $(sel, ctx) { return (ctx || document).querySelector(sel); }
	function $$(sel, ctx) { return Array.from((ctx || document).querySelectorAll(sel)); }

	function fmt(n) {
		if (n == null) return '—';
		if (typeof n === 'number') return n.toLocaleString();
		return n;
	}

	/* ── Error banner ── */
	function showError(msg) {
		console.error(TAG, msg);
		var wrap = $('#ea-dashboard');
		if (!wrap) return;
		var existing = wrap.querySelector('.ea-error-banner');
		if (existing) existing.remove();
		var div = document.createElement('div');
		div.className = 'ea-error-banner';
		div.style.cssText = 'background:#991b1b;color:#fff;padding:12px 16px;border-radius:6px;margin:12px 0;font-size:13px;white-space:pre-wrap;max-height:300px;overflow:auto';
		div.textContent = msg;
		wrap.insertBefore(div, wrap.firstChild.nextSibling || wrap.firstChild);
	}

	/* ── Robust fetch with full logging ── */
	function fetchJSON(url, opts, label) {
		var endpoint = label || url;
		console.log(TAG, 'FETCH', endpoint, url);

		return fetch(url, Object.assign({ headers: { 'X-Requested-With': 'XMLHttpRequest' } }, opts))
			.then(function (r) {
				console.log(TAG, 'RESPONSE', endpoint, 'status=' + r.status, 'type=' + r.headers.get('content-type'));

				if (!r.ok) {
					return r.text().then(function (body) {
						// Try to parse as JSON for structured error
						try {
							var errJson = JSON.parse(body);
							console.error(TAG, 'SERVER ERROR', endpoint, errJson);
							var detail = errJson.message || errJson.detail || errJson.error || 'Unknown';
							if (errJson.exception) detail += ' [' + errJson.exception + ']';
							if (errJson.file) detail += ' at ' + errJson.file;
							if (errJson.trace) {
								console.error(TAG, 'TRACE', endpoint, errJson.trace);
							}
							showError('Server error on ' + endpoint + ' (HTTP ' + r.status + '): ' + detail);
							throw new Error(detail);
						} catch (parseErr) {
							// Non-JSON error (HTML error page?)
							console.error(TAG, 'NON-JSON ERROR RESPONSE', endpoint, body.substring(0, 500));
							showError('Server returned HTTP ' + r.status + ' (non-JSON) on ' + endpoint + ':\n' + body.substring(0, 300));
							throw new Error('HTTP ' + r.status + ': ' + body.substring(0, 100));
						}
					});
				}

				return r.text().then(function (body) {
					try {
						var data = JSON.parse(body);
						console.log(TAG, 'OK', endpoint, data);
						// Show debug hints from server if any
						if (data._debug) {
							console.warn(TAG, 'SERVER DEBUG', endpoint, data._debug);
							showError('Debug: ' + data._debug);
						}
						return data;
					} catch (parseErr) {
						console.error(TAG, 'JSON PARSE FAIL', endpoint, 'body=', body.substring(0, 500));
						showError('Could not parse JSON from ' + endpoint + ':\n' + body.substring(0, 300));
						throw new Error('JSON parse failed: ' + parseErr.message);
					}
				});
			})
			.catch(function (err) {
				console.error(TAG, 'FETCH FAIL', endpoint, err);
				throw err;
			});
	}

	/* ── KPI rendering ── */
	function renderKPIs(d) {
		if (!d || !d.summary) {
			console.warn(TAG, 'No summary data for KPIs');
			return;
		}
		setText('#ea-kpi-submissions', fmt(d.summary.total_submissions));
		setText('#ea-kpi-authors', fmt(d.summary.total_authors));
		setText('#ea-kpi-countries', fmt(d.summary.distinct_countries));
		setText('#ea-kpi-institutions', fmt(d.summary.distinct_institutions));
		setText('#ea-kpi-hindex', d.summary.avg_h_index != null ? parseFloat(d.summary.avg_h_index).toFixed(1) : '—');

		if (d.summary.pending_disambiguation > 0) {
			var sub = $('#ea-kpi-pending');
			if (sub) {
				sub.textContent = d.summary.pending_disambiguation + ' pending';
				sub.style.display = '';
			}
		}
		console.log(TAG, 'KPIs rendered');
	}

	function setText(sel, val) {
		var el = $(sel);
		if (el) el.textContent = val;
	}

	/* ── Credibility Histogram ── */
	function renderCredibility(buckets) {
		var area = $('#ea-chart-credibility');
		if (!area || !buckets || !buckets.length) return;

		new ApexCharts(area, {
			chart: { type: 'bar', height: 260, toolbar: { show: false } },
			series: [{ name: 'Authors', data: buckets.map(function (b) { return b.count; }) }],
			xaxis: { categories: buckets.map(function (b) { return b.bucket; }) },
			colors: ['#1B2A4A'],
			plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
			dataLabels: { enabled: false },
			yaxis: { title: { text: 'Authors' } },
			tooltip: { y: { formatter: function (v) { return v + ' authors'; } } }
		}).render();
		console.log(TAG, 'Credibility chart rendered', buckets.length, 'buckets');
	}

	/* ── Keywords bar chart ── */
	function renderKeywords(keywords) {
		var area = $('#ea-chart-keywords');
		if (!area || !keywords || !keywords.length) return;

		var top = keywords.slice(0, 15);
		new ApexCharts(area, {
			chart: { type: 'bar', height: 260, toolbar: { show: false } },
			series: [{ name: 'Count', data: top.map(function (k) { return k.count; }) }],
			xaxis: {
				categories: top.map(function (k) { return k.keyword; }),
				labels: { rotate: -45, style: { fontSize: '11px' } }
			},
			colors: ['#B8860B'],
			plotOptions: { bar: { borderRadius: 3, columnWidth: '60%' } },
			dataLabels: { enabled: false },
			tooltip: {
				y: { formatter: function (v) { return v + ' submissions'; } },
				custom: function (opts) {
					var kw = top[opts.dataPointIndex];
					var tag = kw.saturated ? ' <span style="color:#991b1b;font-weight:600;">⚠ saturated</span>' : '';
					return '<div style="padding:6px 10px;font-size:13px"><strong>' + kw.keyword + '</strong>: ' + kw.count + tag + '</div>';
				}
			}
		}).render();
		console.log(TAG, 'Keywords chart rendered', top.length, 'items');
	}

	/* ── Institutions treemap ── */
	function renderInstitutions(institutions) {
		var area = $('#ea-chart-institutions');
		if (!area || !institutions || !institutions.length) return;

		var top = institutions.slice(0, 20);
		new ApexCharts(area, {
			chart: { type: 'treemap', height: 260, toolbar: { show: false } },
			series: [{ data: top.map(function (i) { return { x: i.institution || 'Unknown', y: i.count }; }) }],
			colors: ['#1B2A4A', '#2d4a7a', '#3d5a8a', '#4d6a9a', '#B8860B'],
			plotOptions: { treemap: { distributed: true } },
			dataLabels: { style: { fontSize: '12px' } }
		}).render();
		console.log(TAG, 'Institutions chart rendered', top.length, 'items');
	}

	/* ── Submission trend ── */
	function renderTrend(trend) {
		var area = $('#ea-chart-trend');
		if (!area || !trend || !trend.length) return;

		new ApexCharts(area, {
			chart: { type: 'area', height: 260, toolbar: { show: false } },
			series: [{ name: 'Submissions', data: trend.map(function (t) { return t.count; }) }],
			xaxis: { categories: trend.map(function (t) { return t.month; }) },
			colors: ['#1B2A4A'],
			fill: { type: 'gradient', gradient: { shadeIntensity: 1, opacityFrom: 0.45, opacityTo: 0.05 } },
			stroke: { curve: 'smooth', width: 2 },
			dataLabels: { enabled: false },
			yaxis: { title: { text: 'Count' } }
		}).render();
		console.log(TAG, 'Trend chart rendered', trend.length, 'months');
	}

	/* ── Leaflet world map ── */
	function renderMap(geo) {
		var area = $('#ea-chart-map');
		if (!area || !geo || !geo.countries || !geo.countries.length) return;

		var map = L.map(area, { scrollWheelZoom: false, zoomControl: true }).setView([20, 0], 2);
		L.tileLayer('https://{s}.basemaps.cartocdn.com/light_nolabels/{z}/{x}/{y}{r}.png', {
			attribution: '&copy; <a href="https://carto.com/">CARTO</a>',
			maxZoom: 18
		}).addTo(map);

		var centres = getCountryCentres();

		geo.countries.forEach(function (c) {
			var pos = centres[c.country_code];
			if (!pos) return;
			var radius = Math.max(5, Math.min(25, Math.sqrt(c.count) * 6));
			L.circleMarker(pos, {
				radius: radius, fillColor: '#B8860B', color: '#1B2A4A',
				weight: 1, fillOpacity: 0.7
			}).bindPopup('<strong>' + (c.country_name || c.country_code) + '</strong><br>' + c.count + ' authors')
				.addTo(map);
		});

		if (geo.diversity_index != null) {
			var badge = $('#ea-diversity-badge');
			if (badge) {
				badge.textContent = 'Shannon diversity: ' + parseFloat(geo.diversity_index).toFixed(2);
				badge.style.display = '';
			}
		}
		setTimeout(function () { map.invalidateSize(); }, 300);
		console.log(TAG, 'Map rendered', geo.countries.length, 'countries');
	}

	function getCountryCentres() {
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
			LK:[7.9,80.8],NP:[28,84],MM:[22,98]
		};
	}

	/* ── Last sync badge ── */
	function renderLastSync(d) {
		var el = $('#ea-last-sync');
		if (!el) return;
		if (d.last_sync) {
			el.innerHTML = 'Last sync: <strong>' + d.last_sync + '</strong>';
			el.style.display = '';
		}
	}

	/* ==========================================================
	   Sync handling
	   ========================================================== */
	function startSync(full) {
		var btn = full ? $('#ea-btn-full-sync') : $('#ea-btn-sync');
		if (btn) btn.disabled = true;

		var progress = $('.ea-sync-progress');
		var fill = $('.ea-sync-bar-fill');
		var label = $('.ea-sync-label');

		if (progress) progress.classList.add('active');
		if (fill) fill.style.width = '10%';
		if (label) label.textContent = 'Starting sync…';

		var url = cfg.syncUrl;
		if (full) {
			url += (url.indexOf('?') !== -1 ? '&' : '?') + 'full=1';
		}

		fetchJSON(url, { method: 'POST' }, 'sync')
			.then(function (res) {
				if (fill) fill.style.width = '100%';
				if (label) {
					if (res.success) {
						label.textContent = 'Synced ' + (res.synced || 0) + ' submissions, enriched ' + (res.enriched || 0) + ' authors' +
							(res.pending ? ', ' + res.pending + ' pending' : '') +
							' (' + (res.duration || '?') + 's)';
					} else {
						label.textContent = 'Sync failed: ' + (res.message || res.error || 'unknown error');
					}
				}
				loadDashboard();
			})
			.catch(function (err) {
				if (fill) fill.style.width = '100%';
				if (label) label.textContent = 'Sync error: ' + err.message;
			})
			.finally(function () {
				if (btn) btn.disabled = false;
				setTimeout(function () {
					if (progress) progress.classList.remove('active');
				}, 5000);
			});
	}

	/* ==========================================================
	   Load dashboard data
	   ========================================================== */
	function loadDashboard() {
		if (!cfg.dashboardDataUrl) {
			console.error(TAG, 'No dashboardDataUrl in eaConfig!', cfg);
			showError('Configuration error: dashboardDataUrl not set. Check dashboard.tpl eaConfig.');
			return;
		}

		console.log(TAG, 'loadDashboard starting…');

		fetchJSON(cfg.dashboardDataUrl, null, 'dashboardData')
			.then(function (d) {
				renderKPIs(d);
				renderCredibility(d.credibility);
				renderLastSync(d);
				renderMap(d.geography);
				renderKeywords(d.keywords);
				renderInstitutions(d.institutions);
				renderTrend(d.trend);
				console.log(TAG, 'Dashboard fully rendered');
			})
			.catch(function (err) {
				showError('Dashboard load failed: ' + err.message);
			});
	}

	/* ── init ── */
	document.addEventListener('DOMContentLoaded', function () {
		console.log(TAG, 'DOMContentLoaded — eaConfig:', cfg);
		loadDashboard();

		var syncBtn = $('#ea-btn-sync');
		if (syncBtn) syncBtn.addEventListener('click', function () { startSync(false); });

		var fullSyncBtn = $('#ea-btn-full-sync');
		if (fullSyncBtn) fullSyncBtn.addEventListener('click', function () { startSync(true); });
	});
})();
