{**
 * templates/submissions.tpl
 *
 * Submission Intelligence page.
 *}
{extends file="layouts/backend.tpl"}

{block name="page"}
<div id="ea-submissions" class="ea-wrap">

	<div class="ea-header">
		<h1 class="ea-title">{translate key="plugins.generic.editorialAnalytics.submissions.title"}</h1>
		<div class="ea-header-actions">
			<a href="{$dashboardUrl}" class="pkp_button">&larr; {translate key="plugins.generic.editorialAnalytics.dashboard"}</a>
		</div>
	</div>

	<div class="ea-sub-layout">
		{* ── Left: Submission List ── *}
		<div class="ea-sub-list-panel">
			<div class="ea-sub-search">
				<input type="text" id="ea-sub-search" placeholder="{translate key="plugins.generic.editorialAnalytics.submissions.search"}" class="pkp_form_input" />
			</div>
			<div id="ea-sub-list" class="ea-sub-list">
				<div class="ea-loading">{translate key="common.loading"}</div>
			</div>
			<div id="ea-pagination" class="ea-pagination"></div>
		</div>

		{* ── Right: Intelligence Card ── *}
		<div class="ea-sub-detail-panel">
			<div id="ea-sub-detail" class="ea-sub-detail">
				<div class="ea-placeholder">Select a submission to view intelligence</div>
			</div>
		</div>
	</div>

	{* ── Disambiguation Modal ── *}
	<div id="ea-disambig-modal" class="ea-modal" style="display:none;">
		<div class="ea-modal-content">
			<div class="ea-modal-header">
				<h2>{translate key="plugins.generic.editorialAnalytics.disambig.title"}</h2>
				<button type="button" class="ea-modal-close">&times;</button>
			</div>
			<div id="ea-disambig-body" class="ea-modal-body"></div>
		</div>
	</div>
</div>

<script>
	window.eaConfig = {ldelim}
		submissionsDataUrl: '{$submissionsDataUrl|escape:javascript}',
		submissionDetailBaseUrl: '{$submissionDetailBaseUrl|escape:javascript}',
		confirmMatchUrl: '{$confirmMatchUrl|escape:javascript}',
		rejectMatchUrl: '{$rejectMatchUrl|escape:javascript}',
	{rdelim};
</script>
{/block}
