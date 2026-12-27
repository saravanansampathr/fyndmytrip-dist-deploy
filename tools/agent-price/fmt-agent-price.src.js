/*
 * FyndMyTrip: B2B partner's price to their customer, at checkout (Dec 27 2026).
 *
 * For partner logins only (partner admin, agent, sub-agent, API user). After a
 * booking is held, and while the page shows its pay button, a card fixed at the
 * bottom left of the screen (it folds to one line with Hide) shows:
 *   FyndMyTrip price (what the partner pays) + the partner's markup (from their
 *   rules, editable for this booking) - a discount to their customer (taken
 *   from the markup only) = what the customer pays.
 * Saving calls PUT /bookings/{id}/customer-markup {amount, discount}. It never
 * changes what the partner pays FyndMyTrip. The traveller's ticket and invoice
 * fold the markup into the fare and show only the discount.
 *
 * Works on every service's checkout (flights, hotels, buses, cabs, insurance,
 * cruises, activities, holidays, visas) on desktop, phone and in the apps,
 * which load the same pages. Needs window.FMTApi and window.FMTStore
 * (tools/data-transfer).
 */
(function () {
  'use strict';
  if (window.FMTAgentPrice) return;
  var PARTNER = ['partner_admin', 'agent', 'sub_agent', 'api_user'];
  var HOLD = /\/(flights|bus|hotels|cabs|insurance|cruises|activities)\/bookings\/?(\?|$)|\/(holiday|visa)-bookings\/?(\?|$)/;
  var PAY = /^\s*(pay\b|proceed to payment|confirm\s*(and|&)\s*pay|confirm booking)/i;  // "Pay ₹…", "Pay with wallet & confirm", "Pay now"…
  var KEY = 'fmt_agent_hold';
  var state = { id: null, price: null, busy: false, msg: null, markup: '', discount: '', min: false };

  function user() { try { return window.FMTStore.getState().auth.user || null; } catch (e) { return null; } }
  function isPartner() { var u = user(); return !!(u && PARTNER.indexOf(u.role) >= 0); }
  function money(v) { var n = Number(v || 0); return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function held() {
    try {
      var h = JSON.parse(sessionStorage.getItem(KEY) || 'null');
      return h && Date.now() - h.at < 45 * 60 * 1000 ? h : null;
    } catch (e) { return null; }
  }

  function hook() {
    var api = window.FMTApi;
    if (!api || !api.interceptors) return false;
    if (api.__fmtAgentPrice) return true;
    api.__fmtAgentPrice = true;
    api.interceptors.response.use(function (r) {
      try {
        var c = r.config || {};
        if (String(c.method).toLowerCase() === 'post' && HOLD.test(String(c.url || ''))) {
          var d = r.data && (r.data.data || r.data);
          var id = d && (d.id || (d.booking && d.booking.id));
          if (id) sessionStorage.setItem(KEY, JSON.stringify({ id: id, at: Date.now() }));
        }
      } catch (e) { /* never break the booking */ }
      return r;
    });
    return true;
  }

  function payButton() {
    var bs = document.querySelectorAll('button');
    for (var i = 0; i < bs.length; i++) {
      var b = bs[i];
      if (b.offsetParent !== null && PAY.test(b.textContent || '') && !b.closest('#fmt-agent-price')) return b;
    }
    return null;
  }

  function css() {
    if (document.getElementById('fmt-agent-price-css')) return;
    var s = document.createElement('style');
    s.id = 'fmt-agent-price-css';
    s.textContent = '#fmt-agent-price{position:fixed;left:16px;bottom:16px;z-index:2147483000;width:360px;max-width:calc(100vw - 32px);max-height:70vh;overflow:auto;border:1px solid #cbd5e1;border-radius:12px;padding:12px 14px;background:#f8fafc;font-size:14px;color:#0f172a;box-shadow:0 10px 30px rgba(15,23,42,.18)}'
      + '@media (max-width:640px){#fmt-agent-price{left:8px;right:8px;bottom:88px;width:auto;max-width:none;max-height:60vh}}'
      + '#fmt-agent-price.fap-min{padding:8px 12px;cursor:pointer}#fmt-agent-price.fap-min>*:not(.fap-head){display:none}'
      + '#fmt-agent-price .fap-head{display:flex;justify-content:space-between;align-items:center;gap:8px}'
      + '#fmt-agent-price h4{margin:0;font-size:15px;font-weight:600}'
      + '#fmt-agent-price .fap-tog{background:none!important;color:#0f766e!important;padding:2px 6px!important;font-weight:600}'
      + '#fmt-agent-price .fap-note{margin:6px 0 8px;color:#475569;font-size:12.5px}'
      + '#fmt-agent-price .fap-row{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:5px 0;border-bottom:1px dashed #e2e8f0}'
      + '#fmt-agent-price .fap-total{font-weight:600}'
      + '#fmt-agent-price input{width:120px;max-width:40vw;padding:6px 8px;border:1px solid #cbd5e1;border-radius:8px;text-align:right;font-size:14px;background:#fff}'
      + '#fmt-agent-price .fap-act{display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-top:10px}'
      + '#fmt-agent-price button{padding:7px 14px;border-radius:8px;border:0;background:#0f766e;color:#fff;font-weight:600;cursor:pointer}'
      + '#fmt-agent-price button[disabled]{opacity:.6;cursor:default}'
      + '#fmt-agent-price .fap-ok{color:#047857;font-size:13px}#fmt-agent-price .fap-err{color:#b91c1c;font-size:13px}';
    document.head.appendChild(s);
  }

  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    for (var k in attrs || {}) { if (k === 'text') n.textContent = attrs[k]; else n.setAttribute(k, attrs[k]); }
    (kids || []).forEach(function (c) { if (c) n.appendChild(c); });
    return n;
  }
  function row(label, value, cls) {
    return el('div', { class: 'fap-row' + (cls ? ' ' + cls : '') }, [el('span', { text: label }), value]);
  }

  function preview() {
    var p = state.price; if (!p) return null;
    var m = state.markup === '' ? Number(p.own_markup) : Number(state.markup);
    var d = state.discount === '' ? 0 : Number(state.discount);
    return { markup: m, discount: d, customer: Number(p.platform_price) + m - d, earning: m - d, bad: !(m >= 0) || !(d >= 0) || d > m + 0.004 };
  }

  function render(card) {
    var p = state.price, v = preview();
    card.innerHTML = '';
    var tog = el('button', { type: 'button', class: 'fap-tog', 'data-testid': 'agent-price-toggle', 'aria-expanded': String(!state.min), text: state.min ? (p ? money(preview().customer) + ' ▸' : 'Show') : 'Hide' });
    tog.onclick = function (e) { e.stopPropagation(); state.min = !state.min; card.classList.toggle('fap-min', state.min); render(card); };
    card.appendChild(el('div', { class: 'fap-head' }, [el('h4', { text: 'Your price to your customer' }), tog]));
    card.classList.toggle('fap-min', !!state.min);
    card.appendChild(el('p', { class: 'fap-note', text: 'Change your markup for this booking, or give your customer a discount from your markup. You still pay FyndMyTrip the same. Your customer\'s ticket shows the discount, never your markup.' }));
    if (!p) { card.appendChild(el('p', { class: 'fap-note', text: state.msg ? state.msg.text : 'Loading your price…' })); return; }
    var mi = el('input', { type: 'number', min: '0', step: '1', inputmode: 'decimal', 'aria-label': 'Your markup for this booking', 'data-testid': 'agent-markup' });
    mi.value = state.markup === '' ? Number(p.own_markup) : state.markup;
    mi.oninput = function () { state.markup = mi.value; state.msg = null; refresh(card, mi, di); };
    var di = el('input', { type: 'number', min: '0', step: '1', inputmode: 'decimal', 'aria-label': 'Discount to your customer', 'data-testid': 'agent-discount' });
    di.value = state.discount;
    di.placeholder = '0';
    di.oninput = function () { state.discount = di.value; state.msg = null; refresh(card, mi, di); };
    var src = p.own_markup_source === 'booking' ? 'set for this booking' : p.own_markup_source === 'rule' ? (p.own_markup_rule ? 'from your rule ' + p.own_markup_rule : 'from your markup rules') : 'no markup rule yet';
    card.appendChild(row('FyndMyTrip price (you pay)', el('span', { text: money(p.platform_price) })));
    card.appendChild(row('Your markup (' + src + ')', mi));
    card.appendChild(row('Discount to your customer', di));
    card.appendChild(row('Customer pays', el('span', { text: money(v.customer), 'data-testid': 'agent-customer-price' }), 'fap-total'));
    card.appendChild(row('Your earning (markup − discount)', el('span', { text: money(v.earning), 'data-testid': 'agent-earning' })));
    var save = el('button', { type: 'button', 'data-testid': 'agent-price-save', text: state.busy ? 'Saving…' : 'Save for this booking' });
    if (state.busy || v.bad) save.setAttribute('disabled', '');
    save.onclick = function () { persist(card); };
    var note = state.msg ? el('span', { class: state.msg.ok ? 'fap-ok' : 'fap-err', text: state.msg.text, 'data-testid': 'agent-price-msg' })
      : v.bad ? el('span', { class: 'fap-err', text: 'The discount can be at most your markup (' + money(v.markup) + ').' }) : null;
    card.appendChild(el('div', { class: 'fap-act' }, [save, note]));
  }

  function refresh(card, mi, di) {
    // Update the totals without rebuilding the inputs (keeps the cursor).
    var v = preview(), c = card.querySelector('[data-testid="agent-customer-price"]'), e = card.querySelector('[data-testid="agent-earning"]');
    if (c) c.textContent = money(v.customer);
    if (e) e.textContent = money(v.earning);
    var b = card.querySelector('[data-testid="agent-price-save"]');
    if (b) { if (v.bad || state.busy) b.setAttribute('disabled', ''); else b.removeAttribute('disabled'); }
    var act = card.querySelector('.fap-act'), old = act && act.querySelector('span');
    if (old) old.remove();
    if (act && v.bad) act.appendChild(el('span', { class: 'fap-err', text: 'The discount can be at most your markup (' + money(v.markup) + ').' }));
  }

  function persist(card) {
    var p = state.price, body = {};
    if (state.markup !== '' && Number(state.markup) !== Number(p.own_markup)) body.amount = Number(state.markup);
    body.discount = state.discount === '' ? 0 : Number(state.discount);
    state.busy = true; render(card);
    window.FMTApi.put('/bookings/' + state.id + '/customer-markup', body).then(function (r) {
      state.price = r.data.data; state.markup = ''; state.min = state.min || false; state.discount = Number(state.price.customer_discount) > 0 ? String(Number(state.price.customer_discount)) : '';
      state.msg = { ok: true, text: 'Saved. Your customer pays ' + money(state.price.customer_price) + '.' };
    }).catch(function (e) {
      var d = e && e.response && e.response.data;
      state.msg = { ok: false, text: (d && (d.message || (d.errors && Object.values(d.errors)[0][0]))) || 'Could not save. Please try again.' };
    }).then(function () { state.busy = false; render(card); });
  }

  function load(card, id) {
    state = { id: id, price: null, busy: false, msg: null, markup: '', discount: '', min: false };
    render(card);
    window.FMTApi.get('/bookings/' + id + '/customer-price').then(function (r) {
      if (state.id !== id) return;
      state.price = r.data.data;
      state.discount = Number(state.price.customer_discount) > 0 ? String(Number(state.price.customer_discount)) : '';
      render(card);
    }).catch(function () { if (state.id === id) { state.msg = { ok: false, text: 'Your customer price could not be loaded for this booking.' }; render(card); } });
  }

  // The card is fixed on screen and lives directly in <body>: it never goes
  // inside the page's own layout, which the app redraws on its own.
  function tick() {
    hook();
    var card = document.getElementById('fmt-agent-price');
    var h = isPartner() ? held() : null;
    var btn = h ? payButton() : null;
    if (!btn) { if (card) card.remove(); return; }
    if (!card) {
      css();
      card = el('div', { id: 'fmt-agent-price', 'data-testid': 'agent-price', role: 'region', 'aria-label': 'Your price to your customer' });
      card.addEventListener('click', function () { if (state.min) { state.min = false; render(card); } });
      document.body.appendChild(card);
      if (state.id === h.id && state.price) render(card); else load(card, h.id);
    }
    if (state.id !== h.id) load(card, h.id);
  }

  var timer = null;
  function schedule() { if (!timer) timer = setTimeout(function () { timer = null; tick(); }, 300); }
  function start() {
    hook();
    new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
    schedule();
  }
  window.FMTAgentPrice = { _tick: tick, _state: function () { return state; } };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
