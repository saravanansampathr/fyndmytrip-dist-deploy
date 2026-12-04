// OTA kit: the shared pieces that make every one of the 54 templates a full
// travel storefront rather than a search box: an illustrated hero horizon per
// service, a promise strip under the search, coupon "tickets", a departures
// board of popular routes, destination postcards, payment marks, the From/To
// swap, and the results filters (stops, departure time, airline/operator),
// quick sort and best-value badges. Everything is coloured from the
// template's CSS variables, so a template keeps its own look. Styles live in
// css/kit.css.
import { esc, icon, money } from './ui.js';

// ---------------------------------------------------------------- hero horizon
// One silhouette band per service, drawn in currentColor at low opacity so it
// sits quietly on any hero background (brand colour, photo or plain).
const H = {
  sky: '<path class="k3" d="M0 150 C120 120 220 128 330 140 C470 155 560 112 700 118 C860 125 950 160 1100 146 C1240 133 1330 120 1440 128 V200 H0Z"/>',
  hills: '<path class="k2" d="M0 170 C160 120 260 128 380 150 C520 176 610 110 760 104 C900 98 1000 150 1130 156 C1260 162 1350 132 1440 120 V200 H0Z"/><path class="k1" d="M0 186 C200 160 360 176 520 182 C720 190 880 160 1060 166 C1240 172 1340 186 1440 180 V200 H0Z"/>',
  city: '<path class="k2" d="M0 200 V150 H60 V120 H96 V150 H130 V96 H170 V150 H210 V130 H250 V80 H286 V60 H300 V80 H330 V150 H380 V112 H430 V150 H470 V126 H520 V150 H560 V70 H604 V150 H650 V118 H700 V150 H740 V100 H790 V150 H836 V136 H880 V88 H920 V150 H970 V122 H1010 V150 H1050 V66 H1068 V50 H1080 V66 H1100 V150 H1150 V116 H1200 V150 H1250 V92 H1300 V150 H1350 V128 H1400 V150 H1440 V200Z"/><path class="k1" d="M0 200 V176 H1440 V200Z"/>',
  sea: '<path class="k2" d="M0 160 C90 150 150 170 240 160 C330 150 390 170 480 160 C570 150 630 170 720 160 C810 150 870 170 960 160 C1050 150 1110 170 1200 160 C1290 150 1350 170 1440 160 V200 H0Z"/><path class="k1" d="M1040 160 C1080 120 1180 112 1250 160Z M1150 132 C1146 104 1150 84 1160 66 M1160 66 C1140 58 1120 62 1104 74 M1160 66 C1180 56 1200 60 1214 72 M1160 66 C1150 50 1134 44 1118 46 M1160 66 C1172 50 1190 46 1204 50" stroke="currentColor" stroke-width="5" stroke-linecap="round" fill="none"/><circle class="k3" cx="300" cy="96" r="42"/>',
  peaks: '<path class="k2" d="M0 200 L140 120 L210 150 L330 60 L430 140 L520 104 L640 160 L760 70 L860 140 L960 96 L1080 156 L1200 84 L1310 150 L1440 110 V200Z"/><path class="k1" d="M0 200 L200 160 L380 186 L560 150 L760 184 L980 156 L1180 184 L1440 160 V200Z"/>',
  globe: '<g class="k2" fill="none" stroke="currentColor" stroke-width="3"><circle cx="1180" cy="150" r="120"/><ellipse cx="1180" cy="150" rx="60" ry="120"/><path d="M1060 150 H1300 M1076 90 H1284 M1076 210 H1284"/></g>',
  path: '<path d="M80 150 C380 20 760 30 1180 70" fill="none" stroke="currentColor" stroke-width="2.5" stroke-dasharray="2 10" stroke-linecap="round" class="k2"/><g transform="translate(1196 66) rotate(8)" class="k1"><path d="M-30 0 L22 -2 C30 -2 34 2 30 4 L-30 6 L-38 18 H-46 L-42 4 L-56 2 L-60 -6 H-54 L-46 -2 L-52 -20 H-44Z"/></g>',
  road: '<path class="k1" d="M0 192 H1440 V200 H0Z"/><path d="M0 196 H1440" stroke="var(--on-primary,#fff)" stroke-width="2" stroke-dasharray="26 22" opacity=".35"/>',
};
const SCENES = {
  flight: H.sky + H.path, hotel: H.city, bus: H.hills + H.road, cab: H.hills + H.road,
  holiday: H.sea, cruise: H.sea, activity: H.peaks, insurance: H.hills + H.globe, visa: H.globe + H.sky,
};
export const heroScene = (svc) => `<div class="k-scene" aria-hidden="true"><svg viewBox="0 0 1440 200" preserveAspectRatio="xMidYMax slice" fill="currentColor">${SCENES[svc] || H.hills}</svg></div>`;

// ---------------------------------------------------------------- promise strip
// Only promises the platform keeps for every booking; no invented ratings.
export const promises = () => `<section class="k-promise" aria-label="Why book with us"><div class="wrap"><ul>${[
  ['check', 'Instant confirmation', 'E-ticket or voucher by email in minutes'],
  ['tag', 'Taxes shown upfront', 'The price you pick is the price you pay'],
  ['lock', 'Secure payments', 'UPI, cards, net banking and wallet'],
  ['phone', 'Help when you travel', 'Talk to a person about any booking'],
].map(([i, t, d]) => `<li>${icon(i, 22)}<span><b>${t}</b><small>${d}</small></span></li>`).join('')}</ul></div></section>`;

// ---------------------------------------------------------------- coupons
const COUPON_FALLBACK = [
  { code: 'EARLYBIRD', title: 'Book 21 days ahead', body: 'Fares climb as seats sell. Lock today\'s price early.', tag: 'Tip' },
  { code: 'PAYUPI', title: 'Pay your way', body: 'UPI, cards, net banking or your wallet balance.', tag: 'Tip' },
];
export function couponTickets(list) {
  const items = list.length ? list.slice(0, 6).map((c) => {
    const v = Number(c.value ?? c.discount_value ?? 0);
    const off = /percent/.test(c.discount_type || '') ? `${v}% off` : v ? `${money(v)} off` : '';
    const mods = (c.applicable_modules || []).map((m) => m[0].toUpperCase() + m.slice(1) + (m.endsWith('s') ? '' : 's'));
    let until = '';
    if (c.valid_to) { try { const d = new Date(c.valid_to); until = '. Valid till ' + d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', ...(d.getFullYear() !== new Date().getFullYear() ? { year: 'numeric' } : {}) }); } catch { /* bad date */ } }
    return { code: c.code, title: off ? `${off} ${mods.length ? 'on ' + mods.join(', ').toLowerCase() : 'your booking'}` : (c.name || 'Special offer'), body: (c.description || (Number(c.min_booking_amount) ? `On bookings over ${money(c.min_booking_amount)}` : 'Apply the code at payment')) + until, tag: mods[0] || 'All trips', off };
  }) : COUPON_FALLBACK;
  return items.map((c) => `<article class="k-coupon"><div class="k-coupon-main"><span class="k-coupon-tag">${esc(c.tag)}</span><h3>${esc(c.title)}</h3><p>${esc(c.body)}</p></div><div class="k-coupon-stub">${c.off ? `<strong>${esc(c.off)}</strong>` : icon('star', 22)}<button type="button" class="k-code" data-copy-code="${esc(c.code)}" aria-label="Copy code ${esc(c.code)}">${esc(c.code)}</button></div></article>`).join('');
}
export function bindCoupons(root) {
  root.querySelectorAll('[data-copy-code]').forEach((b) => b.addEventListener('click', () => {
    try { navigator.clipboard?.writeText(b.dataset.copyCode); } catch { /* clipboard blocked */ }
    const was = b.textContent; b.textContent = 'Copied'; b.classList.add('ok'); setTimeout(() => { b.textContent = was; b.classList.remove('ok'); }, 1600);
  }));
}

// ---------------------------------------------------------------- departures board
const CITY = { DEL: 'New Delhi', BOM: 'Mumbai', BLR: 'Bengaluru', MAA: 'Chennai', GOI: 'Goa', HYD: 'Hyderabad', CCU: 'Kolkata', DXB: 'Dubai', SIN: 'Singapore', COK: 'Kochi' };
export function routesBoard(svc, rows, href) {
  const isFlight = svc.key === 'flight';
  return `<div class="k-board" role="list">${rows.map((p) => {
    const [a, b] = p;
    const left = isFlight ? `<b>${esc(a)}</b><small>${esc(CITY[a] || a)}</small>` : `<b>${esc(a)}</b>`;
    const right = b ? (isFlight ? `<b>${esc(b)}</b><small>${esc(CITY[b] || b)}</small>` : `<b>${esc(b)}</b>`) : `<small>${esc(svc.label)}</small>`;
    return `<a role="listitem" class="k-route" href="${href(p)}"><span class="k-ic">${icon(svc.icon, 18)}</span><span class="k-end">${left}</span>${b ? `<span class="k-line" aria-hidden="true"></span><span class="k-end">${right}</span>` : `<span class="k-end k-grow">${right}</span>`}<span class="k-go">Search ${icon('arrow', 16)}</span></a>`;
  }).join('')}</div>`;
}

// ---------------------------------------------------------------- destinations
const PLACES = [
  ['Goa', 'Beaches and old Portuguese quarters', 'sea'], ['Jaipur', 'Forts, bazaars and palace hotels', 'city'],
  ['Manali', 'Snow lines and apple orchards', 'peaks'], ['Kerala', 'Backwaters and tea hills', 'hills'],
  ['Dubai', 'Skyline, desert and shopping', 'city'], ['Bali', 'Temples, rice terraces and surf', 'sea'],
];
/** One silhouette band by name (sky, hills, city, sea, peaks, globe, path, road). */
export const scene = (k) => H[k] || H.hills;

export function postcards(hrefFor) {
  return `<div class="k-cards">${PLACES.map(([name, line, scene], i) => `<a class="k-card k-tone${i % 3}" href="${hrefFor(name)}"><div class="k-art" aria-hidden="true"><svg viewBox="0 0 1440 200" preserveAspectRatio="xMidYMax slice" fill="currentColor">${H[scene]}</svg></div><div class="k-card-body"><h3>${esc(name)}</h3><p>${esc(line)}</p><span class="k-card-go">Hotels &amp; holidays ${icon('arrow', 16)}</span></div></a>`).join('')}</div>`;
}

// ---------------------------------------------------------------- payment marks
const PAY = ['upi', 'visa', 'mastercard', 'rupay', 'amex'];
export const payMarks = () => `<div class="k-pay" aria-label="Accepted payment methods">${PAY.map((p) => `<img src="img/pay/${p}.png" alt="${p === 'upi' ? 'UPI' : p[0].toUpperCase() + p.slice(1)}" width="46" height="30" loading="lazy">`).join('')}</div>`;

// ---------------------------------------------------------------- From/To swap
export function bindSwap(root) {
  root.querySelectorAll('form[data-search]').forEach((f) => {
    if (f.classList.contains('sf-line') || f.querySelector('.k-swap')) return;
    const a = f.querySelector('[name=origin]'), b = f.querySelector('[name=destination]');
    if (!a || !b) return;
    const btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'k-swap'; btn.setAttribute('aria-label', 'Swap from and to'); btn.innerHTML = icon('swap', 16);
    btn.addEventListener('click', () => { [a.value, b.value] = [b.value, a.value]; btn.classList.toggle('turned'); });
    a.closest('label').classList.add('k-has-swap');
    a.closest('label').appendChild(btn);
  });
}

// ---------------------------------------------------------------- results filters
const SLOTS = [['early', 'Before 6 AM', 0, 6], ['morning', '6 AM – 12 PM', 6, 12], ['afternoon', '12 PM – 6 PM', 12, 18], ['night', 'After 6 PM', 18, 24]];
const depHour = (svc, o) => { if (!svc.times) return null; const h = parseInt(svc.times(o).dep, 10); return Number.isFinite(h) ? h : null; };
const minutes = (o) => Number(o.duration_minutes) || 0;

export function filterState() { return { stops: '', slot: '', carriers: [] }; }
export function applyFilters(svc, list, f) {
  return list.filter((o) => {
    if (f.stops === '0' && Number(o.stops)) return false;
    if (f.stops === '1' && Number(o.stops) !== 1) return false;
    if (f.slot) { const [, , lo, hi] = SLOTS.find((s) => s[0] === f.slot); const h = depHour(svc, o); if (h == null || h < lo || h >= hi) return false; }
    if (f.carriers.length && !f.carriers.includes(svc.title(o))) return false;
    return true;
  });
}

/** Cheapest / fastest / earliest tabs, each with its winning value. */
export function quickSort(svc, list, sort) {
  if (!list.length) return '';
  const cheap = Math.min(...list.map(svc.price));
  const tabs = [['price', 'Cheapest', money(cheap)]];
  if (list.some(minutes)) { const m = Math.min(...list.filter(minutes).map(minutes)); tabs.push(['fast', 'Fastest', `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`]); }
  if (svc.times) { const e = list.map((o) => svc.times(o).dep).filter(Boolean).sort()[0]; if (e) tabs.push(['early', 'Earliest', e]); }
  return `<div class="k-sorts" role="tablist" aria-label="Sort results">${tabs.map(([k, l, v]) => `<button type="button" role="tab" aria-selected="${sort === k}" class="${sort === k ? 'on' : ''}" data-qsort="${k}"><b>${l}</b><span>${esc(v)}</span></button>`).join('')}</div>`;
}
export function sorter(svc, key) {
  if (key === 'fast') return (a, b) => (minutes(a) || 1e9) - (minutes(b) || 1e9) || svc.price(a) - svc.price(b);
  if (key === 'early') return (a, b) => String(svc.times(a).dep).localeCompare(String(svc.times(b).dep));
  return null;
}

/** Filter controls; layout 'chips' (a bar above results) or 'panel' (sidebar). */
export function filterControls(svc, offers, f, layout) {
  if (!svc.times && !offers.some((o) => o.stops != null)) return '';
  const carriers = [...new Set(offers.map(svc.title))].map((c) => [c, Math.min(...offers.filter((o) => svc.title(o) === c).map(svc.price))]).sort((a, b) => a[1] - b[1]);
  const hasStops = svc.key === 'flight';
  const who = svc.key === 'flight' ? 'Airlines' : svc.key === 'bus' ? 'Operators' : 'Providers';
  const chip = (attr, val, on, label, sub = '') => `<button type="button" class="k-chip ${on ? 'on' : ''}" aria-pressed="${on}" ${attr}="${esc(val)}">${label}${sub ? `<small>${sub}</small>` : ''}</button>`;
  const stops = hasStops ? `<div class="k-fgroup"><h4>Stops</h4><div>${chip('data-fstops', '0', f.stops === '0', 'Non-stop')}${chip('data-fstops', '1', f.stops === '1', '1 stop')}</div></div>` : '';
  const slots = svc.times ? `<div class="k-fgroup"><h4>Departure</h4><div>${SLOTS.map(([k, l]) => chip('data-fslot', k, f.slot === k, l)).join('')}</div></div>` : '';
  const car = carriers.length > 1 ? `<div class="k-fgroup"><h4>${who}</h4><div>${carriers.slice(0, layout === 'panel' ? 12 : 6).map(([c, p]) => chip('data-fcar', c, f.carriers.includes(c), esc(c), money(p))).join('')}</div></div>` : '';
  const active = f.stops || f.slot || f.carriers.length;
  const reset = active ? `<button type="button" class="link k-reset" data-freset>Clear filters</button>` : '';
  return `<div class="k-filters k-filters-${layout}">${stops}${slots}${car}${reset}</div>`;
}
export function bindFilters(root, f, redraw) {
  root.querySelectorAll('[data-qsort]').forEach((b) => b.addEventListener('click', () => redraw({ sort: b.dataset.qsort })));
  root.querySelectorAll('[data-fstops]').forEach((b) => b.addEventListener('click', () => { f.stops = f.stops === b.dataset.fstops ? '' : b.dataset.fstops; redraw(); }));
  root.querySelectorAll('[data-fslot]').forEach((b) => b.addEventListener('click', () => { f.slot = f.slot === b.dataset.fslot ? '' : b.dataset.fslot; redraw(); }));
  root.querySelectorAll('[data-fcar]').forEach((b) => b.addEventListener('click', () => { const c = b.dataset.fcar; f.carriers = f.carriers.includes(c) ? f.carriers.filter((x) => x !== c) : [...f.carriers, c]; redraw(); }));
  root.querySelector('[data-freset]')?.addEventListener('click', () => { Object.assign(f, filterState()); redraw(); });
}

/** Badges for the best value in the current list (keyed by offer id). */
export function badges(svc, list) {
  const out = {};
  if (list.length < 2) return out;
  const add = (o, t) => { const k = String(svc.id(o)); (out[k] = out[k] || []).push(t); };
  add(list.reduce((a, b) => (svc.price(b) < svc.price(a) ? b : a)), 'Cheapest');
  const timed = list.filter(minutes);
  if (timed.length > 1) add(timed.reduce((a, b) => (minutes(b) < minutes(a) ? b : a)), 'Fastest');
  return out;
}

/** Summary line for the results header: "DEL → BOM · 10 Dec · 1 traveller". */
export function searchSummary(svc, q) {
  const places = svc.fields.filter((f) => f.kind === 'place').map((f) => q[f.name]).filter(Boolean);
  const date = svc.fields.find((f) => f.type === 'date');
  let when = '';
  if (date && q[date.name]) { try { when = new Date(q[date.name] + 'T00:00').toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short' }); } catch { /* bad date */ } }
  const n = svc.pax(q);
  return `<div class="k-summary"><span class="k-ic">${icon(svc.icon, 18)}</span><b>${places.map(esc).join(' → ') || esc(svc.label)}</b>${when ? `<span>${when}</span>` : ''}<span>${n} ${svc.key === 'hotel' ? 'guest' : svc.key === 'bus' ? 'seat' : 'traveller'}${n > 1 ? 's' : ''}</span></div>`;
}

/** Carrier monogram (airline / operator initials on a stable colour). */
export function monogram(name) {
  const n = String(name || '?');
  const ini = n.split(/\s+/).filter((w) => /^[A-Za-z]/.test(w)).slice(0, 2).map((w) => w[0]).join('').toUpperCase() || n[0];
  let h = 0; for (const c of n) h = (h * 31 + c.charCodeAt(0)) % 360;
  // A logo-sized tail-fin tile: same colour for the same carrier everywhere.
  return `<div class="thumb k-mono" style="--h:${h}" aria-hidden="true"><span>${esc(ini)}</span></div>`;
}
