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
				{if $regionLabel}
					{* P7-230: where the site runs; a move in flight says so. *}
					<tr>
						<th>{$t.region|escape}</th>
						<td>{$regionLabel|escape}{if $moving} &mdash; {$t.regionMoving|escape}{/if}</td>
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
		{if $moveTargets && !$moving}
			{* P7-230: shown only when the product's "Clients may move region" is on and a
			   move can start now. The client is never charged; the module refuses on its own
			   if the setting is off (zinn_clientMoveRegion). *}
			<form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceId|escape}">
				<input type="hidden" name="token" value="{$token|escape}" />
				<input type="hidden" name="modop" value="custom" />
				<input type="hidden" name="a" value="clientMoveRegion" />
				<label for="zinn-region">{$t.regionMoveTo|escape}</label>
				<select name="zinn_region" id="zinn-region" class="form-control">
					{foreach $moveTargets as $code => $label}
						<option value="{$code|escape}">{$label|escape}</option>
					{/foreach}
				</select>
				<button type="submit" class="btn btn-default">{$t.regionMoveButton|escape}</button>
			</form>
		{/if}
		{if $ssl}
			{* P7-221: the certificate, shown when the product's "Client area panels" has ssl.
			   Hidden (not "no certificate") when it could not be read. *}
			<h4 class="mt-4">{$t.sslTitle|escape}</h4>
			<p>
				{$ssl.stateLabel|escape}{if $ssl.notAfter} &mdash; {$t.sslValidUntil|escape} {$ssl.notAfter|escape}{/if}
			</p>
			{if $ssl.canReissue}
				<form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceId|escape}">
					<input type="hidden" name="token" value="{$token|escape}" />
					<input type="hidden" name="modop" value="custom" />
					<input type="hidden" name="a" value="clientReissueCertificate" />
					<button type="submit" class="btn btn-default">{$t.sslReissue|escape}</button>
				</form>
			{/if}
		{/if}
		{if is_array($backups)}
			{* P7-221: the site's backups, shown when the product's "Client area panels" has
			   backups. Restore replaces the site, so it needs the tick; the module refuses
			   without it and refuses any id not in this list. *}
			<h4 class="mt-4">{$t.backupsTitle|escape}</h4>
			{if $backups}
				<table class="table">
					<thead>
						<tr><th>{$t.backupTaken|escape}</th><th>{$t.backupSize|escape}</th><th></th></tr>
					</thead>
					<tbody>
						{foreach $backups as $b}
							<tr>
								<td>{$b.takenAt|escape}</td>
								<td>{$b.size|escape}</td>
								<td>
									{if $b.restorable}
										<form method="post" action="clientarea.php?action=productdetails&amp;id={$serviceId|escape}">
											<input type="hidden" name="token" value="{$token|escape}" />
											<input type="hidden" name="modop" value="custom" />
											<input type="hidden" name="zinn_backup" value="{$b.id|escape}" />
											<button type="submit" name="a" value="clientDownloadBackup" class="btn btn-default btn-sm">{$t.backupDownload|escape}</button>
											<label><input type="checkbox" name="zinn_confirm" value="1" /> {$t.restoreConfirm|escape}</label>
											<button type="submit" name="a" value="clientRestoreBackup" class="btn btn-warning btn-sm">{$t.backupRestore|escape}</button>
										</form>
									{/if}
								</td>
							</tr>
						{/foreach}
					</tbody>
				</table>
			{else}
				<p>{$t.backupsNone|escape}</p>
			{/if}
		{/if}
	{/if}
</div>
