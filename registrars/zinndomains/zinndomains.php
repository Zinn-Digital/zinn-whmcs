<?php
/**
 * Zinn Digital domain registrar module for WHMCS.
 *
 * Lets a WHMCS shop manage the domains its clients hold with Zinn Digital®: read and change
 * nameservers, fetch the transfer (EPP) code and keep WHMCS's status and expiry in step.
 *
 * ⛔⛔ THIS MODULE HAS NO PRIVILEGED PATH. Every call is a documented endpoint any reseller
 * can call with their own API key (`GET /v1/domains`, `/v1/domains/{id}/nameservers`,
 * `POST /v1/domains/{id}/auth-code`, `POST /v1/reseller/domain-orders`). Register, transfer
 * in and renew place a wholesale order paid from the reseller's Zinn credit only (never a
 * card). Too little credit is a 402 shown to the reseller in WHMCS, nothing charged; a
 * registrar refusal later HOLDS the order and alerts staff, nothing is auto-refunded.
 *
 * Installation: copy this directory to `modules/registrars/zinndomains/` and keep the
 * provisioning module in `modules/servers/zinn/` (this module shares its HTTP client).
 *
 * @package Zinn\WHMCS
 * @license GPL-2.0-or-later
 * @author  Neil Lock — CEO, Zinn Digital® Ltd
 * @link    https://zinndigital.com
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// WHMCS layout first (modules/servers/zinn), then this repository's layout.
foreach (
    [
        __DIR__ . '/../../servers/zinn/lib/Client.php',
        __DIR__ . '/../../zinn/lib/Client.php',
    ] as $zinndomainsClientFile
) {
    if (is_file($zinndomainsClientFile)) {
        require_once $zinndomainsClientFile;
        break;
    }
}

use Zinn\WHMCS\Client;

/**
 * @return array<string,mixed>
 */
function zinndomains_MetaData(): array
{
    return ['DisplayName' => 'Zinn Digital Domains', 'APIVersion' => '1.1'];
}

/**
 * The settings WHMCS shows under Setup > Domain Registrars.
 *
 * @return array<string,mixed>
 */
function zinndomains_getConfigArray(): array
{
    return [
        'FriendlyName' => ['Type' => 'System', 'Value' => 'Zinn Digital Domains'],
        'APIKey' => [
            'FriendlyName' => 'API key',
            'Type' => 'password',
            'Size' => '60',
            'Description' => 'A reseller API key with sites.view, domains.dns.manage and domains.transfer_out.',
        ],
        'APIBase' => [
            'FriendlyName' => 'API address',
            'Type' => 'text',
            'Size' => '60',
            'Default' => 'https://api.clientsitepanel.com',
            'Description' => 'Leave as it is unless Zinn Digital told you otherwise.',
        ],
    ];
}

/**
 * The client every function uses, built from the registrar settings.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 */
function zinndomains_client(array $params): Client
{
    return Client::fromParams([
        'serverhostname' => (string) ($params['APIBase'] ?? ''),
        'serverpassword' => (string) ($params['APIKey'] ?? ''),
    ]);
}

/**
 * The platform's record for the domain WHMCS is asking about.
 *
 * ⛔ An exact match on the fqdn, never the first row of a substring search: `GET /v1/domains?q=`
 * is a "contains" search, so `acme.com` also returns `myacme.com`, and acting on the wrong
 * one changes somebody else's delegation.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_find(Client $client, array $params): array
{
    $fqdn = strtolower(trim((string) ($params['sld'] ?? '')) . '.' . ltrim((string) ($params['tld'] ?? ''), '.'));
    $page = $client->get('/v1/domains', ['q' => $fqdn, 'limit' => 50]);
    foreach ((array) ($page['items'] ?? []) as $row) {
        if (is_array($row) && strtolower((string) ($row['fqdn'] ?? '')) === $fqdn && !empty($row['id'])) {
            return $row;
        }
    }
    throw new RuntimeException($fqdn . ' is not a domain on this Zinn Digital account.');
}

/**
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_GetNameservers(array $params, ?Client $client = null): array
{
    try {
        $client = $client ?? zinndomains_client($params);
        $domain = zinndomains_find($client, $params);
        $answer = $client->get('/v1/domains/' . rawurlencode((string) $domain['id']) . '/nameservers');
        $out = [];
        foreach (array_values((array) ($answer['nameservers'] ?? [])) as $i => $ns) {
            if ($i < 5) {
                $out['ns' . ($i + 1)] = (string) $ns;
            }
        }
        return $out;
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_SaveNameservers(array $params, ?Client $client = null): array
{
    try {
        $client = $client ?? zinndomains_client($params);
        $servers = [];
        for ($i = 1; $i <= 5; $i++) {
            $ns = strtolower(trim((string) ($params['ns' . $i] ?? '')));
            if ($ns !== '') {
                $servers[] = $ns;
            }
        }
        if (count($servers) < 2) {
            return ['error' => 'Give at least two nameservers.'];
        }
        $domain = zinndomains_find($client, $params);
        $client->put('/v1/domains/' . rawurlencode((string) $domain['id']) . '/nameservers', ['nameservers' => $servers]);
        return ['success' => true];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * The transfer (EPP) code. ⛔ Never logged here; WHMCS shows it once to the admin.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_GetEPPCode(array $params, ?Client $client = null): array
{
    try {
        $client = $client ?? zinndomains_client($params);
        $domain = zinndomains_find($client, $params);
        $answer = $client->post('/v1/domains/' . rawurlencode((string) $domain['id']) . '/auth-code', []);
        $code = (string) ($answer['auth_code'] ?? '');
        if ($code === '') {
            return ['error' => 'The registrar returned no transfer code. Try again shortly.'];
        }
        return ['eppcode' => $code];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * Keep WHMCS's status and expiry in step with the platform (run by WHMCS's domain sync).
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_Sync(array $params, ?Client $client = null): array
{
    try {
        $client = $client ?? zinndomains_client($params);
        $domain = zinndomains_find($client, $params);
        $status = (string) ($domain['status'] ?? '');
        $out = ['active' => in_array($status, ['active', 'connected', 'expiring'], true)];
        $expires = (string) ($domain['expires_at'] ?? '');
        if ($expires !== '') {
            $out['expirydate'] = substr($expires, 0, 10);
        }
        if (in_array($status, ['expired_grace', 'redemption', 'pending_delete'], true)) {
            $out['expired'] = true;
        }
        if ($status === 'transferred_out') {
            $out['transferredAway'] = true;
        }
        return $out;
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * The registrant block WHMCS holds for the domain, in the shape the platform validates.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string|array<int,string>>
 */
function zinndomains_registrant(array $params): array
{
    return [
        'first' => (string) ($params['firstname'] ?? ''),
        'last' => (string) ($params['lastname'] ?? ''),
        'org_name' => (string) ($params['companyname'] ?? ''),
        'email' => (string) ($params['email'] ?? ''),
        'phone' => (string) ($params['fullphonenumber'] ?? ($params['phonenumber'] ?? '')),
        'street' => array_values(array_filter([
            (string) ($params['address1'] ?? ''),
            (string) ($params['address2'] ?? ''),
        ])),
        'city' => (string) ($params['city'] ?? ''),
        'state' => (string) ($params['state'] ?? ''),
        'postcode' => (string) ($params['postcode'] ?? ''),
        'country' => (string) ($params['countrycode'] ?? ''),
    ];
}

/**
 * Place one wholesale domain order, paid from the reseller's Zinn CREDIT.
 *
 * ⛔ WHMCS may call this twice for one order (a cron re-run, a double click), so the
 * Idempotency-Key is derived from the WHMCS domain id, the action and the term: the platform
 * replays the first order and charges once. When credit is too low the platform answers 402
 * `INSUFFICIENT_CREDIT` with the amount needed and available; no registrar is called, nothing
 * is charged and the sentence below tells the reseller to top up.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_order(array $params, string $kind, ?Client $client = null): array
{
    try {
        $client = $client ?? zinndomains_client($params);
        $body = [
            'kind' => $kind,
            'sld' => (string) ($params['sld'] ?? ''),
            'tld' => ltrim((string) ($params['tld'] ?? ''), '.'),
            'years' => max(1, (int) ($params['regperiod'] ?? 1)),
        ];
        if ($kind === 'transfer') {
            $body['auth_code'] = (string) ($params['eppcode'] ?? '');
        }
        if ($kind !== 'renew') {
            $body['registrant'] = zinndomains_registrant($params);
        }
        $key = 'whmcs-' . $kind . '-' . (string) ($params['domainid'] ?? $body['sld'] . '.' . $body['tld'])
            . '-' . $body['years'] . '-' . (string) ($params['expirydate'] ?? '');
        $client->post('/v1/reseller/domain-orders', $body, $key);
        return [];
    } catch (Throwable $e) {
        if ($e->getCode() === 402) {
            return ['error' => 'Your Zinn credit does not cover this order, so it was not placed '
                . 'and nothing was charged. Top up your Zinn credit and try again. ' . $e->getMessage()];
        }
        return ['error' => $e->getMessage()];
    }
}

/**
 * Register a domain: charges the reseller's Zinn credit at wholesale.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_RegisterDomain(array $params, ?Client $client = null): array
{
    return zinndomains_order($params, 'register', $client);
}

/**
 * Transfer a domain in: charges the reseller's Zinn credit at wholesale.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_TransferDomain(array $params, ?Client $client = null): array
{
    return zinndomains_order($params, 'transfer', $client);
}

/**
 * Renew a domain: charges the reseller's Zinn credit at wholesale.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinndomains_RenewDomain(array $params, ?Client $client = null): array
{
    return zinndomains_order($params, 'renew', $client);
}
