/*
 * WhatsApp inbox (wa.fyndmytrip.com). Plain JavaScript, no build step.
 * Talks to the same server's /api. Everything customers write is put on the
 * page with textContent, never as HTML.
 */
(function () {
  'use strict';

  var API = '/api';
  var TOKEN_KEY = 'wa_inbox_token';
  var POLL_MS = 10000;
  var state = { token: sessionStorage.getItem(TOKEN_KEY), me: null, open: null, list: [], agents: [], teams: [], canManage: false, pollTimer: null, captcha: null, captchaToken: null, tplGateway: null };
  var views = {}; // tab name -> loader, filled by wa-crm.js

  function $(id) { return document.getElementById(id); }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function when(iso) {
    if (!iso) return '';
    var d = new Date(iso), now = new Date();
    return d.toDateString() === now.toDateString()
      ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
      : d.toLocaleDateString([], { day: 'numeric', month: 'short' }) + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }

  function api(method, path, body) {
    var headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    var isForm = typeof FormData !== 'undefined' && body instanceof FormData; // file uploads
    if (body !== undefined && !isForm) headers['Content-Type'] = 'application/json';
    if (state.token) headers['Authorization'] = 'Bearer ' + state.token;
    return fetch(API + path, { method: method, headers: headers, body: body === undefined ? undefined : (isForm ? body : JSON.stringify(body)), credentials: 'omit' })
      .then(function (res) {
        return res.text().then(function (t) {
          var data = {};
          try { data = t ? JSON.parse(t) : {}; } catch (e) { data = { message: 'Unexpected answer from the server.' }; }
          if (res.status === 401 && path !== '/auth/login') { signedOut(); }
          if (!res.ok) { var err = new Error(data.message || ('Error ' + res.status)); err.status = res.status; err.data = data; throw err; }
          return data;
        });
      });
  }

  // Shared with wa-crm.js (Broadcasts, Teams, Number tabs).
  window.WA = { api: api, el: el, $: $, when: when, state: state, views: views, refreshTeams: function () { return loadTeams(); }, bubble: function (o) { return bubble(o); } };

  // ---------- WhatsApp-style message bubble (chat, template cards, broadcast preview) ----------
  // o: { dir: 'in'|'out', text, header: null|'IMAGE'|'DOCUMENT', image: url, fileName, buttons: [{type,text}], meta, onFile }
  var BTN_ICON = { URL: '\u2197', QUICK_REPLY: '\u21A9', PHONE_NUMBER: '\u260E', OTP: '\u2398' };
  function bubble(o) {
    var hasTpl = o.header || (o.buttons && o.buttons.length);
    var li = el('li', 'msg ' + (o.dir || 'out') + (hasTpl ? ' tpl' : ''));
    if (o.header === 'IMAGE' || o.image) {
      if (o.image) { var im = el('img', 'wa-thumb'); im.alt = 'Picture'; im.src = o.image; li.appendChild(im); }
      else li.appendChild(el('div', 'wa-head-img', 'Offer picture'));
    } else if (o.header === 'DOCUMENT') {
      var d = el('div', 'wa-doc'); d.appendChild(el('span', 'ic', 'PDF')); d.appendChild(el('span', 'nm', o.fileName || 'document.pdf'));
      if (o.onFile) { var b = el('button', 'secondary', 'Download'); b.type = 'button'; b.addEventListener('click', o.onFile); d.appendChild(b); }
      li.appendChild(d);
    }
    if (o.text) li.appendChild(el('div', 'text', o.text));
    if (o.meta) li.appendChild(o.meta);
    if (o.buttons && o.buttons.length) {
      var box = el('div', 'wa-btns');
      o.buttons.forEach(function (bt) { var r = el('div'); r.appendChild(el('span', 'ic', BTN_ICON[bt.type] || '\u21A9')); r.appendChild(document.createTextNode(bt.text)); box.appendChild(r); });
      li.appendChild(box);
    }
    return li;
  }
  function initials(name) {
    var p = String(name || '?').replace(/[^\p{L}\p{N} ]/gu, '').trim().split(/\s+/);
    return ((p[0] || '?').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase();
  }

  // ---------- sign in ----------
  // One login: outside the CRM frame this page sends people to the CRM's WhatsApp page.
  function showLogin() {
    if (!EMBED) { location.replace('/api/whatsapp/open'); return; }
    $('main').hidden = true; $('login').hidden = false;
    api('GET', '/bot-check').then(setupCaptcha).catch(function () {});
  }

  function setupCaptcha(cfg) {
    if (!cfg || !cfg.enabled || state.captcha) return;
    state.captcha = cfg;
    var s = document.createElement('script');
    s.src = cfg.script; s.async = true;
    s.onload = function () {
      var opts = { sitekey: cfg.site_key, callback: function (t) { state.captchaToken = t; } };
      var box = $('captcha');
      if (cfg.provider === 'turnstile' && window.turnstile) window.turnstile.render(box, opts);
      if (cfg.provider === 'recaptcha' && window.grecaptcha) window.grecaptcha.ready(function () { window.grecaptcha.render(box, opts); });
      if (cfg.provider === 'hcaptcha' && window.hcaptcha) window.hcaptcha.render(box, opts);
    };
    document.head.appendChild(s);
  }

  $('login-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target, body = { email: f.email.value.trim(), password: f.password.value };
    if (f.two_factor_code.value.trim()) body.two_factor_code = f.two_factor_code.value.trim();
    if (state.captchaToken) body.captcha_token = state.captchaToken;
    $('login-error').textContent = '';
    api('POST', '/auth/login', body).then(function (data) {
      if (!data.token) throw new Error(data.message || 'Sign-in failed.');
      state.token = data.token; sessionStorage.setItem(TOKEN_KEY, data.token);
      f.password.value = ''; f.two_factor_code.value = '';
      start();
    }).catch(function (e) {
      if (e.data && e.data.two_factor_required) { $('otp-row').hidden = false; f.two_factor_code.focus(); }
      $('login-error').textContent = (e.data && e.data.errors && Object.values(e.data.errors)[0] && Object.values(e.data.errors)[0][0]) || e.message;
      if (state.captcha) { state.captchaToken = null; try { (window.turnstile || window.hcaptcha || window.grecaptcha).reset(); } catch (x) {} }
    });
  });

  $('logout').addEventListener('click', function () {
    api('POST', '/auth/logout').catch(function () {}).then(signedOut);
  });

  function signedOut() {
    if (EMBED && state.token) rejectedToken = state.token; // the CRM's login has ended: don't take it again
    state.token = null; sessionStorage.removeItem(TOKEN_KEY);
    clearInterval(state.pollTimer);
    if (EMBED) { askParentForLogin(); return; }
    showLogin();
  }

  // ---------- inside the CRM (one login) ----------
  // /api/whatsapp/embed serves this page for the CRM's WhatsApp menu, with
  // data-embed and the CRM sites allowed to show it (data-parents). The CRM
  // page sends its own sign-in token by postMessage, so there is no second
  // login. Messages from any other site are ignored.
  var EMBED = document.documentElement.getAttribute('data-embed') === '1';
  var PARENTS = (document.documentElement.getAttribute('data-parents') || '').split(' ').filter(Boolean);
  var rejectedToken = null;
  var embedStarted = false;
  var parentOrigin = null; // the CRM site that signed this page in
  // Opens a CRM page (a booking, this person's bookings) in the CRM around this page.
  function openInCrm(path) {
    if (EMBED && parentOrigin) window.parent.postMessage({ type: 'fmt-wa-open', path: path }, parentOrigin);
  }
  function askParentForLogin() {
    $('login').hidden = true; $('main').hidden = true;
    $('embed-wait').hidden = false;
    $('embed-wait').textContent = rejectedToken ? 'Your CRM sign-in has ended. Sign in to the CRM again to see WhatsApp.' : 'Opening WhatsApp…';
    if (window.parent !== window) window.parent.postMessage({ type: 'fmt-wa-ready' }, '*'); // carries nothing; the answer is checked below
  }
  if (EMBED) {
    document.documentElement.classList.add('embedded');
    window.addEventListener('message', function (ev) {
      if (ev.source !== window.parent || PARENTS.indexOf(ev.origin) === -1) return;
      var d = ev.data || {};
      if (d.type !== 'fmt-wa-token' || typeof d.token !== 'string' || d.token.length < 20 || d.token.length > 400) return;
      if ((embedStarted && state.token === d.token) || rejectedToken === d.token) return;
      embedStarted = true;
      parentOrigin = ev.origin;
      if (typeof d.search === 'string' && /^[\w +@.-]{1,60}$/.test(d.search)) $('search').value = d.search;
      state.token = d.token; // kept in memory only: the CRM hands it over each time
      $('embed-wait').hidden = true;
      start();
    });
  }

  function start() {
    api('GET', '/auth/me').then(function (me) {
      state.me = me.user || me.data || me;
      $('me').textContent = state.me.name || state.me.email || '';
      $('login').hidden = true; $('main').hidden = false;
      return api('GET', '/whatsapp/agents');
    }).then(function (a) {
      state.agents = a.data || [];
      return loadTeams();
    }).then(function () {
      loadList();
      clearInterval(state.pollTimer);
      state.pollTimer = setInterval(function () { if (!document.hidden) { loadList(); if (state.open) loadChat(state.open, true); } }, POLL_MS);
    }).catch(function (e) {
      if (e.data && e.data.two_factor_setup_required) {
        $('login').hidden = false; $('main').hidden = true;
        $('login-error').textContent = 'Turn on two-factor login in the back office (Login security) first, then sign in here.';
      } else if (e.status === 403) {
        $('login').hidden = false; $('main').hidden = true;
        $('login-error').textContent = e.data && e.data.addon_required
          ? 'WhatsApp is an extra service for your account. Ask us to switch it on, then you can link your own WhatsApp number here.'
          : 'This login cannot use the WhatsApp inbox. Ask an admin to give it the "WhatsApp inbox" right.';
      } else if (e.status !== 401) {
        $('login-error').textContent = e.message;
      }
    });
  }

  function loadTeams() {
    return api('GET', '/whatsapp/teams').then(function (t) {
      state.teams = t.data || [];
      state.canManage = !!t.can_manage;
      document.querySelectorAll('.manager-only').forEach(function (x) { x.hidden = !state.canManage; });
      var f = $('filter-team'), keep = f.value; f.textContent = '';
      var all = el('option', '', 'All teams'); all.value = ''; f.appendChild(all);
      state.teams.forEach(function (tm) { var o = el('option', '', tm.name); o.value = tm.id; f.appendChild(o); });
      f.value = keep; f.hidden = !state.teams.length;
    }).catch(function () {});
  }

  // ---------- tabs ----------
  var VIEWS = ['chats', 'broadcasts', 'teams', 'automations', 'connect', 'templates', 'settings'];
  views.templates = function () { loadTemplates(); };
  Array.prototype.forEach.call(document.querySelectorAll('.tab'), function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.tab').forEach(function (x) { x.classList.toggle('active', x === b); });
      VIEWS.forEach(function (v) { $(v).hidden = b.dataset.view !== v; });
      if (views[b.dataset.view]) views[b.dataset.view]();
    });
  });

  // ---------- chat list ----------
  var searchTimer;
  $('filter').addEventListener('change', loadList);
  $('filter-team').addEventListener('change', loadList);
  $('filter-type').addEventListener('change', loadList);
  $('search').addEventListener('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(loadList, 350); });

  function loadList() {
    var qs = '?status=' + encodeURIComponent($('filter').value) + '&q=' + encodeURIComponent($('search').value.trim())
      + ($('filter-team').value ? '&team_id=' + encodeURIComponent($('filter-team').value) : '')
      + ($('filter-type').value ? '&contact_type=' + encodeURIComponent($('filter-type').value) : '');
    return api('GET', '/whatsapp/conversations' + qs).then(function (res) {
      state.list = res.data || [];
      var c = res.counts || {};
      $('counts').textContent = (c.waiting_agent || 0) + ' waiting · ' + (c.unread || 0) + ' unread · ' + (c.mine || 0) + ' mine';
      var ul = $('conversations'); ul.textContent = '';
      if (!state.list.length) ul.appendChild(el('li', 'muted', 'No chats here yet.'));
      state.list.forEach(function (cv) {
        var li = el('li', state.open === cv.id ? 'active' : '');
        li.appendChild(el('span', 'avatar' + (cv.status === 'waiting_agent' ? ' wait' : (cv.contact_type === 'agent' ? ' agent' : '')), initials(cv.name || cv.number)));
        var who = el('span', 'who', cv.name || cv.number);
        if (cv.status === 'waiting_agent') who.appendChild(el('span', 'tag wait', 'waiting'));
        if (cv.status === 'closed') who.appendChild(el('span', 'tag', 'closed'));
        if (cv.bot_active && cv.status !== 'closed') who.appendChild(el('span', 'tag', 'bot'));
        if (cv.contact_type === 'agent') who.appendChild(el('span', 'tag agent', 'agent'));
        var right = el('span', 'when', when(cv.last_message_at));
        if (cv.unread) { right.appendChild(document.createTextNode(' ')); right.appendChild(el('span', 'badge', String(cv.unread))); }
        li.appendChild(who); li.appendChild(right);
        li.appendChild(el('span', 'preview', (cv.assigned_to && cv.assigned_to.name ? cv.assigned_to.name + ': ' : '') + (cv.preview || '')));
        li.addEventListener('click', function () { openChat(cv.id); });
        ul.appendChild(li);
      });
    }).catch(function (e) { $('counts').textContent = e.message; });
  }

  // ---------- one chat ----------
  function openChat(id) {
    state.open = id; $('chats').classList.add('open');
    $('empty').hidden = true; $('chat').hidden = false; $('chat-error').textContent = '';
    loadChat(id, false).then(function () { api('POST', '/whatsapp/conversations/' + id + '/read').then(loadList).catch(function () {}); });
  }

  $('back').addEventListener('click', function () { $('chats').classList.remove('open'); state.open = null; });

  function loadChat(id, quiet) {
    return api('GET', '/whatsapp/conversations/' + id).then(function (res) {
      if (state.open !== id) return;
      var cv = res.conversation;
      state.conv = cv;
      $('chat-name').textContent = cv.name || cv.number;
      $('chat-number').textContent = cv.number + (cv.opted_out ? ' · offers stopped (STOP)' : '');
      renderAssign(cv);
      renderTeam(cv);
      $('offers').checked = !!cv.offers_ok; $('offers').disabled = !!cv.opted_out;
      $('bot-toggle').textContent = cv.bot_active ? 'Take over from bot' : 'Hand back to bot';
      $('close-toggle').textContent = cv.status === 'closed' ? 'Reopen' : 'Close chat';
      renderMessages(res.messages || [], quiet);
      renderBookings(res.bookings || [], res.stages || []);
      if (!quiet) loadTimeline(id);
      var open = cv.window_open;
      $('reply').disabled = !open; $('composer').querySelector('button[type=submit]').disabled = !open; $('attach-btn').disabled = !open;
      var note = $('window-note'); note.textContent = '';
      if (!open) {
        note.hidden = false;
        note.appendChild(el('span', '', 'The customer last wrote over 24 hours ago, so WhatsApp only allows an approved message. Send the follow-up; you can write freely once they reply.'));
        var b = el('button', 'secondary', 'Send follow-up');
        b.addEventListener('click', function () { sendFollowUp(cv); });
        note.appendChild(b);
      } else {
        note.hidden = true;
      }
    }).catch(function (e) { if (!quiet) $('chat-error').textContent = e.message; });
  }

  function renderAssign(cv) {
    var s = $('assign'); s.textContent = '';
    var none = el('option', '', 'Not assigned'); none.value = ''; s.appendChild(none);
    state.agents.forEach(function (a) { var o = el('option', '', a.name); o.value = a.id; s.appendChild(o); });
    s.value = cv.assigned_to ? String(cv.assigned_to.id) : '';
  }

  function renderTeam(cv) {
    var s = $('team'); s.textContent = '';
    var none = el('option', '', 'No team'); none.value = ''; s.appendChild(none);
    state.teams.forEach(function (t) { var o = el('option', '', t.name); o.value = t.id; s.appendChild(o); });
    s.value = cv.team_id ? String(cv.team_id) : '';
    s.hidden = !state.teams.length;
  }

  // Who the chat is with, and everything that happened with them.
  function loadTimeline(id) {
    api('GET', '/whatsapp/conversations/' + id + '/timeline').then(function (t) {
      if (state.open !== id) return;
      var c = t.contact || {}, s = t.summary || {}, box = $('contact'); box.textContent = '';
      var kind = c.type === 'agent' ? 'Agent' + (c.agent_company ? ' · ' + c.agent_company : '') : (c.is_guest ? 'Traveller (no login yet)' : 'Traveller');
      box.appendChild(el('strong', '', c.name || 'Unknown'));
      box.appendChild(el('div', 'muted small', kind + (c.customer_since ? ' · since ' + c.customer_since : '')));
      box.appendChild(el('div', 'small', (s.bookings || 0) + ' bookings · ' + (s.enquiries || 0) + ' enquiries · ' + (s.messages || 0) + ' messages'));
      if (EMBED && c.search_phone && s.bookings) {
        var all = el('button', 'link small', 'All their bookings in the CRM');
        all.addEventListener('click', function () { openInCrm('/bookings-desk?range=last_365&search=' + encodeURIComponent(c.search_phone)); });
        box.appendChild(all);
      }
      var ol = $('timeline'); ol.textContent = '';
      (t.items || []).forEach(function (i) {
        var li = el('li', 'tl-' + i.kind);
        li.appendChild(el('span', 'muted small', when(i.at) + ' · '));
        li.appendChild(el('span', '', i.title));
        if (i.detail) li.appendChild(el('div', 'muted small', i.detail));
        ol.appendChild(li);
      });
      if (!(t.items || []).length) ol.appendChild(el('li', 'muted', 'Nothing yet.'));
    }).catch(function () {});
  }

  var thumbs = {}; // message id -> blob url of its picture
  function renderMessages(list, quiet) {
    var box = $('messages');
    var atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 40;
    box.textContent = '';
    var lastDay = '';
    list.forEach(function (m) {
      var day = m.at ? new Date(m.at).toDateString() : '';
      if (day && day !== lastDay) {
        lastDay = day;
        var dd = new Date(m.at), today = new Date().toDateString(), yest = new Date(Date.now() - 864e5).toDateString();
        box.appendChild(el('li', 'day-sep', day === today ? 'Today' : (day === yest ? 'Yesterday' : dd.toLocaleDateString([], { day: 'numeric', month: 'long', year: 'numeric' }))));
      }
      var meta = el('span', 'meta');
      var who = m.type === 'note' ? 'Note for agents' : (m.direction === 'in' ? '' : (m.origin === 'phone' ? 'Phone app' : (m.sent_by || (m.event && m.event.indexOf('bot_') === 0 ? 'Bot' : (m.event === 'broadcast' ? 'Broadcast' : 'Automatic')))));
      if (m.origin === 'history') who += ' (copied from the phone app)';
      var tick = m.direction === 'out' && m.type !== 'note' ? ({ read: ' \u2713\u2713 read', delivered: ' \u2713\u2713', sent: ' \u2713', failed: ' failed' }[m.status] || ' ' + m.status) : '';
      meta.appendChild(document.createTextNode((who ? who + ' \u00b7 ' : '') + when(m.at) + tick));
      if (m.error) meta.appendChild(el('span', 'failed', ' \u00b7 ' + m.error));
      if (m.type === 'note') { var n = el('li', 'msg note'); n.appendChild(el('div', 'text', m.body)); n.appendChild(meta); box.appendChild(n); return; }

      var isImage = m.has_media && /^image\//.test(m.media_mime || '');
      var isFile = m.has_media && !isImage;
      var tpl = m.template || {};
      var text = m.body || (m.template_name ? '' : '[' + m.type + ']');
      var fileName = null;
      if (isFile && /^\[([^\]]+)\]\s?/.test(text)) { fileName = text.match(/^\[([^\]]+)\]/)[1]; text = text.replace(/^\[[^\]]+\]\s?/, ''); }
      var li = bubble({
        dir: m.direction, text: text, meta: meta,
        header: isImage ? null : (isFile ? 'DOCUMENT' : (tpl.header === 'IMAGE' ? 'IMAGE' : null)),
        fileName: fileName || (isFile ? 'file' + ((m.media_mime || '').indexOf('pdf') > 0 ? '.pdf' : '') : null),
        buttons: tpl.buttons || [],
        onFile: isFile ? function () { openMedia(m.id); } : null,
      });
      if (isImage) {
        var im = el('img', 'wa-thumb'); im.alt = 'Picture';
        li.insertBefore(im, li.firstChild);
        im.addEventListener('click', function () { openMedia(m.id); });
        if (thumbs[m.id]) im.src = thumbs[m.id]; else loadThumb(m.id, im);
      }
      box.appendChild(li);
    });
    if (!quiet || atBottom) box.scrollTop = box.scrollHeight;
  }

  function loadThumb(id, img) {
    fetch(API + '/whatsapp/conversations/' + state.open + '/messages/' + id + '/media', { headers: { 'Authorization': 'Bearer ' + state.token } })
      .then(function (r) { if (!r.ok) throw new Error(); return r.blob(); })
      .then(function (b) { thumbs[id] = URL.createObjectURL(b); img.src = thumbs[id]; })
      .catch(function () { img.replaceWith(el('div', 'muted small', 'Picture (could not be loaded)')); });
  }

  function renderBookings(bookings, stages) {
    var ul = $('bookings'); ul.textContent = '';
    if (!bookings.length) ul.appendChild(el('li', 'muted', 'No bookings made with this number.'));
    var sel = $('stage-booking'); sel.textContent = '';
    bookings.forEach(function (b) {
      var li = el('li');
      li.appendChild(el('strong', '', b.code));
      li.appendChild(document.createTextNode(' · ' + b.module + ' · ' + b.status));
      li.appendChild(el('div', 'muted', b.trip + (b.travel_date ? ' · ' + b.travel_date : '') + ' · ' + b.amount));
      if (EMBED) {
        var open = el('button', 'link small', 'Open booking and payments');
        open.addEventListener('click', function () { openInCrm('/bookings-desk?range=last_365&search=' + encodeURIComponent(b.code) + '&open=' + Number(b.id)); });
        li.appendChild(open);
      }
      if (b.status === 'held') {
        var pay = el('button', 'link small', 'Send payment link');
        pay.addEventListener('click', function () { sendPayLink(b); });
        li.appendChild(pay);
      }
      if (TICKET_MODULES.indexOf(b.module) >= 0 && (b.status === 'ticketed' || b.status === 'confirmed')) {
        var t = el('button', 'link small', 'Send ticket in chat');
        t.addEventListener('click', function () { sendTicket(b); });
        li.appendChild(t);
      }
      ul.appendChild(li);
      var o = el('option', '', b.code + ' (' + b.module + ')'); o.value = b.id; o.dataset.module = b.module; sel.appendChild(o);
    });
    var st = $('stage-select');
    if (!st.options.length) stages.forEach(function (s) { var o = el('option', '', s.label); o.value = s.key; st.appendChild(o); });
    $('stage-form').hidden = !bookings.length;
    stageFields();
  }

  function stageFields() {
    var v = $('stage-select').value;
    $('stage-reason').hidden = v !== 'visa_documents_needed';
    $('stage-date-row').hidden = v !== 'visa_submitted';
    $('stage-driver-row').hidden = v !== 'cab_driver_assigned';
    $('stage-timing').hidden = v !== 'flight_schedule_changed';
  }
  $('stage-select').addEventListener('change', stageFields);

  $('stage-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target, label = $('stage-select').selectedOptions[0].textContent;
    if (!window.confirm('Send "' + label + '" to the customer on WhatsApp (and email/SMS where set up)?')) return;
    var body = { booking_id: Number(f.booking_id.value), stage: f.stage.value };
    if (!$('stage-reason').hidden) body.reason = f.reason.value.trim();
    if (!$('stage-date-row').hidden) body.expected_date = f.expected_date.value;
    if (!$('stage-driver-row').hidden) { body.driver_name = f.driver_name.value.trim(); body.driver_phone = f.driver_phone.value.trim(); body.vehicle_number = f.vehicle_number.value.trim(); }
    if (!$('stage-timing').hidden) body.new_timing = f.new_timing.value.trim();
    api('POST', '/whatsapp/conversations/' + state.open + '/stage', body)
      .then(function (r) { $('chat-error').textContent = r.message; loadChat(state.open, true); })
      .catch(function (e) { $('chat-error').textContent = e.message; });
  });

  var TICKET_MODULES = ['flight', 'hotel', 'bus', 'cab', 'cruise', 'activity', 'insurance'];

  // A secure link to the payment gateway's page; card details are never asked for in the chat.
  function sendPayLink(b) {
    if (!window.confirm('Send a secure payment link for ' + b.code + ' to this chat?')) return;
    api('POST', '/whatsapp/conversations/' + state.open + '/pay-link', { booking_id: b.id })
      .then(function (r) { $('chat-error').textContent = r.message; loadChat(state.open, false); })
      .catch(function (e) { $('chat-error').textContent = e.message; });
  }

  function sendTicket(b) {
    if (!window.confirm('Send the ticket, voucher or policy for ' + b.code + ' to this chat as a PDF?')) return;
    api('POST', '/whatsapp/conversations/' + state.open + '/ticket', { booking_id: b.id })
      .then(function (r) { $('chat-error').textContent = r.message; loadChat(state.open, false); })
      .catch(function (e) { $('chat-error').textContent = e.message; });
  }

  $('suggest').addEventListener('click', function () {
    var btn = this; btn.disabled = true; $('chat-error').textContent = 'Drafting…';
    api('POST', '/whatsapp/conversations/' + state.open + '/suggest', {})
      .then(function (r) { $('reply').value = r.draft || ''; $('chat-error').textContent = r.draft ? 'Check and edit the draft, then press Send.' : 'No draft this time.'; $('reply').focus(); })
      .catch(function (e) { $('chat-error').textContent = e.message; })
      .then(function () { btn.disabled = false; });
  });

  function openMedia(messageId) {
    fetch(API + '/whatsapp/conversations/' + state.open + '/messages/' + messageId + '/media', { headers: { 'Authorization': 'Bearer ' + state.token } })
      .then(function (r) { if (!r.ok) return r.json().then(function (d) { throw new Error(d.message || 'Could not open the file.'); }); return r.blob(); })
      .then(function (blob) { var url = URL.createObjectURL(blob); window.open(url, '_blank', 'noopener'); setTimeout(function () { URL.revokeObjectURL(url); }, 60000); })
      .catch(function (e) { $('chat-error').textContent = e.message; });
  }

  $('composer').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var text = $('reply').value.trim();
    if (!text || !state.open) return;
    var btn = ev.target.querySelector('button[type=submit]'); btn.disabled = true;
    api('POST', '/whatsapp/conversations/' + state.open + '/messages', { text: text })
      .then(function () { $('reply').value = ''; $('reply').style.height = ''; $('chat-error').textContent = ''; return loadChat(state.open, false); })
      .catch(function (e) { $('chat-error').textContent = e.message; })
      .then(function () { btn.disabled = false; loadList(); });
  });
  $('reply').addEventListener('keydown', function (ev) {
    // Enter sends; Shift+Enter makes a new line (as in WhatsApp Web).
    if (ev.key === 'Enter' && !ev.shiftKey) { ev.preventDefault(); $('composer').requestSubmit(); }
  });
  $('reply').addEventListener('input', function () { this.style.height = 'auto'; this.style.height = Math.min(this.scrollHeight, 160) + 'px'; });

  // Pictures and PDFs: chosen, previewed, then sent with an optional caption.
  var pending = null;
  $('attach-btn').addEventListener('click', function () { $('attach-file').click(); });
  $('attach-file').addEventListener('change', function () {
    var f = this.files[0]; this.value = '';
    if (!f) return;
    if (!/^(image\/(jpeg|png)|application\/pdf)$/.test(f.type)) { $('chat-error').textContent = 'Send a JPG or PNG picture, or a PDF.'; return; }
    if (f.size > (f.type === 'application/pdf' ? 10 : 5) * 1024 * 1024) { $('chat-error').textContent = f.type === 'application/pdf' ? 'PDFs can be up to 10 MB.' : 'Pictures can be up to 5 MB.'; return; }
    pending = f;
    $('attach-name').textContent = f.name;
    var th = $('attach-thumb');
    if (/^image\//.test(f.type)) { th.src = URL.createObjectURL(f); th.hidden = false; } else { th.hidden = true; }
    $('attach-caption').value = $('reply').value.trim(); $('attach-bar').hidden = false; $('attach-caption').focus();
  });
  $('attach-cancel').addEventListener('click', function () { pending = null; $('attach-bar').hidden = true; });
  $('attach-send').addEventListener('click', function () {
    if (!pending || !state.open) return;
    var btn = this; btn.disabled = true; $('chat-error').textContent = 'Sending the file…';
    var fd = new FormData(); fd.append('file', pending); if ($('attach-caption').value.trim()) fd.append('caption', $('attach-caption').value.trim());
    api('POST', '/whatsapp/conversations/' + state.open + '/attachments', fd)
      .then(function () { pending = null; $('attach-bar').hidden = true; $('chat-error').textContent = ''; if ($('attach-caption').value.trim() === $('reply').value.trim()) $('reply').value = ''; return loadChat(state.open, false); })
      .catch(function (e) { $('chat-error').textContent = (e.data && e.data.errors && Object.values(e.data.errors)[0][0]) || e.message; })
      .then(function () { btn.disabled = false; loadList(); });
  });

  // Saved replies: pick one, it goes in the box to check and edit.
  var replies = null;
  function showReplies() {
    var pop = $('qr-pop'); pop.textContent = '';
    (replies || []).forEach(function (r) {
      var b = el('button'); b.type = 'button'; b.appendChild(el('b', '', r.title)); b.appendChild(el('span', '', r.text));
      b.addEventListener('click', function () { $('reply').value = r.text; pop.hidden = true; $('reply').focus(); $('reply').dispatchEvent(new Event('input')); });
      pop.appendChild(b);
    });
    if (!(replies || []).length) pop.appendChild(el('p', 'muted small', 'No saved replies yet. A manager adds them in Settings.'));
    pop.hidden = false;
  }
  $('qr-btn').addEventListener('click', function () {
    if (!$('qr-pop').hidden) { $('qr-pop').hidden = true; return; }
    if (replies) { showReplies(); return; }
    api('GET', '/whatsapp/quick-replies').then(function (r) { replies = r.data || []; showReplies(); }).catch(function (e) { $('chat-error').textContent = e.message; });
  });
  document.addEventListener('click', function (ev) { if (!ev.target.closest('#qr-pop') && ev.target.id !== 'qr-btn') $('qr-pop').hidden = true; });
  window.WA.resetReplies = function () { replies = null; };

  function sendFollowUp(cv) {
    if (!window.confirm('Send the approved follow-up message to ' + (cv.name || cv.number) + '?')) return;
    api('POST', '/whatsapp/conversations/' + cv.id + '/follow-up', cv.booking_id ? { booking_id: cv.booking_id } : {})
      .then(function (r) { $('chat-error').textContent = r.message; loadChat(cv.id, true); })
      .catch(function (e) { $('chat-error').textContent = e.message; });
  }

  function patch(body) {
    return api('PATCH', '/whatsapp/conversations/' + state.open, body)
      .then(function () { loadChat(state.open, true); loadList(); })
      .catch(function (e) { $('chat-error').textContent = e.message; });
  }
  $('assign').addEventListener('change', function () { patch({ assigned_to_user_id: this.value ? Number(this.value) : null }); });
  $('team').addEventListener('change', function () { patch({ team_id: this.value ? Number(this.value) : null }); });
  $('offers').addEventListener('change', function () {
    var on = this.checked;
    if (on && !window.confirm('Only tick this if the customer told you they want offers on WhatsApp. Continue?')) { this.checked = false; return; }
    patch({ marketing_opt_in: on });
  });
  $('bot-toggle').addEventListener('click', function () { patch({ bot_active: !state.conv.bot_active, status: state.conv.bot_active ? 'open' : state.conv.status }); });
  $('close-toggle').addEventListener('click', function () { patch({ status: state.conv.status === 'closed' ? 'open' : 'closed' }); });

  // ---------- templates ----------
  function loadTemplates() {
    var qs = state.tplGateway ? '?gateway_config_id=' + state.tplGateway : '';
    api('GET', '/whatsapp/templates' + qs).then(renderTemplates).catch(function (e) { $('tpl-msg').textContent = e.message; });
  }

  var tplStage = '';
  var tplLast = null;
  var STATUS_WORDS = { approved: 'Approved', pending: 'With Meta', rejected: 'Not approved', not_submitted: 'Not sent yet', paused: 'Paused', disabled: 'Disabled' };
  function renderTemplates(res) {
    tplLast = res;
    var sel = $('tpl-number'); sel.textContent = '';
    (res.numbers || []).forEach(function (n) { var o = el('option', '', 'Number #' + n.id + (n.tenant_id ? ' (partner ' + n.tenant_id + ')' : ' (platform)') + (n.verified ? '' : ' \u00b7 not tested')); o.value = n.id; sel.appendChild(o); });
    if (!res.numbers || !res.numbers.length) sel.appendChild(el('option', '', 'No Meta WhatsApp number connected yet'));
    if (res.gateway_config_id) { sel.value = res.gateway_config_id; state.tplGateway = res.gateway_config_id; }
    $('tpl-submit').hidden = !(res.can_submit && res.gateway_config_id);
    $('tpl-sync').disabled = !res.gateway_config_id;
    var list = res.templates || [];
    var stages = [];
    list.forEach(function (t) { if (t.stage && stages.indexOf(t.stage) < 0) stages.push(t.stage); });
    var counts = {}; list.forEach(function (t) { counts[t.status] = (counts[t.status] || 0) + 1; });
    $('tpl-msg').textContent = list.length + ' messages \u00b7 ' + (counts.approved || 0) + ' approved \u00b7 ' + (counts.pending || 0) + ' with Meta \u00b7 ' + (counts.not_submitted || 0) + ' not sent yet' + (counts.rejected ? ' \u00b7 ' + counts.rejected + ' not approved' : '');
    var chips = $('tpl-chips'); chips.textContent = '';
    ['', ...stages].forEach(function (st) {
      var c = el('button', 'chip' + (tplStage === st ? ' on' : ''), st || 'All'); c.type = 'button';
      c.addEventListener('click', function () { tplStage = st; renderTemplates(tplLast); });
      chips.appendChild(c);
    });
    var grid = $('tpl-grid'); grid.textContent = '';
    list.filter(function (t) { return !tplStage || t.stage === tplStage; }).forEach(function (t) {
      var card = el('article', 'tpl-card');
      var h = el('header');
      h.appendChild(el('h3', '', t.when || t.name));
      h.appendChild(el('div', 'when', t.stage));
      var row = el('div', 'row');
      row.appendChild(el('span', 'pill ' + t.category.toLowerCase(), t.category === 'MARKETING' ? 'Offer' : (t.category === 'UTILITY' ? 'Update' : 'Code')));
      row.appendChild(el('span', 'pill st-' + t.status, STATUS_WORDS[t.status] || t.status));
      h.appendChild(row);
      card.appendChild(h);
      var phone = el('ol', 'phone messages');
      phone.style.listStyle = 'none'; phone.style.margin = '0';
      phone.appendChild(bubble({ dir: 'in', header: t.header, fileName: t.header === 'DOCUMENT' ? 'FMTFL27011201-eticket.pdf' : null, text: t.sample || t.body, buttons: t.button_kinds || [] }));
      card.appendChild(phone);
      var f = el('footer', '', t.name);
      if (t.rejected_reason) f.appendChild(el('div', 'error small', 'Meta: ' + t.rejected_reason));
      if (t.problems && t.problems.length) f.appendChild(el('div', 'error small', t.problems.join('; ')));
      card.appendChild(f);
      grid.appendChild(card);
    });
  }

  $('tpl-number').addEventListener('change', function () { state.tplGateway = Number(this.value) || null; loadTemplates(); });
  $('tpl-sync').addEventListener('click', function () {
    api('POST', '/whatsapp/templates/sync', { gateway_config_id: state.tplGateway })
      .then(function (r) { $('tpl-msg').textContent = r.changed + ' changed.'; loadTemplates(); })
      .catch(function (e) { $('tpl-msg').textContent = e.message; });
  });
  $('tpl-submit').addEventListener('click', function () {
    if (!window.confirm('Send all templates that are not approved yet to Meta for approval? Meta reviews each one; an approved name cannot be changed later.')) return;
    api('POST', '/whatsapp/templates/submit', { gateway_config_id: state.tplGateway, confirm: true })
      .then(function (r) { var bad = r.results.filter(function (x) { return !x.ok; }); $('tpl-msg').textContent = (r.results.length - bad.length) + ' sent or already there' + (bad.length ? '; problems: ' + bad.map(function (x) { return x.name + ' (' + x.message + ')'; }).join(', ') : '.'); loadTemplates(); })
      .catch(function (e) { $('tpl-msg').textContent = e.message; });
  });

  // ---------- go ----------
  if (EMBED) askParentForLogin();
  else showLogin();
})();
