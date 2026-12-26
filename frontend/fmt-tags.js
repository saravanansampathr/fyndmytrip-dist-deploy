/*
 * Google Analytics 4, Google Tag Manager, Google Ads and the Meta (Facebook)
 * Pixel on the main portal (fyndmytrip.com and white-label portals), using
 * the IDs saved in Admin settings → Analytics & ads. Only IDs come from the
 * API (GET /whitelabel/current → tracking), each checked against its format
 * before it goes into a tag. The partner storefronts do the same in
 * storefront/js/extras.js.
 *
 * Page views are sent on every route change of the single-page app; opening
 * a checkout page sends begin_checkout (GA4) / InitiateCheckout (Pixel).
 */
(function () {
  'use strict';
  if (window.__fmtTags) return;
  window.__fmtTags = true;

  var tags = {};
  function addScript(src, text) {
    var s = document.createElement('script');
    if (src) { s.async = true; s.src = src; } else { s.text = text; }
    document.head.appendChild(s);
  }

  function load(t) {
    tags = t || {};
    var gid = /^G-[A-Z0-9]{4,15}$/.test(tags.ga4_id || '') ? tags.ga4_id : (/^AW-\d{6,12}$/.test(tags.google_ads_id || '') ? tags.google_ads_id : null);
    if (gid) {
      addScript('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(gid));
      window.dataLayer = window.dataLayer || [];
      window.gtag = function () { window.dataLayer.push(arguments); };
      window.gtag('js', new Date());
      // Page views are sent by hand on each route change below.
      if (/^G-/.test(tags.ga4_id || '')) window.gtag('config', tags.ga4_id, { send_page_view: false });
      if (/^AW-\d{6,12}$/.test(tags.google_ads_id || '')) window.gtag('config', tags.google_ads_id);
    }
    if (/^GTM-[A-Z0-9]{4,10}$/.test(tags.gtm_id || '')) {
      window.dataLayer = window.dataLayer || [];
      window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
      addScript('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(tags.gtm_id));
    }
    if (/^\d{10,20}$/.test(tags.meta_pixel_id || '')) {
      addScript(null, "!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','" + tags.meta_pixel_id + "');");
    }
    track();
  }

  var last = '';
  function track() {
    var path = location.pathname;
    if (path === last) return;
    last = path;
    if (window.gtag && /^G-/.test(tags.ga4_id || '')) window.gtag('event', 'page_view', { page_path: path, page_location: location.href, page_title: document.title });
    if (window.fbq) window.fbq('track', 'PageView');
    if (window.dataLayer && tags.gtm_id) window.dataLayer.push({ event: 'page_view', page_path: path });
    var m = path.match(/^\/(flights|hotels|buses|cabs|cruises|activities|insurance)\/checkout/);
    if (m) {
      if (window.gtag && /^G-/.test(tags.ga4_id || '')) window.gtag('event', 'begin_checkout', { item_category: m[1] });
      if (window.fbq) window.fbq('track', 'InitiateCheckout', { content_category: m[1] });
    }
  }

  // The app changes pages with history.pushState: send a page view for each.
  ['pushState', 'replaceState'].forEach(function (k) {
    var orig = history[k];
    history[k] = function () { var r = orig.apply(this, arguments); setTimeout(track, 300); return r; };
  });
  window.addEventListener('popstate', function () { setTimeout(track, 300); });

  // Wait for the portal's API client (it adds the site's host so the right
  // company's IDs come back), then read the IDs once.
  var tries = 0;
  (function wait() {
    var api = window.FMTApi;
    if (!api || !api.get) { if (tries++ < 100) setTimeout(wait, 100); return; }
    api.get('/whitelabel/current').then(function (r) {
      var t = r && r.data && r.data.data && r.data.data.tracking;
      if (t && typeof t === 'object') load(t);
    }).catch(function () {});
  })();
})();
