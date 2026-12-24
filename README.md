# Vetter Blocklist for Magento 2 and Adobe Commerce

Refuses logins, form submissions, API calls and card-testing attempts from IP addresses on the free
[Vetter](https://vetter.sh) blocklist. The list holds addresses seen attacking real servers, websites
and decoys, and is updated every hour.

- Module: `Vetter_Blocklist` · Composer package: `vetter/module-blocklist`
- Magento Open Source / Adobe Commerce 2.4.7 and 2.4.8, PHP 8.2 to 8.4
- License: GPL-2.0-or-later (the code). The list data has its own terms: free on your own systems,
  no resale or republishing. See <https://vetter.sh/terms.html>.

## What it does

Once you switch it on, the module downloads the list you choose from vetter.sh every hour through Magento
cron and checks the address of incoming requests against it. A listed address gets a plain
`403 Access denied` page (no theme, `Cache-Control: no-store`) that tells the visitor how to check and
delist their address. A lookup is a binary search in a compact file, so it adds almost nothing to a request.

It fails open: if a download fails the last good list is kept; with no good list nothing is blocked; if
the list could not be refreshed for 7 days blocking stops and the settings page shows a warning.
Loopback and private addresses, and anything on your allow list, are never refused.

## Install

With Composer (recommended). The package is not on Packagist yet, so add the GitHub repository first:

```bash
composer config repositories.vetter vcs https://github.com/vetter-sh/vetter-magento2
composer require vetter/module-blocklist:^1.0
bin/magento module:enable Vetter_Blocklist
bin/magento setup:upgrade
bin/magento setup:di:compile        # production mode only
bin/magento cache:flush
```

From a zip: unpack into `app/code/Vetter/Blocklist/` (so that `registration.php` sits in that folder),
then run the same `bin/magento` commands.

Then open **Stores › Configuration › Security › Vetter**, set **Enable Vetter** to Yes and save.
Nothing is downloaded before that. Magento cron must be running (it almost certainly already is).

## Settings

| Setting | What it does |
|---|---|
| Enable Vetter | Off by default. Nothing is downloaded or blocked until you turn it on. |
| List | All attacks, last 7 days (recommended) · All attacks, last 30 days · Magento attacks only, last 7 days · Website attacks only, last 7 days · Custom URL (Vetter Pro or your own) |
| Custom list URL | Used only with List = Custom. Must be https. Paste your Vetter Pro list URL (vetter.sh/pro/…) or any list with one IP or CIDR range per line. |
| Protect | Logins and forms (recommended) · Whole site. Whole site also blocks listed addresses from reading pages. |
| Allow list | One IP or CIDR per line, `#` comments allowed. Checked on save; invalid lines are rejected and listed. |
| Behind Cloudflare | No by default. Set to Yes only if your store uses Cloudflare. Check "Your IP" in the status block: if it shows a Cloudflare address, set this to Yes. |

Settings are global (default scope). The status block shows entries loaded, when the list was generated,
the last successful refresh, the last error, how many requests were refused (and since when), and your own
IP address with whether it is listed. If your address is listed, add it to the allow list first or you will
not be able to save settings or log in. **Refresh now** downloads the list immediately; saving the settings
with Vetter enabled does the same, and so does `bin/magento vetter:refresh`.

## What "Logins and forms" covers

"Logins and forms" = **(a)** login pages on any method **plus (b)** every request whose method is not
GET, HEAD or OPTIONS, anywhere on the site.

(a) Login pages, any method, GET included:

- Storefront: `customer/account/login`, `loginPost`, `create`, `createpost`, `forgotpassword`,
  `forgotpasswordpost`, `createpassword`, `resetpasswordpost`.
- Admin: the admin login screen, i.e. any admin URL requested while no admin user is signed in.

(b) Every POST, PUT, PATCH, DELETE (any method other than GET/HEAD/OPTIONS) in every area:
storefront, admin, REST (`/rest/…`), SOAP (`/soap/…`) and GraphQL (`/graphql`). That includes, without
chasing routes one by one:

- customer login, registration and password-reset submissions, admin login;
- contact form (`contact/index/post`), newsletter (`newsletter/subscriber/new`), product reviews
  (`review/product/post`), wishlist/compare/cart and checkout submissions;
- REST token endpoints `POST /rest/V1/integration/customer/token` and `/rest/V1/integration/admin/token`;
- card testing: `POST /rest/V1/guest-carts/:cartId/payment-information`,
  `/rest/V1/carts/mine/payment-information`, `PUT /rest/V1/guest-carts/:cartId/order`, `…/carts/mine/order`,
  and the same through SOAP;
- GraphQL mutations (`generateCustomerToken`, `setPaymentMethodOnCart`, `placeOrder`,
  `createCustomer`, …): Magento only accepts mutations over POST.

Read-only GET requests (catalog pages, GraphQL queries sent by GET, REST GETs) are not refused in this mode.

**Whole site** refuses every request from a listed address, in every area.

How it hooks in: one around-plugin on `Magento\Framework\App\FrontControllerInterface::dispatch`, declared
globally, so it runs in the frontend, adminhtml, webapi_rest, webapi_soap and graphql areas before routing.
REST and GraphQL get the same plain 403 page (it is returned before the web API layer runs, which keeps it
cheap and identical everywhere; API clients see HTTP 403). CLI commands and cron are never affected.

## Full page cache and Varnish

The plugin runs before Magento's built-in full page cache, so in Whole site mode a listed address is refused
even for pages the built-in cache would have served. Pages served by **Varnish** (or a CDN cache such as
Cloudflare) never reach PHP, so the module cannot refuse them. With Varnish in front, "Logins and forms" still
works fully (POST requests and login pages are not cached by Magento's VCL), but for Whole site coverage
block the list at the Varnish, web-server or CDN level too (for example an nginx `geo`/`deny` include or a
Varnish ACL built from the same list).

## Proxies, load balancers and CDNs

The client address comes from the same settings as Magento's own
`Magento\Framework\HTTP\PhpEnvironment\RemoteAddress`: `REMOTE_ADDR`, unless you have configured it to read
a proxy header. Behind a proxy, load balancer or CDN, configure it once in a small custom module's
`etc/di.xml` (or `app/etc/di.xml`):

```xml
<type name="Magento\Framework\HTTP\PhpEnvironment\RemoteAddress">
    <arguments>
        <argument name="alternativeHeaders" xsi:type="array">
            <!-- Cloudflare: HTTP_CF_CONNECTING_IP; most proxies: HTTP_X_FORWARDED_FOR -->
            <item name="x-forwarded-for" xsi:type="string">HTTP_X_FORWARDED_FOR</item>
        </argument>
        <!-- Optional: your proxies' public addresses (IPs or CIDR ranges for Vetter) -->
        <argument name="trustedProxies" xsi:type="array">
            <item name="lb1" xsi:type="string">203.0.113.10</item>
        </argument>
    </arguments>
</type>
```

Magento itself reads that header from any connection, and without `trustedProxies` it takes the left-most
`X-Forwarded-For` address, which the visitor writes. So Vetter adds its own guard (`Vetter\Blocklist\Model\ClientIp`,
which inherits the arguments above):

- A proxy header is used only when the connection itself (`REMOTE_ADDR`) comes from a proxy: a loopback or
  private address (a proxy or Varnish on the same host or network) or an address in `trustedProxies`. A header
  sent straight from any other address is ignored and `REMOTE_ADDR` is checked.
- In a list such as `X-Forwarded-For`, the right-most address that is not one of those proxies is taken.
  Proxies append on the right, so addresses a visitor puts on the left are ignored.

**Cloudflare.** Cloudflare is not trusted unless you set **Behind Cloudflare** to Yes (default No). With Yes,
a request that arrives from a Cloudflare edge address (<https://www.cloudflare.com/ips/>) is checked by its
`CF-Connecting-IP` header (no `alternativeHeaders` setup needed for that), and Cloudflare edges count as proxies
in `X-Forwarded-For`. With No, Cloudflare addresses are treated like any other public address, so behind
Cloudflare every visitor would show up as a Cloudflare address and nobody would be refused. The status block
shows a hint when your own connection comes from a Cloudflare address while the setting is No.

Private addresses count as proxies, so on a network shared with machines you do not control, put the proxy
in front of everything. Magento uses the same setting for order IPs and admin logs, so it is worth getting
right either way. The settings page shows the address Vetter sees for you.

## Emergency off

```bash
bin/magento config:set vetter/general/enabled 0
bin/magento cache:clean config
```

Or disable the module: `bin/magento module:disable Vetter_Blocklist && bin/magento cache:flush`.

## Uninstall

Installed with Composer:

```bash
bin/magento module:uninstall --remove-data Vetter_Blocklist   # --remove-data runs Setup/Uninstall.php
```

This removes the settings (`vetter/*` in `core_config_data`), pending cron jobs and `var/vetter/`.
Installed from a zip (`app/code`): run `bin/magento module:disable Vetter_Blocklist`, delete
`app/code/Vetter/Blocklist` and `var/vetter`, then remove the settings and pending jobs in the database
(add your table prefix if you use one):

```sql
DELETE FROM core_config_data WHERE path LIKE 'vetter/%';
DELETE FROM cron_schedule WHERE job_code = 'vetter_blocklist_refresh';
DELETE FROM setup_module WHERE module = 'Vetter_Blocklist';
```

## Files and data

- `var/vetter/list.bin`: the packed list (32 bytes per range); `meta.json`: entries, generated time, ETag,
  Last-Modified, fetch/check times, last error; `refused.json`: the refused counter; `lazy.stamp`: time of the
  last lazy refresh attempt. Nothing is written to the database per request.
- `var/` is outside the web root (`pub/`), and on stores whose web root is the Magento root Magento's own
  `var/.htaccess` denies it (on nginx, use Magento's sample config, which serves only `pub/`). A Vetter Pro
  list is never web-reachable.
- The refused counter is one small JSON object (under 64 bytes), updated under an exclusive file lock, so
  concurrent refused requests are counted exactly and the file cannot grow.
- Cron job `vetter_blocklist_refresh` (group `default`), hourly. If cron has not refreshed the list for
  2 hours, the next web request refreshes it after the response is sent. The attempt time is recorded under
  a file lock before the download starts, so at most one attempt runs per 5 minutes however many requests arrive.

## Downloads

One HTTPS GET with TLS verification, 15 s timeout, no redirects (a redirect is reported as an error: use the
final `https://` address), at most 8 MB and 200,000 entries. A custom URL must be a public host: URLs that
point to, or resolve to, a loopback, private or link-local address are refused, and the download connects to
the address that was checked. On any failure the last good list is kept.

## Privacy

The module downloads the list from vetter.sh hourly; it sends nothing about your site or visitors.
vetter.sh sees the server's IP address and the User-Agent `Vetter-Magento/1.0.2 (+https://vetter.sh)`.
Requests are a single HTTPS GET with TLS verification and, after the first download, `If-None-Match` /
`If-Modified-Since` so an unchanged list costs almost nothing.

## Delisting

Visitors who are refused are told to check their address at <https://vetter.sh> and email
delist@vetter.sh.

## Changelog

### 1.0.2

- The Composer package is now `vetter/module-blocklist` (was `vetter-sh/module-blocklist`), the same vendor
  as the other Vetter modules. No code changes.

### 1.0.1

- Proxy headers are only trusted from local, private or `trustedProxies` connections, and the right-most
  untrusted `X-Forwarded-For` address is used (Magento alone trusts the header from any address).
- New setting **Behind Cloudflare** (default No): only with Yes are Cloudflare edges trusted for
  `CF-Connecting-IP` and as `X-Forwarded-For` hops. The status block hints when you connect through Cloudflare
  while it is No.
- Downloads: 8 MB cap, 200,000 entries max, custom URLs to internal addresses refused, redirects reported.
- Lazy refresh: the 5-minute limit now holds across concurrent requests (file lock).
- Refresh now also checks the admin form key; the 403 page sends `X-Content-Type-Options: nosniff`.
- The refused counter is read under a lock.
- README: zip uninstall steps fixed (Magento has no `config:delete` command).
- List core: addresses are validated before `inet_pton()` (no silenced warnings; strings with NUL bytes no
  longer raise an error).

### 1.0.0

- First release.

## License

GPL-2.0-or-later. See `LICENSE`. List data: <https://vetter.sh/terms.html>.
