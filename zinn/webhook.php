<?php
/**
 * P7-222: the address Zinn Digital posts your clients' service events to.
 *
 * Subscribe it once (POST /v1/reseller/webhook-subscriptions, or the reseller page in the
 * Zinn® dashboard) with the URL
 *   https://<your WHMCS>/modules/servers/zinn/webhook.php
 * and paste the signing secret you are shown ONCE into the Zinn server's "Access Hash"
 * (Setup > Products/Services > Servers). The API key stays in the Password field.
 *
 * What it does with a correctly signed delivery:
 *   - reseller.webhook_verify  answers 200, which turns the subscription on;
 *   - site.*                   sets the WHMCS service (tblhosting.username = the site id) to
 *                              the matching status, with the plain words as the suspend reason.
 * A delivery older than the last one applied to that service changes nothing (retries can
 * arrive out of order). Cancelled and Fraud services are never changed. A bad or stale
 * signature is a 401 and changes nothing.
 *
 * @package Zinn\WHMCS
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Zinn\WHMCS\Webhook;

require __DIR__ . '/../../../init.php';
require_once __DIR__ . '/zinn.php';
require_once __DIR__ . '/lib/Webhook.php';

/**
 * Send one JSON answer and stop.
 *
 * @param array<string,mixed> $body
 */
function zinn_webhookAnswer(int $code, array $body): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    zinn_webhookAnswer(405, ['error' => 'POST only']);
}

$zinnRaw = (string) file_get_contents('php://input');
$zinnHeaders = function_exists('getallheaders') ? (array) getallheaders() : Webhook::headersFromServer($_SERVER);
$zinnSecrets = array_map(
    'strval',
    Capsule::table('tblservers')->where('type', 'zinn')->pluck('accesshash')->all()
);
if (!Webhook::authentic($zinnRaw, $zinnHeaders, $zinnSecrets)) {
    zinn_webhookAnswer(401, ['error' => 'signature did not verify (or the delivery is older than 5 minutes)']);
}

$zinnBody = json_decode($zinnRaw, true);
if (!is_array($zinnBody)) {
    zinn_webhookAnswer(400, ['error' => 'body is not JSON']);
}
// The reseller event rides under the delivery envelope's `data` (D105310).
$zinnEvent = Webhook::event($zinnBody);
$zinnType = is_string($zinnEvent['type'] ?? null) ? $zinnEvent['type'] : '';
if ($zinnType === 'reseller.webhook_verify') {
    zinn_webhookAnswer(200, ['ok' => true, 'verified' => true]);
}

$zinnData = is_array($zinnEvent['data'] ?? null) ? $zinnEvent['data'] : [];
$zinnSiteId = is_string($zinnData['service_id'] ?? null) ? $zinnData['service_id'] : '';
$zinnOccurred = is_string($zinnEvent['occurred_at'] ?? null) ? $zinnEvent['occurred_at'] : '';
if ($zinnSiteId === '' || !zinn_isSiteId($zinnSiteId)) {
    zinn_webhookAnswer(200, ['ok' => true, 'applied' => false, 'why' => 'no service in this event']);
}

$zinnService = Capsule::table('tblhosting')
    ->join('tblservers', 'tblservers.id', '=', 'tblhosting.server')
    ->where('tblservers.type', 'zinn')
    ->where('tblhosting.username', $zinnSiteId)
    ->select('tblhosting.id', 'tblhosting.domainstatus')
    ->first();
if ($zinnService === null) {
    zinn_webhookAnswer(200, ['ok' => true, 'applied' => false, 'why' => 'no WHMCS service for this site']);
}

if (!Capsule::schema()->hasTable('mod_zinn_webhook')) {
    Capsule::schema()->create('mod_zinn_webhook', function ($table) {
        $table->unsignedInteger('service_id')->primary();
        $table->string('last_occurred_at', 64);
        $table->string('last_delivery', 191);
        $table->timestamp('updated_at')->nullable();
    });
}
$zinnLast = Capsule::table('mod_zinn_webhook')->where('service_id', $zinnService->id)->value('last_occurred_at');
if (!Webhook::isNewer($zinnOccurred, $zinnLast === null ? null : (string) $zinnLast)) {
    zinn_webhookAnswer(200, ['ok' => true, 'applied' => false, 'why' => 'already applied or older than the last event']);
}

$zinnPlan = Webhook::plan($zinnEvent, (string) $zinnService->domainstatus, zinn_siteStatusMap());
if ($zinnPlan !== null) {
    Capsule::table('tblhosting')->where('id', $zinnService->id)->update([
        'domainstatus' => $zinnPlan['status'],
        'suspendreason' => $zinnPlan['reason'],
    ]);
    logActivity(sprintf(
        'Zinn webhook: service #%d set to %s (%s)',
        (int) $zinnService->id,
        $zinnPlan['status'],
        $zinnType
    ));
}
$zinnLower = array_change_key_case(array_map('strval', $zinnHeaders), CASE_LOWER);
Capsule::table('mod_zinn_webhook')->updateOrInsert(
    ['service_id' => $zinnService->id],
    [
        'last_occurred_at' => $zinnOccurred,
        'last_delivery' => substr($zinnLower['x-zinn-delivery'] ?? '', 0, 191),
        'updated_at' => date('Y-m-d H:i:s'),
    ]
);
zinn_webhookAnswer(200, ['ok' => true, 'applied' => $zinnPlan !== null, 'status' => $zinnPlan['status'] ?? null]);
