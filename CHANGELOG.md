# Changelog

Every release is tagged `v<version>` on this repository and published at the same version in
the Zinn catalogue (`GET https://api.zinndigital.com/v1/plugins/zinn-whmcs`). The code reports its
own version in `MODULE_VERSION`, stamped from that tag at build time, and the connection test says when a newer release is available.

Newest first. Dates are UTC.

## 2026-12-24

- Client area Backups and SSL panels: your client sees their site's backups and can **Download** one or **Restore** one (with an "I understand" tick), and sees the SSL certificate's state and expiry with a **Re-issue certificate** button. A **Client area panels** product setting chooses which panels each product shows (empty = all, `none` = none). In all 58 languages.
- Move a site to another region: the admin service tab shows the site's region and a **Move to** picker, and says before you act whether the move is free or what it adds to your Zinn statement at your wholesale price. A **Clients may move region** product setting lets your client move their own site from the client area (they are never charged). Footprint-Free and single-region plans show the plain reason.
- Region product setting (and a "Region" configurable option for your client): the region a new site is placed in, from the regions that can take a site now; empty means any region. Footprint-Free has no region choice.
- Free domain on annual orders: a product setting that gives the client their first domain free on an annual order (WHMCS's own Free Domain settings are set to match when the product is saved; renewals are charged). You pay for the name at your wholesale domain price, registered from your credit through the Zinn Domains registrar. An empty Free Domain TLD list (which WHMCS reads as "no ending is free") is filled with the endings you sell through the Zinn Domains registrar; a list you chose is kept.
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
