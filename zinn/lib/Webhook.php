<?php
/**
 * P7-222: what one Zinn Digital webhook delivery changes on a WHMCS service, as pure logic.
 *
 * `webhook.php` (the address WHMCS serves) does the database work; everything that decides
 * WHAT to write lives here so a test can reach it without a WHMCS install.
 *
 * ⛔ A delivery only ever moves a service between Pending, Active, Suspended and Terminated.
 * Cancelled and Fraud are BILLING decisions made in WHMCS: a platform event never overrides
 * them (a reactivated site does not bring a cancelled order back).
 *
 * @package Zinn\WHMCS
 */

declare(strict_types=1);

namespace Zinn\WHMCS;

use DateTimeImmutable;
use Exception;

final class Webhook
{
    /** WHMCS statuses a delivery may never change. */
    public const LOCKED_STATUSES = ['Cancelled', 'Fraud'];

    /**
     * Whether a delivery verifies against any of the candidate secrets.
     *
     * One WHMCS can hold several Zinn servers (one per reseller organisation), each with its
     * own subscription secret in the server's Access Hash. A delivery that verifies against
     * none of them is refused.
     *
     * @param string               $rawBody The request body, byte for byte.
     * @param array<string,string> $headers Request headers (any case).
     * @param list<string>         $secrets Candidate signing secrets.
     * @param int|null             $now     Unix time (tests only).
     */
    public static function authentic(string $rawBody, array $headers, array $secrets, ?int $now = null): bool
    {
        foreach ($secrets as $secret) {
            // An empty secret (a server with no Access Hash) never verifies: verifyWebhook refuses it.
            if (Client::verifyWebhook($rawBody, $headers, trim($secret), 300, $now)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Request headers from `$_SERVER`, for servers without getallheaders().
     *
     * @param array<string,mixed> $server
     * @return array<string,string>
     */
    public static function headersFromServer(array $server): array
    {
        $out = [];
        foreach ($server as $key => $value) {
            if (is_string($key) && strncmp($key, 'HTTP_', 5) === 0 && is_scalar($value)) {
                $out[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        return $out;
    }

    /**
     * The event inside one delivery body.
     *
     * Zinn posts every webhook in one envelope, `{id, type, topic, org_id, subject, text, html,
     * data}`, and the reseller event (`{id, type, occurred_at, data: {service_id, status, ...}}`)
     * is its `data`. Reading the envelope itself finds no service and changes nothing (D105310),
     * so the event is taken from `data` when `data` is one (a string `type` and an array
     * `data` of its own); a body that is already a bare event is read as it is. The verify
     * delivery has no inner `data` and keeps the envelope, whose `type` is the same.
     *
     * @param array<string,mixed> $body The decoded body.
     * @return array<string,mixed>
     */
    public static function event(array $body): array
    {
        $inner = $body['data'] ?? null;
        if (is_array($inner) && is_string($inner['type'] ?? null) && is_array($inner['data'] ?? null)) {
            return $inner;
        }
        return $body;
    }

    /**
     * The change one delivery asks for, or null when it asks for none.
     *
     * The payload's `status` decides; the event type is the fallback when it carries none.
     *
     * @param array<string,mixed>                    $event         The decoded body.
     * @param string                                 $currentStatus The service's WHMCS status now.
     * @param array<string,array{0:string,1:string}> $statusMap     zinn_siteStatusMap().
     * @return array{status:string,reason:string}|null
     */
    public static function plan(array $event, string $currentStatus, array $statusMap): ?array
    {
        if (in_array($currentStatus, self::LOCKED_STATUSES, true)) {
            return null;
        }
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $siteStatus = is_string($data['status'] ?? null) ? $data['status'] : '';
        if (!isset($statusMap[$siteStatus])) {
            $type = is_string($event['type'] ?? null) ? $event['type'] : '';
            $siteStatus = self::statusForType($type);
        }
        if (!isset($statusMap[$siteStatus])) {
            return null;
        }
        [$whmcsStatus, $words] = $statusMap[$siteStatus];
        if ($currentStatus === 'Terminated' && $whmcsStatus !== 'Terminated') {
            return null;
        }
        return ['status' => $whmcsStatus, 'reason' => $whmcsStatus === 'Suspended' ? $words : ''];
    }

    /** The site status an event type implies when the payload carries none. */
    public static function statusForType(string $type): string
    {
        $map = [
            'site.deployed' => 'active',
            'site.reactivated' => 'active',
            'site.provisioning_held' => 'pending',
            'site.suspended' => 'suspended',
            'site.restricted' => 'restricted',
            'site.quarantined' => 'quarantined',
            'site.deleted' => 'deleted',
        ];
        return $map[$type] ?? '';
    }

    /**
     * Whether an event is newer than the last one applied to the service.
     *
     * Deliveries can arrive out of order (a retry lands after a later event); an older one
     * must never undo a newer one. Compared to the microsecond, as the platform sends them.
     */
    public static function isNewer(string $occurredAt, ?string $lastApplied): bool
    {
        $new = self::instant($occurredAt);
        if ($new === null) {
            return false;
        }
        $old = self::instant((string) $lastApplied);
        return $old === null || $new > $old;
    }

    private static function instant(string $value): ?DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Exception $e) {
            return null;
        }
    }
}
