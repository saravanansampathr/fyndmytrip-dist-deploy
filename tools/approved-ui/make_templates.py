#!/usr/bin/env python3
"""Writes templates.json: the 24 templates built from the 12 approved FyndMyTrip
designs (D01-D12, Dec 2026 handover). Edit the rows here, then run
    python3 tools/approved-ui/make_templates.py
and rebuild (tools/build_portal.sh, tools/storefront/sync-templates.mjs).

Each template is one set of choices, never only a recolour:
  home     d01 banner + promo panel, d04 scenic photo, d11 floating card, d02 board
  search   tabs (icon tabs on the card), underline, pills (tab bar over the card), split (search
           beside a picture), compact
  results  list, compact, roomy
  header   light, brand (coloured bar)
  footer   light, navy, dark
  b2b      dark (D10 sidebar in the ink colour), light (white sidebar)
  app      d09 (customer app) palette; agent app always D08/D12
audience: admin = FyndMyTrip's own site (logo colours), tenant = white-label partners.
"""
import json
from pathlib import Path

# id, name, audience, ref, home, search, results, header, footer, b2b, cta, ink, accent, bg, font, radius, img, note
ROWS = [
 (101, 'FyndMyTrip Signature', 'admin', 'D01', 'd01', 'tabs', 'list', 'light', 'light', 'dark', '#ff234f', '#1e1c66', '#ff234f', '#f6f7fb', 'inter', 14, 'tropic', 'The approved FyndMyTrip home: navy banner with a holiday panel, icon tabs on the search card, offers, destinations and recent searches.'),
 (102, 'FyndMyTrip Scenic', 'admin', 'D04', 'd04', 'underline', 'list', 'light', 'navy', 'dark', '#ff234f', '#1e1c66', '#ff234f', '#f6f7fb', 'inter', 12, 'lake', 'Wide scenic photo behind the search, trending routes, picture offers, recent searches beside the destinations.'),
 (103, 'FyndMyTrip Horizon', 'admin', 'D11', 'd11', 'pills', 'compact', 'light', 'dark', 'dark', '#ff234f', '#1e1c66', '#ff234f', '#ffffff', 'poppins', 16, 'sunset', 'Photo hero with the search card floating in the middle, deal banners and an app band.'),
 (104, 'FyndMyTrip Board', 'admin', 'D02', 'd02', 'compact', 'roomy', 'brand', 'light', 'light', '#ff234f', '#1e1c66', '#ff234f', '#f4f6fa', 'inter', 10, 'tropic', 'Compact board layout: centred hero, slim search card, inspiration row and recent searches.'),
 (111, 'Sunset Horizon', 'tenant', 'D11', 'd11', 'pills', 'list', 'light', 'dark', 'dark', '#f97316', '#1d3a8a', '#f97316', '#ffffff', 'poppins', 14, 'sunset', 'The D11 floating search in orange and deep blue.'),
 (112, 'Ocean Blue', 'tenant', 'D07', 'd04', 'split', 'list', 'light', 'navy', 'dark', '#1d4ed8', '#0b2e6f', '#38bdf8', '#f3f7fd', 'inter', 14, 'tropic', 'D07 mobile style on every screen: search beside a holiday picture, blue buttons.'),
 (113, 'Violet App', 'tenant', 'D09', 'd02', 'pills', 'roomy', 'brand', 'light', 'dark', '#5b3df5', '#2e1a87', '#a78bfa', '#f6f5ff', 'poppins', 18, 'tropic', 'D09 app look: violet bar, pill tabs, roomy result cards.'),
 (114, 'Agent Blue', 'tenant', 'D10', 'd04', 'tabs', 'compact', 'light', 'navy', 'dark', '#2563eb', '#0f172a', '#22c55e', '#f5f7fb', 'inter', 10, 'lake', 'D10 agent workspace colours for B2B-first brands, compact results.'),
 (115, 'Indigo Partner', 'tenant', 'D12', 'd11', 'underline', 'roomy', 'brand', 'dark', 'dark', '#4f46e5', '#1e1b4b', '#818cf8', '#f5f5ff', 'manrope', 16, 'sunset', 'D12 partner app indigo with a floating search card.'),
 (116, 'Crimson Coast', 'tenant', 'D01', 'd01', 'underline', 'compact', 'light', 'dark', 'light', '#e11d48', '#111827', '#e11d48', '#fafafa', 'inter', 12, 'lake', 'D01 banner in crimson and charcoal.'),
 (117, 'Teal Island', 'tenant', 'D04', 'd04', 'pills', 'roomy', 'light', 'light', 'light', '#0d9488', '#0f3d3e', '#2dd4bf', '#f0fbfa', 'quicksand', 20, 'tropic', 'Island-holiday teal over a scenic photo.'),
 (118, 'Emerald Trails', 'tenant', 'D02', 'd02', 'tabs', 'list', 'light', 'navy', 'light', '#059669', '#064e3b', '#f59e0b', '#f3faf6', 'lexend', 12, 'lake', 'Board layout in green for nature and trekking brands.'),
 (119, 'Violet Luxe', 'tenant', 'D11', 'd11', 'compact', 'list', 'brand', 'navy', 'dark', '#7c3aed', '#2e1065', '#f0abfc', '#faf7ff', 'playfair', 18, 'sunset', 'Luxury purple with a slim floating search.'),
 (120, 'Saffron Yatra', 'tenant', 'D01', 'd01', 'pills', 'roomy', 'brand', 'dark', 'dark', '#ea580c', '#431407', '#fbbf24', '#fff8f1', 'poppins', 10, 'tropic', 'Pilgrimage and heritage India: saffron banner, pill tabs.'),
 (121, 'Sky Atlas', 'tenant', 'D04', 'd04', 'split', 'compact', 'light', 'dark', 'light', '#0284c7', '#082f49', '#38bdf8', '#f0f8fd', 'inter', 14, 'lake', 'Sky blue scenic home with search beside the picture.'),
 (122, 'Rose Honeymoon', 'tenant', 'D07', 'd02', 'underline', 'list', 'light', 'light', 'light', '#db2777', '#500724', '#f9a8d4', '#fff6fa', 'playfair', 22, 'tropic', 'Honeymoon and weddings in rose.'),
 (123, 'Midnight Neon', 'tenant', 'D10', 'd11', 'tabs', 'roomy', 'brand', 'dark', 'dark', '#6366f1', '#0b1020', '#22d3ee', '#f5f6fb', 'manrope', 12, 'sunset', 'City breaks: midnight bar, neon indigo buttons.'),
 (124, 'Gold Concierge', 'tenant', 'D01', 'd01', 'compact', 'list', 'brand', 'dark', 'dark', '#b8860b', '#1c1917', '#d4a017', '#fbf9f4', 'playfair', 6, 'lake', 'Premium concierge in gold and black.'),
 (125, 'Forest Trek', 'tenant', 'D04', 'd04', 'compact', 'roomy', 'brand', 'navy', 'light', '#15803d', '#14532d', '#f59e0b', '#f5faf3', 'lexend', 8, 'lake', 'Adventure brands: forest green, roomy cards.'),
 (126, 'Coral Breeze', 'tenant', 'D09', 'd01', 'pills', 'list', 'light', 'light', 'light', '#f43f5e', '#1f2937', '#fb923c', '#fff7f7', 'quicksand', 18, 'tropic', 'Leisure brands: coral pills on the D01 banner.'),
 (127, 'Steel Corporate', 'tenant', 'D10', 'd02', 'split', 'compact', 'brand', 'navy', 'light', '#0ea5e9', '#334155', '#0ea5e9', '#f8fafc', 'inter', 6, 'lake', 'Corporate travel desks: steel bar, compact fares.'),
 (128, 'Aqua Islands', 'tenant', 'D07', 'd11', 'split', 'roomy', 'light', 'light', 'light', '#06b6d4', '#164e63', '#22d3ee', '#f0fcfe', 'quicksand', 24, 'tropic', 'Maldives and islands: aqua, search beside the picture.'),
 (129, 'Plum Night', 'tenant', 'D12', 'd04', 'tabs', 'list', 'brand', 'dark', 'dark', '#9333ea', '#3b0764', '#e879f9', '#faf5ff', 'poppins', 16, 'sunset', 'Nightlife and festivals in plum.'),
 (130, 'Sunflower Budget', 'tenant', 'D09', 'd02', 'pills', 'compact', 'light', 'navy', 'light', '#ca8a04', '#1f2937', '#ca8a04', '#fffdf3', 'lexend', 14, 'tropic', 'Budget and backpacker yellow with compact results.'),
]
KEYS = ['id', 'name', 'audience', 'ref', 'home', 'search', 'results', 'header', 'footer', 'b2b', 'cta', 'ink', 'accent', 'bg', 'font', 'radius', 'img', 'description']

# Blends: a template that takes parts of a second design. 103 is D11 (photo hero, floating
# pill-tab search card, picture deals, app band, dark footer) with D04's trending routes
# under the search and recent searches beside the destinations (Saravanan, 19 Dec 2026).
BLENDS = {103: {'blend': 'd04', 'name': 'FyndMyTrip Horizon Scenic',
                'description': 'D11 photo hero and floating search card, with D04 trending routes and recent searches beside the destinations.'}}


def main():
    out = [dict(zip(KEYS, r)) for r in ROWS]
    for t in out:
        t.update(BLENDS.get(t['id'], {}))
    ids = [t['id'] for t in out]
    assert len(set(ids)) == len(ids), 'duplicate id'
    combos = [(t['home'], t['search'], t['results'], t['header'], t['footer'], t['b2b'], t['cta']) for t in out]
    assert len(set(combos)) == len(combos), 'two templates are the same'
    layouts = [(t['home'], t['search'], t['results'], t['header'], t['footer']) for t in out]
    assert len(set(layouts)) == len(layouts), 'two templates share every layout choice (only a recolour)'
    assert sum(t['audience'] == 'admin' for t in out) == 4 and len(out) >= 24
    Path(__file__).with_name('templates.json').write_text(json.dumps(out, indent=1) + '\n', encoding='utf-8')
    print(f'{len(out)} templates written')


if __name__ == '__main__':
    main()
