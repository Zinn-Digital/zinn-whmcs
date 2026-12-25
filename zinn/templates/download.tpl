{* Zinn Digital — P7-221: the backup download link, minted when the client clicked Download.
   The link is short-lived and single-purpose; it is shown here once and never cached in the
   service page. Every label is $t, the client's language from lang/<code>.php. *}
<div class="zinn-service">
	<p>{$t.downloadReady|escape}</p>
	<p><a class="btn btn-primary" href="{$url|escape}" rel="noopener noreferrer">{$t.backupDownload|escape}</a></p>
	<p><a href="clientarea.php?action=productdetails&amp;id={$serviceId|escape}">{$t.backToService|escape}</a></p>
</div>
