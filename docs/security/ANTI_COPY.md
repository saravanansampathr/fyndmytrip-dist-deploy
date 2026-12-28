# Copy and clone protection (Dec 25 2026)

Saravanan asked that nobody can copy the website's content, reverse-engineer the
product, or give the site's address to an AI tool and get a clone. This page says
what is in place, what it can and can't stop, and what is left for the owner.

**The honest limit:** anything a browser shows can still be seen, saved and
retyped by a determined person. These measures make copying slow, visible and
legally clear, and they keep the parts that matter (prices, margins, suppliers,
business rules) on the server, where nobody outside can read them.

## In place (security release 7)

| Layer | What it does |
|---|---|
| Prices and rules stay on the server | Markups, commissions, supplier costs and routing are worked out only in the API. Results carry the selling price only (`net_amount`, `markup_amount` and supplier price comparisons are already withheld from anyone without `pricing.view_margin`). |
| **Supplier names hidden** (`HideSupplierCodes`) | Guests, travellers and agents see a stand-in such as `sp_6e8585a2e8` instead of TBO, TRIPJACK or AKBAR. The stand-in turns back into the real code on hold, price check and seat map requests, so booking works as before. Platform staff, white-label owners and margin viewers keep the real codes. `OWN_INVENTORY` is unchanged. |
| **AI search allowed, AI training refused** | On Dec 25 the owner chose to allow AI search, so ChatGPT search, Claude, Perplexity, DuckDuckGo's assistant, Mistral and You.com may read public pages (OAI-SearchBot, ChatGPT-User, Claude-SearchBot, Claude-User, PerplexityBot, Perplexity-User, DuckAssistBot, MistralAI-User, YouBot, meta-externalfetcher). Someone who pastes a page's link into one of those assistants gets an answer from that page. Training crawlers stay refused. |
| **AI training crawlers refused by the API** (`BlockAiCrawlers`) | GPTBot, ClaudeBot, CCBot, Bytespider, Amazonbot, Meta's training crawler and others get 403 from the API (list in `config/security.php` → `ai_crawlers`, or `SECURITY_AI_CRAWLERS` in `.env`). The phone app and partner API are not affected. |
| **AI training crawlers refused by the website** (`patch_anticopy.py` → `.htaccess`) | The same crawlers, plus scraping tools (python-requests, Scrapy, HeadlessChrome, HTTrack and similar), get 403 on every page except robots.txt. Google, Bing, AI search and link previews (WhatsApp, Facebook, X, LinkedIn) still work. |
| robots.txt (`seo.php`) | Tells AI training crawlers `Disallow: /` (plus the Google-Extended and Applebot-Extended training opt-outs) and states that content may not be copied or used to train AI. It no longer lists the back-office pages (that list was a map of the product); those pages already tell search engines `noindex, nofollow` themselves. |
| No-AI-training signals | `X-Robots-Tag: noai, noimageai` and `tdm-reservation: 1` on every page, and `/.well-known/tdmrep.json` (W3C TDM reservation, recognised under EU text-and-data-mining law). |
| Source maps | None are shipped, and `*.map` is refused by `.htaccess` in case one is ever uploaded. The website bundle is already minified. |
| Light deterrents (`fmt-guard.js`) | Pictures can't be dragged off or right-click saved. The browser console shows a copyright notice and an anti-scam warning. Text stays selectable, so travellers can still copy a PNR or address. |
| Search and API limits (already in place) | Every search needs the bot check and is limited per person or network per minute; the whole API has an overall limit. |
| Phone app | Built with Hermes (Expo SDK 58), so the app ships compiled bytecode rather than readable JavaScript. |

## Left for the owner

1. **Cloudflare in front of the site and API.** Cloudflare's "Block AI bots"
   switch and bot score catch crawlers that lie about who they are, which no
   `.htaccess` rule can. This needs the DNS moved to Cloudflare (host setting).
2. **Terms wording.** Suggested clause for the Terms page (not added; it is a
   legal text, so it is yours to approve):

   > *Use of this site.* All content on this site, including text, pictures,
   > prices, itineraries, designs, software and data, belongs to Afynd Pvt Ltd
   > or its licensors. You may use the site only to look up and book travel for
   > yourself or your customers. You may not copy, scrape, crawl, frame,
   > reproduce or resell any part of it, use automated tools to collect data
   > from it, use it to train or prompt artificial-intelligence systems, or use
   > it to build a competing product, without our written permission.

3. **Watermarks on photos.** Not switched on: a watermark changes how every
   holiday and hotel photo looks. It can be added for new uploads behind one
   setting if you want it.
4. **Back-office code in the public bundle.** The admin screens are compiled into
   the same website bundle as the public pages, so their layout can be read by
   anyone who downloads it (never the data or the rules behind them). Splitting
   them into a bundle that only loads after a staff sign-in needs the website's
   source project, which is not in this repository.
5. **Android code shrinking (R8)** can be turned on for release builds with
   `expo-build-properties`; it makes the native part harder to read but needs a
   new app build and a round of testing.
