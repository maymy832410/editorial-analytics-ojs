{**
 * templates/dashboard.tpl
 *
 * Editorial Analytics Dashboard page.
 * All element IDs use ea- prefix to match dashboard.js selectors.
 *}
{extends file="layouts/backend.tpl"}

{block name="page"}
<div id="ea-dashboard" class="ea-wrap">

	{* ── Header Bar ── *}
	<div class="ea-header">
		<h1 class="ea-title">{translate key="plugins.generic.editorialAnalytics.dashboard.title"}</h1>
		<div class="ea-header-actions">
			<span id="ea-last-sync" class="ea-sync-text"></span>
			<button type="button" id="ea-btn-sync" class="pkp_button ea-btn-gold">
				{translate key="plugins.generic.editorialAnalytics.dashboard.sync"}
			</button>
			<button type="button" id="ea-btn-full-sync" class="pkp_button">
				{translate key="plugins.generic.editorialAnalytics.dashboard.syncFull"}
			</button>
			<a href="{$exportUrl}" class="pkp_button" target="_blank">
				{translate key="plugins.generic.editorialAnalytics.export"}
			</a>
			<a href="{$submissionsPageUrl}" class="pkp_button">
				{translate key="plugins.generic.editorialAnalytics.submissions"}
			</a>
		</div>
	</div>

	{* ── Sync Progress ── *}
	<div class="ea-sync-progress">
		<div class="ea-sync-bar-track"><div class="ea-sync-bar-fill"></div></div>
		<span class="ea-sync-label">Syncing…</span>
	</div>

	{* ── KPI Cards ── *}
	<div class="ea-kpi-row">
		<div class="ea-kpi-card">
			<div class="ea-kpi-value" id="ea-kpi-submissions">—</div>
			<div class="ea-kpi-label">{translate key="plugins.generic.editorialAnalytics.kpi.submissions"}</div>
		</div>
		<div class="ea-kpi-card">
			<div class="ea-kpi-value" id="ea-kpi-authors">—</div>
			<div class="ea-kpi-label">{translate key="plugins.generic.editorialAnalytics.kpi.authors"}</div>
		</div>
		<div class="ea-kpi-card">
			<div class="ea-kpi-value" id="ea-kpi-countries">—</div>
			<div class="ea-kpi-label">{translate key="plugins.generic.editorialAnalytics.kpi.countries"}</div>
		</div>
		<div class="ea-kpi-card">
			<div class="ea-kpi-value" id="ea-kpi-institutions">—</div>
			<div class="ea-kpi-label">{translate key="plugins.generic.editorialAnalytics.kpi.institutions"}</div>
		</div>
		<div class="ea-kpi-card">
			<div class="ea-kpi-value" id="ea-kpi-hindex">—</div>
			<div class="ea-kpi-label">{translate key="plugins.generic.editorialAnalytics.kpi.avgHIndex"}</div>
			<span id="ea-kpi-pending" class="ea-kpi-sub" style="display:none"></span>
		</div>
	</div>

	{* ── Charts Grid ── *}
	<div class="ea-chart-grid">
		<div class="ea-chart-card">
			<h3>{translate key="plugins.generic.editorialAnalytics.chart.credibility"}</h3>
			<div id="ea-chart-credibility" class="ea-chart-area"></div>
		</div>
		<div class="ea-chart-card">
			<h3>{translate key="plugins.generic.editorialAnalytics.chart.geography"}</h3>
			<div id="ea-chart-map" class="ea-chart-area ea-map-area"></div>
			<span id="ea-diversity-badge" class="ea-badge ea-badge-info" style="display:none;"></span>
		</div>
		<div class="ea-chart-card">
			<h3>{translate key="plugins.generic.editorialAnalytics.chart.keywords"}</h3>
			<div id="ea-chart-keywords" class="ea-chart-area"></div>
		</div>
		<div class="ea-chart-card">
			<h3>{translate key="plugins.generic.editorialAnalytics.chart.institutions"}</h3>
			<div id="ea-chart-institutions" class="ea-chart-area"></div>
		</div>
		<div class="ea-chart-card">
			<h3>{translate key="plugins.generic.editorialAnalytics.chart.trend"}</h3>
			<div id="ea-chart-trend" class="ea-chart-area"></div>
		</div>
	</div>

	{* ── No-data placeholder ── *}
	<div id="ea-no-data" class="ea-no-data" style="display:none;">
		<p>{translate key="plugins.generic.editorialAnalytics.dashboard.noData"}</p>
	</div>
</div>

<script>
	window.eaConfig = {ldelim}
		dashboardDataUrl: '{$dashboardDataUrl|escape:javascript}',
		syncUrl: '{$syncUrl|escape:javascript}',
		syncStatusUrl: '{$syncStatusUrl|escape:javascript}',
	{rdelim};
</script>
{/block}
