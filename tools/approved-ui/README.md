# Approved UI: the 12 approved FyndMyTrip designs as 24 templates

Source: the design handover Saravanan approved on 17 Dec 2026 (D01-D12, "first six and latest
six"). The PNGs are not in the repo; this folder implements them on the live code.

| File | What it is |
|---|---|
| `make_templates.py` -> `templates.json` | The 24 templates: 4 for FyndMyTrip's own site (logo colours #FF234F / #1E1C66), 20 for white-label partners. Each is a set of choices plus a palette, never only a recolour (asserted). |
| `approved_ui.src.js`, `approved_ui.css` | Portal layer, spliced in by `patch_approved_ui.py` (last UI layer in `tools/build_portal.sh`). Palette rules per template are generated into the CSS. |
| `../storefront/sync-templates.mjs` | Writes the approved family into `backend/config/whitelabel_templates.php` (listed first, `family` / `audience` / `approved_layout`). |
| `backend/app/Support/WhiteLabelTemplates.php` | Who may use which template; which template a site shows. |
| `e2e/approved_ui_e2e.js` | 136 checks: default, all 24 templates on desktop and phone, bottom bar, D10 dashboard, filters kept. |

## Rules

- FyndMyTrip (master) shows template 101 "FyndMyTrip Signature" (D01) until an admin picks another of the four. Its agents follow it.
- A partner chooses any template except FyndMyTrip's four (`PUT /tenants/{id}/whitelabel` refuses them; `/whitelabel/templates` hides them). A partner that never chose one keeps Classic Navy (template 1), and partners on an older template keep it until they switch. Agents under a partner follow the partner.
- A partner's own theme colours (White-label settings > Theme) still win over the template's palette.
- The template never changes which services a tenant can sell: service tabs, menus and the D10 shortcuts come from the same service list as before.
- `?ap=<id>` previews any of the 24 in that browser only; `?ap=0` ends it.
- Photos: the hero and offer pictures are the site's own licensed landmark photos (`frontend/img/visa`, Wikimedia Commons, credit shown in the hero). The handover's sample prices, badges, QR codes and claims are not used; offers, destinations, packages, wallet and bookings come from the live API.

## Design to screen

| Design | Where |
|---|---|
| D01 Signature desktop home | Home hero (navy banner, icon tabs on the search card, holiday panel), offers, destinations + recent searches, trust strip. Templates 101, 116, 120, 124, 126. |
| D04 Scenic lake home | Photo hero with the search inside, trending routes, recent searches beside destinations. 102, 112, 114, 117, 121, 125, 129. |
| D11 Floating search | Photo hero, pill tab bar on the card's edge, deal banners, app band (only with real store links), dark footer. 103, 111, 115, 119, 123, 128. |
| D02 Board | Centred hero, compact card, inspiration row. 104, 113, 118, 122, 127, 130. |
| D02-D06 boards | Results density per template (list / compact / roomy) on the existing results page; every filter and sort is unchanged. |
| D07 Mobile web | Phone home: vertical search fields, pill trip types, 5-column service grid, bottom bar (Home, My Trips, Offers, Support, Account). |
| D09 Customer app | App home: photo hero, service pills, From/To/Depart/Travellers card, Search Flights. |
| D10 Agent desktop | Dashboard top for agents, sub-agents and partner admins: hero with services, wallet / credit / markup / commission, recent bookings, quick actions; sidebar in the template's ink. |
| D08 / D12 Agent app | App colours follow the template (partner builds take the template palette when the partner set none). The agent app screens keep their current layout for now. |

Not drawn in the handover and still to approve: separate B2B mobile website, checkout and error screens per template, the older storefront (`storefront/`) pages, which still use their own catalogue.
