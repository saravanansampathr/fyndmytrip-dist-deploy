/*
 * FyndMyTrip portal: WhatsApp (page /whatsapp, admin and staff logins).
 * Built into frontend/fmt-whatsapp.js by tools/whatsapp-inbox/patch_whatsapp_inbox.py.
 *
 * One login: the WhatsApp inbox (chats, teams, number, templates, broadcasts)
 * opens inside the CRM. The page shows the API's /api/whatsapp/embed in a
 * frame and hands it the CRM's own sign-in token by postMessage, so staff
 * never sign in twice. The API only lets CRM sites frame that page
 * (Content-Security-Policy frame-ancestors) and the inbox only takes a token
 * from its parent window, from a CRM site on its list.
 *
 * From a chat, "Open booking and payments" asks this page to open the
 * Bookings desk on that booking. Only CRM paths on the list below are opened.
 *
 * Deep link: /whatsapp?search=9840594820 opens the inbox with that search.
 *
 *   FMTWhatsApp.mount(el)
 */
(function () {
  'use strict';
  if (window.FMTWhatsApp) return;

  // CRM pages the inbox may open (path and simple query only).
  var OPENABLE = /^\/(bookings-desk|offline-payments|customer-journeys|support-tickets)(\?[A-Za-z0-9=&%._+-]{0,300})?$/;

  function apiBase() {
    var b = window.FMTApi && window.FMTApi.defaults && window.FMTApi.defaults.baseURL;
    return typeof b === 'string' && /^https:\/\//.test(b) ? b.replace(/\/+$/, '') : null;
  }
  function token() {
    try { return (window.FMTStore && window.FMTStore.getState().auth.token) || null; } catch (e) { return null; }
  }
  function searchParam() {
    try { var q = new URLSearchParams(location.search).get('search'); return q && /^[\w +@.-]{1,60}$/.test(q) ? q : null; } catch (e) { return null; }
  }
  function go(path) {
    history.pushState(history.state, '', path);
    window.dispatchEvent(new PopStateEvent('popstate', { state: history.state }));
  }

  function mount(el) {
    var base = apiBase();
    if (!base) { el.innerHTML = '<p class="p-6 text-rose-600">WhatsApp could not open. Refresh the browser.</p>'; return; }
    var origin = new URL(base).origin;
    var frame = document.createElement('iframe');
    frame.title = 'WhatsApp inbox';
    frame.src = base + '/whatsapp/embed';
    frame.setAttribute('referrerpolicy', 'no-referrer');
    frame.style.cssText = 'display:block;width:100%;height:calc(100vh - 140px);min-height:520px;border:1px solid #e2e8f0;border-radius:16px;background:#fff';
    el.textContent = '';
    el.appendChild(frame);

    var sent = null;
    function send(force) {
      var t = token();
      if (!t || !frame.contentWindow || (!force && t === sent)) return;
      sent = t;
      var msg = { type: 'fmt-wa-token', token: t };
      var q = searchParam();
      if (q) msg.search = q;
      frame.contentWindow.postMessage(msg, origin); // only the API's own page can read it
    }
    function onMessage(ev) {
      if (!el.isConnected) { cleanup(); return; }
      if (ev.source !== frame.contentWindow || ev.origin !== origin) return;
      var d = ev.data || {};
      if (d.type === 'fmt-wa-ready') send(true);
      else if (d.type === 'fmt-wa-open' && typeof d.path === 'string' && OPENABLE.test(d.path)) go(d.path);
    }
    var unsub = window.FMTStore && window.FMTStore.subscribe ? window.FMTStore.subscribe(function () {
      if (!el.isConnected) { cleanup(); return; }
      if (token() && token() !== sent) send(false); // signed in again
    }) : null;
    function cleanup() {
      window.removeEventListener('message', onMessage);
      if (unsub) { unsub(); unsub = null; }
    }
    window.addEventListener('message', onMessage);
  }

  window.FMTWhatsApp = { mount: mount };
})();
