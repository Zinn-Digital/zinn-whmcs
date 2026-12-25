# WHMCS module — Zinn Digital® hosting

A provisioning module so a WHMCS shop can sell Zinn® hosting without leaving WHMCS.

## What it does

| WHMCS action                | What happens                                                                                        |
| --------------------------- | --------------------------------------------------------------------------------------------------- |
| **Create**                  | Creates the client's Zinn® account (or reuses the one they already have) and provisions their site. |
| **Suspend**                 | Puts the site on a non-payment hold. WHMCS's own overdue-invoice automation drives this.            |
| **Unsuspend**               | Releases _your_ hold. A site our abuse team suspended is refused, with a sentence saying so.        |
| **Terminate**               | Schedules the site's deletion. The scheduled date is shown in the client area.                      |
| **Usage update**            | Refreshes disk and bandwidth on every service, once a day.                                          |
| **Log in to hosting panel** | Opens a one-time, single-use sign-in link straight into the client's panel.                         |
| **Test connection**         | Says whether your programme can sell (and why not) and names every permission the key lacks.        |

## Install

1. Copy `zinn/` into your WHMCS `modules/servers/` directory, so the module file lands at
   `modules/servers/zinn/zinn.php`.
2. In WHMCS, go to **Configuration → System Settings → Servers** and add a server:
   - **Type**: `Zinn Digital`
   - **Hostname**: `api.clientsitepanel.com`
     (a neutral, unbranded address: your clients and their sites never see our name in a request.
     `api.zinndigital.com` answers the same API, so a server set up before 1.0.45 keeps working.)
   - **Password**: your Zinn® API key (see below)
3. Create a product and set its **Module Settings** to that server. The fields are:

   | Field                            | Required | What it is                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
   | -------------------------------- | -------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
   | **Product line**                 | yes      | The Zinn® line you are selling — `mainstream`, `footprint_free`, `wordpress`, `linux`, `cloud`, `agency`, `app_hosting`, `ai_hosting`, `lms_hosting`, `managed_database`, `vector_hosting`, `zinn_compute`, `fleet_linux`, `fleet_enterprise`, `mail`, `reseller`. `GET /v1/reseller/lines` lists the ones **you** sell.                                                                                                                                                            |
   | **Stack**                        | yes      | What gets built: `wordpress` (the default), `woocommerce`, `php`, `static`, `node`, `one_click`, `headless_cms`, `nextcloud`, `owncloud`.                                                                                                                                                                                                                                                                                                                                           |
   | **Application**                  | no       | Only for `one_click` and `headless_cms` — the application key to install. Naming one on any other stack is refused, because that stack already decides what gets installed.                                                                                                                                                                                                                                                                                                         |
   | **PHP version**                  | no       | e.g. `8.3`. Leave empty for the line's default. A version the line does not offer is refused with the list of the ones it does.                                                                                                                                                                                                                                                                                                                                                     |
   | **Package**                      | **yes**  | Your package for this product: what the client may use. `GET /v1/reseller/prices` lists yours. **An order without it is refused rather than provisioned** — see the warning below.                                                                                                                                                                                                                                                                                                  |
   | **Mailbox**                      | no       | Tick to create an email account on the new site. Add a yes/no configurable option named `Mailbox` and your client chooses at order; their choice wins over this box.                                                                                                                                                                                                                                                                                                                |
   | **CDN network**                  | no       | Footprint-Free only. The CDN network the site goes on, listed by real name from `GET /v1/sites/provider-options`. The first choice is **Chosen for you** (we balance the site across our networks), never "none": a Footprint-Free site always has a CDN. Add a configurable option named `CDN network` and your client chooses at order. Ignored on every other line.                                                                                                              |
   | **DNS network**                  | no       | Footprint-Free only. The DNS network the site's zone goes on, by real name; empty is **Chosen for you**. A configurable option named `DNS network` lets your client choose. A pair that cannot work together (Cloudflare CDN needs Cloudflare DNS) is refused at order, naming the field.                                                                                                                                                                                           |
   | **Free domain on annual orders** | no       | Tick to give the client their first domain free when they order this product **annually** (P7-233). Saving the product sets WHMCS's own Free Domain settings to match (`once`, `annually`): the first year is free, the renewal is charged. The name is registered through the Zinn Domains registrar module from your credit at your wholesale domain price. Untick it and the domain is sold normally; a Free Domain you set up by hand before this option existed is left alone. |
   | **Region**                       | no       | The region a new site is placed in; empty means any region. The list shows only the regions that can take a site now. A configurable option named **Region** lets your client choose at order (write each choice as `code\|Name`, for example `nbg1\|Nuremberg`). Footprint-Free has no region choice, so it is ignored there; a region with no room is refused at order, naming the regions that can take the site.                                                                |
   | **Clients may move region**      | no       | Tick to let your client move their own site to another region from their client area. The first move of a site each 12 months is free; after that each move adds the region-move fee at your wholesale price to your Zinn statement. Your client is never charged. The **Move to** picker on the admin service tab works either way.                                                                                                                                                |
   | **Client area panels**           | no       | Which panels your client sees: `backups` (list, restore, download) and `ssl` (the certificate and a re-issue). Empty shows both; `none` hides both. A panel left out is not drawn and its action is refused.                                                                                                                                                                                                                                                                        |

   **Moving a site to another region (P7-230).** The admin service tab shows the site's region
   and a **Move to** picker listing only the regions that can take the site now. Beside it,
   before you act, it says what the move costs you: _Free_ (the first move of a site each 12
   months) or _Adds <amount> to your Zinn statement_ (the region-move fee at your wholesale
   price, in your currency). Choose a region and **Save Changes** to start it; the site keeps
   serving during the move. Footprint-Free sites have no region choice and Magento runs in one
   region, so those show the plain reason instead of a picker. With **Clients may move region**
   ticked, your client sees a **Move** form in their client area; they are never charged and
   never shown a price.

   **Free domain on annual orders (P7-233).** Whether your client gets a free domain is your
   choice, per product, and you pay for it at wholesale (the domain price less your reseller
   domain discount). Our own free domain for direct customers never applies to your clients
   by itself. Use the Zinn Domains registrar module for the domain so the name is registered
   from your credit; with another registrar the cost is between you and that registrar.
   WHMCS frees a domain only when its ending is in the product's Free Domain TLD list, so an
   empty list means no domain is free. Ticking the option fills an empty list with every ending
   you sell through the Zinn Domains registrar (Domain Pricing, auto-registration `zinndomains`);
   a list you chose yourself is kept.

   **CDN (P7-231).** Every line's plan includes its CDN; you never sell it as an add-on. On a
   line other than Footprint-Free a configurable option named `CDN tier` (e.g. `off`,
   `premium`) sets the tier the site starts on; empty is the line's default. Footprint-Free
   ignores it, because that line always has its CDN. The service tab and the client area show
   whether the CDN is on, and when it is off, why (for example "the client chose no CDN" or
   "switches on by itself once the domain uses our nameservers").

   **Packages and your flat fee (P7-211).** A package is your own: it decides what the client
   may use, and it counts against no limit of ours. Your hosting is inside your flat reseller
   fee, so a client's package adds **no wholesale hosting line** to your statement, and the old
   "Billing interval" option is gone (an old product's saved value is ignored, never sent).
   Lines you still buy per client (domains, add-ons, mailboxes, SEO, AI) stay on your statement
   at your reseller discount; a mid-month Change Package on one of those is pro-rated by the
   day. Changing a package touches no card. A client with no package can create nothing: the
   order is refused here with the fix, and the client-area panel shows _"Your provider has not
   set up a plan for you yet"_ in the client's own language instead of an error.

   ⛔ **Stack is required by the platform, and leaving it unset is what "wordpress" is for.**
   `POST /v1/sites` refuses an order that names no stack — before 2026-08-31 this module sent
   none at all, so every order failed (D17360).

   ⛔⛔ **PLAN CODE IS REQUIRED, AND AN ORDER WITHOUT ONE IS REFUSED ON PURPOSE (D17700).**
   Until 2026-09-01 this field was decorative and nothing read it, so the module ordered
   hosting that carried **no plan at all** — and every consequence of that was silent:

   - your **wholesale statement is built from your clients' live subscriptions**, so there
     was no line for the service and Zinn® invoiced you **nothing** for as long as it ran;
   - the client inherited no entitlements, so no disk or file quota was ever applied to
     their site;
   - **Change Package had nothing to change**, so an upgrade you sold could not be performed.

   The site provisioned and served perfectly throughout, and nothing at either end reported
   any of it. The module now refuses the order instead, because there is no safe plan to
   guess: a guess provisions hosting on a plan you did not choose and may not have priced,
   and — unlike a refusal, which you read immediately — it surfaces only when a statement
   arrives, if at all.

4. Press **Test Connection** on the server. It calls the API and reports whether your programme
   can sell (and why not) and every permission the key lacks.

### Before your first order: you need a reseller plan

There is no site or client limit on a reseller plan: fair use is counted in storage and
visits for your tier, and above it your sites stay online and you add a pack or move up.

⛔ **The module cannot conjure hosting out of nothing.** Sites your clients order are hosted
under **your** reseller plan, so an order placed before you hold one is refused with:

> This organization has no hosting plan, so it cannot host a site yet. Choose a plan to
> continue. (max_sites: 0; sites_in_use: 0)

That is not a module fault and re-installing will not change it — buy or extend your reseller
plan in the Zinn® dashboard and the same order succeeds. ⭐ **Test Connection tells you this
first** (P7-212): it reads `has_hosting_plan` from `GET /v1/reseller/program` and says _"You
have no reseller plan yet, so your first order will be refused"_. It still provisions nothing,
so it checks your programme, plan and key, not the order itself.

## The API key

Create it in your Zinn® dashboard under **API keys**, and give it exactly the **ten**
permissions this module needs. They are the module's own list in
[`api-permissions.json`](api-permissions.json) (every call it makes and what each needs):

| Permission              | Why                                                                              |
| ----------------------- | -------------------------------------------------------------------------------- |
| `org.create`            | **Create a client account on the first order.**                                  |
| `sites.create`          | Provision a site.                                                                |
| `sites.view`            | Read a service, its PHP version and its backups.                                 |
| `sites.delete`          | Terminate.                                                                       |
| `reseller.view`         | List your services, read usage, read a package before changing it.               |
| `reseller.provision`    | Suspend, release, sign a client in, **set their plan and change their package**. |
| `sites.cache.purge`     | The Purge Cache buttons.                                                         |
| `hosting.backup.manage` | Take Backup; the client's Restore and Download (P7-221).                         |
| `sites.panel_access`    | WordPress users and password; the client's Re-issue certificate.                 |
| `hosting.php.manage`    | Switch PHP version on an upgrade or downgrade.                                   |

> ⛔⛔ **This table is a claim about the key, it has been wrong three times, and it is now the
> only one nobody has to maintain by hand.** It omitted `org.create` until 2026-08-31
> (`403` on the first order), four more rows until 2026-09-01, and until 2026-09-02 it named
> **`sites.manage`, which is not a permission this platform has** — so a key minted from the
> table as written was refused outright, and a reseller who worked around that by dropping
> the row silently lost cache purging and backups (D18634).
>
> ⭐ **It is now derived, not written.** `engine/api/tests/test_integration_module_permissions.py`
> reads every `(method, path)` this module calls out of `zinn.php`, resolves each against the
> live URL map, asks the real view which permissions it enforces, and fails if this table is
> not exactly that set — in **both** directions, so an over-granted row is caught as well as a
> missing one. It also counts the call sites in the file, so an extractor that goes blind fails
> loudly instead of quietly agreeing.
>
> ⛔ **Test Connection names every permission in this table your key lacks** (P7-212: it reads
> the key's own permissions from `GET /v1/api-keys/current` and compares them with
> `api-permissions.json`). Before that it read only your programme, and a missing permission
> surfaced as a `403` on a customer's order months later. **Grant the whole table.**
>
> ⚠️ `org.read` and `billing.view` were listed here until 2026-09-02 and no call in this module
> needs either. They are removed rather than kept "just in case": this key can create and
> destroy a client's hosting, and a row nothing uses is reach nobody audits.

> ⛔ **`org.create` is not optional and this table omitted it until 2026-08-31.** A key
> granted exactly the six permissions listed before passed **Test Connection** (which then read
> only your programme) and answered `403` on the first order,
> because the module has to create the client's Zinn® account before it can create their
> site. Measured against the live API, not inferred (D17361).

⛔ The key goes in the server's **Password** field, which WHMCS stores encrypted. Do **not**
put it in a product configuration option: those are plain text in the database and visible to
every admin, and this credential can create and destroy a client's hosting.

## What your resellers get, button by button

Everything below is driven by WHMCS's own controls — there are no core edits, no hooks into
WHMCS internals, and nothing to reapply after a WHMCS upgrade.

| WHMCS control                                     | What it does here                                                                                                                                                         |
| ------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Create**                                        | Puts the client on the product's plan, then provisions their site on it.                                                                                                  |
| **Suspend / Unsuspend**                           | Driven by WHMCS's own overdue-invoice automation.                                                                                                                         |
| **Terminate**                                     | Schedules deletion with a grace period, and shows the client the date.                                                                                                    |
| **Change Package**                                | Upgrade or downgrade. Moves the package and, if the new product names one, the PHP version.                                                                               |
| **Change Password**                               | Sets the **WordPress administrator's** password. Hidden on stacks that have no such account.                                                                              |
| **Renew**                                         | Confirms the service still exists. Zinn® hosting is continuous, so there is no remote term to extend.                                                                     |
| **Log in to hosting panel**                       | A one-time, single-use link, minted when it is clicked and never rendered into a page.                                                                                    |
| **Admin: Sync Usage / Purge Cache / Take Backup** | On the service's admin page.                                                                                                                                              |
| **Client area: Purge Cache / Take Backup**        | Safe for a client to do to their own site; neither can change what they are entitled to or billed.                                                                        |
| **Client area: Backups and SSL panels**           | Backups with Restore (needs an "I understand" tick) and Download; the certificate with Re-issue. Per product (P7-221).                                                    |
| **Service tab**                                   | Status, plan, disk, bandwidth, the **CDN** (on, or off and why), and **who** placed a suspension — a hold Zinn® placed is not releasable from WHMCS, and the tab says so. |
| **Usage sync**                                    | A daily job writes disk and bandwidth back into WHMCS so overage billing works.                                                                                           |
| **Metrics**                                       | WHMCS graphs disk, bandwidth, the client's sites, mailboxes on the domain and CDN traffic this month. A reading we do not have is left out, never sent as 0.              |
| **Import**                                        | `ListAccounts` pages to exhaustion, so an import cannot silently stop at the first page.                                                                                  |

**The client area's Backups and SSL panels (P7-221).** Your client sees their site's backups
(when each was taken and its size) and can **Download** one (the link is made when they click
and works for a short time) or **Restore** one, which replaces the site and so runs only with
the "I understand" tick ticked. Only a backup in that site's own list can be restored or
downloaded; any other id is refused before it reaches us, and a double click restores once.
The **SSL certificate** panel shows the certificate's state and expiry date and a **Re-issue
certificate** button (not offered while one is already being issued). Choose the panels per
product with **Client area panels**; a panel we could not read is hidden, never shown empty.

**Site status in WHMCS (P7-232).** Every status the platform can report has a fixed meaning
here, and an unknown one is never shown as Active. On **Import** a site that is being set up
(or whose setup failed) comes in as Pending; one held by Zinn® (suspended, restricted or
quarantined) as Suspended; one being deleted as Terminated. The **Service tab** says the same
in plain words, and a status the module does not know reads "Unknown, see the Zinn® panel".

⛔ **Change Password exists only for WordPress, and that is deliberate.** Zinn® hosting has no
single "service password" — a client reaches their panel by single sign-on, and a `php` or
`static` site has no application account to change. WHMCS hides the box entirely when a
module implements no `_ChangePassword`, so the alternative here is not a worse experience but
no box at all: right for a stack with no password, wrong for WordPress, where resetting it is
the commonest request a reseller gets.

⛔ **Your client is never invoiced by Zinn®, on an order or an upgrade.** You bill them
through WHMCS; we bill you, on your wholesale statement. An upgrade performed here therefore
moves entitlements and the wholesale line, and touches no card — WHMCS has already taken your
client's money and computed its own proration.

## Your clients read the panel in their own language

Every word in the client-area panel and on the client buttons (Domain, Plan, Status, the
site's status, Purge Cache, Take Backup) comes from `lang/<code>.php` in the module, in all
the languages the platform ships. The module picks the client's own WHMCS language, then the
language they chose for the session, then your install's default; a language it does not ship
shows English. `lang/en.php` is the source; the other files are generated, so do not edit them.

## Sell SEO and AI products as addons

Sell Zinn® SEO Autopilot, AI Visibility, SEO data tools and done-for-you SEO to your hosting
clients as WHMCS **product addons**:

1. **Setup > Products/Services > Product Addons > Create New**, name it and set your price
   (what your client pays you).
2. On **Module Settings** choose **Zinn**, then pick the product in **SEO or AI product**. The
   list is read live from your account and shows each product's cost to you and the price you
   set in your Zinn® dashboard, so you can see your margin.
3. Offer the addon on your Zinn hosting products.

When the addon activates, the product is ordered for that client and billed to **you** at your
cost on your wholesale statement; your client is never charged by Zinn®. Terminating the addon
stops the product. Suspending, unsuspending or renewing the addon never touches the client's
hosting. A product group you switched off in your Zinn® dashboard is marked "[switched off]"
in the list and cannot be ordered.

## Hear about changes as they happen (webhook)

When we change one of your clients' services on our side (suspended, restricted, held after a
security finding, reactivated, deleted), the module can update the WHMCS service straight away,
so WHMCS never shows a state we have already changed. Set it up once per Zinn server:

1. Subscribe the module's address with `POST /v1/reseller/webhook-subscriptions`
   (`{"endpoint": "https://<your WHMCS>/modules/servers/zinn/webhook.php", "events": []}`,
   empty = every event).
2. The answer carries the signing secret **once**. Paste it into that Zinn server's
   **Access Hash** (Setup > Products/Services > Servers). The API key stays in Password.
3. We send one signed verification POST; the module answers it and the subscription becomes
   `active` (`GET /v1/reseller/webhook-subscriptions` shows it).

Every delivery is checked against the raw body and the Access Hash of each Zinn server; an
unsigned, altered or older-than-five-minutes POST is refused with 401 and changes nothing. A
signed one sets the service (the one whose username is the site id) to Pending, Active,
Suspended or Terminated, writes our plain words into the suspend reason, and logs it in the
Activity Log. A delivery older than the last one applied to that service changes nothing, so a
late retry never undoes a newer change. Cancelled and Fraud services are never touched: those
are your billing decisions. Delivery is at least once and retried; the service page's Zinn
status field always reads the live state, so a POST that never arrived is still visible there.

## What it does not do

This module has no privileged path into our platform. Every call it makes is a documented
endpoint any reseller can call with their own key —
[the API reference](https://zinndigital.com/developers/api) lists all of them. If it ever
needs something the public API cannot do, that is an API gap for us to close in the spec, not
a workaround to add here.

## Licence

GPL-2.0-or-later. Author: Neil Lock — CEO, Zinn Digital® Ltd — <https://zinndigital.com>

## Domain registrar module

`registrars/zinndomains/` is a separate WHMCS registrar module for domains held with Zinn Digital®: nameservers, transfer code and status sync. See [`registrars/README.md`](registrars/README.md). Install it to `modules/registrars/zinndomains/`.
