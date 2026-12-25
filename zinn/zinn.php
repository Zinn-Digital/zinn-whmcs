<?php
/**
 * Zinn Digital provisioning module for WHMCS.
 *
 * Sell Zinn hosting from a WHMCS installation: an order creates the client's account and
 * their site, WHMCS's own Suspend/Unsuspend/Terminate buttons drive the real thing, and the
 * client-area "Log in to your hosting" button opens their panel already signed in.
 *
 * ⛔⛔ THIS MODULE HAS NO PRIVILEGED PATH. Every call it makes is a documented endpoint any
 * reseller can call with their own API key — `POST /v1/orgs`, `POST /v1/sites`,
 * `GET|POST /v1/reseller/services/...`, `DELETE /v1/sites/{id}`. That is not a coincidence:
 * if this module needed something the public API could not do, the fix would be an endpoint
 * in the spec, not a back door here. See docs/74 §2c.
 *
 * Installation: copy this directory to `modules/servers/zinn/` in the WHMCS root.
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

/**
 * The stacks the platform will actually provision, as a WHMCS dropdown option string.
 *
 * ⛔⛔ THE PLATFORM REQUIRES ONE. `POST /v1/sites` answers
 * `422 stack_type: "Required when blueprint_id is omitted."` without it, so a module that
 * omitted it could not provision a single account — which is exactly what this module did
 * until 2026-08-31 (D17360). It is a dropdown rather than free text because the set is
 * closed and a typo is an order that fails at the platform instead of at the form.
 *
 * ⛔ Kept in step with the engine's `hosting.enums.OFFERED_STACK_TYPES` by a test that reads
 * THIS FILE and compares — `engine/engine/hosting/tests/test_integration_stacks.py` — not by
 * anybody remembering. Three panel modules each carry their own copy on purpose (a module is
 * installed by copying one directory, so a shared file is a file the reseller does not copy);
 * the test is what stops the copies drifting.
 */
const ZINN_STACKS = 'dotnet,headless_cms,nextcloud,node,one_click,owncloud,php,php_app,python,ruby,static,woocommerce,wordpress';

/** What Test Connection says when no plan grants the reseller hosting (P7-212). */
const ZINN_NO_PLAN_PROBLEM = 'You have no reseller plan yet, so your first order will be refused'
    . ' ("This organization has no hosting plan"). Choose a reseller plan in your Zinn dashboard,'
    . ' then test again.';

require_once __DIR__ . '/lib/Client.php';
require_once __DIR__ . '/lib/NoPackageNotice.php';
require_once __DIR__ . '/lib/ClientAreaLang.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use Zinn\WHMCS\Client;

/**
 * Module metadata, shown in WHMCS's module list.
 *
 * @return array<string,mixed>
 */
function zinn_MetaData(): array
{
    return [
        // ⚖️ docs/203 §8: the ® goes on every occurrence of the mark in customer-facing copy,
        // and a reseller's WHMCS module list is customer-facing. ⛔ `/kb/whmcs-module`
        // quotes this exact string as the **Type** to pick, so the two must not drift —
        // a guide naming a value that is not in the dropdown is worse than no guide.
        'DisplayName' => "Zinn Digital\u{00AE}",
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        // WHMCS's own "suspend on overdue invoice" automation drives `zinn_SuspendAccount`,
        // which is exactly the lever this module exists to give a reseller.
        'DefaultNonSSLPort' => '80',
        'DefaultSSLPort' => '443',
        'ServiceSingleSignOnLabel' => 'Log in to hosting panel',
    ];
}

/**
 * The per-product configuration a reseller fills in on the product.
 *
 * ⛔ The API key lives on the SERVER entry (WHMCS's own encrypted `Password` field), never
 * here: a product option is plain text in the database and visible to every admin, and this
 * credential can create and destroy a client's hosting.
 *
 * @return array<string,array<string,mixed>>
 */
function zinn_ConfigOptions(): array
{
    return [
        'Product line' => [
            'Type' => 'text',
            'Size' => '32',
            'Default' => 'mainstream',
            'Loader' => 'zinn_LoaderLines',
            'SimpleMode' => true,
            'Description' => 'The Zinn product line to provision — mainstream, footprint_free, '
                . 'wordpress, linux, cloud, agency, app_hosting and the rest. '
                . 'GET /v1/reseller/lines lists the ones you sell; an unknown code is refused '
                . 'with the list, never silently substituted.',
        ],
        'Stack' => [
            'Type' => 'dropdown',
            'Options' => ZINN_STACKS,
            'Default' => 'wordpress',
            'Description' => 'What gets built on the account.',
        ],
        'Application' => [
            'Type' => 'text',
            'Size' => '32',
            'Loader' => 'zinn_LoaderApplications',
            'SimpleMode' => true,
            'Description' => 'Only for the one_click and headless_cms stacks — the application '
                . 'key to install. Naming one on any other stack is refused.',
        ],
        'PHP version' => [
            'Type' => 'text',
            'Size' => '8',
            'Loader' => 'zinn_LoaderPhpVersions',
            'SimpleMode' => true,
            'Description' => 'Optional, e.g. 8.3. Leave empty for the product line default.',
        ],
        // ⚖️ P7-211 ([A206] [A241] [A267]): YOUR package, i.e. what the client may use. Hosting
        // is inside your flat reseller fee, so it adds no wholesale hosting line and the old
        // "Billing interval" option (configoption6) priced nothing: it is gone. This option
        // stays in slot 5 so every existing product keeps its package.
        'Package' => [
            'Type' => 'text',
            'Size' => '32',
            'Loader' => 'zinn_LoaderPackages',
            'SimpleMode' => true,
            'Description' => 'REQUIRED. The package this product gives the client: what they '
                . 'may use (GET /v1/reseller/prices lists your packages). Hosting is in your '
                . 'flat reseller fee, so a package adds no wholesale hosting line. An order '
                . 'without a package is refused: a client with no package can create nothing.',
        ],
        // RS-4-02 (docs/1480 §8): slot 6 (the old "Billing interval" slot, now free) names
        // the Zinn SEO/AI product a PRODUCT ADDON sells. Read only on addon calls
        // (`zinn_extraCode`), so a stale slot-6 value on a product is never a product code.
        'SEO or AI product' => [
            'Type' => 'text',
            'Size' => '40',
            'Loader' => 'zinn_LoaderExtras',
            'SimpleMode' => true,
            'Description' => 'Product addons only: the Zinn SEO or AI product this addon '
                . 'sells (the list shows your cost and your price). Leave empty on hosting '
                . 'products. Billed to you at your cost; you charge your client in WHMCS.',
        ],
        // P7-220: slot 7. Ask for an email account on the new site (`create_mailbox`). A
        // configurable option named "Mailbox" (yes/no) lets the client choose at order and
        // wins over this setting, the same rule as every other order choice.
        'Mailbox' => [
            'Type' => 'yesno',
            'Description' => 'Create an email account on the new site. Add a yes/no '
                . 'configurable option named "Mailbox" to let your client choose at order.',
        ],
        // P7-231 (Q078, Q084, [A261], [A262]): slots 8 and 9. The CDN and DNS network a
        // Footprint-Free site goes on, listed live by real network name. The first choice is
        // "chosen for you" (the footprint balancer picks), never "none": a Footprint-Free
        // site always has a CDN (Q084). Sent only on footprint_free, the one line where the
        // platform takes a network choice; any other line ignores both slots.
        'CDN network' => [
            'Type' => 'text',
            'Size' => '32',
            'Loader' => 'zinn_LoaderCdnNetworks',
            'SimpleMode' => true,
            'Description' => 'Footprint-Free only. The CDN network the site goes on; empty '
                . 'means we choose for you. A configurable option named "CDN network" lets '
                . 'your client choose at order. Ignored on every other line.',
        ],
        'DNS network' => [
            'Type' => 'text',
            'Size' => '32',
            'Loader' => 'zinn_LoaderDnsNetworks',
            'SimpleMode' => true,
            'Description' => 'Footprint-Free only. The DNS network the site\'s zone goes on; '
                . 'empty means we choose for you. A configurable option named "DNS network" '
                . 'lets your client choose at order. Ignored on every other line.',
        ],
        // P7-233 (owner A207/A243): the included free domain is the RESELLER's choice, per
        // product. Saving the product copies it onto WHMCS's own Free Domain settings
        // (hooks.php, lib/FreeDomain.php): first period free on annual orders, renewals charged.
        // The name is registered through the Zinn Domains registrar at your wholesale price.
        'Free domain on annual orders' => [
            'Type' => 'yesno',
            'Description' => 'Give the client their first domain free when they order this '
                . 'product annually. You pay for it at your wholesale domain price. Saving '
                . 'the product sets WHMCS\'s own Free Domain settings to match.',
        ],
        // P7-230 (Q055/Q056): the region a new site is placed in. Empty is "any region".
        'Region' => [
            'Type' => 'text',
            'Size' => '32',
            'Loader' => 'zinn_LoaderRegions',
            'SimpleMode' => true,
            'Description' => 'The region a new site is placed in; empty means any region. A '
                . 'configurable option named "Region" lets your client choose at order. '
                . 'Footprint-Free has no region choice, so it is ignored there.',
        ],
        // P7-230 (Q055 [A208]): a client may move their own site only if the reseller says so,
        // because the reseller pays: one free move per site every 12 months, then the move fee
        // at the reseller's wholesale price on its statement. The admin "Move to" picker on the
        // service tab works either way and states the charge first.
        'Clients may move region' => [
            'Type' => 'yesno',
            'Description' => 'Let the client move their site to another region from their client '
                . 'area. The first move each 12 months is free; after that each move adds the '
                . 'region-move fee at your wholesale price to your Zinn statement. Your client is '
                . 'never charged.',
        ],
        // P7-221: which client-area panels this product's clients see. One text slot rather
        // than a yes/no per panel, so a panel added later needs no new slot and an existing
        // product keeps showing every panel until the reseller narrows it.
        'Client area panels' => [
            'Type' => 'text',
            'Size' => '40',
            'Default' => implode(',', ZINN_CLIENT_PANELS),
            'Description' => 'The panels your client sees on this product, comma separated: '
                . implode(', ', ZINN_CLIENT_PANELS) . '. Empty shows them all; "none" hides '
                . 'them all. backups lists the site\'s backups and lets the client restore and '
                . 'download one; ssl shows the certificate and lets the client re-issue it.',
        ],
    ];
}

/** P7-221: the client-area panels a product can show, in the order they are drawn. */
const ZINN_CLIENT_PANELS = ['backups', 'ssl'];

/** P7-221: the product slot naming the client-area panels ('Client area panels'). */
const ZINN_CLIENT_PANELS_SLOT = 'configoption13';

/**
 * P7-221: the client-area panels this product shows. Empty means all (a product made before
 * the setting existed keeps every panel); "none" means none; unknown words are ignored.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<int,string>
 */
function zinn_clientPanels(array $params): array
{
    $raw = strtolower(trim((string) ($params[ZINN_CLIENT_PANELS_SLOT] ?? '')));
    if ($raw === '') {
        return ZINN_CLIENT_PANELS;
    }
    $asked = array_map('trim', explode(',', $raw));
    return array_values(array_filter(ZINN_CLIENT_PANELS, static fn ($p) => in_array($p, $asked, true)));
}

/** P7-221: whether one client-area panel is on for this product. */
function zinn_clientPanelOn(array $params, string $panel): bool
{
    return in_array($panel, zinn_clientPanels($params), true);
}

/** P7-231: the one product line that takes a CDN and DNS network choice at order. */
const ZINN_NETWORK_CHOICE_LINE = 'footprint_free';

/**
 * The body `POST /v1/sites` is sent for one order.
 *
 * ⛔⛔ `stack_type` IS MANDATORY AND ITS ABSENCE IS NOT VISIBLE FROM THIS FILE. The platform
 * answers `422 stack_type: "Required when blueprint_id is omitted."`, so every order failed
 * before this function existed — while `Test Connection` reported a healthy `active`
 * programme, because that endpoint does not provision anything. **A green connection test is
 * not evidence that an order will succeed** (D17360, proven against the live API rather than
 * read back from the spec).
 *
 * ⛔ Optional fields are omitted rather than sent empty. `php_version: ""` is a `422` naming
 * the versions the line offers, and `application` on a stack that does not ask for one is a
 * `422` too — so an empty box on the product form would refuse the order rather than take
 * the line's default, which is the opposite of what an empty box means to the person filling
 * it in.
 *
 * ⭐ Extracted so the request body is TESTABLE. The old code built it inline inside a
 * `try`/`catch` that turned every failure into a returned string, so the one thing worth
 * asserting — what we actually ask the platform for — could not be reached by a test. That
 * is why a missing required field survived a green suite.
 *
 * @param string              $orgId  The client organisation id.
 * @param string              $domain The hostname being provisioned.
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinn_sitePayload(
    string $orgId,
    string $domain,
    array $params,
    string $subscriptionId = ''
): array {
    $payload = [
        'org_id' => $orgId,
        'product_line' => trim((string) ($params['configoption1'] ?? '')) ?: 'mainstream',
        'primary_domain' => $domain,
        'name' => $domain,
        'stack_type' => trim((string) ($params['configoption2'] ?? '')) ?: 'wordpress',
    ];
    // ⛔⛔ THE FIELD WHOSE ABSENCE COST THE WHOLE INVOICE (D17700). Without it the platform
    // falls back to the client organisation's governing subscription — and a client this
    // module has just created has none, because `governing_subscription` resolves within one
    // org and does not walk up to the reseller. The site then lands with no plan at all: no
    // line on the reseller's wholesale statement, no entitlements for the client, and
    // nothing for `zinn_ChangePackage` to change. Nothing reports it; the site serves
    // perfectly. `zinn_clientPlan` is what makes this value exist.
    if ($subscriptionId !== '') {
        $payload['subscription_id'] = $subscriptionId;
    }
    $application = zinn_orderChoice($params, 'Application', 'configoption3');
    if ($application !== '') {
        $payload['application'] = $application;
    }
    $phpVersion = zinn_orderChoice($params, 'PHP version', 'configoption4');
    if ($phpVersion !== '') {
        $payload['php_version'] = $phpVersion;
    }
    // ⛔ Sent only when asked: an absent field is the platform's own default (no mailbox),
    // so an untouched product never grows a mailbox the client did not order.
    if (zinn_isYes(zinn_orderChoice($params, 'Mailbox', 'configoption7'))) {
        $payload['create_mailbox'] = true;
    }
    return $payload + zinn_networkChoice($params, $payload['product_line'])
        + zinn_regionChoice($params, $payload['product_line']);
}

/**
 * P7-230: the `region` one order sends.
 *
 * Footprint-Free has no region choice (Q056), so nothing is sent there and the order is
 * never refused for a stale pick. An empty pick is omitted: "any region". A region with no
 * room today (or a line that runs in one region only, Magento) is refused by the platform at
 * order with `REGION_UNAVAILABLE`, naming the regions that can take the site.
 *
 * A configurable option may be written "code|Name" (WHMCS's own convention), so only the
 * part before the bar is sent.
 *
 * @param array<string,mixed> $params      WHMCS module parameters.
 * @param string              $productLine The line the site is created on.
 * @return array<string,string>
 */
function zinn_regionChoice(array $params, string $productLine): array
{
    if ($productLine === ZINN_NETWORK_CHOICE_LINE) {
        return [];
    }
    $pick = strtolower(trim(explode('|', zinn_orderChoice($params, 'Region', 'configoption11'))[0]));
    return $pick === '' ? [] : ['region' => $pick];
}

/**
 * P7-231: the CDN and DNS fields one order sends.
 *
 * ⛔ `cdn_vendor` and `dns_vendor` are a 422 on every line but Footprint-Free, so they are
 * sent only there; an empty pick is omitted, which is "chosen for you". `cdn_tier` comes
 * only from a configurable option named "CDN tier" (e.g. off, premium) and is never sent on
 * Footprint-Free: that line always has its CDN (Q084), so "off" there could only refuse
 * the order.
 *
 * @param array<string,mixed> $params      WHMCS module parameters.
 * @param string              $productLine The line the site is created on.
 * @return array<string,string>
 */
function zinn_networkChoice(array $params, string $productLine): array
{
    $out = [];
    if ($productLine === ZINN_NETWORK_CHOICE_LINE) {
        foreach (['cdn_vendor' => ['CDN network', 'configoption8'], 'dns_vendor' => ['DNS network', 'configoption9']] as $field => [$name, $slot]) {
            $pick = zinn_orderChoice($params, $name, $slot);
            if ($pick !== '') {
                $out[$field] = $pick;
            }
        }
        return $out;
    }
    $tier = strtolower(zinn_orderChoice($params, 'CDN tier', ''));
    if ($tier !== '') {
        $out['cdn_tier'] = $tier;
    }
    return $out;
}

/**
 * Provision hosting for a new order.
 *
 * ⛔⛔ IDEMPOTENT ON THE WHMCS SERVICE ID, and that is load-bearing rather than defensive.
 * WHMCS retries a failed provision from the admin area with the same service id, and a
 * client who clicks "Order" twice produces two attempts. Every call carries an
 * `Idempotency-Key` built from that id, so a retry returns the SAME account and the SAME
 * site instead of billing the reseller for a second one.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string 'success' or an error message.
 */
function zinn_CreateAccount(array $params, ?Client $client = null): string
{
    try {
        // ⛔ RS-4-02: a Zinn SEO/AI product addon is ordered for the client, billed to you,
        // and never builds a site. Checked before anything reads the site id.
        if (zinn_extraCode($params) !== '') {
            return zinn_orderExtraAddon($params, $client ?? Client::fromParams($params));
        }
        // ⭐ Injectable like the button handlers below, and for the reason D17702 records:
        // an entry point that mints its own client can only be exercised by making a real
        // HTTP call, so the one function where the money is was the one function no test
        // could run. D18630 lived behind exactly that.
        $client = $client ?? Client::fromParams($params);
        $serviceId = (string) $params['serviceid'];

        $existing = zinn_storedSiteId($params);
        if ($existing !== '') {
            return 'success'; // Already provisioned — never a second site.
        }

        $orgId = zinn_clientOrg($client, $params);
        $domain = strtolower(trim((string) $params['domain']));
        if ($domain === '') {
            return 'This service has no domain, so there is nothing to provision.';
        }

        // ⛔⛔ BEFORE the site, and a hard refusal when the product names no plan. Ordering
        // matters: `POST /v1/sites` records whatever subscription exists at the moment it
        // runs, so a plan granted afterwards does not attach retrospectively — it would need
        // a second call nobody makes. Refusing is deliberately louder than provisioning:
        // an unbilled site works perfectly and is reported by nothing at either end, so the
        // failure mode of guessing is silent and permanent (D17700).
        $subscriptionId = zinn_clientPlan($client, $orgId, $params);

        $site = $client->post(
            '/v1/sites',
            zinn_sitePayload($orgId, $domain, $params, $subscriptionId),
            'whmcs-site-' . $serviceId
        );

        if (empty($site['id'])) {
            return 'The hosting platform did not return a site.';
        }
        zinn_storeSiteId($params, (string) $site['id']);
        return 'success';
    } catch (Throwable $e) {
        // WHMCS renders the returned string to the admin verbatim, so the API's own
        // sentence is the most useful thing we can put there. `logModuleCall` keeps the
        // full exchange for the module log.
        return $e->getMessage();
    }
}

/**
 * Suspend the client's hosting — WHMCS's overdue-invoice automation calls this.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_SuspendAccount(array $params): string
{
    try {
        // ⛔ RS-4-02: an SEO/AI product addon never suspends, unsuspends, re-plans or renews
        // the parent site; WHMCS bills the addon, termination stops the product.
        if (zinn_extraCode($params) !== '') {
            return 'success';
        }
        $site = zinn_requireSiteId($params);
        Client::fromParams($params)->post(
            '/v1/reseller/services/' . rawurlencode($site) . '/suspend',
            ['reason' => 'WHMCS service #' . $params['serviceid']]
        );
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * Return the client's hosting to service.
 *
 * ⛔ A 409 here is CORRECT and must be shown, not swallowed: it means the site is suspended
 * by our abuse team rather than by this reseller, and no billing panel may release that.
 * The API's message says so in a sentence an admin can act on.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_UnsuspendAccount(array $params): string
{
    try {
        // ⛔ RS-4-02: an SEO/AI product addon never suspends, unsuspends, re-plans or renews
        // the parent site; WHMCS bills the addon, termination stops the product.
        if (zinn_extraCode($params) !== '') {
            return 'success';
        }
        $site = zinn_requireSiteId($params);
        Client::fromParams($params)->post(
            '/v1/reseller/services/' . rawurlencode($site) . '/unsuspend',
            []
        );
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * Terminate the client's hosting.
 *
 * ⛔⛔ `DELETE /v1/sites/{id}` REQUIRES A TYPED CONFIRMATION AND SILENTLY DID NOT GET ONE.
 * The endpoint answers `422 confirm_domain: "This field is required."` to a bare DELETE, so
 * every cancellation failed — and because WHMCS's own automation drives Terminate, the
 * service went on running and the reseller went on being billed by us for hosting their
 * customer had cancelled. A money defect with no red anywhere (D17363, proven against the
 * live API on 2026-08-31).
 *
 * ⛔ The confirmation is read back from the PLATFORM, never taken from `$params['domain']`.
 * It is compared against `SiteDeletion.primary_domain` and never against an alias, so a
 * WHMCS service whose domain field was later edited — or which was ordered on an alias —
 * would fail a check it should pass. One extra GET on a rare path buys a confirmation that
 * cannot disagree with what it is confirming.
 *
 * ⛔ A `404` on that read is treated as ALREADY GONE and reported as success. WHMCS retries
 * a failed termination, and a second attempt that reported failure because the site is no
 * longer there would leave a cancelled service stuck in the admin queue for ever.
 *
 * ⚠️ The platform SCHEDULES a deletion rather than destroying data immediately, which is a
 * deliberate customer protection and not a failure of this call. The scheduled date comes
 * back on the service row; `zinn_ClientArea` shows it, so nobody believes data is already
 * gone when it is not.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_TerminateAccount(array $params, ?Client $client = null): string
{
    try {
        // ⛔ RS-4-02: terminating an SEO/AI product addon stops that product only.
        if (zinn_extraCode($params) !== '') {
            return zinn_stopExtraAddon($params, $client ?? Client::fromParams($params));
        }
        $site = zinn_requireSiteId($params);
        $client = $client ?? Client::fromParams($params);
        try {
            $row = $client->get('/v1/reseller/services/' . rawurlencode($site), []);
        } catch (Throwable $e) {
            // ⛔⛔ ONLY A 404 MEANS GONE, AND READING EVERY FAILURE AS "GONE" DELETED NOTHING
            // WHILE REPORTING SUCCESS (D18633). This branch used to catch everything, on the
            // reasoning that reporting failure would jam WHMCS's cancellation queue — right
            // about a 404 and wrong about every other answer. Measured live on 2026-09-02: a
            // transient `502` on this lookup made WHMCS mark the service **Terminated**, the
            // reseller stopped billing their client, and the site kept running on a wholesale
            // line that kept being invoiced — with the id that could have found it erased in
            // the same breath.
            //
            // ⭐ §2.44's twin, exactly: the ambiguous answer read in the reassuring
            // direction. "I could not ask" is not "there is nothing there", and a
            // cancellation is the one operation where guessing wrong costs money for ever.
            if ((int) $e->getCode() !== 404) {
                return $e->getMessage();
            }
            // Gone already, or never ours. Nothing left to terminate; forget the dead handle
            // so a re-order provisions afresh (D18632).
            zinn_forgetSiteId($params);
            return 'success';
        }
        // ⛔⛔ A DELETED SITE IS STILL LISTED, so "gone" is ALSO a 200 with `status: deleted`
        // (measured live 2026-10-05, Q48): the service lookup answers 200 and `DELETE
        // /v1/sites/{id}` then answers 404 — so a reseller cancelling in WHMCS after the site
        // was deleted elsewhere got "does not exist" and the service stuck Active. The tests
        // modelled "gone" as a 404 on the lookup only, which is not what the platform says.
        if (($row['status'] ?? '') === 'deleted') {
            zinn_forgetSiteId($params);
            return 'success';
        }
        $domain = trim((string) ($row['primary_domain'] ?? ''));
        if ($domain === '') {
            return 'The hosting platform did not report this service\'s domain, so the '
                . 'deletion could not be confirmed. Nothing has been changed.';
        }
        $client->delete('/v1/sites/' . rawurlencode($site), ['confirm_domain' => $domain]);
        // ⛔⛔ THE ID GOES WITH THE SITE, AND LEAVING IT IS D18630 ONE STEP ALONG (D18632).
        // WHMCS keeps the service row after a termination, so an admin re-activating a
        // returning client presses **Create** on the same service — and while the dead id
        // is still recorded, create's own "already provisioned" guard fires, returns
        // `success`, provisions nothing and marks the service Active. Every later action
        // then 404s against a site that was deleted.
        //
        // ⭐ Nothing is lost by clearing it: WHMCS has no `_UnterminateAccount`, so after
        // this call the only module operation that can reach the service is a fresh create,
        // and a fresh create is exactly what it should do.
        zinn_forgetSiteId($params);
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * Refresh disk and bandwidth usage for every service this module owns.
 *
 * ⛔⛔ ONE list call, then ONE detail call per service the reseller actually owns — never a
 * loop that asks the platform about every site in the world. The list endpoint deliberately
 * carries no usage, because reading it is a round trip to the hosting box; the arithmetic
 * that matters is that this cron does `1 + N` requests where N is the reseller's OWN client
 * count, and it runs once a day.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return void
 */
function zinn_UsageUpdate(array $params): void
{
    try {
        $client = Client::fromParams($params);
        $cursor = '';
        do {
            $query = $cursor === '' ? [] : ['cursor' => $cursor];
            $page = $client->get('/v1/reseller/services', $query);
            foreach (($page['data'] ?? []) as $row) {
                zinn_recordUsage($client, $row);
            }
            $cursor = (string) ($page['page']['next_cursor'] ?? '');
        } while ($cursor !== '');
    } catch (Throwable $e) {
        logActivity('Zinn usage update failed: ' . $e->getMessage());
    }
}

/**
 * Write one service's usage back into WHMCS.
 *
 * @param Client              $client The API client.
 * @param array<string,mixed> $row    One `ResellerService` row.
 * @return void
 */
function zinn_recordUsage(Client $client, array $row): void
{
    $siteId = (string) ($row['site_id'] ?? '');
    if ($siteId === '') {
        return;
    }
    $detail = $client->get('/v1/reseller/services/' . rawurlencode($siteId), []);
    $disk = $detail['disk_used_bytes'] ?? null;
    $bandwidth = $detail['bandwidth_used_bytes'] ?? null;
    // ⛔ A null is skipped, never written as 0. "We could not measure this" and "it used
    // nothing" are different facts, and WHMCS would render the second one as a green bar.
    if ($disk === null && $bandwidth === null) {
        return;
    }
    // ⛔⛔ MATCHED ON `username` ALONE, and the `orWhere('domain', …)` that used to sit here
    // was a real defect rather than a helpful fallback. `tblhosting.username` is the field
    // THIS module writes with the Zinn site id, so it is the only reliable handle. Matching
    // on the domain as well reaches across the whole WHMCS install: a customer who buys
    // hosting AND a domain registration for `acme.com` has two rows carrying that domain, and
    // the disjunction would write disk and bandwidth onto whichever the planner returned
    // first — a usage bar on a product that has no usage, and none on the one that does.
    // ⭐ Found by this lane's own adversarial pass. Silent, plausible, and impossible to spot
    // from the reseller's side, because both rows are theirs and both look fine.
    $service = Capsule::table('tblhosting')->where('username', $siteId)->first();
    if ($service === null) {
        return;
    }
    $update = ['lastupdate' => date('Y-m-d H:i:s')];
    if ($disk !== null) {
        $update['diskused'] = (int) round(((int) $disk) / 1024);
    }
    if ($bandwidth !== null) {
        $update['bwusage'] = (int) round(((int) $bandwidth) / 1024);
    }
    Capsule::table('tblhosting')->where('id', $service->id)->update($update);
}

/**
 * The client-area panel: what they bought, and the button that opens it.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinn_ClientArea(array $params): array
{
    $site = zinn_storedSiteId($params);
    // P7-223: every label the client reads comes from lang/<code>.php in their language.
    $language = \Zinn\WHMCS\ClientAreaLang::language($params);
    $t = \Zinn\WHMCS\ClientAreaLang::strings($language);
    if ($site === '') {
        $vars = ['t' => $t, 'status' => 'not provisioned', 'statusLabel' => $t['notProvisioned']];
        if (trim((string) ($params['configoption5'] ?? '')) === '') {
            // ⚖️ P7-211 [A267]: no package, so the client can do nothing. Say so in their
            // language, in the platform's own words, instead of an error.
            $vars['noPackage'] = \Zinn\WHMCS\NoPackageNotice::sentence($language);
        }
        return ['templatefile' => 'clientarea', 'vars' => $vars];
    }
    try {
        $row = Client::fromParams($params)->get('/v1/reseller/services/' . rawurlencode($site), []);
    } catch (Throwable $e) {
        return ['templatefile' => 'clientarea', 'vars' => ['t' => $t, 'error' => \Zinn\WHMCS\ClientAreaLang::clientError($params, 'ClientArea', $e->getMessage())]];
    }
    $status = (string) ($row['status'] ?? '');
    return [
        'templatefile' => 'clientarea',
        'vars' => zinn_clientRegionVars($params, $site) + [
            'serviceId' => (int) ($params['serviceid'] ?? 0),
            't' => $t,
            'domain' => (string) ($row['primary_domain'] ?? ''),
            'status' => $status,
            'statusLabel' => \Zinn\WHMCS\ClientAreaLang::status($t, $status),
            'plan' => (string) ($row['plan_name'] ?? ''),
            'held' => !empty($row['held_by_reseller']),
            'pendingDeletionAt' => $row['pending_deletion_at'] ?? null,
            'cdnLabel' => zinn_clientCdnLabel($params, $site, $t),
        ] + zinn_clientPanelVars($params, $site, $t),
    ];
}

/**
 * P7-231: "On" or "Off: <why>" in the client's language, or '' (row hidden) when the
 * state cannot be read: the client is never told "off" on the strength of a failed read.
 *
 * @param array<string,mixed>  $params WHMCS module parameters.
 * @param string               $site   Zinn site id.
 * @param array<string,string> $t      The client's strings.
 */
function zinn_clientCdnLabel(array $params, string $site, array $t, ?Client $client = null): string
{
    try {
        $state = zinn_cdnState($client ?? Client::fromParams($params), $site);
    } catch (Throwable $e) {
        return '';
    }
    if ($state['on']) {
        return $t['cdn.on'] ?? 'On';
    }
    return ($t['cdn.off'] ?? 'Off') . ': '
        . ($t['cdn.reason.' . $state['reason']] ?? ($t['cdn.reason.unknown'] ?? ''));
}

/**
 * Single sign-on: hand the client a one-time link into their panel.
 *
 * ⛔ Minted HERE, when the button is clicked, and never rendered into the page. The link is
 * single-use and short-lived, so putting it in the client-area HTML would burn it on a page
 * view and leave it in every cache and log between us and the browser.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @param Client|null         $client Injected in tests; built from $params otherwise.
 * @return array<string,mixed>
 */
function zinn_ServiceSingleSignOn(array $params, ?Client $client = null): array
{
    try {
        $site = zinn_requireSiteId($params);
        $response = ($client ?? Client::fromParams($params))->post(
            '/v1/reseller/services/' . rawurlencode($site) . '/sso',
            zinn_ssoClientBody($params)
        );
        if (empty($response['url'])) {
            return ['success' => false, 'errorMsg' => 'No sign-in link was returned.'];
        }
        return ['success' => true, 'redirectTo' => (string) $response['url']];
    } catch (Throwable $e) {
        return ['success' => false, 'errorMsg' => \Zinn\WHMCS\ClientAreaLang::clientError($params, 'SingleSignOn', $e->getMessage())];
    }
}

/**
 * The billing client's own details for a sign-on (just-in-time sign-in, PLAN-P7B r108).
 *
 * The platform creates the client's account from this email the first time they open their
 * panel, when nobody is in the client account yet; it sends no email. Reused afterwards.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_ssoClientBody(array $params): array
{
    $email = trim((string) ($params['clientsdetails']['email'] ?? ''));
    if ($email === '') {
        return [];
    }
    $name = trim(
        ((string) ($params['clientsdetails']['firstname'] ?? '')) . ' '
        . ((string) ($params['clientsdetails']['lastname'] ?? ''))
    );
    return ['client_email' => $email, 'client_name' => $name];
}

/**
 * "Test connection" on the server entry — real calls, not a field check (P7-212).
 *
 * It asks two questions and answers both plainly: will an order work (the programme's
 * `can_sell`, with the reason when it cannot), and does this API key hold every
 * permission the module uses (its own permissions from `GET /v1/api-keys/current`,
 * compared with `api-permissions.json` shipped beside this file). Reading only `status`
 * said "connected" to a key that lacked `org.create`, and the first paid order failed.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinn_TestConnection(array $params): array
{
    try {
        $client = Client::fromParams($params);
        $program = $client->get('/v1/reseller/program', []);
        $key = $client->get('/v1/api-keys/current', []);
        $verdict = zinn_connectionVerdict($program, $key, zinn_neededPermissions());
        // P7-225: WHMCS shows only a failure's text, so the update line rides a failure.
        $notice = Client::updateNotice(Client::MODULE_VERSION, $client->latestVersion());
        if (!$verdict['success'] && $notice !== '') {
            $verdict['error'] .= ' ' . $notice;
        }
        return $verdict;
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * The permissions this module uses, read from `api-permissions.json` (the ONE list, P7-206).
 *
 * @param string $file Path to the list; defaults to the copy shipped beside this file.
 * @return list<string>|null Null when the list is missing or unreadable.
 */
function zinn_neededPermissions(string $file = ''): ?array
{
    $file = $file !== '' ? $file : __DIR__ . '/api-permissions.json';
    if (!is_file($file)) {
        return null;
    }
    $listing = json_decode((string) file_get_contents($file), true);
    if (!is_array($listing) || !isset($listing['calls']) || !is_array($listing['calls'])) {
        return null;
    }
    $needed = [];
    foreach ($listing['calls'] as $call) {
        foreach ((array) ($call['needs'] ?? []) as $permission) {
            $needed[(string) $permission] = true;
        }
    }
    $names = array_keys($needed);
    sort($names);
    return $names;
}

/**
 * The connection test's answer, from what the platform said.
 *
 * @param array<string,mixed> $program `GET /v1/reseller/program`.
 * @param array<string,mixed> $key     `GET /v1/api-keys/current`.
 * @param list<string>|null   $needed  The module's permission list, or null if missing.
 * @return array{success:bool,error:string}
 */
function zinn_connectionVerdict(array $program, array $key, ?array $needed): array
{
    $problems = [];
    if (empty($program['can_sell'])) {
        $problems[] = zinn_cannotSellReason($program);
    }
    // P7-212: an active programme with no reseller plan has `can_sell` true, and its first
    // order is refused "This organization has no hosting plan". Absent (older API): not judged.
    if (($program['has_hosting_plan'] ?? null) === false) {
        $problems[] = ZINN_NO_PLAN_PROBLEM;
    }
    if ($needed === null) {
        $problems[] = 'The module\'s permission list (api-permissions.json) is missing from its folder,'
            . ' so the key\'s permissions could not be checked. Re-upload the module.';
    } else {
        $missing = array_values(array_diff($needed, array_map('strval', (array) ($key['scopes'] ?? []))));
        if ($missing !== []) {
            $problems[] = 'This API key is missing ' . count($missing) . ' permission'
                . (count($missing) === 1 ? '' : 's') . ' the module uses: ' . implode(', ', $missing)
                . '. Create a key that has them in your Zinn dashboard (Settings, API keys).';
        }
    }
    if ($problems === []) {
        return ['success' => true, 'error' => ''];
    }
    return ['success' => false, 'error' => 'Connected, but orders will fail. ' . implode(' ', $problems)];
}

/**
 * Why a programme cannot sell, in words the reseller can act on.
 *
 * @param array<string,mixed> $program `GET /v1/reseller/program`.
 * @return string
 */
function zinn_cannotSellReason(array $program): string
{
    $status = (string) ($program['status'] ?? '');
    $reason = (string) ($program['pending_reason'] ?? '');
    $why = [
        'email_unverified' => 'Confirm your e-mail address in your Zinn dashboard.',
        'org_inactive' => 'Your Zinn account is not active.',
        'not_top_level' => 'This key belongs to an account that sits under another reseller;'
            . ' use a key from your own top-level account.',
    ];
    $text = 'Your reseller programme is "' . $status . '", so it cannot sell yet.';
    if (isset($why[$reason])) {
        $text .= ' ' . $why[$reason];
    } elseif ($status === 'suspended') {
        $text .= ' Contact Zinn support.';
    }
    return $text;
}

/**
 * Resolve — or create — the Zinn client organisation for this WHMCS client.
 *
 * ⛔ Keyed on the WHMCS **client** id, not the service id: a client's second order must land
 * in the account they already have. Keying on the service would give one customer three
 * unrelated accounts and three separate panels.
 *
 * @param Client              $client The API client.
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_clientOrg(Client $client, array $params): string
{
    $clientId = (int) ($params['clientsdetails']['userid'] ?? 0);
    $existing = zinn_orgIdFor($clientId);
    if ($existing !== '') {
        return $existing;
    }

    $name = trim((string) ($params['clientsdetails']['companyname'] ?? ''));
    if ($name === '') {
        $name = trim(
            ($params['clientsdetails']['firstname'] ?? '') . ' ' . ($params['clientsdetails']['lastname'] ?? '')
        );
    }
    if ($name === '') {
        $name = (string) ($params['clientsdetails']['email'] ?? 'Client');
    }

    $org = $client->post('/v1/orgs', [
        'type' => 'customer',
        'name' => $name,
    ], 'whmcs-org-' . $clientId);

    if (empty($org['id'])) {
        throw new RuntimeException('The hosting platform did not return a client account.');
    }
    zinn_storeOrgId($clientId, (string) $org['id']);
    return (string) $org['id'];
}

/**
 * The Zinn site id stored against this WHMCS service.
 *
 * ⛔ Stored in `tblhosting.username`, which is WHMCS's own per-service field for exactly
 * this — a module's handle on the remote account. It is the field WHMCS itself passes back
 * as `$params['username']` on every subsequent call, so a service provisioned by this
 * module is self-describing rather than depending on a table that could be lost in a
 * restore.
 *
 * ⛔⛔ AND WHMCS PUTS ITS OWN VALUE THERE FIRST, WHICH IS WHY THIS IS A SHAPE TEST AND NOT
 * `!== ''` (D18630, measured inside WHMCS 9.0.7 on 2026-09-02). Before dispatching
 * `_CreateAccount` for a product that requires a server, WHMCS generates a username and a
 * password from the client's details and writes them to `tblhosting` — so the very first
 * create arrives with `$params['username'] = 'whmcstes'`, an emptiness test says *already
 * provisioned*, `zinn_CreateAccount` returns `success` without calling the platform at all,
 * and WHMCS marks the service **Active**. The reseller bills their client, no site exists,
 * and nothing at either end reports it.
 *
 * ⭐ Nothing outside a real WHMCS could see this. `PanelStubs.php` reaches every line of
 * every entry point, and its fixture says `'username' => ''` — which is what a WHMCS
 * `$params` looks like to whoever writes one by hand, and what it never looks like on the
 * call that matters. The test was a third expression of the author's intent (§2.24).
 *
 * ⭐ A Zinn site id is a UUID and a WHMCS-generated username is eight alphanumerics, so the
 * two are separable by shape with nothing to keep in sync. This deliberately does NOT move
 * the mapping into a module table: the self-describing property above is worth keeping, and
 * a second table is a second thing a restore can lose.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_storedSiteId(array $params): string
{
    $value = trim((string) ($params['username'] ?? ''));
    return zinn_isSiteId($value) ? $value : '';
}

/**
 * Whether a value is a Zinn site id rather than something the panel put there.
 *
 * ⛔ Every id the platform issues is a UUID (`uuid7`), and every panel-generated username is
 * a short alphanumeric handle. The test is on the id's own format, so it needs no list of
 * what panels generate and cannot rot as they change.
 *
 * @param string $value Candidate value.
 * @return bool
 */
function zinn_isSiteId(string $value): bool
{
    return (bool) preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $value
    );
}

/**
 * The site id, or an exception naming what to do about it.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_requireSiteId(array $params): string
{
    $site = zinn_storedSiteId($params);
    if ($site === '') {
        throw new RuntimeException(
            'This service has no Zinn site recorded against it. Create the account first.'
        );
    }
    return $site;
}

/**
 * Record the Zinn site id against the WHMCS service.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @param string              $siteId Zinn site id.
 * @return void
 */
function zinn_storeSiteId(array $params, string $siteId): void
{
    Capsule::table('tblhosting')
        ->where('id', (int) $params['serviceid'])
        ->update(['username' => $siteId]);
}

/**
 * Forget the Zinn site id recorded against this WHMCS service.
 *
 * ⛔ Called when the site it names no longer exists. The module's whole memory of a service
 * is this one field, and a stale value in it is indistinguishable from a live one — which is
 * the shape of both D18630 and D18632.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return void
 */
function zinn_forgetSiteId(array $params): void
{
    Capsule::table('tblhosting')
        ->where('id', (int) $params['serviceid'])
        ->update(['username' => '']);
}

/**
 * The Zinn organisation id for a WHMCS client, or an empty string.
 *
 * @param int $clientId WHMCS client id.
 * @return string
 */
function zinn_orgIdFor(int $clientId): string
{
    zinn_ensureMappingTable();
    $row = Capsule::table('mod_zinn_clients')->where('client_id', $clientId)->first();
    return $row === null ? '' : (string) $row->org_id;
}

/**
 * Record the Zinn organisation id for a WHMCS client.
 *
 * @param int    $clientId WHMCS client id.
 * @param string $orgId    Zinn organisation id.
 * @return void
 */
function zinn_storeOrgId(int $clientId, string $orgId): void
{
    zinn_ensureMappingTable();
    Capsule::table('mod_zinn_clients')->updateOrInsert(
        ['client_id' => $clientId],
        ['org_id' => $orgId]
    );
}

/**
 * Create the client-mapping table on first use.
 *
 * @return void
 */
function zinn_ensureMappingTable(): void
{
    if (Capsule::schema()->hasTable('mod_zinn_clients')) {
        return;
    }
    Capsule::schema()->create('mod_zinn_clients', function ($table) {
        $table->integer('client_id')->primary();
        $table->string('org_id', 64);
    });
}

/**
 * Put the client organisation on the plan this product sells, and return its subscription.
 *
 * ⛔⛔ THE STEP WHOSE ABSENCE MEANT ZINN INVOICED THE RESELLER NOTHING (D17700, measured on
 * production 2026-09-01 with a control). A client organisation this module has just created
 * holds no subscription, and `POST /v1/sites` has no plan field — so every service ordered
 * through this module landed with no plan: no wholesale line, no entitlements, no quota on
 * the box, and nothing for an upgrade to move. Every part of that is silent.
 *
 * ⚖️ Owner ruling 2026-09-01 on a client's SECOND service, and the engine enforces it: the
 * same plan is a no-op (the plan's own site allowance covers the extra site), a different
 * plan is refused rather than superseding — because superseding would bill for one plan
 * while the client ran two services.
 *
 * ⛔ A missing plan code is refused here rather than defaulted. There is no safe default:
 * any guess provisions hosting on a plan the reseller did not choose and may not have
 * priced, and the wrong guess is invisible until a statement arrives.
 *
 * @param Client              $client The API client.
 * @param string              $orgId  The client organisation id.
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string The subscription id to record the site against.
 */
function zinn_clientPlan(Client $client, string $orgId, array $params): string
{
    $planCode = trim((string) ($params['configoption5'] ?? ''));
    if ($planCode === '') {
        throw new RuntimeException(
            'This product has no Zinn package, so the order was not provisioned. Set '
            . '"Package" on the product\'s Module Settings tab to one of the packages from '
            . 'GET /v1/reseller/prices. A client with no package can create nothing: they '
            . 'would see "your provider has not set up a plan for you yet".'
        );
    }
    // ⚖️ P7-211 [A241]: no interval. Hosting is in the reseller's flat fee; a stale
    // configoption6 left on an old product is ignored, never sent.
    $plan = $client->post(
        '/v1/reseller/clients/' . rawurlencode($orgId) . '/plan',
        ['plan_code' => $planCode],
        'whmcs-plan-' . $orgId . '-' . $planCode
    );
    $subscriptionId = trim((string) ($plan['subscription_id'] ?? ''));
    if ($subscriptionId === '') {
        throw new RuntimeException(
            'The hosting platform did not return a subscription for plan "' . $planCode
            . '", so nothing was provisioned.'
        );
    }
    return $subscriptionId;
}

/**
 * Upgrade or downgrade — WHMCS's own "Change Package" on an existing service.
 *
 * ⛔⛔ WHMCS HANDS US THE **NEW** PRODUCT'S CONFIGURATION AND NOTHING ABOUT THE OLD ONE, so
 * "what changed" cannot be computed from `$params`. Every field is therefore compared
 * against the PLATFORM's current state, read back first. That is one extra GET on a path a
 * reseller uses rarely, and it buys the only comparison that cannot be wrong — a diff
 * against remembered state would silently re-apply a value a support agent had changed by
 * hand in between.
 *
 * ⛔ The customer is NOT charged by us. WHMCS has already taken the reseller's own money
 * from their client and computed its own proration; the platform moves the entitlements and
 * puts the new plan on the reseller's next wholesale statement. A second charge here would
 * bill one upgrade twice, to two different people.
 *
 * ⛔ The package is moved BEFORE the PHP version. A package change can fail on a downgrade
 * guard, and a PHP switch applied first would leave the service on a runtime the plan it is
 * still on may not offer — a partial change that reads as success.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string 'success' or an error message.
 */
function zinn_ChangePackage(array $params): string
{
    try {
        // ⛔ RS-4-02: an SEO/AI product addon never suspends, unsuspends, re-plans or renews
        // the parent site; WHMCS bills the addon, termination stops the product.
        if (zinn_extraCode($params) !== '') {
            return 'success';
        }
        $site = zinn_requireSiteId($params);
        $client = Client::fromParams($params);
        $path = '/v1/reseller/services/' . rawurlencode($site);

        $changed = [];
        $planCode = trim((string) ($params['configoption5'] ?? ''));
        if ($planCode !== '') {
            $current = $client->get($path . '/package', []);
            if (trim((string) ($current['current_plan_code'] ?? '')) !== $planCode) {
                $client->post($path . '/package', ['plan_code' => $planCode]);
                $changed[] = 'package';
            }
        }

        $phpVersion = trim((string) ($params['configoption4'] ?? ''));
        if ($phpVersion !== '') {
            $live = $client->get('/v1/sites/' . rawurlencode($site) . '/php-version', []);
            if (trim((string) ($live['php_version'] ?? '')) !== $phpVersion) {
                $client->put(
                    '/v1/sites/' . rawurlencode($site) . '/php-version',
                    ['php_version' => $phpVersion]
                );
                $changed[] = 'PHP version';
            }
        }

        if ($changed === []) {
            // ⛔ Success, not an error. WHMCS calls this on every product change including
            // ones that touch nothing this module owns (a price edit, a billing-cycle
            // change). Reporting failure would leave those stuck in the admin queue for ever.
            return 'success';
        }
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * Set the WordPress administrator's password — WHMCS's "Change Password" box.
 *
 * ⛔⛔ THIS DELIBERATELY DOES NOT EXIST FOR NON-WORDPRESS STACKS, and the refusal names why.
 * Zinn hosting has no single "service password": the client reaches their panel by
 * single sign-on, and a `php` or `static` site has no application account to change. WHMCS
 * hides the box entirely when a module has no `_ChangePassword`, so the alternative to this
 * function is not "a worse experience" — it is no box at all, which is right for a stack
 * with no password and wrong for WordPress, where it is the commonest support request a
 * reseller gets.
 *
 * ⛔ The **administrator** is resolved from the platform, never assumed to be user 1. A
 * WordPress install migrated in from elsewhere routinely has a different id, and setting the
 * password of whichever account happens to be first would hand the client someone else's
 * credentials.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string 'success' or an error message.
 */
function zinn_ChangePassword(array $params): string
{
    try {
        $site = zinn_requireSiteId($params);
        $password = (string) ($params['password'] ?? '');
        if ($password === '') {
            return 'No new password was supplied, so nothing was changed.';
        }
        $client = Client::fromParams($params);
        $base = '/v1/sites/' . rawurlencode($site);

        $users = $client->get($base . '/wordpress/users', []);
        $administrator = null;
        foreach (($users['data'] ?? []) as $user) {
            $roles = $user['roles'] ?? [];
            if (is_array($roles) && in_array('administrator', $roles, true)) {
                $administrator = $user;
                break;
            }
        }
        if ($administrator === null) {
            return \Zinn\WHMCS\ClientAreaLang::strings(\Zinn\WHMCS\ClientAreaLang::language($params))['noAdminPassword'];
        }
        $client->put(
            $base . '/wordpress/users/' . rawurlencode((string) $administrator['id']) . '/password',
            ['password' => $password]
        );
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * Renewal — WHMCS calls this each time a renewal invoice is paid.
 *
 * ⛔⛔ A DELIBERATE NO-OP, AND IT MUST EXIST RATHER THAN BE ABSENT. Zinn hosting is
 * continuous: nothing expires, so there is no remote term to extend. But WHMCS treats a
 * missing `_Renew` and a failing one differently from a succeeding one, and a reseller
 * watching their service list needs renewals to settle rather than sit. Returning success
 * from a function that does nothing is the honest answer here; doing nothing *silently*,
 * with no function at all, leaves the reseller unable to tell the two apart.
 *
 * ⭐ What the renewal actually pays for reaches us through the reseller's wholesale
 * statement, which is built from the client's live subscription — not from this call.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_Renew(array $params): string
{
    try {
        // ⛔ RS-4-02: an SEO/AI product addon never suspends, unsuspends, re-plans or renews
        // the parent site; WHMCS bills the addon, termination stops the product.
        if (zinn_extraCode($params) !== '') {
            return 'success';
        }
        // Read the service back so a renewal on a terminated or unknown service is reported
        // rather than silently accepted — a renewal that "succeeds" against nothing is how a
        // reseller keeps billing a client for hosting that no longer exists.
        $site = zinn_requireSiteId($params);
        Client::fromParams($params)->get('/v1/reseller/services/' . rawurlencode($site), []);
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * The buttons a reseller's ADMIN sees on the service.
 *
 * @return array<string,string>
 */
function zinn_AdminCustomButtonArray(): array
{
    return [
        'Sync Usage Now' => 'adminSyncUsage',
        'Purge Cache' => 'adminPurgeCache',
        'Take Backup' => 'adminBackup',
    ];
}

/**
 * The buttons the reseller's CLIENT sees in their client area.
 *
 * ⛔ A strict subset of the admin set, and the omission is the point: taking a backup and
 * purging a cache are safe for a client to do to their own site, and nothing here can change
 * what they are entitled to or what they are billed. Anything that moves money or
 * entitlements belongs on the admin list only.
 *
 * @return array<string,string>
 */
function zinn_ClientAreaCustomButtonArray(): array
{
    // P7-223: WHMCS draws the KEY as the button label, so it is in the client's language.
    // The VALUE is the function name WHMCS authorises and calls, and never changes.
    $t = \Zinn\WHMCS\ClientAreaLang::strings(\Zinn\WHMCS\ClientAreaLang::language());
    return [
        $t['purgeCache'] => 'clientPurgeCache',
        $t['takeBackup'] => 'clientBackup',
    ];
}

/**
 * Functions a client may invoke that are NOT rendered as buttons.
 *
 * ⛔ WHMCS authorises client-area module calls against this list, so a function absent from
 * it is refused however it is reached. It therefore has to name the button functions too —
 * `_ClientAreaCustomButtonArray` decides what is *drawn*, this decides what may *run*, and
 * a function in the first but not the second is a button that always fails.
 *
 * @return array<string,string>
 */
function zinn_ClientAreaAllowedFunctions(): array
{
    // P7-230: the region move is a FORM in the client-area panel (it carries the city), not a
    // drawn button, so it is allowed here and not listed above. It refuses itself unless the
    // product's "Clients may move region" is on (zinn_clientMoveRegion).
    // P7-221: the backup and certificate panels are forms too (they carry a backup id or sit
    // beside the certificate row), and each refuses itself when its panel is off.
    return zinn_ClientAreaCustomButtonArray() + [
        'moveRegion' => 'clientMoveRegion',
        'restoreBackup' => 'clientRestoreBackup',
        'downloadBackup' => 'clientDownloadBackup',
        'reissueCertificate' => 'clientReissueCertificate',
    ];
}

/** P7-230: the product slot that lets a client move their own site's region. */
const ZINN_CLIENT_MOVE_SLOT = 'configoption12';

/**
 * P7-230: whether this product lets the client move their own site to another region.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 */
function zinn_clientsMayMoveRegion(array $params): bool
{
    return zinn_isYes((string) ($params[ZINN_CLIENT_MOVE_SLOT] ?? ''));
}

/**
 * P7-230: city names for region codes, from the public catalogue. A failed read falls back
 * to the codes themselves (never an error: a label is not worth refusing a page for).
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string> code => "City (CC)".
 */
function zinn_regionNames(array $params, ?Client $client = null): array
{
    try {
        $names = zinn_LoaderRegions($params, $client);
    } catch (Throwable $e) {
        return [];
    }
    unset($names['']);
    return $names;
}

/**
 * P7-230: what the NEXT move of this site costs the reseller, in plain words, BEFORE the
 * click (Q055 [A208]: one free move per site every 12 months, then the move fee at the
 * reseller's wholesale price on its statement; the client is never charged).
 *
 * @param array<string,mixed> $fee `fee` from `GET /v1/sites/{id}/region-move`.
 */
function zinn_regionMoveFeeLine(array $fee): string
{
    if (!empty($fee['free'])) {
        return 'Free: the first move of this site in 12 months.';
    }
    $amount = $fee['reseller_amount_minor'] ?? null;
    $currency = (string) ($fee['reseller_currency'] ?? '');
    if (($fee['payer'] ?? '') === 'reseller') {
        $what = is_int($amount) && $currency !== ''
            ? zinn_minor($amount, $currency)
            : 'the region-move fee at your wholesale price';
        return 'Adds ' . $what . ' to your Zinn statement. Your client is not charged.';
    }
    $amount = $fee['amount_minor'] ?? null;
    $currency = (string) ($fee['currency'] ?? '');
    return is_int($amount) && $currency !== ''
        ? 'Charged to the site\'s account: ' . zinn_minor($amount, $currency) . '.'
        : 'Charged at the region-move price.';
}

/**
 * P7-230: why a move cannot start now, in plain words; '' when it can.
 *
 * @param array<string,mixed> $state `GET /v1/sites/{id}/region-move`.
 */
function zinn_regionMoveBlocked(array $state): string
{
    $reason = (string) ($state['blocked_reason'] ?? '');
    $sentences = [
        'no_region_choice' => 'This site has no region choice: Footprint-Free sites have none, '
            . 'and Magento and other single-region plans run in one region only.',
        'move_in_progress' => 'A move of this site is already in progress.',
        'not_offered' => 'Region moves are not offered on your account yet.',
    ];
    if ($reason === '') {
        return '';
    }
    return $sentences[$reason] ?? ('A move cannot start now (' . $reason . ').');
}

/**
 * P7-230: the cities this site can move to now, code => label.
 *
 * @param array<string,mixed>  $state `GET /v1/sites/{id}/region-move`.
 * @param array<string,string> $names code => label.
 * @return array<string,string>
 */
function zinn_regionMoveTargets(array $state, array $names): array
{
    $out = [];
    foreach ((array) ($state['regions'] ?? []) as $row) {
        $code = strtolower(trim((string) ($row['code'] ?? '')));
        if ($code === '' || empty($row['available'])) {
            continue;
        }
        $country = strtoupper(trim((string) ($row['country'] ?? '')));
        $out[$code] = $names[$code] ?? ($country !== '' ? $code . ' (' . $country . ')' : $code);
    }
    return $out;
}

/**
 * P7-230: start a move of this service's site to `$region`. The engine checks the city, the
 * free move and the payer again; a refusal comes back as its plain sentence.
 *
 * ⛔ The Idempotency-Key names the service, both cities and the hour: a double click (or a
 * WHMCS retry) cannot start or bill a second move; a deliberate move later is a new key.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed> The move the engine started.
 */
function zinn_startRegionMove(array $params, string $region, ?Client $client = null): array
{
    $site = zinn_requireSiteId($params);
    $region = strtolower(trim($region));
    if ($region === '' || !preg_match('/^[a-z0-9-]{1,32}$/', $region)) {
        throw new RuntimeException('Choose a region to move to.');
    }
    $client = $client ?? Client::fromParams($params);
    $state = $client->get('/v1/sites/' . rawurlencode($site) . '/region-move', []);
    $blocked = zinn_regionMoveBlocked($state);
    if ($blocked !== '') {
        throw new RuntimeException($blocked);
    }
    if (!array_key_exists($region, zinn_regionMoveTargets($state, []))) {
        throw new RuntimeException('That region cannot take this site now; choose another.');
    }
    $from = strtolower((string) ($state['current_region'] ?? ''));
    return $client->post(
        '/v1/sites/' . rawurlencode($site) . '/region-move',
        ['region' => $region],
        'whmcs-region-move-' . $site . '-' . $from . '-' . $region . '-' . gmdate('YmdH')
    );
}

/**
 * P7-230: the admin's "Region" rows on the service tab: where the site is, a move in
 * flight, and the "Move to" picker with what the move will cost stated beside it.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string> label => HTML.
 */
function zinn_regionMoveAdminFields(array $params, string $site, Client $client): array
{
    try {
        $state = $client->get('/v1/sites/' . rawurlencode($site) . '/region-move', []);
    } catch (Throwable $e) {
        return ['Region' => 'Could not be read: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES)];
    }
    $names = zinn_regionNames($params, $client);
    $here = strtolower((string) ($state['current_region'] ?? ''));
    $fields = ['Region' => htmlspecialchars($names[$here] ?? ($here !== '' ? $here : 'unknown'), ENT_QUOTES)];
    $move = $state['active_move'] ?? null;
    if (is_array($move)) {
        $to = strtolower((string) ($move['target_region'] ?? ''));
        $fields['Region move'] = htmlspecialchars(
            'Moving to ' . ($names[$to] ?? $to) . ' (' . (string) ($move['status'] ?? '') . ', step '
            . (int) ($move['steps_done'] ?? 0) . ' of ' . (int) ($move['steps_total'] ?? 0) . ').',
            ENT_QUOTES
        );
    }
    $blocked = zinn_regionMoveBlocked($state);
    $targets = zinn_regionMoveTargets($state, $names);
    if ($blocked !== '' || $targets === []) {
        $fields['Move to'] = htmlspecialchars(
            $blocked !== '' ? $blocked : 'No other region can take this site now.',
            ENT_QUOTES
        );
        return $fields;
    }
    $select = '<select name="zinn_move_region" class="form-control select-inline">'
        . '<option value="">' . htmlspecialchars('Do not move', ENT_QUOTES) . '</option>';
    foreach ($targets as $code => $label) {
        $select .= '<option value="' . htmlspecialchars($code, ENT_QUOTES) . '">'
            . htmlspecialchars($label, ENT_QUOTES) . '</option>';
    }
    $select .= '</select> ';
    $fields['Move to'] = $select . htmlspecialchars(
        zinn_regionMoveFeeLine((array) ($state['fee'] ?? []))
        . ' Choose a region and Save Changes to start the move; the site keeps serving.',
        ENT_QUOTES
    );
    return $fields;
}

/**
 * P7-230: the client-area "Move region" form, posted with the city the client chose.
 *
 * Refused unless the product's "Clients may move region" is on. The client never sees a
 * price: a client of a reseller is never charged for a move, the reseller is billed at
 * wholesale (which the reseller accepted by switching this on).
 *
 * @param array<string,mixed>      $params WHMCS module parameters.
 * @param array<string,mixed>|null $post   The posted form (tests), else `$_POST`.
 * @return string 'success' or a plain sentence in the client's language.
 */
function zinn_clientMoveRegion(array $params, ?Client $client = null, ?array $post = null): string
{
    $t = \Zinn\WHMCS\ClientAreaLang::strings(\Zinn\WHMCS\ClientAreaLang::language($params));
    if (!zinn_clientsMayMoveRegion($params)) {
        return $t['regionMoveOff'];
    }
    $post = $post ?? $_POST;
    try {
        zinn_startRegionMove($params, (string) ($post['zinn_region'] ?? ''), $client);
        return 'success';
    } catch (Throwable $e) {
        return \Zinn\WHMCS\ClientAreaLang::clientError($params, 'MoveRegion', $e->getMessage());
    }
}

/**
 * P7-230: the client-area region rows: where the site is, and (when the product allows it)
 * the cities it can move to now. Empty when the state cannot be read: the panel then simply
 * has no region row.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array{regionLabel:string,moving:bool,moveTargets:array<string,string>}
 */
function zinn_clientRegionVars(array $params, string $site, ?Client $client = null): array
{
    $none = ['regionLabel' => '', 'moving' => false, 'moveTargets' => []];
    try {
        $client = $client ?? Client::fromParams($params);
        $state = $client->get('/v1/sites/' . rawurlencode($site) . '/region-move', []);
    } catch (Throwable $e) {
        return $none;
    }
    $names = zinn_regionNames($params, $client);
    $here = strtolower((string) ($state['current_region'] ?? ''));
    $targets = zinn_clientsMayMoveRegion($params) && zinn_regionMoveBlocked($state) === ''
        ? zinn_regionMoveTargets($state, $names)
        : [];
    return [
        'regionLabel' => $here === '' ? '' : ($names[$here] ?? $here),
        'moving' => is_array($state['active_move'] ?? null),
        'moveTargets' => $targets,
    ];
}

/**
 * Refresh one service's usage on demand, from the admin area.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_adminSyncUsage(array $params): string
{
    try {
        $client = Client::fromParams($params);
        $site = zinn_requireSiteId($params);
        $row = $client->get('/v1/reseller/services/' . rawurlencode($site), []);
        zinn_recordUsage($client, ['site_id' => $site] + $row);
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * Clear the server-side cache in front of the client's site.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_adminPurgeCache(array $params, ?Client $client = null): string
{
    return zinn_purgeCache($params, $client);
}

/**
 * Clear the server-side cache — the client-area button.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_clientPurgeCache(array $params, ?Client $client = null): string
{
    // P7-224: the raw platform error goes to the admin's module log; the client reads a plain
    // sentence in their language, with no host or product name in it.
    $result = zinn_purgeCache($params, $client);
    return $result === 'success' ? $result : \Zinn\WHMCS\ClientAreaLang::clientError($params, 'PurgeCache', $result);
}

/**
 * The one implementation both cache buttons call.
 *
 * ⛔ One function rather than two identical bodies: two copies is two places for the path to
 * be wrong and only one of them would ever be fixed — the same argument `Client` records for
 * not letting each module function roll its own cURL.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_purgeCache(array $params, ?Client $client = null): string
{
    try {
        $site = zinn_requireSiteId($params);
        $client = $client ?: Client::fromParams($params);
        $client->post('/v1/sites/' . rawurlencode($site) . '/cache/purge', []);
        return 'success';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

/**
 * Take an on-demand backup — the admin button.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_adminBackup(array $params, ?Client $client = null): string
{
    return zinn_takeBackup($params, $client);
}

/**
 * Take an on-demand backup — the client-area button.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_clientBackup(array $params, ?Client $client = null): string
{
    // P7-224: as zinn_clientPurgeCache: raw error to the module log, a plain sentence to the client.
    $result = zinn_takeBackup($params, $client);
    return $result === 'success' ? $result : \Zinn\WHMCS\ClientAreaLang::clientError($params, 'Backup', $result);
}

/**
 * P7-221: the client-area panel data (backups, certificate) for the panels the product shows.
 *
 * ⛔ A panel whose read fails is HIDDEN (null), never drawn empty: "you have no backups" on
 * the strength of a failed read is the one answer that makes a client panic or give up.
 *
 * @param array<string,mixed>  $params WHMCS module parameters.
 * @param array<string,string> $t      The client's strings.
 * @return array{backups:array<int,array<string,mixed>>|null,ssl:array<string,mixed>|null}
 */
function zinn_clientPanelVars(array $params, string $site, array $t, ?Client $client = null): array
{
    $out = ['backups' => null, 'ssl' => null];
    $base = '/v1/sites/' . rawurlencode($site);
    try {
        $client = $client ?? Client::fromParams($params);
    } catch (Throwable $e) {
        return $out;
    }
    if (zinn_clientPanelOn($params, 'backups')) {
        try {
            $state = $client->get($base . '/backups', []);
            $out['backups'] = array_map('zinn_clientBackupRow', (array) ($state['backups'] ?? []));
        } catch (Throwable $e) {
            $out['backups'] = null;
        }
    }
    if (zinn_clientPanelOn($params, 'ssl')) {
        try {
            $cert = $client->get($base . '/certificate', []);
            $state = (string) ($cert['state'] ?? '');
            $out['ssl'] = [
                'state' => $state,
                'stateLabel' => $t['ssl.state.' . $state] ?? $state,
                'covered' => !empty($cert['covered']),
                'notAfter' => substr((string) ($cert['not_after'] ?? ''), 0, 10),
                // A re-issue already running is not offered again.
                'canReissue' => $state !== 'pending',
            ];
        } catch (Throwable $e) {
            $out['ssl'] = null;
        }
    }
    return $out;
}

/**
 * P7-221: one backup as the client-area row shows it.
 *
 * @param mixed $row One `SiteBackup`.
 * @return array<string,mixed>
 */
function zinn_clientBackupRow($row): array
{
    $row = (array) $row;
    $bytes = (int) ($row['size_bytes'] ?? 0);
    return [
        'id' => (string) ($row['id'] ?? ''),
        'takenAt' => substr(str_replace('T', ' ', (string) ($row['created_at'] ?? '')), 0, 16),
        'size' => $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB',
        'restorable' => !empty($row['restorable']),
    ];
}

/**
 * P7-221: a backup id the client posted, accepted only when the site's own list carries it
 * and it can be restored. A forged or stale id never reaches the platform.
 *
 * @param array<string,mixed> $post The posted form.
 */
function zinn_clientPostedBackup(Client $client, string $site, array $post): string
{
    $wanted = trim((string) ($post['zinn_backup'] ?? ''));
    $state = $client->get('/v1/sites/' . rawurlencode($site) . '/backups', []);
    foreach ((array) ($state['backups'] ?? []) as $row) {
        $row = (array) $row;
        if ($wanted !== '' && (string) ($row['id'] ?? '') === $wanted && !empty($row['restorable'])) {
            return $wanted;
        }
    }
    throw new RuntimeException('backup ' . $wanted . ' is not a restorable backup of site ' . $site);
}

/**
 * P7-221: the client-area "Restore" form. Puts the site back to one of its own backups.
 *
 * ⛔ Destructive, so it runs only with the posted "I understand" tick, only on a product whose
 * "Client area panels" shows backups, and only for a backup in this site's own list. The
 * idempotency key names the site, the backup and the hour, so a double click restores once.
 *
 * @param array<string,mixed>      $params WHMCS module parameters.
 * @param array<string,mixed>|null $post   The posted form (tests), else `$_POST`.
 * @return string 'success' or a plain sentence in the client's language.
 */
function zinn_clientRestoreBackup(array $params, ?Client $client = null, ?array $post = null): string
{
    $t = \Zinn\WHMCS\ClientAreaLang::strings(\Zinn\WHMCS\ClientAreaLang::language($params));
    if (!zinn_clientPanelOn($params, 'backups')) {
        return $t['panelOff'];
    }
    $post = $post ?? $_POST;
    if ((string) ($post['zinn_confirm'] ?? '') !== '1') {
        return $t['restoreConfirmNeeded'];
    }
    try {
        $site = zinn_requireSiteId($params);
        $client = $client ?? Client::fromParams($params);
        $backup = zinn_clientPostedBackup($client, $site, $post);
        $client->post(
            '/v1/sites/' . rawurlencode($site) . '/backups/restore',
            ['backup_id' => $backup],
            'whmcs-restore-' . $site . '-' . $backup . '-' . gmdate('YmdH')
        );
        return 'success';
    } catch (Throwable $e) {
        return \Zinn\WHMCS\ClientAreaLang::clientError($params, 'RestoreBackup', $e->getMessage());
    }
}

/**
 * P7-221: the client-area "Download" button. Mints the short-lived link on the click (never
 * rendered into the page beforehand, for the reason `_ServiceSingleSignOn` gives) and shows
 * it on a page of its own. An incremental backup's full archive is assembled first; the
 * client is told to try again in a minute instead of being shown an error.
 *
 * @param array<string,mixed>      $params WHMCS module parameters.
 * @param array<string,mixed>|null $post   The posted form (tests), else `$_POST`.
 * @return string|array<string,mixed> A sentence on refusal, else the download page.
 */
function zinn_clientDownloadBackup(array $params, ?Client $client = null, ?array $post = null)
{
    $t = \Zinn\WHMCS\ClientAreaLang::strings(\Zinn\WHMCS\ClientAreaLang::language($params));
    if (!zinn_clientPanelOn($params, 'backups')) {
        return $t['panelOff'];
    }
    $post = $post ?? $_POST;
    try {
        $site = zinn_requireSiteId($params);
        $client = $client ?? Client::fromParams($params);
        $backup = zinn_clientPostedBackup($client, $site, $post);
        $grant = $client->post(
            '/v1/sites/' . rawurlencode($site) . '/backups/' . rawurlencode($backup) . '/download',
            []
        );
    } catch (Throwable $e) {
        return \Zinn\WHMCS\ClientAreaLang::clientError($params, 'DownloadBackup', $e->getMessage());
    }
    $url = (string) ($grant['url'] ?? '');
    if (strpos($url, 'https://') !== 0) {
        return $t['downloadPreparing'];
    }
    return [
        'templatefile' => 'download',
        'vars' => ['t' => $t, 'url' => $url, 'serviceId' => (int) ($params['serviceid'] ?? 0)],
    ];
}

/**
 * P7-221: the client-area "Re-issue certificate" button: the same re-issue the platform's own
 * panel starts (find or issue a certificate covering the site, then install it; nothing is
 * revoked). Only on a product whose "Client area panels" shows ssl.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string 'success' or a plain sentence in the client's language.
 */
function zinn_clientReissueCertificate(array $params, ?Client $client = null): string
{
    $t = \Zinn\WHMCS\ClientAreaLang::strings(\Zinn\WHMCS\ClientAreaLang::language($params));
    if (!zinn_clientPanelOn($params, 'ssl')) {
        return $t['panelOff'];
    }
    try {
        $site = zinn_requireSiteId($params);
        $client = $client ?? Client::fromParams($params);
        $client->post('/v1/sites/' . rawurlencode($site) . '/certificate/reissue', [], 'whmcs-reissue-' . $site . '-' . gmdate('YmdH'));
        return 'success';
    } catch (Throwable $e) {
        return \Zinn\WHMCS\ClientAreaLang::clientError($params, 'ReissueCertificate', $e->getMessage());
    }
}

/**
 * The one implementation both backup buttons call.
 *
 * ⛔⛔ THE `?Client $client` ARGUMENT IS A TEST SEAM AND IS INERT IN PRODUCTION. WHMCS calls
 * every module function with exactly one argument, so this is always null in a real install
 * and the function builds its own client exactly as before. It exists because every entry
 * point otherwise begins `Client::fromParams($params)`, which reaches the network — and a
 * module whose entry points cannot be executed without a network is a module whose entry
 * points do not get executed at all. That is most of why three of these shipped unable to
 * provision anything while their suite was green (D17360, D17363).
 *
 * ⭐ An argument rather than a static override on purpose: static mutable state leaks
 * between tests, so one test's double silently answers another test's call and the second
 * test passes for the wrong reason.
 *
 * ⛔ A `409` means a backup is ALREADY RUNNING, and it is reported as success. Telling a
 * client their backup failed when one is in progress makes them press the button again,
 * which is the one thing that cannot help.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_takeBackup(array $params, ?Client $client = null): string
{
    try {
        $site = zinn_requireSiteId($params);
        $client = $client ?: Client::fromParams($params);
        $client->post('/v1/sites/' . rawurlencode($site) . '/backups', []);
        return 'success';
    } catch (Throwable $e) {
        if (strpos($e->getMessage(), 'already') !== false) {
            return 'success';
        }
        return $e->getMessage();
    }
}

/**
 * The link an ADMIN clicks to open the client's panel from the service page.
 *
 * ⛔⛔ A FORM THAT POSTS BACK TO WHMCS, NEVER A MINTED LINK. A sign-in ticket is single-use
 * and short-lived: rendering one into this page would burn it the moment the admin loaded
 * the service — before they clicked anything — and would leave a live credential in the page
 * source, the browser cache and every proxy in between. `_AdminSingleSignOn` mints it on the
 * click instead, which is exactly what that hook is for.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string HTML.
 */
function zinn_LoginLink(array $params): string
{
    if (zinn_storedSiteId($params) === '') {
        return '<span class="label label-default">Not provisioned yet</span>';
    }
    return '<a href="clientsservices.php?userid=' . (int) ($params['userid'] ?? 0)
        . '&id=' . (int) ($params['serviceid'] ?? 0)
        . '&modop=sso" class="btn btn-default btn-sm" target="_blank" rel="noopener">'
        . 'Open hosting panel</a>';
}

/**
 * Sign an ADMIN into the client's panel, minted at the moment of the click.
 *
 * ⛔ The same one-time grant the client's own button uses, and it is audit-logged against
 * the reseller rather than against the client — staff opening a customer's account is an
 * event somebody may need to account for months later.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinn_AdminSingleSignOn(array $params): array
{
    return zinn_ServiceSingleSignOn($params);
}

/**
 * What the reseller sees on the SERVER entry — a live answer, not a static label.
 *
 * ⛔ Deliberately does not print the API key, its length, or a masked form of it. A masked
 * credential on a page is still an oracle: it says the key is present and how long it is,
 * which is exactly what an attacker with admin read access wants to know first.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string HTML.
 */
function zinn_AdminLink(array $params): string
{
    $host = trim((string) ($params['serverhostname'] ?? '')) ?: 'api.clientsitepanel.com';
    return '<p>Zinn Digital&reg; hosting API at <strong>' . htmlspecialchars($host, ENT_QUOTES)
        . '</strong>. Put your reseller API key in the <em>Password</em> field above — it is '
        . 'stored encrypted by WHMCS. Use <em>Test Connection</em> to check it reaches your '
        . 'reseller programme.</p>';
}

/**
 * The extra rows on the admin's Service tab.
 *
 * ⛔⛔ A FAILED READ IS PRINTED, NOT SWALLOWED. This block is where an admin looks when a
 * client complains, so an empty panel on an API error is the single least useful thing it
 * could do — it reads as "nothing wrong here" at the exact moment something is.
 *
 * ⛔ Usage is rendered as "not measured" when null rather than as 0 B. A zero is a fact
 * about the site; a null is a fact about our reading of it, and an admin deciding whether a
 * client is over quota must not be shown the first when we mean the second.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_AdminServicesTabFields(array $params, ?Client $client = null): array
{
    $site = zinn_storedSiteId($params);
    if ($site === '') {
        return [
            'Zinn service' => 'Not provisioned yet.',
            'Zinn site id' => zinn_siteIdInput(''),
        ];
    }
    try {
        $row = ($client ?? Client::fromParams($params))->get(
            '/v1/reseller/services/' . rawurlencode($site),
            []
        );
    } catch (Throwable $e) {
        return ['Zinn service' => htmlspecialchars($e->getMessage(), ENT_QUOTES)];
    }
    $fields = [
        'Zinn site id' => zinn_siteIdInput($site),
        'Status' => htmlspecialchars(zinn_siteStatus($row['status'] ?? null)[1], ENT_QUOTES),
        'Plan' => htmlspecialchars((string) ($row['plan_name'] ?? 'none'), ENT_QUOTES),
        'Disk used' => zinn_humanBytes($row['disk_used_bytes'] ?? null),
        'Bandwidth used' => zinn_humanBytes($row['bandwidth_used_bytes'] ?? null),
        'Sites' => zinn_count($row['client_site_count'] ?? null),
        'Mailboxes' => zinn_count($row['mailbox_count'] ?? null),
        'CDN traffic' => zinn_humanBytes($row['cdn_traffic_bytes'] ?? null),
    ];
    if (!empty($row['held_by_reseller'])) {
        $fields['Hold'] = 'Suspended by you (releasable from the Unsuspend button).';
    } elseif (($row['status'] ?? '') === 'suspended') {
        // ⛔ The distinction matters and the admin cannot see it anywhere else: a suspension
        // our abuse desk placed is NOT releasable by a billing panel, and an admin pressing
        // Unsuspend on one gets a refusal they cannot act on unless they are told this.
        $fields['Hold'] = 'Suspended by Zinn (not releasable from WHMCS — contact support).';
    }
    if (!empty($row['pending_deletion_at'])) {
        $fields['Scheduled deletion'] = htmlspecialchars(
            (string) $row['pending_deletion_at'],
            ENT_QUOTES
        );
    }
    // P7-231 (Q079): CDN on or off, and why when off. A failed read says so; it never
    // reads as "off".
    try {
        $fields['CDN'] = htmlspecialchars(
            zinn_cdnLine(zinn_cdnState($client ?? Client::fromParams($params), $site)),
            ENT_QUOTES
        );
    } catch (Throwable $e) {
        $fields['CDN'] = 'Could not be read: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES);
    }
    // P7-230: the region, a move in flight, and the "Move to" picker with its charge stated.
    $fields += zinn_regionMoveAdminFields($params, $site, $client ?? Client::fromParams($params));
    $fields['Zinn module'] = zinn_moduleVersionField($client ?? Client::fromParams($params));
    return $fields;
}

/**
 * The running module release, and "a newer release is available" when there is one (P7-225).
 *
 * @param Client $client API client (its catalogue read never throws).
 * @return string HTML-escaped text.
 */
function zinn_moduleVersionField(Client $client): string
{
    $notice = Client::updateNotice(Client::MODULE_VERSION, $client->latestVersion());
    return htmlspecialchars(Client::MODULE_VERSION . ($notice === '' ? '' : ' — ' . $notice), ENT_QUOTES);
}

/**
 * The editable "Zinn site id" box on the admin service tab (P7-220).
 *
 * It is how an admin re-links a service whose id was lost or imported by hand. The value
 * is only ever stored by `zinn_AdminServicesTabFieldsSave`, which proves ownership first.
 *
 * @param string $site Current site id, or ''.
 * @return string HTML input.
 */
function zinn_siteIdInput(string $site): string
{
    return '<input type="text" name="zinn_site_id" class="form-control input-400" value="'
        . htmlspecialchars($site, ENT_QUOTES)
        . '" placeholder="00000000-0000-0000-0000-000000000000" />';
}

/**
 * A count for display. A null reading is "unknown", never 0.
 *
 * @param mixed $value Reading.
 * @return string
 */
function zinn_count($value): string
{
    if (is_int($value) || (is_string($value) && ctype_digit($value))) {
        return (string) (int) $value;
    }
    return 'unknown';
}

/**
 * Save the admin's edit of the "Zinn site id" box.
 *
 * ⛔ The id is stored ONLY after `GET /v1/reseller/services/<id>` answers for THIS reseller's
 * key. A typo, or another reseller's site, would otherwise become the service's one memory
 * of what it bills for, and every suspend, terminate and SSO would act on the wrong site.
 * WHMCS shows a thrown message to the admin and keeps the old value.
 *
 * @param array<string,mixed>      $params WHMCS module parameters.
 * @param Client|null              $client API client (tests).
 * @param array<string,mixed>|null $post   Submitted form (defaults to $_POST).
 * @return void
 */
function zinn_AdminServicesTabFieldsSave(array $params, ?Client $client = null, ?array $post = null): void
{
    $post = $post ?? $_POST;
    // P7-230: a city chosen in "Move to" starts the move on Save (its charge was stated
    // beside the picker). "Do not move" posts '' and does nothing.
    $move = trim((string) ($post['zinn_move_region'] ?? ''));
    if ($move !== '') {
        zinn_startRegionMove($params, $move, $client);
    }
    if (!array_key_exists('zinn_site_id', $post)) {
        return;
    }
    $value = strtolower(trim((string) $post['zinn_site_id']));
    if ($value === strtolower(zinn_storedSiteId($params))) {
        return;
    }
    if ($value === '') {
        throw new RuntimeException(
            'The Zinn site id cannot be cleared here. Terminate the service instead.'
        );
    }
    if (!zinn_isSiteId($value)) {
        throw new RuntimeException(
            'The Zinn site id must be a UUID, for example 01a2b3c4-0000-7000-8000-000000000000.'
        );
    }
    try {
        ($client ?? Client::fromParams($params))->get(
            '/v1/reseller/services/' . rawurlencode($value),
            []
        );
    } catch (Throwable $e) {
        throw new RuntimeException(
            'That site id was not saved: it is not a site your Zinn API key can manage ('
            . $e->getMessage() . ').'
        );
    }
    zinn_storeSiteId($params, $value);
}

/**
 * WHMCS 8 custom actions: the "Log in to hosting panel" button on the client's service page.
 *
 * Older WHMCS versions never call this; the class check keeps the file loadable there.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return mixed `\WHMCS\Module\Server\CustomActionCollection`, or [] without it.
 */
function zinn_CustomActions(array $params)
{
    $collection = '\WHMCS\Module\Server\CustomActionCollection';
    $action = '\WHMCS\Module\Server\CustomAction';
    if (!class_exists($collection) || !class_exists($action)) {
        return [];
    }
    // The label is in the client's language and never our name: a reseller's client must not
    // see "Zinn" on their service page (white-label; README: "neutral, unbranded").
    $t = \Zinn\WHMCS\ClientAreaLang::strings(\Zinn\WHMCS\ClientAreaLang::language($params));
    $actions = new $collection();
    $actions->add($action::factory(
        'zinn_sso',
        $t['panelLogin'],
        'zinn_ServiceSingleSignOn',
        [$params],
        [],
        zinn_storedSiteId($params) !== ''
    ));
    return $actions;
}

/**
 * Metrics WHMCS graphs and can bill overage on.
 *
 * ⛔ A null reading is OMITTED rather than sent as 0. WHMCS would draw the zero as a real
 * datapoint, so a day the platform could not be reached would appear on the reseller's graph
 * as a day the client used nothing — and on an overage-billed product, as a day they owed
 * nothing.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,array<string,mixed>>
 */
function zinn_MetricProvider(array $params, ?Client $client = null): array
{
    try {
        $site = zinn_requireSiteId($params);
        $client = $client ?: Client::fromParams($params);
        $row = $client->get(
            '/v1/reseller/services/' . rawurlencode($site),
            []
        );
    } catch (Throwable $e) {
        logActivity('Zinn metric provider failed: ' . $e->getMessage());
        return [];
    }
    $metrics = [];
    if (($row['disk_used_bytes'] ?? null) !== null) {
        $metrics['diskusage'] = [
            'value' => (int) $row['disk_used_bytes'],
            'unit' => 'B',
        ];
    }
    if (($row['bandwidth_used_bytes'] ?? null) !== null) {
        $metrics['bandwidth'] = [
            'value' => (int) $row['bandwidth_used_bytes'],
            'unit' => 'B',
        ];
    }
    // P7-220: exact counts from the platform's own rows; CDN traffic is null (omitted) when
    // the site has no CDN reading this month.
    foreach (['client_site_count' => 'sites', 'mailbox_count' => 'mailboxes'] as $field => $key) {
        if (($row[$field] ?? null) !== null) {
            $metrics[$key] = ['value' => (int) $row[$field], 'unit' => ''];
        }
    }
    if (($row['cdn_traffic_bytes'] ?? null) !== null) {
        $metrics['cdntraffic'] = [
            'value' => (int) $row['cdn_traffic_bytes'],
            'unit' => 'B',
        ];
    }
    return $metrics;
}

/**
 * Every site status the platform can return (`SiteStatus` in openapi/openapi.yaml), as the
 * word WHMCS's own Sync Accounts screen understands and the plain words an admin reads (P7-232).
 *
 * ⛔⛔ AN UNKNOWN STATUS IS NEVER "ACTIVE". Before this map, `ListAccounts` turned every value
 * except `suspended` into `Active`, so a quarantined, failed or half-deleted site was imported
 * as a healthy service. `integrations/tests/SiteStatusMapTest.php` reads the enum from the
 * spec and fails when it gains a value this map does not name.
 *
 * `restricted` and `quarantined` are holds our abuse desk places; like a Zinn suspension they
 * are not releasable from WHMCS, so they import as Suspended.
 *
 * @return array<string,array{0:string,1:string}> status => [WHMCS status, plain words]
 */
function zinn_siteStatusMap(): array
{
    return [
        'pending' => ['Pending', 'Being set up'],
        'provisioning' => ['Pending', 'Being set up'],
        'active' => ['Active', 'Active'],
        'restricted' => ['Suspended', 'Restricted by Zinn: still online, but mail, cron and changes'
            . ' are off while it is cleaned (contact support)'],
        'suspended' => ['Suspended', 'Suspended'],
        'quarantined' => ['Suspended', 'Offline: held by Zinn after a security finding (contact support)'],
        'failed' => ['Pending', 'Setup failed (contact support)'],
        'deleting' => ['Terminated', 'Being deleted'],
        'deleted' => ['Terminated', 'Deleted'],
    ];
}

/**
 * One site status as [WHMCS status, plain words]; an unknown one is Pending and says so.
 *
 * @param mixed $status The `status` field of a service row.
 * @return array{0:string,1:string}
 */
function zinn_siteStatus($status): array
{
    $status = is_string($status) ? $status : '';
    $map = zinn_siteStatusMap();
    if (isset($map[$status])) {
        return $map[$status];
    }
    $shown = $status === '' ? 'Unknown' : 'Unknown ("' . $status . '")';
    return ['Pending', $shown . ', see the Zinn® panel'];
}

/**
 * Every service this reseller has, so WHMCS can import services it does not know about.
 *
 * ⛔⛔ PAGINATED TO EXHAUSTION. The list endpoint is cursored, and reading only the first
 * page would present a reseller with a partial import that looks complete — they would tick
 * it, and every service past the first page would be left unmanaged with nothing reporting
 * why (§2.44: the truncated answer and the true answer are the same shape).
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,mixed>
 */
function zinn_ListAccounts(array $params, ?Client $client = null): array
{
    try {
        $client = $client ?: Client::fromParams($params);
        $accounts = [];
        $cursor = '';
        do {
            $query = $cursor === '' ? [] : ['cursor' => $cursor];
            $page = $client->get('/v1/reseller/services', $query);
            foreach (($page['data'] ?? []) as $row) {
                $accounts[] = [
                    'username' => (string) ($row['site_id'] ?? ''),
                    'domain' => (string) ($row['primary_domain'] ?? ''),
                    'product' => (string) ($row['plan_name'] ?? ''),
                    // ⛔ WHMCS's own vocabulary, not ours. It matches an imported account to
                    // a service by this word, and an unrecognised one is silently skipped.
                    'status' => zinn_siteStatus($row['status'] ?? null)[0],
                    // ⛔⛔ WHMCS'S OWN IMPORT SCREEN CRASHES WITHOUT THIS (D18638). Its
                    // `SyncItem::getCreated()` runs `Carbon::createFromFormat('Y-m-d H:i:s',
                    // $created)` with no null check, so a row that omits the key takes the
                    // whole **Sync Accounts** page to a 500 — a WHMCS stack trace, not our
                    // message, and no import at all. Measured inside WHMCS 9.0.7 by pressing
                    // the button; unreachable from any test that does not have WHMCS's view
                    // layer, which is every test we had.
                    'created' => zinn_whmcsDate($row['created_at'] ?? null),
                ];
            }
            $cursor = (string) ($page['page']['next_cursor'] ?? '');
        } while ($cursor !== '');
        return ['success' => true, 'accounts' => $accounts];
    } catch (Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * A timestamp in the format WHMCS parses, from the platform's ISO 8601.
 *
 * ⛔ Always returns something parseable. WHMCS feeds this straight to
 * `Carbon::createFromFormat('Y-m-d H:i:s', …)` with no null check, so "no date" is not an
 * option the caller has — the choice is between a value and a 500 on the import screen.
 *
 * ⭐ An unreadable date becomes the Unix epoch rather than "now". A placeholder that is
 * obviously not a real creation date is a bad row an admin can spot; today's date on an
 * account created last year is a plausible lie, and those are the ones nobody catches.
 *
 * @param mixed $isoDate The platform's `created_at`, or null.
 * @return string
 */
function zinn_whmcsDate($isoDate): string
{
    $text = trim((string) ($isoDate ?? ''));
    $stamp = $text === '' ? false : strtotime($text);
    return gmdate('Y-m-d H:i:s', $stamp === false ? 0 : $stamp);
}

/**
 * Bytes as something an admin can read, or an honest "not measured".
 *
 * ⛔ `null` is NOT zero. See `zinn_recordUsage` — "we could not measure this" and "it used
 * nothing" are different facts and only one of them is a reason to act.
 *
 * @param mixed $bytes The reading, or null.
 * @return string
 */
function zinn_humanBytes($bytes): string
{
    if ($bytes === null) {
        return 'not measured';
    }
    $value = (float) $bytes;
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $index = 0;
    while ($value >= 1024 && $index < count($units) - 1) {
        $value /= 1024;
        $index++;
    }
    return round($value, 1) . ' ' . $units[$index];
}
/**
 * RS-4-02 (docs/1480 §8): Zinn SEO and AI products sold as WHMCS PRODUCT ADDONS.
 *
 * Set a product addon's module to "Zinn" and pick the product in "SEO or AI product". WHMCS
 * then calls this module for the ADDON (`$params['model']` is a `WHMCS\Service\Addon`, the
 * documented module parameter since WHMCS 7.2; its `id` is tblhostingaddons.id), and every lifecycle
 * function below branches here FIRST, so an addon never touches the parent site: suspending
 * an unpaid SEO addon must never suspend the client's hosting.
 *
 * ⛔ The order is always billed to YOU, the reseller (`Client::extraOrderBody()` sets
 * `billed_to: reseller`): you charge your client in WHMCS at the price you set, and the line
 * lands on your Zinn statement at your cost. The WHMCS addon id is the order reference, so a
 * retried activation returns the first purchase instead of a second one.
 *
 * ⛔ The addon test is an addon id > 0 AND a product code. A product (not an addon) never has
 * an addon id (its model is a `WHMCS\Service\Service`), so a value left in configoption6 by the old "Billing interval" option on a
 * product can never be read as a product code.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return int The WHMCS addon id, or 0 when this call is for a product.
 */
function zinn_addonId(array $params): int
{
    $model = $params['model'] ?? null;
    if (is_object($model)) {
        // The documented signal: the model is the addon instance, or the product's service.
        return $model instanceof \WHMCS\Service\Addon ? (int) $model->id : 0;
    }
    // Never `addonid` (lowercase): in WHMCS that is the addon DEFINITION (tbladdons), shared
    // by every client who bought it, so it would make one order reference for all of them.
    return (int) ($params['addonId'] ?? 0);
}

/**
 * The Zinn product code a module-backed addon sells, or '' when this call is not one.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return string
 */
function zinn_extraCode(array $params): string
{
    if (zinn_addonId($params) <= 0) {
        return '';
    }
    return trim((string) ($params['configoption6'] ?? ''));
}

/**
 * The "SEO or AI product" dropdown: your SEO and AI products with your cost and your price,
 * read live from `GET /v1/reseller/extra-prices`, so you price the addon knowing your margin.
 *
 * @param array<string,mixed> $params WHMCS server parameters.
 * @param Client|null         $client Injectable for tests.
 * @return array<string,string> code => label
 */
function zinn_LoaderExtras(array $params, ?Client $client = null): array
{
    $client = $client ?? Client::fromParams($params);
    $list = $client->extraPrices();
    $out = [];
    foreach ((array) ($list['items'] ?? []) as $item) {
        $code = (string) ($item['code'] ?? '');
        if ($code === '') {
            continue;
        }
        $currency = (string) ($item['currency'] ?? ($list['currency'] ?? ''));
        $label = (string) ($item['name'] ?? $code)
            . ' (' . (string) ($item['interval'] ?? '') . '; your cost '
            . zinn_minor((int) ($item['your_cost_minor'] ?? 0), $currency)
            . ', your price ' . zinn_minor((int) ($item['your_price_minor'] ?? 0), $currency) . ')';
        if (($item['on_sale'] ?? true) === false) {
            $label .= ' [switched off]';
        }
        $out[$code] = $label;
    }
    return $out;
}

/**
 * P7-220: what the client picked at order wins over the product setting. A WHMCS
 * configurable option named exactly like the module setting ("PHP version", "Application")
 * arrives in `$params['configoptions']`; an empty pick falls back to the product setting.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @param string              $name   Configurable option name.
 * @param string              $slot   Product setting slot, e.g. configoption4.
 * @return string
 */
function zinn_orderChoice(array $params, string $name, string $slot): string
{
    $options = (array) ($params['configoptions'] ?? []);
    $picked = trim((string) ($options[$name] ?? ''));
    return $picked !== '' ? $picked : trim((string) ($params[$slot] ?? ''));
}

/**
 * A WHMCS yes/no value: a product setting saves "on", a yes/no configurable option sends its
 * quantity ("1" or "0"). Anything else, an empty value included, is no.
 */
function zinn_isYes(string $value): bool
{
    return in_array(strtolower(trim($value)), ['on', '1', 'yes', 'true'], true);
}

/**
 * P7-220 loader: the product lines you sell (GET /v1/reseller/lines), switched-off lines
 * left out, so a product is set up by picking, never by typing a code.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_LoaderLines(array $params, ?Client $client = null): array
{
    $client = $client ?? Client::fromParams($params);
    $out = [];
    foreach ((array) ($client->get('/v1/reseller/lines')['data'] ?? []) as $line) {
        $code = (string) ($line['code'] ?? '');
        if ($code !== '' && ($line['enabled'] ?? true) !== false) {
            $out[$code] = (string) ($line['name'] ?? $code);
        }
    }
    return $out;
}

/**
 * P7-220 loader: your packages (GET /v1/reseller/prices), one entry per active plan code.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_LoaderPackages(array $params, ?Client $client = null): array
{
    $client = $client ?? Client::fromParams($params);
    $out = [];
    foreach ((array) ($client->get('/v1/reseller/prices')['data'] ?? []) as $row) {
        $code = (string) ($row['plan_code'] ?? '');
        if ($code !== '' && !isset($out[$code]) && ($row['is_active'] ?? true) !== false) {
            $out[$code] = (string) ($row['plan_name'] ?? $code);
        }
    }
    return $out;
}

/**
 * P7-220 loader: the applications we install (GET /v1/catalog/applications); the empty
 * first choice is right for every stack that is not one_click or headless_cms.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_LoaderApplications(array $params, ?Client $client = null): array
{
    $client = $client ?? Client::fromParams($params);
    $out = ['' => 'None (not a one-click stack)'];
    foreach ((array) ($client->get('/v1/catalog/applications')['data'] ?? []) as $app) {
        $key = (string) ($app['key'] ?? '');
        if ($key !== '') {
            $out[$key] = (string) ($app['name'] ?? $key);
        }
    }
    return $out;
}

/**
 * P7-220 loader: the active PHP versions offered to new sites (GET /v1/catalog/php-versions);
 * the empty first choice means "the product line default".
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_LoaderPhpVersions(array $params, ?Client $client = null): array
{
    $client = $client ?? Client::fromParams($params);
    $out = ['' => 'Product line default'];
    foreach ((array) ($client->get('/v1/catalog/php-versions')['data'] ?? []) as $row) {
        $version = (string) ($row['version'] ?? '');
        if ($version !== '' && ($row['status'] ?? 'active') === 'active') {
            $out[$version] = 'PHP ' . $version . (($row['is_default'] ?? false) ? ' (default)' : '');
        }
    }
    return $out;
}

/**
 * Minor units as a plain decimal amount with its currency, e.g. "12.75 USD".
 *
 * @param int    $minor    Amount in minor units.
 * @param string $currency ISO-4217 code.
 * @return string
 */
/**
 * P7-231 loader: the CDN networks a Footprint-Free site can go on, by real network name
 * ([A261], [A262]), read live from `GET /v1/sites/provider-options`. A network at capacity
 * is already left out by the platform and comes back by itself.
 *
 * ⛔ The first choice is "chosen for you", never "none" (Q084).
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_LoaderCdnNetworks(array $params, ?Client $client = null): array
{
    return zinn_networkList($client ?? Client::fromParams($params), 'cdn');
}

/**
 * P7-231 loader: the DNS networks a Footprint-Free site's zone can go on, by real name.
 * Every network any CDN pairs with is listed; a pair that cannot work together (Cloudflare
 * CDN needs Cloudflare DNS) is refused by the platform at order, naming the field.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string>
 */
function zinn_LoaderDnsNetworks(array $params, ?Client $client = null): array
{
    return zinn_networkList($client ?? Client::fromParams($params), 'dns');
}

/**
 * P7-230 loader: the regions that can take a new site now (`listHostingRegions`), narrowed to
 * the product's line when it is set, "Any region" first. Derived from the servers we run,
 * never a typed list: a region with no room today is absent.
 *
 * @param array<string,mixed> $params WHMCS module parameters.
 * @return array<string,string> code => "City (CC)".
 */
function zinn_LoaderRegions(array $params, ?Client $client = null): array
{
    $client = $client ?? Client::fromParams($params);
    $line = trim((string) ($params['configoption1'] ?? ''));
    $rows = $client->get('/v1/catalog/app/regions', $line !== '' ? ['product_line' => $line] : []);
    $out = ['' => 'Any region'];
    foreach ((array) ($rows['data'] ?? []) as $row) {
        $code = strtolower(trim((string) ($row['code'] ?? '')));
        if ($code === '' || ($row['available'] ?? true) === false) {
            continue;
        }
        $city = trim((string) ($row['city'] ?? '')) ?: $code;
        $country = strtoupper(trim((string) ($row['country'] ?? '')));
        $out[$code] = $country !== '' ? $city . ' (' . $country . ')' : $city;
    }
    return $out;
}

/**
 * @param Client $client API client.
 * @param string $kind   cdn or dns.
 * @return array<string,string> code => real network name, "chosen for you" first.
 */
function zinn_networkList(Client $client, string $kind): array
{
    $options = $client->get('/v1/sites/provider-options', ['product_line' => ZINN_NETWORK_CHOICE_LINE]);
    $labels = (array) ($options['labels'] ?? []);
    $codes = (array) ($options[$kind]['vendors'] ?? []);
    if ($kind === 'dns') {
        foreach ((array) ($options['dns']['allowed_by_cdn'] ?? []) as $paired) {
            $codes = array_merge($codes, (array) $paired);
        }
    }
    $out = ['' => 'Chosen for you'];
    foreach ($codes as $code) {
        $code = (string) $code;
        if ($code !== '' && !isset($out[$code])) {
            $out[$code] = (string) ($labels[$code] ?? $code);
        }
    }
    return $out;
}

/**
 * P7-231 (Q079): the site's CDN state, read from `GET /v1/sites/{id}/cdn`.
 *
 * ⛔ `provider` is null on Footprint-Free (the platform never names the network in front of
 * that line) and null when off; it is passed on as given, never guessed.
 *
 * @param Client $client API client.
 * @param string $siteId Zinn site id.
 * @return array{on:bool,tier:string,reason:string,provider:string}
 */
function zinn_cdnState(Client $client, string $siteId): array
{
    $row = $client->get('/v1/sites/' . rawurlencode($siteId) . '/cdn', []);
    $on = (bool) ($row['enabled'] ?? false);
    return [
        'on' => $on,
        'tier' => (string) ($row['tier'] ?? ''),
        'reason' => $on ? '' : ((string) ($row['off_reason'] ?? '') ?: 'unknown'),
        'provider' => (string) ($row['provider'] ?? ''),
    ];
}

/**
 * P7-231: why a CDN is off, in plain words for the admin. One entry per `off_reason` code
 * the platform sends (a test reads the codes from the API spec).
 */
const ZINN_CDN_OFF_REASONS = [
    'no_plan_yet' => 'The client has no plan with the CDN yet.',
    'customer_chose' => 'The client chose no CDN.',
    'partner_move' => 'A site move kept the domain behind the previous host\'s CDN.',
    'disconnected_account' => 'The CDN account the site was on was disconnected.',
    'preview_address' => 'The site is still on its preview address.',
    'hosted_edge' => 'The hosting package puts its own edge in front of the site.',
    'unknown' => 'Switched off before reasons were recorded.',
    'awaiting_domain' => 'Switches on by itself once the site moves to its own domain.',
    'awaiting_delegation' => 'Switches on by itself once the domain uses our nameservers.',
];

/**
 * The admin service-tab line for a CDN state.
 *
 * @param array{on:bool,tier:string,reason:string,provider:string} $state
 */
function zinn_cdnLine(array $state): string
{
    if ($state['on']) {
        $parts = array_filter(['On', ucfirst($state['tier']), $state['provider']]);
        return implode(', ', $parts);
    }
    return 'Off: ' . (ZINN_CDN_OFF_REASONS[$state['reason']] ?? ZINN_CDN_OFF_REASONS['unknown']);
}

function zinn_minor(int $minor, string $currency): string
{
    $zero = ['JPY', 'KRW', 'VND', 'CLP', 'ISK', 'HUF', 'TWD', 'UGX', 'XAF', 'XOF'];
    $places = in_array(strtoupper($currency), $zero, true) ? 0 : 2;
    return number_format($minor / (10 ** $places), $places, '.', '') . ' ' . strtoupper($currency);
}

/**
 * Order the addon's product for the client, billed to the reseller, and remember the purchase.
 *
 * @param array<string,mixed> $params WHMCS module parameters (an addon call).
 * @param Client              $client The API client.
 * @return string 'success' or the reason.
 */
function zinn_orderExtraAddon(array $params, Client $client): string
{
    $addonId = zinn_addonId($params);
    $orgId = zinn_clientOrg($client, $params);
    $siteId = zinn_parentSiteId($params);
    $purchase = $client->orderExtra($orgId, zinn_extraCode($params), 'whmcs-addon-' . $addonId, $siteId);
    $purchaseId = (string) ($purchase['purchase_id'] ?? '');
    if ($purchaseId === '') {
        return 'Zinn accepted the order but returned no purchase id, so it cannot be stopped '
            . 'from here later. Check the client in your Zinn dashboard before retrying.';
    }
    zinn_ensureExtrasTable();
    Capsule::table('mod_zinn_extras')->updateOrInsert(
        ['addon_id' => $addonId],
        ['purchase_id' => $purchaseId, 'org_id' => $orgId]
    );
    return 'success';
}

/**
 * Stop the addon's product. Nothing recorded means nothing was ever ordered: success.
 *
 * @param array<string,mixed> $params WHMCS module parameters (an addon call).
 * @param Client              $client The API client.
 * @return string 'success' or the reason.
 */
function zinn_stopExtraAddon(array $params, Client $client): string
{
    zinn_ensureExtrasTable();
    $row = Capsule::table('mod_zinn_extras')->where('addon_id', zinn_addonId($params))->first();
    if ($row === null) {
        return 'success';
    }
    $client->stopExtra((string) $row->org_id, (string) $row->purchase_id);
    return 'success';
}

/**
 * The parent service's Zinn site id, so a per-site product is attached to the right site.
 *
 * @param array<string,mixed> $params WHMCS module parameters (an addon call).
 * @return string The site id, or '' when the parent has none.
 */
function zinn_parentSiteId(array $params): string
{
    $parent = Capsule::table('tblhosting')->where('id', (int) ($params['serviceid'] ?? 0))->first();
    $value = $parent === null ? '' : trim((string) ($parent->username ?? ''));
    return zinn_isSiteId($value) ? $value : '';
}

/**
 * The addon -> purchase table, created on first use like `mod_zinn_clients`.
 */
function zinn_ensureExtrasTable(): void
{
    if (Capsule::schema()->hasTable('mod_zinn_extras')) {
        return;
    }
    Capsule::schema()->create('mod_zinn_extras', function ($table) {
        $table->integer('addon_id')->primary();
        $table->string('purchase_id', 64);
        $table->string('org_id', 64);
    });
}
