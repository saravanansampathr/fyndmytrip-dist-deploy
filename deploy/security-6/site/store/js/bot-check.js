/*
 * FyndMyTrip bot check for browsers (website, white-label sites, portal).
 * The same file is at storefront/js/bot-check.js and frontend/bot-check.js:
 * keep both identical.
 *
 * Once the API has a bot check configured (GET /api/bot-check says
 * enabled), this shows the provider's check (Cloudflare Turnstile is
 * invisible for almost everyone), swaps the token for a 30-minute "human
 * pass" (POST /api/bot-check) and gives it to every API call as
 * X-Human-Pass. When a call answers 422 with bot_check:true the page calls
 * FMTBot.refresh() and tries once more. Does nothing while the check is off.
 *
 *   FMTBot.init(apiBase)       start (safe to call more than once)
 *   FMTBot.headers()           { 'X-Human-Pass': ... } or {}
 *   FMTBot.refresh()           Promise: solve the check again, get a new pass
 *   FMTBot.isBotCheck(status, body)
 */
(function () {
  if (window.FMTBot) return;
  var KEY = 'fmt:human-pass';
  var api = '', cfgP = null, passP = null, widget = null, box = null;

  function read() {
    try { var p = JSON.parse(sessionStorage.getItem(KEY) || 'null'); return p && p.expires_at * 1000 > Date.now() + 60000 ? p : null; } catch (e) { return null; }
  }
  function write(p) { try { p ? sessionStorage.setItem(KEY, JSON.stringify(p)) : sessionStorage.removeItem(KEY); } catch (e) { /* private mode */ } }

  function config() {
    if (!cfgP) {
      cfgP = fetch(api + '/bot-check', { headers: { Accept: 'application/json' }, credentials: 'omit' })
        .then(function (r) { return r.ok ? r.json() : { enabled: false }; })
        .catch(function () { return { enabled: false }; });
    }
    return cfgP;
  }

  function loadScript(src) {
    return new Promise(function (ok, fail) {
      var s = document.createElement('script'); s.src = src; s.async = true; s.onload = ok; s.onerror = fail;
      document.head.appendChild(s);
    });
  }

  function lib(provider) { return provider === 'turnstile' ? window.turnstile : provider === 'hcaptcha' ? window.hcaptcha : window.grecaptcha; }

  function ready(provider) {
    return new Promise(function (ok) { (function wait() { var l = lib(provider); l && l.render ? ok(l) : setTimeout(wait, 100); })(); });
  }

  // A small panel at the bottom of the screen; Turnstile only shows something
  // in it when it really needs the visitor to tick a box.
  function container() {
    if (box) return box;
    box = document.createElement('div');
    box.id = 'fmt-bot-check';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-label', 'Security check');
    box.style.cssText = 'position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483000;max-width:calc(100vw - 32px)';
    document.body.appendChild(box);
    return box;
  }

  function token(cfg) {
    // Only the bot-check providers' own script addresses.
    if (!/^https:\/\/(challenges\.cloudflare\.com|js\.hcaptcha\.com|www\.google\.com\/recaptcha|www\.recaptcha\.net\/recaptcha)\//.test(String(cfg.script || ''))) return Promise.reject(new Error('bot check script not allowed'));
    var scriptP = window.__fmtBotScript || (window.__fmtBotScript = loadScript(cfg.script));
    return scriptP.then(function () { return ready(cfg.provider); }).then(function (l) {
      return new Promise(function (ok, fail) {
        var opts = {
          sitekey: cfg.site_key,
          callback: function (t) { ok(t); },
          'error-callback': function () { fail(new Error('bot check failed')); },
          'expired-callback': function () { fail(new Error('bot check expired')); },
        };
        if (cfg.provider === 'turnstile') {
          opts.appearance = 'interaction-only';
          if (widget !== null) { try { l.remove(widget); } catch (e) { /* gone */ } }
          widget = l.render(container(), opts);
        } else {
          opts.size = 'invisible';
          if (widget === null) widget = l.render(container(), opts); else l.reset(widget);
          l.execute(widget);
        }
      });
    });
  }

  function newPass() {
    if (passP) return passP;
    passP = config().then(function (cfg) {
      if (!cfg.enabled) return null;
      return token(cfg).then(function (t) {
        return fetch(api + '/bot-check', {
          method: 'POST', credentials: 'omit',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
          body: JSON.stringify({ captcha_token: t }),
        }).then(function (r) { return r.json(); });
      }).then(function (j) {
        var p = j && j.pass ? { pass: j.pass, expires_at: j.expires_at } : null;
        write(p);
        return p;
      });
    }).catch(function () { return null; }).then(function (p) { passP = null; return p; });
    return passP;
  }

  window.FMTBot = {
    init: function (apiBase) {
      if (!apiBase || api) return;
      api = String(apiBase).replace(/\/$/, '');
      // Get a pass in the background so the first search does not wait.
      var start = function () { config().then(function (c) { if (c.enabled && !read()) newPass(); }); };
      if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
    },
    headers: function () { var p = read(); return p ? { 'X-Human-Pass': p.pass } : {}; },
    refresh: function () { write(null); return newPass(); },
    isBotCheck: function (status, body) { return status === 422 && !!(body && body.bot_check); },
  };
})();
