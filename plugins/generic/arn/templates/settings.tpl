{**
 * plugins/generic/arn/templates/settings.tpl
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * The journal's ARN connection. Shared by OJS 3.3 and 3.4+: the form passes
 * in $arnSaveUrl and $arnPingUrl, because 3.4 dropped the global ROUTE_* constants.
 *}
{capture assign=arnPingFailed}{translate key="plugins.generic.arn.settings.testFailed" error="-"}{/capture}
<script>
	$(function() {ldelim}
		$('#arnSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
		$('#arnTestConnection').on('click', function(e) {ldelim}
			e.preventDefault();
			var $form = $('#arnSettingsForm'), $result = $('#arnTestResult');
			$result.text('…');
			$.post(
				{$arnPingUrl|json_encode},
				{ldelim}
					csrfToken: $form.find('input[name="csrfToken"]').val(),
					apiUrl: $form.find('input[name="apiUrl"]').val(),
					apiKey: $form.find('input[name="apiKey"]').val()
				{rdelim},
				function(r) {ldelim} $result.html(r && r.content ? r.content : ''); {rdelim},
				'json'
			).fail(function() {ldelim} $result.text({$arnPingFailed|json_encode}); {rdelim});
		{rdelim});
	{rdelim});
</script>

<form class="pkp_form" id="arnSettingsForm" method="post" action="{$arnSaveUrl|escape}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="arnSettingsFormNotification"}

	<p>{translate key="plugins.generic.arn.settings.intro"}</p>

	{fbvFormArea id="arnBaseUrlArea" title="plugins.generic.arn.settings.baseUrl"}
		<p>{translate key="plugins.generic.arn.settings.baseUrlHelp"}</p>
		<p><code id="arnBaseUrl">{$arnBaseUrl|escape}</code></p>
	{/fbvFormArea}

	{fbvFormArea id="arnConnectionArea" title="plugins.generic.arn.settings.connection"}
		{fbvFormSection}
			{fbvElement type="text" id="apiUrl" value=$apiUrl label="plugins.generic.arn.settings.apiUrl" required=true}
		{/fbvFormSection}
		{fbvFormSection}
			{fbvElement type="text" password=true id="apiKey" value="" label="plugins.generic.arn.settings.apiKey"}
			{if $hasApiKey}<p>{translate key="plugins.generic.arn.settings.keySaved"}</p>{/if}
		{/fbvFormSection}
		{fbvFormSection}
			{fbvElement type="text" password=true id="webhookSecret" value="" label="plugins.generic.arn.settings.webhookSecret"}
			{if $hasWebhookSecret}<p>{translate key="plugins.generic.arn.settings.secretSaved"}</p>{/if}
		{/fbvFormSection}
		{fbvFormSection}
			<button type="button" class="pkp_button" id="arnTestConnection">{translate key="plugins.generic.arn.settings.test"}</button>
			<span id="arnTestResult" role="status"></span>
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormButtons}
	<p><span class="formRequired">{translate key="common.requiredField"}</span></p>
</form>
