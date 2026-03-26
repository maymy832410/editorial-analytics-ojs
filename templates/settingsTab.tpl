{**
 * templates/settingsTab.tpl
 *
 * Adds the Editorial Analytics tab to Website Settings.
 *}
<tab id="editorialAnalytics" label="{translate key="plugins.generic.editorialAnalytics.tab.title"}">
	<p>{translate key="plugins.generic.editorialAnalytics.description"}</p>
	<p>
		<a class="pkp_button" href="{url page="editorialAnalytics" op="dashboard"}">
			{translate key="plugins.generic.editorialAnalytics.dashboard"}
		</a>
	</p>
</tab>
