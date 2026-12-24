# Changelog

Every release is tagged `v<version>` on this repository and published at the same version in
the Zinn catalogue (`GET https://api.zinndigital.com/v1/plugins/zinn-whmcs`). The code reports its
own version in `MODULE_VERSION`, stamped from that tag at build time, and the connection test says when a newer release is available.

Newest first. Dates are UTC.

## 2026-12-24

- CDN network and DNS network product settings for Footprint-Free, by real network name ("Chosen for you" first, never none); a `CDN tier` configurable option on other lines. The service tab and client area show whether the CDN is on and, when off, why.

## 2026-12-22

- The connection test and the admin service page say when a newer module release is available.
- Each release tags this repository `v<version>` with `MODULE_VERSION` stamped to match, and ships this changelog.
- Client-area words in language files, 60 languages.
- Product settings: product line, package, application and PHP version dropdowns; mailbox at order.
- Service page shows sites, mailboxes and CDN traffic; the Zinn site id is editable (ownership checked).

## 2026-12-19

- Sell Zinn SEO and AI products as WHMCS product addons, billed to the reseller.

## 2026-12-18

- Signed webhook endpoint (`webhook.php`) applies Zinn service events to WHMCS.
- The connection test names a missing reseller plan.
- The User-Agent carries the module release.

## 2026-12-17

- Every site status maps to a WHMCS status.
