/*
 * FyndMyTrip: profile pages from any name (Dec 28 2026).
 *
 * Click a traveller's, a login's or an account's name (agent, sub-agent,
 * white-label partner, API partner, corporate) anywhere in the portal and its
 * profile opens: a panel on the right on a computer, the full screen on a
 * phone and in the apps (they load the same pages). Back or Esc closes it.
 *
 *   Account:   details, money, bookings, Edit, services on / off, suspend or
 *              activate, its logins (open, add), sub-accounts, links to its
 *              site, API keys and users page, Delete (only when it has no
 *              bookings, money or sub-accounts, and only with its exact name).
 *   Login:     details, account, wallet, bookings, Edit (name, email, phone,
 *              role, status), Delete (only with no bookings or money;
 *              otherwise Deactivate).
 *   Traveller: details (passport shows its last 4 only), booking, who booked
 *              it, other trips; Edit only before the ticket is issued.
 *
 * The server decides who may see and change what (ProfileController); this
 * file only shows what the server allows. Other layers add sections with
 * window.FMTProfile.addSection(kind, function (data, api, reload) {...}).
 *
 * How names become clickable: the API answers the portal already loads carry
 * the ids (account rows, user rows, booking rows with lead_passenger_id,
 * passengers). This file remembers name -> id from them and marks a cell whose
 * whole text is that name. A name shared by two different people is left
 * alone. Needs window.FMTApi and window.FMTStore (tools/data-transfer).
 */
(function () {
  'use strict';
  if (window.FMTProfile) return;

  var ACCOUNT_TYPES = ['agent', 'sub_agent', 'white_label', 'api_partner', 'corporate', 'partner'];
  var TYPE_LABEL = { agent: 'Agent', sub_agent: 'Sub-agent', white_label: 'White-label partner', api_partner: 'API partner', corporate: 'Corporate', partner: 'Partner' };
  var ROLE_LABEL = { super_admin: 'Super admin', master_admin: 'Master admin', platform_staff: 'Staff', partner_admin: 'Partner admin', agent: 'Agent', sub_agent: 'Sub-agent', api_user: 'API user', staff_user: 'Staff', customer: 'Customer', accountant: 'Accountant', manager: 'Manager' };
  var SERVICE_LABEL = { flight: 'Flights', hotel: 'Hotels', bus: 'Buses', cab: 'Cabs', holiday: 'Holidays', insurance: 'Insurance', visa: 'Visas', cruise: 'Cruises', activity: 'Activities' };
  var USER_STATUSES = ['active', 'invited', 'suspended', 'deactivated'];
  var SCAN_TAGS = { TD: 1, TH: 0, LI: 1, DD: 1, DT: 0, SPAN: 1, DIV: 1, P: 1, STRONG: 1, B: 1, H1: 1, H2: 1, H3: 1, H4: 1 };
  var SKIP_SEL = 'a,button,input,textarea,select,option,label,nav,header,footer,[contenteditable],#fmt-pf,#fmt-assistant,[data-fmt-no-profile]';

  var names = { account: {}, user: {}, traveller: {} };  // name -> id, or 0 when two ids share it
  var rows = {};  // booking code -> [[kind, name, id]]: the same name can be two people, but not in one booking row
  var sections = { account: [], user: [], traveller: [] };
  var panel = null, current = null, pushed = false;

  // ---------- helpers ----------
  function api() { return window.FMTApi; }
  function me() { try { return window.FMTStore.getState().auth.user || null; } catch (e) { return null; } }
  function kindsFor(u) {
    // Website travellers keep "My travellers"; profile pages are for the portal.
    if (!u || u.role === 'customer' || u.is_guest) return [];
    return ['account', 'user', 'traveller'];
  }
  function h(tag, attrs) {
    var el = document.createElement(tag), a = attrs || {};
    Object.keys(a).forEach(function (k) {
      var v = a[k];
      if (v == null || v === false) return;
      if (k === 'text') el.textContent = v;
      else if (k === 'on') Object.keys(v).forEach(function (ev) { el.addEventListener(ev, v[ev]); });
      else if (k === 'className') el.className = v;
      else el.setAttribute(k, v === true ? '' : v);
    });
    for (var i = 2; i < arguments.length; i++) add(el, arguments[i]);
    return el;
  }
  function add(el, c) {
    if (c == null || c === false) return;
    if (Array.isArray(c)) { c.forEach(function (x) { add(el, x); }); return; }
    el.appendChild(typeof c === 'object' ? c : document.createTextNode(String(c)));
  }
  function money(v, cur) {
    var n = Number(v || 0);
    return (cur && cur !== 'INR' ? cur + ' ' : '₹') + n.toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
  }
  function day(s) {
    if (!s) return '—';
    var d = new Date(String(s).length <= 10 ? s + 'T00:00:00' : s);
    return isNaN(d) ? String(s) : d.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
  }
  function label(map, v) { return map[v] || String(v || '—').replace(/_/g, ' '); }
  function errText(e) {
    var d = e && e.response && e.response.data;
    if (d && d.errors) { var k = Object.keys(d.errors)[0]; if (k) return d.errors[k][0]; }
    if (d && d.message) return d.message;
    return 'That did not work. Please try again.';
  }
  function go(path) {
    var mine = pushed && window.history.state && window.history.state.fmtProfile;
    close(true);
    // The panel's own history entry becomes the new page, so Back returns to where the name was clicked.
    window.history[mine ? 'replaceState' : 'pushState']({}, '', path);
    window.dispatchEvent(new PopStateEvent('popstate'));
  }
  function plain(s) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); }

  // ---------- learning names from API answers ----------
  function remember(kind, name, id) {
    name = plain(name);
    id = Number(id);
    if (!name || name.length < 2 || name.length > 120 || !(id > 0)) return;
    var m = names[kind];
    if (m[name] === undefined) m[name] = id;
    else if (m[name] !== id) m[name] = 0;
  }
  function learn(node, depth, budget) {
    if (!node || typeof node !== 'object' || depth > 7 || budget.n-- <= 0) return;
    if (Array.isArray(node)) { for (var i = 0; i < node.length && budget.n > 0; i++) learn(node[i], depth + 1, budget); return; }
    if (node.id != null && typeof node.name === 'string') {
      if (ACCOUNT_TYPES.indexOf(node.type) >= 0 && !node.email) remember('account', node.name, node.id);
      else if (typeof node.email === 'string' && typeof node.role === 'string') remember('user', node.name, node.id);
    }
    if (node.id != null && node.booking_id != null && (node.first_name || node.passenger_type)) {
      remember('traveller', node.name || plain((node.first_name || '') + ' ' + (node.last_name || '')), node.id);
    }
    if (typeof node.booking_code === 'string' && node.booking_code.length >= 5) {
      var r = [];
      if (node.tenant_id && typeof node.tenant_name === 'string') r.push(['account', plain(node.tenant_name), Number(node.tenant_id)]);
      if (node.agent_tenant_id && typeof node.agent_tenant_name === 'string') r.push(['account', plain(node.agent_tenant_name), Number(node.agent_tenant_id)]);
      if (node.created_by_user_id && typeof node.created_by_name === 'string') r.push(['user', plain(node.created_by_name), Number(node.created_by_user_id)]);
      if (node.lead_passenger_id && typeof node.lead_traveller === 'string') r.push(['traveller', plain(node.lead_traveller), Number(node.lead_passenger_id)]);
      if (r.length) rows[node.booking_code] = r;
    }
    if (node.tenant_id != null && typeof node.tenant_name === 'string') remember('account', node.tenant_name, node.tenant_id);
    if (node.created_by_user_id != null && typeof node.created_by_name === 'string') remember('user', node.created_by_name, node.created_by_user_id);
    if (node.lead_passenger_id != null && typeof node.lead_traveller === 'string') remember('traveller', node.lead_traveller, node.lead_passenger_id);
    if (node.booked_by && node.booked_by.id) remember('user', node.booked_by.name, node.booked_by.id);
    for (var k in node) if (Object.prototype.hasOwnProperty.call(node, k) && node[k] && typeof node[k] === 'object') learn(node[k], depth + 1, budget);
  }
  function forget(kind, id) {
    var m = names[kind];
    Object.keys(m).forEach(function (n) { if (m[n] === id) m[n] = 0; });
    Array.prototype.forEach.call(document.querySelectorAll('[data-fmt-profile="' + kind + ':' + id + '"]'), function (el) {
      el.removeAttribute('data-fmt-profile'); el.removeAttribute('role'); el.removeAttribute('title');
      if (el.getAttribute('tabindex') === '0') el.removeAttribute('tabindex');
      el.setAttribute('data-fmt-no-profile', '');
    });
  }
  function hook() {
    var a = api();
    if (!a || !a.interceptors) return false;
    if (a.__fmtProfile) return true;
    a.__fmtProfile = true;
    a.interceptors.response.use(function (r) {
      try {
        var m = String((r.config && r.config.method) || 'get').toLowerCase();
        if (m === 'get' && r.data && typeof r.data === 'object') { learn(r.data, 0, { n: 6000 }); schedule(); }
      } catch (e) { /* never break the page */ }
      return r;
    });
    return true;
  }

  // ---------- marking names on the page ----------
  var timer = null;
  function schedule() { if (!timer) timer = setTimeout(function () { timer = null; scan(); }, 250); }
  function lookup(text, kinds) {
    var t = plain(text), more = t.match(/^(.*\S)\s*\+\s*\d+$/);  // "Asha Rao +2"
    for (var i = 0; i < kinds.length; i++) {
      var id = names[kinds[i]][t] || (more && kinds[i] === 'traveller' ? names.traveller[more[1]] : 0);
      if (id) return kinds[i] + ':' + id;
    }
    return null;
  }
  // The element's own words, without its child elements' (e.g. "Afynd" in <div>Afynd<span>agent</span></div>).
  function ownText(el) {
    var t = '';
    for (var c = el.firstChild; c; c = c.nextSibling) if (c.nodeType === 3) t += c.nodeValue;
    return plain(t);
  }
  function candidates(root, fn) {
    var walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null), n, seen = 0, done = new Set();
    while ((n = walk.nextNode()) && seen++ < 20000) {
      var el = n.parentElement;
      if (!el || done.has(el) || !SCAN_TAGS[el.tagName] || el.closest('[data-fmt-profile]') || el.closest(SKIP_SEL)) continue;
      var t = n.nodeValue;
      if (!t || t.length > 130 || !/\S/.test(t)) continue;
      done.add(el);
      fn(el, ownText(el));
    }
  }
  function scan() {
    var kinds = kindsFor(me());
    document.documentElement.classList.toggle('fmt-pf-on', kinds.length > 0);
    if (!kinds.length || !document.body) return;
    css();
    // Lists that already carry the id (accounts list, bookings list) only need the keyboard and the hint.
    Array.prototype.forEach.call(document.querySelectorAll('[data-fmt-profile]:not([role])'), function (el) { mark(el, el.getAttribute('data-fmt-profile')); });
    var root = document.querySelector('main') || document.getElementById('root') || document.body;
    // Booking rows first: there a name belongs to that booking, even when two people share it.
    if (Object.keys(rows).length) {
      Array.prototype.slice.call(root.querySelectorAll('tr'), 0, 500).forEach(function (tr) {
        var entries = null;
        candidates(tr, function (el, text) { if (!entries && rows[text]) entries = rows[text]; });
        if (!entries) return;
        candidates(tr, function (el, text) {
          for (var i = 0; i < entries.length; i++) {
            if (entries[i][1] === text && kinds.indexOf(entries[i][0]) >= 0) { mark(el, entries[i][0] + ':' + entries[i][2]); return; }
          }
        });
      });
    }
    candidates(root, function (el, text) {
      var key = text ? lookup(text, kinds) : null;
      if (key) mark(el, key);
    });
  }
  function mark(el, key) {
    el.setAttribute('data-fmt-profile', key);
    if (!el.hasAttribute('tabindex')) el.setAttribute('tabindex', '0');
    el.setAttribute('role', 'button');
    if (!el.hasAttribute('title')) el.setAttribute('title', 'Open profile');
  }
  function onClick(ev) {
    var el = ev.target && ev.target.closest && ev.target.closest('[data-fmt-profile]');
    if (!el || el.closest('#fmt-pf')) return;
    var kinds = kindsFor(me()), p = String(el.getAttribute('data-fmt-profile')).split(':');
    if (kinds.indexOf(p[0]) < 0 || !(Number(p[1]) > 0)) return;
    ev.preventDefault();
    ev.stopPropagation();
    open(p[0], Number(p[1]));
  }
  function onKey(ev) {
    if (ev.key === 'Escape' && panel) { ev.preventDefault(); close(); return; }
    if ((ev.key === 'Enter' || ev.key === ' ') && ev.target && ev.target.getAttribute && ev.target.hasAttribute('data-fmt-profile')) onClick(ev);
  }

  // ---------- the panel ----------
  function css() {
    if (document.getElementById('fmt-pf-css')) return;
    var s = document.createElement('style');
    s.id = 'fmt-pf-css';
    s.textContent = '.fmt-pf-on [data-fmt-profile]{cursor:pointer;text-decoration:underline dotted #94a3b8;text-underline-offset:3px}.fmt-pf-on [data-fmt-profile]:hover,.fmt-pf-on [data-fmt-profile]:focus-visible{color:#ff234f;text-decoration-color:#ff234f;outline:none}'
      + '#fmt-pf-bg{position:fixed;inset:0;background:rgba(15,23,42,.35);z-index:2147482990}'
      + '#fmt-pf{position:fixed;top:0;right:0;bottom:0;width:560px;max-width:100vw;background:#fff;z-index:2147483001;box-shadow:-12px 0 30px rgba(15,23,42,.18);display:flex;flex-direction:column;font-size:14px;color:#0f172a}'
      + '@media (max-width:640px){#fmt-pf{width:100vw;left:0}#fmt-pf-bg{display:none}}'
      + '#fmt-pf .pf-top{display:flex;align-items:flex-start;gap:10px;padding:16px 18px 12px;border-bottom:1px solid #e2e8f0;padding-top:max(16px,env(safe-area-inset-top))}'
      + '#fmt-pf .pf-top h2{margin:0;font-size:18px;font-weight:700;line-height:1.3;word-break:break-word}'
      + '#fmt-pf .pf-sub{margin-top:4px;display:flex;flex-wrap:wrap;gap:6px}'
      + '#fmt-pf .pf-tag{display:inline-block;padding:2px 8px;border-radius:999px;background:#f1f5f9;color:#334155;font-size:12px;font-weight:600}'
      + '#fmt-pf .pf-tag.ok{background:#dcfce7;color:#166534}#fmt-pf .pf-tag.bad{background:#fee2e2;color:#991b1b}#fmt-pf .pf-tag.warn{background:#fef3c7;color:#92400e}'
      + '#fmt-pf .pf-x{margin-left:auto;width:36px;height:36px;border-radius:10px;border:1px solid #e2e8f0;background:#fff;font-size:20px;line-height:1;cursor:pointer;flex:none}'
      + '#fmt-pf .pf-body{flex:1;overflow:auto;padding:6px 18px calc(24px + env(safe-area-inset-bottom))}'
      + '#fmt-pf section{padding:14px 0;border-bottom:1px solid #f1f5f9}#fmt-pf section:last-child{border-bottom:0}'
      + '#fmt-pf h3{margin:0 0 8px;font-size:13px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:.03em;display:flex;align-items:center;gap:8px}'
      + '#fmt-pf h3 .pf-act{margin-left:auto;text-transform:none;letter-spacing:0}'
      + '#fmt-pf dl{display:grid;grid-template-columns:minmax(110px,38%) 1fr;gap:6px 12px;margin:0}#fmt-pf dt{color:#64748b}#fmt-pf dd{margin:0;word-break:break-word}'
      + '#fmt-pf .pf-nums{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}#fmt-pf .pf-num{background:#f8fafc;border-radius:10px;padding:8px 10px}#fmt-pf .pf-num b{display:block;font-size:16px}#fmt-pf .pf-num span{color:#64748b;font-size:12px}'
      + '#fmt-pf ul.pf-list{list-style:none;margin:0;padding:0}#fmt-pf ul.pf-list li{display:flex;gap:8px;align-items:center;justify-content:space-between;padding:7px 0;border-bottom:1px dashed #e2e8f0}#fmt-pf ul.pf-list li:last-child{border-bottom:0}'
      + '#fmt-pf .pf-muted{color:#64748b;font-size:12.5px}'
      + '#fmt-pf .pf-btn{display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:0 14px;border-radius:9px;border:1px solid #cbd5e1;background:#fff;color:#0f172a;font-weight:600;font-size:13.5px;cursor:pointer}'
      + '#fmt-pf .pf-btn.main{background:#ff234f;border-color:#ff234f;color:#fff}#fmt-pf .pf-btn.danger{border-color:#fecaca;color:#b91c1c}#fmt-pf .pf-btn[disabled]{opacity:.55;cursor:wait}'
      + '#fmt-pf .pf-lnk{background:none;border:0;padding:0;color:#0f766e;font-weight:600;cursor:pointer;font-size:inherit;text-align:left}'
      + '#fmt-pf .pf-row{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}'
      + '#fmt-pf form label{display:block;margin:0 0 10px;font-size:13px;color:#475569}#fmt-pf form input,#fmt-pf form select,#fmt-pf form textarea{display:block;width:100%;box-sizing:border-box;margin-top:4px;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;color:#0f172a;background:#fff}'
      + '#fmt-pf .pf-svc{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:6px}#fmt-pf .pf-svc label{display:flex;align-items:center;gap:8px;padding:8px 10px;border:1px solid #e2e8f0;border-radius:9px;margin:0;color:#0f172a}#fmt-pf .pf-svc input{width:auto;margin:0}'
      + '#fmt-pf .pf-msg{margin-top:8px;padding:8px 10px;border-radius:8px;font-size:13px}#fmt-pf .pf-msg.ok{background:#ecfdf5;color:#065f46}#fmt-pf .pf-msg.bad{background:#fef2f2;color:#991b1b}'
      + '#fmt-pf .pf-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:4px 0 10px}#fmt-pf .pf-tabs button{min-height:32px;padding:0 10px;border-radius:999px;border:1px solid #e2e8f0;background:#fff;font-size:12.5px;font-weight:600;color:#334155;cursor:pointer}#fmt-pf .pf-tabs button[aria-selected=true]{background:#1f1d5e;border-color:#1f1d5e;color:#fff}'
      + '#fmt-pf .pf-range{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin-bottom:8px}#fmt-pf .pf-range label{font-size:12px;color:#64748b;display:flex;flex-direction:column;gap:2px}#fmt-pf .pf-range input{padding:6px 8px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px}'
      + '#fmt-pf .pf-hist{overflow-x:auto}#fmt-pf table.pf-tbl{width:100%;border-collapse:collapse;font-size:12.5px}#fmt-pf table.pf-tbl th{text-align:left;color:#64748b;font-weight:600;padding:6px 6px;border-bottom:1px solid #e2e8f0;white-space:nowrap}#fmt-pf table.pf-tbl td{padding:6px;border-bottom:1px dashed #e2e8f0;vertical-align:top}#fmt-pf table.pf-tbl td.n{text-align:right;white-space:nowrap}#fmt-pf .pf-cr{color:#166534}#fmt-pf .pf-dr{color:#b91c1c}'
      + '@media (max-width:640px){#fmt-pf table.pf-tbl thead{display:none}#fmt-pf table.pf-tbl tr{display:block;padding:6px 0;border-bottom:1px dashed #e2e8f0}#fmt-pf table.pf-tbl td{display:flex;justify-content:space-between;gap:10px;border:0;padding:2px 0}#fmt-pf table.pf-tbl td::before{content:attr(data-l);color:#64748b}#fmt-pf table.pf-tbl td.n{text-align:right}}'
      + '#fmt-pf .pf-secret{font-family:ui-monospace,Menlo,monospace;background:#0f172a;color:#fff;padding:6px 10px;border-radius:8px;display:inline-block;margin-top:4px;user-select:all}';
    document.head.appendChild(s);
  }

  function open(kind, id) {
    css();
    if (!panel) {
      var bg = h('div', { id: 'fmt-pf-bg', on: { click: function () { close(); } } });
      panel = h('aside', { id: 'fmt-pf', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Profile' });
      document.body.appendChild(bg);
      document.body.appendChild(panel);
      document.documentElement.style.overflow = 'hidden';
      if (!pushed) { window.history.pushState(Object.assign({}, window.history.state, { fmtProfile: 1 }), ''); pushed = true; }
    }
    current = { kind: kind, id: id };
    load();
  }
  function close(noBack) {
    if (!panel) return;
    var bg = document.getElementById('fmt-pf-bg');
    if (bg) bg.remove();
    panel.remove();
    panel = null;
    current = null;
    document.documentElement.style.overflow = '';
    if (pushed) { pushed = false; if (!noBack && window.history.state && window.history.state.fmtProfile) window.history.back(); }
  }
  window.addEventListener('popstate', function () { if (pushed) { pushed = false; close(true); } });

  function url(kind, id) { return '/admin/profiles/' + (kind === 'account' ? 'accounts' : kind === 'user' ? 'users' : 'travellers') + '/' + id; }
  function load() {
    var c = current;
    frame('Loading…', null, h('p', { className: 'pf-muted', text: 'Opening the profile…' }));
    api().get(url(c.kind, c.id)).then(function (r) {
      if (current !== c) return;
      var d = r.data && r.data.data;
      if (!d) throw new Error('empty');
      render(d);
    }).catch(function (e) {
      if (current !== c) return;
      var s = e && e.response && e.response.status;
      if (s === 403 || s === 404) forget(c.kind, c.id);
      frame('Profile', null, h('p', { className: 'pf-msg bad', text: s === 403 ? 'You do not have access to this profile.' : s === 404 ? 'This profile no longer exists.' : errText(e) }));
    });
  }
  function frame(title, tags, body) {
    panel.innerHTML = '';
    panel.appendChild(h('div', { className: 'pf-top' },
      h('div', null, h('h2', { id: 'fmt-pf-title', text: title }), tags ? h('div', { className: 'pf-sub' }, tags) : null),
      h('button', { type: 'button', className: 'pf-x', 'aria-label': 'Close profile', title: 'Close', text: '×', on: { click: function () { close(); } } })));
    panel.setAttribute('aria-labelledby', 'fmt-pf-title');
    var b = h('div', { className: 'pf-body' }, body);
    panel.appendChild(b);
    var x = panel.querySelector('.pf-x');
    if (x) x.focus();
    return b;
  }
  function tag(text, tone) { return h('span', { className: 'pf-tag' + (tone ? ' ' + tone : ''), text: text }); }
  function statusTag(s) { return tag(label({}, s), s === 'active' ? 'ok' : s === 'suspended' || s === 'deactivated' || s === 'closed' ? 'bad' : 'warn'); }
  function sec(title, action) { return h('section', null, h('h3', null, title, action ? h('span', { className: 'pf-act' }, action) : null)); }
  function dl(rows) {
    var el = h('dl');
    rows.forEach(function (r) { if (r && r[1] != null && r[1] !== '') { el.appendChild(h('dt', { text: r[0] })); el.appendChild(h('dd', null, r[1])); } });
    return el;
  }
  function link(text, fn) { return h('button', { type: 'button', className: 'pf-lnk', text: text, on: { click: fn } }); }
  function profileLink(kind, id, text) { return link(text, function () { open(kind, id); }); }
  function msg(box, text, ok) { box.innerHTML = ''; if (text) box.appendChild(h('div', { className: 'pf-msg ' + (ok ? 'ok' : 'bad'), role: ok ? 'status' : 'alert', text: text })); }
  function busy(btn, on) { if (btn) btn.disabled = !!on; }
  function bookingsSection(b) {
    var s = sec('Bookings · ' + (b.count || 0).toLocaleString('en-IN'));
    if (!b.recent || !b.recent.length) { s.appendChild(h('p', { className: 'pf-muted', text: 'No bookings yet.' })); return s; }
    s.appendChild(h('ul', { className: 'pf-list' }, b.recent.map(function (x) {
      return h('li', null, link(x.booking_code || ('#' + x.id), function () { go('/manage-trip/' + x.id); }),
        h('span', { className: 'pf-muted', text: label(SERVICE_LABEL, x.module) + ' · ' + label({}, x.status) + ' · ' + money(x.total_amount, x.currency) }));
    })));
    return s;
  }
  // ---------- full history (Dec 29 2026): bookings, wallet, payments, refunds, cancellations, deposits, commission ----------
  var HIST_TABS = {
    summary: 'Summary', bookings: 'Bookings', ledger: 'Wallet', payments: 'Payments', refunds: 'Refunds',
    cancellations: 'Cancellations', deposits: 'Money sent in', commission: 'Commission', api_keys: 'API keys'
  };
  var HIST_COLS = {
    bookings: [['Booking', 'booking_code'], ['Service', 'module', SERVICE_LABEL], ['Status', 'status', {}], ['Travel', 'travel_date', 'day'], ['Total', 'total', 'money'], ['Paid', 'paid', 'money'], ['Refunded', 'refunded', 'money'], ['Booked by', 'booked_by']],
    ledger: [['Date', 'date', 'day'], ['What', 'reason'], ['Booking', 'booking_code'], ['Amount', 'amount', 'signed'], ['Balance', 'balance_after', 'money'], ['By', 'by'], ['Note', 'note']],
    payments: [['Date', 'date', 'day'], ['Booking', 'booking_code'], ['Paid by', 'method', {}], ['Gateway', 'gateway', {}], ['Amount', 'amount', 'money'], ['Status', 'status', {}], ['Reference', 'reference']],
    refunds: [['Date', 'date', 'day'], ['Booking', 'booking_code'], ['Amount', 'amount', 'money'], ['To', 'method', {}], ['Status', 'status', {}], ['Done on', 'completed_at', 'day'], ['By', 'by'], ['Note', 'note']],
    cancellations: [['Date', 'date', 'day'], ['Booking', 'booking_code'], ['Service', 'module', SERVICE_LABEL], ['Change', 'to', {}], ['By', 'by'], ['Reason', 'reason'], ['Booking total', 'total', 'money']],
    deposits: [['Sent on', 'paid_on', 'day'], ['Mode', 'mode', {}], ['Amount', 'amount', 'money'], ['Reference', 'reference'], ['Status', 'status', {}], ['Checked on', 'reviewed_at', 'day'], ['Reason', 'reason']],
    commission: [['Date', 'date', 'day'], ['Booking', 'booking_code'], ['Commission', 'gross', 'money'], ['TDS', 'tds', 'money'], ['Paid', 'paid', 'money'], ['Taken back', 'reversed', 'money']],
    api_keys: [['Name', 'label'], ['Client id', 'client_id'], ['Website', 'allowed_domain'], ['Calls a minute', 'rate_limit_per_min'], ['Active', 'is_active', 'yesno'], ['Made on', 'created_at', 'day']]
  };
  function histTabs(kind, d) {
    if (kind === 'traveller') return ['summary', 'bookings', 'payments', 'refunds', 'cancellations'];
    var t = ['summary', 'bookings', 'ledger', 'payments', 'refunds', 'cancellations'];
    if (!(kind === 'user' && d.role === 'customer')) t.push('deposits', 'commission');
    if (kind === 'account' && d.type === 'api_partner') t.push('api_keys');
    return t;
  }
  function cell(row, col) {
    var v = row[col[1]], f = col[2];
    if (v == null || v === '') return '—';
    if (f === 'day') return day(v);
    if (f === 'money') return money(v, row.currency);
    if (f === 'yesno') return v ? 'Yes' : 'No';
    if (f === 'signed') return (row.type === 'debit' ? '− ' : '+ ') + money(v, row.currency);
    if (f && typeof f === 'object') return label(f, v);
    return String(v);
  }
  function histTable(section, rows) {
    var cols = HIST_COLS[section];
    var t = h('table', { className: 'pf-tbl' });
    t.appendChild(h('thead', null, h('tr', null, cols.map(function (c) { return h('th', { text: c[0] }); }))));
    t.appendChild(h('tbody', null, rows.map(function (r) {
      return h('tr', null, cols.map(function (c) {
        var td = h('td', { 'data-l': c[0], className: /money|signed/.test(String(c[2])) ? 'n' : null });
        if (c[1] === 'booking_code' && (r.booking_id || r.id) && r[c[1]]) {
          td.appendChild(link(r[c[1]], function () { go('/manage-trip/' + (r.booking_id || r.id)); }));
        } else {
          td.textContent = cell(r, c);
          if (c[2] === 'signed') td.className = 'n ' + (r.type === 'debit' ? 'pf-dr' : 'pf-cr');
        }
        return td;
      }));
    })));
    return t;
  }
  function histSummary(sm) {
    var w = sm.wallet || {}, dep = sm.deposits || {}, com = sm.commission || {};
    var nums = [
      ['Bookings', (sm.bookings || 0).toLocaleString('en-IN')], ['Booked value', money(sm.booked_value)], ['Paid', money(sm.paid_online)],
      ['Refunded', money(sm.refunded)], ['Refunds pending', money(sm.refunds_pending)], ['Cancelled', (sm.cancelled || 0).toLocaleString('en-IN')],
      ['Wallet balance', money(w.balance)], ['Credit limit', money(w.credit_limit)], ['Credit used', money(w.credit_used)],
      ['Wallet in', money(w.credits)], ['Wallet out', money(w.debits)], ['Money sent in', money(dep.approved)]
    ];
    if (dep.pending) nums.push(['Waiting for check', money(dep.pending)]);
    if (com.earned || com.reversed) nums.push(['Commission', money(com.earned)], ['Commission taken back', money(com.reversed)], ['TDS', money(com.tds)]);
    var box = h('div', null, h('div', { className: 'pf-nums' }, nums.map(function (n) { return h('div', { className: 'pf-num' }, h('b', { text: n[1] }), h('span', { text: n[0] })); })));
    var lines = [];
    if (w.next_due_at) lines.push('Credit due on ' + day(w.next_due_at));
    if (sm.last_booking_at) lines.push('Last booking ' + day(sm.last_booking_at));
    if (lines.length) box.appendChild(h('p', { className: 'pf-muted', text: lines.join(' · ') }));
    return box;
  }
  function csv(section, rows) {
    var cols = HIST_COLS[section];
    var q = function (v) { v = String(v == null ? '' : v); if (/^[=+\-@]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
    return [cols.map(function (c) { return q(c[0]); }).join(',')].concat(rows.map(function (r) {
      return cols.map(function (c) { var v = r[c[1]]; return q(c[2] === 'signed' ? (r.type === 'debit' ? -v : v) : v); }).join(',');
    })).join('\r\n');
  }
  function historySection(kind, d) {
    var s = sec('Full history');
    var tabs = histTabs(kind, d), state = { section: 'summary', page: 1, from: '', to: '' };
    var bar = h('div', { className: 'pf-tabs', role: 'tablist' });
    var from = h('input', { type: 'date', 'aria-label': 'From' }), to = h('input', { type: 'date', 'aria-label': 'To' });
    var range = h('div', { className: 'pf-range' }, h('label', null, 'From', from), h('label', null, 'To', to),
      h('button', { type: 'button', className: 'pf-btn', text: 'Apply', on: { click: function () { state.from = from.value; state.to = to.value; state.page = 1; show(); } } }));
    var out = h('div', { className: 'pf-hist', 'aria-live': 'polite' });
    var buttons = {};
    tabs.forEach(function (t) {
      buttons[t] = h('button', { type: 'button', role: 'tab', text: HIST_TABS[t], on: { click: function () { state.section = t; state.page = 1; show(); } } });
      bar.appendChild(buttons[t]);
    });
    function params(page) {
      var p = { section: state.section, page: page };
      if (state.from) p.from = state.from;
      if (state.to) p.to = state.to;
      return { params: p };
    }
    function show() {
      tabs.forEach(function (t) { buttons[t].setAttribute('aria-selected', t === state.section ? 'true' : 'false'); });
      out.innerHTML = '';
      out.appendChild(h('p', { className: 'pf-muted', text: 'Loading…' }));
      api().get(url(kind, d.id) + '/history', params(state.page)).then(function (r) {
        var data = r.data.data || {};
        out.innerHTML = '';
        if (state.section === 'summary') { out.appendChild(histSummary(data.summary || {})); return; }
        var rows = data.rows || [];
        if (!rows.length) { out.appendChild(h('p', { className: 'pf-muted', text: 'Nothing here yet.' })); return; }
        out.appendChild(histTable(state.section, rows));
        if (data.total != null) {
          var last = Math.max(1, Math.ceil(data.total / (data.per_page || 25)));
          out.appendChild(h('div', { className: 'pf-row' },
            h('span', { className: 'pf-muted', text: 'Page ' + state.page + ' of ' + last + ' · ' + data.total.toLocaleString('en-IN') + ' in all' }),
            state.page > 1 ? h('button', { type: 'button', className: 'pf-btn', text: 'Newer', on: { click: function () { state.page--; show(); } } }) : null,
            state.page < last ? h('button', { type: 'button', className: 'pf-btn', text: 'Older', on: { click: function () { state.page++; show(); } } }) : null,
            h('button', { type: 'button', className: 'pf-btn', text: 'Download (CSV)', on: { click: function (ev) { download(ev.currentTarget, last); } } })));
        }
      }).catch(function (e) { out.innerHTML = ''; msg(out, errText(e)); });
    }
    // Every page of the open tab (up to 40 pages, 1,000 rows) as one spreadsheet file.
    function download(btn, last) {
      busy(btn, true);
      var all = [], section = state.section, n = Math.min(last, 40);
      var next = function (p) {
        if (p > n) {
          var blob = new Blob(['\ufeff' + csv(section, all)], { type: 'text/csv;charset=utf-8' });
          var a = h('a', { href: URL.createObjectURL(blob), download: (d.name || kind).replace(/[^\w-]+/g, '-') + '-' + section + '.csv' });
          document.body.appendChild(a); a.click(); a.remove();
          busy(btn, false);
          return;
        }
        api().get(url(kind, d.id) + '/history', params(p)).then(function (r) { all = all.concat((r.data.data || {}).rows || []); next(p + 1); })
          .catch(function (e) { busy(btn, false); msg(out, errText(e)); });
      };
      next(1);
    }
    s.appendChild(bar);
    s.appendChild(range);
    s.appendChild(out);
    show();
    return s;
  }
  function extra(kind, d, body) {
    try { body.appendChild(historySection(kind, d)); } catch (e) { /* history never hides the profile */ }
    sections[kind].forEach(function (fn) {
      try { var el = fn(d, api(), load); if (el) body.appendChild(el); } catch (e) { /* a broken add-on never hides the profile */ }
    });
  }
  function confirmDelete(name, what, onYes) {
    var box = h('div');
    var input = h('input', { type: 'text', autocomplete: 'off', 'aria-label': 'Type the name to confirm' });
    var btn = h('button', { type: 'button', className: 'pf-btn danger', text: 'Delete for good' });
    var out = h('div');
    btn.addEventListener('click', function () {
      if (plain(input.value) !== plain(name)) { msg(out, 'Type the name exactly as shown to confirm.'); return; }
      busy(btn, true);
      onYes(input.value, function (err) { busy(btn, false); msg(out, err); });
    });
    box.appendChild(h('p', { className: 'pf-muted' }, 'This removes ' + what + '. To confirm, type ', h('b', { text: name }), ' below.'));
    box.appendChild(input);
    box.appendChild(h('div', { className: 'pf-row' }, btn));
    box.appendChild(out);
    return box;
  }

  // ---------- account ----------
  function renderAccount(d) {
    var body = frame(d.name, [tag(label(TYPE_LABEL, d.type)), statusTag(d.status)]);
    var det = d.details || {}, can = d.can || {};

    var ov = sec('Details', can.edit ? link('Edit', function () { editAccount(d, ov); }) : null);
    ov.appendChild(dl([
      ['Legal name', det.legal_name], ['Support email', det.support_email], ['Support phone', det.support_phone],
      ['Address', det.business_address], ['Registration no.', det.business_registration_no], ['PAN', det.pan],
      ['Website', det.custom_domain || det.subdomain], ['Under', d.parent ? (ACCOUNT_TYPES.indexOf(d.parent.type) >= 0 ? profileLink('account', d.parent.id, d.parent.name) : d.parent.name) : null],
      ['Since', det.created_at ? day(det.created_at) : null],
    ]));
    body.appendChild(ov);

    var m = d.money || {}, ms = sec('Money');
    ms.appendChild(h('div', { className: 'pf-nums' },
      h('div', { className: 'pf-num' }, h('b', { text: money(Math.max(0, m.balance || 0)) }), h('span', { text: 'Wallet' })),
      h('div', { className: 'pf-num' }, h('b', { text: m.credit_limit > 0 ? money(m.credit_limit) : '—' }), h('span', { text: 'Credit limit' })),
      h('div', { className: 'pf-num' }, h('b', { text: m.credit_used > 0 ? money(m.credit_used) : '—' }), h('span', { text: 'Credit used' }))));
    body.appendChild(ms);

    body.appendChild(servicesSection(d));
    body.appendChild(bookingsSection(d.bookings || {}));
    body.appendChild(usersSection(d));

    if (d.sub_accounts && d.sub_accounts.length) {
      var sub = sec('Accounts under it · ' + d.sub_accounts.length);
      sub.appendChild(h('ul', { className: 'pf-list' }, d.sub_accounts.map(function (x) {
        return h('li', null, profileLink('account', x.id, x.name), h('span', { className: 'pf-muted', text: label(TYPE_LABEL, x.type) + ' · ' + label({}, x.status) }));
      })));
      body.appendChild(sub);
    }

    var more = sec('More');
    more.appendChild(h('div', { className: 'pf-row' },
      h('button', { type: 'button', className: 'pf-btn', text: 'Users page', on: { click: function () { go('/tenants/' + d.id + '/users'); } } }),
      d.type === 'white_label' ? h('button', { type: 'button', className: 'pf-btn', text: 'Website and app', on: { click: function () { go('/tenants/' + d.id + '/whitelabel'); } } }) : null,
      d.type === 'api_partner' ? h('button', { type: 'button', className: 'pf-btn', text: 'API keys', on: { click: function () { go('/tenants/' + d.id + '/api-credentials'); } } }) : null));
    body.appendChild(more);

    extra('account', d, body);

    if (can.edit) body.appendChild(statusSection(d));
    if (can.delete) {
      var del = sec('Delete account');
      del.appendChild(confirmDelete(d.name, 'this account and its logins', function (typed, done) {
        api().delete(url('account', d.id), { data: { confirm_name: typed } }).then(function () {
          frame(d.name, [tag('Deleted', 'bad')], h('p', { className: 'pf-msg ok', text: 'The account is deleted. Its change history is kept.' }));
        }).catch(function (e) { done(errText(e)); });
      }));
      body.appendChild(del);
    }
  }
  function editAccount(d, holder) {
    var det = d.details || {}, out = h('div');
    var f = h('form', { novalidate: true });
    [['name', 'Name', d.name], ['legal_name', 'Legal name', det.legal_name], ['support_email', 'Support email', det.support_email, 'email'],
      ['support_phone', 'Support phone', det.support_phone, 'tel'], ['business_address', 'Address', det.business_address],
      ['business_registration_no', 'Registration no.', det.business_registration_no], ['pan', 'PAN', det.pan]].forEach(function (x) {
      f.appendChild(h('label', null, x[1], h('input', { name: x[0], type: x[3] || 'text', value: x[2] || '', maxlength: x[0] === 'pan' ? 10 : 255 })));
    });
    var save = h('button', { type: 'submit', className: 'pf-btn main', text: 'Save' });
    f.appendChild(h('div', { className: 'pf-row' }, save, h('button', { type: 'button', className: 'pf-btn', text: 'Cancel', on: { click: load } })));
    f.appendChild(out);
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var body = {};
      Array.prototype.forEach.call(f.elements, function (el) { if (el.name) body[el.name] = el.value.trim() === '' && el.name !== 'name' ? null : el.value.trim(); });
      busy(save, true);
      api().put(url('account', d.id), body).then(function () { load(); }).catch(function (e) { busy(save, false); msg(out, errText(e)); });
    });
    holder.innerHTML = '';
    holder.appendChild(h('h3', { text: 'Edit details' }));
    holder.appendChild(f);
    var first = f.querySelector('input');
    if (first) first.focus();
  }
  function servicesSection(d) {
    var sv = d.services || { all: [], on: [] }, can = d.can || {}, s = sec('Services');
    if (!can.edit) {
      s.appendChild(h('div', { className: 'pf-sub' }, sv.all.map(function (k) { return tag(label(SERVICE_LABEL, k), sv.on.indexOf(k) >= 0 ? 'ok' : null); })));
      return s;
    }
    var out = h('div'), grid = h('div', { className: 'pf-svc' });
    sv.all.forEach(function (k) {
      grid.appendChild(h('label', null, h('input', { type: 'checkbox', value: k, checked: sv.on.indexOf(k) >= 0 }), label(SERVICE_LABEL, k)));
    });
    var save = h('button', { type: 'button', className: 'pf-btn main', text: 'Save services' });
    save.addEventListener('click', function () {
      var on = Array.prototype.filter.call(grid.querySelectorAll('input'), function (i) { return i.checked; }).map(function (i) { return i.value; });
      if (!on.length) { msg(out, 'Keep at least one service on, or suspend the account instead.'); return; }
      busy(save, true);
      api().put('/admin/accounts/' + d.id, { services: on.length === sv.all.length ? null : on }).then(function () {
        busy(save, false); d.services.on = on; msg(out, 'Services saved.', true);
      }).catch(function (e) { busy(save, false); msg(out, errText(e)); });
    });
    s.appendChild(h('p', { className: 'pf-muted', text: 'Tick the services this account can sell. Unticked services disappear from its site, app and API.' }));
    s.appendChild(grid);
    s.appendChild(h('div', { className: 'pf-row' }, save));
    s.appendChild(out);
    return s;
  }
  function statusSection(d) {
    var s = sec('Account status'), out = h('div');
    var suspend = d.status === 'active';
    var btn = h('button', { type: 'button', className: 'pf-btn' + (suspend ? ' danger' : ' main'), text: suspend ? 'Suspend account' : 'Activate account' });
    var sure = false;
    btn.addEventListener('click', function () {
      if (!sure) { sure = true; btn.textContent = suspend ? 'Yes, suspend it' : 'Yes, activate it'; msg(out, suspend ? 'Its logins will not be able to sign in or book until you activate it again. Its bookings and money stay as they are.' : 'Its logins can sign in and book again.', true); return; }
      busy(btn, true);
      api().put('/admin/accounts/' + d.id, { status: suspend ? 'suspended' : 'active' }).then(function () { load(); }).catch(function (e) { busy(btn, false); msg(out, errText(e)); });
    });
    s.appendChild(h('p', { className: 'pf-muted', text: 'Now: ' + label({}, d.status) + '.' }));
    s.appendChild(h('div', { className: 'pf-row' }, btn));
    s.appendChild(out);
    return s;
  }
  function usersSection(d) {
    var users = d.users || [], can = d.can || {};
    var s = sec('Logins · ' + users.length, can.manage_users ? link('Add login', function () { addUser(d, s); }) : null);
    if (!users.length) s.appendChild(h('p', { className: 'pf-muted', text: 'No logins yet.' }));
    else s.appendChild(h('ul', { className: 'pf-list' }, users.map(function (u) {
      return h('li', null, profileLink('user', u.id, u.name), h('span', { className: 'pf-muted', text: label(ROLE_LABEL, u.role) + ' · ' + label({}, u.status) }));
    })));
    return s;
  }
  function addUser(d, holder) {
    var out = h('div'), f = h('form', { novalidate: true });
    var role = h('select', { name: 'role' });
    (d.roles || ['partner_admin', 'agent', 'sub_agent', 'staff_user']).forEach(function (r) { role.appendChild(h('option', { value: r, text: label(ROLE_LABEL, r) })); });
    f.appendChild(h('label', null, 'Name', h('input', { name: 'name', required: true, maxlength: 191 })));
    f.appendChild(h('label', null, 'Email', h('input', { name: 'email', type: 'email', required: true, maxlength: 191 })));
    f.appendChild(h('label', null, 'Phone', h('input', { name: 'phone', type: 'tel', maxlength: 20 })));
    f.appendChild(h('label', null, 'Role', role));
    var save = h('button', { type: 'submit', className: 'pf-btn main', text: 'Add login' });
    f.appendChild(h('div', { className: 'pf-row' }, save, h('button', { type: 'button', className: 'pf-btn', text: 'Cancel', on: { click: load } })));
    f.appendChild(out);
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var body = { name: f.elements.name.value.trim(), email: f.elements.email.value.trim(), phone: f.elements.phone.value.trim() || null, role: role.value };
      busy(save, true);
      api().post('/tenants/' + d.id + '/users', body).then(function (r) {
        var pw = r.data && (r.data.temporary_password || (r.data.data && r.data.data.temporary_password));
        holder.innerHTML = '';
        holder.appendChild(h('h3', { text: 'Login added' }));
        holder.appendChild(h('p', null, body.name + ' can sign in with ' + body.email + '.'));
        if (pw) {
          holder.appendChild(h('p', { className: 'pf-muted', text: 'Temporary password. It is shown only now; share it privately. They change it at first sign-in.' }));
          holder.appendChild(h('span', { className: 'pf-secret', text: pw }));
        }
        holder.appendChild(h('div', { className: 'pf-row' }, h('button', { type: 'button', className: 'pf-btn', text: 'Done', on: { click: load } })));
      }).catch(function (e) { busy(save, false); msg(out, errText(e)); });
    });
    holder.innerHTML = '';
    holder.appendChild(h('h3', { text: 'Add a login' }));
    holder.appendChild(f);
    f.elements.name.focus();
  }

  // ---------- login (user) ----------
  function renderUser(d) {
    var body = frame(d.name, [tag(label(ROLE_LABEL, d.role)), statusTag(d.status)]);
    var det = d.details || {}, can = d.can || {};
    var ov = sec('Details', can.edit && d.account ? link('Edit', function () { editUser(d, ov); }) : null);
    ov.appendChild(dl([
      ['Email', det.email], ['Phone', det.phone],
      ['Account', d.account ? (ACCOUNT_TYPES.indexOf(d.account.type) >= 0 ? profileLink('account', d.account.id, d.account.name) : d.account.name) : null],
      ['Last sign-in', det.last_login_at ? day(det.last_login_at) : 'Never'], ['Two-step sign-in', det.two_factor ? 'On' : 'Off'],
      ['Saved travellers', String(d.saved_travellers || 0)], ['Since', det.created_at ? day(det.created_at) : null],
    ]));
    body.appendChild(ov);
    if (d.money) {
      var ms = sec('Wallet');
      ms.appendChild(h('div', { className: 'pf-nums' },
        h('div', { className: 'pf-num' }, h('b', { text: money(d.money.balance, d.money.currency) }), h('span', { text: 'Balance' })),
        h('div', { className: 'pf-num' }, h('b', { text: d.money.credit_limit > 0 ? money(d.money.credit_limit, d.money.currency) : '—' }), h('span', { text: 'Credit limit' }))));
      body.appendChild(ms);
    }
    body.appendChild(bookingsSection(d.bookings || {}));
    extra('user', d, body);
    if (can.delete && d.account) {
      var del = sec('Delete login'), out = h('div');
      del.appendChild(confirmDelete(d.name, 'this login', function (typed, done) {
        api().delete(url('user', d.id)).then(function () {
          frame(d.name, [tag('Deleted', 'bad')], h('p', { className: 'pf-msg ok', text: 'The login is deleted.' }));
        }).catch(function (e) {
          done(errText(e));
          if (e && e.response && e.response.status === 422 && d.status !== 'deactivated') {
            out.innerHTML = '';
            out.appendChild(h('div', { className: 'pf-row' }, h('button', { type: 'button', className: 'pf-btn', text: 'Deactivate instead', on: { click: function (ev) {
              busy(ev.currentTarget, true);
              api().put('/tenants/' + d.account.id + '/users/' + d.id, { status: 'deactivated' }).then(load).catch(function (x) { busy(ev.currentTarget, false); msg(out, errText(x)); });
            } } })));
          }
        });
      }));
      del.appendChild(out);
      body.appendChild(del);
    }
  }
  function editUser(d, holder) {
    var det = d.details || {}, out = h('div'), f = h('form', { novalidate: true });
    f.appendChild(h('label', null, 'Name', h('input', { name: 'name', value: d.name || '', maxlength: 191 })));
    f.appendChild(h('label', null, 'Email', h('input', { name: 'email', type: 'email', value: det.email || '', maxlength: 191 })));
    f.appendChild(h('label', null, 'Phone', h('input', { name: 'phone', type: 'tel', value: det.phone || '', maxlength: 20 })));
    var roles = d.roles && d.roles.length ? d.roles : [d.role];
    if (roles.indexOf(d.role) < 0) roles = [d.role].concat(roles);
    var role = h('select', { name: 'role' }, roles.map(function (r) { return h('option', { value: r, text: label(ROLE_LABEL, r), selected: r === d.role }); }));
    var status = h('select', { name: 'status' }, USER_STATUSES.map(function (s) { return h('option', { value: s, text: label({}, s), selected: s === d.status }); }));
    f.appendChild(h('label', null, 'Role', role));
    f.appendChild(h('label', null, 'Status', status));
    var save = h('button', { type: 'submit', className: 'pf-btn main', text: 'Save' });
    f.appendChild(h('div', { className: 'pf-row' }, save, h('button', { type: 'button', className: 'pf-btn', text: 'Cancel', on: { click: load } })));
    f.appendChild(out);
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var body = {}, now = { name: d.name || '', email: det.email || '', phone: det.phone || '', role: d.role, status: d.status };
      ['name', 'email', 'phone', 'role', 'status'].forEach(function (k) { var v = f.elements[k].value.trim(); if (v !== String(now[k] || '')) body[k] = v === '' && k === 'phone' ? null : v; });
      if (!Object.keys(body).length) { load(); return; }
      busy(save, true);
      api().put('/tenants/' + d.account.id + '/users/' + d.id, body).then(load).catch(function (e) { busy(save, false); msg(out, errText(e)); });
    });
    holder.innerHTML = '';
    holder.appendChild(h('h3', { text: 'Edit login' }));
    holder.appendChild(f);
    f.elements.name.focus();
  }

  // ---------- traveller ----------
  function renderTraveller(d) {
    var det = d.details || {}, can = d.can || {}, b = d.booking || {};
    var body = frame(d.name, [tag(label({ adult: 'Adult', child: 'Child', infant: 'Infant' }, det.passenger_type || 'adult'))]);
    var ov = sec('Details', can.edit ? link('Edit', function () { editTraveller(d, ov); }) : null);
    ov.appendChild(dl([
      ['Title', det.title], ['First name', det.first_name], ['Last name', det.last_name],
      ['Date of birth', det.dob ? day(det.dob) + (det.age != null ? ' (' + det.age + ' yrs)' : '') : null],
      ['Gender', det.gender ? label({}, det.gender) : null], ['Nationality', det.nationality],
      ['Passport', det.passport_number], ['Passport expiry', det.passport_expiry_date ? day(det.passport_expiry_date) : null],
      ['Passport country', det.passport_country], ['Seat', det.seat_number],
    ]));
    if (!can.edit && can.edit_note) ov.appendChild(h('p', { className: 'pf-muted', text: can.edit_note }));
    body.appendChild(ov);
    var bs = sec('This booking');
    bs.appendChild(dl([
      ['Booking', link(b.booking_code || ('#' + b.id), function () { go('/manage-trip/' + b.id); })],
      ['Service', label(SERVICE_LABEL, b.module)], ['Status', label({}, b.status)],
      ['Booked by', d.booked_by ? (kindsFor(me()).indexOf('user') >= 0 ? profileLink('user', d.booked_by.id, d.booked_by.name) : d.booked_by.name) : null],
    ]));
    body.appendChild(bs);
    var trips = d.other_trips || [], os = sec('Other trips · ' + trips.length);
    if (!trips.length) os.appendChild(h('p', { className: 'pf-muted', text: 'No other trips found with the same name and date of birth.' }));
    else os.appendChild(h('ul', { className: 'pf-list' }, trips.map(function (t) {
      return h('li', null, link(t.booking_code || ('#' + t.booking_id), function () { go('/manage-trip/' + t.booking_id); }),
        h('span', { className: 'pf-muted', text: label(SERVICE_LABEL, t.module) + ' · ' + label({}, t.status) + (t.travel_date_start ? ' · ' + day(t.travel_date_start) : '') }));
    })));
    body.appendChild(os);
    extra('traveller', d, body);
  }
  function editTraveller(d, holder) {
    var det = d.details || {}, out = h('div'), f = h('form', { novalidate: true });
    // Prefix only (owner's rule, 29 Dec 2026): gender follows the prefix.
    var titles = ['', 'Mr', 'Mrs', 'Ms', 'Master', 'Miss'];
    if (det.title && titles.indexOf(det.title) < 0) titles.push(det.title);
    var title = h('select', { name: 'title' }, titles.map(function (t) { return h('option', { value: t, text: t || '—', selected: (det.title || '') === t }); }));
    f.appendChild(h('label', null, 'Title', title));
    f.appendChild(h('label', null, 'First name', h('input', { name: 'first_name', value: det.first_name || '', maxlength: 100 })));
    f.appendChild(h('label', null, 'Last name', h('input', { name: 'last_name', value: det.last_name || '', maxlength: 100 })));
    f.appendChild(h('label', null, 'Date of birth', h('input', { name: 'dob', type: 'date', value: det.dob || '' })));
    f.appendChild(h('label', null, 'Nationality', h('input', { name: 'nationality', value: det.nationality || '', maxlength: 60 })));
    f.appendChild(h('label', null, 'Passport number (leave empty to keep ' + (det.passport_number || 'none') + ')', h('input', { name: 'passport_number', value: '', maxlength: 20, autocomplete: 'off' })));
    f.appendChild(h('label', null, 'Passport expiry', h('input', { name: 'passport_expiry_date', type: 'date', value: det.passport_expiry_date || '' })));
    f.appendChild(h('label', null, 'Passport country', h('input', { name: 'passport_country', value: det.passport_country || '', maxlength: 60 })));
    var save = h('button', { type: 'submit', className: 'pf-btn main', text: 'Save' });
    f.appendChild(h('div', { className: 'pf-row' }, save, h('button', { type: 'button', className: 'pf-btn', text: 'Cancel', on: { click: load } })));
    f.appendChild(out);
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var body = {};
      ['title', 'first_name', 'last_name', 'dob', 'nationality', 'passport_number', 'passport_expiry_date', 'passport_country'].forEach(function (k) {
        var v = f.elements[k].value.trim(), was = det[k] == null ? '' : String(det[k]);
        if (k === 'passport_number') { if (v) body[k] = v.toUpperCase(); return; }
        if (v !== was) body[k] = v === '' && k !== 'first_name' ? null : v;
      });
      var genderOf = { Mr: 'male', Master: 'male', Mrs: 'female', Ms: 'female', Miss: 'female' };
      if ('title' in body && genderOf[body.title]) body.gender = genderOf[body.title];
      if (!Object.keys(body).length) { load(); return; }
      busy(save, true);
      api().put(url('traveller', d.id), body).then(load).catch(function (e) { busy(save, false); msg(out, errText(e)); });
    });
    holder.innerHTML = '';
    holder.appendChild(h('h3', { text: 'Edit traveller' }));
    holder.appendChild(f);
    f.elements.first_name.focus();
  }

  function render(d) {
    if (d.kind === 'account') renderAccount(d);
    else if (d.kind === 'user') renderUser(d);
    else renderTraveller(d);
  }

  // ---------- start ----------
  window.FMTProfile = {
    open: open,
    close: function () { close(); },
    /** kind: 'account' | 'user' | 'traveller'; fn(data, api, reload) returns an element (or null). */
    addSection: function (kind, fn) { if (sections[kind] && typeof fn === 'function') { sections[kind].push(fn); if (current && current.kind === kind) load(); } },
    scan: scan,
  };
  document.addEventListener('click', onClick, true);
  document.addEventListener('keydown', onKey, true);
  var started = false;
  function start() {
    if (started || !document.body) return;
    started = true;
    new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true, characterData: true });
    schedule();
  }
  if (hook()) start();
  else {
    // Hook the API client the moment the portal creates it, so the first lists it loads are seen too.
    var client;
    try {
      Object.defineProperty(window, 'FMTApi', {
        configurable: true, enumerable: true,
        get: function () { return client; },
        set: function (v) { client = v; try { if (hook()) start(); } catch (e) { /* never break the portal */ } },
      });
    } catch (e) {
      var tries = 0;
      (function wait() { if (hook()) { start(); return; } if (tries++ < 200) setTimeout(wait, 100); })();
    }
  }
})();
