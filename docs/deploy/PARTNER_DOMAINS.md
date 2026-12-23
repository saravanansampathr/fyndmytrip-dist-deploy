# Adding a white-label partner's domain

Every partner site runs on the same server and the same website files as FyndMyTrip.
The domain only has to reach the server, be known to cPanel, have a certificate, and be
saved on the partner's account in the portal. Four steps, in this order.

Server IP: **103.86.176.168**
Website folder in cPanel: **demo** `~/demo.fyndmytrip.com` · **live** `~/fyndmytrip.com`

## 1. DNS: one A record

| Type | Host (name) | Value | TTL |
|---|---|---|---|
| A | the partner's host, e.g. `book` for book.acmetravel.com, or `@` for acmetravel.com | `103.86.176.168` | 300 (5 minutes) |
| A (optional) | `www.book` (or `www`) | `103.86.176.168` | 300 |

No TXT, CNAME or MX record is needed for the website. Leave the domain's mail records alone.

Where the DNS is:

- **In our cPanel** (domains on this account, e.g. fyndglobal.in): cPanel → **Zone Editor** →
  the domain → **Manage** → **+ Add Record** → A record as above. If the name already has an A
  record, edit it instead of adding a second one.
- **At the partner's registrar or DNS host** (GoDaddy, Hostinger, etc.): the partner adds the
  record in their DNS settings.
- **On Cloudflare**: add the record with the cloud **grey (DNS only)**. It can be turned orange
  (proxied) after step 3, with SSL mode **Full**.

Check it: `dig +short A book.acmetravel.com` shows `103.86.176.168` (usually within minutes).

## 2. cPanel: add the domain on the website folder

cPanel → **Domains** → **Create A New Domain**

- Domain: `book.acmetravel.com`
- Untick "Share document root" and set the document root to the website folder above
  (`demo.fyndmytrip.com` for a demo test, `fyndmytrip.com` for live).
- **Submit**.

If cPanel says *"A DNS entry for the domain already exists"*, the name is held by another hosting
account (it happened with ota.fyndglobal.in, which was set up as its own account on another
MilesWeb server). MilesWeb support has to remove that account or zone first.

## 3. Check and certificate: one command

cPanel → **Terminal**:

    bash ~/deploy-uploads/ops/add-partner-domain.sh book.acmetravel.com demo     # or live

It checks the A record, checks that cPanel serves the domain from the right website folder,
asks AutoSSL for the certificate and waits for it (up to 20 minutes). Each line says OK or STOP
with the exact fix. Run it again after any fix. (Script source: deploy/ops/add-partner-domain.sh.
This cPanel's terminal cannot create domains itself, so step 2 stays a form.)

## 4. Portal: save the domain on the partner's account

Portal → **Tenants** → the partner → **Site** (White-label settings) → **My own custom domain** →
type `book.acmetravel.com` → **Save white-label settings** → **Verify DNS** (shows *verified*
when the A record points here).

The partner's logo, colours, template and prices then show on their domain on desktop and phone.
Payments: add the domain as an allowed website in Razorpay/Stripe before taking real payments there.
Their own Android/iOS app is a separate build from the portal's **Mobile app** page
(mobile/WHITE_LABEL.md).

## Partners on our domain instead

`acmetravel.fyndmytrip.com` needs no DNS work by the partner: choose **Subdomain of
.fyndmytrip.com** on the same page. On live this needs the `*.fyndmytrip.com` wildcard
(docs/deploy/DOMAINS.md).

## Removing a test domain

Portal: clear the custom domain on the tenant (or suspend the [TEST] tenant). cPanel → Domains →
remove the domain. Zone Editor: delete or repoint the A record.
