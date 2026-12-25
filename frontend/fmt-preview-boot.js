/* FyndMyTrip template preview (tools/template-gallery).
 * Loaded before the app on every page. It does nothing unless the address has
 * ?fmtpv=..., which only the Template gallery's preview frame uses. In that frame:
 *  - the page shows as a visitor sees it (the signed-in user's session is not read,
 *    and nothing here can sign the real tab out);
 *  - /whitelabel/current answers with the template, brand and colours being previewed,
 *    so the real site code draws exactly what Save would put live;
 *  - the gallery can change colours, font, buttons and the search button text live
 *    (postMessage "fmt-pv-update", same origin only). */
(function () {
  var raw;
  try { raw = new URLSearchParams(location.search).get('fmtpv'); } catch (e) { return; }
  if (!raw) return;
  var pv;
  try {
    var b64 = raw.replace(/-/g, '+').replace(/_/g, '/');
    pv = JSON.parse(decodeURIComponent(escape(atob(b64))));
  } catch (e) { return; }
  if (!pv || typeof pv !== 'object' || !(+pv.t > 0)) return;
  // Only inside the Template gallery's own preview frame (same site). A link
  // with ?fmtpv= opened on its own must not re-brand the real site for a
  // visitor (that would be phishing hosted on our own address).
  try { if (window.top === window || window.top.location.origin !== location.origin) return; } catch (e) { return; }
  // Only safe values: a plain name, an https or data:image logo, #rrggbb colours.
  var hex = /^#[0-9a-fA-F]{6}$/;
  pv.n = typeof pv.n === 'string' && pv.n.length <= 80 && !/[<>"`]/.test(pv.n) ? pv.n : '';
  pv.l = typeof pv.l === 'string' && (/^https:\/\//.test(pv.l) || /^data:image\/(png|jpeg|webp|gif);/.test(pv.l)) ? pv.l : '';
  if (pv.th && typeof pv.th === 'object') {
    var th = {};
    Object.keys(pv.th).forEach(function (k) {
      var v = pv.th[k];
      if (typeof v === 'string' && (hex.test(v) || /^[\w .,'-]{0,40}$/.test(v))) th[k] = v;
    });
    pv.th = th;
  } else { pv.th = null; }
  window.FMT_PV = pv;
  document.documentElement.classList.add('fmt-pv');

  // A visitor's view: hide the sign-in kept in this browser from the app in this frame only.
  // The brand name kept for this site and the last template seen are the real tab's: read the
  // previewed ones here and never write over them.
  var HIDDEN = { fyndmytrip_token: 1, fyndmytrip_user: 1 }, KEEP = { 'fmt.ap.last': 1 };
  var brandKey = function (k) { return String(k).indexOf('fmt.brand.') === 0; };
  try {
    var S = Storage.prototype, get = S.getItem, set = S.setItem, del = S.removeItem;
    S.getItem = function (k) {
      if (this === window.localStorage) {
        if (HIDDEN[k]) return null;
        if (brandKey(k)) return pv.n ? String(pv.n) : null;
      }
      return get.apply(this, arguments);
    };
    S.setItem = function (k) { if (this === window.localStorage && (HIDDEN[k] || KEEP[k] || brandKey(k))) return; return set.apply(this, arguments); };
    S.removeItem = function (k) { if (this === window.localStorage && (HIDDEN[k] || KEEP[k] || brandKey(k))) return; return del.apply(this, arguments); };
  } catch (e) {}

  function patchCurrent(text) {
    try {
      var j = JSON.parse(text), d = j && j.data;
      if (!d) return text;
      var p = window.FMT_PV;
      d.template_id = +p.t;
      d.template_family = 'approved';
      if (p.n) d.name = String(p.n);
      d.logo_url = p.l ? String(p.l) : null;
      d.theme = p.th && typeof p.th === 'object' ? p.th : null;
      return JSON.stringify(j);
    } catch (e) { return text; }
  }
  // The app asks for /whitelabel/current with XMLHttpRequest (axios).
  try {
    var X = XMLHttpRequest.prototype, open = X.open;
    var rt = Object.getOwnPropertyDescriptor(X, 'responseText'), rs = Object.getOwnPropertyDescriptor(X, 'response');
    X.open = function (m, url) {
      if (/\/whitelabel\/current(\?|$)/.test(String(url))) {
        var xhr = this, cache = null;
        var body = function () { if (cache === null) cache = patchCurrent(rt.get.call(xhr)); return cache; };
        Object.defineProperty(xhr, 'responseText', { configurable: true, get: function () { return xhr.readyState === 4 ? body() : rt.get.call(xhr); } });
        Object.defineProperty(xhr, 'response', { configurable: true, get: function () {
          if (xhr.readyState !== 4) return rs.get.call(xhr);
          var t = xhr.responseType;
          if (!t || t === 'text') return body();
          if (t === 'json') { try { return JSON.parse(body()); } catch (e) { return rs.get.call(xhr); } }
          return rs.get.call(xhr);
        } });
      }
      return open.apply(this, arguments);
    };
  } catch (e) {}

  window.addEventListener('message', function (m) {
    if (m.origin !== location.origin || !m.data || m.data.type !== 'fmt-pv-update') return;
    var th = m.data.theme;
    window.FMT_PV.th = th && typeof th === 'object' ? th : null;
    window.FMT_PV.fp = m.data.fp ? String(m.data.fp) : '';
    window.FMT_PV.fs = m.data.fs ? String(m.data.fs) : '';
    window.dispatchEvent(new Event('fmt-pv'));
  });
})();
