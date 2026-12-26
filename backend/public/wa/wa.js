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
  window.WA = { api: api, el: el, $: $, when: when, state: state, views: views, refreshTeams: function () { return loadTeams(); } };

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
        $('login-error').textContent = 'This login cannot use the WhatsApp inbox. Ask an admin to give it the "WhatsApp inbox" right.';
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
  var VIEWS = ['chats', 'broadcasts', 'teams', 'automations', 'connect', 'templates'];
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
      $('reply').disabled = !open; $('composer').querySelector('button').disabled = !open;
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

  function renderMessages(list, quiet) {
    var box = $('messages');
    var atBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 40;
    box.textContent = '';
    list.forEach(function (m) {
      var li = el('li', 'msg ' + (m.type === 'note' ? 'note' : m.direction));
      li.appendChild(document.createTextNode(m.body || (m.template_name ? '[' + m.template_name + ']' : '[' + m.type + ']')));
      if (m.has_media) {
        var a = el('button', 'link', 'Open file');
        a.addEventListener('click', function () { openMedia(m.id); });
        li.appendChild(document.createElement('br')); li.appendChild(a);
      }
      var meta = el('span', 'meta');
      var who = m.type === 'note' ? 'Note for agents' : (m.direction === 'in' ? 'Customer'
        : (m.origin === 'phone' ? 'Phone app' : (m.sent_by || (m.event && m.event.indexOf('bot_') === 0 ? 'Bot' : (m.event === 'broadcast' ? 'Broadcast' : 'Automatic')))));
      if (m.origin === 'history') who += ' (copied from the phone app)';
      meta.appendChild(document.createTextNode(who + ' · ' + when(m.at) + (m.direction === 'out' && m.type !== 'note' ? ' · ' + m.status : '')));
      if (m.error) meta.appendChild(el('span', 'failed', ' · ' + m.error));
      li.appendChild(meta);
      box.appendChild(li);
    });
    if (!quiet || atBottom) box.scrollTop = box.scrollHeight;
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
  }
  $('stage-select').addEventListener('change', stageFields);

  $('stage-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target, label = $('stage-select').selectedOptions[0].textContent;
    if (!window.confirm('Send "' + label + '" to the customer on WhatsApp (and email/SMS where set up)?')) return;
    var body = { booking_id: Number(f.booking_id.value), stage: f.stage.value };
    if (!$('stage-reason').hidden) body.reason = f.reason.value.trim();
    if (!$('stage-date-row').hidden) body.expected_date = f.expected_date.value;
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
    var btn = ev.target.querySelector('button'); btn.disabled = true;
    api('POST', '/whatsapp/conversations/' + state.open + '/messages', { text: text })
      .then(function () { $('reply').value = ''; $('chat-error').textContent = ''; return loadChat(state.open, false); })
      .catch(function (e) { $('chat-error').textContent = e.message; })
      .then(function () { btn.disabled = false; loadList(); });
  });
  $('reply').addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) $('composer').requestSubmit();
  });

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

  function renderTemplates(res) {
    var sel = $('tpl-number'); sel.textContent = '';
    (res.numbers || []).forEach(function (n) { var o = el('option', '', 'Number #' + n.id + (n.tenant_id ? ' (partner ' + n.tenant_id + ')' : ' (platform)') + (n.verified ? '' : ' · not tested')); o.value = n.id; sel.appendChild(o); });
    if (!res.numbers || !res.numbers.length) sel.appendChild(el('option', '', 'No Meta WhatsApp number connected yet'));
    if (res.gateway_config_id) { sel.value = res.gateway_config_id; state.tplGateway = res.gateway_config_id; }
    $('tpl-submit').hidden = !(res.can_submit && res.gateway_config_id);
    $('tpl-sync').disabled = !res.gateway_config_id;
    var rows = $('tpl-rows'); rows.textContent = '';
    (res.templates || []).forEach(function (t) {
      var tr = el('tr');
      var stage = el('td'); stage.appendChild(el('strong', '', t.stage)); stage.appendChild(el('div', 'muted small', t.when)); tr.appendChild(stage);
      var body = el('td', 'body', t.body);
      if (t.buttons.length) body.appendChild(el('div', 'muted small', 'Buttons: ' + t.buttons.join(' · ')));
      if (t.problems.length) body.appendChild(el('div', 'error small', t.problems.join('; ')));
      tr.appendChild(body);
      tr.appendChild(el('td', '', t.category.toLowerCase() + '\n' + t.name));
      var st = el('td', 'st-' + t.status, t.status.replace('_', ' '));
      if (t.rejected_reason) st.appendChild(el('div', 'small', t.rejected_reason));
      tr.appendChild(st);
      rows.appendChild(tr);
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
