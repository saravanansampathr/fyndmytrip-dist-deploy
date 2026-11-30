# UI/UX checks

Run on every pull request by `.github/workflows/ui-quality.yml`.

| File | What it does |
|---|---|
| `quality.js` | Guest flight booking from the home page to the confirmation (desktop + iPhone 13), checks the OTA pieces (service tabs, recent searches, date strip, sort tabs, phone summary bar and drawer), axe WCAG 2.1 AA on 13 pages, and that nothing scrolls sideways on a phone |
| `axe-baseline.json` | Allowed number of "serious" axe findings per page. Zero today; only lower it |
| `lighthouserc.json` + `serve_local.sh` | Lighthouse on home, a route landing page, the B2B page and a storefront template. Accessibility and SEO below 0.9 fail; performance and best practices warn |
| `screens.js` | Full-page screenshots of every public page and each booking step, desktop and phone (`OUT=dir node e2e/ux/screens.js`) |

Local run (API on :8010, portal :8020, storefront :8030, as in `e2e/run.sh`):

```bash
cd e2e/ux && npm ci && cd ../..
node e2e/ux/quality.js
LH_DIR=/tmp/lh bash e2e/ux/serve_local.sh && (cd e2e/ux && npx lhci autorun --config=lighthouserc.json)
```
