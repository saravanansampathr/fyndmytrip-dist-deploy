// The full travel-agency home page under the search box, in the shape our
// partners knew from the original FyndMyTrip white-label themes: an offers
// slider, popular flights, hotels, holidays and visas (each with Domestic /
// International tabs), about us, testimonials, awards, a travel blog,
// contact details and a newsletter sign-up.
//
// Every section uses real data only. Offers come from coupons and the
// partner's banners; packages and visas from the catalogue; testimonials,
// awards and blog posts are what the partner writes in Website content, and
// those sections stay hidden until there is something to show. Nothing here
// invents ratings, prices or reviews.
//
// The look follows the template: html[data-sections] picks the card style
// (cards, overlay, rounded, framed, minimal); colours, fonts and corner
// radius come from the template's CSS variables. Styles: css/home.css.
import { SERVICES, defaults } from './services.js';
import { api, store } from './api.js';
import { esc, icon, money } from './ui.js';
import { PREVIEW } from './preview.js';
import * as kit from './kit.js';

const qs = (o) => new URLSearchParams(o).toString();
const strip = (html) => String(html || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const safeUrl = (u) => (/^(https?:\/\/|\/|#)/.test(String(u || '')) ? String(u) : '');
// The catalogue's stock illustrations are placeholders; only real photos are shown as photos.
const photo = (u) => (u && !/\.svg(\?|$)/i.test(u) ? safeUrl(u) : '');
const flag = (cc) => (/^[A-Z]{2}$/.test(cc || '') ? String.fromCodePoint(...[...cc].map((c) => 0x1f1a5 + c.charCodeAt(0))) : '');

// ---------------------------------------------------------------- data
const CITY = {
  DEL: 'New Delhi', BOM: 'Mumbai', BLR: 'Bengaluru', MAA: 'Chennai', GOI: 'Goa', HYD: 'Hyderabad', CCU: 'Kolkata', COK: 'Kochi', AMD: 'Ahmedabad', PNQ: 'Pune', JAI: 'Jaipur', SXR: 'Srinagar',
  DXB: 'Dubai', SIN: 'Singapore', BKK: 'Bangkok', KUL: 'Kuala Lumpur', LHR: 'London', DPS: 'Bali', MLE: 'Malé', AUH: 'Abu Dhabi',
};
const FLIGHTS = {
  domestic: [['DEL', 'BOM'], ['BOM', 'GOI'], ['BLR', 'DEL'], ['MAA', 'BLR'], ['HYD', 'DEL'], ['CCU', 'DEL'], ['DEL', 'SXR'], ['BOM', 'COK']],
  international: [['DEL', 'DXB'], ['BOM', 'SIN'], ['BLR', 'DXB'], ['MAA', 'SIN'], ['DEL', 'BKK'], ['BOM', 'LHR'], ['DEL', 'DPS'], ['COK', 'AUH']],
};
// city, one line, scene, sky tone
const HOTELS = {
  domestic: [['Goa', 'Beach resorts and villas', 'sea', 0], ['Jaipur', 'Palace hotels and havelis', 'city', 1], ['Manali', 'Mountain lodges and cottages', 'peaks', 2], ['Udaipur', 'Lake-view heritage stays', 'city', 3], ['Munnar', 'Tea-estate bungalows', 'hills', 4], ['Srinagar', 'Houseboats on Dal Lake', 'peaks', 5]],
  international: [['Dubai', 'Skyline towers and desert camps', 'city', 1], ['Singapore', 'Marina Bay and Sentosa stays', 'city', 4], ['Bali', 'Pool villas and jungle retreats', 'sea', 0], ['Bangkok', 'Riverside and city hotels', 'city', 3], ['Maldives', 'Over-water villas', 'sea', 5], ['Paris', 'Boutique hotels by the Seine', 'city', 2]],
};

// ---------------------------------------------------------------- building blocks
const head = (title, sub, extra = '') => `<div class="h-head"><div><h2>${title}</h2>${sub ? `<p class="muted">${sub}</p>` : ''}</div>${extra}</div>`;
const tabs = (group, list = [['domestic', 'Domestic'], ['international', 'International']]) => `<div class="h-tabs" role="tablist" data-tabs="${group}">${list.map(([k, l], i) => `<button type="button" role="tab" aria-selected="${!i}" class="${i ? '' : 'on'}" data-tab="${k}">${l}</button>`).join('')}</div>`;
const arrows = `<div class="h-arrows"><button type="button" class="h-arrow" data-dir="-1" aria-label="Previous">${icon('arrow', 18)}</button><button type="button" class="h-arrow" data-dir="1" aria-label="Next">${icon('arrow', 18)}</button></div>`;
/** A horizontal slider: scroll-snap track with arrow buttons and dots. */
const rail = (inner, cls = '') => `<div class="h-rail ${cls}"><div class="h-track" tabindex="0">${inner}</div>${arrows}<div class="h-dots" aria-hidden="true"></div></div>`;
const sec = (id, cls, body) => `<section class="sec h-sec ${cls}" id="${id}"><div class="wrap">${body}</div></section>`;

/** Illustrated destination art: sky, sun and the place's silhouette, in the template's colours. */
function art(sceneKey, tone, label) {
  return `<div class="h-art h-sky${tone % 6}" aria-hidden="true"><i class="h-sun"></i><svg viewBox="0 0 1440 200" preserveAspectRatio="xMidYMax slice" fill="currentColor">${kit.scene(sceneKey)}</svg>${label ? `<b class="h-art-label">${esc(label)}</b>` : ''}</div>`;
}

// ---------------------------------------------------------------- sections
function flightsHtml(ctx) {
  const card = ([a, b]) => {
    const q = { ...defaults(SERVICES.flight), origin: a, destination: b };
    return `<a class="h-card h-flight" href="#/results/flight?${qs(q)}"><span class="h-fl-ic">${icon('plane', 22)}</span><span class="h-fl-route"><span><em>${esc(a)}</em><b>${esc(CITY[a] || a)}</b></span><i aria-hidden="true">${icon('arrow', 14)}</i><span><em>${esc(b)}</em><b>${esc(CITY[b] || b)}</b></span></span><small>One way · Economy</small><span class="h-go">Search flights ${icon('arrow', 14)}</span></a>`;
  };
  const panes = Object.entries(FLIGHTS).map(([k, list], i) => `<div class="h-pane" data-pane="${k}" ${i ? 'hidden' : ''}>${rail(list.map(card).join(''), 'h-rail-sm')}</div>`).join('');
  return sec('h-flights', '', head('Popular flights', 'One tap searches today’s fares for the route.', tabs('flights')) + panes);
}

function hotelsHtml() {
  const card = ([city, line, sc, tone]) => {
    const q = { ...defaults(SERVICES.hotel), city };
    return `<a class="h-card h-place" href="#/results/hotel?${qs(q)}">${art(sc, tone, city)}<div class="h-body"><b>${esc(city)}</b><small>${esc(line)}</small><span class="h-go">See hotels ${icon('arrow', 14)}</span></div></a>`;
  };
  const panes = Object.entries(HOTELS).map(([k, list], i) => `<div class="h-pane" data-pane="${k}" ${i ? 'hidden' : ''}>${rail(list.map(card).join(''))}</div>`).join('');
  return sec('h-hotels', 'sec-alt', head('Popular hotels', 'Stays in the places our travellers book most.', tabs('hotels')) + panes);
}

const pkgSkeleton = '<p class="muted h-loading">Loading packages…</p>';
function holidaysHtml() {
  return sec('h-holidays', '', head('Popular holiday packages', 'Stays, transfers and sightseeing in one booking.', tabs('holidays')) + `<div class="h-pane" data-pane="domestic">${pkgSkeleton}</div><div class="h-pane" data-pane="international" hidden>${pkgSkeleton}</div>`);
}
function pkgCard(p, i) {
  const q = { q: '', travel_date: defaults(SERVICES.holiday).travel_date, travellers: 2 };
  const img = photo(p.cover_image_url);
  const place = p.destination_city || p.route_summary || '';
  const media = img ? `<div class="h-art h-photo" style="--img:url('${esc(img)}')"><b class="h-art-label">${esc(place)}</b></div>` : art(['sea', 'peaks', 'city', 'hills'][i % 4], i, place);
  return `<a class="h-card h-pkg" href="#/details/holiday/${encodeURIComponent(p.slug)}?${qs(q)}" data-pkg="${esc(p.slug)}">${media}<span class="h-chip">${p.duration_nights}N / ${p.duration_days}D</span><div class="h-body"><b>${esc(p.name)}</b><small>${esc(place)}</small><span class="h-price"><small>Starting from</small> ${money(p.sell_price, p.currency)}<small> per person</small></span></div></a>`;
}

function visaHtml() {
  return sec('h-visa', 'sec-alt', head('Popular visa destinations', 'Apply online. We check your documents before they go in.') + '<div class="h-visa-list"><p class="muted h-loading">Loading visas…</p></div>');
}
function visaCard(v) {
  const q = { ...defaults(SERVICES.visa), q: v.destination_country_name };
  return `<a class="h-card h-visa" href="#/details/visa/${encodeURIComponent(v.id)}?${qs(q)}"><span class="h-flag" aria-hidden="true">${flag(v.destination_country) || icon('passport', 26)}</span><div class="h-body"><b>${esc(v.destination_country_name)}</b><small>${esc(v.visa_type)}</small><span class="h-price"><small>From</small> ${money(v.sell_price, v.currency)}</span></div></a>`;
}

function aboutHtml(ctx) {
  const b = ctx.brand;
  const text = strip(b.about) || `${b.name} books flights, hotels, buses, cabs, holiday packages, cruises, activities, travel insurance and visas, with live fares, taxes shown upfront and instant confirmation.`;
  return sec('h-about', '', `<div class="h-about"><div class="h-about-art" aria-hidden="true">${art('sea', 0)}${art('peaks', 4)}${art('city', 3)}</div><div class="h-about-copy"><span class="h-eyebrow">About us</span><h2>Travel planned and booked by ${esc(b.name)}</h2><p>${esc(text.length > 520 ? text.slice(0, 517) + '…' : text)}</p><ul class="h-stats"><li><b>9</b><small>Travel services</small></li><li data-stat="pkgs" hidden><b></b><small>Holiday packages</small></li><li data-stat="visas" hidden><b></b><small>Visa countries</small></li></ul><a class="btn btn-primary" href="#h-contact">Talk to us</a></div></div>`);
}

const stars = (n) => `<span class="h-stars" aria-label="${n} out of 5">${[1, 2, 3, 4, 5].map((i) => `<i class="${i <= n ? 'on' : ''}">${icon('star', 14)}</i>`).join('')}</span>`;
function testimonialCard(t) {
  const d = t.data || {};
  const img = photo(t.image_url);
  const who = t.title || 'Traveller';
  return `<figure class="h-card h-quote"><span class="h-q" aria-hidden="true">“</span><blockquote>${esc(strip(t.body))}</blockquote><figcaption>${img ? `<img src="${esc(img)}" alt="" loading="lazy">` : `<span class="h-av">${esc(who[0].toUpperCase())}</span>`}<span><b>${esc(who)}</b>${d.place ? `<small>${esc(d.place)}</small>` : ''}${d.rating ? stars(Math.max(1, Math.min(5, +d.rating))) : ''}</span></figcaption></figure>`;
}
function awardCard(a) {
  const img = photo(a.image_url);
  const d = a.data || {};
  return `<figure class="h-card h-award">${img ? `<div class="h-art h-photo" style="--img:url('${esc(img)}')"></div>` : `<div class="h-art h-medal" aria-hidden="true">${icon('star', 46)}</div>`}<figcaption class="h-body"><b>${esc(a.title || '')}</b>${d.year || a.body ? `<small>${esc([d.year, strip(a.body)].filter(Boolean).join(' · '))}</small>` : ''}</figcaption></figure>`;
}
function blogCard(p, i) {
  const img = photo(p.image_url);
  const d = p.data || {};
  const link = safeUrl(p.link_url);
  const when = d.date || p.starts_at;
  let date = '';
  if (when) { try { date = new Date(when).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }); } catch { /* bad date */ } }
  const text = strip(p.body);
  const tag = link ? 'a' : 'article';
  return `<${tag} class="h-card h-post"${link ? ` href="${esc(link)}"${/^https?:/.test(link) ? ' target="_blank" rel="noopener"' : ''}` : ''}>${img ? `<div class="h-art h-photo" style="--img:url('${esc(img)}')"></div>` : art(['hills', 'sea', 'city'][i % 3], i + 2)}<div class="h-body">${date ? `<small class="h-date">${icon('clock', 13)} ${esc(date)}</small>` : ''}<b>${esc(p.title || '')}</b><p>${esc(text.length > 150 ? text.slice(0, 147) + '…' : text)}</p>${link ? `<span class="h-go">Read more ${icon('arrow', 14)}</span>` : ''}</div></${tag}>`;
}

function contactHtml(ctx) {
  const b = ctx.brand;
  const email = b.support_email || '';
  const phone = b.support_phone || '';
  const addr = strip(b.business_address);
  const items = [
    email && `<a class="h-ci" href="mailto:${esc(email)}">${icon('card', 22)}<span><small>Email us</small><b>${esc(email)}</b></span></a>`,
    phone && `<a class="h-ci" href="tel:${esc(phone.replace(/[^+\d]/g, ''))}">${icon('phone', 22)}<span><small>Call us</small><b>${esc(phone)}</b></span></a>`,
    addr && `<div class="h-ci">${icon('globe', 22)}<span><small>Visit us</small><b>${esc(addr)}</b></span></div>`,
  ].filter(Boolean).join('');
  if (!items) return '';
  const map = addr ? `<iframe class="h-map" title="Map of our office" loading="lazy" referrerpolicy="no-referrer" src="https://maps.google.com/maps?q=${encodeURIComponent(addr)}&z=15&output=embed"></iframe>` : '';
  const form = email ? `<form class="h-cform" data-contact="${esc(email)}"><h3>Send us a message</h3><div class="grid-2"><label class="fld"><span>Your name</span><input name="name" required maxlength="80"></label><label class="fld"><span>Phone</span><input name="phone" type="tel" maxlength="20"></label></div><label class="fld"><span>Email</span><input name="email" type="email" required maxlength="120"></label><label class="fld"><span>How can we help?</span><textarea name="message" rows="4" required maxlength="1500"></textarea></label><button class="btn btn-primary" type="submit">${icon('arrow', 16)} Send message</button><small class="muted">Opens your email app with the message ready to send.</small></form>` : '';
  return sec('h-contact', '', head('Contact us', 'Questions about a trip or a booking? We are here to help.') + `<div class="h-contact"><div class="h-cinfo">${items}${map}</div>${form}</div>`);
}

function newsletterHtml(ctx) {
  return sec('h-news', '', `<div class="h-news">${art('path', 1)}<div class="h-news-copy"><h2>Get updates &amp; more</h2><p>Fare drops, new holiday packages and offers from ${esc(ctx.brand.name)}, about twice a month.</p><form class="h-news-form" data-news><label class="sr" for="h-news-email">Email address</label><input id="h-news-email" name="email" type="email" required placeholder="Your email address" maxlength="191"><button class="btn btn-primary" type="submit">Subscribe</button></form><small class="h-news-msg" role="status"></small></div></div>`);
}

// ---------------------------------------------------------------- render + bind
/** HTML for every section; the parts that need the API fill in after render. */
export function sectionsHtml(ctx) {
  return flightsHtml(ctx) + hotelsHtml() + holidaysHtml() + visaHtml() + aboutHtml(ctx)
    + '<div id="h-cms"></div>' + contactHtml(ctx) + newsletterHtml(ctx);
}

export function bindSections(root, ctx) {
  bindTabs(root);
  root.querySelectorAll('.h-rail').forEach(bindRail);
  loadPackages(root);
  loadVisas(root);
  loadCms(root);
  bindContact(root);
  bindNews(root);
}

function bindTabs(root) {
  root.querySelectorAll('[data-tabs]').forEach((bar) => {
    const box = bar.closest('.h-sec');
    bar.querySelectorAll('[data-tab]').forEach((b) => b.addEventListener('click', () => {
      bar.querySelectorAll('[data-tab]').forEach((x) => { const on = x === b; x.classList.toggle('on', on); x.setAttribute('aria-selected', String(on)); });
      box.querySelectorAll('[data-pane]').forEach((p) => { p.hidden = p.dataset.pane !== b.dataset.tab; if (!p.hidden) p.querySelectorAll('.h-rail').forEach((r) => r.dispatchEvent(new Event('h-refresh'))); });
    }));
  });
}

export function bindRail(r) {
  const track = r.querySelector('.h-track');
  const dots = r.querySelector('.h-dots');
  const prev = r.querySelector('[data-dir="-1"]'), next = r.querySelector('[data-dir="1"]');
  const step = () => { const c = track.firstElementChild; return c ? c.getBoundingClientRect().width + parseFloat(getComputedStyle(track).columnGap || 16) : track.clientWidth; };
  const pages = () => Math.max(1, Math.ceil((track.scrollWidth - 2) / Math.max(1, track.clientWidth)));
  const update = () => {
    const max = track.scrollWidth - track.clientWidth;
    prev.disabled = track.scrollLeft <= 2; next.disabled = track.scrollLeft >= max - 2;
    r.classList.toggle('h-fits', max <= 2);
    const n = pages(), at = max > 2 ? Math.round((track.scrollLeft / max) * (n - 1)) : 0;
    if (dots.childElementCount !== n) dots.innerHTML = n > 1 ? Array.from({ length: n }, () => '<i></i>').join('') : '';
    [...dots.children].forEach((d, i) => d.classList.toggle('on', i === at));
  };
  [prev, next].forEach((b) => b.addEventListener('click', () => track.scrollBy({ left: +b.dataset.dir * Math.max(step(), track.clientWidth - step()), behavior: 'smooth' })));
  track.addEventListener('scroll', () => requestAnimationFrame(update), { passive: true });
  r.addEventListener('h-refresh', update);
  window.addEventListener('resize', update);
  update();
}

function fill(el, html) { if (!el) return null; el.innerHTML = html; el.querySelectorAll('.h-rail').forEach(bindRail); return el; }

function loadPackages(root) {
  const all = [];
  let total = 0;
  ['domestic', 'international'].forEach((scope) => {
    const pane = root.querySelector(`#h-holidays [data-pane="${scope}"]`);
    api('GET', '/packages', { per_page: 8, booking_scope: scope }).then((r) => {
      const list = r.data || [];
      all.push(...list); store.set('offers:holiday', all);
      total += +r.total || list.length;
      setStat(root, 'pkgs', total);
      fill(pane, list.length ? rail(list.map(pkgCard).join('')) : `<p class="muted">No ${scope} packages yet.</p>`);
    }).catch(() => fill(pane, '<p class="muted">Packages are unavailable right now.</p>'));
  });
}

function setStat(root, key, n) {
  const li = root.querySelector(`[data-stat=${key}]`);
  if (!li || !(+n > 0)) return;
  li.dataset.n = n; li.hidden = false;
  li.querySelector('b').textContent = Number(n).toLocaleString('en-IN') + (key === 'pkgs' ? '+' : '');
}

function loadVisas(root) {
  const box = root.querySelector('#h-visa .h-visa-list');
  api('GET', '/visa', { per_page: 12 }).then((r) => {
    const list = r.data || [];
    store.set('offers:visa', list);
    // Products, not countries, are paginated; count countries only when the page holds them all.
    if (!r.last_page || r.last_page <= 1) setStat(root, 'visas', new Set(list.map((v) => v.destination_country)).size);
    if (!list.length) { root.querySelector('#h-visa')?.remove(); return; }
    fill(box, rail(list.map(visaCard).join(''), 'h-rail-sm'));
  }).catch(() => root.querySelector('#h-visa')?.remove());
}

function loadCms(root) {
  const box = root.querySelector('#h-cms');
  api('GET', '/content', { type: 'testimonial,award,blog' }).then((r) => {
    const d = r.data || {};
    let html = '';
    if ((d.testimonial || []).length) html += sec('h-reviews', 'h-dark', head('What our travellers say', '') + rail(d.testimonial.map(testimonialCard).join(''), 'h-rail-quotes'));
    if ((d.award || []).length) html += sec('h-awards', '', head('Awards &amp; recognition', '') + rail(d.award.map(awardCard).join('')));
    if ((d.blog || []).length) html += sec('h-blog', 'sec-alt', head('Travel tips &amp; stories', 'Ideas and advice for your next trip.') + rail(d.blog.map(blogCard).join('')));
    fill(box, html);
  }).catch(() => { /* optional sections */ });
}

function bindContact(root) {
  const f = root.querySelector('form[data-contact]');
  f?.addEventListener('submit', (e) => {
    e.preventDefault();
    const v = Object.fromEntries(new FormData(f).entries());
    const body = `${v.message}\n\n${v.name}${v.phone ? '\n' + v.phone : ''}\n${v.email}`;
    location.href = `mailto:${f.dataset.contact}?subject=${encodeURIComponent('Enquiry from ' + v.name)}&body=${encodeURIComponent(body)}`;
  });
}

function bindNews(root) {
  const f = root.querySelector('form[data-news]');
  const msg = root.querySelector('.h-news-msg');
  f?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = f.querySelector('button');
    btn.disabled = true;
    try {
      await api('POST', '/newsletter/subscribe', { email: f.email.value.trim() });
      msg.textContent = 'You are subscribed. Watch your inbox for our next update.'; msg.className = 'h-news-msg ok'; f.reset();
    } catch (err) {
      msg.textContent = PREVIEW ? 'Sign-ups are switched off in the theme preview.' : (err.message || 'Could not subscribe right now. Please try again.'); msg.className = 'h-news-msg bad';
    } finally { btn.disabled = false; }
  });
}
