<?php

/**
 * Zinn Digital WHMCS module: the client-area words, English (P7-223).
 *
 * THE SOURCE. Edit this file, then run `scripts/integrations-whmcs-lang.py --translate`
 * (through `scripts/wp-i18n-translate-live.sh`), which re-translates every changed string
 * into every other `lang/<code>.php` with one batched call per string.
 * `integrations/tests/WhmcsLangTest.php` fails while any language file lags this one.
 *
 * The module reads these through `lib/ClientAreaLang.php`, never WHMCS's own `$_LANG`:
 * WHMCS loads module language files for addon modules only, not for server modules.
 *
 * @package Zinn\WHMCS
 */

declare(strict_types=1);

return [
    'domain' => 'Domain',
    'plan' => 'Plan',
    'status' => 'Status',
    'scheduledForDeletion' => 'Scheduled for deletion',
    'notProvisioned' => 'Not set up yet',
    'purgeCache' => 'Purge Cache',
    'takeBackup' => 'Take Backup',
    'panelLogin' => 'Log in to hosting panel',
    'noAdminPassword' => 'This service has no WordPress administrator account, so there is no password to change. Sign in with the hosting panel login button on this page instead.',
    'status.pending' => 'Pending',
    'status.provisioning' => 'Being set up',
    'status.active' => 'Active',
    'status.restricted' => 'Restricted',
    'status.suspended' => 'Suspended',
    'status.quarantined' => 'Quarantined',
    'status.failed' => 'Setup failed',
    'status.deleting' => 'Being deleted',
    'status.deleted' => 'Deleted',
    'cdn' => 'CDN',
    'cdn.on' => 'On',
    'cdn.off' => 'Off',
    'cdn.reason.no_plan_yet' => 'your plan does not include the CDN yet',
    'cdn.reason.customer_chose' => 'you chose no CDN',
    'cdn.reason.partner_move' => 'your domain is still behind your previous host\'s CDN',
    'cdn.reason.disconnected_account' => 'the CDN account the site used was disconnected',
    'cdn.reason.preview_address' => 'the site is still on its preview address',
    'cdn.reason.hosted_edge' => 'your hosting package puts its own edge in front of the site',
    'cdn.reason.unknown' => 'switched off earlier; contact support to switch it on',
    'cdn.reason.awaiting_domain' => 'it switches on by itself once the site uses its own domain',
    'cdn.reason.awaiting_delegation' => 'it switches on by itself once your domain uses our nameservers',
    'region' => 'Region',
    'regionMoving' => 'moving to a new region; the site keeps working during the move',
    'regionMoveTo' => 'Move this site to another region',
    'regionMoveButton' => 'Move',
    'regionMoveOff' => 'Moving this site to another region is not available here. Please contact us.',
    'panelOff' => 'This is not available on your plan. Please contact us.',
    'backupsTitle' => 'Backups',
    'backupTaken' => 'Taken (UTC)',
    'backupSize' => 'Size',
    'backupsNone' => 'No backups yet. The first one appears after tonight\'s backup, or take one now.',
    'backupDownload' => 'Download',
    'backupRestore' => 'Restore',
    'restoreConfirm' => 'I understand this replaces the site with this backup',
    'restoreConfirmNeeded' => 'Tick "I understand" next to the backup to restore it. Restoring replaces the site as it is now.',
    'downloadReady' => 'Your backup is ready. The link works for a short time only.',
    'downloadPreparing' => 'This backup is being prepared for download. Please try again in a minute.',
    'backToService' => 'Back to your service',
    'sslTitle' => 'SSL certificate',
    'sslValidUntil' => 'valid until',
    'sslReissue' => 'Re-issue certificate',
    'ssl.state.none' => 'Not issued yet',
    'ssl.state.pending' => 'Being issued',
    'ssl.state.issued' => 'Active',
    'ssl.state.failed' => 'Could not be issued; re-issue to try again',
    'ssl.state.retired' => 'Replaced',
    'error.unavailable' =>'That could not be done just now. Please try again in a few minutes, and contact support if it keeps happening.',
];
