/*
 * WhatsApp inbox: Broadcasts, Teams and Number tabs. Uses the helpers that
 * wa.js shares as window.WA. Plain JavaScript, no build step; anything that
 * came from a customer or a user is put on the page with textContent.
 */
(function () {
  'use strict';

  var WA = window.WA;
  if (!WA) return;
  var api = WA.api, el = WA.el, $ = WA.$, when = WA.when, state = WA.state;

  function firstError(e) {
    return (e.data && e.data.errors && Object.values(e.data.errors)[0] && Object.values(e.data.errors)[0][0]) || e.message;
  }

  // ---------- Broadcasts ----------
  var bcTemplates = [];

  WA.views.broadcasts = function () {
    loadVouchers();
    api('GET', '/whatsapp/broadcasts').then(function (res) {
      bcTemplates = res.templates || [];
      var sel = $('bc-template'), keep = sel.value; sel.textContent = '';
      bcTemplates.forEach(function (t) { var o = el('option', '', t.name); o.value = t.key; sel.appendChild(o); });
      if (keep) sel.value = keep;
      bcFields();
      renderBroadcasts(res.data || []);
      bcCount();
    }).catch(function (e) { $('bc-msg').textContent = e.message; });
  };

  function bcFields() {
    var t = bcTemplates.filter(function (x) { return x.key === $('bc-template').value; })[0];
    var box = $('bc-fields'); box.textContent = '';
    if (!t) return;
    box.appendChild(el('p', 'muted small', t.body));
    t.fields.forEach(function (f) {
      var label = el('label', '', (FIELD_LABELS[f] || f.replace(/_/g, ' ')) + ' ');
      var input = el('input'); input.name = 'v_' + f; input.required = true; input.maxLength = 300;
      if (f === 'flyer_url') {
        // The picture is uploaded here first; only its address goes in the broadcast.
        input.type = 'hidden';
        var file = el('input'); file.type = 'file'; file.accept = 'image/jpeg,image/png';
        var shown = el('img', 'flyer-preview'); shown.alt = 'Flyer'; shown.hidden = true;
        file.addEventListener('change', function () {
          if (!file.files[0]) return;
          var fd = new FormData(); fd.append('file', file.files[0]);
          $('bc-msg').textContent = 'Uploading the flyer…';
          api('POST', '/whatsapp/broadcasts/flyer', fd)
            .then(function (r) { input.value = r.url; shown.src = r.url; shown.hidden = false; $('bc-msg').textContent = 'Flyer ready.'; })
            .catch(function (e) { input.value = ''; $('bc-msg').textContent = firstError(e); });
        });
        label.appendChild(file); label.appendChild(input); label.appendChild(shown);
      } else if (f === 'offer_code') {
        // Pick a voucher from the CRM, or type one.
        var pick = el('select'); var none = el('option', '', 'Choose a voucher from the CRM…'); none.value = ''; pick.appendChild(none);
        (bcVouchers || []).forEach(function (v) { var o = el('option', '', v.label); o.value = v.code; pick.appendChild(o); });
        pick.addEventListener('change', function () { if (pick.value) input.value = pick.value; });
        input.placeholder = 'or type the code';
        label.appendChild(pick); label.appendChild(input);
      } else {
        if (/_url$/.test(f)) { input.type = 'url'; input.placeholder = 'https://…'; }
        label.appendChild(input);
      }
      box.appendChild(label);
    });
  }
  var FIELD_LABELS = {
    offer_title: 'Offer headline', offer_details: 'Offer details', offer_code: 'Voucher code',
    offer_url: 'Page the "Book now" button opens', flyer_url: 'Flyer picture (JPEG or PNG, up to 5 MB)',
  };
  var bcVouchers = null;
  function loadVouchers() {
    if (bcVouchers) return;
    api('GET', '/whatsapp/broadcasts/vouchers').then(function (r) { bcVouchers = r.data || []; bcFields(); }).catch(function () { bcVouchers = []; });
  }

  function audience() {
    var f = $('bc-form');
    return { contact_type: f.contact_type.value, active_days: Number(f.active_days.value) || 0, booked: f.booked.value };
  }

  var countTimer;
  function bcCount() {
    clearTimeout(countTimer);
    countTimer = setTimeout(function () {
      api('POST', '/whatsapp/broadcasts/count', { audience: audience() })
        .then(function (r) { $('bc-count').textContent = r.count + ' people agreed to offers and match these filters.'; })
        .catch(function () {});
    }, 300);
  }

  $('bc-template').addEventListener('change', bcFields);
  ['contact_type', 'active_days', 'booked'].forEach(function (n) { $('bc-form')[n].addEventListener('change', bcCount); });

  $('bc-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target, values = {};
    Array.prototype.forEach.call(f.querySelectorAll('[name^="v_"]'), function (i) { values[i.name.slice(2)] = i.value.trim(); });
    var body = { name: f.name.value.trim(), template_key: f.template_key.value, values: values, audience: audience(), repeat: f.repeat.value };
    if (f.send_at.value) body.send_at = new Date(f.send_at.value).toISOString();
    api('POST', '/whatsapp/broadcasts', body)
      .then(function (r) { $('bc-msg').textContent = 'Draft saved for ' + r.data.total + ' people. Press Start when you are ready.'; WA.views.broadcasts(); })
      .catch(function (e) { $('bc-msg').textContent = firstError(e); });
  });

  function renderBroadcasts(list) {
    var rows = $('bc-rows'); rows.textContent = '';
    if (!list.length) { var tr0 = el('tr'); tr0.appendChild(el('td', 'muted', 'No broadcasts yet.')); rows.appendChild(tr0); }
    list.forEach(function (b) {
      var tr = el('tr');
      var name = el('td'); name.appendChild(el('strong', '', b.name)); var every = { weekly: ' · every week', monthly: ' · every month' }[b.repeat] || '';
      name.appendChild(el('div', 'muted small', b.template_key + every + ' · ' + when(b.created_at))); tr.appendChild(name);
      tr.appendChild(el('td', 'st-' + b.status, b.status + (b.scheduled_at && b.status === 'scheduled' ? ' · ' + when(b.scheduled_at) : '')));
      tr.appendChild(el('td', '', b.sent + ' of ' + b.total + (b.failed ? ' · ' + b.failed + ' failed' : '')));
      var act = el('td');
      if (b.status === 'draft') {
        var go = el('button', 'primary', 'Start');
        go.addEventListener('click', function () {
          var whenText = b.scheduled_at ? 'on ' + when(b.scheduled_at) : 'now';
          var again = { weekly: ' It then goes out again every week, to whoever matches then, until you cancel the next round.', monthly: ' It then goes out again every month, to whoever matches then, until you cancel the next round.' }[b.repeat] || '';
          if (!window.confirm('Send "' + b.name + '" to ' + b.total + ' people on WhatsApp ' + whenText + '? Meta charges for each message, and sent messages cannot be taken back.' + again)) return;
          api('POST', '/whatsapp/broadcasts/' + b.id + '/start', { confirm: true })
            .then(function () { $('bc-msg').textContent = 'Started. Messages go out over the next few minutes.'; WA.views.broadcasts(); })
            .catch(function (e) { $('bc-msg').textContent = firstError(e); });
        });
        act.appendChild(go);
      }
      if (b.status === 'draft' || b.status === 'scheduled' || b.status === 'sending') {
        var series = b.repeat && b.repeat !== 'none';
        var stop = el('button', 'secondary', series ? 'Cancel and stop repeating' : 'Cancel');
        stop.addEventListener('click', function () {
          if (!window.confirm('Cancel "' + b.name + '"? Messages already sent stay sent.' + (series ? ' No more rounds of this offer will go out.' : ''))) return;
          api('POST', '/whatsapp/broadcasts/' + b.id + '/cancel', {}).then(WA.views.broadcasts).catch(function (e) { $('bc-msg').textContent = e.message; });
        });
        act.appendChild(stop);
      }
      tr.appendChild(act);
      rows.appendChild(tr);
    });
  }

  // ---------- Teams ----------
  WA.views.teams = function () {
    WA.refreshTeams().then(function () {
      var box = $('team-members'); box.textContent = '';
      box.appendChild(el('p', 'small', 'Members'));
      state.agents.forEach(function (a) {
        var l = el('label', 'small'); var c = el('input'); c.type = 'checkbox'; c.value = a.id; c.name = 'member';
        l.appendChild(c); l.appendChild(document.createTextNode(' ' + a.name)); box.appendChild(l);
      });
      renderTeams();
    });
  };

  function renderTeams() {
    var ul = $('team-list'); ul.textContent = '';
    if (!state.teams.length) ul.appendChild(el('li', 'muted', 'No teams yet. Without teams, any agent can pick up waiting chats.'));
    state.teams.forEach(function (t) {
      var li = el('li', 'card');
      li.appendChild(el('strong', '', t.name));
      li.appendChild(el('div', 'muted small', (t.auto_assign ? 'Hands new chats out in turn' : 'Chats are picked up by hand') + ' · ' + (t.members.map(function (m) { return m.name; }).join(', ') || 'no members')));
      if (state.canManage) {
        var del = el('button', 'link small', 'Remove team');
        del.addEventListener('click', function () {
          if (!window.confirm('Remove the team "' + t.name + '"? Its chats stay in the inbox without a team.')) return;
          api('DELETE', '/whatsapp/teams/' + t.id).then(WA.views.teams).catch(function (e) { $('team-msg').textContent = e.message; });
        });
        li.appendChild(del);
      }
      ul.appendChild(li);
    });
  }

  $('team-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target;
    var members = Array.prototype.filter.call(f.querySelectorAll('[name="member"]'), function (c) { return c.checked; }).map(function (c) { return Number(c.value); });
    api('POST', '/whatsapp/teams', { name: f.name.value.trim(), auto_assign: f.auto_assign.checked, member_ids: members })
      .then(function () { f.reset(); $('team-msg').textContent = 'Team added.'; WA.views.teams(); })
      .catch(function (e) { $('team-msg').textContent = firstError(e); });
  });

  // ---------- Number (Meta Embedded Signup) ----------
  var signup = { cfg: null, session: null, sdk: false };

  WA.views.connect = function () {
    api('GET', '/whatsapp/connect').then(function (cfg) {
      signup.cfg = cfg;
      $('connect-btn').disabled = !cfg.ready;
      $('connect-msg').textContent = cfg.ready ? '' : 'Connecting is not switched on yet: the Meta app id, its signup configuration id and the app secret must be set on the server.';
      var ul = $('connections'); ul.textContent = '';
      (cfg.connections || []).forEach(function (c) {
        var li = el('li', 'card');
        li.appendChild(el('strong', '', c.display_phone_number || 'WhatsApp number'));
        li.appendChild(el('div', 'muted small', (c.status === 'connected' ? 'Connected ' : 'Disconnected · was connected ') + when(c.connected_at) + (c.coexistence ? ' · also on the WhatsApp Business app' : '')));
        if (c.coexistence) {
          var h = c.history;
          var line = h.error ? 'Chat history was not shared: ' + h.error
            : (h.done_at ? 'Chat history copied: ' + h.messages + ' messages.' : (h.requested ? 'Copying chat history: ' + h.progress + '% (' + h.messages + ' messages so far).' : 'Chat history not requested yet.'));
          li.appendChild(el('div', 'small', line + ' Contacts: ' + c.contacts.imported + '.'));
          if (!h.requested || !c.contacts.requested) {
            var again = el('button', 'link small', 'Ask Meta for the history again');
            again.addEventListener('click', function () {
              api('POST', '/whatsapp/connect/' + c.id + '/sync', {}).then(function (r) {
                $('connect-msg').textContent = (r.warnings || []).join(' ') || 'Asked Meta for the history.'; WA.views.connect();
              }).catch(function (e) { $('connect-msg').textContent = e.message; });
            });
            li.appendChild(again);
          }
        }
        ul.appendChild(li);
      });
    }).catch(function (e) { $('connect-msg').textContent = e.message; });
  };

  $('key-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target;
    var body = { waba_id: f.waba_id.value.trim(), phone_number_id: f.phone_number_id.value.trim() || null, access_token: f.access_token.value.trim(), pin: f.pin.value.trim() || null };
    $('connect-msg').textContent = 'Linking…';
    api('POST', '/whatsapp/connect/key', body)
      .then(function (r) { f.access_token.value = ''; f.pin.value = ''; $('connect-msg').textContent = r.message + ((r.warnings || []).length ? ' ' + r.warnings.join(' ') : ''); WA.views.connect(); })
      .catch(function (e) { f.pin.value = ''; $('connect-msg').textContent = firstError(e); });
  });

  /* ---------- Automations ---------- */
  WA.views.automations = function () {
    api('GET', '/whatsapp/automations').then(renderAutomations).catch(function (e) { $('auto-msg').textContent = e.message; });
  };
  function setAutomation(body) {
    $('auto-msg').textContent = 'Saving…';
    api('PUT', '/whatsapp/automations', body)
      .then(function (r) { $('auto-msg').textContent = 'Saved.'; renderAutomations(r); })
      .catch(function (e) { $('auto-msg').textContent = firstError(e); WA.views.automations(); });
  }
  function renderAutomations(r) {
    var bot = $('auto-bot');
    bot.checked = !!r.bot_on; bot.disabled = !r.can_change;
    bot.onchange = function () { setAutomation({ bot: bot.checked }); };
    var ai = $('auto-ai');
    ai.checked = !!r.ai_on; ai.disabled = !r.can_change_ai;
    ai.onchange = function () { setAutomation({ ai: ai.checked }); };
    var ul = $('auto-list'); ul.textContent = '';
    var stage = null;
    (r.data || []).forEach(function (a) {
      if (a.stage !== stage) { stage = a.stage; ul.appendChild(el('li', 'muted small', stage)); }
      var li = el('li', 'card');
      var label = el('label', 'check');
      var box = document.createElement('input'); box.type = 'checkbox'; box.checked = !!a.on; box.disabled = !r.can_change;
      box.addEventListener('change', function () { setAutomation({ event: a.event, on: box.checked }); });
      label.appendChild(box);
      label.appendChild(el('span', '', a.when));
      li.appendChild(label);
      ul.appendChild(li);
    });
    if (!r.can_change) $('auto-msg').textContent = 'Only a manager can switch these.';
  }

  function loadSdk(cb) {
    if (signup.sdk && window.FB) return cb();
    window.fbAsyncInit = function () {
      window.FB.init({ appId: signup.cfg.app_id, autoLogAppEvents: true, xfbml: false, version: signup.cfg.graph_version });
      signup.sdk = true; cb();
    };
    var s = document.createElement('script');
    s.src = 'https://connect.facebook.net/en_US/sdk.js'; s.async = true; s.defer = true; s.crossOrigin = 'anonymous';
    s.onerror = function () { $('connect-msg').textContent = 'Could not load Meta\'s sign-in. Check that nothing blocks facebook.com and try again.'; };
    document.head.appendChild(s);
  }

  // Meta's window reports which business account and number were picked.
  window.addEventListener('message', function (ev) {
    var host = '';
    try { host = new URL(ev.origin).hostname; } catch (x) { return; }
    if (host !== 'facebook.com' && !/\.facebook\.com$/.test(host)) return;
    var data;
    try { data = typeof ev.data === 'string' ? JSON.parse(ev.data) : ev.data; } catch (x) { return; }
    if (!data || data.type !== 'WA_EMBEDDED_SIGNUP') return;
    if (data.event === 'CANCEL') { $('connect-msg').textContent = 'Connecting was stopped before the end.'; return; }
    if (data.event === 'ERROR') { $('connect-msg').textContent = 'Meta reported a problem: ' + String((data.data && data.data.error_message) || 'unknown'); return; }
    if (String(data.event || '').indexOf('FINISH') === 0 && data.data) {
      signup.session = {
        waba_id: String(data.data.waba_id || ''),
        phone_number_id: data.data.phone_number_id ? String(data.data.phone_number_id) : null,
        coexistence: data.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'
      };
    }
  });

  $('connect-btn').addEventListener('click', function () {
    if (!signup.cfg || !signup.cfg.ready) return;
    $('connect-msg').textContent = 'Opening Meta…';
    loadSdk(function () {
      var extras = { setup: {}, sessionInfoVersion: '3' };
      if (signup.cfg.es_version) extras.version = signup.cfg.es_version;
      // Offers "Connect your existing WhatsApp Business app": the number stays on the phone app.
      if (signup.cfg.es_feature) extras.featureType = signup.cfg.es_feature;
      window.FB.login(function (response) {
        var code = response && response.authResponse && response.authResponse.code;
        if (!code) { $('connect-msg').textContent = 'Connecting was not finished.'; return; }
        // The code is valid for 30 seconds: finish at once.
        var wait = 0;
        (function finish() {
          if (!signup.session && wait++ < 10) return setTimeout(finish, 300);
          if (!signup.session || !signup.session.waba_id) { $('connect-msg').textContent = 'Meta did not say which WhatsApp account was picked. Please try again.'; return; }
          $('connect-msg').textContent = 'Finishing…';
          api('POST', '/whatsapp/connect', { code: code, waba_id: signup.session.waba_id, phone_number_id: signup.session.phone_number_id, coexistence: signup.session.coexistence })
            .then(function (r) { $('connect-msg').textContent = r.message + ((r.warnings || []).length ? ' ' + r.warnings.join(' ') : ''); signup.session = null; WA.views.connect(); })
            .catch(function (e) { $('connect-msg').textContent = firstError(e); signup.session = null; });
        })();
      }, { config_id: signup.cfg.config_id, response_type: 'code', override_default_response_type: true, extras: extras });
    });
  });
})();
