{* Zinn Digital — the client-area panel for a hosting service.

   Kept deliberately small: it renders inside the reseller's OWN WHMCS template, so it
   sets no colours, no widths and no fonts. Everything it shows comes from the service
   row the module fetched; nothing is inferred here. Every label is $t, the client's
   language from lang/<code>.php (P7-223): no English is hardcoded here.
*}
<div class="zinn-service">
	{if $error}
		<div class="alert alert-danger">{$error|escape}</div>
	{elseif $noPackage}
		{* P7-211 [A267]: no package means the client can do nothing yet. The sentence is
		   the platform's own, already in the client's language (lib/NoPackageNotice.php). *}
		<div class="alert alert-warning">{$noPackage|escape}</div>
	{else}
		<table class="table">
			<tbody>
				<tr>
					<th>{$t.domain|escape}</th>
					<td>{$domain|escape}</td>
				</tr>
				<tr>
					<th>{$t.plan|escape}</th>
					<td>{if $plan}{$plan|escape}{else}&mdash;{/if}</td>
				</tr>
				<tr>
					<th>{$t.status|escape}</th>
					<td>{if $statusLabel}{$statusLabel|escape}{else}{$status|escape}{/if}</td>
				</tr>
				{if $cdnLabel}
					{* P7-231: CDN on, or off and why. Hidden when it could not be read. *}
					<tr>
						<th>{$t.cdn|escape}</th>
						<td>{$cdnLabel|escape}</td>
					</tr>
				{/if}
				{if $pendingDeletionAt}
					{* The platform SCHEDULES a deletion rather than destroying data at once.
					   Showing the date is what stops a client believing their files are
					   already gone — and what tells them how long they have to change
					   their mind. *}
					<tr>
						<th>{$t.scheduledForDeletion|escape}</th>
						<td>{$pendingDeletionAt|escape}</td>
					</tr>
				{/if}
			</tbody>
		</table>
	{/if}
</div>
