// Every page of the booking flow, each in all of its layout variants.
// Pages render HTML then bind their events; navigation is hash based so the
// storefront needs only an SPA fallback (or none) on the host.
import { SERVICES, ORDER, defaults } from './services.js';
import { api, auth, store } from './api.js';
import { esc, icon, money, fmtDate, toast, fx, charging, inr } from './ui.js';
import { searchForm, readForm } from './chrome.js';
import { gatewayCheckout } from './checkout.js';
import { progress, trust, consent, confirmExtras, bindConfirm } from './ota.js';
import { TEMPLATES, AXES } from './templates.js';
import { remember, recentHtml, bindRecent, dateStrip } from './recent.js';
import * as kit from './kit.js';
import * as home2 from './home.js';
import { mountPassport, fillBlock } from './passport.js';
import * as paxr from './pax.js';
import * as single from './pax-names.js';

export const go = (hash) => { location.hash = hash; };
const qs = (o) => new URLSearchParams(o).toString();
const busy = (btn, on, label) => { if (!btn) return; btn.disabled = on; if (on) { btn.dataset.label = btn.innerHTML; btn.innerHTML = `<span class="spin"></span>${label || 'Please wait…'}`; } else if (btn.dataset.label) btn.innerHTML = btn.dataset.label; };

// ---------------------------------------------------------------- home
const HEADLINES = {
  flight: ['Fly anywhere, for less', 'Compare fares across airlines and book in minutes.'],
  hotel: ['Stays you will love', 'Hotels, resorts and homestays with instant confirmation.'],
  bus: ['Your seat, your journey', 'Pick your exact seat on thousands of bus routes.'],
  cab: ['Outstation cabs, door to door', 'Sedans, SUVs and hatchbacks with transparent per-km pricing.'],
  holiday: ['Holidays, fully planned', 'Hand-picked packages with stays, transfers and sightseeing.'],
  cruise: ['Set sail', 'Ocean and river cruises with every cabin class.'],
  activity: ['Things to do', 'Tours, experiences and activities wherever you go.'],
  insurance: ['Travel protected', 'Medical, baggage and trip cover from trusted insurers.'],
  visa: ['Visas made simple', 'Apply online with expert review and status updates.'],
};
const POPULAR = {
  flight: [['DEL', 'BOM'], ['BLR', 'DEL'], ['BOM', 'GOI'], ['MAA', 'BLR']],
  hotel: [['Goa'], ['Jaipur'], ['Manali'], ['Udaipur']],
  bus: [['Chennai', 'Bengaluru'], ['Mumbai', 'Pune'], ['Delhi', 'Jaipur'], ['Hyderabad', 'Vijayawada']],
  cab: [['Chennai', 'Pondicherry'], ['Bengaluru', 'Mysuru'], ['Delhi', 'Agra'], ['Mumbai', 'Lonavala']],
  holiday: [['Kashmir'], ['Kerala'], ['Goa'], ['Bali']],
  cruise: [['Chennai', 'Colombo'], ['Mumbai', 'Goa'], ['Kochi', 'Lakshadweep'], ['Singapore', 'Phuket']],
  activity: [['Goa'], ['Dubai'], ['Singapore'], ['Rishikesh']],
  insurance: [['Thailand'], ['Dubai'], ['Europe'], ['USA']],
  visa: [['Singapore'], ['Indonesia'], ['Thailand'], ['United Arab Emirates']],
};

export async function home(root, ctx) {
  const svc = SERVICES[ctx.svc];
  const [h1, sub] = HEADLINES[ctx.svc];
  const v = ctx.t.layout.hero;
  const form = searchForm(ctx);
  let hero;
  switch (v) {
    case 'split': hero = `<section class="hero hero-split"><div class="wrap"><div class="hero-copy"><span class="eyebrow">${esc(ctx.brand.name)}</span><h1>${h1}</h1><p>${sub}</p><ul class="ticks"><li>${icon('check', 16)} Best-fare guarantee</li><li>${icon('check', 16)} 24×7 support</li><li>${icon('check', 16)} Secure payments</li></ul></div><div class="hero-card">${form}</div></div></section>`; break;
    case 'line': hero = `<section class="hero hero-line"><div class="wrap"><h1>${h1}</h1>${form}<p class="muted">${sub}</p></div></section>`; break;
    case 'stack': hero = `<section class="hero hero-stack"><div class="wrap narrow"><h1>${h1}</h1><p>${sub}</p><div class="hero-card">${form}</div></div></section>`; break;
    case 'icons': hero = `<section class="hero hero-icons"><div class="wrap"><h1>What would you like to book?</h1><div class="hero-card">${form}</div></div></section>`; break;
    case 'wizard': hero = `<section class="hero hero-wizard"><div class="wrap"><div class="hero-copy"><h1>${h1}</h1><p>${sub}</p></div><div class="hero-card">${form}</div></div></section>`; break;
    case 'pill': hero = `<section class="hero hero-pill"><div class="wrap"><h1>${h1}</h1><p>${sub}</p>${form}</div></section>`; break;
    case 'rail': hero = `<section class="hero hero-rail"><div class="wrap"><h1>${h1}</h1><div class="hero-card">${form}</div></div></section>`; break;
    case 'magazine': hero = `<section class="hero hero-magazine"><div class="wrap"><div class="mag-head"><span class="eyebrow">Issue ${new Date().getMonth() + 1} · ${svc.label}</span><h1>${h1}</h1><p>${sub}</p></div><div class="mag-form">${form}</div><aside class="mag-side"><div class="mag-tile a"><b>Weekend</b><span>Getaways under ₹10k</span></div><div class="mag-tile b"><b>Long haul</b><span>Plan ahead, pay less</span></div></aside></div></section>`; break;
    case 'fullbleed': hero = `<section class="hero hero-fullbleed"><div class="wrap"><h1>${h1}</h1><p>${sub}</p><div class="hero-card">${form}</div></div></section>`; break;
    default: hero = `<section class="hero hero-tabs"><div class="wrap"><h1>${h1}</h1><p>${sub}</p><div class="hero-card">${form}</div></div></section>`;
  }
  const routeHref = (p) => {
    const q = { ...defaults(svc) };
    const placeFields = svc.fields.filter((f) => f.kind === 'place');
    p.forEach((val, i) => { if (placeFields[i]) q[placeFields[i].name] = val; });
    return `#/results/${ctx.svc}?${qs(q)}`;
  };
  hero = hero.replace(/^<section class="hero ([^"]*)">/, (m, c) => `<section class="hero ${c} k-hero">${kit.heroScene(ctx.svc)}`);
  // Phones: an app-style grid of round service icons above the search card.
  const appGrid = `<nav class="h-appgrid" aria-label="Services">${ORDER.map((k) => `<a href="#/?s=${k}" class="${ctx.svc === k ? 'on' : ''}"><span class="h-ai">${icon(SERVICES[k].icon, 22)}</span><span>${SERVICES[k].label}</span></a>`).join('')}</nav>`;
  hero = hero.replace('<div class="wrap">', `<div class="wrap">${appGrid}`);
  // Popular searches for the chosen service (flights get their own section below).
  const board = ctx.svc === 'flight' ? '' : `<section class="sec k-sec"><div class="wrap"><div class="k-head"><h2>Popular ${svc.label.toLowerCase()} searches</h2><p class="muted">One tap runs the search with today's dates.</p></div>${kit.routesBoard(svc, POPULAR[ctx.svc], routeHref)}</div></section>`;
  root.innerHTML = `${hero}${kit.promises()}${recentHtml(ctx.svc)}
    <section class="sec k-sec h-sec"><div class="wrap"><div class="h-head"><div><h2>Offers for you</h2><p class="muted">Copy a code and apply it at payment.</p></div></div><div id="offers"><p class="muted">Loading offers…</p></div></div></section>
    ${board}${home2.sectionsHtml(ctx)}`;
  bindSearch(root, ctx);
  bindRecent(root);
  home2.bindSections(root, ctx);
  api('GET', '/coupons/active').then((r) => {
    const el = root.querySelector('#offers'); if (!el) return;
    el.innerHTML = couponRail(r.data || []); kit.bindCoupons(el); el.querySelectorAll('.h-rail').forEach(home2.bindRail);
  }).catch(() => { const el = root.querySelector('#offers'); if (el) { el.innerHTML = couponRail([]); kit.bindCoupons(el); el.querySelectorAll('.h-rail').forEach(home2.bindRail); } });
}

// Coupon tickets as a slider with arrows and dots.
const couponRail = (list) => `<div class="h-rail h-rail-coupons"><div class="h-track" tabindex="0">${kit.couponTickets(list)}</div><div class="h-arrows"><button type="button" class="h-arrow" data-dir="-1" aria-label="Previous offers">${icon('arrow', 18)}</button><button type="button" class="h-arrow" data-dir="1" aria-label="More offers">${icon('arrow', 18)}</button></div><div class="h-dots" aria-hidden="true"></div></div>`;

function bindSearch(root, ctx) {
  kit.bindSwap(root);
  // Fields shown only for some choices (cab trip type): follow the choice as it changes.
  root.querySelectorAll('form[data-search]').forEach((f) => {
    const sync = () => f.querySelectorAll('[data-show-when]').forEach((el) => {
      const [name, vals] = el.dataset.showWhen.split(':');
      const on = vals.split(',').includes(String((f.elements[name] || {}).value ?? ''));
      el.hidden = !on; el.querySelectorAll('input,select').forEach((i) => { i.disabled = !on; });
    });
    f.addEventListener('change', sync); sync();
  });
  root.querySelectorAll('.svc-switch [data-svc]').forEach((b) => b.addEventListener('click', () => go('#/?s=' + b.dataset.svc)));
  root.querySelectorAll('form[data-search]').forEach((f) => f.addEventListener('submit', (e) => {
    e.preventDefault();
    go(`#/results/${ctx.svc}?${qs(readForm(f))}`);
  }));
}

// ---------------------------------------------------------------- results
export async function results(root, ctx) {
  const svc = SERVICES[ctx.svc];
  const q = { ...defaults(svc), ...ctx.query };
  ctx.query = q;
  root.innerHTML = `<section class="res-head"><div class="wrap">${kit.searchSummary(svc, q).replace(/<\/div>$/, `<button type="button" class="k-edit" data-edit-search aria-expanded="false">${icon('search', 14)} Edit</button></div>`)}${searchForm(ctx, { compact: true })}</div></section><section class="wrap res-body"><div class="loading">${'<div class="skel"></div>'.repeat(4)}</div></section>`;
  bindSearch(root, ctx);
  root.querySelector('[data-edit-search]')?.addEventListener('click', (e) => { const open = root.querySelector('.res-head').classList.toggle('open'); e.currentTarget.setAttribute('aria-expanded', String(open)); });
  let offers;
  try {
    const r = await api(svc.method || 'POST', svc.search, svc.body(q));
    offers = svc.offers(r);
    store.set('offers:' + ctx.svc, offers);
    store.set('query:' + ctx.svc, q);
    remember(ctx.svc, q);
  } catch (e) {
    root.querySelector('.res-body').innerHTML = `<div class="empty">${icon('search', 32)}<h3>We couldn't search right now</h3><p>${esc(e.message)}</p></div>`;
    return;
  }
  const state = { sort: 'price', refundable: false, max: Math.max(0, ...offers.map(svc.price)) };
  const flt = kit.filterState();
  const body = root.querySelector('.res-body');
  const sortSel = (extra = '') => `<select data-sort ${extra}><option value="price" ${state.sort === 'price' ? 'selected' : ''}>Cheapest first</option><option value="price-desc" ${state.sort === 'price-desc' ? 'selected' : ''}>Most expensive first</option>${offers.some((o) => o.duration_minutes) ? `<option value="fast" ${state.sort === 'fast' ? 'selected' : ''}>Fastest first</option>` : ''}${svc.times ? `<option value="early" ${state.sort === 'early' ? 'selected' : ''}>Earliest departure</option>` : ''}<option value="name" ${state.sort === 'name' ? 'selected' : ''}>Name</option></select>`;
  const draw = (change) => {
    if (change && change.sort) state.sort = change.sort;
    let list = kit.applyFilters(svc, offers.filter((o) => (!state.refundable || svc.refundable(o)) && svc.price(o) <= state.max), flt);
    const special = kit.sorter(svc, state.sort);
    list = list.sort(special || ((a, b) => (state.sort === 'price' ? svc.price(a) - svc.price(b) : state.sort === 'price-desc' ? svc.price(b) - svc.price(a) : String(svc.title(a)).localeCompare(svc.title(b)))));
    BADGES = kit.badges(svc, list);
    const link = (o) => `#/details/${ctx.svc}/${encodeURIComponent(svc.id(o))}?${qs(q)}`;
    const count = `<b>${list.length} of ${offers.length} ${svc.label.toLowerCase()}</b>`;
    const toolbar = `<div class="res-toolbar">${count}<label>Sort ${sortSel()}</label><label class="chk"><input type="checkbox" data-refund ${state.refundable ? 'checked' : ''}> Refundable only</label></div>`;
    const v = ctx.t.layout.results;
    const items = list.length ? renderResults(v, list, svc, link) : `<div class="empty"><h3>No ${svc.label.toLowerCase()} match these filters</h3><p>Clear a filter or two to see more options.</p><button type="button" class="btn btn-ghost" data-freset>Clear filters</button></div>`;
    const quick = kit.quickSort(svc, list, state.sort);
    if (v === 'sidebar') {
      const hi = Math.max(0, ...offers.map(svc.price));
      body.innerHTML = `<div class="res-sidebar"><aside class="filters"><h3>Filters</h3><label>Max price <b>${money(state.max)}</b><input type="range" min="0" max="${Math.ceil(hi)}" value="${Math.ceil(state.max)}" data-max></label><label class="chk"><input type="checkbox" data-refund ${state.refundable ? 'checked' : ''}> Refundable only</label>${kit.filterControls(svc, offers, flt, 'panel')}<label>Sort${sortSel()}</label></aside><div>${quick}<div class="res-toolbar">${count}</div>${items}</div></div>`;
    } else body.innerHTML = kit.filterControls(svc, offers, flt, 'chips') + quick + toolbar + items;
    const cheapest = offers.length ? money(Math.min(...offers.map(svc.price))) : '';
    body.insertAdjacentHTML('afterbegin', dateStrip(ctx.svc, q, cheapest));
    body.querySelectorAll('[data-sort]').forEach((s) => s.addEventListener('change', () => { state.sort = s.value; draw(); }));
    body.querySelectorAll('[data-refund]').forEach((c) => c.addEventListener('change', () => { state.refundable = c.checked; draw(); }));
    body.querySelectorAll('[data-max]').forEach((r) => r.addEventListener('change', () => { state.max = +r.value; draw(); }));
    kit.bindFilters(body, flt, draw);
  };
  draw();
}

function timesBlock(svc, o) {
  if (!svc.times) return '';
  const t = svc.times(o);
  return `<div class="times"><div><b>${t.dep}</b><small>${esc(t.from)}</small></div><div class="track"><small>${t.dur}</small><i></i></div><div><b>${t.arr}</b><small>${esc(t.to)}</small></div></div>`;
}
const thumb = (svc, o) => (['flight', 'bus'].includes(svc.key) ? kit.monogram(svc.title(o)) : svc.image ? `<div class="thumb" style="background-image:url('${esc(svc.image(o))}')"></div>` : `<div class="thumb thumb-ic">${icon(svc.icon, 28)}</div>`);
const facts = (svc, o, n = 4) => `<ul class="facts">${svc.facts(o).slice(0, n).map((f) => `<li>${esc(f)}</li>`).join('')}</ul>`;
const priceTag = (svc, o) => `<div class="price"><small>from</small><strong>${money(svc.price(o), o.currency)}</strong>${svc.refundable(o) ? '<em class="tag ok">Refundable</em>' : ''}</div>`;
let BADGES = {};
const badge = (svc, o) => (BADGES[String(svc.id(o))] || []).map((b) => `<em class="k-badge k-badge-${b.toLowerCase()}">${b}</em>`).join('');
const cta = (href) => `<a class="btn btn-primary" href="${href}" data-select>Select</a>`;

function renderResults(v, list, svc, link) {
  switch (v) {
    case 'grid':
      return `<div class="res-grid">${list.map((o) => `<article class="card r-card">${thumb(svc, o)}<h3>${esc(svc.title(o))}${badge(svc, o)}</h3><p class="muted">${esc(svc.subtitle(o))}</p>${timesBlock(svc, o)}${facts(svc, o, 3)}<div class="r-foot">${priceTag(svc, o)}${cta(link(o))}</div></article>`).join('')}</div>`;
    case 'table':
      return `<div class="table-wrap"><table class="res-table"><thead><tr><th>${svc.label.slice(0, -1) || svc.label}</th><th>Details</th><th>Price</th><th></th></tr></thead><tbody>${list.map((o) => `<tr><td><b>${esc(svc.title(o))}</b>${badge(svc, o)}<br><small class="muted">${esc(svc.subtitle(o))}</small></td><td>${svc.times ? (() => { const t = svc.times(o); return `${t.dep} → ${t.arr} · ${t.dur}<br>`; })() : ''}<small>${esc(svc.facts(o).slice(0, 3).join(' · '))}</small></td><td><strong>${money(svc.price(o), o.currency)}</strong></td><td>${cta(link(o))}</td></tr>`).join('')}</tbody></table></div>`;
    case 'timeline':
      return `<ol class="res-timeline">${list.map((o) => `<li class="card"><span class="dot"></span><div class="tl-main"><h3>${esc(svc.title(o))}${badge(svc, o)}</h3>${timesBlock(svc, o) || `<p class="muted">${esc(svc.subtitle(o))}</p>`}${facts(svc, o)}</div>${priceTag(svc, o)}${cta(link(o))}</li>`).join('')}</ol>`;
    case 'compact':
      return `<div class="res-compact">${list.map((o) => `<a class="row" href="${link(o)}" data-select><b>${esc(svc.title(o))}${badge(svc, o)}</b><span class="muted">${esc(svc.facts(o).slice(0, 2).join(' · '))}</span>${svc.times ? `<span>${svc.times(o).dep}–${svc.times(o).arr}</span>` : '<span></span>'}<strong>${money(svc.price(o), o.currency)}</strong>${icon('arrow', 18)}</a>`).join('')}</div>`;
    case 'ticket':
      return `<div class="res-tickets">${list.map((o) => `<article class="ticket"><div class="t-main"><span class="t-brand">${icon(svc.icon, 18)} ${esc(svc.title(o))}${badge(svc, o)}</span>${timesBlock(svc, o) || `<h3>${esc(svc.subtitle(o))}</h3>`}${facts(svc, o, 3)}</div><div class="t-stub"><strong>${money(svc.price(o), o.currency)}</strong><small>${svc.refundable(o) ? 'Refundable' : 'Non-refundable'}</small>${cta(link(o))}</div></article>`).join('')}</div>`;
    case 'masonry':
      return `<div class="res-masonry">${list.map((o, i) => `<article class="card m-card ${i % 3 === 0 ? 'tall' : ''}">${thumb(svc, o)}<div class="m-body"><h3>${esc(svc.title(o))}${badge(svc, o)}</h3><p class="muted">${esc(svc.subtitle(o))}</p>${facts(svc, o, i % 3 === 0 ? 4 : 2)}<div class="r-foot">${priceTag(svc, o)}${cta(link(o))}</div></div></article>`).join('')}</div>`;
    default: // list + sidebar
      return `<div class="res-list">${list.map((o) => `<article class="card r-row">${thumb(svc, o)}<div class="r-main"><h3>${esc(svc.title(o))}${badge(svc, o)}</h3><p class="muted">${esc(svc.subtitle(o))}</p>${timesBlock(svc, o)}${facts(svc, o)}</div><div class="r-side">${priceTag(svc, o)}${cta(link(o))}</div></article>`).join('')}</div>`;
  }
}

// ---------------------------------------------------------------- details
function findOffer(ctx) {
  const svc = SERVICES[ctx.svc];
  const list = store.get('offers:' + ctx.svc) || [];
  return list.find((o) => String(svc.id(o)) === String(ctx.id));
}

export async function details(root, ctx) {
  const svc = SERVICES[ctx.svc];
  const q = { ...defaults(svc), ...(store.get('query:' + ctx.svc) || {}), ...ctx.query };
  let o = findOffer(ctx);
  if (!o && ctx.svc === 'holiday') {
    try { const r = await api('GET', '/packages/' + encodeURIComponent(ctx.id)); o = r.data; store.set('offers:holiday', [o]); } catch { /* handled below */ }
  }
  if (!o) { root.innerHTML = `<div class="wrap empty"><h3>This option is no longer available</h3><p>Fares change often. Please search again.</p><a class="btn btn-primary" href="#/?s=${ctx.svc}">Search again</a></div>`; return; }
  const pax = svc.pax(q);
  const unit = svc.price(o);
  const isHotel = ctx.svc === 'hotel';
  // flights, packages and visas are priced per traveller; other services'
  // results already show the price for the whole party
  let total = ['flight', 'holiday', 'visa'].includes(ctx.svc) ? unit * pax : unit;
  // Holidays: the exact price for the travel date and party size (dated
  // rate + group price), from the same quote the booking uses.
  let extraLines = '';
  if (ctx.svc === 'holiday' && q.travel_date) {
    try {
      const qt = (await api('POST', `/packages/${encodeURIComponent(o.slug)}/quote`, { travel_date: q.travel_date, travelers: Array.from({ length: pax }, () => ({ occupancy_type: 'adult_sharing' })) })).data;
      total = Number(qt.total_amount);
      if (qt.rate) extraLines += `<dt>Price for ${fmtDate(q.travel_date)}</dt><dd>${esc(qt.rate.label)}</dd>`;
      if (qt.group_pricing) extraLines += `<dt>Group price (${esc(qt.group_pricing.size_label)})</dt><dd class="ok">− ${money(qt.group_pricing.saving, o.currency)}</dd>`;
      if (qt.available === false) extraLines += `<dt class="err" style="grid-column:1/-1">${esc(qt.unavailable_reason)}</dt>`;
    } catch { /* estimate stays */ }
  }
  const offers = (o.group_offers || []).length ? `<div class="group-offers"><h3>Group offers</h3><ul class="plain">${o.group_offers.map((g) => `<li><b>${esc(g.size_label)}</b>: ${esc(g.offer)}</li>`).join('')}</ul></div>` : '';
  const deps = (o.departures || []).filter((d) => d.available).slice(0, 8);
  const depList = deps.length ? `<h3>Departure dates</h3><ul class="plain">${deps.map((d) => `<li>${fmtDate(d.date)} · ${money(d.price, o.currency)}${d.seats_left != null ? ` · ${d.seats_left} seats left` : ''}</li>`).join('')}</ul>` : '';
  const fare = `<div class="fare"><h3>Fare summary</h3><dl><dt>${esc(svc.title(o))}</dt><dd>${money(unit, o.currency)}${['flight', 'holiday', 'visa'].includes(ctx.svc) && pax > 1 ? ` × ${pax}` : ''}</dd>${isHotel ? `<dt>Rooms × nights</dt><dd>${q.rooms} × ${o.nights}</dd>` : ''}${extraLines}<dt class="tot">Estimated total</dt><dd class="tot">${money(total, o.currency)}</dd></dl><p class="muted small">Taxes included. The final price is confirmed when you continue.</p></div>`;
  const segs = (o.segments || []).map((s) => `<li><b>${esc(s.origin)}</b> → <b>${esc(s.destination)}</b><span>${s.departure_at ? fmtDate(s.departure_at.slice(0, 10)) + ' ' + s.departure_at.slice(11, 16) : ''}${s.arrival_at ? ' – ' + s.arrival_at.slice(11, 16) : ''}</span>${s.flight_number ? `<small>${esc(s.flight_number)} · ${esc(s.aircraft_type || '')}</small>` : ''}</li>`).join('');
  const policy = o.cancellation_policy ? `<ul class="policy">${o.cancellation_policy.bands.map((b) => `<li>${esc(b.label)}: <b>${Number(b.refund_percentage)}% refund</b></li>`).join('')}</ul>` : `<p>${svc.refundable(o) ? 'This booking is refundable. Cancellation charges may apply.' : 'This booking is non-refundable.'}</p>`;
  const visaInfo = ctx.svc === 'visa' ? `<h3>Documents required</h3><ul class="ticks">${(o.documents_required || []).map((x) => `<li>${icon('check', 16)} ${esc(x)}</li>`).join('')}</ul><h3>Included</h3><ul class="plain">${(o.included_services || []).map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : '';
  const pkg = ctx.svc === 'holiday' ? `<h3>Inclusions</h3><ul class="ticks">${(o.inclusions || []).map((x) => `<li>${icon('check', 16)} ${esc(x)}</li>`).join('')}</ul><h3>Exclusions</h3><ul class="plain">${(o.exclusions || []).map((x) => `<li>${esc(x)}</li>`).join('')}</ul>${o.itinerary ? `<h3>Itinerary</h3><ol class="itin">${(o.itinerary || []).map((d) => `<li><b>${esc(d.title || 'Day ' + d.day)}</b><p>${esc(d.description || '')}</p></li>`).join('')}</ol>` : ''}` : '';
  const seatUI = svc.seats ? `<div class="seat-pick" id="seat-pick"><h3>Choose ${pax} seat${pax > 1 ? 's' : ''}</h3><p class="muted">Loading seat map…</p></div>` : '';
  const overview = `${facts(svc, o, 8)}${segs ? `<h3>Journey</h3><ul class="segs">${segs}</ul>` : ''}${depList}${offers}${pkg}${visaInfo}`;
  const btn = `<button class="btn btn-primary btn-lg ota-cta" data-continue>Continue ${icon('arrow', 18)}</button>`;
  const head = `<div class="d-head">${thumb(svc, o)}<div><span class="eyebrow">${svc.label}</span><h1>${esc(svc.title(o))}</h1><p class="muted">${esc(svc.subtitle(o))}</p></div></div>`;
  const crumbs = `<nav class="crumbs wrap"><a href="#/?s=${ctx.svc}">Home</a> / <a href="#/results/${ctx.svc}?${qs(q)}">Results</a> / <span>Details</span></nav>${progress(0)}`;
  let html;
  switch (ctx.t.layout.details) {
    case 'columns':
      html = `${crumbs}<section class="wrap d-columns">${head}<div class="cols3"><div class="card">${'<h3>Overview</h3>' + overview}</div><div class="card"><h3>Cancellation</h3>${policy}${seatUI}</div><div class="card">${fare}${btn}</div></div></section>`; break;
    case 'tabs':
      html = `${crumbs}<section class="wrap d-tabs">${head}<div class="tabs" role="tablist"><button class="on" data-tab="ov">Overview</button><button data-tab="po">Cancellation</button><button data-tab="fa">Fare</button></div><div class="card tab-panels"><div data-panel="ov">${overview}${seatUI}</div><div data-panel="po" hidden>${policy}</div><div data-panel="fa" hidden>${fare}</div></div><div class="d-bar"><strong>${money(total, o.currency)}</strong>${btn}</div></section>`; break;
    case 'sheet':
      html = `${crumbs}<section class="wrap narrow d-sheet"><div class="card sheet">${head}${overview}<h3>Cancellation</h3>${policy}${seatUI}${fare}${btn}</div></section>`; break;
    case 'banner':
      html = `<section class="d-banner"><div class="wrap"><span class="eyebrow">${svc.label}</span><h1>${esc(svc.title(o))}</h1><p>${esc(svc.subtitle(o))}</p><strong class="big">${money(total, o.currency)}</strong></div></section>${crumbs}<section class="wrap d-bannered"><div class="card">${overview}${seatUI}</div><div class="card"><h3>Cancellation</h3>${policy}${fare}${btn}</div></section>`; break;
    default:
      html = `${crumbs}<section class="wrap d-panel"><div class="d-main">${head}<div class="card">${overview}</div><div class="card"><h3>Cancellation</h3>${policy}</div>${seatUI ? `<div class="card">${seatUI}</div>` : ''}</div><aside class="d-aside"><div class="card sticky">${fare}${btn}</div></aside></section>`;
  }
  root.innerHTML = html;
  root.querySelectorAll('[data-tab]').forEach((b) => b.addEventListener('click', () => {
    root.querySelectorAll('[data-tab]').forEach((x) => x.classList.toggle('on', x === b));
    root.querySelectorAll('[data-panel]').forEach((p) => { p.hidden = p.dataset.panel !== b.dataset.tab; });
  }));
  const extra = { seats: [], boarding: '', dropping: '' };
  if (svc.seats) await loadSeats(root, svc, o, q, pax, extra);
  root.querySelectorAll('[data-continue]').forEach((b) => b.addEventListener('click', () => {
    if (svc.seats && extra.seats.length !== pax) { toast(`Please choose ${pax} seat${pax > 1 ? 's' : ''}.`); return; }
    store.set('pick', { svc: ctx.svc, offer: o, query: q, extra, estimate: total });
    go(`#/travellers/${ctx.svc}`);
  }));
}

async function loadSeats(root, svc, o, q, pax, extra) {
  const box = root.querySelector('#seat-pick');
  try {
    const r = await api('POST', '/bus/seatmap', svc.seatmapBody(o, q));
    const rows = r.data.rows || [];
    const bp = (o.boarding_points || []).map((p) => `<option>${esc(p.point)}</option>`).join('');
    const dp = (o.dropping_points || []).map((p) => `<option>${esc(p.point)}</option>`).join('');
    box.innerHTML = `<h3>Choose ${pax} seat${pax > 1 ? 's' : ''}</h3><div class="seatmap">${rows.map((row) => `<div class="seat-row">${row.seats.map((s) => { const free = s.state === 'available' || s.state === 'female_only'; return `<button type="button" class="seat ${free ? '' : 'taken'} ${s.state === 'female_only' ? 'fem' : ''}" ${free ? '' : 'disabled'} data-seat="${esc(s.seat_number)}" title="${esc(s.seat_number)} · ${money(s.gross_amount)}">${esc(s.seat_number)}</button>`; }).join('')}</div>`).join('')}</div><p class="legend"><span class="seat"></span> Available <span class="seat taken"></span> Booked <span class="seat fem"></span> Ladies only <span class="seat sel"></span> Yours</p>${bp ? `<div class="grid-2"><label class="fld"><span>Boarding point</span><select data-bp>${bp}</select></label><label class="fld"><span>Dropping point</span><select data-dp>${dp}</select></label></div>` : ''}<p class="muted" data-seat-note>No seats chosen yet.</p>`;
    extra.boarding = (o.boarding_points || [{}])[0].point || '';
    extra.dropping = (o.dropping_points || [{}])[0].point || '';
    box.querySelector('[data-bp]')?.addEventListener('change', (e) => { extra.boarding = e.target.value; });
    box.querySelector('[data-dp]')?.addEventListener('change', (e) => { extra.dropping = e.target.value; });
    box.querySelectorAll('[data-seat]').forEach((b) => b.addEventListener('click', () => {
      const n = b.dataset.seat; const i = extra.seats.indexOf(n);
      if (i >= 0) extra.seats.splice(i, 1); else { if (extra.seats.length >= pax) extra.seats.shift(); extra.seats.push(n); }
      box.querySelectorAll('[data-seat]').forEach((x) => x.classList.toggle('sel', extra.seats.includes(x.dataset.seat)));
      box.querySelector('[data-seat-note]').textContent = extra.seats.length ? 'Seats: ' + extra.seats.join(', ') : 'No seats chosen yet.';
    }));
  } catch (e) { box.innerHTML = `<p class="err">Seat map unavailable: ${esc(e.message)}</p>`; }
}

// ---------------------------------------------------------------- travellers
const nice = (v) => { const t = String(v).replace(/_/g, ' '); return t.length <= 4 && t === t.toLowerCase() && /^(mr|mrs|ms|mstr|miss|dr)$/.test(t) ? t[0].toUpperCase() + t.slice(1) : t[0] ? t[0].toUpperCase() + t.slice(1) : t; };
const travellerList = (svc, pick) => (typeof svc.traveller === 'function' ? svc.traveller(pick?.offer, pick?.query) : svc.traveller);
const lastDate = (q) => (q ? q.return_date || q.trip_end_date || q.departure_date || q.travel_date || q.check_out_date || q.sail_date || q.activity_date : undefined);
function travellerFields(svc, i, prefill = {}, pick = null, pp = null) {
  const list = pp ? [...travellerList(svc, pick), ...pp.fields] : travellerList(svc, pick);
  const fields = list.map(([name, label, type, opts, optional]) => {
    const id = `p${i}-${name}`;
    const val = prefill[name] ?? '';
    if (type === 'select') return `<label class="fld" for="${id}"><span>${label}</span><select id="${id}" name="${name}">${opts.map((o) => `<option value="${o}" ${o === val ? 'selected' : ''}>${nice(o)}</option>`).join('')}</select></label>`;
    const lim = type === 'date' ? paxr.limits(name, lastDate(pick?.query)) : {};
    const range = Object.entries(lim).map(([k, v]) => `${k}="${v}"`).join(' ');
    return `<label class="fld" for="${id}"><span>${label}</span><input id="${id}" name="${name}" type="${type || 'text'}" value="${esc(val)}" ${optional ? 'data-optional' : 'required'} ${type === 'number' ? 'min="0" max="120"' : ''} ${range}></label>`;
  }).join('');
  // Passport upload (optional) and the passport fields it fills that have no box of their own.
  return fields + (pp ? `${pp.hidden.map((n) => `<input type="hidden" name="${n}" value="">`).join('')}<div class="pp-slot" data-pp-slot="${i}"></div>` : '');
}

export async function travellers(root, ctx) {
  const pick = store.get('pick');
  if (!pick || pick.svc !== ctx.svc) { go('#/?s=' + ctx.svc); return; }
  const svc = SERVICES[ctx.svc];
  const pax = svc.pax(pick.query);
  const u = auth.member;
  const people = Array.from({ length: pax }, (_, i) => i);
  const pp = svc.passport && svc.passport.when(pick.offer, pick.query) ? svc.passport : null;
  // What the search form already knows (a child's age, a date of birth, room sharing), then the signed-in name.
  const known = (i) => ({ ...((svc.prefill && pick && svc.prefill(pick.query || {}, i)) || {}), ...(i === 0 && u ? { name: u.name, first_name: u.name.split(' ')[0], last_name: u.name.split(' ').slice(1).join(' ') } : {}) });
  const block = (i) => `<div class="pax" data-pax="${i}">${travellerFields(svc, i, known(i), pick, pp)}</div>`;
  const rules = svc.paxRules ? svc.paxRules(pick.offer, pick.query) : { last: lastDate(pick.query) };
  const note = rules.passport ? `<p class="muted small" data-pax-note>${paxr.passportNote(rules.last)}</p>` : '';
  const contact = `<div class="grid-2"><label class="fld" for="c-email"><span>Email</span><input id="c-email" name="contact_email" type="email" required value="${esc(u?.email || '')}"></label><label class="fld" for="c-phone"><span>Mobile</span><input id="c-phone" name="contact_phone" type="tel" value="${esc(u?.phone || '')}" placeholder="+91"></label></div>`;
  const who = u ? `<div class="signed">${icon('user', 18)} Booking as <b>${esc(u.name)}</b> (${esc(u.email)})</div>`
    : `<div class="who"><div class="who-opt"><h4>Have an account?</h4><p class="muted">Sign in to use your wallet and see this booking in My bookings.</p><div class="grid-2"><label class="fld"><span>Email</span><input name="login_email" type="email" autocomplete="username"></label><label class="fld"><span>Password</span><input name="login_password" type="password" autocomplete="current-password"></label></div><button type="button" class="btn btn-ghost" data-login>Sign in</button></div>${svc.guest ? `<div class="who-opt"><h4>Or continue as a guest</h4><p class="muted">No account or password needed. We'll send your booking to the email and mobile below.</p><label class="fld"><span>Your full name</span><input name="guest_name" value=""></label></div>` : `<div class="who-opt"><h4>New here?</h4><p class="muted">${svc.label} need an account. Create one in seconds.</p><div class="grid-2"><label class="fld"><span>Full name</span><input name="reg_name"></label><label class="fld"><span>Choose a password</span><input name="reg_password" type="password" minlength="8"></label></div><button type="button" class="btn btn-ghost" data-register>Create account</button></div>`}</div>`;
  const summary = `<aside class="card mini-sum"><h4>${esc(svc.title(pick.offer))}</h4><p class="muted small">${esc(svc.subtitle(pick.offer))}</p>${pick.extra?.seats?.length ? `<p>Seats: <b>${pick.extra.seats.join(', ')}</b></p>` : ''}<p>Estimated <strong>${money(pick.estimate)}</strong></p>${trust()}</aside>`;
  const go_ = `<button class="btn btn-primary btn-lg ota-cta" type="submit">Continue to payment ${icon('arrow', 18)}</button>`;
  const v = ctx.t.layout.travellers;
  let form;
  const label = (i) => `${svc.key === 'hotel' ? 'Guest' : 'Traveller'} ${i + 1}${i === 0 ? ' (lead)' : ''}`;
  switch (v) {
    case 'stepper':
      form = `<ol class="stepper"><li class="on" data-step-dot="0">Travellers</li><li data-step-dot="1">Contact</li><li data-step-dot="2">Review</li></ol>
        <div data-step="0">${who}${people.map((i) => `<h3>${label(i)}</h3>${block(i)}`).join('')}<button type="button" class="btn btn-primary" data-next="1">Next</button></div>
        <div data-step="1" hidden><h3>Contact details</h3>${contact}<button type="button" class="btn btn-ghost" data-next="0">Back</button> <button type="button" class="btn btn-primary" data-next="2">Next</button></div>
        <div data-step="2" hidden><h3>Review</h3><div data-review class="review"></div><button type="button" class="btn btn-ghost" data-next="1">Back</button> ${go_}</div>`; break;
    case 'accordion':
      form = `${people.map((i) => `<details class="acc" ${i === 0 ? 'open' : ''}><summary>${label(i)}</summary>${block(i)}</details>`).join('')}<details class="acc" open><summary>Contact &amp; sign in</summary>${who}${contact}</details>${go_}`; break;
    case 'cards':
      form = `<div class="pax-cards">${people.map((i) => `<div class="card pax-card"><span class="badge">${i + 1}</span><h4>${label(i)}</h4>${block(i)}</div>`).join('')}</div><div class="card">${who}<h3>Contact details</h3>${contact}</div>${go_}`; break;
    case 'inline':
      form = `<div class="pax-inline"><div class="pax-inline-head">${travellerList(svc, pick).map(([, l]) => `<span>${l}</span>`).join('')}</div>${people.map((i) => block(i)).join('')}</div><h3>Contact</h3>${contact}${who}${go_}`; break;
    default:
      form = `${people.map((i) => `<h3>${label(i)}</h3>${block(i)}`).join('')}<h3>Contact details</h3>${contact}${who}${go_}`;
  }
  root.innerHTML = `${progress(1)}<section class="wrap trav trav-${v}"><form class="card trav-form" data-trav novalidate><h2>Who's travelling?</h2>${note}${form}</form>${summary}</section>`;
  const f = root.querySelector('[data-trav]');
  const showStep = (n) => { f.querySelectorAll('[data-step]').forEach((s) => { s.hidden = s.dataset.step !== String(n); }); f.querySelectorAll('[data-step-dot]').forEach((d) => d.classList.toggle('on', +d.dataset.stepDot <= n)); if (n === 2) { const pp = collect(); f.querySelector('[data-review]').innerHTML = `<ul>${pp.map((p) => `<li>${esc(Object.entries(p).filter(([k, v]) => v && !['passport_scan_id', 'document_type'].includes(k)).map(([, v]) => v).join(' · '))}</li>`).join('')}</ul><p>${esc(f.contact_email.value)} ${esc(f.contact_phone.value)}</p>`; } };
  f.querySelectorAll('[data-next]').forEach((b) => b.addEventListener('click', () => showStep(+b.dataset.next)));
  const collect = () => [...f.querySelectorAll('[data-pax]')].map((el) => Object.fromEntries([...el.querySelectorAll('input[name],select[name]')].filter((i) => !i.closest('[data-fpp]')).map((i) => [i.name, i.value.trim()])));
  if (pp) {
    f.querySelectorAll('[data-pp-slot]').forEach((slot) => {
      const paxEl = slot.closest('[data-pax]');
      mountPassport(slot, {
        module: svc.key, travelDate: pp.date(pick.query),
        onConfirm: (fields, scan) => fillBlock(paxEl, pp.fill(fields, scan)),
        onRemove: () => fillBlock(paxEl, { passport_scan_id: '' }),
      });
    });
  }
  // Passports with only one name: names filled the way the flight's airline wants (pax-names.js).
  if (svc.key === 'flight') single.mountPaxNames(f, pick.offer);
  f.querySelector('[data-login]')?.addEventListener('click', async (e) => {
    busy(e.currentTarget, true, 'Signing in…');
    try { const r = await api('POST', '/auth/login', { email: f.login_email.value, password: f.login_password.value }); auth.save(r.token, r.user); travellers(root, ctx); ctx.refreshChrome?.(); }
    catch (err) { toast(err.message); busy(e.currentTarget, false); }
  });
  f.querySelector('[data-register]')?.addEventListener('click', async (e) => {
    busy(e.currentTarget, true, 'Creating…');
    try { const r = await api('POST', '/auth/register', { name: f.reg_name.value, email: f.contact_email.value, phone: f.contact_phone.value || undefined, password: f.reg_password.value, password_confirmation: f.reg_password.value }); auth.save(r.token, r.user); travellers(root, ctx); ctx.refreshChrome?.(); }
    catch (err) { toast(err.message.includes('email') ? err.message : err.message + ' (enter your email under Contact details first)'); busy(e.currentTarget, false); }
  });
  f.addEventListener('submit', async (e) => {
    e.preventDefault();
    const pp = collect();
    const empty = [...f.querySelectorAll('[data-pax] input[name]:not([type=hidden]):not([data-optional]), [name=contact_email]')].find((i) => !i.closest('[data-fpp]') && !i.value.trim());
    if (empty) {
      // reveal the field wherever the layout keeps it (closed accordion, other step)
      const step = empty.closest('[data-step]'); if (step) showStep(+step.dataset.step);
      const acc = empty.closest('details'); if (acc) acc.open = true;
      empty.focus();
      toast(empty.name === 'contact_email' ? 'Please enter a contact email.' : 'Please fill in every traveller\'s details.');
      return;
    }
    const bad = single.problem(pp) || paxr.problem(pp, rules);
    if (bad) { toast(bad); return; }
    const guest = !auth.member;
    if (guest && !svc.guest) { toast(`Please sign in or create an account to book ${svc.label.toLowerCase()}.`); return; }
    const btn = f.querySelector('button[type=submit]');
    busy(btn, true, 'Holding your booking…');
    const payload = { ...svc.hold(pick.offer, pick.query, pp, pick.extra || {}), contact_email: f.contact_email.value, contact_phone: f.contact_phone.value || undefined };
    if (guest) Object.assign(payload, { guest_name: (f.guest_name?.value || pp[0].name || `${pp[0].first_name || ''} ${pp[0].last_name || ''}`).trim(), guest_email: f.contact_email.value, guest_phone: f.contact_phone.value || undefined });
    const path = svc.bookPath ? svc.bookPath(pick.offer, guest) : (guest ? svc.guest : svc.base);
    try {
      const r = await api('POST', path, payload);
      // Guest checkout: a session for this booking only, never a login.
      if (r.token) auth.save(r.token, r.user);
      const booking = r.data;
      store.set('booking', { svc: ctx.svc, booking, offer: pick.offer });
      ctx.refreshChrome?.();
      go(`#/payment/${ctx.svc}/${booking.id}`);
    } catch (err) { toast(err.message); busy(btn, false); }
  });
}

// ---------------------------------------------------------------- payment
const METHODS = {
  upi: ['UPI', 'phone', 'Google Pay, PhonePe, Paytm or any UPI app'],
  credit_card: ['Credit card', 'card', 'Visa, Mastercard, RuPay, Amex'],
  debit_card: ['Debit card', 'card', 'All major Indian banks'],
  netbanking: ['Net banking', 'bank', '50+ banks'],
  international_card: ['International card', 'globe', 'Cards issued outside India'],
  fmt_wallet: ['My wallet', 'wallet', 'Pay instantly from your account balance'],
};

export async function payment(root, ctx) {
  const svc = SERVICES[ctx.svc];
  const saved = store.get('booking');
  if (!auth.token) { go('#/login'); return; }
  const payBase = svc.payBase || svc.base;
  let booking;
  try {
    // packages and visas have no single-booking GET; use the hold response
    booking = svc.base ? (await api('GET', `${svc.base}/${ctx.id}`)).data : (saved && String(saved.booking.id) === String(ctx.id) ? saved.booking : null);
    if (!booking) throw new Error('Please start the booking again.');
  } catch (e) { root.innerHTML = `<div class="wrap empty"><h3>Booking not found</h3><p>${esc(e.message)}</p></div>`; return; }
  if (booking.status !== 'held') { go(`#/done/${ctx.svc}/${ctx.id}`); return; }
  let wallet = null;
  if (auth.member) { try { wallet = (await api('GET', '/wallet')).data; } catch { /* no wallet */ } }
  // Loyalty points: how many this booking may use (capped per service in admin) and what it earns.
  let pts = null;
  if (auth.member) { try { pts = (await api('GET', `/loyalty/bookings/${ctx.id}`)).data; } catch { /* points off */ } }
  // Payment charge on each method (when switched on) and the bank / card / wallet offers (Dec 28).
  let charges = null, offers = [];
  try { charges = (await api('GET', `/payments/charges?booking_id=${Number(ctx.id)}`)).data; } catch { /* charges off */ }
  try { offers = (await api('GET', `/payments/offers?booking_id=${Number(ctx.id)}`)).data || []; } catch { /* no offers */ }
  const chargeOf = (m) => { const r = charges?.methods?.find((x) => x.method === m); return r && Number(r.charge) > 0 ? Number(r.charge) : 0; };
  const total = Number(booking.total_amount);
  const bal = wallet ? Number(wallet.balance ?? wallet.available_balance ?? 0) : 0;
  const methods = Object.keys(METHODS).filter((m) => m !== 'fmt_wallet' || (wallet && !booking.is_international && bal >= total));
  const offer = saved?.offer;
  const sum = `<div class="pay-sum"><h3>Booking summary</h3><p><b>${esc(offer ? svc.title(offer) : svc.label)}</b></p><dl><dt>Booking ID</dt><dd>${esc(booking.booking_code || booking.booking_reference)}</dd><dt>Travel date</dt><dd>${esc(fmtDate(booking.travel_date_start || ''))}</dd><dt>Travellers</dt><dd>${booking.passenger_count}</dd><dt>Base fare</dt><dd>${money(booking.gross_amount, booking.currency)}</dd>${Number(booking.extras_amount) ? `<dt>Extras</dt><dd>${money(booking.extras_amount)}</dd>` : ''}${Number(booking.discount_amount) ? `<dt>Discount</dt><dd>−${money(booking.discount_amount)}</dd>` : ''}${Number(booking.loyalty_discount) ? `<dt>Points used (${Number(booking.loyalty_points_used).toLocaleString('en-IN')})</dt><dd>−${money(booking.loyalty_discount)}</dd>` : ''}<dt class="tot">Total payable</dt><dd class="tot">${money(total, booking.currency)}</dd></dl>${wallet ? `<p class="muted small">Wallet balance: ${money(bal)}</p>` : ''}${pointsBox(pts)}${trust()}</div>`;
  const tag = (m) => { if (!charges?.customer_pays || m === 'fmt_wallet' || m === 'international_card') return ''; const c = chargeOf(m); return c > 0 ? `<em class="pm-tag" data-pm-tag="${m}">+ ${money(c, booking.currency)} ${esc(charges.label || 'payment charge').toLowerCase()}</em>` : `<em class="pm-tag free" data-pm-tag="${m}">No extra charge</em>`; };
  const opt = (m, type) => { const [l, ic, d] = METHODS[m]; return type === 'radio' ? `<label class="pm"><input type="radio" name="pm" value="${m}">${icon(ic, 22)}<span><b>${l}</b><small>${d}</small>${tag(m)}</span></label>` : `<button type="button" class="pm" data-pm="${m}">${icon(ic, type === 'tile' ? 30 : 20)}<b>${l}</b><small>${d}</small>${tag(m)}</button>`; };
  const payBtn = `<button class="btn btn-primary btn-lg btn-pay ota-cta" data-pay disabled>${icon('lock', 18)} Pay ${money(total, booking.currency)}</button>`;
  // Guests have no wallet: offer sign-in instead (a new hold is made under the account).
  const walletLogin = auth.member ? '' : `<p class="wallet-login">${icon('wallet', 18)} <span>Have an account? <button type="button" class="link" data-wallet-login>Sign in to use your wallet balance</button></span></p>`;
  const offersBox = offers.length ? `<div class="pay-offers" data-pay-offers><h3>${icon('tag', 18)} Offers for you</h3><ul>${offers.slice(0, 6).map((o) => `<li data-offer="${o.id}"><b>${esc(o.title)}</b>${o.value_text ? ` <span class="muted small">${esc(o.value_text)}</span>` : ''}<br><span class="small">${esc(o.how || '')}</span>${o.code ? ` <code class="offer-code">${esc(o.code)}</code>` : ''}${o.terms ? `<details class="small"><summary>Terms</summary>${esc(o.terms)}</details>` : ''}</li>`).join('')}</ul></div>` : '';
  const secure = `<p class="card-fee" data-card-fee hidden role="status" aria-live="polite"></p><div class="pay-test" data-pay-test hidden></div>` + offersBox + walletLogin + consent() + `<p class="secure">${icon('lock', 16)} Payments are processed securely by our payment partner. Your hold is kept while you pay.</p>` + (charging() !== fx.base ? `<p class="muted small" data-charge-note>Your card is charged <b>${money(total, booking.currency)}</b> (${inr(total)}) in ${charging()} at today's rate.</p>` : '');
  const v = ctx.t.layout.payment;
  let html;
  switch (v) {
    case 'tabs': html = `<div class="card"><h2>Payment</h2><div class="pm-tabs" role="tablist">${methods.map((m) => opt(m, 'tab')).join('')}</div><div class="pm-detail" data-detail>Choose how you'd like to pay.</div>${payBtn}${secure}</div><div class="card">${sum}</div>`; break;
    case 'radios': html = `<div class="card"><h2>How would you like to pay?</h2><div class="pm-radios">${methods.map((m) => opt(m, 'radio')).join('')}</div>${payBtn}${secure}</div><div class="card">${sum}</div>`; break;
    case 'tiles': html = `<div class="card wide">${sum}</div><div class="card wide"><h2>Pick a payment method</h2><div class="pm-tiles">${methods.map((m) => opt(m, 'tile')).join('')}</div>${payBtn}${secure}</div>`; break;
    case 'split': html = `<div class="pay-dark">${sum}</div><div class="card"><h2>Pay securely</h2><div class="pm-list">${methods.map((m) => opt(m, 'row')).join('')}</div>${payBtn}${secure}</div>`; break;
    case 'accordion': html = `<div class="card"><h2>Payment options</h2>${methods.map((m, i) => `<details class="acc pm-acc" ${i === 0 ? 'open' : ''} data-acc="${m}"><summary>${icon(METHODS[m][1], 20)} ${METHODS[m][0]}</summary><p class="muted">${METHODS[m][2]}</p><button type="button" class="btn btn-primary" data-pm="${m}" data-pay-now>${icon('lock', 16)} Pay ${money(total)} with ${METHODS[m][0]}</button></details>`).join('')}${secure}</div><div class="card">${sum}</div>`; break;
    default: html = `<div class="card narrow-card">${sum}<label class="fld"><span>Pay with</span><select data-pm-select><option value="">Choose a method</option>${methods.map((m) => `<option value="${m}">${METHODS[m][0]}</option>`).join('')}</select></label>${payBtn}${secure}</div>`;
  }
  root.innerHTML = `${progress(2)}<section class="wrap pay pay-${v}">${html}</section>`;
  let chosen = '';
  const payBtnEl = root.querySelector('[data-pay]');
  // International card (Stripe): show the extra card markup and the amount
  // in the customer's currency before they pay (GET /payments/quote).
  let quoted = null;
  const feeEl = root.querySelector('[data-card-fee]');
  const payLabel = (amt) => { root.querySelectorAll('[data-pay], [data-pay-now]').forEach((b) => { if (!b.dataset.busy) b.innerHTML = `${icon('lock', 18)} Pay ${money(amt, booking.currency)}`; }); };
  async function quoteFor(m) {
    quoted = null;
    const chargeNote = root.querySelector('[data-charge-note]');
    if (chargeNote) chargeNote.hidden = m === 'international_card'; // the card note below gives the real amount
    if (feeEl) { feeEl.hidden = true; feeEl.innerHTML = ''; }
    if (m !== 'international_card') {
      const c = chargeOf(m);
      if (!charges?.customer_pays || m === 'fmt_wallet' || c <= 0) { payLabel(total); return null; }
      const row = charges.methods.find((x) => x.method === m) || {};
      const all = Number(row.booking_total || total + c);
      quoted = { card_fee: c, booking_total: all };
      if (feeEl) {
        feeEl.innerHTML = `${icon('card', 16)} <span>${esc(charges.label || 'Payment charge')} <b>${money(c, booking.currency)}</b> (incl. GST) is added for ${esc(METHODS[m][0].toLowerCase())}. Total <b>${money(all, booking.currency)}</b>. UPI has no extra charge.${row.note ? ` ${esc(row.note)}` : ''}</span>`;
        feeEl.hidden = false;
      }
      payLabel(all);
      return quoted;
    }
    try {
      const q = (await api('GET', `/payments/quote?booking_id=${Number(ctx.id)}&method=${m}&currency=${encodeURIComponent(charging())}`)).data;
      if (chosen !== m) return null;
      quoted = q;
      const fee = Number(q.card_fee || 0);
      const all = Number(q.booking_total || total);
      const inCur = q.charge_currency && q.charge_currency !== q.base_currency ? ` Your card is charged <b>${esc(q.charge_currency)} ${Number(q.charge_amount).toLocaleString('en', { minimumFractionDigits: 2, maximumFractionDigits: 3 })}</b>.` : '';
      if (feeEl) {
        feeEl.innerHTML = fee > 0
          ? `${icon('globe', 16)} <span>International card fee <b>${money(fee, booking.currency)}</b> is added for cards issued outside India. Total <b>${money(all, booking.currency)}</b>.${inCur}</span>`
          : `${icon('globe', 16)} <span>Pay with a card issued outside India.${inCur}</span>`;
        feeEl.hidden = false;
      }
      payLabel(all);
      return q;
    } catch (e) { toast(e.message); return null; }
  }
  // Test site only: the gateway's test details for the chosen method (Dec 29).
  const testHelp = (m) => {
    const el = root.querySelector('[data-pay-test]');
    const mode = charges?.test_server ? charges.methods?.find((x) => x.method === m)?.mode : null;
    if (!el) return;
    el.hidden = !(mode === 'test' || mode === 'simulated');
    el.innerHTML = mode === 'test'
      ? '<b>Test payment: no real money is taken.</b><ul><li><b>Card:</b> Visa 4100 2800 0000 1007, Mastercard 5500 6700 0000 1002 or RuPay 6527 6589 0000 1005, any future expiry, any CVV. Press Success or Failure on the bank page.</li><li><b>UPI:</b> success@razorpay or failure@razorpay (Cashfree: testsuccess@gocash, testfailure@gocash).</li><li><b>Net banking or wallet:</b> any bank, then Success or Failure.</li><li><b>Stop midway:</b> close the payment window; the booking stays on hold.</li></ul>'
      : mode === 'simulated' ? '<b>Test site without gateway test keys:</b> this method is paid at once without a payment window.' : '';
  };
  const choose = (m) => { chosen = m; testHelp(m); root.querySelectorAll('[data-pm]').forEach((b) => b.classList.toggle('on', b.dataset.pm === m)); if (payBtnEl) payBtnEl.disabled = !m; const d = root.querySelector('[data-detail]'); if (d && m) d.innerHTML = `<b>${METHODS[m][0]}</b><p class="muted">${METHODS[m][2]}. You'll be taken through our payment partner's secure step.</p>`; quoteFor(m); };
  root.querySelectorAll('[data-pm]').forEach((b) => b.addEventListener('click', () => { choose(b.dataset.pm); if (b.hasAttribute('data-pay-now')) pay(b); }));
  root.querySelectorAll('input[name=pm]').forEach((r) => r.addEventListener('change', () => choose(r.value)));
  root.querySelector('[data-pm-select]')?.addEventListener('change', (e) => choose(e.target.value));
  payBtnEl?.addEventListener('click', () => pay(payBtnEl));
  bindPoints(root, ctx, pts);
  root.querySelector('[data-wallet-login]')?.addEventListener('click', () => { toast('Sign in below, then continue to pay with your wallet.'); go(`#/travellers/${ctx.svc}`); });
  async function pay(btn) {
    if (!chosen) return;
    // The international card fee must be on screen before taking the money.
    if (chosen === 'international_card' && !quoted) { const q = await quoteFor(chosen); if (q && Number(q.card_fee) > 0) { toast('An international card fee applies. Check the new total, then tap Pay again.'); return; } }
    busy(btn, true, 'Processing payment…');
    try {
      let r;
      if (chosen === 'fmt_wallet') r = await api('POST', `${payBase}/${ctx.id}/confirm`, { wallet_amount: total.toFixed(2) });
      else {
        r = await api('POST', `${payBase}/${ctx.id}/confirm`, { wallet_amount: 0 });
        if (r.requires_payment) { const paid = await gatewayCheckout(ctx.id, chosen, charging()); r = await api('POST', `${payBase}/${ctx.id}/pay`, { method: chosen, currency: charging(), ...paid }); }
      }
      store.set('booking', { ...(saved || {}), booking: r.data });
      go(`#/done/${ctx.svc}/${ctx.id}`);
    } catch (e) { toast(e.message); busy(btn, false); }
  }
}

// Use points at checkout, and what this booking earns. Shown only to signed-in customers.
function pointsBox(p) {
  if (!p) return '';
  const n = (v) => Number(v || 0).toLocaleString('en-IN');
  const earn = p.earn && p.earn.points > 0 ? `<p class="pts-earn" data-pts-earn>${icon('star', 16)} <span>You'll earn <b>${n(p.earn.points)} points</b> ${p.earn.when === 'trip_completed' ? 'after your trip' : 'when this booking is confirmed'}${p.earn.campaign ? ` (${esc(p.earn.campaign)}, ${p.earn.multiplier}x)` : ''}.</span></p>` : '';
  if (!p.available && !p.applied_points) return p.balance > 0 && p.reason ? `<div class="pts-box off"><p class="small muted">${icon('star', 14)} You have ${n(p.balance)} points. ${esc(p.reason)}</p></div>${earn}` : earn;
  const val = p.applied_points || p.max_points;
  return `<div class="pts-box" data-pts><div class="pts-head">${icon('star', 18)}<b>Use your points</b><span class="muted small">${n(p.balance)} available</span></div>`
    + `<p class="small muted">Use ${n(p.min_points)} to ${n(p.max_points)} points on this booking (up to ${p.max_percent}% of it). ${n(p.max_points)} points = ${money(p.max_amount)} off.</p>`
    + `<div class="pts-row"><input type="number" inputmode="numeric" min="${p.min_points}" max="${p.max_points}" step="1" value="${val}" data-pts-in aria-label="Points to use"><button type="button" class="btn btn-ghost" data-pts-apply>${p.applied_points ? 'Update' : 'Apply'}</button>${p.applied_points ? '<button type="button" class="link" data-pts-remove>Remove</button>' : ''}</div>`
    + (p.applied_points ? `<p class="pts-ok small">${icon('check', 14)} ${n(p.applied_points)} points used: ${money(p.applied_amount)} off.</p>` : '') + `</div>${earn}`;
}
function bindPoints(root, ctx, p) {
  if (!p) return;
  const box = root.querySelector('[data-pts]');
  if (!box) return;
  const send = async (btn, points) => {
    busy(btn, true, points ? 'Applying…' : 'Removing…');
    try {
      const r = points ? await api('PUT', `/loyalty/bookings/${ctx.id}`, { points }) : await api('DELETE', `/loyalty/bookings/${ctx.id}`);
      const saved = store.get('booking');
      if (saved) store.set('booking', { ...saved, booking: r.data });
      toast(r.message || 'Updated.');
      payment(root, ctx);
    } catch (e) { toast(e.message); busy(btn, false); }
  };
  box.querySelector('[data-pts-apply]')?.addEventListener('click', (e) => {
    const v = Math.floor(Number(box.querySelector('[data-pts-in]').value));
    if (!(v >= p.min_points && v <= p.max_points)) { toast(`Enter between ${p.min_points} and ${p.max_points} points.`); return; }
    send(e.currentTarget, v);
  });
  box.querySelector('[data-pts-remove]')?.addEventListener('click', (e) => send(e.currentTarget, 0));
}

// ---------------------------------------------------------------- confirmation
const STATUS = { ticketed: 'Ticketed', confirmed: 'Confirmed', held: 'On hold', pending: 'Pending', cancelled: 'Cancelled', failed: 'Failed' };
const DOCS = { flight: 'ticket.pdf', hotel: 'voucher.pdf', bus: 'ticket.pdf', cab: 'voucher.pdf', cruise: 'ticket.pdf', activity: 'voucher.pdf', insurance: 'policy.pdf' };
export async function done(root, ctx) {
  const svc = SERVICES[ctx.svc];
  let b = store.get('booking')?.booking;
  if (svc.base && auth.token) { try { b = (await api('GET', `${svc.base}/${ctx.id}`)).data; } catch { /* keep cached */ } }
  if (!b) { root.innerHTML = '<div class="wrap empty"><h3>Booking not found</h3></div>'; return; }
  const ok = ['ticketed', 'confirmed'].includes(b.status);
  const ref = b.booking_code || b.booking_reference || b.id;
  const mask = (e) => { const [a, d] = String(e || '').split('@'); return d ? a.slice(0, 2) + '•••@' + d : ''; };
  root.innerHTML = `${progress(ok ? 4 : 3)}<section class="wrap narrow done"><div class="card done-card ota-done ${ok ? 'ok' : ''}"><div class="ota-done-head"><div class="done-ic">${icon(ok ? 'check' : 'lock', 40)}</div><div><h1>${ok ? 'Booking confirmed' : 'Booking ' + esc(b.status)}</h1><p class="muted">${b.contact_email ? `We've sent the details to <b>${esc(mask(b.contact_email))}</b>.` : 'Your booking details are below.'} Thank you for booking with ${esc(String(ctx.brand.name || 'us').replace(/\s*\((master|default)\)\s*$/i, ''))}.</p></div></div><dl><dt>Booking reference</dt><dd data-ref>${esc(ref)}</dd><dt>Status</dt><dd data-status data-raw="${esc(b.status)}"><span class="st-pill st-${esc(b.status)}">${esc(STATUS[b.status] || nice(b.status))}</span></dd>${b.supplier_booking_ref ? `<dt>${ctx.svc === 'flight' ? 'Airline PNR' : 'Confirmation no.'}</dt><dd>${esc(b.supplier_booking_ref)}</dd>` : ''}${(b.ticket_numbers || []).length ? `<dt>Ticket / voucher no.</dt><dd>${esc(b.ticket_numbers.join(', '))}</dd>` : ''}${Number(b.loyalty_discount) ? `<dt>Points used</dt><dd>${Number(b.loyalty_points_used).toLocaleString('en-IN')} (−${money(b.loyalty_discount)})</dd>` : ''}<dt>Amount paid</dt><dd>${money(b.total_amount, b.currency)}</dd>${ok && b.loyalty_earn && b.loyalty_earn.points > 0 ? `<dt>Points you'll earn</dt><dd data-earn>${Number(b.loyalty_earn.points).toLocaleString('en-IN')}${b.loyalty_earn.when === 'trip_completed' ? ' after your trip' : ''}</dd>` : ''}<dt>Travel date</dt><dd>${esc(fmtDate(b.travel_date_start || ''))}</dd></dl><div class="done-actions">${ok && DOCS[ctx.svc] ? `<button class="btn btn-primary" data-doc="${svc.base}/${b.id}/${DOCS[ctx.svc]}">Download ${DOCS[ctx.svc].replace('.pdf', '')}</button>` : ''}${ok && ctx.svc === 'flight' && b.can_hide_fare ? `<button class="btn btn-ghost" data-doc="${svc.base}/${b.id}/ticket.pdf?fare=0" data-name="ticket-no-fare.pdf">Ticket without fare</button>` : ''}${ok ? `<button class="btn btn-ghost" data-doc="/bookings/${b.id}/invoice.pdf">Download invoice</button>` : ''}<a class="btn btn-ghost" href="#/?s=${ctx.svc}">Book another</a></div>${ok ? confirmExtras(b, ctx.svc, svc.label, ctx.brand) : ''}</div></section>`;
  bindConfirm(root);
  root.querySelectorAll('[data-doc]').forEach((btn) => btn.addEventListener('click', async () => {
    try { const res = await api('GET', btn.dataset.doc, null, { raw: true }); const blob = await res.blob(); const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = btn.dataset.name || btn.dataset.doc.split('/').pop(); a.click(); }
    catch (e) { toast('Download failed: ' + e.message); }
  }));
}

// ---------------------------------------------------------------- login
// Sign in with the password, or with a one-time code (OTP) sent to the
// email or mobile on the account, or reset a forgotten password. Customers
// moved over from the old website sign in with OTP or "Forgot password".
export async function login(root, ctx) {
  const tfaField = '<label class="fld" data-tfa hidden><span>Code from your authenticator app</span><input name="two_factor_code" inputmode="numeric" autocomplete="one-time-code" maxlength="11"></label>';
  root.innerHTML = `<section class="wrap narrow"><div class="card login">
    <form data-pane="password" class="login-pane"><h2>Sign in</h2><label class="fld"><span>Email</span><input name="email" type="email" required autocomplete="username"></label><label class="fld"><span>Password</span><input name="password" type="password" required autocomplete="current-password"></label>${tfaField}<button class="btn btn-primary btn-lg" type="submit">Sign in</button><button class="btn btn-ghost" type="button" data-go="otp">Login with OTP instead</button><p class="small"><button class="link" type="button" data-go="forgot">Forgot password?</button></p></form>
    <form data-pane="otp" class="login-pane" hidden><h2>Sign in with a code</h2><p class="muted small" data-otp-note>No password needed. Enter the email or mobile number on your account and we will send you a one-time code.</p><label class="fld"><span>Email or mobile number</span><input name="login" required autocomplete="username" autocapitalize="none" spellcheck="false"></label><label class="fld" data-code hidden><span>6-digit code</span><input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}"></label>${tfaField}<button class="btn btn-primary btn-lg" type="submit" data-otp-btn>Send code</button><p class="small"><button class="link" type="button" data-resend hidden>Send a new code</button></p><p class="small"><button class="link" type="button" data-go="password">Sign in with password instead</button></p></form>
    <form data-pane="forgot" class="login-pane" hidden><h2>Reset your password</h2><p class="muted small" data-reset-note>Enter your email and we will send you a code to set a new password.</p><label class="fld"><span>Email</span><input name="email" type="email" required autocomplete="username"></label><label class="fld" data-reset hidden><span>Reset code from the email</span><input name="token" autocapitalize="characters" autocomplete="one-time-code" maxlength="12"></label><label class="fld" data-reset hidden><span>New password (8+ characters)</span><input name="password" type="password" minlength="8" autocomplete="new-password"></label><button class="btn btn-primary btn-lg" type="submit" data-reset-btn>Send reset code</button><p class="small"><button class="link" type="button" data-go="password">Back to sign in</button></p></form>
    <p class="muted small">Used our earlier website or app? Your trips and wallet are here: sign in with the same email or mobile using "Login with OTP", or set a new password. Booking as a guest? Just start a search. You only need an account for cabs, cruises, activities and insurance.</p>
  </div></section>`;
  const panes = Object.fromEntries([...root.querySelectorAll('[data-pane]')].map((f) => [f.dataset.pane, f]));
  const show = (name) => {
    const from = Object.values(panes).find((f) => !f.hidden);
    const typed = from?.email?.value || from?.login?.value || '';
    Object.entries(panes).forEach(([k, f]) => { f.hidden = k !== name; });
    const to = panes[name];
    if (typed && /@/.test(typed) && to.email && !to.email.value) to.email.value = typed;
    if (typed && to.login && !to.login.value) to.login.value = typed;
    (to.querySelector('input:not([hidden])') || to).focus?.();
  };
  root.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => show(b.dataset.go)));
  // Back to the page that sent them here; home when sign-in was the first page opened.
  const signedIn = (r) => { auth.save(r.token, r.user); ctx.refreshChrome?.(); (window.__fmtPages || 0) > 1 ? history.back() : go('#/'); };
  const needTfa = (f, err) => { if (err?.body?.two_factor_required) { f.querySelector('[data-tfa]').hidden = false; f.two_factor_code.focus(); return true; } return false; };

  panes.password.addEventListener('submit', async (e) => {
    e.preventDefault(); const f = e.currentTarget; const btn = f.querySelector('[type=submit]'); busy(btn, true, 'Signing in…');
    try { signedIn(await api('POST', '/auth/login', { email: f.email.value, password: f.password.value, two_factor_code: f.two_factor_code.value.trim() || undefined })); }
    catch (err) { if (!needTfa(f, err)) toast(err.message); busy(btn, false); }
  });

  // Login with OTP: ask for a code, then verify it.
  const o = panes.otp; const oBtn = o.querySelector('[data-otp-btn]'); const resendBtn = o.querySelector('[data-resend]');
  let sent = false; let timer = 0;
  const countdown = (secs) => {
    clearInterval(timer); let left = Math.max(0, Number(secs) || 0); resendBtn.hidden = false;
    const tick = () => { resendBtn.disabled = left > 0; resendBtn.textContent = left > 0 ? `Send a new code in ${left}s` : 'Send a new code'; left--; if (left < -1) clearInterval(timer); };
    tick(); timer = setInterval(tick, 1000);
  };
  const ask = async () => {
    const r = await api('POST', '/auth/otp/request', { login: o.login.value.trim() });
    sent = true; o.querySelector('[data-code]').hidden = false; o.code.required = true; o.code.value = ''; o.code.focus();
    o.querySelector('[data-otp-note]').textContent = (r?.message || 'We have sent you a 6-digit code.') + ' It works once and expires in 10 minutes.';
    oBtn.textContent = 'Verify and sign in'; oBtn.dataset.label = oBtn.innerHTML; countdown(r?.resend_after ?? 60);
  };
  o.login.addEventListener('input', () => { if (!sent) return; sent = false; o.querySelector('[data-code]').hidden = true; o.code.required = false; oBtn.textContent = 'Send code'; oBtn.dataset.label = oBtn.innerHTML; resendBtn.hidden = true; clearInterval(timer); });
  o.addEventListener('submit', async (e) => {
    e.preventDefault(); busy(oBtn, true, sent ? 'Signing in…' : 'Sending…');
    try {
      if (!sent) { await ask(); busy(oBtn, false); return; }
      signedIn(await api('POST', '/auth/otp/verify', { login: o.login.value.trim(), code: o.code.value.trim(), two_factor_code: o.two_factor_code.value.trim() || undefined }));
    } catch (err) { if (typeof err.body?.resend_after === 'number') countdown(err.body.resend_after); if (!needTfa(o, err)) toast(err.message); busy(oBtn, false); }
  });
  resendBtn.addEventListener('click', async () => {
    resendBtn.disabled = true;
    try { await ask(); toast('New code sent.'); } catch (err) { if (typeof err.body?.resend_after === 'number') countdown(err.body.resend_after); else resendBtn.disabled = false; toast(err.message); }
  });

  // Forgot password: code by email, then a new password and straight in.
  const fp = panes.forgot; const fBtn = fp.querySelector('[data-reset-btn]'); let resetSent = false;
  fp.addEventListener('submit', async (e) => {
    e.preventDefault(); busy(fBtn, true, 'Please wait…');
    try {
      if (!resetSent) {
        const r = await api('POST', '/auth/forgot-password', { email: fp.email.value.trim() });
        resetSent = true; fp.querySelectorAll('[data-reset]').forEach((el) => { el.hidden = false; el.querySelector('input').required = true; });
        fp.querySelector('[data-reset-note]').textContent = (r?.message || 'If that email has an account, we have sent a reset code.') + ' Enter it with your new password.';
        fBtn.dataset.label = 'Set password and sign in'; busy(fBtn, false); fp.token.focus(); return;
      }
      await api('POST', '/auth/reset-password', { email: fp.email.value.trim(), token: fp.token.value.trim().toUpperCase(), password: fp.password.value, password_confirmation: fp.password.value });
      toast('Password changed. Signing you in.');
      try { signedIn(await api('POST', '/auth/login', { email: fp.email.value.trim(), password: fp.password.value })); }
      catch (err) { show('password'); panes.password.email.value = fp.email.value.trim(); if (!needTfa(panes.password, err)) toast(err.message); }
    } catch (err) { toast(err.message); busy(fBtn, false); }
  });
}

// ---------------------------------------------------------------- template gallery
export async function gallery(root, ctx) {
  root.innerHTML = `<section class="wrap"><div class="gal-head"><h1>${TEMPLATES.length} storefront templates</h1><p class="muted">Each template is a complete design for the whole booking journey: header, home and search, results, details, traveller form, payment and footer. White-label partners choose one in their storefront settings. Click a template to preview it here, or <a href="studio.html">open the Theme studio</a> to see every page of a template on a laptop and a phone side by side.</p></div><div class="gallery">${TEMPLATES.map((t) => `<a class="gal ${t.id === ctx.t.id ? 'on' : ''}" href="?template=${t.id}#/" data-tpl="${t.id}"><div class="gal-swatch" style="background:${t.colors.bg}"><i style="background:${t.colors.primary}"></i><i style="background:${t.colors.accent}"></i><span style="color:${t.dark ? '#fff' : '#111'};font-family:'${t.fonts.head}'">Aa</span></div><div class="gal-body"><b>${t.id}. ${esc(t.name)}</b><small>${esc(t.audience)}</small><ul>${Object.keys(AXES).map((a) => `<li><span>${a}</span>${t.layout[a]}</li>`).join('')}</ul></div></a>`).join('')}</div></section>`;
}

export { ORDER };
