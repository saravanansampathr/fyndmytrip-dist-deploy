/*
 * FyndMyTrip website: analytics and ads tags (Dec 26 2026).
 *
 * Loads Google Analytics 4, Google Tag Manager, Google Ads and the Meta
 * (Facebook) Pixel for the IDs saved in Admin settings -> Analytics & ads
 * (GET /whitelabel/current -> data.tracking, per website / tenant). Only IDs
 * come from the API; this file builds the standard tags itself.
 *
 * Consent: when the site keeps "Ask visitors first" on (the default), nothing
 * loads until the visitor presses Accept in the cookie banner. The choice is
 * kept in this browser (localStorage fmt_cookie_consent = all | essential) and
 * can be changed from the "Cookie settings" link added to the footer.
 *
 * Events (GA4 name / Meta name):
 *   page view on every page change   page_view / PageView
 *   service page with a search       search / Search
 *   holiday package page             view_item / ViewContent
 *   a checkout page                  begin_checkout / InitiateCheckout
 *   enquiry or quote request sent    generate_lead / Lead (+ Google Ads lead conversion)
 *   "Booking confirmed" shown        purchase / Purchase (+ Google Ads purchase conversion)
 * A purchase is reported once per booking ID in this browser. Staff and
 * partner admins are never tracked. No names, emails or phone numbers are sent.
 *
 * Needs window.FMTApi (the portal's API client, from tools/data-transfer) and
 * window.FMTStore (signed-in user). Added by tools/tracking/patch_tracking.py.
 */
(function () {
  'use strict';
  if (window.FMTTracking) return;
  var KEY = 'fmt_cookie_consent', DONE = 'fmt_tracked_bookings';
  var STAFF = ['super_admin', 'staff', 'staff_user', 'partner_admin'];
  var SERVICES = /^\/(flights|hotels|buses|cabs|holidays|cruises|activities|insurance|visa)\/?$/;
  var tags = {}, brand = 'our website', loaded = false, bookings = {}, lastPath = null;

  function store(k, v) { try { if (v === undefined) return window.localStorage.getItem(k); window.localStorage.setItem(k, v); } catch (e) { return null; } return v; }
  function user() { try { return window.FMTStore.getState().auth.user || null; } catch (e) { return null; } }
  function isStaff() { var u = user(); return !!(u && STAFF.indexOf(u.role) >= 0); }
  function hasIds() { return !!(tags.ga4_id || tags.gtm_id || tags.google_ads_id || tags.meta_pixel_id); }
  function consent() { return store(KEY); }

  function addScript(src, text) {
    var s = document.createElement('script');
    if (src) { s.async = true; s.src = src; } else { s.text = text; }
    document.head.appendChild(s);
  }

  // ---- the standard tags, built from validated IDs only
  function load() {
    if (loaded || !hasIds() || isStaff()) return;
    loaded = true;
    var gid = tags.ga4_id || tags.google_ads_id;
    if (gid && /^(G|AW)-[A-Z0-9-]+$/.test(gid)) {
      addScript('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(gid));
      window.dataLayer = window.dataLayer || [];
      window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
      window.gtag('js', new Date());
      // Page views are sent by this file on each page change (the site never reloads).
      if (tags.ga4_id && /^G-[A-Z0-9]+$/.test(tags.ga4_id)) window.gtag('config', tags.ga4_id, { send_page_view: false });
      if (tags.google_ads_id && /^AW-\d+$/.test(tags.google_ads_id)) window.gtag('config', tags.google_ads_id, { send_page_view: false });
    }
    if (tags.gtm_id && /^GTM-[A-Z0-9]+$/.test(tags.gtm_id)) {
      window.dataLayer = window.dataLayer || [];
      window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
      addScript('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(tags.gtm_id));
    }
    if (tags.meta_pixel_id && /^\d{10,20}$/.test(tags.meta_pixel_id)) {
      addScript(null, "!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','" + tags.meta_pixel_id + "');");
    }
    lastPath = null;
    route();
  }

  // ---- sending events (GA4, Google Ads, Meta, and the GTM data layer)
  function send(ga, meta, params, metaParams, adsLabel) {
    if (!loaded || isStaff()) return;
    params = params || {};
    if (window.gtag && tags.ga4_id) window.gtag('event', ga, Object.assign({ send_to: tags.ga4_id }, params));
    if (window.gtag && adsLabel && tags.google_ads_id && tags[adsLabel]) {
      window.gtag('event', 'conversion', Object.assign({ send_to: tags.google_ads_id + '/' + tags[adsLabel] }, params.value != null ? { value: params.value, currency: params.currency } : {}, params.transaction_id ? { transaction_id: params.transaction_id } : {}));
    }
    if (window.fbq && meta) window.fbq('track', meta, metaParams || {});
    if (tags.gtm_id && window.dataLayer) window.dataLayer.push(Object.assign({ event: ga }, params));
  }

  function route() {
    var path = window.location.pathname, full = path + window.location.search;
    if (full === lastPath) return;
    lastPath = full;
    // The app sets the page title a moment after the address changes.
    setTimeout(function () {
      send('page_view', 'PageView', { page_location: window.location.href, page_path: path, page_title: document.title });
      var m = path.match(SERVICES);
      if (m && window.location.search.length > 1) send('search', 'Search', { search_term: m[1] }, { content_category: m[1] });
      var h = path.match(/^\/holidays\/([^/]+)\/?$/);
      if (h) send('view_item', 'ViewContent', { items: [{ item_id: h[1], item_category: 'holiday' }] }, { content_ids: [h[1]], content_type: 'product', content_category: 'holiday' });
      var c = path.match(/^\/([a-z]+)\/checkout\/?$/);
      if (c) send('begin_checkout', 'InitiateCheckout', { items: [{ item_category: c[1] }] }, { content_category: c[1] });
    }, 400);
  }

  // ---- what the API tells us about bookings and enquiries
  function remember(o, depth) {
    if (!o || typeof o !== 'object' || depth > 3) return;
    if (Array.isArray(o)) { if (o.length <= 5) o.forEach(function (x) { remember(x, depth + 1); }); return; }
    var code = o.booking_code || o.booking_reference;
    if (typeof code === 'string' && /^[A-Z0-9-]{6,30}$/.test(code) && (o.total_amount != null || o.amount != null)) {
      bookings[code] = { value: Number(o.total_amount != null ? o.total_amount : o.amount) || 0, currency: o.currency || 'INR', type: o.product_type || o.module || o.type || '', status: o.status || '', at: Date.now() };
    }
    ['data', 'booking', 'bookings'].forEach(function (k) { if (o[k]) remember(o[k], depth + 1); });
  }
  // Customer enquiries: holiday enquiry / custom quote, and the emailed visa checklist.
  var LEAD = /\/packages\/[^/]+\/(enquire|quote)\/?(\?|$)|\/visa-checklists\/[^/]+\/?(\?|$)/;
  function watchApi() {
    var api = window.FMTApi;
    if (!api || !api.interceptors || api.__fmtTracking) return !!(api && api.__fmtTracking);
    api.__fmtTracking = true;
    api.interceptors.response.use(function (r) {
      try {
        remember(r.data, 0);
        var method = String((r.config && r.config.method) || '').toLowerCase(), url = String((r.config && r.config.url) || '');
        if (method === 'post' && LEAD.test(url)) send('generate_lead', 'Lead', {}, {}, 'google_ads_lead_label');
      } catch (e) { /* tracking never breaks the site */ }
      return r;
    });
    return true;
  }

  // ---- a paid booking: the page shows "Booking confirmed" (or "your booking is confirmed")
  function tracked(code) { try { return (JSON.parse(store(DONE) || '[]')).indexOf(code) >= 0; } catch (e) { return false; } }
  function markTracked(code) { var l = []; try { l = JSON.parse(store(DONE) || '[]'); } catch (e) { l = []; } l.push(code); store(DONE, JSON.stringify(l.slice(-50))); }
  function checkConfirmed() {
    if (!loaded) return;
    var heads = document.querySelectorAll('h1,h2,h3,p,[role="status"]');
    for (var i = 0; i < heads.length; i++) {
      var el = heads[i];
      var t = (el.textContent || '').trim();
      if (!/^Booking confirmed$/i.test(t) && !/your booking is confirmed/i.test(t)) continue;
      var box = el.closest('section,article,[class*="rounded"]') || el.parentElement || document.body;
      var m = (box.textContent || '').match(/\b(FMT[A-Z]{2}\d{8,})\b/) || (box.textContent || '').match(/Booking ID\s*:?\s*([A-Z0-9-]{6,30})/);
      var code = m ? m[1] : null;
      if (!code) { // the newest confirmed booking the page loaded in the last half hour
        var best = null;
        Object.keys(bookings).forEach(function (k) { var b = bookings[k]; if (/confirmed|ticketed|paid/i.test(b.status) && Date.now() - b.at < 18e5 && (!best || b.at > bookings[best].at)) best = k; });
        code = best;
      }
      if (!code || tracked(code)) return;
      markTracked(code);
      var b = bookings[code] || { value: 0, currency: 'INR', type: '' };
      var p = { transaction_id: code, value: b.value, currency: b.currency, items: [{ item_id: code, item_category: b.type || 'booking', price: b.value, quantity: 1 }] };
      send('purchase', 'Purchase', p, { value: b.value, currency: b.currency, content_category: b.type || 'booking', content_ids: [code], content_type: 'product' }, 'google_ads_purchase_label');
      return;
    }
  }

  // ---- cookie banner and footer link
  function css() {
    if (document.getElementById('fmt-ck-css')) return;
    var s = document.createElement('style'); s.id = 'fmt-ck-css';
    s.textContent = '.fmt-ck{position:fixed;left:50%;transform:translateX(-50%);bottom:16px;z-index:60;width:min(560px,calc(100vw - 24px));background:#fff;color:#0f172a;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 10px 30px rgba(15,23,42,.18);padding:14px 16px;font:14px/1.45 inherit}' +
      '.fmt-ck p{margin:0 0 10px}.fmt-ck a{color:#ff234f;text-decoration:underline}.fmt-ck-row{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap}' +
      '.fmt-ck button{border-radius:999px;padding:8px 16px;font-weight:600;cursor:pointer;border:1px solid #ff234f}.fmt-ck .ok{background:#ff234f;color:#fff}.fmt-ck .no{background:#fff;color:#ff234f}' +
      '@media (max-width:767px){.fmt-ck{bottom:calc(76px + env(safe-area-inset-bottom,0px))}}' +
      '.fmt-ck-link{background:none;border:0;padding:0;color:inherit;text-decoration:underline;cursor:pointer;font:inherit}';
    document.head.appendChild(s);
  }
  function banner() {
    if (document.querySelector('.fmt-ck')) return;
    css();
    var box = document.createElement('div');
    box.className = 'fmt-ck'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-label', 'Cookie choices'); box.setAttribute('data-testid', 'cookie-banner');
    var p = document.createElement('p');
    p.appendChild(document.createTextNode(brand + ' would like to use analytics and advertising cookies (Google, Meta) to see how the site is used and to show you relevant offers. Essential cookies always stay on. '));
    var a = document.createElement('a'); a.href = '/cookie-policy'; a.textContent = 'Cookie Policy'; p.appendChild(a);
    var row = document.createElement('div'); row.className = 'fmt-ck-row';
    var no = document.createElement('button'); no.type = 'button'; no.className = 'no'; no.textContent = 'Only essential'; no.setAttribute('data-testid', 'cookie-essential');
    var ok = document.createElement('button'); ok.type = 'button'; ok.className = 'ok'; ok.textContent = 'Accept'; ok.setAttribute('data-testid', 'cookie-accept');
    no.onclick = function () { store(KEY, 'essential'); box.remove(); if (loaded) window.location.reload(); };
    ok.onclick = function () { store(KEY, 'all'); box.remove(); load(); };
    row.appendChild(no); row.appendChild(ok); box.appendChild(p); box.appendChild(row);
    document.body.appendChild(box);
  }
  function footerLink() {
    if (!hasIds() || !tags.ask_consent) return;
    var f = document.querySelector('footer');
    if (!f || f.querySelector('.fmt-ck-link')) return;
    var b = document.createElement('button'); b.type = 'button'; b.className = 'fmt-ck-link'; b.textContent = 'Cookie settings'; b.setAttribute('data-testid', 'cookie-settings');
    b.onclick = banner;
    var spot = f.querySelector('a[href="/cookie-policy"]');
    css();
    if (spot && spot.parentNode) { spot.parentNode.insertBefore(document.createTextNode(' · '), spot.nextSibling); spot.parentNode.insertBefore(b, spot.nextSibling.nextSibling); } else { var w = document.createElement('div'); w.style.cssText = 'text-align:center;font-size:12px;padding:6px'; w.appendChild(b); f.appendChild(w); }
  }

  // ---- start
  function start(t, name) {
    tags = t || {};
    if (name) brand = name;
    if (!hasIds()) return;
    if (tags.ask_consent === false || consent() === 'all') load();
    else if (!consent() && !isStaff()) banner();
  }
  function boot(n) {
    var api = window.FMTApi;
    if (!api) { if (n < 60) setTimeout(function () { boot(n + 1); }, 250); return; }
    watchApi();
    api.get('/whitelabel/current').then(function (r) {
      var d = (r && r.data && r.data.data) || {};
      start(d.tracking, d.name);
    }).catch(function () { /* no tags without the API */ });
  }
  ['pushState', 'replaceState'].forEach(function (k) {
    var orig = history[k];
    history[k] = function () { var r = orig.apply(this, arguments); setTimeout(route, 0); return r; };
  });
  window.addEventListener('popstate', route);
  // Page changes are checked at most every 300 ms.
  var pending = null;
  new MutationObserver(function () {
    if (pending) return;
    pending = setTimeout(function () { pending = null; checkConfirmed(); footerLink(); }, 300);
  }).observe(document.documentElement, { childList: true, subtree: true });

  window.FMTTracking = { settings: banner, consent: consent, _start: start, _send: send };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { boot(0); }); else boot(0);
})();
