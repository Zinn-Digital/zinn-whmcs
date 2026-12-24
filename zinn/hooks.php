<?php

/**
 * WHMCS hooks for the Zinn provisioning module (WHMCS loads `hooks.php` from a module folder).
 *
 * P7-233: saving a product copies the "Free domain on annual orders" module setting onto
 * WHMCS's own Free Domain settings, so the reseller has one switch (lib/FreeDomain.php).
 *
 * @package Zinn\WHMCS
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/FreeDomain.php';

add_hook('ProductEdit', 1, function (array $vars): void {
    \Zinn\WHMCS\FreeDomain::sync((int) ($vars['pid'] ?? 0));
});
