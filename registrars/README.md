# Zinn Digital® Domains — WHMCS registrar module

Manage the domains your WHMCS clients keep with Zinn Digital® from WHMCS.

| WHMCS function    | What it does                                  | Platform call                                         |
| ----------------- | --------------------------------------------- | ----------------------------------------------------- |
| `GetNameservers`  | Shows the domain's nameservers                | `GET /v1/domains`, `GET /v1/domains/{id}/nameservers` |
| `SaveNameservers` | Re-delegates the domain (two to five servers) | `PUT /v1/domains/{id}/nameservers`                    |
| `GetEPPCode`      | Fetches the transfer code once; never logged  | `POST /v1/domains/{id}/auth-code`                     |
| `Sync`            | Status, expiry date and "transferred away"    | `GET /v1/domains`                                     |

**Not included, on purpose:** register, transfer in and renew. The platform sells them through a
hosted payment page the customer pays; WHMCS expects a registrar to finish the purchase
silently. A module that returned success would hand a client a domain nobody paid for. They
arrive when the platform offers a reseller-paid path. Until then those three functions return
`Not available yet` and charge nothing.

## Install

1. Keep the provisioning module in `modules/servers/zinn/` (this module shares its
   `lib/Client.php`).
2. Copy `zinndomains/` to `modules/registrars/zinndomains/`.
3. **Setup > Products/Services > Domain Registrars**: activate _Zinn Digital® Domains_, paste a
   reseller API key.

## API key permissions

The list is `api-permissions.json` beside this file, checked against the real views by
`engine/engine/api/tests/test_whmcs_registrar_module.py`: `sites.view` (read) and
`domains.dns.manage` (change nameservers, fetch the code).

An exact fqdn match is used to pick the domain (a look-alike such as `myacme.com` is never
acted on). Tests: `integrations/tests/RegistrarContractTest.php`.

GPL-2.0-or-later. Neil Lock — CEO, Zinn Digital® Ltd. https://zinndigital.com
