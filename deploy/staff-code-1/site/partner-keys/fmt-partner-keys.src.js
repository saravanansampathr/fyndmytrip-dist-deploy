/*
 * FyndMyTrip: partner API keys, test or live and server addresses (Dec 28 2026).
 *
 * On Accounts > (API partner) > Keys (/tenants/{id}/api-credentials) this adds a
 * box under the keys list. For each key it shows and lets staff change:
 *   - Test or live: a test key works only on the demo API, a live key only on
 *     the live API.
 *   - Partner server addresses: one IP address or range (CIDR) per line. When
 *     the list is empty the key works from any address.
 * Saving calls PUT /tenants/{id}/api-credentials/{key} {environment, allowed_ips}.
 * The server checks who may change keys. If the server is older and its keys
 * carry no "environment", the box stays hidden.
 * Needs window.FMTApi (tools/data-transfer). Same page on desktop and phone.
 */
(function () {
  'use strict';
  if (window.FMTPartnerKeys) return;
  var PATH = /^\/tenants\/(\d+)\/api-credentials\/?$/;
  var BOX = 'fmt-pk-box';
  var state = { tenant: null, keys: null, msg: {}, busy: {}, err: null };

  function h(tag, attrs, kids) {
    var el = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') el.textContent = attrs[k];
      else if (k === 'on') Object.keys(attrs.on).forEach(function (ev) { el.addEventListener(ev, attrs.on[ev]); });
      else if (attrs[k] != null) el.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { if (c) el.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return el;
  }
  function errorText(e) {
    var d = e && e.response && e.response.data;
    if (d && d.errors) { var k = Object.keys(d.errors)[0]; return [].concat(d.errors[k])[0]; }
    return (d && d.message) || 'Could not save. Please try again.';
  }

  function load(tenant) {
    state.tenant = tenant; state.keys = null; state.err = null;
    window.FMTApi.get('/tenants/' + tenant + '/api-credentials').then(function (r) {
      if (state.tenant !== tenant) return;
      var list = (r.data && (r.data.data || r.data)) || [];
      state.keys = Array.isArray(list) ? list : [];
      render();
    }).catch(function () { if (state.tenant === tenant) { state.keys = []; render(); } });
  }

  function save(key, envSel, ipBox) {
    var ips = ipBox.value.split(/[\s,]+/).map(function (s) { return s.trim(); }).filter(Boolean);
    state.busy[key.id] = true; state.msg[key.id] = null; render();
    window.FMTApi.put('/tenants/' + state.tenant + '/api-credentials/' + key.id, { environment: envSel.value, allowed_ips: ips }, { __fmtPk: true })
      .then(function (r) {
        var d = r.data && (r.data.data || r.data);
        state.keys = state.keys.map(function (k) { return k.id === key.id ? Object.assign({}, k, d) : k; });
        state.msg[key.id] = { ok: true, text: 'Saved.' };
      })
      .catch(function (e) { state.msg[key.id] = { ok: false, text: errorText(e) }; })
      .then(function () { state.busy[key.id] = false; render(); });
  }

  function row(key) {
    var env = h('select', { 'aria-label': 'Test or live', 'data-testid': 'pk-env-' + key.id }, [
      h('option', { value: 'test', text: 'Test (demo API only)' }),
      h('option', { value: 'live', text: 'Live (live API only)' })
    ]);
    env.value = key.environment === 'test' ? 'test' : 'live';
    var ips = h('textarea', { rows: '3', placeholder: 'Any address. Add one IP or range per line, e.g. 203.0.113.10 or 203.0.113.0/24', 'aria-label': 'Partner server addresses', 'data-testid': 'pk-ips-' + key.id });
    ips.value = (key.allowed_ips || []).join('\n');
    var m = state.msg[key.id];
    return h('div', { class: 'fmt-pk-row' }, [
      h('div', { class: 'fmt-pk-name' }, [h('strong', { text: key.label || 'Key ' + key.id }), h('span', { text: ' ' + (key.client_id || '') + (key.is_active === false ? ' (turned off)' : '') })]),
      h('label', {}, ['Test or live', env]),
      h('label', {}, ['Partner server addresses', ips]),
      h('div', { class: 'fmt-pk-acts' }, [
        h('button', { type: 'button', class: 'fmt-pk-save', disabled: state.busy[key.id] ? 'disabled' : null, text: state.busy[key.id] ? 'Saving…' : 'Save', on: { click: function () { save(key, env, ips); } } }),
        m ? h('span', { class: m.ok ? 'fmt-pk-ok' : 'fmt-pk-bad', role: 'status', text: m.text }) : null
      ])
    ]);
  }

  function render() {
    var old = document.getElementById(BOX);
    var keys = state.keys || [];
    var supported = keys.some(function (k) { return Object.prototype.hasOwnProperty.call(k, 'environment'); });
    if (!PATH.test(location.pathname) || !keys.length || !supported) { if (old) old.remove(); return; }
    var host = document.querySelector('main') || document.getElementById('root');
    if (!host) return;
    var box = h('section', { id: BOX, 'aria-label': 'Test or live, and partner server addresses' }, [
      h('h2', { text: 'Test or live, and partner server addresses' }),
      h('p', { text: 'A test key works only on the demo API and a live key only on the live API. Add the partner\'s server addresses to accept calls only from them; leave the box empty to accept any address.' })
    ].concat(keys.map(row)));
    if (old) old.replaceWith(box); else host.appendChild(box);
  }

  function hook() {
    var api = window.FMTApi;
    if (!api || !api.interceptors || api.__fmtPartnerKeys) return !!(api && api.__fmtPartnerKeys);
    api.__fmtPartnerKeys = true;
    api.interceptors.response.use(function (r) {
      try {
        var c = r.config || {}, m = String(c.method).toLowerCase(), u = String(c.url || '');
        // the page's own add / turn off / new secret / delete: show the new list
        if (m !== 'get' && /\/api-credentials/.test(u) && !c.__fmtPk && state.tenant) setTimeout(function () { load(state.tenant); }, 300);
      } catch (e) { /* never break the page */ }
      return r;
    });
    return true;
  }

  var last = null;
  function tick() {
    if (!window.FMTApi) return;
    hook();
    var m = location.pathname.match(PATH);
    var t = m ? m[1] : null;
    if (t !== last) { last = t; state.msg = {}; if (t) load(t); else { state.tenant = null; render(); } }
    else if (t && state.keys && !document.getElementById(BOX)) render();  // page redrew over the box
  }
  setInterval(tick, 700);
  window.FMTPartnerKeys = { reload: function () { if (state.tenant) load(state.tenant); } };

  var css = document.createElement('style');
  css.textContent = '#' + BOX + '{margin:24px 0;padding:16px;border:1px solid #e2e8f0;border-radius:12px;background:#fff}' +
    '#' + BOX + ' h2{font-size:16px;font-weight:600;margin:0 0 4px}#' + BOX + ' p{font-size:13px;color:#64748b;margin:0 0 12px}' +
    '.fmt-pk-row{display:grid;grid-template-columns:1fr 1fr 2fr auto;gap:12px;align-items:start;padding:12px 0;border-top:1px solid #f1f5f9}' +
    '.fmt-pk-row label{display:flex;flex-direction:column;gap:4px;font-size:12px;color:#475569}' +
    '.fmt-pk-row select,.fmt-pk-row textarea{border:1px solid #cbd5e1;border-radius:8px;padding:6px 8px;font-size:13px;width:100%}' +
    '.fmt-pk-name span{display:block;font-size:12px;color:#64748b;word-break:break-all}' +
    '.fmt-pk-acts{display:flex;flex-direction:column;gap:6px;padding-top:18px}' +
    '.fmt-pk-save{background:var(--brand,#e11d74);color:#fff;border:0;border-radius:8px;padding:8px 14px;font-weight:600;cursor:pointer}' +
    '.fmt-pk-save[disabled]{opacity:.6}.fmt-pk-ok{color:#15803d;font-size:12px}.fmt-pk-bad{color:#b91c1c;font-size:12px}' +
    '@media (max-width:760px){.fmt-pk-row{grid-template-columns:1fr}.fmt-pk-acts{padding-top:0;flex-direction:row;align-items:center}}';
  document.head.appendChild(css);
})();
