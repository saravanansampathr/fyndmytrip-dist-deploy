# SEO: every page as search engines see it

Every public address on the website (and on each white-label partner's site)
is answered by `seo.php` (built from `tools/seo/seo.php`) before the app
starts. Search engines get a full page without running JavaScript:

- a unique `<title>` and meta description (≤160 characters);
- `canonical` on the site's own address (partner domain on partner sites);
- robots rule: public pages `index, follow`, sign-in pages `noindex, follow`,
  account / checkout / booking pages `noindex, nofollow`, unknown pages a real
  404 with `noindex`;
- Open Graph and Twitter tags with the page image;
- one JSON-LD `@graph`: TravelAgency (the site's own name, logo, contact),
  WebSite + search box (home), WebPage, BreadcrumbList and the page's own data
  (Product/TouristTrip with price and approved-review rating for packages,
  ItemList for destination pages, Service + FAQPage for visa countries);
- a headline and readable text, links to the main sections and the footer.

## Where the data comes from

| Pages | Source |
|---|---|
| Home, service pages, flight/bus/hotel route pages, about, policies | `tools/seo/seo_data.py` (built into `frontend/seo/pages.json`) |
| `/packages/<slug>` (every holiday package) | API `GET /api/seo/page`, live from the database |
| `/holidays/<place>-tour-packages` (one per destination) | API, packages a guest can book there |
| `/visa/<country>-visa` (one per visa country) | API, live visa products |
| CMS pages, contact page | API (Website content) |
| Admin overrides | Website content → SEO (`meta_title`, `meta_description` per path) |

The API (`backend/app/Domains/Seo`) always answers for the site the visitor
is on (the host), with the public guest price, and hides pages whose module
is switched off or whose package is draft, expired or partner-only.

`/sitemap.xml` lists the fixed pages plus every package, destination, visa
country and CMS page for that host; `/robots.txt` names that host's sitemap.

## In the app

`tools/seo/patch_seo_client.py` keeps the tab title, description, canonical,
Open Graph tags and robots rule in step on every in-app page change, adds the
`/holidays/<place>-tour-packages` and `/visa/<country>-visa` routes, and uses
the partner's brand on partner sites. The storefront (`/store/`) gets its home
tags and crawler text from `seo.php`; its booking steps never undo them.

## Demo site stays hidden

Decision (Saravanan, 2026-12-04): only the live site is indexed. On the demo
API set `SEO_ALLOW_INDEXING=false` in `.env`; every demo page then says
`noindex, follow` (server and app), sitemaps still work for testing.
Live (fyndmytrip.com): leave it unset (default true).

## Checks

- `php artisan test --filter=SeoPagesTest` (API)
- `WEB_URL=http://127.0.0.1:8040 python3 e2e/seo_e2e.py` crawls every sitemap
  URL like Googlebot on the main site and a partner site (see the file header
  for the local setup with `e2e/seo_router.php`).
