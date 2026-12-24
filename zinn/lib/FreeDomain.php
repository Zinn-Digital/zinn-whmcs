<?php

/**
 * P7-233: the included free domain, as the reseller's own per-product choice.
 *
 * ⚖️ Owner answers A207/A243 (2026-11-16): a free domain for a reseller's client on an annual
 * product is the RESELLER's choice, paid by the reseller at wholesale (the domain price less
 * the reseller domain discount). Our own direct free-domain grant never fires for a
 * reseller's client by itself (engine `domains.included.claim_refusal`).
 *
 * In WHMCS the client-side price is WHMCS's own Free Domain feature on the product. This
 * class makes the module setting "Free domain on annual orders" (configoption10) the one
 * switch: saving the product writes the matching `tblproducts` columns, so the two cannot
 * disagree. When it is on, the first period of the client's domain is free on an annual
 * order (`freedomain = once`: renewals are charged as normal), and the Zinn Domains
 * registrar registers the name from the reseller's credit at wholesale. When it is off,
 * the domain is sold normally.
 *
 * WHMCS frees a domain only when its ending is in the product's `freedomaintlds` list
 * ("Select the TLDs that the free domain offer applies to", docs.whmcs.com/Free_Domains;
 * the cart tests `in_array($tld, explode(',', freedomaintlds))`), so an EMPTY list means
 * NO ending is free. Turning the switch on therefore fills an empty list with every ending
 * the reseller sells through the Zinn Domains registrar (`tbldomainpricing.autoreg`); a list
 * the reseller already chose is theirs and is kept, and turning the switch off leaves it
 * alone (with `freedomain` cleared it has no effect).
 *
 * @package Zinn\WHMCS
 */

declare(strict_types=1);

namespace Zinn\WHMCS;

use Illuminate\Database\Capsule\Manager as Capsule;

final class FreeDomain
{
    /** The module setting slot (`tblproducts.configoption10`). */
    public const SLOT = 'configoption10';

    /** WHMCS: free for the first period only; the renewal is charged. */
    public const ONCE = 'once';

    /** The one payment term the switch covers: annual orders. */
    public const TERMS = 'annually';

    /** Our registrar module (`tbldomainpricing.autoreg`): the endings sold through us. */
    public const REGISTRAR = 'zinndomains';

    /**
     * Every domain ending the reseller sells through the Zinn Domains registrar, as WHMCS
     * stores a product's `freedomaintlds` (".com,.net", in the reseller's own order).
     */
    public static function ourTlds(): string
    {
        $rows = Capsule::table('tbldomainpricing')
            ->where('autoreg', self::REGISTRAR)
            ->orderBy('order')
            ->pluck('extension');
        $tlds = [];
        foreach ($rows as $ext) {
            $ext = strtolower(trim((string) $ext));
            if ($ext === '') {
                continue;
            }
            $tlds[$ext[0] === '.' ? $ext : '.' . $ext] = true;
        }
        return implode(',', array_keys($tlds));
    }

    /**
     * Whether a stored yes/no module setting is on (WHMCS stores a ticked box as "on").
     *
     * @param mixed $value The stored value.
     */
    public static function isOn($value): bool
    {
        return in_array(strtolower(trim((string) $value)), ['on', 'yes', '1', 'true'], true);
    }

    /**
     * The `tblproducts` Free Domain columns for the switch.
     *
     * @return array{freedomain:string,freedomainpaymentterms:string}
     */
    public static function columns(bool $on): array
    {
        return $on
            ? ['freedomain' => self::ONCE, 'freedomainpaymentterms' => self::TERMS]
            : ['freedomain' => '', 'freedomainpaymentterms' => ''];
    }

    /**
     * Copy the module switch onto WHMCS's own Free Domain settings for one product.
     *
     * Only a product that uses this module is touched; anything else is the reseller's own.
     * Returns true when the columns were written.
     */
    public static function sync(int $productId): bool
    {
        if ($productId <= 0) {
            return false;
        }
        $row = Capsule::table('tblproducts')->where('id', $productId)->first();
        if ($row === null || (string) ($row->servertype ?? '') !== 'zinn') {
            return false;
        }
        $on = self::isOn($row->{self::SLOT} ?? '');
        $have = [
            'freedomain' => (string) ($row->freedomain ?? ''),
            'freedomainpaymentterms' => (string) ($row->freedomainpaymentterms ?? ''),
        ];
        // Off clears only what the switch itself wrote: a Free Domain set up by hand in WHMCS
        // before this setting existed (other terms, renewals free) is the reseller's, kept.
        if (!$on && $have !== self::columns(true)) {
            return false;
        }
        $want = self::columns($on);
        // On with no endings chosen: WHMCS would free none, so offer every ending sold through us.
        if ($on && trim((string) ($row->freedomaintlds ?? '')) === '') {
            $tlds = self::ourTlds();
            if ($tlds !== '') {
                $want['freedomaintlds'] = $tlds;
            }
        }
        $changed = false;
        foreach ($want as $column => $value) {
            $changed = $changed || (string) ($row->{$column} ?? '') !== $value;
        }
        if (!$changed) {
            return false;
        }
        Capsule::table('tblproducts')->where('id', $productId)->update($want);
        return true;
    }
}
