// Optional passport upload on the traveller form (international flights,
// insurance abroad, visas). The reader itself is served by the API at
// /ocr/fmt-passport.js, so the portal, every storefront and the app share
// one copy. It reads the passport on the device, the API checks and stores
// it (encrypted), and the traveller reviews and edits before it fills in.
import { API_BASE, auth } from './api.js';

const cfg = window.FMT_CONFIG || {};
const OCR = API_BASE.replace(/\/api$/, '') + '/ocr/';
let loading = null;

function load() {
  if (window.FmtPassport) return Promise.resolve(window.FmtPassport);
  return loading || (loading = new Promise((ok, no) => {
    const s = document.createElement('script');
    s.src = OCR + 'fmt-passport.js?v=20261202'; s.async = true;
    s.onload = () => ok(window.FmtPassport);
    s.onerror = () => { loading = null; no(new Error('Could not load the passport reader. Check your connection and try again.')); };
    document.head.appendChild(s);
  }));
}

// Is this destination outside India? (insurance / free-text destinations)
export const abroad = (dest) => !!dest && !/^\s*(india|domestic|within india)\b/i.test(String(dest));

/** Mounts the upload box in `slot`; onConfirm(fields, scan) fills the form. */
export function mountPassport(slot, { module, travelDate, onConfirm, onRemove }) {
  load().then((P) => {
    P.configure({ apiBase: API_BASE, assetBase: OCR, authToken: () => auth.token, headers: { 'X-Storefront-Host': cfg.storefrontHost || location.host } });
    P.mount(slot, { module, travelDate, title: 'Upload passport (optional)', hint: 'Photo or PDF of the photo page, any country. We read it, fill in this traveller\'s details and you check them before paying.', onConfirm, onRemove });
  }).catch((e) => { slot.innerHTML = `<p class="muted small">${e.message}</p>`; });
}

/** Writes confirmed passport fields into a traveller block's inputs. */
export function fillBlock(block, values) {
  Object.entries(values).forEach(([name, v]) => {
    const i = block.querySelector(`:scope [name="${name}"]:not([data-fpp] *)`);
    if (!i || v === undefined || v === null) return;
    if (i.tagName === 'SELECT' && ![...i.options].some((o) => o.value === v)) return;
    i.value = v;
    i.dispatchEvent(new Event('input', { bubbles: true }));
  });
}
