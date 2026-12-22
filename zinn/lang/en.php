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
    'status.pending' => 'Pending',
    'status.provisioning' => 'Being set up',
    'status.active' => 'Active',
    'status.restricted' => 'Restricted',
    'status.suspended' => 'Suspended',
    'status.quarantined' => 'Quarantined',
    'status.failed' => 'Setup failed',
    'status.deleting' => 'Being deleted',
    'status.deleted' => 'Deleted',
    'error.unavailable' => 'That could not be done just now. Please try again in a few minutes, and contact support if it keeps happening.',
];
