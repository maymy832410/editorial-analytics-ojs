{**
 * templates/settingsForm.tpl
 *
 * Settings form for Editorial Analytics plugin.
 *}
<script>
	$(function() {ldelim}
		$('#editorialAnalyticsSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form class="pkp_form" id="editorialAnalyticsSettingsForm" method="post" action="{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}

	{fbvFormArea id="openalexSettings" title="plugins.generic.editorialAnalytics.settings"}
		{fbvFormSection label="plugins.generic.editorialAnalytics.settings.openalexEmail" description="plugins.generic.editorialAnalytics.settings.openalexEmailDescription"}
			{fbvElement type="text" id="openalexEmail" value=$openalexEmail size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormButtons submitText="common.save"}
</form>
