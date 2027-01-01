/*
 * FyndMyTrip portal: CRM lead to cash (Jan 2027). Built into frontend/fmt-crm.js by
 * tools/crm-pipeline/patch_crm.py.
 *
 *   /admin/leads          Leads: stage, owner, follow-up, filters, add a lead, CSV; every row opens.
 *   /admin/leads/:id      One lead: what the lead gave, stage and owner, follow-up, notes and calls,
 *                         convert to prospect, quote, payment requests, the booking, full history.
 *   /payment-requests     Payment requests: every link, its status and booking; send again, cancel, new.
 *   /pay/:token           The customer's payment page (no sign-in): price lines, pay by gateway, receipt.
 *
 * Every rule lives in the API (backend/app/Domains/Crm, routes/crm_staff.php, routes/crm_public.php);
 * these screens only show and send what the API answers.
 *
 *   FMTCrm.mount(el, 'leads' | 'lead' | 'requests' | 'pay')
 */
(function () {
  'use strict';
  if (window.FMTCrm) return;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function money(v) { var n = Number(v || 0); return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function when(d) { return d ? new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''; }
  function day(d) { return d ? new Date(String(d).length === 10 ? d + 'T00:00:00' : d).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : ''; }
  function errText(e) { var d = e && e.response && e.response.data; if (d && d.errors) { var f = Object.values(d.errors)[0]; return Array.isArray(f) ? f[0] : f; } return (d && d.message) || (e && e.message) || 'Something went wrong. Try again.'; }
  function api() { return window.FMTApi; }
  function go(path) { history.pushState({}, '', path); window.dispatchEvent(new PopStateEvent('popstate')); }
  function num(v) { var n = parseFloat(v); return isFinite(n) ? n : 0; }

  var STAGES = { new: ['New', 'cr-info'], contacted: ['Contacted', 'cr-info'], prospect: ['Prospect', 'cr-wait'], quoted: ['Quoted', 'cr-wait'], payment_requested: ['Payment requested', 'cr-wait'], won: ['Won', 'cr-ok'], lost: ['Lost', 'cr-bad'] };
  var SOURCES = { holiday_itinerary: 'Holiday itinerary', visa_checklist: 'Visa checklist', visa_apply: 'Visa apply', assistant: 'Travel assistant', manual: 'Added by staff' };
  var PR_STATUS = { draft: ['Not sent yet', 'cr-info'], sent: ['Sent', 'cr-wait'], viewed: ['Opened by customer', 'cr-wait'], paid: ['Paid', 'cr-ok'], expired: ['Expired', 'cr-bad'], cancelled: ['Cancelled', 'cr-bad'] };
  var MODULES = { visa: 'Visa', holiday: 'Holiday', flight: 'Flight', hotel: 'Hotel', bus: 'Bus', cab: 'Cab', insurance: 'Insurance', cruise: 'Cruise', activity: 'Activity' };
  var KINDS = { note: 'Note', call: 'Call', email: 'Email', whatsapp: 'WhatsApp', meeting: 'Meeting', stage: 'Stage', assign: 'Owner', follow_up: 'Follow-up', quote: 'Quote', payment_request: 'Payment link', payment: 'Payment' };
  function tag(map, k) { var x = map[k] || [k, 'cr-info']; return '<span class="cr-tag ' + x[1] + '">' + esc(x[0]) + '</span>'; }
  function opts(map, sel) { return Object.keys(map).map(function (k) { return '<option value="' + k + '"' + (k === sel ? ' selected' : '') + '>' + esc(Array.isArray(map[k]) ? map[k][0] : map[k]) + '</option>'; }).join(''); }

  var CSS = '.cr{font-size:14px;color:#0f172a;max-width:1180px;margin:0 auto}.cr h1{font-size:22px;font-weight:700;margin:0 0 4px;color:#1e1b4b}.cr h2{font-size:16px;font-weight:700;margin:0 0 10px}.cr-lead{color:#475569;margin:0 0 14px}'
    + '.cr-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;margin:0 0 12px}.cr-row{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end}'
    + '.cr-btn{border:0;border-radius:8px;padding:8px 14px;font-weight:600;cursor:pointer;background:var(--fmt-primary,#ff234f);color:#fff;font-size:14px;text-decoration:none;display:inline-block}.cr-btn.sec{background:#f1f5f9;color:#0f172a}.cr-btn.ghost{background:transparent;color:#1d4ed8;padding:4px 6px}.cr-btn:disabled{opacity:.5;cursor:default}'
    + '.cr-in{border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font-size:14px;min-width:0;width:100%;box-sizing:border-box;background:#fff}.cr label{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;color:#334155}'
    + '.cr-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:10px}.cr table{width:100%;border-collapse:collapse;font-size:13px}.cr th{text-align:left;color:#64748b;font-weight:600;border-bottom:1px solid #e2e8f0;padding:8px 6px;white-space:nowrap}'
    + '.cr td{border-bottom:1px solid #f1f5f9;padding:8px 6px;vertical-align:top}.cr tr.cr-click{cursor:pointer}.cr tr.cr-click:hover td{background:#f8fafc}.cr-tag{display:inline-block;border-radius:999px;padding:2px 9px;font-size:12px;font-weight:600;white-space:nowrap}'
    + '.cr-ok{background:#ecfdf5;color:#047857}.cr-wait{background:#fffbeb;color:#92400e}.cr-bad{background:#fff1f2;color:#be123c}.cr-info{background:#eff6ff;color:#1d4ed8}.cr-msg{border-radius:8px;padding:10px 12px;margin:0 0 10px}'
    + '.cr-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 12px}.cr-tab{border:0;border-radius:999px;padding:6px 12px;background:#f1f5f9;cursor:pointer;font-size:13px}.cr-tab.on{background:#1e1b4b;color:#fff}'
    + '.cr-num{text-align:right;white-space:nowrap}.cr-scroll{overflow-x:auto}.cr-cols{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.cr-dl{display:grid;grid-template-columns:140px 1fr;gap:6px 10px;margin:0}.cr-dl dt{color:#64748b}.cr-dl dd{margin:0;word-break:break-word}'
    + '.cr-time{list-style:none;padding:0;margin:0}.cr-time li{border-left:2px solid #e2e8f0;padding:0 0 12px 12px;position:relative}.cr-time li:before{content:"";position:absolute;left:-6px;top:3px;width:10px;height:10px;border-radius:50%;background:#cbd5e1}'
    + '.cr-time small{color:#64748b}.cr-sum{background:#f8fafc;border-radius:10px;padding:10px 12px}.cr-sum div{display:flex;justify-content:space-between;gap:12px;padding:3px 0}.cr-sum .tot{border-top:1px solid #e2e8f0;margin-top:4px;padding-top:6px;font-weight:700}'
    + '.cr-muted{color:#64748b;font-size:12px}.cr-pager{display:flex;justify-content:flex-end;align-items:center;gap:8px;margin-top:10px}.cr-head{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:flex-start;gap:10px;margin:0 0 12px}'
    + '.cr-pay{max-width:520px;margin:24px auto;padding:0 12px}.cr-pay .cr-card{padding:20px}.cr-methods{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:8px;margin:10px 0}.cr-method{border:1px solid #cbd5e1;border-radius:10px;padding:10px;display:flex;gap:8px;align-items:center;font-weight:600;font-size:13px;cursor:pointer}'
    + '.cr-method input{margin:0}.cr-big{font-size:26px;font-weight:800;color:#1e1b4b}'
    + '@media (max-width:760px){.cr-cols{grid-template-columns:1fr}.cr-dl{grid-template-columns:110px 1fr}.cr table.cr-cards thead{display:none}.cr table.cr-cards tr{display:block;border:1px solid #e2e8f0;border-radius:10px;margin:0 0 8px;padding:6px}'
    + '.cr table.cr-cards td{display:flex;justify-content:space-between;gap:10px;border:0;padding:4px 6px;text-align:right}.cr table.cr-cards td:before{content:attr(data-l);color:#64748b;font-weight:600;text-align:left}}';
  function style() { if (document.getElementById('cr-css')) return; var s = document.createElement('style'); s.id = 'cr-css'; s.textContent = CSS; document.head.appendChild(s); }
  function msg(el, text, ok) { el.innerHTML = text ? '<div class="cr-msg ' + (ok ? 'cr-ok' : 'cr-bad') + '" role="' + (ok ? 'status' : 'alert') + '">' + esc(text) + '</div>' : ''; if (text) el.scrollIntoView({ block: 'nearest' }); }
  function copy(text, el) {
    var done = function () { if (el) { var t = el.textContent; el.textContent = 'Copied ✓'; setTimeout(function () { el.textContent = t; }, 1500); } };
    if (navigator.clipboard) navigator.clipboard.writeText(text).then(done, function () { prompt('Copy this link', text); });
    else prompt('Copy this link', text);
  }

  /* ---------------- Leads list ---------------- */
  function leads(root) {
    var st = { page: 1, per: 25, stage: 'all', source: 'all', assigned: '', follow: '', q: '', from: '', to: '' }, timer = null;
    root.innerHTML = '<div class="cr"><div class="cr-head"><div><h1>Leads</h1><p class="cr-lead">People who asked for a holiday itinerary, a visa checklist, started a visa application, or that your team added. Open a lead to work it through to a paid booking. Use for offers only where "Offers" says yes.</p></div>'
      + '<div class="cr-row"><button type="button" class="cr-btn sec" id="cr-csv">Export CSV</button><button type="button" class="cr-btn" id="cr-add">Add a lead</button></div></div>'
      + '<div id="cr-m"></div><div id="cr-new"></div><div class="cr-tabs" id="cr-tabs"></div>'
      + '<div class="cr-card"><div class="cr-grid">'
      + '<label>Search<input class="cr-in" id="cr-q" placeholder="Name, email, phone, holiday or country"></label>'
      + '<label>Source<select class="cr-in" id="cr-src"><option value="all">All sources</option>' + opts(SOURCES) + '</select></label>'
      + '<label>Owner<select class="cr-in" id="cr-own"><option value="">Everyone</option><option value="me">Mine</option><option value="none">Not assigned</option></select></label>'
      + '<label>Follow-up<select class="cr-in" id="cr-fu"><option value="">Any</option><option value="due">Due today or late</option></select></label>'
      + '<label>From<input class="cr-in" type="date" id="cr-from"></label><label>To<input class="cr-in" type="date" id="cr-to"></label>'
      + '</div></div><div id="cr-list"></div></div>';
    var $ = function (s) { return root.querySelector(s); }, m = $('#cr-m');
    $('#cr-tabs').innerHTML = [['all', 'All']].concat(Object.keys(STAGES).map(function (k) { return [k, STAGES[k][0]]; })).map(function (t) { return '<button type="button" class="cr-tab" data-s="' + t[0] + '">' + t[1] + '</button>'; }).join('');
    $('#cr-tabs').addEventListener('click', function (e) { var s = e.target.getAttribute('data-s'); if (s) { st.stage = s; st.page = 1; load(); } });
    $('#cr-q').addEventListener('input', function () { clearTimeout(timer); var v = this.value; timer = setTimeout(function () { st.q = v.trim(); st.page = 1; load(); }, 300); });
    [['#cr-src', 'source'], ['#cr-own', 'assigned'], ['#cr-fu', 'follow'], ['#cr-from', 'from'], ['#cr-to', 'to']].forEach(function (p) { $(p[0]).addEventListener('change', function () { st[p[1]] = this.value; st.page = 1; load(); }); });
    function params() { return { page: st.page, per_page: st.per, stage: st.stage, source: st.source, assigned: st.assigned || undefined, follow_up: st.follow || undefined, q: st.q || undefined, from: st.from || undefined, to: st.to || undefined }; }
    $('#cr-csv').onclick = function () {
      var b = this; b.disabled = true;
      api().get('/leads/export', { params: Object.assign(params(), { page: undefined }), responseType: 'blob' }).then(function (r) {
        var a = document.createElement('a'); a.href = URL.createObjectURL(r.data); a.download = 'leads.csv'; document.body.appendChild(a); a.click(); a.remove();
      }).catch(function (e) { msg(m, errText(e)); }).then(function () { b.disabled = false; });
    };
    $('#cr-add').onclick = function () { addForm($('#cr-new'), function (lead) { go('/admin/leads/' + lead.id); }); };
    function load() {
      [].forEach.call(root.querySelectorAll('.cr-tab'), function (b) { b.classList.toggle('on', b.getAttribute('data-s') === st.stage); });
      var list = $('#cr-list'); list.innerHTML = '<div class="cr-card">Loading leads…</div>';
      api().get('/leads', { params: params() }).then(function (r) { draw(r.data); }).catch(function (e) { list.innerHTML = ''; msg(m, errText(e)); });
    }
    function draw(d) {
      var rows = d.data || [], list = $('#cr-list');
      if (!rows.length) { list.innerHTML = '<div class="cr-card">No leads match these filters.</div>'; return; }
      var start = (d.current_page - 1) * d.per_page;
      list.innerHTML = '<div class="cr-card cr-scroll"><table class="cr-cards"><thead><tr><th>S.No</th><th>Date</th><th>Source</th><th>For</th><th>Name</th><th>Email / phone</th><th>Stage</th><th>Owner</th><th>Follow-up</th><th>Offers</th><th></th></tr></thead><tbody>'
        + rows.map(function (l, i) {
          var late = l.follow_up_at && new Date(l.follow_up_at) < new Date() && l.stage !== 'won' && l.stage !== 'lost';
          return '<tr class="cr-click" data-id="' + l.id + '"><td data-l="S.No">' + (start + i + 1) + '</td><td data-l="Date">' + when(l.created_at) + '</td><td data-l="Source">' + esc(SOURCES[l.source] || l.source) + '</td><td data-l="For">' + esc(l.subject || '—') + '</td>'
            + '<td data-l="Name"><strong>' + esc(l.name) + '</strong></td><td data-l="Contact">' + esc(l.email || '') + (l.phone ? '<br><span class="cr-muted">' + esc(l.phone) + '</span>' : '') + '</td>'
            + '<td data-l="Stage">' + tag(STAGES, l.stage || 'new') + '</td><td data-l="Owner">' + esc(l.assignee ? l.assignee.name : '—') + '</td>'
            + '<td data-l="Follow-up">' + (l.follow_up_at ? '<span class="' + (late ? 'cr-tag cr-bad' : '') + '">' + when(l.follow_up_at) + '</span>' : '—') + '</td>'
            + '<td data-l="Offers">' + (l.marketing_consent ? '<span class="cr-tag cr-ok">Yes</span>' : 'No') + '</td>'
            + '<td><a class="cr-btn sec" href="/admin/leads/' + l.id + '" data-open="' + l.id + '">View details</a></td></tr>';
        }).join('') + '</tbody></table>'
        + '<div class="cr-pager"><span class="cr-muted">Showing ' + (start + 1) + '–' + (start + rows.length) + ' of ' + d.total + '</span>'
        + '<select class="cr-in" id="cr-per" style="width:auto">' + [25, 50, 100].map(function (n) { return '<option' + (n === st.per ? ' selected' : '') + '>' + n + '</option>'; }).join('') + '</select>'
        + '<button type="button" class="cr-btn sec" id="cr-prev"' + (d.current_page <= 1 ? ' disabled' : '') + '>Previous</button><button type="button" class="cr-btn sec" id="cr-next"' + (d.current_page >= d.last_page ? ' disabled' : '') + '>Next</button></div></div>';
      $('#cr-prev').onclick = function () { st.page--; load(); }; $('#cr-next').onclick = function () { st.page++; load(); };
      $('#cr-per').onchange = function () { st.per = Number(this.value); st.page = 1; load(); };
    }
    $('#cr-list').addEventListener('click', function (e) {
      var tr = e.target.closest('tr[data-id]'); if (!tr || e.target.closest('a[href^="mailto"]')) return;
      e.preventDefault(); go('/admin/leads/' + tr.getAttribute('data-id'));
    });
    load();
  }

  function addForm(box, onDone) {
    if (box.innerHTML) { box.innerHTML = ''; return; }
    box.innerHTML = '<div class="cr-card"><h2>Add a lead</h2><div id="cr-am"></div><div class="cr-grid">'
      + '<label>Full name<input class="cr-in" id="a-name"></label><label>Email<input class="cr-in" id="a-email" type="email"></label><label>Mobile (with country code)<input class="cr-in" id="a-phone" placeholder="+91 98400 00000"></label>'
      + '<label>Service<select class="cr-in" id="a-mod"><option value="">Not sure yet</option>' + opts(MODULES) + '</select></label><label>For (place, country or package)<input class="cr-in" id="a-sub"></label><label>Expected value (₹)<input class="cr-in" id="a-val" type="number" min="0"></label>'
      + '</div><label style="margin-top:10px">Note<textarea class="cr-in" id="a-note" rows="2" placeholder="How they reached us, what they want"></textarea></label>'
      + '<p class="cr-row" style="margin-top:10px"><button type="button" class="cr-btn" id="a-save">Save lead</button><button type="button" class="cr-btn sec" id="a-x">Close</button></p></div>';
    var q = function (s) { return box.querySelector(s); };
    q('#a-x').onclick = function () { box.innerHTML = ''; };
    q('#a-save').onclick = function () {
      var b = this; b.disabled = true;
      api().post('/leads', { name: q('#a-name').value.trim(), email: q('#a-email').value.trim() || undefined, phone: q('#a-phone').value.trim() || undefined, module: q('#a-mod').value || undefined,
        subject: q('#a-sub').value.trim() || undefined, estimated_value: q('#a-val').value || undefined, note: q('#a-note').value.trim() || undefined })
        .then(function (r) { onDone(r.data.data); }).catch(function (e) { msg(q('#cr-am'), errText(e)); b.disabled = false; });
    };
  }

  /* ---------------- One lead ---------------- */
  function lead(root) {
    var id = Number((location.pathname.match(/\/admin\/leads\/(\d+)/) || [])[1]);
    var L = null, opt = null;
    root.innerHTML = '<div class="cr"><p><a href="/admin/leads" id="cr-back" class="cr-btn ghost">← All leads</a></p><div id="cr-m"></div><div id="cr-top"></div><div id="cr-panel"></div><div id="cr-body"><div class="cr-card">Loading the lead…</div></div></div>';
    var m = root.querySelector('#cr-m'), body = root.querySelector('#cr-body'), top = root.querySelector('#cr-top'), panel = root.querySelector('#cr-panel');
    root.querySelector('#cr-back').onclick = function (e) { e.preventDefault(); go('/admin/leads'); };
    function load(note, ok) {
      Promise.all([api().get('/leads/' + id), opt ? Promise.resolve(null) : api().get('/payment-requests/form-options')]).then(function (rs) {
        L = rs[0].data.data; if (rs[1]) opt = rs[1].data.data; draw(); if (note) msg(m, note, ok !== false);
      }).catch(function (e) { body.innerHTML = ''; msg(m, errText(e)); });
    }
    function draw() {
      var d = L.details || {}, closed = L.stage === 'won' || L.stage === 'lost';
      var digits = String(L.phone || '').replace(/\D/g, '');
      top.innerHTML = '<div class="cr-head"><div><h1>' + esc(L.name) + ' ' + tag(STAGES, L.stage) + '</h1><p class="cr-lead">' + esc(SOURCES[L.source] || L.source) + (L.subject ? ' · ' + esc(L.subject) : '') + ' · came in ' + when(L.created_at) + '</p></div>'
        + '<div class="cr-row">' + (!closed && (L.stage === 'new' || L.stage === 'contacted') ? '<button type="button" class="cr-btn sec" data-act="convert">Make a prospect</button>' : '')
        + (!closed ? '<button type="button" class="cr-btn sec" data-act="quote">Make a quote</button><button type="button" class="cr-btn" data-act="pay">Ask for payment</button>' : '') + '</div></div>';
      body.innerHTML = '<div class="cr-cols"><div>'
        + '<div class="cr-card"><h2>What the lead gave</h2><dl class="cr-dl"><dt>Name</dt><dd>' + esc(L.name) + '</dd>'
        + '<dt>Email</dt><dd>' + (L.email ? '<a href="mailto:' + esc(L.email) + '">' + esc(L.email) + '</a>' : '—') + '</dd>'
        + '<dt>Mobile</dt><dd>' + (L.phone ? '<a href="tel:' + esc(L.phone) + '">' + esc(L.phone) + '</a>' + (digits.length >= 10 ? ' · <a target="_blank" rel="noopener" href="https://wa.me/' + (digits.length === 10 ? '91' + digits : digits) + '">WhatsApp</a>' : '') : '—') + '</dd>'
        + '<dt>Source</dt><dd>' + esc(SOURCES[L.source] || L.source) + '</dd><dt>For</dt><dd>' + esc(L.subject || '—') + (L.subject_ref ? ' <span class="cr-muted">(' + esc(L.subject_ref) + ')</span>' : '') + '</dd>'
        + '<dt>Offers by email / WhatsApp</dt><dd>' + (L.marketing_consent ? 'Yes, agreed' + (L.consent_at ? ' on ' + day(L.consent_at) : '') : 'No') + '</dd>'
        + '<dt>Has an account</dt><dd>' + (L.user_id ? 'Yes' : 'No') + '</dd></dl></div>'
        + '<div class="cr-card"><h2>Trip</h2><div class="cr-grid">'
        + '<label>Service<select class="cr-in" id="t-mod">' + opts(MODULES, L.module || L.module_guess) + '</select></label>'
        + '<label>Travel date<input class="cr-in" type="date" id="t-dt" value="' + esc(d.travel_date || '') + '"></label><label>Return date<input class="cr-in" type="date" id="t-rt" value="' + esc(d.return_date || '') + '"></label>'
        + '<label>Travellers<input class="cr-in" type="number" min="1" id="t-pax" value="' + esc(d.travellers || '') + '"></label><label>Destination<input class="cr-in" id="t-dest" value="' + esc(d.destination || L.subject || '') + '"></label>'
        + '<label>Budget (₹)<input class="cr-in" type="number" min="0" id="t-bud" value="' + esc(d.budget || '') + '"></label><label>Expected value (₹)<input class="cr-in" type="number" min="0" id="t-val" value="' + esc(L.estimated_value || '') + '"></label>'
        + '</div><label style="margin-top:10px">What they need<textarea class="cr-in" rows="2" id="t-req">' + esc(d.requirements || '') + '</textarea></label>'
        + '<p style="margin:10px 0 0"><button type="button" class="cr-btn sec" id="t-save">Save trip</button></p></div>'
        + '<div class="cr-card"><h2>Stage, owner and follow-up</h2><div class="cr-grid">'
        + '<label>Stage<select class="cr-in" id="p-st">' + L.stages.map(function (s) { return '<option value="' + s.value + '"' + (s.value === L.stage ? ' selected' : '') + '>' + esc(s.label) + '</option>'; }).join('') + (L.stage === 'payment_requested' ? '<option value="payment_requested" selected>Payment requested</option>' : '') + '</select></label>'
        + '<label>Owner<select class="cr-in" id="p-own"><option value="">Not assigned</option>' + L.assignable.map(function (u) { return '<option value="' + u.id + '"' + (u.id === L.assigned_to ? ' selected' : '') + '>' + esc(u.name) + '</option>'; }).join('') + '</select></label>'
        + '<label>Follow up on<input class="cr-in" type="datetime-local" id="p-fu" value="' + esc(L.follow_up_local || '') + '"></label>'
        + '<label id="p-lostw" style="' + (L.stage === 'lost' ? '' : 'display:none') + '">Why lost<input class="cr-in" id="p-lost" value="' + esc(L.lost_reason || '') + '" placeholder="Price, changed plans, went elsewhere…"></label>'
        + '</div><label style="margin-top:10px">Follow-up note<input class="cr-in" id="p-fun" placeholder="What to do then (optional)"></label><p style="margin:10px 0 0"><button type="button" class="cr-btn" id="p-save">Save</button></p></div>'
        + '</div><div>'
        + '<div class="cr-card"><h2>Log a call or note</h2><div class="cr-row"><select class="cr-in" id="n-k" style="width:auto">' + opts({ call: 'Call', note: 'Note', whatsapp: 'WhatsApp', email: 'Email', meeting: 'Meeting' }) + '</select></div>'
        + '<textarea class="cr-in" rows="3" id="n-b" style="margin-top:8px" placeholder="What was said, what happens next"></textarea><p style="margin:8px 0 0"><button type="button" class="cr-btn sec" id="n-save">Add to history</button></p></div>'
        + '<div class="cr-card"><h2>Quote, payments and booking</h2>' + money3() + '</div>'
        + '<div class="cr-card"><h2>History</h2><ul class="cr-time">' + (L.activities.length ? L.activities.map(function (a) {
          return '<li><strong>' + esc(KINDS[a.kind] || a.kind) + '</strong> · <small>' + esc(a.by) + ', ' + when(a.at) + '</small><div>' + esc(a.body || '') + '</div></li>';
        }).join('') : '<li>Nothing yet.</li>') + '</ul></div>'
        + '</div></div>';
      wire();
    }
    function money3() {
      var h = '';
      if (L.quote) h += '<p>Quote <a href="/quotes/' + L.quote.id + '" data-nav="/quotes/' + L.quote.id + '">' + esc(L.quote.code) + '</a> · ' + money(L.quote.sell_total) + ' · ' + esc(L.quote.status) + ' <button type="button" class="cr-btn ghost" data-copy="' + esc(L.quote.share_url) + '">Copy quote link</button></p>';
      if (L.booking) h += '<p>Booking <a href="/booking-activity/' + L.booking.id + '" data-nav="/booking-activity/' + L.booking.id + '"><strong>' + esc(L.booking.booking_code) + '</strong></a> · ' + esc(L.booking.status) + ' · ' + money(L.booking.total_amount) + '</p>';
      if (L.payment_requests.length) {
        h += '<div class="cr-scroll"><table><thead><tr><th>Link</th><th class="cr-num">Amount</th><th>Status</th><th></th></tr></thead><tbody>' + L.payment_requests.map(function (r) {
          return '<tr><td>' + esc(r.code) + '<br><span class="cr-muted">' + esc(r.title) + '</span>' + (r.booking ? '<br><span class="cr-muted">Booking ' + esc(r.booking.booking_code) + '</span>' : '') + '</td><td class="cr-num">' + money(r.total_amount) + '</td><td>' + tag(PR_STATUS, r.status) + '</td>'
            + '<td><button type="button" class="cr-btn ghost" data-pr="' + r.id + '">Open</button></td></tr>';
        }).join('') + '</tbody></table></div>';
      }
      return h || '<p class="cr-muted">No quote or payment link yet. Use "Make a quote" or "Ask for payment" above.</p>';
    }
    function wire() {
      var q = function (s) { return body.querySelector(s); };
      q('#p-st').onchange = function () { q('#p-lostw').style.display = this.value === 'lost' ? '' : 'none'; };
      q('#p-save').onclick = function () {
        var b = this; b.disabled = true;
        var fu = q('#p-fu').value;
        api().put('/leads/' + id, { stage: q('#p-st').value === 'payment_requested' ? undefined : q('#p-st').value, lost_reason: q('#p-lost').value.trim() || undefined,
          assigned_to: q('#p-own').value ? Number(q('#p-own').value) : null, follow_up_at: fu ? new Date(fu).toISOString() : null, follow_up_note: q('#p-fun').value.trim() || undefined })
          .then(function () { load('Saved.'); }).catch(function (e) { msg(m, errText(e)); b.disabled = false; });
      };
      q('#t-save').onclick = function () {
        var b = this; b.disabled = true;
        api().put('/leads/' + id, { module: q('#t-mod').value, estimated_value: q('#t-val').value || null, details: { travel_date: q('#t-dt').value || null, return_date: q('#t-rt').value || null,
          travellers: q('#t-pax').value ? Number(q('#t-pax').value) : null, destination: q('#t-dest').value.trim() || null, budget: q('#t-bud').value || null, requirements: q('#t-req').value.trim() || null } })
          .then(function () { load('Trip saved.'); }).catch(function (e) { msg(m, errText(e)); b.disabled = false; });
      };
      q('#n-save').onclick = function () {
        var text = q('#n-b').value.trim(); if (!text) { msg(m, 'Write what happened first.'); return; }
        var b = this; b.disabled = true;
        api().post('/leads/' + id + '/notes', { kind: q('#n-k').value, body: text }).then(function () { load('Added to the history.'); }).catch(function (e) { msg(m, errText(e)); b.disabled = false; });
      };
      top.onclick = body.onclick = function (e) {
        var t = e.target, act = t.getAttribute('data-act'), nav = t.closest('[data-nav]'), pr = t.getAttribute('data-pr'), cp = t.getAttribute('data-copy');
        if (nav) { e.preventDefault(); go(nav.getAttribute('data-nav')); return; }
        if (cp) { copy(cp, t); return; }
        if (pr) { requestPanel(panel, Number(pr), function () { load(); }); return; }
        if (act === 'convert') convertPanel(panel);
        if (act === 'quote') quotePanel(panel);
        if (act === 'pay') payForm(panel, prefill(), function (r) { load(r.message); requestPanel(panel, r.data.id, function () { load(); }, r.sent); });
      };
    }
    function convertPanel(panel) {
      panel.innerHTML = '<div class="cr-card"><h2>Make a prospect</h2><p class="cr-lead">The trip is real and worth quoting. Pick the service and, if you know it, what it may be worth.</p><div class="cr-grid">'
        + '<label>Service<select class="cr-in" id="c-mod">' + opts(MODULES, L.module || L.module_guess) + '</select></label><label>Expected value (₹)<input class="cr-in" type="number" min="0" id="c-val" value="' + esc(L.estimated_value || '') + '"></label>'
        + '<label>Owner<select class="cr-in" id="c-own"><option value="">Keep as is</option>' + L.assignable.map(function (u) { return '<option value="' + u.id + '">' + esc(u.name) + '</option>'; }).join('') + '</select></label></div>'
        + '<p class="cr-row" style="margin-top:10px"><button type="button" class="cr-btn" id="c-go">Make a prospect</button><button type="button" class="cr-btn sec" id="c-x">Close</button></p></div>';
      panel.querySelector('#c-x').onclick = function () { panel.innerHTML = ''; };
      panel.querySelector('#c-go').onclick = function () {
        var b = this; b.disabled = true; var own = panel.querySelector('#c-own').value;
        api().post('/leads/' + id + '/convert', { module: panel.querySelector('#c-mod').value, estimated_value: panel.querySelector('#c-val').value || null, assigned_to: own ? Number(own) : null })
          .then(function () { panel.innerHTML = ''; load('Now a prospect.'); }).catch(function (e) { msg(m, errText(e)); b.disabled = false; });
      };
    }
    function rate(mod) { return opt && opt.gst_rates && opt.gst_rates[mod] != null ? Number(opt.gst_rates[mod]) : 18; }
    function quotePanel(panel) {
      var s = L.payment_suggestion, mod = L.module || L.module_guess;
      panel.innerHTML = '<div class="cr-card"><h2>Make a quote</h2><p class="cr-lead">GST is added on your service charge only. Amounts paid on the customer\'s behalf (embassy or visa fee) carry no GST. The quote is saved as a draft in Quotes, where you can share or send it.</p>'
        + '<div class="cr-grid"><label>Quote title<input class="cr-in" id="q-t" value="' + esc(s ? s.title : (L.subject || MODULES[mod] || 'Trip') + ' for ' + L.name) + '"></label><label>Valid until<input class="cr-in" type="date" id="q-v"></label></div>'
        + '<div class="cr-grid" style="margin-top:10px"><label>Item<input class="cr-in" id="q-it" value="' + esc(s ? s.title : (L.subject || MODULES[mod] || '')) + '"></label><label>Travellers<input class="cr-in" type="number" min="1" id="q-pax" value="' + esc((s && s.travellers) || (L.details && L.details.travellers) || 1) + '"></label>'
        + '<label>Embassy / visa fee, paid on their behalf (₹)<input class="cr-in" type="number" min="0" id="q-pt" value="' + esc(s ? s.pass_through_amount : '') + '"></label><label>Our cost inside the charge (₹, not shown)<input class="cr-in" type="number" min="0" id="q-sc" value="' + esc(s ? s.supplier_cost : '') + '"></label>'
        + '<label>Our service charge (₹)<input class="cr-in" type="number" min="0" id="q-fee" value="' + esc(s ? s.service_charge : '') + '"></label></div>'
        + '<div class="cr-sum" id="q-sum" style="margin-top:10px"></div><label style="margin-top:10px">Notes for the customer<textarea class="cr-in" rows="2" id="q-n"></textarea></label>'
        + '<p class="cr-row" style="margin-top:10px"><button type="button" class="cr-btn" id="q-go">Save quote</button><button type="button" class="cr-btn sec" id="q-x">Close</button></p></div>';
      var q = function (x) { return panel.querySelector(x); };
      function sum() { var pt = num(q('#q-pt').value), sc = num(q('#q-sc').value), fee = num(q('#q-fee').value), r = rate(mod), g = Math.round(fee * r) / 100;
        q('#q-sum').innerHTML = (pt ? '<div><span>Embassy / visa fee (no GST)</span><span>' + money(pt) + '</span></div>' : '') + '<div><span>Service charge</span><span>' + money(fee + sc) + '</span></div><div><span>GST ' + r + '% on our service charge</span><span>' + money(g) + '</span></div><div class="tot"><span>Customer pays</span><span>' + money(pt + sc + fee + g) + '</span></div>'; }
      ['#q-pt', '#q-sc', '#q-fee'].forEach(function (x) { q(x).addEventListener('input', sum); }); sum();
      q('#q-x').onclick = function () { panel.innerHTML = ''; };
      q('#q-go').onclick = function () {
        var b = this; b.disabled = true;
        api().post('/leads/' + id + '/quote', { title: q('#q-t').value.trim(), valid_until: q('#q-v').value || undefined, notes: q('#q-n').value.trim() || undefined,
          items: [{ title: q('#q-it').value.trim() || q('#q-t').value.trim(), module: mod, pax: Number(q('#q-pax').value) || 1, pass_through: num(q('#q-pt').value), supplier_cost: num(q('#q-sc').value), service_charge: num(q('#q-fee').value) }] })
          .then(function (r) { panel.innerHTML = ''; load(r.data.message); }).catch(function (e) { msg(m, errText(e)); b.disabled = false; });
      };
    }
    function prefill() {
      var s = L.payment_suggestion || {}, d = L.details || {};
      return { opt: opt, lead_id: L.id, module: L.module || L.module_guess, title: s.title || (L.subject ? L.subject : ''), customer_name: L.name, customer_email: L.email, customer_phone: L.phone,
        travel_date: d.travel_date || '', travellers: s.travellers || d.travellers || 1, pass_through_amount: s.pass_through_amount || '', pass_through_label: s.pass_through_label || '',
        supplier_cost: s.supplier_cost || '', service_charge: s.service_charge || '', quote_id: L.quote ? L.quote.id : null };
    }
    load();
  }

  /* ---------------- Payment request form (lead page and list page) ---------------- */
  function payForm(box, v, onDone) {
    v = v || {}; var opt = v.opt || {};
    var rateOf = function (mod) { return opt.gst_rates && opt.gst_rates[mod] != null ? Number(opt.gst_rates[mod]) : 18; };
    box.innerHTML = '<div class="cr-card"><h2>Ask for payment</h2><p class="cr-lead">The customer gets a secure payment link. When they pay, the booking is confirmed and the invoice is made: GST on your service charge only, the embassy or visa fee as a reimbursement line with no GST.</p><div id="f-m"></div>'
      + '<div class="cr-grid"><label>Service<select class="cr-in" id="f-mod">' + opts(MODULES, v.module || 'visa') + '</select></label><label>What it is for<input class="cr-in" id="f-t" value="' + esc(v.title || '') + '" placeholder="Russia e-visa, 2 travellers"></label>'
      + '<label>Customer name<input class="cr-in" id="f-cn" value="' + esc(v.customer_name || '') + '"></label><label>Email<input class="cr-in" type="email" id="f-ce" value="' + esc(v.customer_email || '') + '"></label><label>Mobile<input class="cr-in" id="f-cp" value="' + esc(v.customer_phone || '') + '"></label>'
      + '<label>Travel date<input class="cr-in" type="date" id="f-td" value="' + esc(v.travel_date || '') + '"></label><label>Travellers<input class="cr-in" type="number" min="1" id="f-px" value="' + esc(v.travellers || 1) + '"></label></div>'
      + '<label style="margin-top:10px">Traveller names (one per line; the customer\'s name if left empty)<textarea class="cr-in" rows="2" id="f-names"></textarea></label>'
      + '<div class="cr-grid" style="margin-top:10px"><label>Paid on their behalf (₹, no GST)<input class="cr-in" type="number" min="0" id="f-pt" value="' + esc(v.pass_through_amount || '') + '"></label><label>Its name on the invoice<input class="cr-in" id="f-pl" value="' + esc(v.pass_through_label || '') + '" placeholder="Embassy visa fee"></label>'
      + '<label>Our cost inside the charge (₹, not shown)<input class="cr-in" type="number" min="0" id="f-sc" value="' + esc(v.supplier_cost || '') + '"></label><label>Our service charge (₹)<input class="cr-in" type="number" min="0" id="f-fee" value="' + esc(v.service_charge || '') + '"></label>'
      + '<label>Link works for<select class="cr-in" id="f-exp">' + [1, 2, 3, 5, 7, 15, 30].map(function (n) { return '<option value="' + n + '"' + (n === 3 ? ' selected' : '') + '>' + n + (n === 1 ? ' day' : ' days') + '</option>'; }).join('') + '</select></label></div>'
      + '<label style="margin-top:10px">Note on the payment page (optional)<textarea class="cr-in" rows="2" id="f-d"></textarea></label>'
      + '<div class="cr-sum" id="f-sum" style="margin-top:10px"></div>'
      + '<p class="cr-row" style="margin-top:10px"><label style="flex-direction:row;align-items:center"><input type="checkbox" id="f-se" checked> Email the link</label><label style="flex-direction:row;align-items:center"><input type="checkbox" id="f-sw" checked> WhatsApp the link</label></p>'
      + '<p class="cr-row"><button type="button" class="cr-btn" id="f-go">Make the payment link</button><button type="button" class="cr-btn sec" id="f-x">Close</button></p></div>';
    var q = function (x) { return box.querySelector(x); };
    function sum() { var mod = q('#f-mod').value, pt = num(q('#f-pt').value), sc = num(q('#f-sc').value), fee = num(q('#f-fee').value), r = rateOf(mod), g = Math.round(fee * r) / 100;
      q('#f-sum').innerHTML = (pt ? '<div><span>' + esc(q('#f-pl').value || 'Paid on their behalf') + ' (no GST)</span><span>' + money(pt) + '</span></div>' : '') + '<div><span>Service charge</span><span>' + money(fee + sc) + '</span></div>'
        + '<div><span>GST ' + r + '% on our service charge</span><span>' + money(g) + '</span></div><div class="tot"><span>Customer pays</span><span>' + money(pt + sc + fee + g) + '</span></div>'
        + (sc ? '<div class="cr-muted"><span>Your margin before GST</span><span>' + money(fee) + '</span></div>' : ''); }
    ['#f-pt', '#f-sc', '#f-fee', '#f-pl', '#f-mod'].forEach(function (x) { q(x).addEventListener('input', sum); q(x).addEventListener('change', sum); }); sum();
    q('#f-x').onclick = function () { box.innerHTML = ''; };
    q('#f-go').onclick = function () {
      var b = this, send = []; if (q('#f-se').checked) send.push('email'); if (q('#f-sw').checked) send.push('whatsapp');
      b.disabled = true;
      var names = q('#f-names').value.split(/\n|,/).map(function (s) { return s.trim(); }).filter(Boolean);
      api().post('/payment-requests', { lead_id: v.lead_id || undefined, quote_id: v.quote_id || undefined, module: q('#f-mod').value, title: q('#f-t').value.trim(), description: q('#f-d').value.trim() || undefined,
        customer_name: q('#f-cn').value.trim(), customer_email: q('#f-ce').value.trim() || undefined, customer_phone: q('#f-cp').value.trim() || undefined, travel_date: q('#f-td').value || undefined,
        travellers: Number(q('#f-px').value) || 1, traveller_names: names.length ? names : undefined, pass_through_amount: num(q('#f-pt').value), pass_through_label: q('#f-pl').value.trim() || undefined,
        supplier_cost: num(q('#f-sc').value), service_charge: num(q('#f-fee').value), expires_in_days: Number(q('#f-exp').value), send: send.length ? send : undefined })
        .then(function (r) { onDone(r.data); }).catch(function (e) { msg(q('#f-m'), errText(e)); b.disabled = false; });
    };
  }

  /* One payment request: its link, lines, send again, cancel. */
  function requestPanel(box, prId, onChange, lastSent) {
    box.innerHTML = '<div class="cr-card">Loading the payment link…</div>';
    api().get('/payment-requests/' + prId).then(function (r) {
      var p = r.data.data, open = p.status === 'draft' || p.status === 'sent' || p.status === 'viewed';
      var sentNote = '';
      if (lastSent) {
        var w = { sent: 'sent', failed: 'could not be sent', no_provider: 'no provider connected', no_contact: 'no address or number' };
        sentNote = '<div class="cr-msg cr-info">' + Object.keys(lastSent).map(function (k) { return esc((k === 'sms' ? 'SMS' : k.charAt(0).toUpperCase() + k.slice(1)) + ': ' + (w[lastSent[k].status] || lastSent[k].status)); }).join(' · ') + (lastSent.whatsapp && lastSent.whatsapp.link ? '. Use "Send on my WhatsApp" below.' : '') + '</div>';
      }
      box.innerHTML = '<div class="cr-card"><div class="cr-head"><div><h2>Payment link ' + esc(p.code) + ' ' + tag(PR_STATUS, p.status) + '</h2><p class="cr-lead">' + esc(p.title) + ' · ' + esc(p.customer_name) + (p.booking ? ' · booking <a href="/booking-activity/' + p.booking.id + '" data-nav="/booking-activity/' + p.booking.id + '">' + esc(p.booking.booking_code) + '</a> (' + esc(p.booking.status) + ')' : '') + '</p></div>'
        + '<button type="button" class="cr-btn sec" data-x="1">Close</button></div>' + sentNote + '<div id="rp-m"></div>'
        + '<div class="cr-sum">' + p.lines.map(function (l) { return '<div><span>' + esc(l.label) + '</span><span>' + money(l.amount) + '</span></div>'; }).join('') + '<div class="tot"><span>Total</span><span>' + money(p.total_amount) + '</span></div></div>'
        + '<p class="cr-muted">Made ' + when(p.created_at) + (p.created_by ? ' by ' + esc(p.created_by) : '') + (p.sent_at ? ' · sent ' + when(p.sent_at) + ' by ' + esc((p.sent_channels || []).join(', ')) : '') + (p.viewed_at ? ' · opened ' + when(p.viewed_at) : '') + (p.paid_at ? ' · paid ' + when(p.paid_at) : '') + (open && p.expires_at ? ' · works until ' + day(p.expires_at) : '') + '</p>'
        + (open ? '<p class="cr-row"><button type="button" class="cr-btn sec" data-copy="' + esc(p.pay_url) + '">Copy link</button><button type="button" class="cr-btn sec" data-send="email">Email again</button><button type="button" class="cr-btn sec" data-send="whatsapp">WhatsApp again</button>'
          + (p.whatsapp_link ? '<a class="cr-btn sec" target="_blank" rel="noopener" href="' + esc(p.whatsapp_link) + '">Send on my WhatsApp</a>' : '') + '<button type="button" class="cr-btn sec" data-cancel="1">Cancel link</button></p>' : '')
        + '</div>';
      var rm = box.querySelector('#rp-m');
      box.onclick = function (e) {
        var t = e.target, nav = t.closest('[data-nav]');
        if (nav) { e.preventDefault(); go(nav.getAttribute('data-nav')); return; }
        if (t.getAttribute('data-x')) { box.innerHTML = ''; return; }
        if (t.getAttribute('data-copy')) { copy(t.getAttribute('data-copy'), t); return; }
        if (t.getAttribute('data-send')) {
          t.disabled = true;
          api().post('/payment-requests/' + p.id + '/send', { channels: [t.getAttribute('data-send')] }).then(function (x) { requestPanel(box, p.id, onChange, x.data.sent); onChange && onChange(); })
            .catch(function (er) { msg(rm, errText(er)); t.disabled = false; });
        }
        if (t.getAttribute('data-cancel')) {
          var why = prompt('Cancel this payment link? Its held booking is released. Reason (optional):', '');
          if (why === null) return;
          api().post('/payment-requests/' + p.id + '/cancel', { reason: why || undefined }).then(function () { requestPanel(box, p.id, onChange); onChange && onChange(); }).catch(function (er) { msg(rm, errText(er)); });
        }
      };
    }).catch(function (e) { box.innerHTML = ''; msg(box, errText(e)); });
  }

  /* ---------------- Payment requests list ---------------- */
  function requests(root) {
    var st = { page: 1, status: 'all', q: '' }, timer = null, opt = null;
    root.innerHTML = '<div class="cr"><div class="cr-head"><div><h1>Payment requests</h1><p class="cr-lead">Payment links sent to customers by email or WhatsApp. A paid link confirms its booking and makes the invoice; an unpaid link expires on its date and its held booking is released.</p></div>'
      + '<button type="button" class="cr-btn" id="cr-new">New payment link</button></div><div id="cr-m"></div><div id="cr-panel"></div><div class="cr-tabs" id="cr-tabs"></div>'
      + '<div class="cr-card"><label>Search<input class="cr-in" id="cr-q" placeholder="Link code, customer, email, phone or what it is for"></label></div><div id="cr-list"></div></div>';
    var $ = function (s) { return root.querySelector(s); }, m = $('#cr-m'), panel = $('#cr-panel');
    var tabs = [['all', 'All'], ['open', 'Waiting for payment'], ['paid', 'Paid'], ['expired', 'Expired'], ['cancelled', 'Cancelled']];
    $('#cr-tabs').innerHTML = tabs.map(function (t) { return '<button type="button" class="cr-tab" data-s="' + t[0] + '">' + t[1] + '</button>'; }).join('');
    $('#cr-tabs').addEventListener('click', function (e) { var s = e.target.getAttribute('data-s'); if (s) { st.status = s; st.page = 1; load(); } });
    $('#cr-q').addEventListener('input', function () { clearTimeout(timer); var v = this.value; timer = setTimeout(function () { st.q = v.trim(); st.page = 1; load(); }, 300); });
    $('#cr-new').onclick = function () {
      (opt ? Promise.resolve(opt) : api().get('/payment-requests/form-options').then(function (r) { return (opt = r.data.data); })).then(function (o) {
        payForm(panel, { opt: o }, function (r) { load(); msg(m, r.message, true); requestPanel(panel, r.data.id, load, r.sent); });
      }).catch(function (e) { msg(m, errText(e)); });
    };
    function load() {
      [].forEach.call(root.querySelectorAll('.cr-tab'), function (b) { b.classList.toggle('on', b.getAttribute('data-s') === st.status); });
      var list = $('#cr-list'); list.innerHTML = '<div class="cr-card">Loading…</div>';
      api().get('/payment-requests', { params: { page: st.page, status: st.status, q: st.q || undefined } }).then(function (r) { draw(r.data); }).catch(function (e) { list.innerHTML = ''; msg(m, errText(e)); });
    }
    function draw(d) {
      var rows = d.data || [], list = $('#cr-list'), t = d.totals || {};
      var paid = t.paid ? Number(t.paid.amount) : 0, openAmt = ['draft', 'sent', 'viewed'].reduce(function (s, k) { return s + (t[k] ? Number(t[k].amount) : 0); }, 0);
      var kpi = '<div class="cr-card cr-grid"><div><span class="cr-muted">Paid</span><div class="cr-big" style="font-size:20px">' + money(paid) + '</div></div><div><span class="cr-muted">Waiting for payment</span><div class="cr-big" style="font-size:20px">' + money(openAmt) + '</div></div></div>';
      if (!rows.length) { list.innerHTML = kpi + '<div class="cr-card">No payment links here yet.</div>'; return; }
      var start = (d.current_page - 1) * d.per_page;
      list.innerHTML = kpi + '<div class="cr-card cr-scroll"><table class="cr-cards"><thead><tr><th>S.No</th><th>Made</th><th>Link</th><th>Customer</th><th>For</th><th class="cr-num">Amount</th><th>Status</th><th>Booking</th><th></th></tr></thead><tbody>'
        + rows.map(function (p, i) {
          return '<tr class="cr-click" data-id="' + p.id + '"><td data-l="S.No">' + (start + i + 1) + '</td><td data-l="Made">' + when(p.created_at) + '</td><td data-l="Link">' + esc(p.code) + '</td><td data-l="Customer">' + esc(p.customer_name) + '<br><span class="cr-muted">' + esc(p.customer_email || p.customer_phone || '') + '</span></td>'
            + '<td data-l="For">' + esc(p.title) + '</td><td data-l="Amount" class="cr-num">' + money(p.total_amount) + '</td><td data-l="Status">' + tag(PR_STATUS, p.status) + '</td><td data-l="Booking">' + (p.booking ? esc(p.booking.booking_code) : '—') + '</td>'
            + '<td>' + (p.lead_id ? '<a class="cr-btn ghost" href="/admin/leads/' + p.lead_id + '" data-lead="' + p.lead_id + '">Lead</a>' : '') + '<button type="button" class="cr-btn sec">Open</button></td></tr>';
        }).join('') + '</tbody></table><div class="cr-pager"><span class="cr-muted">' + d.total + ' links</span><button type="button" class="cr-btn sec" id="cr-prev"' + (d.current_page <= 1 ? ' disabled' : '') + '>Previous</button><button type="button" class="cr-btn sec" id="cr-next"' + (d.current_page >= d.last_page ? ' disabled' : '') + '>Next</button></div></div>';
      $('#cr-prev').onclick = function () { st.page--; load(); }; $('#cr-next').onclick = function () { st.page++; load(); };
    }
    $('#cr-list').addEventListener('click', function (e) {
      var ld = e.target.closest('[data-lead]'); if (ld) { e.preventDefault(); go('/admin/leads/' + ld.getAttribute('data-lead')); return; }
      var tr = e.target.closest('tr[data-id]'); if (!tr) return;
      requestPanel(panel, Number(tr.getAttribute('data-id')), load); panel.scrollIntoView({ block: 'start' });
    });
    load();
  }

  /* ---------------- Customer payment page (/pay/:token) ---------------- */
  var METHOD_LABELS = { upi: 'UPI', credit_card: 'Credit card', debit_card: 'Debit card', netbanking: 'Net banking', wallet: 'Wallet', international_card: 'Card issued outside India' };
  function loadScript(src) { return new Promise(function (ok, bad) { if (document.querySelector('script[src="' + src + '"]')) return ok(); var s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = function () { bad(new Error('Could not load the payment page. Check your connection.')); }; document.head.appendChild(s); }); }
  function allowedCheckout(url) {
    try {
      var u = new URL(url), apiHost = new URL(api().defaults.baseURL, location.href).host;
      return u.protocol === 'https:' && (u.host === 'checkout.stripe.com' || u.host === apiHost || /(^|\.)fyndmytrip\.com$/.test(u.host));
    } catch (e) { return false; }
  }
  function pay(root) {
    var token = (location.pathname.match(/\/pay\/([A-Za-z0-9]{40})/) || [])[1];
    var base = '/public/pay/' + token, P = null;
    root.innerHTML = '<div class="cr cr-pay"><div id="cr-m"></div><div id="cr-body"><div class="cr-card">Loading your payment…</div></div></div>';
    var m = root.querySelector('#cr-m'), body = root.querySelector('#cr-body');
    if (!token) { body.innerHTML = '<div class="cr-card">This payment link is not complete. Please open the link from your email or WhatsApp again.</div>'; return; }
    function load() { api().get(base).then(function (r) { P = r.data.data; draw(); }).catch(function (e) { body.innerHTML = '<div class="cr-card">' + (e && e.response && e.response.status === 404 ? 'We could not find this payment link. Please check the link or contact us.' : esc(errText(e))) + '</div>'; }); }
    function lines() { return '<div class="cr-sum">' + P.lines.map(function (l) { return '<div><span>' + esc(l.label) + '</span><span>' + money(l.amount) + '</span></div>'; }).join('') + '<div class="tot"><span>Total</span><span>' + money(P.total_amount) + '</span></div></div>'; }
    function draw() {
      document.title = 'Pay ' + money(P.total_amount) + ' · ' + P.brand_name;
      var head = '<p class="cr-muted">' + esc(P.brand_name) + ' · payment ' + esc(P.code) + '</p><h1>' + esc(P.title) + '</h1><p class="cr-lead">For ' + esc(P.customer_name) + (P.travel_date ? ' · travel ' + day(P.travel_date) : '') + (P.travellers > 1 ? ' · ' + P.travellers + ' travellers' : '') + '</p>'
        + (P.description ? '<p>' + esc(P.description) + '</p>' : '');
      if (P.status === 'paid') {
        body.innerHTML = '<div class="cr-card" data-testid="crm-pay-done">' + head + '<div class="cr-msg cr-ok" role="status"><strong>✓ Paid ' + money(P.total_amount) + '.</strong> Thank you! Your booking <strong>' + esc(P.booking_code || '') + '</strong> is confirmed. We have emailed the confirmation and your invoice.</div>' + lines() + '</div>';
        return;
      }
      if (P.status !== 'open') {
        body.innerHTML = '<div class="cr-card">' + head + '<div class="cr-msg cr-bad" role="alert">' + (P.status === 'cancelled' ? 'This payment link was cancelled.' : 'This payment link has expired.') + ' Please contact us' + (P.support_email ? ' at ' + esc(P.support_email) : '') + ' for a new one.</div>' + lines() + '</div>';
        return;
      }
      var methods = P.methods.length ? P.methods : ['upi'];
      body.innerHTML = '<div class="cr-card">' + head + lines()
        + '<p class="cr-muted" style="margin-top:8px">The embassy or visa fee is paid on your behalf at cost, with no GST. GST applies to our service charge only.' + (P.expires_at ? ' This link works until ' + day(P.expires_at) + '.' : '') + '</p>'
        + '<h2 style="margin-top:14px">Pay with</h2><div class="cr-methods">' + methods.map(function (k, i) { return '<label class="cr-method"><input type="radio" name="crm" value="' + k + '"' + (i === 0 ? ' checked' : '') + '> ' + esc(METHOD_LABELS[k] || k) + '</label>'; }).join('') + '</div>'
        + '<button type="button" class="cr-btn" id="cr-pay" style="width:100%;padding:12px;font-size:16px" data-testid="crm-pay">Pay ' + money(P.total_amount) + '</button>'
        + '<p class="cr-muted" style="text-align:center">Secure payment. You get a confirmation and invoice by email.</p></div>';
      body.querySelector('#cr-pay').onclick = function () { start(this, (body.querySelector('input[name="crm"]:checked') || {}).value || 'upi'); };
    }
    function done(method, extra) { return api().post(base + '/complete', Object.assign({ method: method }, extra || {})).then(function (r) { P = r.data.data; msg(m, ''); draw(); }); }
    function start(btn, method) {
      btn.disabled = true; btn.textContent = 'Opening the payment page…'; msg(m, '');
      var reset = function (text) { btn.disabled = false; btn.textContent = 'Pay ' + money(P.total_amount); if (text) msg(m, text); };
      api().post(base + '/checkout', { method: method }).then(function (r) {
        var c = r.data.data;
        if (c.mode === 'razorpay') {
          return loadScript('https://checkout.razorpay.com/v1/checkout.js').then(function () {
            return new Promise(function (ok, bad) {
              var rz = new window.Razorpay(Object.assign({ key: c.key_id, order_id: c.order_id, amount: c.amount, currency: c.currency, name: c.name, description: c.description, prefill: c.prefill,
                handler: function (res) { ok(res); }, modal: { ondismiss: function () { bad(new Error('Payment was not completed. You can try again.')); } } }, c.lock_method ? { method: c.lock_method } : {}));
              rz.open();
            });
          }).then(function (res) { btn.textContent = 'Confirming…'; return done(method, { razorpay_payment_id: res.razorpay_payment_id, razorpay_order_id: res.razorpay_order_id, razorpay_signature: res.razorpay_signature }); });
        }
        if (c.mode === 'stripe' || c.mode === 'hosted') {
          if (!allowedCheckout(c.checkout_url)) throw new Error('This payment page address is not allowed. Please contact us.');
          var w = window.open(c.checkout_url, 'fmt_pay', 'width=520,height=760');
          if (!w) { location.href = c.checkout_url; return null; }
          btn.textContent = 'Waiting for the payment…';
          return new Promise(function (ok, bad) {
            var n = 0, t = setInterval(function () {
              n++;
              api().get(base + '/status').then(function (s) {
                if (s.data.data.paid) { clearInterval(t); try { w.close(); } catch (e) { /* ignore */ } ok(load()); }
                else if (w.closed && n > 3) { clearInterval(t); bad(new Error('Payment was not completed. You can try again.')); }
              }).catch(function () { /* keep asking */ });
              if (n > 400) { clearInterval(t); bad(new Error('The payment took too long. If money was taken, it will show here shortly; please refresh.')); }
            }, 3000);
          });
        }
        btn.textContent = 'Confirming…';
        return done(method); // demo site: no gateway keys yet
      }).catch(function (e) { reset(errText(e)); });
    }
    load();
  }

  window.FMTCrm = {
    mount: function (el, page) {
      style();
      if (page === 'leads') leads(el);
      else if (page === 'lead') lead(el);
      else if (page === 'requests') requests(el);
      else if (page === 'pay') pay(el);
    }
  };
})();
