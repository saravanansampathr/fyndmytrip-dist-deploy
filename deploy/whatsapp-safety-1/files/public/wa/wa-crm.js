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
      bcTemplates.forEach(function (t) { var o = el('option', '', t.label || t.name); o.value = t.key; sel.appendChild(o); });
      if (keep) sel.value = keep;
      else if (bcTemplates.some(function (t) { return t.key === 'offer_flyer'; })) sel.value = 'offer_flyer';
      bcPick();
      bcFields();
      renderBroadcasts(res.data || []);
      renderHealth(res);
      bcCount();
    }).catch(function (e) { $('bc-msg').textContent = e.message; });
  };

  // The offer types as cards to choose from.
  function bcPick() {
    var box = $('bc-pick'); box.textContent = '';
    bcTemplates.forEach(function (t) {
      var l = el('label', $('bc-template').value === t.key ? 'on' : '');
      var r = el('input'); r.type = 'radio'; r.name = 'bc_pick'; r.value = t.key; r.checked = $('bc-template').value === t.key;
      r.addEventListener('change', function () { $('bc-template').value = t.key; bcPick(); bcFields(); });
      var txt = el('span'); txt.appendChild(el('strong', '', t.label || t.name));
      txt.appendChild(el('div', 'muted small', (t.header === 'IMAGE' ? 'Picture on top \u00b7 ' : (t.header === 'DOCUMENT' ? 'PDF on top \u00b7 ' : '')) + (t.buttons || []).map(function (b) { return b.text; }).join(' \u00b7 ')));
      l.appendChild(r); l.appendChild(txt); box.appendChild(l);
    });
  }

  // What the customer will see, filled with what is typed so far.
  var flyerShown = null;
  function bcPreview() {
    var t = bcTemplates.filter(function (x) { return x.key === $('bc-template').value; })[0];
    var box = $('bc-preview'); box.textContent = '';
    if (!t) return;
    var vals = {};
    Array.prototype.forEach.call($('bc-form').querySelectorAll('[name^="v_"]'), function (i) { vals[i.name.slice(2)] = i.value.trim(); });
    var text = t.body.replace(/\{\{\s*([a-z_]+)\s*\}\}/g, function (m, k) {
      if (k === 'customer_name') return 'Priya';
      if (k === 'brand_name') return 'FyndMyTrip';
      return vals[k] || '[' + (FIELD_LABELS[k] || k.replace(/_/g, ' ')) + ']';
    });
    var ol = el('ol', 'messages'); ol.style.listStyle = 'none'; ol.style.margin = '0'; ol.style.padding = '0'; ol.style.background = 'none';
    ol.appendChild(WA.bubble({ dir: 'in', header: t.header, image: t.header === 'IMAGE' ? (vals.flyer_url || null) : null, fileName: (vals.brochure_title || 'brochure') + '.pdf', text: text, buttons: t.buttons || [] }));
    box.appendChild(ol);
  }
  $('bc-form').addEventListener('input', bcPreview);

  function bcFields() {
    var t = bcTemplates.filter(function (x) { return x.key === $('bc-template').value; })[0];
    var box = $('bc-fields'); box.textContent = '';
    if (!t) { bcPreview(); return; }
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
            .then(function (r) { input.value = r.url; shown.src = r.url; shown.hidden = false; $('bc-msg').textContent = 'Flyer ready.'; bcPreview(); })
            .catch(function (e) { input.value = ''; $('bc-msg').textContent = firstError(e); });
        });
        label.appendChild(file); label.appendChild(input); label.appendChild(shown);
      } else if (f === 'brochure_url') {
        // The PDF is uploaded here first; only its address goes in the broadcast.
        input.type = 'hidden';
        var pdf = el('input'); pdf.type = 'file'; pdf.accept = 'application/pdf';
        var done = el('span', 'small muted');
        pdf.addEventListener('change', function () {
          if (!pdf.files[0]) return;
          var fd = new FormData(); fd.append('file', pdf.files[0]);
          $('bc-msg').textContent = 'Uploading the brochure…';
          api('POST', '/whatsapp/broadcasts/brochure', fd)
            .then(function (r) { input.value = r.url; done.textContent = 'Uploaded: ' + pdf.files[0].name; $('bc-msg').textContent = 'Brochure ready.'; bcPreview(); })
            .catch(function (e) { input.value = ''; $('bc-msg').textContent = firstError(e); });
        });
        label.appendChild(pdf); label.appendChild(input); label.appendChild(done);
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
    bcPreview();
  }
  var FIELD_LABELS = {
    offer_title: 'Offer headline', offer_details: 'Offer details', offer_code: 'Voucher code',
    offer_url: 'Page the "Book now" button opens', flyer_url: 'Flyer picture (JPEG or PNG, up to 5 MB)',
    brochure_url: 'Brochure (PDF, up to 10 MB)', brochure_title: 'Brochure title', trip: 'Trip', search_url: 'Page the button opens',
    old_amount: 'Old price', amount: 'New price', manage_url: 'Page the button opens',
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

  // The number's standing with Meta, and who can get offers.
  function renderHealth(res) {
    var h = res.health, box = $('bc-health'); box.textContent = '';
    var bad = h && ['YELLOW', 'MEDIUM', 'RED', 'LOW'].indexOf(h.quality) >= 0;
    box.className = 'bc-health' + (bad ? ' warn' : '');
    box.appendChild(el('span', '', 'Number quality with Meta: ' + (h ? h.quality_label : 'not read yet') + (h ? ' · Limit: ' + h.limit : '') + '. '));
    box.appendChild(el('span', '', (res.opted_in || 0) + ' people agreed to get offers. Nobody gets more than one offer every ' + (res.min_days_between_offers || 3) + ' days.'));
    if (bad) box.appendChild(el('strong', '', ' Offers are paused until Meta rates the number High again.'));
  }

  $('import-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target, fd = new FormData(); fd.append('file', f.file.files[0]);
    $('import-msg').textContent = 'Adding contacts...';
    api('POST', '/whatsapp/contacts/import', fd).then(function (r) {
      var d = r.data;
      $('import-msg').textContent = d.rows + ' rows: ' + d.added + ' new, ' + d.updated + ' already here, ' + d.opted_in + ' agreed to offers'
        + (d.kept_opted_out ? ', ' + d.kept_opted_out + ' kept off offers (they sent STOP)' : '')
        + (d.bad_numbers ? ', ' + d.bad_numbers + ' numbers not usable (rows ' + d.bad_rows.join(', ') + (d.bad_numbers > d.bad_rows.length ? ' and more' : '') + ')' : '') + '.';
      f.reset(); WA.views.broadcasts();
    }).catch(function (e) { $('import-msg').textContent = firstError(e); });
  });

  function resultCell(b) {
    var td = el('td'), r = b.report;
    if (!r) { td.textContent = b.total + ' people'; return td; }
    td.appendChild(el('div', '', r.sent + ' sent · ' + r.delivered + ' delivered · ' + r.read + ' read'));
    td.appendChild(el('div', 'muted small', r.replied + ' replied · ' + r.stopped + ' sent STOP · ' + r.failed + ' failed · ' + r.skipped + ' skipped' + (r.pending ? ' · ' + r.pending + ' waiting' : '')));
    (r.reasons || []).forEach(function (x) { td.appendChild(el('div', 'muted small', x.count + ' × ' + x.reason)); });
    return td;
  }

  function renderBroadcasts(list) {
    var rows = $('bc-rows'); rows.textContent = '';
    if (!list.length) { var tr0 = el('tr'); tr0.appendChild(el('td', 'muted', 'No broadcasts yet.')); rows.appendChild(tr0); }
    list.forEach(function (b) {
      var tr = el('tr');
      var name = el('td'); name.appendChild(el('strong', '', b.name)); var every = { weekly: ' · every week', monthly: ' · every month' }[b.repeat] || '';
      var lbl = (bcTemplates.filter(function (x) { return x.key === b.template_key; })[0] || {}).label || b.template_key;
      name.appendChild(el('div', 'muted small', lbl + every + ' · ' + when(b.created_at))); tr.appendChild(name);
      tr.appendChild(el('td', 'st-' + b.status, b.status + (b.scheduled_at && b.status === 'scheduled' ? ' · ' + when(b.scheduled_at) : '')));
      if (b.paused_reason) tr.lastChild.appendChild(el('div', 'muted small', b.paused_reason));
      tr.appendChild(resultCell(b));
      var act = el('td');
      if (b.status === 'paused') {
        var more = el('button', 'primary', 'Continue');
        more.addEventListener('click', function () {
          if (!window.confirm('Send "' + b.name + '" to the rest of the list? Meta charges for each message.')) return;
          api('POST', '/whatsapp/broadcasts/' + b.id + '/resume', {}).then(WA.views.broadcasts).catch(function (e) { $('bc-msg').textContent = firstError(e); });
        });
        act.appendChild(more);
      }
      if (b.status === 'draft') {
        var go = el('button', 'primary', 'Start');
        go.addEventListener('click', function () {
          var whenText = b.scheduled_at ? 'on ' + when(b.scheduled_at) : 'now';
          var again = { weekly: ' It then goes out again every week, to whoever matches then, until you cancel the next round.', monthly: ' It then goes out again every month, to whoever matches then, until you cancel the next round.' }[b.repeat] || '';
          if (!window.confirm('Send "' + b.name + '" to ' + b.total + ' people on WhatsApp ' + whenText + '? Meta charges for each message, and sent messages cannot be taken back.' + again)) return;
          var test = 0;
          if (b.total > 100) {
            var ans = window.prompt('Send a small test batch first? Type how many people (for example 50), then check the results and press Continue. Leave empty to send to everyone.', '50');
            if (ans === null) return;
            test = Math.max(0, parseInt(ans, 10) || 0);
          }
          api('POST', '/whatsapp/broadcasts/' + b.id + '/start', { confirm: true, test_size: test })
            .then(function () { $('bc-msg').textContent = 'Started. Messages go out over the next few minutes.'; WA.views.broadcasts(); })
            .catch(function (e) { $('bc-msg').textContent = firstError(e); });
        });
        act.appendChild(go);
      }
      if (b.status === 'draft' || b.status === 'scheduled' || b.status === 'sending' || b.status === 'paused') {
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

  /* ---------- Settings: Meta setup, WhatsApp profile, Call us, blue tick, saved replies ---------- */
  var setState = { gateway: null, data: null };
  WA.views.settings = function () { loadSettings(); loadQuickReplies(); };

  function loadSettings() {
    $('set-msg').textContent = 'Checking with Meta…';
    api('GET', '/whatsapp/settings' + (setState.gateway ? '?gateway_config_id=' + setState.gateway : '')).then(function (d) {
      setState.data = d; setState.gateway = d.gateway_config_id;
      $('set-msg').textContent = '';
      var sel = $('set-number'); sel.textContent = '';
      (d.numbers || []).forEach(function (n) { var o = el('option', '', n.label); o.value = n.id; sel.appendChild(o); });
      if (!(d.numbers || []).length) sel.appendChild(el('option', '', 'No number linked yet'));
      if (d.gateway_config_id) sel.value = d.gateway_config_id;
      renderMeta(d); renderProfile(d); renderBlue(d);
      var call = $('set-call');
      call.call_number.value = d.call_number || '';
      call.call_number.disabled = !d.can_change_call_number;
      call.querySelector('button').disabled = !d.can_change_call_number;
      renderAddon(d.addon_billing);
      renderSpend(d.spend);
    }).catch(function (e) { $('set-msg').textContent = firstError(e); });
  }
  $('set-number').addEventListener('change', function () { setState.gateway = Number(this.value) || null; loadSettings(); });
  $('set-refresh').addEventListener('click', loadSettings);

  var WORDS = {
    APPROVED: ['Approved', 'ok'], AVAILABLE_WITHOUT_REVIEW: ['Can be used, review later', 'ok'], PENDING_REVIEW: ['In review with Meta', 'warn'], DECLINED: ['Not approved', 'bad'], EXPIRED: ['Expired', 'bad'], NONE: ['Not set', 'warn'],
    GREEN: ['High', 'ok'], YELLOW: ['Medium', 'warn'], RED: ['Low', 'bad'], UNKNOWN: ['Not rated yet', 'warn'], NA: ['Not rated yet', 'warn'],
    VERIFIED: ['Verified', 'ok'], NOT_VERIFIED: ['Not verified', 'bad'], EXPIRED_CODE: ['Expired', 'bad'],
    CONNECTED: ['Connected', 'ok'], PENDING: ['Pending', 'warn'], DISCONNECTED: ['Disconnected', 'bad'], FLAGGED: ['Flagged', 'bad'], RESTRICTED: ['Restricted', 'bad'],
    TIER_50: ['50 people a day', 'warn'], TIER_250: ['250 people a day', 'warn'], TIER_1K: ['1,000 people a day', 'ok'], TIER_10K: ['10,000 people a day', 'ok'], TIER_100K: ['100,000 people a day', 'ok'], TIER_UNLIMITED: ['No limit', 'ok'],
  };
  function word(v) { var w = WORDS[String(v || '').toUpperCase()]; var s = el('span', w ? w[1] : '', w ? w[0] : (v ? String(v) : '\u2014')); return s; }
  function yes(b, good, missing) { return el('span', b ? 'ok' : 'bad', b ? (good || 'Saved') : (missing || 'Missing')); }

  function renderMeta(d) {
    var box = $('set-meta-body'); box.textContent = ''; box.className = '';
    if (!d.setup) { box.appendChild(el('p', 'muted', 'No WhatsApp number is linked yet. Link it in the Number tab with the permanent key and PIN.')); return; }
    var st = d.status || {}, su = d.setup;
    var dl = el('dl', 'kv');
    function row(k, v) { dl.appendChild(el('dt', '', k)); var dd = el('dd'); if (typeof v === 'string') dd.textContent = v; else dd.appendChild(v); dl.appendChild(dd); }
    if (st.ok) {
      row('Number', st.display_phone_number || '\u2014');
      row('Name customers see', (st.verified_name || '\u2014'));
      row('Name review', word(st.name_status));
      row('Number status', word(st.status || st.code_verification_status));
      row('Quality', word(st.quality_rating));
      row('Can start chats with', word(st.messaging_limit_tier));
      row('Blue tick', el('span', st.is_official_business_account ? 'ok' : 'muted', st.is_official_business_account ? 'Yes' : 'Not yet'));
    } else {
      row('Meta says', el('span', 'bad', st.error || 'Could not read the number from Meta.'));
    }
    row('Phone number id', su.phone_number_id || '\u2014');
    row('WhatsApp account id', su.waba_id || '\u2014');
    row('Permanent key', yes(su.access_token_saved));
    row('App secret (checks webhooks)', yes(su.app_secret_saved));
    row('Webhook verify text', yes(su.verify_token_saved));
    row('Meta app id', yes(su.app_id_saved));
    row('Templates', su.templates.approved + ' of ' + su.templates.total + ' approved' + (su.templates.pending ? ', ' + su.templates.pending + ' with Meta' : '') + (su.templates.rejected ? ', ' + su.templates.rejected + ' not approved' : ''));
    row('Last customer message', su.last_customer_message_at ? when(su.last_customer_message_at) : 'None yet');
    box.appendChild(dl);
    var wh = el('div'); wh.appendChild(el('div', 'small muted', 'Webhook address (Meta app \u2192 WhatsApp \u2192 Configuration)'));
    var cr = el('div', 'copy-row'); var inp = el('input'); inp.readOnly = true; inp.value = d.webhook_url; cr.appendChild(inp);
    var cb = el('button', 'secondary', 'Copy'); cb.type = 'button'; cb.addEventListener('click', function () { inp.select(); try { navigator.clipboard.writeText(inp.value); } catch (x) { document.execCommand('copy'); } cb.textContent = 'Copied'; });
    cr.appendChild(cb); wh.appendChild(cr); box.appendChild(wh);
  }

  function renderProfile(d) {
    var f = $('set-profile'), p = d.profile || {};
    var vs = f.vertical; vs.textContent = '';
    var none = el('option', '', 'Choose\u2026'); none.value = ''; vs.appendChild(none);
    Object.keys(d.verticals || {}).forEach(function (k) { var o = el('option', '', d.verticals[k]); o.value = k; vs.appendChild(o); });
    var ok = !!(d.gateway_config_id && p.ok);
    Array.prototype.forEach.call(f.elements, function (x) { x.disabled = !ok; });
    $('set-photo-file').disabled = !ok;
    if (!ok) { $('set-photo').removeAttribute('src'); if (d.gateway_config_id && p.error) $('set-msg').textContent = 'Profile: ' + p.error; return; }
    f.about.value = p.about || ''; f.description.value = p.description || ''; f.address.value = p.address || ''; f.email.value = p.email || '';
    f.website1.value = (p.websites || [])[0] || ''; f.website2.value = (p.websites || [])[1] || '';
    f.vertical.value = p.vertical && d.verticals[p.vertical] ? p.vertical : '';
    if (p.profile_picture_url && /^https:\/\//.test(p.profile_picture_url)) $('set-photo').src = p.profile_picture_url; else $('set-photo').removeAttribute('src');
  }

  $('set-profile').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target;
    var body = { gateway_config_id: setState.gateway, about: f.about.value.trim(), description: f.description.value.trim(), address: f.address.value.trim(), email: f.email.value.trim() || null,
      websites: [f.website1.value.trim(), f.website2.value.trim()].filter(Boolean), vertical: f.vertical.value || null };
    $('set-msg').textContent = 'Saving to WhatsApp…';
    api('PUT', '/whatsapp/settings/profile', body).then(function (r) { $('set-msg').textContent = r.message; }).catch(function (e) { $('set-msg').textContent = firstError(e); });
  });
  $('set-photo-file').addEventListener('change', function () {
    var file = this.files[0]; if (!file) return;
    var fd = new FormData(); fd.append('file', file); fd.append('gateway_config_id', setState.gateway);
    $('set-msg').textContent = 'Uploading the photo to WhatsApp…';
    $('set-photo').src = URL.createObjectURL(file);
    api('POST', '/whatsapp/settings/photo', fd).then(function (r) { $('set-msg').textContent = r.message; }).catch(function (e) { $('set-msg').textContent = firstError(e); });
  });
  // Monthly spend limit with Meta: this month's estimate, the limit and the alert level (WhatsAppSpend).
  function rupees(v) { return '\u20b9' + Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 }); }
  function renderSpend(sp) {
    var box = $('set-spend');
    box.hidden = !sp;
    if (!sp) return;
    var body = $('spend-body'); body.textContent = '';
    var month = new Date(sp.period + '-01T00:00:00').toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });
    var head = el('p', sp.reached ? 'bad' : (sp.percent !== null && sp.percent >= sp.alert_percent ? 'warn' : ''),
      sp.monthly_limit > 0
        ? 'About ' + rupees(sp.total) + ' of ' + rupees(sp.monthly_limit) + ' used in ' + month + ' (' + sp.percent + '%).' + (sp.reached ? ' Offers are paused until next month.' : '')
        : 'About ' + rupees(sp.total) + ' used in ' + month + '. No limit is set.');
    body.appendChild(head);
    if (sp.monthly_limit > 0) {
      var bar = el('div'); bar.style.cssText = 'height:8px;border-radius:4px;background:#eee;overflow:hidden';
      var fill = el('div'); fill.style.cssText = 'height:100%;width:' + Math.min(100, sp.percent) + '%;background:' + (sp.reached ? '#b00020' : (sp.percent >= sp.alert_percent ? '#a05a00' : '#0a7a2f'));
      bar.appendChild(fill); body.appendChild(bar);
    }
    var names = { marketing: 'Offers', utility: 'Booking updates', authentication: 'Codes', service: 'Replies' };
    var dl = el('dl', 'kv');
    Object.keys(names).forEach(function (k) {
      dl.appendChild(el('dt', '', names[k]));
      var txt = sp.counts[k].toLocaleString('en-IN') + ' \u00b7 ' + rupees(sp.costs[k]) + ' (' + '\u20b9' + sp.rates[k] + ' each)';
      if (k === 'service') txt += ' \u00b7 ' + sp.service_free_left.toLocaleString('en-IN') + ' free left';
      dl.appendChild(el('dd', '', txt));
    });
    dl.appendChild(el('dt', '', 'GST (' + sp.rates.gst_percent + '%)')); dl.appendChild(el('dd', '', rupees(sp.gst)));
    body.appendChild(dl);
    body.appendChild(el('p', 'muted', 'An estimate from the messages the CRM sent. Meta\u2019s invoice in WhatsApp Manager is the final figure.'));
    var f = $('spend-form');
    f.monthly_limit.value = sp.monthly_limit || 0;
    f.alert_percent.value = sp.alert_percent;
    var r = $('spend-rates');
    ['marketing', 'utility', 'authentication', 'service', 'service_free', 'gst_percent'].forEach(function (k) { r[k].value = sp.rates[k]; r[k].disabled = !sp.can_change_rates; });
    r.querySelector('button').hidden = !sp.can_change_rates;
  }
  $('spend-form').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target;
    api('PUT', '/whatsapp/settings/spend-cap', { gateway_config_id: setState.gateway, monthly_limit: Number(f.monthly_limit.value) || 0, alert_percent: Number(f.alert_percent.value) || 80 })
      .then(function (res) { $('set-msg').textContent = res.message; renderSpend(res.spend); })
      .catch(function (e) { $('set-msg').textContent = firstError(e); });
  });
  $('spend-rates').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var r = ev.target, f = $('spend-form'), rates = {};
    ['marketing', 'utility', 'authentication', 'service', 'service_free', 'gst_percent'].forEach(function (k) { rates[k] = Number(r[k].value); });
    api('PUT', '/whatsapp/settings/spend-cap', { gateway_config_id: setState.gateway, monthly_limit: Number(f.monthly_limit.value) || 0, alert_percent: Number(f.alert_percent.value) || 80, rates: rates })
      .then(function (res) { $('set-msg').textContent = 'Rates saved.'; renderSpend(res.spend); })
      .catch(function (e) { $('set-msg').textContent = firstError(e); });
  });

  // WhatsApp add-on fees: the platform switch and this month's list (FyndMyTrip super admin only).
  var ADDON_STATUS = { charged: ['Paid from wallet', 'ok'], due: ['Due: wallet too low', 'bad'], to_invoice: ['To invoice', 'warn'], invoiced: ['Invoiced', 'ok'] };
  function renderAddon(b) {
    var box = $('set-addon');
    box.hidden = !b;
    if (!b) return;
    $('addon-wallet').checked = !!b.wallet_charging;
    var list = $('addon-list'); list.textContent = '';
    var month = new Date(b.period + '-01T00:00:00').toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });
    list.appendChild(el('p', 'muted', (b.tenants_on === 1 ? '1 tenant has' : b.tenants_on + ' tenants have') + ' the add-on, ' + b.by_wallet + ' billed by wallet. Fees for ' + month + ':'));
    if (!b.charges.length) { list.appendChild(el('p', 'muted', 'No fees recorded this month yet. The list fills at the next daily run.')); return; }
    b.charges.forEach(function (c) {
      var st = ADDON_STATUS[c.status] || [c.status, ''];
      var row = el('div', 'copy-row');
      row.appendChild(el('span', '', c.tenant + ' \u00b7 \u20b9' + Math.round(c.amount).toLocaleString('en-IN') + ' \u00b7 '));
      row.appendChild(el('span', st[1], st[0]));
      if (c.note) row.appendChild(el('span', 'muted', ' ' + c.note));
      if (c.status === 'to_invoice' || c.status === 'due') {
        var btn = el('button', 'secondary', 'Mark invoiced'); btn.type = 'button';
        btn.addEventListener('click', function () {
          btn.disabled = true;
          api('POST', '/whatsapp/settings/addon-charges/' + c.id + '/invoiced').then(function (r) { renderAddon(r.addon_billing); })
            .catch(function (e) { btn.disabled = false; $('set-msg').textContent = firstError(e); });
        });
        row.appendChild(btn);
      }
      list.appendChild(row);
    });
  }
  $('addon-wallet').addEventListener('change', function () {
    var box = this;
    box.disabled = true;
    api('PUT', '/whatsapp/settings', { addon_wallet_charging: box.checked })
      .then(function (r) { $('set-msg').textContent = r.message; renderAddon(r.addon_billing); })
      .catch(function (e) { box.checked = !box.checked; $('set-msg').textContent = firstError(e); })
      .then(function () { box.disabled = false; });
  });

  $('set-call').addEventListener('submit', function (ev) {
    ev.preventDefault();
    api('PUT', '/whatsapp/settings', { call_number: ev.target.call_number.value.trim() || null })
      .then(function (r) { $('set-msg').textContent = r.message; })
      .catch(function (e) { $('set-msg').textContent = firstError(e); });
  });

  // What Meta asks for before it gives the blue tick, and where this number stands.
  function renderBlue(d) {
    var box = $('set-blue'); box.textContent = '';
    var st = d.status || {};
    if (st.is_official_business_account) { box.appendChild(el('p', 'ok', 'This number has the blue tick.')); return; }
    box.appendChild(el('p', 'small', 'Meta gives the blue tick free of charge to well-known brands. You request it in WhatsApp Manager (the number \u2192 Profile \u2192 Submit request). Before you do:'));
    var ol = el('ol', 'steps');
    function step(done, text) { var li = el('li'); li.appendChild(el('span', done === true ? 'ok' : (done === false ? 'bad' : 'warn'), done === true ? '\u2713 ' : (done === false ? '\u2717 ' : '\u2022 '))); li.appendChild(document.createTextNode(text)); ol.appendChild(li); }
    step(st.name_status ? st.name_status === 'APPROVED' : null, 'The display name "FyndMyTrip" is approved by Meta (now: ' + (WORDS[String(st.name_status || '').toUpperCase()] || [st.name_status || 'unknown'])[0] + ').');
    step(null, 'The number has been on the WhatsApp Business Platform for at least 30 days (FyndMyTrip\u2019s was added on 25 December 2026, so from 24 January 2027).');
    step(null, 'Afynd Private Limited is verified in Meta Business settings (Security centre \u2192 Business verification).');
    step(null, 'Two-step verification (the 6-digit PIN) is on for the number.');
    step(null, 'The profile is complete: logo, description, address, email and website.');
    step(null, 'Two to five news articles about FyndMyTrip from known news sites (not paid or press-release sites), ready to paste as links.');
    box.appendChild(ol);
    box.appendChild(el('p', 'muted small', 'Meta does not charge for the request. It usually answers within a few days to a few weeks. If it says no, you can ask again after 30 days.'));
  }

  // Saved replies editor
  var qrRows = [];
  function loadQuickReplies() {
    api('GET', '/whatsapp/quick-replies').then(function (r) { qrRows = (r.data || []).slice(); renderQr(r.can_manage); }).catch(function () {});
  }
  function renderQr(canManage) {
    var box = $('qr-list'); box.textContent = '';
    qrRows.forEach(function (r, i) {
      var row = el('div', 'qr-row');
      var t = el('input'); t.value = r.title; t.maxLength = 40; t.placeholder = 'Name'; t.disabled = !canManage; t.addEventListener('input', function () { r.title = t.value; });
      var x = el('textarea'); x.rows = 2; x.value = r.text; x.maxLength = 1000; x.disabled = !canManage; x.addEventListener('input', function () { r.text = x.value; });
      var del = el('button', 'link', 'Remove'); del.type = 'button'; del.disabled = !canManage; del.addEventListener('click', function () { qrRows.splice(i, 1); renderQr(canManage); });
      row.appendChild(t); row.appendChild(x); row.appendChild(del); box.appendChild(row);
    });
    $('qr-add').disabled = !canManage; $('qr-save').disabled = !canManage;
    $('qr-add').onclick = function () { qrRows.push({ title: '', text: '' }); renderQr(canManage); };
  }
  $('qr-save').addEventListener('click', function () {
    var rows = qrRows.map(function (r) { return { title: (r.title || '').trim(), text: (r.text || '').trim() }; }).filter(function (r) { return r.title && r.text; });
    api('PUT', '/whatsapp/quick-replies', { replies: rows }).then(function (r) { qrRows = r.data; $('set-msg').textContent = r.message; if (WA.resetReplies) WA.resetReplies(); loadQuickReplies(); })
      .catch(function (e) { $('set-msg').textContent = firstError(e); });
  });
})();
