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

  // ---- free voice (no call charges) -------------------------------------------
  // Talk: the browser's own speech recognition (Chrome, Edge, Safari, Samsung
  // Internet; not Firefox). Chrome and Edge send the audio to their maker's
  // speech service to turn it into text; nothing is sent to us but the text.
  // Listen: the device's own voices read replies aloud (speechSynthesis).
  // Both are free for us and the customer. The mic and speaker buttons only
  // show where the browser supports them.
  // The site's Permissions-Policy header must allow microphone=(self), or the
  // browser refuses the mic; then no mic button is shown and customers type.
  var policy = document.permissionsPolicy || document.featurePolicy;
  var micAllowed = !policy || typeof policy.allowsFeature !== 'function' || policy.allowsFeature('microphone');
  var Rec = micAllowed ? (window.SpeechRecognition || window.webkitSpeechRecognition) : null;
  var canSpeak = 'speechSynthesis' in window && typeof SpeechSynthesisUtterance === 'function';
  var LOCALE = { en: 'en-IN', hi: 'hi-IN', ta: 'ta-IN', te: 'te-IN', kn: 'kn-IN', ml: 'ml-IN', bn: 'bn-IN', mr: 'mr-IN', gu: 'gu-IN', pa: 'pa-IN', 'hi-Latn': 'hi-IN' };
  var rec = null, listening = false, replyLang = 'en';
  function locale() { return LOCALE[state.lang || replyLang] || 'en-IN'; }
  function listen() {
    if (!Rec) return;
    if (listening && rec) { rec.stop(); return; }
    if (canSpeak) window.speechSynthesis.cancel();
    rec = new Rec();
    rec.lang = locale();
    rec.interimResults = true;
    rec.maxAlternatives = 1;
    var finalText = '';
    rec.onresult = function (e) {
      var text = '';
      for (var i = 0; i < e.results.length; i++) { text += e.results[i][0].transcript; if (e.results[i].isFinal) finalText = text; }
      els.input.value = text;
    };
    rec.onerror = function (e) {
      if (e.error === 'not-allowed' || e.error === 'service-not-allowed') addMessage('assistant', 'Please allow the microphone for this site to talk to me, or type your message.');
    };
    rec.onend = function () {
      listening = false; els.mic.classList.remove('fmt-ai-on'); els.mic.setAttribute('aria-pressed', 'false');
      var t = (finalText || els.input.value).trim();
      if (t) send(t, false, true);
    };
    try { rec.start(); listening = true; els.mic.classList.add('fmt-ai-on'); els.mic.setAttribute('aria-pressed', 'true'); } catch (err) { listening = false; }
  }
  function speak(text) {
    if (!canSpeak || !state.voice || !text) return;
    var u = new SpeechSynthesisUtterance(String(text).replace(/https?:\/\/\S+/g, '').replace(/₹\s?([\d,]+)/g, '$1 rupees'));
    u.lang = locale();
    var want = u.lang.toLowerCase(), base = want.split('-')[0];
    var voices = window.speechSynthesis.getVoices();
    u.voice = voices.filter(function (v) { return v.lang && v.lang.toLowerCase().replace('_', '-') === want; })[0]
      || voices.filter(function (v) { return v.lang && v.lang.toLowerCase().indexOf(base) === 0; })[0] || null;
    window.speechSynthesis.cancel();
    window.speechSynthesis.speak(u);
  }
  function setVoice(on) {
    state.voice = !!on; save();
    els.speaker.classList.toggle('fmt-ai-on', state.voice);
    els.speaker.setAttribute('aria-pressed', String(state.voice));
    els.speaker.setAttribute('aria-label', state.voice ? 'Stop reading replies aloud' : 'Read replies aloud');
    if (!state.voice && canSpeak) window.speechSynthesis.cancel();
  }

  // ---- storage -------------------------------------------------------------
  function load() {
    try { return JSON.parse(localStorage.getItem(STORE) || '{}') || {}; } catch (e) { return {}; }
  }
  function save() {
    try { localStorage.setItem(STORE, JSON.stringify({ id: state.id || null, lang: state.lang || '', voice: !!state.voice, at: Date.now() })); } catch (e) { /* private mode */ }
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
  // A flight link can carry the full search (travellers, class, return date).
  // The flights page reads it from sessionStorage, as it does for the home
  // page's search form. Only known fields with checked values are kept.
  function keepSearch(path, search) {
    if (!search || path.split('?')[0] !== '/flights') return false;
    var code = /^[A-Z]{3}$/, day = /^\d{4}-\d{2}-\d{2}$/;
    if (!code.test(search.origin || '') || !code.test(search.destination || '')) return false;
    var n = function (v, lo, hi) { v = parseInt(v, 10); return isNaN(v) ? lo : Math.max(lo, Math.min(hi, v)); };
    var s = {
      trip_type: search.trip_type === 'round_trip' && day.test(search.return_date || '') ? 'round_trip' : 'one_way',
      origin: search.origin, destination: search.destination,
      departure_date: day.test(search.departure_date || '') ? search.departure_date : undefined,
      adults: n(search.adults, 1, 9), children: n(search.children, 0, 8), infants: n(search.infants, 0, 4),
      cabin_class: ['economy', 'premium_economy', 'business', 'first'].indexOf(search.cabin_class) >= 0 ? search.cabin_class : 'economy',
      fare_type: 'regular', include_nearby_airports: false
    };
    if (s.trip_type === 'round_trip') s.return_date = search.return_date;
    if (!s.departure_date) delete s.departure_date;
    try { sessionStorage.setItem('fmt.homeSearch.flight', JSON.stringify(s)); return true; } catch (e) { return false; }
  }
  function go(path, search) {
    var kept = keepSearch(path, search);
    // Already on that page: load it again so it reads the new search.
    if (kept && location.pathname === path.split('?')[0]) { location.assign(path); return; }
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
      bubble.appendChild(h('button', { type: 'button', class: 'fmt-ai-action', text: a.label || 'Open', onclick: function () { go(url, a.search); } }));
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
    els.mic = Rec ? h('button', { type: 'button', class: 'fmt-ai-mic', 'aria-label': 'Speak your message', 'aria-pressed': 'false', title: 'Speak', onclick: listen }, [icon(MIC)]) : null;
    els.speaker = canSpeak ? h('button', { type: 'button', class: 'fmt-ai-speaker', 'aria-pressed': 'false', 'aria-label': 'Read replies aloud', title: 'Read replies aloud', onclick: function () { setVoice(!state.voice); } }, [icon(SPEAKER)]) : null;
    var form = h('form', { class: 'fmt-ai-form', onsubmit: function (e) { e.preventDefault(); send(els.input.value); } }, [
      els.mic, els.input, h('button', { type: 'submit', class: 'fmt-ai-send', text: 'Send' })
    ]);
    var note = h('div', { class: 'fmt-ai-note', text: 'Never share card numbers, CVV, OTPs or passwords in chat.' + (Rec ? ' Tap the mic to talk.' : '') });
    els.panel = h('section', { class: 'fmt-ai-panel', role: 'dialog', 'aria-label': 'Travel assistant' }, [
      h('header', { class: 'fmt-ai-head' }, [els.title, els.speaker, els.lang, close]), els.list, els.typing, els.chips, form, note
    ]);
    els.panel.hidden = true;
    root = h('div', { class: 'fmt-ai' }, [style, els.panel, els.button]);
    if (els.speaker) setVoice(!!state.voice);
    container.appendChild(root);
  }

  var MIC = '<path fill="currentColor" d="M12 15a3 3 0 0 0 3-3V6a3 3 0 1 0-6 0v6a3 3 0 0 0 3 3Zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.9V21h2v-2.1A7 7 0 0 0 19 12h-2Z"/>';
  var SPEAKER = '<path fill="currentColor" d="M4 9v6h4l5 4V5L8 9H4Zm12.5 3A4.5 4.5 0 0 0 14 8v8a4.5 4.5 0 0 0 2.5-4Zm-2.5-7.7v2.1a7 7 0 0 1 0 11.2v2.1a9 9 0 0 0 0-15.4Z"/>';
  function icon(path) {
    var s = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('width', '20'); s.setAttribute('height', '20'); s.setAttribute('aria-hidden', 'true');
    s.innerHTML = path;
    return s;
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
    if (!open && canSpeak) window.speechSynthesis.cancel();
    if (!open && rec && listening) rec.abort();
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
        if (c.name || c.brand) els.title.textContent = c.name || (c.brand + ' assistant');
        if (c.name) els.button.setAttribute('aria-label', 'Chat with ' + c.name);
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

  function send(text, silent, spoken) {
    text = String(text || '').trim();
    if (!text || busy) return;
    busy = true;
    var mine = silent ? null : addMessage('user', text);
    els.input.value = '';
    setChips([]);
    typing(true);
    // A message the customer spoke gets its reply read aloud even if the speaker is off.
    if (spoken && els.speaker && !state.voice) setVoice(true);
    request('POST', '/assistant/messages', { conversation_id: state.id || null, message: text, language: state.lang || null, channel: 'web' })
      .then(function (r) {
        var d = r.data || {};
        if (d.conversation_id && d.conversation_id !== state.id) { state.id = d.conversation_id; save(); }
        // Show what was kept: card numbers, OTPs and ID numbers masked.
        if (mine && d.user_text && d.user_text !== text) mine.querySelector('.fmt-ai-text').textContent = d.user_text;
        if (d.language) replyLang = d.language;
        addMessage('assistant', d.reply, d.actions);
        speak(d.reply);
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
    '.fmt-ai-mic,.fmt-ai-speaker{display:flex;align-items:center;justify-content:center;border:1px solid #cbd5e1;background:#fff;color:#1f1d5e;border-radius:10px;width:40px;cursor:pointer;flex:none}',
    '.fmt-ai-speaker{border-color:rgba(255,255,255,.35);background:rgba(255,255,255,.12);color:#fff;height:28px;width:32px;border-radius:6px}',
    '.fmt-ai-mic.fmt-ai-on{background:#ff234f;border-color:#ff234f;color:#fff;animation:fmtAiPulse 1.2s infinite}',
    '.fmt-ai-speaker.fmt-ai-on{background:#ff234f;border-color:#ff234f}',
    '@keyframes fmtAiPulse{0%{box-shadow:0 0 0 0 rgba(255,35,79,.5)}70%{box-shadow:0 0 0 8px rgba(255,35,79,0)}100%{box-shadow:0 0 0 0 rgba(255,35,79,0)}}',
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
