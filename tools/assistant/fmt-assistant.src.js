/*
 * FyndMyTrip travel assistant: the chat window on the public website.
 *
 * Source of /fmt-assistant.js (built into frontend/ by
 * tools/assistant/patch_assistant.py, copied into storefront/js/ too).
 * Plain browser JavaScript, no build step, no outside libraries.
 *
 * Talks to the API (backend AssistantConversationController):
 *   GET  /assistant/config               on or off, brand name, languages
 *   POST /assistant/messages             { conversation_id, message, language, channel: 'web' }
 *   GET  /assistant/conversations/{id}   earlier messages and staff replies
 *
 * On the React site it appears on public pages only (where the site's old
 * built-in chat button is drawn, which it hides); no change to the site
 * bundle is needed. On the template storefront it appears on every page.
 *
 * API client: the portal's own axios instance (window.FMTApi: sign-in token,
 * X-Storefront-Host and the bot-check pass already attached) when present,
 * otherwise fetch() to window.FMT_CONFIG.apiBase with the same headers.
 *
 *   FMTAssistant.mount(element)   draws the button + window inside element
 *   FMTAssistant.unmount()
 *   FMTAssistant.open(text?)      opens the window (and sends text, if given)
 */
(function () {
  'use strict';
  if (window.FMTAssistant) return;

  var STORE = 'fmt:assistant:' + location.hostname;
  var LANGS = [['', 'Auto'], ['en', 'English'], ['hi', 'हिन्दी'], ['ta', 'தமிழ்'], ['te', 'తెలుగు'], ['kn', 'ಕನ್ನಡ'], ['ml', 'മലയാളം'], ['bn', 'বাংলা'], ['mr', 'मराठी'], ['gu', 'ગુજરાતી']];
  var root = null, els = {}, state = load(), cfg = null, busy = false, pollTimer = null, lastId = 0;

  // ---- storage -------------------------------------------------------------
  function load() {
    try { return JSON.parse(localStorage.getItem(STORE) || '{}') || {}; } catch (e) { return {}; }
  }
  function save() {
    try { localStorage.setItem(STORE, JSON.stringify({ id: state.id || null, lang: state.lang || '', at: Date.now() })); } catch (e) { /* private mode */ }
  }

  // ---- API -----------------------------------------------------------------
  function apiBase() {
    var c = window.FMT_CONFIG || {};
    return String(c.apiBase || 'https://api.fyndmytrip.com/api').replace(/\/$/, '');
  }
  function request(method, path, body) {
    if (window.FMTApi && window.FMTApi.request) {
      return window.FMTApi.request({ method: method, url: path, data: body }).then(function (r) { return r.data; });
    }
    var headers = { Accept: 'application/json', 'X-Storefront-Host': location.hostname };
    if (body) headers['Content-Type'] = 'application/json';
    try { Object.assign(headers, window.FMTBot ? window.FMTBot.headers() : {}); } catch (e) { /* no bot check */ }
    // Storefront templates keep the sign-in token in sessionStorage ('fmt:token').
    try { var t = JSON.parse(sessionStorage.getItem('fmt:token') || 'null'); if (t) headers.Authorization = 'Bearer ' + t; } catch (e) { /* none */ }
    return fetch(apiBase() + path, { method: method, headers: headers, body: body ? JSON.stringify(body) : undefined, credentials: 'omit' })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (j) {
          if (!r.ok) { var e = new Error(j.message || ('HTTP ' + r.status)); e.status = r.status; e.body = j; throw e; }
          return j;
        });
      });
  }

  // ---- helpers ---------------------------------------------------------------
  function h(tag, attrs, kids) {
    var e = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') e.textContent = attrs[k];
      else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), attrs[k]);
      else e.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { if (c) e.appendChild(c); });
    return e;
  }
  // Only links on this site (a path) or https links to this site's own host are followed.
  function safeUrl(u) {
    u = String(u || '');
    if (/^\/(?!\/)/.test(u)) return u;
    try { var p = new URL(u); return p.protocol === 'https:' && p.hostname === location.hostname ? p.pathname + p.search : null; } catch (e) { return null; }
  }
  function go(path) {
    // In the React site, move without reloading; elsewhere a normal visit.
    if (window.FMTApi && window.history && window.history.pushState) {
      window.history.pushState({}, '', path);
      window.dispatchEvent(new PopStateEvent('popstate'));
      if (window.innerWidth < 640) toggle(false);
    } else {
      location.assign(path);
    }
  }

  // ---- drawing ----------------------------------------------------------------
  function addMessage(role, text, actions) {
    var who = role === 'user' ? 'me' : role === 'staff' ? 'staff' : 'bot';
    var bubble = h('div', { class: 'fmt-ai-msg fmt-ai-' + who });
    if (role === 'staff') bubble.appendChild(h('div', { class: 'fmt-ai-who', text: 'Our team' }));
    bubble.appendChild(h('div', { class: 'fmt-ai-text', text: text }));
    (actions || []).forEach(function (a) {
      var url = safeUrl(a.url);
      if (!url) return;
      bubble.appendChild(h('button', { type: 'button', class: 'fmt-ai-action', text: a.label || 'Open', onclick: function () { go(url); } }));
    });
    els.list.appendChild(bubble);
    els.list.scrollTop = els.list.scrollHeight;
    return bubble;
  }
  function setChips(chips) {
    els.chips.innerHTML = '';
    (chips || []).slice(0, 4).forEach(function (c) {
      els.chips.appendChild(h('button', { type: 'button', class: 'fmt-ai-chip', text: c.label, onclick: function () { send(c.text || c.label); } }));
    });
  }
  function typing(on) {
    els.typing.hidden = !on;
    if (on) els.list.scrollTop = els.list.scrollHeight;
  }

  function build(container) {
    var style = h('style', { text: CSS });
    // The title is the one the site's layout rules already know (they move the
    // chat button above the phone filter bar, the pay bar and the bottom menu).
    els.button = h('button', { type: 'button', class: 'fmt-ai-fab', title: 'Chat with our assistant', 'aria-label': 'Chat with our travel assistant', 'aria-expanded': 'false', onclick: function () { toggle(); } }, [svg()]);
    els.title = h('div', { class: 'fmt-ai-title', text: 'Travel assistant' });
    els.lang = h('select', { class: 'fmt-ai-lang', 'aria-label': 'Language', onchange: function () { state.lang = els.lang.value; save(); } });
    LANGS.forEach(function (l) { var o = h('option', { value: l[0], text: l[1] }); if (l[0] === (state.lang || '')) o.selected = true; els.lang.appendChild(o); });
    var close = h('button', { type: 'button', class: 'fmt-ai-close', 'aria-label': 'Close chat', text: '×', onclick: function () { toggle(false); } });
    els.list = h('div', { class: 'fmt-ai-list', role: 'log', 'aria-live': 'polite' });
    els.typing = h('div', { class: 'fmt-ai-typing', text: 'Typing…' });
    els.typing.hidden = true;
    els.chips = h('div', { class: 'fmt-ai-chips' });
    els.input = h('input', { class: 'fmt-ai-input', type: 'text', maxlength: '600', autocomplete: 'off', placeholder: 'Ask about flights, hotels, a booking, visas…', 'aria-label': 'Your message' });
    var form = h('form', { class: 'fmt-ai-form', onsubmit: function (e) { e.preventDefault(); send(els.input.value); } }, [
      els.input, h('button', { type: 'submit', class: 'fmt-ai-send', text: 'Send' })
    ]);
    var note = h('div', { class: 'fmt-ai-note', text: 'Never share card numbers, CVV, OTPs or passwords in chat.' });
    els.panel = h('section', { class: 'fmt-ai-panel', role: 'dialog', 'aria-label': 'Travel assistant' }, [
      h('header', { class: 'fmt-ai-head' }, [els.title, els.lang, close]), els.list, els.typing, els.chips, form, note
    ]);
    els.panel.hidden = true;
    root = h('div', { class: 'fmt-ai' }, [style, els.panel, els.button]);
    container.appendChild(root);
  }

  function svg() {
    var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('width', '26'); s.setAttribute('height', '26'); s.setAttribute('aria-hidden', 'true');
    s.innerHTML = '<path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Zm4 7.5a1.3 1.3 0 1 0 0-2.6 1.3 1.3 0 0 0 0 2.6Zm4 0a1.3 1.3 0 1 0 0-2.6 1.3 1.3 0 0 0 0 2.6Zm4 0a1.3 1.3 0 1 0 0-2.6 1.3 1.3 0 0 0 0 2.6Z"/>';
    return s;
  }

  // ---- behaviour -------------------------------------------------------------
  function toggle(force) {
    var open = typeof force === 'boolean' ? force : els.panel.hidden;
    els.panel.hidden = !open;
    els.button.setAttribute('aria-expanded', String(open));
    root.classList.toggle('fmt-ai-open', open);
    if (open) {
      start();
      setTimeout(function () { els.input.focus(); }, 50);
    } else {
      stopPoll();
    }
  }

  function start() {
    if (els.list.childElementCount) { poll(); return; }
    (cfg ? Promise.resolve(cfg) : request('GET', '/assistant/config?channel=web').then(function (r) { cfg = r.data || {}; return cfg; }))
      .then(function (c) {
        if (c.brand) els.title.textContent = c.brand + ' assistant';
        if (state.id) return restore().catch(function () { state.id = null; save(); greet(c); });
        greet(c);
      })
      .catch(function () { addMessage('assistant', 'Sorry, the assistant is not available right now. Please try again later.'); });
  }
  function greet(c) {
    send('Hi', true);
    if (c && c.chips) setChips(c.chips);
  }
  function restore() {
    return request('GET', '/assistant/conversations/' + encodeURIComponent(state.id)).then(function (r) {
      var d = r.data || {};
      (d.messages || []).forEach(function (m) { addMessage(m.role, m.text, m.actions); lastId = Math.max(lastId, m.id); });
      if (!(d.messages || []).length) greet(cfg);
      poll();
    });
  }
  function poll() {
    stopPoll();
    if (!state.id) return;
    pollTimer = setTimeout(function () {
      request('GET', '/assistant/conversations/' + encodeURIComponent(state.id) + '?after=' + lastId).then(function (r) {
        ((r.data || {}).messages || []).forEach(function (m) {
          lastId = Math.max(lastId, m.id);
          if (m.role === 'staff') addMessage('staff', m.text, m.actions);
        });
      }).catch(function () { /* try again next time */ }).then(function () { if (!els.panel.hidden) poll(); });
    }, 15000);
  }
  function stopPoll() { if (pollTimer) clearTimeout(pollTimer); pollTimer = null; }

  function send(text, silent) {
    text = String(text || '').trim();
    if (!text || busy) return;
    busy = true;
    var mine = silent ? null : addMessage('user', text);
    els.input.value = '';
    setChips([]);
    typing(true);
    request('POST', '/assistant/messages', { conversation_id: state.id || null, message: text, language: state.lang || null, channel: 'web' })
      .then(function (r) {
        var d = r.data || {};
        if (d.conversation_id && d.conversation_id !== state.id) { state.id = d.conversation_id; save(); }
        // Show what was kept: card numbers, OTPs and ID numbers masked.
        if (mine && d.user_text && d.user_text !== text) mine.querySelector('.fmt-ai-text').textContent = d.user_text;
        addMessage('assistant', d.reply, d.actions);
        setChips(d.quick_replies);
        poll();
      })
      .catch(function (e) {
        var msg = e && e.status === 429 ? 'You are sending messages quickly. Please wait a moment and try again.'
          : 'Sorry, something went wrong. Please try again.';
        addMessage('assistant', msg);
      })
      .then(function () { busy = false; typing(false); });
  }

  var CSS = [
    '.fmt-ai{font-family:var(--brand-font-family,inherit);}',
    '.fmt-ai-fab{position:fixed;left:20px;bottom:20px;z-index:55;width:56px;height:56px;border-radius:50%;border:0;background:#1f1d5e;color:#fff;display:flex;align-items:center;justify-content:center;box-shadow:0 8px 24px rgba(15,23,42,.25);cursor:pointer;transition:transform .15s}',
    '.fmt-ai-fab:hover{transform:scale(1.05)}.fmt-ai-fab:focus-visible{outline:3px solid #ff234f;outline-offset:2px}',
    '.fmt-ai-panel{position:fixed;left:20px;bottom:88px;z-index:1000;width:370px;max-width:calc(100vw - 40px);height:540px;max-height:calc(100vh - 120px);display:flex;flex-direction:column;background:#fff;border:1px solid #e2e8f0;border-radius:16px;box-shadow:0 20px 50px rgba(15,23,42,.25);overflow:hidden}',
    '.fmt-ai-panel[hidden]{display:none}',
    '.fmt-ai-head{display:flex;align-items:center;gap:8px;padding:12px 14px;background:#1f1d5e;color:#fff}',
    '.fmt-ai-title{flex:1;font-weight:600;font-size:15px}',
    '.fmt-ai-lang{background:rgba(255,255,255,.12);color:#fff;border:1px solid rgba(255,255,255,.3);border-radius:6px;font-size:12px;padding:3px 4px}',
    '.fmt-ai-lang option{color:#0f172a}',
    '.fmt-ai-close{background:none;border:0;color:#fff;font-size:22px;line-height:1;cursor:pointer;padding:0 4px}',
    '.fmt-ai-list{flex:1;overflow-y:auto;padding:12px;background:#f8fafc;display:flex;flex-direction:column;gap:8px}',
    '.fmt-ai-msg{max-width:85%;padding:9px 12px;border-radius:14px;font-size:14px;line-height:1.45;white-space:pre-wrap;word-wrap:break-word}',
    '.fmt-ai-bot{align-self:flex-start;background:#fff;border:1px solid #e2e8f0;color:#0f172a;border-bottom-left-radius:4px}',
    '.fmt-ai-staff{align-self:flex-start;background:#fff7ed;border:1px solid #fed7aa;color:#0f172a;border-bottom-left-radius:4px}',
    '.fmt-ai-who{font-size:11px;font-weight:600;color:#9a3412;margin-bottom:2px}',
    '.fmt-ai-me{align-self:flex-end;background:#1f1d5e;color:#fff;border-bottom-right-radius:4px}',
    '.fmt-ai-action{display:block;margin-top:8px;background:#ff234f;color:#fff;border:0;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;cursor:pointer}',
    '.fmt-ai-typing{padding:4px 14px;font-size:12px;color:#64748b;background:#f8fafc}',
    '.fmt-ai-chips{display:flex;flex-wrap:wrap;gap:6px;padding:0 12px 6px;background:#f8fafc}',
    '.fmt-ai-chips:empty{display:none}',
    '.fmt-ai-chip{background:#fff;border:1px solid #cbd5e1;border-radius:999px;padding:5px 10px;font-size:12.5px;color:#1f1d5e;cursor:pointer}',
    '.fmt-ai-chip:hover{border-color:#1f1d5e}',
    '.fmt-ai-form{display:flex;gap:6px;padding:10px;border-top:1px solid #e2e8f0}',
    '.fmt-ai-input{flex:1;min-width:0;border:1px solid #cbd5e1;border-radius:10px;padding:9px 11px;font-size:14px}',
    '.fmt-ai-input:focus{outline:none;border-color:#1f1d5e;box-shadow:0 0 0 2px rgba(31,29,94,.15)}',
    '.fmt-ai-send{background:#ff234f;color:#fff;border:0;border-radius:10px;padding:0 14px;font-weight:600;cursor:pointer}',
    '.fmt-ai-note{font-size:11px;color:#64748b;padding:0 12px 10px}',
    '@media (max-width:639px){.fmt-ai-open .fmt-ai-panel{z-index:2147483000;left:0;right:0;bottom:0;top:0;width:100%;max-width:none;height:100%;max-height:none;border-radius:0}.fmt-ai-open .fmt-ai-fab{display:none}.fmt-ai-fab{bottom:84px;left:14px}}',
    // Phone pages with the full-width Filters bar or the pay bar: sit above them.
    '@media (max-width:639px){body:has(.fmt-filter-fab) .fmt-ai .fmt-ai-fab,html.fmt-has-paybar .fmt-ai .fmt-ai-fab{bottom:calc(150px + env(safe-area-inset-bottom,0px))!important}}',
    '@media print{.fmt-ai{display:none}}'
  ].join('');

  window.FMTAssistant = {
    mount: function (el) {
      if (root) return;
      build(el || document.body);
      request('GET', '/assistant/config?channel=web').then(function (r) {
        cfg = r.data || {};
        if (cfg.enabled === false) root.hidden = true;
      }).catch(function () { /* keep the button; opening explains */ });
    },
    unmount: function () { stopPoll(); if (root && root.parentNode) root.parentNode.removeChild(root); root = null; els = {}; },
    open: function (text) { if (!root) this.mount(); toggle(true); if (text) send(text); }
  };

  // The React site keeps its older built-in chat widget in the bundle; it is
  // hidden here and this window shows wherever that one would (public pages
  // only, never the staff portal). This needs no change to the site bundle.
  var OLD = 'button[title="Chat with our assistant"]:not(.fmt-ai-fab)';
  var hide = document.createElement('style');
  hide.textContent = OLD + '{display:none!important}';
  (document.head || document.documentElement).appendChild(hide);

  function sync() {
    var publicPage = !!document.querySelector(OLD);
    if (publicPage && !root) window.FMTAssistant.mount(document.body);
    if (root) root.hidden = !publicPage || (cfg && cfg.enabled === false);
  }
  function boot() {
    if (document.querySelector('script[src*="/assets/index-"]')) {
      sync();
      new MutationObserver(sync).observe(document.body, { childList: true, subtree: true });
    } else {
      window.FMTAssistant.mount(document.body); // template storefront: every page is public
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
