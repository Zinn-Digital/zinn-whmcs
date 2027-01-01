# Zinn Digital® Domains — WHMCS registrar module

Manage the domains your WHMCS clients keep with Zinn Digital® from WHMCS.

| WHMCS function    | What it does                                  | Platform call                                         |
| ----------------- | --------------------------------------------- | ----------------------------------------------------- |
| `GetNameservers`  | Shows the domain's nameservers                | `GET /v1/domains`, `GET /v1/domains/{id}/nameservers` |
| `SaveNameservers` | Re-delegates the domain (two to five servers) | `PUT /v1/domains/{id}/nameservers`                    |
| `GetEPPCode`      | Fetches the transfer code once; never logged  | `POST /v1/domains/{id}/auth-code`                     |
| `Sync`            | Status, expiry date and "transferred away"    | `GET /v1/domains`                                     |

**Register, transfer in and renew** charge your Zinn CREDIT at your wholesale rate (`POST /v1/reseller/domain-orders`, needs `reseller.manage` on the API key). Credit is checked first: when it is too low the module returns a clean error (amount needed and available, top up your credit), no registrar is called and nothing is charged. A repeat of the same WHMCS order never charges twice. If the registrar refuses a name, the order is held, our team is alerted and you are told; nothing is refunded or cancelled automatically, and any refund is made by our team as Zinn credit, never to a card. Domains are otherwise not refundable.

## Install

1. Keep the provisioning module in `modules/servers/zinn/` (this module shares its
   `lib/Client.php`).
2. Copy `zinndomains/` to `modules/registrars/zinndomains/`.
3. **Setup > Products/Services > Domain Registrars**: activate _Zinn Digital® Domains_, paste a
   reseller API key.

## API key permissions

The list is `api-permissions.json` beside this file, checked against the real views by
`engine/engine/api/tests/test_whmcs_registrar_module.py`: `sites.view` (read),
`domains.dns.manage` (change nameservers) and `domains.transfer_out` (fetch the transfer code).
Without the last one everything else works and `GetEPPCode` says which permission is missing.

An exact fqdn match is used to pick the domain (a look-alike such as `myacme.com` is never
acted on). Tests: `integrations/tests/RegistrarContractTest.php`.

GPL-2.0-or-later. Neil Lock — CEO, Zinn Digital® Ltd. https://zinndigital.com
