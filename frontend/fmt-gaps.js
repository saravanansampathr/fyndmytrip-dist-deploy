/*
 * FyndMyTrip portal: partner finance pages from the TripJack comparison (Dec 31 2026, gaps-1).
 * Built into frontend/fmt-gaps.js by tools/gaps/patch_gaps.py.
 *
 *   /gst-claims        GST on commission: partners see each month's statement and upload their GST
 *                      invoice; finance builds the month, checks invoices, pays (money approvals) or
 *                      turns them down, switches the feature on (super admin) and downloads the register.
 *   /credit-bills      Credit bills with ageing (0-15 … 60+ days). Partners: their own wallet.
 *                      Finance: every partner using credit, then one partner's bills.
 *   /tds-centre        Partners: commission, TDS and certificate per quarter. Finance: upload certificates.
 *   /account-managers  FyndMyTrip staff: who looks after each partner account.
 *   dashboard          Low balance banner and the partner's account manager (above the dashboard).
 *   offline payments   The fuller deposit form (cheque, card, bank, branch, our account, booking), above the list.
 *   /booking-finder    Manage bookings (gaps-3): tabs, filters, saved filters, calendar by travel date, download.
 *   /download-centre   Download centre (gaps-3): report history with reference, status and file.
 *   header             The bell (gaps-2): unread count, latest notifications, mark read, open the page they name.
 *
 * Every rule lives in the API (app/Http/Controllers/Api/PartnerFinance); these screens only show
 * what the API answers. A 202 "sent for approval" answer is shown by fmt-money-approvals.js.
 *
 *   FMTGaps.mount(el, 'gst-claims' | 'credit-bills' | 'tds-centre' | 'account-managers' | 'dashboard' | 'deposit'
 *                 | 'booking-finder' | 'download-centre' | 'partner-staff' | 'markup-types' | 'mailbox'
 *                 | 'my-earnings' | 'gst-match' | 'credit-suggestions')
 */
(function () {
  'use strict';
  if (window.FMTGaps) return;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function money(v, cur) { var n = Number(v || 0); return ((cur || 'INR') === 'INR' ? '₹' : cur + ' ') + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function day(d) { return d ? new Date(d + (String(d).length === 10 ? 'T00:00:00' : '')).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : ''; }
  function errText(e) { var d = e && e.response && e.response.data; return (d && (d.message || (d.errors && Object.values(d.errors)[0]))) || 'Something went wrong. Try again.'; }
  function api() { return window.FMTApi; }
  function user() { try { return window.FMTStore.getState().auth.user || {}; } catch (e) { return {}; } }
  function isStaff() { var r = user().role; return r === 'super_admin' || r === 'staff'; }
  function fyNow() { var d = new Date(), y = d.getMonth() >= 3 ? d.getFullYear() : d.getFullYear() - 1; return y + '-' + String(y + 1).slice(-2); }
  function lastMonth() { var d = new Date(); d.setDate(1); d.setMonth(d.getMonth() - 1); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0'); }

  var CSS = '.fg{font-size:14px;color:#0f172a;max-width:1100px;margin:0 auto}.fg h1{font-size:20px;font-weight:700;margin:0 0 4px}.fg p.fg-lead{color:#475569;margin:0 0 14px}'
    + '.fg-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;margin:0 0 12px}.fg-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}'
    + '.fg-btn{border:0;border-radius:8px;padding:8px 14px;font-weight:600;cursor:pointer;background:var(--fmt-primary,#ff234f);color:#fff}.fg-btn.sec{background:#f1f5f9;color:#0f172a}.fg-btn:disabled{opacity:.5;cursor:default}'
    + '.fg-in{border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font-size:14px;min-width:0}.fg label{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600;color:#334155}'
    + '.fg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px}.fg table{width:100%;border-collapse:collapse;font-size:13px}.fg th{text-align:left;color:#64748b;font-weight:600;border-bottom:1px solid #e2e8f0;padding:6px}'
    + '.fg td{border-bottom:1px solid #f1f5f9;padding:6px;vertical-align:top}.fg-tag{display:inline-block;border-radius:999px;padding:2px 9px;font-size:12px;font-weight:600}.fg-ok{background:#ecfdf5;color:#047857}.fg-wait{background:#fffbeb;color:#92400e}'
    + '.fg-bad{background:#fff1f2;color:#be123c}.fg-info{background:#eff6ff;color:#1d4ed8}.fg-msg{border-radius:8px;padding:10px 12px;margin:0 0 10px}.fg-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 12px}'
    + '.fg-tab{border:0;border-radius:999px;padding:5px 12px;background:#f1f5f9;cursor:pointer}.fg-tab.on{background:#0f172a;color:#fff}.fg-num{text-align:right;white-space:nowrap}.fg-scroll{overflow-x:auto}'
    + '.fg-kpi{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin:0 0 12px}.fg-kpi div{background:#f8fafc;border-radius:10px;padding:10px}.fg-kpi b{display:block;font-size:17px}.fg-kpi span{font-size:12px;color:#64748b}';
  function style() { if (document.getElementById('fg-css')) return; var s = document.createElement('style'); s.id = 'fg-css'; s.textContent = CSS; document.head.appendChild(s); }
  function tag(status) {
    var m = { open: ['Waiting for your invoice', 'fg-wait'], submitted: ['With our finance team', 'fg-info'], approved: ['Paid to wallet', 'fg-ok'], rejected: ['Turned down', 'fg-bad'] };
    var x = m[status] || [status, 'fg-info'];
    return '<span class="fg-tag ' + x[1] + '">' + esc(x[0]) + '</span>';
  }
  function msgBox(el, text, ok) { el.innerHTML = text ? '<div class="fg-msg ' + (ok ? 'fg-ok' : 'fg-bad') + '" role="' + (ok ? 'status' : 'alert') + '">' + esc(text) + '</div>' : ''; }
  function download(path, params, name) {
    return api().get(path, { params: params, responseType: 'blob' }).then(function (r) {
      var a = document.createElement('a'); a.href = URL.createObjectURL(r.data); a.download = name; document.body.appendChild(a); a.click(); a.remove();
    });
  }

  /* ---------------- GST on commission ---------------- */
  function gstClaims(root) {
    var state = { status: 'all', rows: null, meta: {}, open: null };
    root.innerHTML = '<div class="fg"><h1>GST on commission</h1><p class="fg-lead"></p><div id="fg-m"></div><div id="fg-admin"></div><div class="fg-tabs" id="fg-tabs"></div><div id="fg-list"></div></div>';
    var lead = root.querySelector('.fg-lead'), m = root.querySelector('#fg-m'), list = root.querySelector('#fg-list');
    var tabs = [['all', 'All'], ['open', 'Waiting for invoice'], ['submitted', 'To check'], ['approved', 'Paid'], ['rejected', 'Turned down']];
    root.querySelector('#fg-tabs').innerHTML = tabs.map(function (t) { return '<button type="button" class="fg-tab" data-s="' + t[0] + '">' + t[1] + '</button>'; }).join('');
    root.querySelector('#fg-tabs').addEventListener('click', function (e) { var s = e.target.getAttribute('data-s'); if (s) { state.status = s; load(); } });

    function load() {
      [].forEach.call(root.querySelectorAll('.fg-tab'), function (b) { b.classList.toggle('on', b.getAttribute('data-s') === state.status); });
      list.innerHTML = '<p>Loading…</p>';
      api().get('/gst-claims', { params: { status: state.status } }).then(function (r) { state.rows = r.data.data; state.meta = r.data.meta || {}; draw(); })
        .catch(function (e) { list.innerHTML = ''; msgBox(m, errText(e)); });
    }
    function draw() {
      var meta = state.meta;
      lead.textContent = meta.finance
        ? 'Each month, every GST-registered partner gets a statement of the commission it earned and the GST on it. The partner uploads its GST invoice to FyndMyTrip; you check it against the statement (and the partner\'s GSTR-1) and pay the GST into its wallet.'
        : 'Your commission is a service you give FyndMyTrip, so you can raise a GST invoice on us for it. Each month we list the commission and the GST on it. Upload your invoice for that GST and we pay it into your wallet after checking it.';
      if (!meta.enabled) msgBox(m, meta.finance ? 'GST on commission is switched off. A super admin can switch it on below once your CA has confirmed the treatment.' : 'GST on commission is not switched on yet.', false);
      else if (!meta.finance && !meta.own_gstin) msgBox(m, 'Your account has no GSTIN, so there is no GST to claim. Add your GSTIN in Business verification to get monthly statements.', false);
      else m.innerHTML = '';
      if (meta.finance) adminCard();
      if (!state.rows.length) { list.innerHTML = '<div class="fg-card">No statements here.</div>'; return; }
      list.innerHTML = '<div class="fg-card fg-scroll"><table><thead><tr><th>Month</th>' + (meta.finance ? '<th>Partner</th>' : '') + '<th>GSTIN</th><th class="fg-num">Commission</th><th class="fg-num">Taxable</th><th class="fg-num">GST</th><th>Invoice</th><th>Status</th><th></th></tr></thead><tbody>'
        + state.rows.map(function (c) {
          return '<tr data-id="' + c.id + '"><td>' + esc(c.month) + '</td>' + (meta.finance ? '<td>' + esc(c.partner) + '</td>' : '') + '<td>' + esc(c.partner_gstin) + '</td>'
            + '<td class="fg-num">' + money(c.commission_amount) + (Number(c.adjustment_amount) ? '<br><small>less ' + money(c.adjustment_amount) + ' taken back</small>' : '') + '</td>'
            + '<td class="fg-num">' + money(c.taxable_value) + '</td><td class="fg-num">' + money(c.gst_amount) + '<br><small>' + (Number(c.igst_amount) ? 'IGST ' + c.gst_rate + '%' : 'CGST + SGST') + '</small></td>'
            + '<td>' + (c.invoice_number ? esc(c.invoice_number) + '<br><small>' + day(c.invoice_date) + '</small>' : '') + '</td><td>' + tag(c.status) + (c.rejection_reason ? '<br><small>' + esc(c.rejection_reason) + '</small>' : '') + '</td>'
            + '<td><button type="button" class="fg-btn sec" data-open="' + c.id + '">Open</button></td></tr>'
            + (state.open === c.id ? '<tr><td colspan="9" id="fg-detail"></td></tr>' : '');
        }).join('') + '</tbody></table></div>';
      if (state.open) detail(state.rows.filter(function (c) { return c.id === state.open; })[0]);
    }
    list.addEventListener('click', function (e) {
      var id = Number(e.target.getAttribute('data-open'));
      if (id) { state.open = state.open === id ? null : id; draw(); }
    });
    function detail(c) {
      var box = root.querySelector('#fg-detail'); if (!box || !c) return;
      box.innerHTML = '<p>Loading…</p>';
      api().get('/gst-claims/' + c.id).then(function (r) {
        var d = r.data.data, meta = state.meta;
        var lines = '<table><thead><tr><th>Booking</th><th>Service</th><th>Credited</th><th class="fg-num">Commission</th><th class="fg-num">Taken back</th></tr></thead><tbody>'
          + d.lines.map(function (l) { return '<tr><td>' + esc(l.booking) + '</td><td>' + esc(l.module) + '</td><td>' + day(l.credited_on) + '</td><td class="fg-num">' + money(l.commission) + '</td><td class="fg-num">' + (l.taken_back ? money(l.taken_back) : '') + '</td></tr>'; }).join('') + '</tbody></table>';
        var gstLine = Number(d.igst_amount) ? 'IGST ' + money(d.igst_amount) : 'CGST ' + money(d.cgst_amount) + ' + SGST ' + money(d.sgst_amount);
        var html = '<div class="fg-card"><div class="fg-kpi"><div><span>Taxable value</span><b>' + money(d.taxable_value) + '</b></div><div><span>GST ' + d.gst_rate + '%</span><b>' + money(d.gst_amount) + '</b></div><div><span>Bill to</span><b style="font-size:13px">FyndMyTrip GSTIN ' + esc(d.our_gstin || 'not set') + '</b></div><div><span>Split</span><b style="font-size:13px">' + gstLine + '</b></div></div>'
          + (d.has_invoice ? '<p><button type="button" class="fg-btn sec" id="fg-inv">Download the invoice</button></p>' : '');
        if (!meta.finance && (d.status === 'open' || d.status === 'rejected') && meta.enabled && Number(d.gst_amount) > 0) {
          html += '<h3 style="margin:10px 0 6px">Send your GST invoice</h3><p class="fg-lead">Bill FyndMyTrip for ' + money(d.taxable_value) + ' plus GST ' + money(d.gst_amount) + ' (SAC 998599 or as your CA advises), dated in or after ' + esc(d.month) + '.</p>'
            + '<div class="fg-grid"><label>Invoice number<input class="fg-in" id="fg-no" maxlength="16"></label><label>Invoice date<input class="fg-in" id="fg-dt" type="date"></label><label>GST on your invoice<input class="fg-in" id="fg-gst" type="number" step="0.01" value="' + esc(d.gst_amount) + '"></label><label>Invoice (PDF or picture, up to 5 MB)<input class="fg-in" id="fg-file" type="file" accept=".pdf,.jpg,.jpeg,.png"></label></div>'
            + '<p><button type="button" class="fg-btn" id="fg-send">Send the invoice</button></p>';
        }
        if (meta.finance && d.status === 'submitted') {
          html += '<div class="fg-row" style="margin:8px 0"><input class="fg-in" id="fg-why" placeholder="Reason, if you turn it down (the partner sees this)" style="flex:1;min-width:240px"><button type="button" class="fg-btn sec" id="fg-rej">Turn down</button><button type="button" class="fg-btn" id="fg-ok">Pay ' + money(d.gst_amount) + ' to the wallet</button></div>';
        }
        html += '<details><summary>Bookings in this statement (' + d.lines.length + ')</summary><div class="fg-scroll">' + lines + '</div></details></div>';
        box.innerHTML = html;
        var q = function (s) { return box.querySelector(s); };
        if (q('#fg-inv')) q('#fg-inv').onclick = function () { download('/gst-claims/' + d.id + '/invoice', {}, 'gst-invoice-' + d.period).catch(function (e) { msgBox(m, errText(e)); }); };
        if (q('#fg-send')) q('#fg-send').onclick = function () {
          var f = q('#fg-file').files[0]; if (!f) { msgBox(m, 'Choose the invoice file first.'); return; }
          var fd = new FormData(); fd.append('invoice_number', q('#fg-no').value.trim()); fd.append('invoice_date', q('#fg-dt').value); fd.append('gst_amount', q('#fg-gst').value); fd.append('invoice', f);
          this.disabled = true;
          api().post('/gst-claims/' + d.id + '/invoice', fd).then(function (r) { msgBox(m, r.data.message, true); load(); }).catch(function (e) { msgBox(m, errText(e)); q('#fg-send').disabled = false; });
        };
        if (q('#fg-ok')) q('#fg-ok').onclick = function () {
          this.disabled = true;
          api().post('/gst-claims/' + d.id + '/approve').then(function (r) { if (r.status !== 202) msgBox(m, r.data.message, true); load(); }).catch(function (e) { msgBox(m, errText(e)); q('#fg-ok').disabled = false; });
        };
        if (q('#fg-rej')) q('#fg-rej').onclick = function () {
          var why = q('#fg-why').value.trim(); if (!why) { msgBox(m, 'Write the reason so the partner can fix the invoice.'); return; }
          api().post('/gst-claims/' + d.id + '/reject', { reason: why }).then(function (r) { msgBox(m, r.data.message, true); load(); }).catch(function (e) { msgBox(m, errText(e)); });
        };
      }).catch(function (e) { box.innerHTML = ''; msgBox(m, errText(e)); });
    }
    function adminCard() {
      var box = root.querySelector('#fg-admin');
      if (box.getAttribute('data-done')) return; box.setAttribute('data-done', '1');
      api().get('/admin/finance-settings').then(function (r) {
        var s = r.data.data || {}, g = s.commission_gst_claim || {}, sa = user().role === 'super_admin';
        box.innerHTML = '<div class="fg-card"><div class="fg-row"><label>Month<input class="fg-in" id="fg-per" type="month" value="' + lastMonth() + '"></label>'
          + '<button type="button" class="fg-btn" id="fg-build" style="align-self:flex-end">Build statements</button><button type="button" class="fg-btn sec" id="fg-csv" style="align-self:flex-end">Download the register (CSV)</button></div>'
          + '<p class="fg-lead" style="margin-top:8px">Statements for last month are also built by themselves on the 2nd of each month. A statement a partner has already sent an invoice for is never changed.</p>'
          + (sa ? '<div class="fg-row"><label style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" id="fg-on"' + (g.enabled ? ' checked' : '') + '> GST on commission is on</label><label>GST rate %<input class="fg-in" id="fg-rate" type="number" min="0" max="28" step="0.5" value="' + esc(g.rate == null ? 18 : g.rate) + '" style="width:90px"></label><button type="button" class="fg-btn sec" id="fg-save" style="align-self:flex-end">Save</button></div><p class="fg-lead">Switch this on only after your CA confirms how GST on partner commission is treated.</p>' : '')
          + '</div>';
        var q = function (x) { return box.querySelector(x); };
        q('#fg-build').onclick = function () { api().post('/gst-claims/build', { period: q('#fg-per').value }).then(function (r) { msgBox(m, r.data.message, true); load(); }).catch(function (e) { msgBox(m, errText(e)); }); };
        q('#fg-csv').onclick = function () { download('/gst-claims', { format: 'csv', status: state.status }, 'gst-on-commission.csv').catch(function (e) { msgBox(m, errText(e)); }); };
        if (q('#fg-save')) q('#fg-save').onclick = function () {
          api().put('/admin/finance-settings', { commission_gst_claim: { enabled: q('#fg-on').checked, rate: Number(q('#fg-rate').value) } }).then(function () { msgBox(m, 'Saved.', true); load(); }).catch(function (e) { msgBox(m, errText(e)); });
        };
      }).catch(function () { box.innerHTML = ''; });
    }
    load();
  }

  /* ---------------- Credit bills ---------------- */
  function creditBills(root) {
    var qs = new URLSearchParams(location.search), who = qs.get('user_id');
    root.innerHTML = '<div class="fg"><h1>Credit bills</h1><p class="fg-lead">Every booking paid on credit is a bill. Money coming in pays the oldest bill first. The ageing shows how long each unpaid bill has been open.</p><div id="fg-m"></div><div id="fg-body"><p>Loading…</p></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body');
    if (isStaff() && !who) return overview();
    one(who);

    function overview() {
      api().get('/credit-bills/overview').then(function (r) {
        var rows = r.data.data, b = r.data.meta.buckets;
        body.innerHTML = '<div class="fg-card"><button type="button" class="fg-btn sec" id="fg-csv">Download (CSV)</button></div><div class="fg-card fg-scroll"><table><thead><tr><th>Partner login</th><th>Account</th><th class="fg-num">Limit</th><th class="fg-num">Used</th><th class="fg-num">Overdue</th>'
          + b.map(function (x) { return '<th class="fg-num">' + x + ' days</th>'; }).join('') + '<th class="fg-num">Interest</th><th></th></tr></thead><tbody>'
          + (rows.length ? rows.map(function (w) {
            return '<tr><td>' + esc(w.name) + '</td><td>' + esc(w.account) + '</td><td class="fg-num">' + money(w.credit_limit) + '</td><td class="fg-num">' + money(w.credit_used) + '</td><td class="fg-num">' + (Number(w.overdue) ? '<b style="color:#be123c">' + money(w.overdue) + '</b>' : '') + '</td>'
              + b.map(function (x) { return '<td class="fg-num">' + (Number(w.ageing[x]) ? money(w.ageing[x]) : '') + '</td>'; }).join('') + '<td class="fg-num">' + (Number(w.interest_open) ? money(w.interest_open) : '') + '</td><td><a href="/credit-bills?user_id=' + w.user_id + '">Bills</a></td></tr>';
          }).join('') : '<tr><td colspan="12">No partner is using credit.</td></tr>') + '</tbody></table></div>';
        body.querySelector('#fg-csv').onclick = function () { download('/credit-bills/overview', { format: 'csv' }, 'credit-ageing.csv'); };
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    function one(uid) {
      var settled = false;
      function load() {
        api().get('/credit-bills', { params: { user_id: uid || undefined, settled: settled ? 1 : 0 } }).then(function (r) {
          var s = r.data.summary, a = r.data.ageing, bills = r.data.data, cur = s.currency;
          body.innerHTML = (uid && isStaff() ? '<p><a href="/credit-bills">← All partners</a></p>' : '')
            + '<div class="fg-card"><div style="font-weight:600;margin-bottom:8px">' + esc(s.owner.name) + (s.owner.account ? ' · ' + esc(s.owner.account) : '') + '</div><div class="fg-kpi">'
            + '<div><span>Credit limit</span><b>' + money(s.credit_limit, cur) + '</b></div><div><span>Used</span><b>' + money(s.credit_used, cur) + '</b></div><div><span>Available</span><b>' + money(s.credit_available, cur) + '</b></div>'
            + '<div><span>Overdue</span><b style="color:' + (Number(s.overdue) ? '#be123c' : 'inherit') + '">' + money(s.overdue, cur) + '</b></div>'
            + (Number(s.interest_open.amount) ? '<div><span>Interest so far (' + s.interest_open.rate_percent + '% a year)</span><b>' + money(s.interest_open.amount, cur) + '</b></div>' : '') + '</div>'
            + '<div class="fg-kpi">' + Object.keys(a).map(function (k) { return '<div><span>' + k + ' days</span><b>' + money(a[k], cur) + '</b></div>'; }).join('') + '</div>'
            + '<div class="fg-row"><label style="flex-direction:row;align-items:center;gap:6px"><input type="checkbox" id="fg-set"' + (settled ? ' checked' : '') + '> Show settled bills too</label><button type="button" class="fg-btn sec" id="fg-csv">Download (CSV)</button>'
            + (!isStaff() ? '<a class="fg-btn" style="text-decoration:none" href="/offline-payments">Pay by bank deposit</a>' : '') + '</div></div>'
            + '<div class="fg-card fg-scroll"><table><thead><tr><th>Bill</th><th>Date</th><th>Booking</th><th>Details</th><th class="fg-num">Amount</th><th class="fg-num">Unpaid</th><th>Due</th><th>Age</th></tr></thead><tbody>'
            + (bills.length ? bills.map(function (b) {
              return '<tr><td>' + esc(b.bill_number) + '</td><td>' + day(b.date) + '</td><td>' + esc(b.booking || '') + '</td><td>' + esc(b.description) + '</td><td class="fg-num">' + money(b.amount, cur) + '</td>'
                + '<td class="fg-num">' + (Number(b.outstanding) ? money(b.outstanding, cur) : '<span class="fg-tag fg-ok">Paid ' + day(b.settled_on) + '</span>') + '</td><td>' + day(b.due_date) + (b.overdue ? ' <span class="fg-tag fg-bad">Overdue</span>' : '') + '</td><td>' + b.days + ' days</td></tr>';
            }).join('') : '<tr><td colspan="8">No unpaid credit bills.</td></tr>') + '</tbody></table></div>';
          body.querySelector('#fg-set').onchange = function () { settled = this.checked; load(); };
          body.querySelector('#fg-csv').onclick = function () { download('/credit-bills', { user_id: uid || undefined, settled: settled ? 1 : 0, format: 'csv' }, 'credit-bills.csv'); };
        }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
      }
      load();
    }
  }

  /* ---------------- TDS centre ---------------- */
  function tdsCentre(root) {
    var fy = fyNow();
    root.innerHTML = '<div class="fg"><h1>TDS centre</h1><p class="fg-lead"></p><div id="fg-m"></div><div class="fg-card fg-row"><label>Financial year<select class="fg-in" id="fg-fy"></select></label><label id="fg-ql" style="display:none">Quarter<select class="fg-in" id="fg-q"><option>Q1</option><option>Q2</option><option>Q3</option><option>Q4</option></select></label></div><div id="fg-body"></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), sel = root.querySelector('#fg-fy');
    var y0 = Number(fy.slice(0, 4)); for (var y = y0; y >= y0 - 3; y--) sel.innerHTML += '<option>' + y + '-' + String(y + 1).slice(-2) + '</option>';
    root.querySelector('.fg-lead').textContent = isStaff()
      ? 'TDS deducted from partner commission, per quarter. Download each partner\'s certificate (Form 16A, or Form 131 under the Income-tax Act 2025) from TRACES and upload it here; the partner downloads it from its own TDS centre.'
      : 'Commission we paid you, the TDS we deducted on it and your TDS certificate for each quarter. TDS shows in your Form 26AS / AIS once we file the quarterly return.';
    sel.onchange = load; root.querySelector('#fg-q').onchange = load;
    if (isStaff()) root.querySelector('#fg-ql').style.display = '';
    function load() {
      fy = sel.value; body.innerHTML = '<p>Loading…</p>';
      if (isStaff()) return staff();
      api().get('/tds-centre', { params: { financial_year: fy } }).then(function (r) {
        var meta = r.data.meta;
        body.innerHTML = (!meta.pan ? '<div class="fg-msg fg-bad">Your account has no PAN, so TDS is taken at the higher rate. Add your PAN in Business verification.</div>' : '')
          + '<div class="fg-card fg-scroll"><table><thead><tr><th>Quarter</th><th class="fg-num">Bookings</th><th class="fg-num">Commission</th><th class="fg-num">TDS</th><th class="fg-num">Paid to wallet</th><th>Certificate</th><th></th></tr></thead><tbody>'
          + r.data.data.map(function (q) {
            return '<tr><td>' + q.quarter + '<br><small>' + day(q.from) + ' to ' + day(q.to) + '</small></td><td class="fg-num">' + q.bookings + '</td><td class="fg-num">' + money(q.commission) + '</td><td class="fg-num">' + money(q.tds) + '</td><td class="fg-num">' + money(q.paid_to_wallet) + '</td>'
              + '<td>' + (q.certificate ? '<button type="button" class="fg-btn sec" data-cert="' + q.certificate.id + '">Form ' + esc(q.certificate.form) + '</button>' : (q.tds ? '<small>Expected after ' + day(q.certificate_due) + '</small>' : '')) + '</td>'
              + '<td>' + (q.bookings ? '<button type="button" class="fg-btn sec" data-csv="' + q.quarter + '">Bookings (CSV)</button>' : '') + '</td></tr>';
          }).join('') + '</tbody></table></div>';
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    body.addEventListener('click', function (e) {
      var c = e.target.getAttribute('data-cert'), q = e.target.getAttribute('data-csv');
      if (c) download('/tds-centre/certificates/' + c, {}, 'TDS-certificate-' + fy + '.pdf').catch(function (er) { msgBox(m, errText(er)); });
      if (q) download('/tds-centre', { financial_year: fy, quarter: q, format: 'csv' }, 'tds-' + fy + '-' + q + '.csv').catch(function (er) { msgBox(m, errText(er)); });
    });
    function staff() {
      var qtr = root.querySelector('#fg-q').value;
      api().get('/tds-centre/partners', { params: { financial_year: fy, quarter: qtr } }).then(function (r) {
        var rows = r.data.data;
        body.innerHTML = '<div class="fg-card"><small>Certificates for this quarter come on TRACES after ' + day(r.data.meta.certificate_due) + '.</small></div><div class="fg-card fg-scroll"><table><thead><tr><th>Partner</th><th>PAN</th><th class="fg-num">Commission</th><th class="fg-num">TDS</th><th>Certificate</th><th>Upload</th></tr></thead><tbody>'
          + (rows.length ? rows.map(function (p) {
            return '<tr><td>' + esc(p.partner) + '</td><td>' + esc(p.pan || 'not given') + '</td><td class="fg-num">' + money(p.commission) + '</td><td class="fg-num">' + money(p.tds) + '</td>'
              + '<td>' + (p.certificate ? '<span class="fg-tag fg-ok">Form ' + esc(p.certificate.form) + '</span>' + (p.certificate.downloaded_at ? ' <small>downloaded</small>' : '') : '<span class="fg-tag fg-wait">Not uploaded</span>') + '</td>'
              + '<td><div class="fg-row"><select class="fg-in" data-form="' + p.tenant_id + '"><option value="16A">Form 16A</option><option value="131">Form 131</option></select><input class="fg-in" data-no="' + p.tenant_id + '" placeholder="Certificate no." style="width:130px"><input type="file" accept=".pdf" data-file="' + p.tenant_id + '"><button type="button" class="fg-btn sec" data-up="' + p.tenant_id + '">Upload</button></div></td></tr>';
          }).join('') : '<tr><td colspan="6">No TDS was deducted in this quarter.</td></tr>') + '</tbody></table></div>';
        [].forEach.call(body.querySelectorAll('[data-up]'), function (b) {
          b.onclick = function () {
            var id = b.getAttribute('data-up'), f = body.querySelector('[data-file="' + id + '"]').files[0];
            if (!f) { msgBox(m, 'Choose the certificate PDF first.'); return; }
            var fd = new FormData(); fd.append('tenant_id', id); fd.append('financial_year', fy); fd.append('quarter', qtr);
            fd.append('form', body.querySelector('[data-form="' + id + '"]').value); fd.append('certificate_number', body.querySelector('[data-no="' + id + '"]').value.trim()); fd.append('file', f);
            api().post('/tds-centre/certificates', fd).then(function (res) { msgBox(m, res.data.message, true); staff(); }).catch(function (e) { msgBox(m, errText(e)); });
          };
        });
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    load();
  }

  /* ---------------- Account managers (staff) ---------------- */
  function accountManagers(root) {
    root.innerHTML = '<div class="fg"><h1>Account managers</h1><p class="fg-lead">Pick the FyndMyTrip staff member who looks after each partner. Partners see their manager\'s name, email and phone on their dashboard; agents under a white-label see the white-label\'s manager unless they have their own.</p><div id="fg-m"></div><div class="fg-card"><input class="fg-in" id="fg-s" placeholder="Search accounts" style="width:260px"></div><div id="fg-body"><p>Loading…</p></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), t;
    root.querySelector('#fg-s').oninput = function () { clearTimeout(t); var v = this.value; t = setTimeout(function () { load(v); }, 300); };
    function load(search) {
      api().get('/account-managers', { params: { search: search || undefined } }).then(function (r) {
        var staff = r.data.data, opts = '<option value="">No one</option>' + staff.map(function (s) { return '<option value="' + s.id + '">' + esc(s.name) + ' (' + esc(s.email) + ')</option>'; }).join('');
        body.innerHTML = '<div class="fg-card fg-scroll"><table><thead><tr><th>Account</th><th>Type</th><th>Account manager</th></tr></thead><tbody>' + r.data.accounts.map(function (a) {
          return '<tr><td>' + esc(a.name) + '</td><td>' + esc(String(a.type).replace('_', ' ')) + '</td><td><select class="fg-in" data-t="' + a.id + '">' + opts.replace('value="' + a.account_manager_user_id + '"', 'value="' + a.account_manager_user_id + '" selected') + '</select></td></tr>';
        }).join('') + '</tbody></table></div>';
        [].forEach.call(body.querySelectorAll('select[data-t]'), function (s) {
          s.onchange = function () { api().put('/tenants/' + s.getAttribute('data-t') + '/account-manager', { user_id: s.value ? Number(s.value) : null }).then(function () { msgBox(m, 'Saved.', true); }).catch(function (e) { msgBox(m, errText(e)); }); };
        });
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    load();
  }

  /* ---------------- Dashboard: low balance + account manager ---------------- */
  function dashboard(root) {
    if (isStaff()) return;
    api().get('/partner-dashboard/extras').then(function (r) {
      var d = r.data.data || {}, lb = d.low_balance, am = d.account_manager, html = '';
      if (lb && lb.low) html += '<div class="fg-msg fg-bad fg-row" role="alert" style="justify-content:space-between"><span>The money you can spend in your wallet is ' + money(lb.spendable, lb.currency) + ', below your alert level of ' + money(lb.alert_below, lb.currency) + '. Bookings stop when it runs out.</span><a class="fg-btn" style="text-decoration:none" href="/wallet">Recharge</a></div>';
      var card = '';
      if (am) card += '<div><div style="font-size:12px;color:#64748b">Your account manager</div><b>' + esc(am.name) + '</b><div><a href="mailto:' + esc(am.email) + '">' + esc(am.email) + '</a>' + (am.phone ? ' · <a href="tel:' + esc(am.phone) + '">' + esc(am.phone) + '</a>' : '') + '</div></div>';
      if (lb) card += '<div><div style="font-size:12px;color:#64748b">Low balance alert</div><div class="fg-row"><input class="fg-in" id="fg-lb" type="number" min="0" step="100" placeholder="Off" value="' + esc(lb.alert_below || '') + '" style="width:130px"><button type="button" class="fg-btn sec" id="fg-lbs">Save</button></div><small>We show a banner and email you once a day while you are under it.</small></div>';
      if (card) html += '<div class="fg-card fg-row" style="justify-content:space-between;gap:20px">' + card + '</div>';
      html += '<div id="fg-holds"></div>';
      root.innerHTML = '<div class="fg" style="max-width:none">' + html + '<div id="fg-m"></div></div>';
      // On-hold bookings (gaps-3): what still has to be paid, nearest deadline first.
      api().get('/booking-finder', { params: { tab: 'on_hold', per_page: 10 } }).then(function (h) {
        var rows = (h.data.data || []).slice().sort(function (a, b) { return String(a.hold_expires_at).localeCompare(String(b.hold_expires_at)); });
        if (!rows.length) return;
        root.querySelector('#fg-holds').innerHTML = '<div class="fg-card"><div class="fg-row" style="justify-content:space-between"><b>On hold: pay before the seats are released</b><a href="/booking-finder?tab=on_hold">All on hold</a></div><table><tbody>'
          + rows.slice(0, 5).map(function (b) { return '<tr><td>' + esc(b.booking) + '</td><td>' + esc(b.summary) + '</td><td>' + (b.hold_expires_at ? 'Pay by ' + new Date(b.hold_expires_at).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }) : '') + '</td><td class="fg-num">' + money(b.amount, b.currency) + '</td><td>' + (b.pay_path ? '<a class="fg-btn" style="text-decoration:none" href="/my-bookings">Pay now</a>' : '<a href="/manage-trip/' + b.id + '">Open</a>') + '</td></tr>'; }).join('')
          + '</tbody></table></div>';
      }).catch(function () {});
      var s = root.querySelector('#fg-lbs');
      if (s) s.onclick = function () {
        var v = root.querySelector('#fg-lb').value;
        api().put('/wallet/low-balance-alert', { below: v === '' ? null : Number(v) }).then(function (res) { msgBox(root.querySelector('#fg-m'), res.data.message, true); setTimeout(function () { dashboard(root); }, 1500); })
          .catch(function (e) { msgBox(root.querySelector('#fg-m'), errText(e)); });
      };
    }).catch(function () { root.innerHTML = ''; });
  }

  /* ---------------- Deposit form (above Offline payments) ---------------- */
  var MODES = { netbanking: 'Net banking', neft: 'NEFT', rtgs: 'RTGS', imps: 'IMPS', upi: 'UPI', cash_deposit: 'Cash deposit at bank', cheque: 'Cheque', card: 'Card', credit_memo: 'Credit memo', other: 'Other' };
  function deposit(root) {
    if (isStaff()) return;
    root.innerHTML = '<div class="fg" style="max-width:none"><details class="fg-card" id="fg-dep"><summary style="font-weight:700;cursor:pointer">Send a deposit request</summary><div id="fg-m" style="margin-top:10px"></div><div id="fg-form"><p>Loading…</p></div></details></div>';
    var m = root.querySelector('#fg-m'), form = root.querySelector('#fg-form');
    api().get('/offline-payments/form-options').then(function (r) {
      var o = r.data.data;
      form.innerHTML = '<div class="fg-grid">'
        + '<label>Type<select class="fg-in" name="payment_mode">' + o.modes.map(function (k) { return '<option value="' + k + '">' + esc(MODES[k] || k) + '</option>'; }).join('') + '</select></label>'
        + '<label>Amount (₹)<input class="fg-in" name="amount" type="number" min="1" step="0.01"></label>'
        + '<label>Date paid<input class="fg-in" name="transaction_date" type="date"></label>'
        + '<label>Bank reference / UTR<input class="fg-in" name="transaction_ref_number" maxlength="100"></label>'
        + (o.our_bank_accounts.length ? '<label>Paid into our account<select class="fg-in" name="our_bank_account"><option value="">Choose</option>' + o.our_bank_accounts.map(function (a) { return '<option>' + esc(a) + '</option>'; }).join('') + '</select></label>' : '')
        + '<label>Your bank<input class="fg-in" name="bank_name" maxlength="80"></label><label>Branch<input class="fg-in" name="branch" maxlength="80"></label>'
        + '<label data-for="cheque">Cheque number<input class="fg-in" name="cheque_number" maxlength="20"></label><label data-for="cheque">Cheque date<input class="fg-in" name="cheque_date" type="date"></label>'
        + '<label data-for="card">Card last 4 digits<input class="fg-in" name="card_last4" maxlength="4" inputmode="numeric"></label>'
        + '<label>Booking it pays for (optional)<input class="fg-in" name="booking_reference" maxlength="40"></label>'
        + '<label style="grid-column:1/-1">Remarks<input class="fg-in" name="remarks" maxlength="1000"></label>'
        + '<label>Receipt (PDF or picture, up to 5)<input class="fg-in" name="attachments" type="file" multiple accept=".pdf,.jpg,.jpeg,.png"></label></div>'
        + '<p><button type="button" class="fg-btn" id="fg-send">Send for checking</button></p><small>Our finance team checks the deposit against our bank statement and adds it to your wallet.</small>';
      var mode = form.querySelector('[name=payment_mode]');
      function showFields() { [].forEach.call(form.querySelectorAll('[data-for]'), function (l) { l.style.display = l.getAttribute('data-for') === mode.value ? '' : 'none'; }); }
      mode.onchange = showFields; showFields();
      form.querySelector('#fg-send').onclick = function () {
        var fd = new FormData(), btn = this;
        [].forEach.call(form.querySelectorAll('[name]'), function (i) {
          if (i.type === 'file') { [].forEach.call(i.files, function (f) { fd.append('attachments[]', f); }); return; }
          if (i.closest('[data-for]') && i.closest('[data-for]').style.display === 'none') return;
          if (i.value.trim() !== '') fd.append(i.name, i.value.trim());
        });
        btn.disabled = true;
        api().post('/offline-payments', fd).then(function () {
          msgBox(m, 'Sent. We add it to your wallet once we see it in our bank.', true);
          [].forEach.call(form.querySelectorAll('input'), function (i) { i.value = ''; });
          btn.disabled = false;
          setTimeout(function () { location.reload(); }, 1800);
        }).catch(function (e) { msgBox(m, errText(e)); btn.disabled = false; });
      };
    }).catch(function () { root.innerHTML = ''; });
  }

  /* ---------------- Manage bookings (gaps-3) ---------------- */
  var TABS = [['all', 'All'], ['on_hold', 'On hold'], ['upcoming', 'Upcoming'], ['unconfirmed', 'Not ticketed yet'], ['completed', 'Travelled'], ['cancelled', 'Cancelled'], ['refunds', 'Refunds'], ['failed', 'Failed']];
  var SERVICES = [['', 'All services'], ['flight', 'Flights'], ['hotel', 'Hotels'], ['bus', 'Buses'], ['cab', 'Cabs'], ['holiday', 'Holidays'], ['cruise', 'Cruises'], ['activity', 'Activities'], ['insurance', 'Insurance'], ['visa', 'Visa']];
  var STATUS_TXT = { held: ['On hold', 'fg-wait'], confirmed: ['Confirmed', 'fg-info'], ticketed: ['Ticketed', 'fg-ok'], cancelled: ['Cancelled', 'fg-bad'], failed: ['Failed', 'fg-bad'], refunded: ['Refunded', 'fg-info'], refund_processing: ['Refund in progress', 'fg-wait'] };
  var FIELDS = ['tab', 'module', 'travel_from', 'travel_to', 'booked_from', 'booked_to', 'traveller', 'pnr', 'airline', 'search', 'exclude_status'];
  function bookingFinder(root) {
    var st = { f: { tab: new URLSearchParams(location.search).get('tab') || 'all' }, view: 'list', month: new Date().toISOString().slice(0, 7), page: 1 };
    var u = user(), staffish = u.role !== 'customer';
    root.innerHTML = '<div class="fg"><h1>Manage bookings</h1><p class="fg-lead">Every booking in one place: pick a tab, narrow it down with the filters, save the filters you use often, see bookings by travel date, and download the list.</p><div id="fg-m"></div>'
      + '<div class="fg-tabs" id="fg-tabs"></div>'
      + '<div class="fg-card"><div class="fg-grid">'
      + '<label>Service<select class="fg-in" data-f="module">' + SERVICES.map(function (x) { return '<option value="' + x[0] + '">' + x[1] + '</option>'; }).join('') + '</select></label>'
      + '<label>Travel from<input class="fg-in" type="date" data-f="travel_from"></label><label>Travel to<input class="fg-in" type="date" data-f="travel_to"></label>'
      + '<label>Booked from<input class="fg-in" type="date" data-f="booked_from"></label><label>Booked to<input class="fg-in" type="date" data-f="booked_to"></label>'
      + '<label>Traveller name<input class="fg-in" data-f="traveller" maxlength="80"></label><label>PNR or ticket number<input class="fg-in" data-f="pnr" maxlength="40"></label>'
      + '<label>Airline<input class="fg-in" data-f="airline" maxlength="60" placeholder="e.g. IndiGo"></label><label>Booking ID, email or phone<input class="fg-in" data-f="search" maxlength="80"></label>'
      + '<label>Leave out<select class="fg-in" data-f="exclude_status"><option value="">Nothing</option><option value="cancelled,failed">Cancelled and failed</option><option value="cancelled,failed,refunded">Cancelled, failed and refunded</option><option value="held">On hold</option></select></label>'
      + '</div><div class="fg-row" style="margin-top:10px"><button type="button" class="fg-btn" id="fg-go">Show</button><button type="button" class="fg-btn sec" id="fg-clr">Clear</button>'
      + '<select class="fg-in" id="fg-saved"><option value="">Saved filters</option></select><button type="button" class="fg-btn sec" id="fg-save">Save these filters</button><button type="button" class="fg-btn sec" id="fg-del" style="display:none">Delete saved</button>'
      + '<span style="flex:1"></span><button type="button" class="fg-btn sec" id="fg-view">Calendar</button><button type="button" class="fg-btn sec" id="fg-dl">Download</button></div></div>'
      + '<div id="fg-body"><p>Loading…</p></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), saved = [];
    function q(sel) { return root.querySelector(sel); }
    function read() { [].forEach.call(root.querySelectorAll('[data-f]'), function (i) { st.f[i.getAttribute('data-f')] = i.value; }); }
    function write() { [].forEach.call(root.querySelectorAll('[data-f]'), function (i) { i.value = st.f[i.getAttribute('data-f')] || ''; }); }
    function params() { var p = {}; FIELDS.forEach(function (k) { if (st.f[k]) p[k] = st.f[k]; }); return p; }
    function counts() {
      api().get('/booking-finder/counts').then(function (r) {
        var c = r.data.data;
        q('#fg-tabs').innerHTML = TABS.map(function (t) { return '<button type="button" class="fg-tab' + (st.f.tab === t[0] ? ' on' : '') + '" data-t="' + t[0] + '">' + t[1] + ' <small>' + (c[t[0]] || 0) + '</small></button>'; }).join('');
      }).catch(function () {});
    }
    q('#fg-tabs').addEventListener('click', function (e) { var b = e.target.closest('[data-t]'); if (b) { st.f.tab = b.getAttribute('data-t'); st.page = 1; [].forEach.call(root.querySelectorAll('.fg-tab'), function (x) { x.classList.toggle('on', x === b); }); load(); } });
    function load() {
      read(); m.innerHTML = ''; body.innerHTML = '<p>Loading…</p>';
      var p = params();
      if (st.view === 'calendar') { p.view = 'calendar'; p.month = st.month; } else { p.page = st.page; }
      api().get('/booking-finder', { params: p }).then(function (r) { st.view === 'calendar' ? cal(r.data.data) : list(r.data); }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    function status(s) { var x = STATUS_TXT[s] || [s, 'fg-info']; return '<span class="fg-tag ' + x[1] + '">' + esc(x[0]) + '</span>'; }
    function list(r) {
      var rows = r.data;
      body.innerHTML = '<div class="fg-card fg-scroll"><table><thead><tr><th>Booking</th><th>Details</th><th>Travellers</th><th>Travel</th><th>PNR</th><th class="fg-num">Amount</th><th>Status</th><th></th></tr></thead><tbody>'
        + (rows.length ? rows.map(function (b) {
          var exp = b.hold_expires_at ? '<br><small>Pay by ' + new Date(b.hold_expires_at).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }) + '</small>' : '';
          var trv = b.travellers.map(function (t) { return esc(t.name) + (t.ticket_number ? ' <small>' + esc(t.ticket_number) + '</small>' : '') + (t.emd_numbers.length ? ' <small>EMD ' + esc(t.emd_numbers.map(function (e) { return e.number; }).join(', ')) + '</small>' : '') + (t.cancelled ? ' <span class="fg-tag fg-bad">cancelled</span>' : ''); }).join('<br>');
          var acts = (b.pay_path ? '<a class="fg-btn" style="text-decoration:none" href="/my-bookings" title="Pay from My bookings">Pay now</a> ' : '')
            + '<a href="/manage-trip/' + b.id + '">Manage</a>' + (staffish ? ' · <a href="/booking-activity/' + b.id + '">Activity</a>' : '');
          return '<tr><td><b>' + esc(b.booking) + '</b><br><small>' + esc(b.module) + ' · booked ' + day(String(b.booked_at).slice(0, 10)) + '</small></td><td>' + esc(b.summary) + '</td><td>' + trv + '</td><td>' + day(b.travel_date) + '</td><td>' + esc(b.pnr || '') + (b.pcc ? '<br><small>PCC ' + esc(b.pcc) + '</small>' : '') + '</td>'
            + '<td class="fg-num">' + money(b.amount, b.currency) + '</td><td>' + status(b.status) + exp + '</td><td style="white-space:nowrap">' + acts + '</td></tr>';
        }).join('') : '<tr><td colspan="8">No bookings match these filters.</td></tr>') + '</tbody></table></div>'
        + '<div class="fg-row"><button type="button" class="fg-btn sec" id="fg-prev"' + (r.current_page > 1 ? '' : ' disabled') + '>Previous</button><span>Page ' + r.current_page + ' of ' + Math.max(1, r.last_page) + ' · ' + r.total + ' bookings</span><button type="button" class="fg-btn sec" id="fg-next"' + (r.current_page < r.last_page ? '' : ' disabled') + '>Next</button></div>';
      q('#fg-prev').onclick = function () { st.page--; load(); };
      q('#fg-next').onclick = function () { st.page++; load(); };
    }
    function cal(days) {
      var first = new Date(st.month + '-01T00:00:00'), y = first.getFullYear(), mo = first.getMonth(), n = new Date(y, mo + 1, 0).getDate(), lead = (first.getDay() + 6) % 7;
      var by = {}; days.forEach(function (d) { by[d.date] = d; });
      var cells = '';
      for (var i = 0; i < lead; i++) cells += '<div></div>';
      for (var dd = 1; dd <= n; dd++) {
        var key = y + '-' + String(mo + 1).padStart(2, '0') + '-' + String(dd).padStart(2, '0'), d = by[key];
        cells += '<div style="border:1px solid #e2e8f0;border-radius:8px;min-height:84px;padding:6px;background:' + (d ? '#fff' : '#f8fafc') + '"><div style="font-weight:700">' + dd + (d ? ' <span class="fg-tag fg-info">' + d.count + '</span>' : '') + '</div>'
          + (d ? d.bookings.slice(0, 3).map(function (b) { return '<div style="font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><a href="/manage-trip/' + b.id + '" title="' + esc(b.summary) + '">' + esc(b.booking) + '</a></div>'; }).join('') + (d.count > 3 ? '<small>+' + (d.count - 3) + ' more</small>' : '') : '') + '</div>';
      }
      body.innerHTML = '<div class="fg-card"><div class="fg-row" style="justify-content:space-between;margin-bottom:8px"><button type="button" class="fg-btn sec" id="fg-pm">←</button><b>' + first.toLocaleDateString('en-IN', { month: 'long', year: 'numeric' }) + '</b><button type="button" class="fg-btn sec" id="fg-nm">→</button></div>'
        + '<div style="display:grid;grid-template-columns:repeat(7,1fr);gap:6px;font-size:12px;color:#64748b;margin-bottom:4px"><div>Mon</div><div>Tue</div><div>Wed</div><div>Thu</div><div>Fri</div><div>Sat</div><div>Sun</div></div>'
        + '<div style="display:grid;grid-template-columns:repeat(7,1fr);gap:6px">' + cells + '</div></div>';
      var shift = function (k) { var d = new Date(y, mo + k, 1); st.month = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0'); load(); };
      q('#fg-pm').onclick = function () { shift(-1); }; q('#fg-nm').onclick = function () { shift(1); };
    }
    function loadSaved() {
      api().get('/saved-filters', { params: { screen: 'booking-finder' } }).then(function (r) {
        saved = r.data.data;
        q('#fg-saved').innerHTML = '<option value="">Saved filters</option>' + saved.map(function (f) { return '<option value="' + f.id + '">' + esc(f.name) + '</option>'; }).join('');
        q('#fg-del').style.display = 'none';
      }).catch(function () {});
    }
    q('#fg-saved').onchange = function () {
      var f = saved.filter(function (x) { return String(x.id) === q('#fg-saved').value; })[0];
      q('#fg-del').style.display = f ? '' : 'none';
      if (f) { st.f = Object.assign({ tab: 'all' }, f.filters); write(); st.page = 1; counts(); load(); }
    };
    q('#fg-save').onclick = function () {
      read(); var name = (window.prompt('Name for these filters', '') || '').trim(); if (!name) return;
      api().post('/saved-filters', { screen: 'booking-finder', name: name, filters: params() }).then(function (r) { msgBox(m, r.data.message, true); loadSaved(); }).catch(function (e) { msgBox(m, errText(e)); });
    };
    q('#fg-del').onclick = function () { api().delete('/saved-filters/' + q('#fg-saved').value).then(function () { msgBox(m, 'Deleted.', true); loadSaved(); }); };
    q('#fg-go').onclick = function () { st.page = 1; load(); };
    q('#fg-clr').onclick = function () { st.f = { tab: st.f.tab }; write(); st.page = 1; load(); };
    q('#fg-view').onclick = function () { st.view = st.view === 'list' ? 'calendar' : 'list'; this.textContent = st.view === 'list' ? 'Calendar' : 'List'; load(); };
    q('#fg-dl').onclick = function () {
      read(); var btn = this; btn.disabled = true;
      api().post('/downloads', { kind: 'bookings', params: params() }).then(function (r) {
        var d = r.data.data; msgBox(m, r.data.message, true);
        download('/downloads/' + d.id + '/file', {}, d.filename || d.reference + '.csv');
      }).catch(function (e) { msgBox(m, errText(e)); }).then(function () { btn.disabled = false; });
    };
    write(); counts(); loadSaved(); load();
  }

  /* ---------------- Download centre (gaps-3) ---------------- */
  function downloadCentre(root) {
    root.innerHTML = '<div class="fg"><h1>Download centre</h1><p class="fg-lead">Ask for a report and it is made at once. Each one gets a reference and stays here for 30 days, so you can download it again.</p><div id="fg-m"></div>'
      + '<div class="fg-card"><div class="fg-grid"><label>Report<select class="fg-in" id="fg-k"></select></label><label>From<input class="fg-in" type="date" id="fg-from"></label><label>To<input class="fg-in" type="date" id="fg-to"></label>'
      + '<label id="fg-fyl" style="display:none">Financial year<input class="fg-in" id="fg-fy" value="' + fyNow() + '"></label><label id="fg-ql" style="display:none">Quarter<select class="fg-in" id="fg-qt"><option>Q1</option><option>Q2</option><option>Q3</option><option>Q4</option></select></label></div>'
      + '<p><button type="button" class="fg-btn" id="fg-make">Make the report</button></p></div><div id="fg-body"><p>Loading…</p></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), k = root.querySelector('#fg-k');
    api().get('/downloads/kinds').then(function (r) { k.innerHTML = r.data.data.map(function (x) { return '<option value="' + esc(x.kind) + '">' + esc(x.label) + '</option>'; }).join(''); k.onchange(); });
    k.onchange = function () { var tq = k.value === 'tds_quarter'; root.querySelector('#fg-fyl').style.display = tq ? '' : 'none'; root.querySelector('#fg-ql').style.display = tq ? '' : 'none'; };
    root.querySelector('#fg-make').onclick = function () {
      var kind = k.value, from = root.querySelector('#fg-from').value, to = root.querySelector('#fg-to').value, p = {};
      if (kind === 'bookings') { if (from) p.booked_from = from; if (to) p.booked_to = to; }
      else if (kind === 'tds_quarter') { p.financial_year = root.querySelector('#fg-fy').value; p.quarter = root.querySelector('#fg-qt').value; }
      else { if (from) p.from = from; if (to) p.to = to; }
      var btn = this; btn.disabled = true;
      api().post('/downloads', { kind: kind, params: p }).then(function (r) { msgBox(m, r.data.message, true); load(); }).catch(function (e) { msgBox(m, errText(e)); load(); }).then(function () { btn.disabled = false; });
    };
    function load() {
      api().get('/downloads').then(function (r) {
        var rows = r.data.data;
        body.innerHTML = '<div class="fg-card fg-scroll"><table><thead><tr><th>Reference</th><th>Report</th><th>Asked</th><th class="fg-num">Rows</th><th>Status</th><th></th></tr></thead><tbody>'
          + (rows.length ? rows.map(function (d) {
            return '<tr><td>' + esc(d.reference) + '</td><td>' + esc(d.label) + '<br><small>' + esc(Object.keys(d.params || {}).map(function (x) { return x.replace('_', ' ') + ': ' + d.params[x]; }).join(' · ')) + '</small></td><td>' + new Date(d.requested_at).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }) + '</td>'
              + '<td class="fg-num">' + d.rows + '</td><td>' + (d.status === 'ready' ? '<span class="fg-tag fg-ok">Ready</span>' : '<span class="fg-tag fg-bad">Not made</span><br><small>' + esc(d.error) + '</small>') + '</td>'
              + '<td>' + (d.status === 'ready' ? '<button type="button" class="fg-btn sec" data-d="' + d.id + '" data-n="' + esc(d.filename || d.reference) + '">Download</button>' : '') + '</td></tr>';
          }).join('') : '<tr><td colspan="6">Nothing asked for yet.</td></tr>') + '</tbody></table></div>';
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    body.addEventListener('click', function (e) { var id = e.target.getAttribute('data-d'); if (id) download('/downloads/' + id + '/file', {}, e.target.getAttribute('data-n')).then(load).catch(function (er) { msgBox(m, errText(er)); }); });
    load();
  }

  /* ---------------- The bell in the header (gaps-2) ---------------- */
  // Every signed-in login: unread count on a bell in the top bar, a list of the
  // latest lines, open one to go to its page, mark one or all read. Polls once a
  // minute while the tab is visible.
  var BELL_CSS = '.fg-bell{position:relative;border:0;background:transparent;cursor:pointer;padding:6px;border-radius:999px;line-height:0;color:inherit}.fg-bell:hover{background:rgba(15,23,42,.06)}'
    + '.fg-bell b{position:absolute;top:0;right:0;min-width:17px;height:17px;border-radius:999px;background:#e11d48;color:#fff;font-size:11px;line-height:17px;text-align:center;padding:0 4px}'
    + '.fg-bp{position:fixed;z-index:9998;width:min(380px,calc(100vw - 16px));max-height:70vh;overflow:auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 12px 32px rgba(15,23,42,.18);font-size:14px;color:#0f172a}'
    + '.fg-bp header{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border-bottom:1px solid #f1f5f9;position:sticky;top:0;background:#fff}.fg-bp a,.fg-bp button.fg-li{display:block;width:100%;text-align:left;border:0;background:none;padding:10px 12px;border-bottom:1px solid #f8fafc;color:inherit;text-decoration:none;cursor:pointer}'
    + '.fg-bp .un{background:#f0f9ff}.fg-bp .un strong:before{content:"";display:inline-block;width:7px;height:7px;border-radius:50%;background:#0284c7;margin-right:6px;vertical-align:middle}.fg-bp small{color:#64748b;display:block;margin-top:2px}';
  var bellState = { btn: null, panel: null, unread: 0, timer: null };
  function ago(iso) { var s = (Date.now() - new Date(iso).getTime()) / 1000; if (s < 60) return 'just now'; if (s < 3600) return Math.floor(s / 60) + ' min ago'; if (s < 86400) return Math.floor(s / 3600) + ' h ago'; return new Date(iso).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }); }
  function setBadge(n) {
    bellState.unread = n; if (!bellState.btn) return;
    var b = bellState.btn.querySelector('b'); if (b) b.remove();
    if (n > 0) { b = document.createElement('b'); b.textContent = n > 99 ? '99+' : String(n); bellState.btn.appendChild(b); }
    bellState.btn.setAttribute('aria-label', n ? 'Notifications, ' + n + ' unread' : 'Notifications');
  }
  function refreshCount() {
    if (!api() || !user().id || document.hidden) return;
    api().get('/notifications/count').then(function (r) { setBadge(r.data.data.unread); }).catch(function () {});
  }
  function closePanel() { if (bellState.panel) { bellState.panel.remove(); bellState.panel = null; document.removeEventListener('click', outside, true); } }
  function outside(e) { if (bellState.panel && !bellState.panel.contains(e.target) && !bellState.btn.contains(e.target)) closePanel(); }
  function openPanel() {
    if (bellState.panel) { closePanel(); return; }
    var p = document.createElement('div'); p.className = 'fg-bp'; p.setAttribute('role', 'dialog'); p.setAttribute('aria-label', 'Notifications');
    var r = bellState.btn.getBoundingClientRect();
    p.style.top = (r.bottom + 6) + 'px'; p.style.right = Math.max(8, window.innerWidth - r.right) + 'px';
    p.innerHTML = '<header><strong>Notifications</strong><button type="button" class="fg-btn sec" id="fg-ra" style="padding:4px 10px">Mark all read</button></header><div id="fg-bl"><p style="padding:12px">Loading…</p></div>';
    document.body.appendChild(p); bellState.panel = p;
    setTimeout(function () { document.addEventListener('click', outside, true); }, 0);
    p.querySelector('#fg-ra').onclick = function () { api().post('/notifications/read-all').then(function () { setBadge(0); [].forEach.call(p.querySelectorAll('.un'), function (x) { x.classList.remove('un'); }); }); };
    api().get('/notifications').then(function (res) {
      var rows = res.data.data, list = p.querySelector('#fg-bl');
      setBadge(res.data.meta.unread);
      if (!rows.length) { list.innerHTML = '<p style="padding:12px;color:#64748b">Nothing new. Bookings, payments, approvals and tickets show up here.</p>'; return; }
      list.innerHTML = rows.map(function (n) {
        return '<button type="button" class="fg-li' + (n.read ? '' : ' un') + '" data-id="' + n.id + '" data-link="' + esc(n.link || '') + '"><strong>' + esc(n.title) + '</strong>' + (n.body ? '<small>' + esc(n.body) + '</small>' : '') + '<small>' + esc(ago(n.created_at)) + '</small></button>';
      }).join('');
      list.onclick = function (e) {
        var li = e.target.closest('.fg-li'); if (!li) return;
        var id = li.getAttribute('data-id'), link = li.getAttribute('data-link');
        api().post('/notifications/' + id + '/read').then(function (x) { setBadge(x.data.data.unread); }).catch(function () {});
        li.classList.remove('un');
        if (link && link.charAt(0) === '/' && link.charAt(1) !== '/') { closePanel(); history.pushState({}, '', link); window.dispatchEvent(new PopStateEvent('popstate')); }
      };
    }).catch(function (e) { p.querySelector('#fg-bl').innerHTML = '<p style="padding:12px">' + esc(errText(e)) + '</p>'; });
  }
  function mountBell() {
    if (!user().id) { if (bellState.btn) { bellState.btn.remove(); bellState.btn = null; } return; }
    var header = document.querySelector('#root header');
    if (!header) return;
    if (bellState.btn && header.contains(bellState.btn)) return;
    if (!document.getElementById('fg-bell-css')) { var st = document.createElement('style'); st.id = 'fg-bell-css'; st.textContent = BELL_CSS + CSS; document.head.appendChild(st); }
    var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'fg-bell'; btn.setAttribute('data-testid', 'fmt-bell');
    btn.innerHTML = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/></svg>';
    btn.onclick = openPanel;
    // Right-hand group of the top bar (the last element child), else the end of the bar.
    var right = header.lastElementChild && header.lastElementChild !== header.firstElementChild ? header.lastElementChild : header;
    right.insertBefore(btn, right.firstChild);
    bellState.btn = btn; setBadge(bellState.unread); refreshCount();
  }
  function startBell() {
    setInterval(mountBell, 1500);
    bellState.timer = setInterval(refreshCount, 60000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) refreshCount(); });
    window.addEventListener('popstate', closePanel);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startBell); else startBell();

  /* ---------------- Staff roles and limits (gaps-4) ---------------- */
  function partnerStaff(root) {
    var staff = isStaff();
    root.innerHTML = '<div class="fg"><h1>Staff roles and limits</h1><p class="fg-lead">Give each login of the account a ready-made role, choose whether it sees every booking or only its own, and set how much it can book in a day. Add new logins on the Tenants page; adding one asks for a code we email to the account admin.</p>'
      + (staff ? '<div class="fg-card fg-row"><label>Partner account ID <input class="fg-in" id="fg-t" type="number" min="1" style="width:120px"></label><button type="button" class="fg-btn sec" id="fg-tl">Open</button></div>' : '')
      + '<div id="fg-m"></div><div id="fg-body">' + (staff ? '<p>Enter the partner account ID to see its logins.</p>' : '<p>Loading…</p>') + '</div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), tenantId = null;
    if (staff) root.querySelector('#fg-tl').onclick = function () { tenantId = root.querySelector('#fg-t').value; load(); };
    function load() {
      api().get('/partner-staff', { params: { tenant_id: tenantId || undefined } }).then(function (r) {
        var roles = r.data.meta.roles, opts = '<option value="">Rights set one by one</option>' + roles.map(function (x) { return '<option value="' + x.key + '">' + esc(x.label) + '</option>'; }).join('');
        body.innerHTML = '<div class="fg-card"><b>' + esc(r.data.meta.account) + '</b><ul style="margin:6px 0 0 18px;font-size:13px">' + roles.map(function (x) { return '<li><b>' + esc(x.label) + ':</b> ' + esc(x.description) + '</li>'; }).join('') + '</ul></div>'
          + '<div class="fg-card fg-scroll"><table><thead><tr><th>Login</th><th>Role</th><th>Sees</th><th class="fg-num">Daily limit (₹)</th><th class="fg-num">Booked today</th><th></th></tr></thead><tbody>'
          + r.data.data.map(function (u) {
            if (u.is_you) return '<tr><td>' + esc(u.name) + '<br><small>' + esc(u.email) + '</small></td><td colspan="5"><small>This is you. Another admin changes your role and limits.</small></td></tr>';
            return '<tr data-u="' + u.id + '"><td>' + esc(u.name) + '<br><small>' + esc(u.email) + ' · ' + esc(String(u.role).replace('_', ' ')) + (u.status !== 'active' ? ' · ' + esc(u.status) : '') + '</small></td>'
              + '<td><select class="fg-in" data-k="sub_role">' + opts.replace('value="' + (u.sub_role || '') + '"', 'value="' + (u.sub_role || '') + '" selected') + '</select></td>'
              + '<td><select class="fg-in" data-k="bookings_scope"><option value="all"' + (u.bookings_scope === 'all' ? ' selected' : '') + '>All bookings</option><option value="own"' + (u.bookings_scope === 'own' ? ' selected' : '') + '>Own bookings</option></select></td>'
              + '<td class="fg-num"><input class="fg-in" data-k="daily_booking_limit" type="number" min="0" step="1000" placeholder="No limit" value="' + esc(u.daily_booking_limit || '') + '" style="width:120px"></td>'
              + '<td class="fg-num">' + money(u.booked_today) + '</td><td><button type="button" class="fg-btn sec" data-save="' + u.id + '">Save</button></td></tr>';
          }).join('') + '</tbody></table></div>';
        [].forEach.call(body.querySelectorAll('button[data-save]'), function (b) {
          b.onclick = function () {
            var row = b.closest('tr'), v = function (k) { return row.querySelector('[data-k="' + k + '"]').value; };
            var lim = v('daily_booking_limit');
            api().put('/partner-staff/' + b.getAttribute('data-save'), { sub_role: v('sub_role') || null, bookings_scope: v('bookings_scope'), daily_booking_limit: lim === '' ? null : Number(lim) })
              .then(function () { msgBox(m, 'Saved.', true); load(); }).catch(function (e) { msgBox(m, errText(e)); });
          };
        });
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    if (!staff) load();
  }

  /* ---------------- Margin by traveller type, above Margin rules (gaps-4) ---------------- */
  function markupTypes(root) {
    api().get('/markup-rules', { params: { per_page: 100 } }).then(function (r) {
      var rows = (r.data.data || []).filter(function (x) { return x.rule_type === 'flat_per_pax'; });
      if (!rows.length) { root.innerHTML = ''; return; }
      root.innerHTML = '<div class="fg" style="max-width:none"><details class="fg-card"><summary style="font-weight:700;cursor:pointer">Per-traveller margin by traveller type (' + rows.length + ' rule' + (rows.length === 1 ? '' : 's') + ')</summary>'
        + '<p class="fg-lead" style="margin-top:8px">A per-traveller rule charges its amount for each adult. Set a different amount for a child or an infant, or leave it blank to charge the same. Search results show the adult price; the booking adds up each traveller.</p><div id="fg-m"></div>'
        + '<table><thead><tr><th>Rule</th><th class="fg-num">Adult (₹)</th><th class="fg-num">Child (₹)</th><th class="fg-num">Infant (₹)</th><th></th></tr></thead><tbody>'
        + rows.map(function (x) {
          var c = x.config || {};
          return '<tr><td>' + esc(x.name || ('Rule ' + x.id)) + '<br><small>' + esc(x.module) + ' · ' + esc(x.applies_to_role) + '</small></td><td class="fg-num">' + esc(c.amount || '') + '</td>'
            + '<td class="fg-num"><input class="fg-in" data-c="' + x.id + '" type="number" min="0" step="1" placeholder="Same" value="' + esc(c.child_amount != null ? c.child_amount : '') + '" style="width:100px"></td>'
            + '<td class="fg-num"><input class="fg-in" data-i="' + x.id + '" type="number" min="0" step="1" placeholder="Same" value="' + esc(c.infant_amount != null ? c.infant_amount : '') + '" style="width:100px"></td>'
            + '<td><button type="button" class="fg-btn sec" data-s="' + x.id + '">Save</button></td></tr>';
        }).join('') + '</tbody></table></details></div>';
      var m = root.querySelector('#fg-m');
      [].forEach.call(root.querySelectorAll('button[data-s]'), function (b) {
        b.onclick = function () {
          var id = b.getAttribute('data-s'), c = root.querySelector('[data-c="' + id + '"]').value, i = root.querySelector('[data-i="' + id + '"]').value;
          api().put('/markup-rules/' + id + '/traveller-types', { child_amount: c === '' ? null : Number(c), infant_amount: i === '' ? null : Number(i) })
            .then(function () { msgBox(m, 'Saved.', true); }).catch(function (e) { msgBox(m, errText(e)); });
        };
      });
    }).catch(function () { root.innerHTML = ''; });
  }

  /* ---------------- Staff mailbox (Dec 31 2026) ----------------
     Own webmail only. Mail HTML is shown in a sandboxed frame with no scripts, and
     outside pictures stay blocked until "Show pictures" is pressed. */
  var MB_CSS = '.mb{display:grid;grid-template-columns:190px 340px 1fr;gap:10px;min-height:520px}.mb>div{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:auto;max-height:75vh}'
    + '.mb-f button{display:block;width:100%;text-align:left;border:0;background:none;padding:8px 12px;cursor:pointer;border-radius:8px}.mb-f button.on{background:#f1f5f9;font-weight:700}'
    + '.mb-l .it{padding:9px 12px;border-bottom:1px solid #f1f5f9;cursor:pointer}.mb-l .it.on{background:#eff6ff}.mb-l .it.unread b{font-weight:800}.mb-l .it small{color:#64748b;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
    + '.mb-r{padding:14px}.mb-r iframe{width:100%;min-height:420px;border:0}.mb-back{display:none}'
    + '@media(max-width:900px){.mb{grid-template-columns:1fr}.mb.read .mb-f,.mb.read .mb-l,.mb:not(.read) .mb-r{display:none}.mb-back{display:inline-block}}';
  function fmtWhen(iso) { if (!iso) return ''; var d = new Date(iso), n = new Date(); return d.toDateString() === n.toDateString() ? d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }) : d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }); }
  function nameOf(addr) { var m = String(addr || '').match(/^\s*"?([^"<]+?)"?\s*</); return m ? m[1] : String(addr || ''); }
  function emailOf(addr) { var m = String(addr || '').match(/<([^>]+)>/); return m ? m[1] : String(addr || '').trim(); }

  function mailbox(root) {
    if (!document.getElementById('mb-css')) { var st = document.createElement('style'); st.id = 'mb-css'; st.textContent = MB_CSS; document.head.appendChild(st); }
    root.innerHTML = '<div class="fg" style="max-width:none"><div class="fg-row" style="justify-content:space-between"><div><h1>Mailbox</h1><p class="fg-lead" id="mb-who">Your own webmail, only in your login.</p></div>'
      + '<div class="fg-row"><button type="button" class="fg-btn" id="mb-new">Write</button><button type="button" class="fg-btn sec" id="mb-set">Mailbox settings</button></div></div><div id="fg-m"></div><div id="mb-body"><p>Loading…</p></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#mb-body'), state = { folder: 'INBOX', page: 1, search: '', folders: [], uid: null, msg: null };
    root.querySelector('#mb-set').onclick = function () { settingsView(); };
    root.querySelector('#mb-new').onclick = function () { compose({}); };

    api().get('/mailbox/settings').then(function (r) {
      if (!r.data.data) { settingsView(r.data); return; }
      root.querySelector('#mb-who').textContent = r.data.data.email + ' · only you can open this mailbox';
      start();
    }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });

    function start() {
      body.innerHTML = '<div class="mb" id="mb"><div class="mb-f" id="mb-f"><p style="padding:10px">Loading…</p></div><div class="mb-l"><div style="padding:8px"><input class="fg-in" id="mb-s" placeholder="Search this folder" style="width:100%"></div><div id="mb-l"></div></div><div class="mb-r" id="mb-r"><p style="color:#64748b">Pick an email to read it.</p></div></div>';
      var t; root.querySelector('#mb-s').oninput = function () { clearTimeout(t); var v = this.value; t = setTimeout(function () { state.search = v; state.page = 1; list(); }, 400); };
      api().get('/mailbox/folders').then(function (r) {
        state.folders = r.data.data;
        var f = root.querySelector('#mb-f');
        f.innerHTML = state.folders.map(function (x) { return '<button type="button" data-f="' + esc(x.name) + '">' + esc(x.role === 'inbox' ? 'Inbox' : x.label.replace(/^INBOX[.\/]/, '')) + '</button>'; }).join('');
        [].forEach.call(f.querySelectorAll('button'), function (b) { b.onclick = function () { state.folder = b.getAttribute('data-f'); state.page = 1; list(); }; });
        list();
      }).catch(function (e) { msgBox(m, errText(e)); });
    }
    function folderRole(name) { var f = state.folders.filter(function (x) { return x.name === name; })[0]; return f && f.role; }
    function list() {
      [].forEach.call(root.querySelectorAll('#mb-f button'), function (b) { b.classList.toggle('on', b.getAttribute('data-f') === state.folder); });
      var l = root.querySelector('#mb-l'); l.innerHTML = '<p style="padding:10px">Loading…</p>';
      api().get('/mailbox/messages', { params: { folder: state.folder, page: state.page, search: state.search || undefined } }).then(function (r) {
        var sent = folderRole(state.folder) === 'sent' || folderRole(state.folder) === 'drafts', meta = r.data.meta;
        l.innerHTML = (r.data.data.length ? r.data.data.map(function (x) {
          return '<div class="it' + (x.seen ? '' : ' unread') + (state.uid === x.uid ? ' on' : '') + '" data-u="' + x.uid + '"><div class="fg-row" style="justify-content:space-between;flex-wrap:nowrap"><b style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(nameOf(sent ? x.to : x.from)) + '</b><small style="display:inline;flex:none">' + (x.flagged ? '★ ' : '') + (x.has_attachments ? '📎 ' : '') + esc(fmtWhen(x.date)) + '</small></div><small>' + esc(x.subject) + '</small></div>';
        }).join('') : '<p style="padding:10px;color:#64748b">No emails here.</p>')
          + (meta.last_page > 1 ? '<div class="fg-row" style="padding:8px;justify-content:space-between"><button type="button" class="fg-btn sec" id="mb-prev"' + (meta.page <= 1 ? ' disabled' : '') + '>Newer</button><small>' + meta.page + ' of ' + meta.last_page + '</small><button type="button" class="fg-btn sec" id="mb-next"' + (meta.page >= meta.last_page ? ' disabled' : '') + '>Older</button></div>' : '');
        [].forEach.call(l.querySelectorAll('.it'), function (it) { it.onclick = function () { open(Number(it.getAttribute('data-u'))); it.classList.remove('unread'); }; });
        var pv = l.querySelector('#mb-prev'), nx = l.querySelector('#mb-next');
        if (pv) pv.onclick = function () { state.page--; list(); };
        if (nx) nx.onclick = function () { state.page++; list(); };
      }).catch(function (e) { l.innerHTML = ''; msgBox(m, errText(e)); });
    }
    function frame(html, pictures) {
      var csp = "default-src 'none'; style-src 'unsafe-inline'; img-src data:" + (pictures ? ' https: http:' : '') + '; font-src data:';
      return '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' + csp + '"><base target="_blank"><style>body{font-family:Arial,sans-serif;font-size:14px;color:#0f172a;margin:0;word-wrap:break-word}img{max-width:100%;height:auto}</style></head><body>' + html + '</body></html>';
    }
    function open(uid) {
      state.uid = uid;
      var r = root.querySelector('#mb-r'); r.innerHTML = '<p>Loading…</p>'; root.querySelector('#mb').classList.add('read');
      api().get('/mailbox/messages/' + uid, { params: { folder: state.folder } }).then(function (res) {
        var d = res.data.data; state.msg = d;
        var others = state.folders.filter(function (x) { return x.name !== state.folder; });
        r.innerHTML = '<button type="button" class="fg-btn sec mb-back" id="mb-back">Back</button>'
          + '<h2 style="font-size:17px;margin:6px 0">' + esc(d.subject) + '</h2><div style="font-size:13px;color:#334155"><b>' + esc(d.from || '') + '</b><br>To: ' + esc(d.to || '') + (d.cc ? '<br>Cc: ' + esc(d.cc) : '') + '<br><small>' + (d.date ? new Date(d.date).toLocaleString('en-IN') : '') + '</small></div>'
          + '<div class="fg-row" style="margin:10px 0"><button type="button" class="fg-btn" id="mb-rep">Reply</button><button type="button" class="fg-btn sec" id="mb-all">Reply all</button><button type="button" class="fg-btn sec" id="mb-fwd">Forward</button>'
          + '<button type="button" class="fg-btn sec" id="mb-unr">Mark unread</button><button type="button" class="fg-btn sec" id="mb-del">Delete</button>'
          + (others.length ? '<select class="fg-in" id="mb-mv"><option value="">Move to…</option>' + others.map(function (x) { return '<option value="' + esc(x.name) + '">' + esc(x.label.replace(/^INBOX[.\/]/, '')) + '</option>'; }).join('') + '</select>' : '') + '</div>'
          + (d.attachments.length ? '<div class="fg-row" style="margin:0 0 10px">' + d.attachments.map(function (a) { return '<button type="button" class="fg-btn sec" data-a="' + a.index + '" data-n="' + esc(a.filename) + '">📎 ' + esc(a.filename) + ' <small>(' + Math.max(1, Math.round(a.size / 1024)) + ' KB)</small></button>'; }).join('') + '</div>' : '')
          + (d.html ? '<div class="fg-row" style="margin:0 0 6px"><small style="color:#64748b">Pictures from the internet are hidden.</small><button type="button" class="fg-btn sec" id="mb-pics" style="padding:4px 10px">Show pictures</button></div><iframe sandbox="allow-popups allow-popups-to-escape-sandbox" title="Email" id="mb-if"></iframe>'
            : '<pre style="white-space:pre-wrap;font-family:inherit">' + esc(d.text || '') + '</pre>');
        var ifr = r.querySelector('#mb-if');
        if (ifr) { ifr.srcdoc = frame(d.html, false); r.querySelector('#mb-pics').onclick = function () { ifr.srcdoc = frame(d.html, true); this.parentNode.style.display = 'none'; }; }
        r.querySelector('#mb-back').onclick = function () { root.querySelector('#mb').classList.remove('read'); };
        r.querySelector('#mb-rep').onclick = function () { compose(replyOf(d, false)); };
        r.querySelector('#mb-all').onclick = function () { compose(replyOf(d, true)); };
        r.querySelector('#mb-fwd').onclick = function () { compose({ subject: /^fwd?:/i.test(d.subject) ? d.subject : 'Fwd: ' + d.subject, quoted: '---------- Forwarded message ----------\nFrom: ' + (d.from || '') + '\nDate: ' + (d.date ? new Date(d.date).toLocaleString('en-IN') : '') + '\nSubject: ' + d.subject + '\nTo: ' + (d.to || '') + '\n\n' + (d.text || '') }); };
        r.querySelector('#mb-unr').onclick = function () { api().post('/mailbox/messages/' + uid + '/flags', { folder: state.folder, seen: false }).then(function () { msgBox(m, 'Marked unread.', true); list(); }); };
        r.querySelector('#mb-del').onclick = function () { api().delete('/mailbox/messages/' + uid, { params: { folder: state.folder } }).then(function (x) { msgBox(m, x.data.message, true); r.innerHTML = ''; state.uid = null; root.querySelector('#mb').classList.remove('read'); list(); }).catch(function (e) { msgBox(m, errText(e)); }); };
        var mv = r.querySelector('#mb-mv');
        if (mv) mv.onchange = function () { if (!mv.value) return; api().post('/mailbox/messages/' + uid + '/move', { folder: state.folder, to: mv.value }).then(function () { msgBox(m, 'Moved.', true); r.innerHTML = ''; root.querySelector('#mb').classList.remove('read'); list(); }).catch(function (e) { msgBox(m, errText(e)); }); };
        [].forEach.call(r.querySelectorAll('button[data-a]'), function (b) {
          b.onclick = function () {
            api().get('/mailbox/messages/' + uid + '/attachments/' + b.getAttribute('data-a'), { params: { folder: state.folder }, responseType: 'blob' }).then(function (x) {
              var url = URL.createObjectURL(x.data), a = document.createElement('a'); a.href = url; a.download = b.getAttribute('data-n'); document.body.appendChild(a); a.click(); a.remove(); setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
            }).catch(function (e) { msgBox(m, errText(e)); });
          };
        });
      }).catch(function (e) { r.innerHTML = ''; msgBox(m, errText(e)); });
    }
    function replyOf(d, all) {
      var me = (root.querySelector('#mb-who').textContent.split(' ')[0] || '').toLowerCase();
      var to = d.reply_to || d.from || '', cc = '';
      if (all) cc = [d.to, d.cc].filter(Boolean).join(', ').split(/,(?=(?:[^"]*"[^"]*")*[^"]*$)/).map(function (x) { return x.trim(); }).filter(function (x) { return x && emailOf(x).toLowerCase() !== me && emailOf(x).toLowerCase() !== emailOf(to).toLowerCase(); }).join(', ');
      return { to: to, cc: cc, subject: /^re:/i.test(d.subject) ? d.subject : 'Re: ' + d.subject, in_reply_to: d.message_id, references: d.references, reply_to_uid: d.uid, reply_to_folder: state.folder,
        quoted: 'On ' + (d.date ? new Date(d.date).toLocaleString('en-IN') : '') + ', ' + (d.from || '') + ' wrote:\n' + String(d.text || '').split('\n').map(function (x) { return '> ' + x; }).join('\n') };
    }
    function compose(p) {
      var r = root.querySelector('#mb-r') || body; if (root.querySelector('#mb')) root.querySelector('#mb').classList.add('read');
      r.innerHTML = '<button type="button" class="fg-btn sec mb-back" id="mb-back2">Back</button><h2 style="font-size:17px;margin:6px 0">' + (p.in_reply_to ? 'Reply' : 'New email') + '</h2>'
        + '<div style="display:grid;gap:8px"><label>To<input class="fg-in" id="c-to" value="' + esc(p.to || '') + '" placeholder="name@example.com, another@example.com"></label><label>Cc<input class="fg-in" id="c-cc" value="' + esc(p.cc || '') + '"></label><label>Bcc<input class="fg-in" id="c-bcc"></label>'
        + '<label>Subject<input class="fg-in" id="c-sub" value="' + esc(p.subject || '') + '" maxlength="250"></label><label>Message<textarea class="fg-in" id="c-body" rows="10"></textarea></label>'
        + (p.quoted ? '<details><summary style="cursor:pointer;font-size:12px">Earlier message (sent with yours)</summary><pre style="white-space:pre-wrap;font-size:12px;color:#475569">' + esc(p.quoted) + '</pre></details>' : '')
        + '<label>Attachments (up to 10 files, 20 MB)<input class="fg-in" id="c-files" type="file" multiple></label><div class="fg-row"><button type="button" class="fg-btn" id="c-send">Send</button><button type="button" class="fg-btn sec" id="c-cancel">Cancel</button></div></div>';
      var back = function () { if (root.querySelector('#mb')) { root.querySelector('#mb').classList.remove('read'); r.innerHTML = '<p style="color:#64748b">Pick an email to read it.</p>'; } else start(); };
      r.querySelector('#mb-back2').onclick = back; r.querySelector('#c-cancel').onclick = back;
      r.querySelector('#c-send').onclick = function () {
        var btn = this, fd = new FormData();
        fd.append('to', r.querySelector('#c-to').value); fd.append('cc', r.querySelector('#c-cc').value); fd.append('bcc', r.querySelector('#c-bcc').value);
        fd.append('subject', r.querySelector('#c-sub').value); fd.append('body', r.querySelector('#c-body').value);
        ['quoted', 'in_reply_to', 'references', 'reply_to_uid', 'reply_to_folder'].forEach(function (k) { if (p[k]) fd.append(k, p[k]); });
        [].forEach.call(r.querySelector('#c-files').files, function (f) { fd.append('files[]', f); });
        btn.disabled = true; btn.textContent = 'Sending…';
        api().post('/mailbox/send', fd).then(function () { msgBox(m, 'Sent.', true); back(); if (root.querySelector('#mb')) list(); })
          .catch(function (e) { btn.disabled = false; btn.textContent = 'Send'; msgBox(m, errText(e)); });
      };
    }
    function settingsView(pre) {
      var load = pre ? Promise.resolve({ data: pre }) : api().get('/mailbox/settings');
      load.then(function (r) {
        var d = r.data.data || {}, meta = r.data.meta || {}, def = meta.defaults || {};
        var f = function (k, label, type, ph) { return '<label>' + label + '<input class="fg-in" id="s-' + k + '" type="' + (type || 'text') + '" value="' + esc(d[k] != null ? d[k] : '') + '" placeholder="' + esc(ph || def[k] || '') + '"' + (type === 'password' ? ' autocomplete="new-password"' : '') + '></label>'; };
        var enc = function (k) { var v = d[k] || def[k] || 'ssl'; return '<label>' + (k === 'imap_encryption' ? 'Incoming security' : 'Outgoing security') + '<select class="fg-in" id="s-' + k + '"><option value="ssl"' + (v === 'ssl' ? ' selected' : '') + '>SSL/TLS</option><option value="tls"' + (v === 'tls' ? ' selected' : '') + '>STARTTLS</option></select></label>'; };
        body.innerHTML = '<div class="fg-card"><h3 style="margin:0 0 6px">Your mailbox</h3><p class="fg-lead">Enter your webmail address and password. We check them with the mail server before saving, store the password encrypted, and never show it again. Only you can open this mailbox.</p>'
          + '<div class="fg-grid">' + f('email', 'Email address', 'email', 'you@yourcompany.com') + '<label>Password<input class="fg-in" id="s-password" type="password" autocomplete="new-password" placeholder="' + (d.password_set ? 'Saved. Type only to change it' : '') + '"></label>' + f('display_name', 'Name on your emails') + '</div>'
          + '<details style="margin:10px 0"><summary style="cursor:pointer;font-weight:600">Mail server (only if different from the company settings)</summary><div class="fg-grid" style="margin-top:8px">' + f('username', 'Login name (usually the email address)')
          + f('imap_host', 'Incoming server (IMAP)') + f('imap_port', 'Incoming port', 'number') + enc('imap_encryption') + f('smtp_host', 'Outgoing server (SMTP)') + f('smtp_port', 'Outgoing port', 'number') + enc('smtp_encryption') + '</div></details>'
          + '<label>Signature<textarea class="fg-in" id="s-signature" rows="3">' + esc(d.signature || '') + '</textarea></label>'
          + (d.last_error ? '<div class="fg-msg fg-bad" style="margin-top:8px">Last problem: ' + esc(d.last_error) + '</div>' : '')
          + '<div class="fg-row" style="margin-top:10px"><button type="button" class="fg-btn" id="s-save">Check and save</button>' + (d.email ? '<button type="button" class="fg-btn sec" id="s-open">Open mailbox</button><button type="button" class="fg-btn sec" id="s-del">Remove from my login</button>' : '') + '</div></div>'
          + (meta.is_super_admin ? '<div class="fg-card" id="s-company"></div>' : '') + (meta.can_manage_others ? '<div class="fg-card" id="s-others"></div>' : '');
        var val = function (k) { var el = body.querySelector('#s-' + k); return el ? el.value.trim() : ''; };
        body.querySelector('#s-save').onclick = function () {
          var b = this, payload = {};
          ['email', 'password', 'display_name', 'username', 'imap_host', 'smtp_host', 'imap_encryption', 'smtp_encryption', 'signature'].forEach(function (k) { if (val(k) !== '' || k === 'signature') payload[k] = val(k) || null; });
          ['imap_port', 'smtp_port'].forEach(function (k) { if (val(k)) payload[k] = Number(val(k)); });
          b.disabled = true; b.textContent = 'Checking…';
          api().put('/mailbox/settings', payload).then(function (x) { msgBox(m, x.data.message, true); root.querySelector('#mb-who').textContent = x.data.data.email + ' · only you can open this mailbox'; start(); })
            .catch(function (e) { b.disabled = false; b.textContent = 'Check and save'; msgBox(m, errText(e)); });
        };
        var o = body.querySelector('#s-open'); if (o) o.onclick = start;
        var del = body.querySelector('#s-del'); if (del) del.onclick = function () { api().delete('/mailbox/settings').then(function (x) { msgBox(m, x.data.message, true); settingsView(); }); };
        if (meta.is_super_admin) companyServer(body.querySelector('#s-company'));
        if (meta.can_manage_others) others(body.querySelector('#s-others'));
      }).catch(function (e) { msgBox(m, errText(e)); });
    }
    function companyServer(el) {
      api().get('/mailbox/defaults').then(function (r) {
        var d = r.data.data;
        el.innerHTML = '<h3 style="margin:0 0 6px">Company mail server</h3><p class="fg-lead">Staff then type only their email address and password. List servers under "Only these servers" to stop mailboxes using any other.</p><div class="fg-grid">'
          + '<label>Incoming server (IMAP)<input class="fg-in" id="d-imap_host" value="' + esc(d.imap_host || '') + '" placeholder="mail.yourdomain.com"></label><label>Incoming port<input class="fg-in" id="d-imap_port" type="number" value="' + esc(d.imap_port) + '"></label>'
          + '<label>Outgoing server (SMTP)<input class="fg-in" id="d-smtp_host" value="' + esc(d.smtp_host || '') + '" placeholder="mail.yourdomain.com"></label><label>Outgoing port<input class="fg-in" id="d-smtp_port" type="number" value="' + esc(d.smtp_port) + '"></label>'
          + '<label>Only these servers (comma separated)<input class="fg-in" id="d-allowed" value="' + esc((d.allowed_hosts || []).join(', ')) + '"></label><label>Mailbox for staff<select class="fg-in" id="d-enabled"><option value="1"' + (d.enabled ? ' selected' : '') + '>On</option><option value="0"' + (!d.enabled ? ' selected' : '') + '>Off</option></select></label></div>'
          + '<button type="button" class="fg-btn sec" id="d-save" style="margin-top:10px">Save company server</button>';
        el.querySelector('#d-save').onclick = function () {
          var g = function (k) { return el.querySelector('#d-' + k).value.trim(); };
          api().put('/mailbox/defaults', { imap_host: g('imap_host'), imap_port: Number(g('imap_port')), smtp_host: g('smtp_host'), smtp_port: Number(g('smtp_port')), enabled: g('enabled') === '1',
            allowed_hosts: g('allowed').split(',').map(function (x) { return x.trim(); }).filter(Boolean) }).then(function () { msgBox(m, 'Company mail server saved.', true); }).catch(function (e) { msgBox(m, errText(e)); });
        };
      }).catch(function () { el.remove(); });
    }
    function others(el) {
      api().get('/mailbox/accounts').then(function (r) {
        el.innerHTML = '<h3 style="margin:0 0 6px">Set up a mailbox for a login</h3><p class="fg-lead">You can connect a login to its webmail. You cannot read its mail or see the password afterwards.</p><div class="fg-scroll"><table><thead><tr><th>Login</th><th>Mailbox</th><th>Webmail address</th><th>Password</th><th></th></tr></thead><tbody>'
          + r.data.data.filter(function (u) { return u.id !== user().id; }).map(function (u) {
            return '<tr data-u="' + u.id + '"><td>' + esc(u.name) + '<br><small>' + esc(u.login_email) + '</small></td><td>' + (u.mailbox ? esc(u.mailbox.email) + (u.mailbox.last_error ? '<br><small style="color:#be123c">' + esc(u.mailbox.last_error) + '</small>' : '') : '<small>Not set up</small>') + '</td>'
              + '<td><input class="fg-in" data-k="email" type="email" value="' + esc(u.mailbox ? u.mailbox.email : u.login_email) + '"></td><td><input class="fg-in" data-k="password" type="password" autocomplete="new-password" placeholder="' + (u.mailbox ? 'Saved' : '') + '"></td>'
              + '<td style="white-space:nowrap"><button type="button" class="fg-btn sec" data-save="1">Check and save</button>' + (u.mailbox ? ' <button type="button" class="fg-btn sec" data-del="1">Remove</button>' : '') + '</td></tr>';
          }).join('') + '</tbody></table></div>';
        [].forEach.call(el.querySelectorAll('tr[data-u]'), function (tr) {
          var id = tr.getAttribute('data-u');
          tr.querySelector('[data-save]').onclick = function () {
            var pw = tr.querySelector('[data-k="password"]').value, payload = { email: tr.querySelector('[data-k="email"]').value.trim() };
            if (pw) payload.password = pw;
            api().put('/mailbox/accounts/' + id, payload).then(function (x) { msgBox(m, x.data.message, true); others(el); }).catch(function (e) { msgBox(m, errText(e)); });
          };
          var d = tr.querySelector('[data-del]'); if (d) d.onclick = function () { api().delete('/mailbox/accounts/' + id).then(function () { msgBox(m, 'Mailbox removed.', true); others(el); }); };
        });
      }).catch(function () { el.remove(); });
    }
  }

  /* ---------------- gaps-5: My earnings, GST input match, suggested credit limits ---------------- */
  function staffTenantBox(root, onPick) {
    if (!isStaff()) return false;
    var box = document.createElement('div'); box.className = 'fg-card fg-row';
    box.innerHTML = '<label>Partner account ID <input class="fg-in" id="fg-tid" type="number" min="1" style="width:120px"></label><button type="button" class="fg-btn sec" id="fg-tgo">Open</button>';
    root.querySelector('.fg').insertBefore(box, root.querySelector('#fg-m'));
    box.querySelector('#fg-tgo').onclick = function () { onPick(box.querySelector('#fg-tid').value); };
    return true;
  }

  function myEarnings(root) {
    var t = new Date(), from = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0') + '-01', to = t.toISOString().slice(0, 10), tenant = null;
    root.innerHTML = '<div class="fg"><h1>My earnings</h1><p class="fg-lead">What you really made on each booking: your markup to the customer plus the commission we credited after TDS. TDS is shown so you can claim it back in your income tax return.</p><div id="fg-m"></div>'
      + '<div class="fg-card fg-row"><label>From<input class="fg-in" id="fg-f" type="date" value="' + from + '"></label><label>To<input class="fg-in" id="fg-t" type="date" value="' + to + '"></label><button type="button" class="fg-btn sec" id="fg-go">Show</button><button type="button" class="fg-btn sec" id="fg-csv">Download CSV</button></div><div id="fg-body"></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), q = function (s) { return root.querySelector(s); };
    var params = function () { return { from: q('#fg-f').value, to: q('#fg-t').value, tenant_id: tenant || undefined }; };
    var staff = staffTenantBox(root, function (id) { tenant = id; load(); });
    q('#fg-go').onclick = load;
    q('#fg-csv').onclick = function () { download('/my-earnings', Object.assign({ format: 'csv' }, params()), 'earnings.csv'); };
    function load() {
      body.innerHTML = '<p>Loading…</p>';
      api().get('/my-earnings', { params: params() }).then(function (r) {
        var T = r.data.totals, months = Object.keys(r.data.by_month || {});
        body.innerHTML = '<div class="fg-kpi"><div><span>Net earning</span><b>' + money(T.net_earning) + '</b></div><div><span>Your markup</span><b>' + money(T.markup) + '</b></div><div><span>Commission after TDS</span><b>' + money(T.commission_net) + '</b></div>'
          + '<div><span>TDS to claim in your tax return</span><b>' + money(T.tds) + '</b></div>' + (r.data.gst_claim_on ? '<div><span>GST you can claim on commission</span><b>' + money(T.gst_on_commission) + '</b></div>' : '')
          + '<div><span>Customers paid</span><b>' + money(T.customer_paid) + '</b></div><div><span>Margin</span><b>' + (T.margin_percent == null ? '-' : T.margin_percent + '%') + '</b></div><div><span>Bookings</span><b>' + T.bookings + '</b></div></div>'
          + (months.length > 1 ? '<div class="fg-card"><b>By month</b><table><tbody>' + months.map(function (k) { return '<tr><td>' + esc(k) + '</td><td class="fg-num">' + money(r.data.by_month[k]) + '</td></tr>'; }).join('') + '</tbody></table></div>' : '')
          + '<div class="fg-card fg-scroll"><table><thead><tr><th>Booking</th><th>Date</th><th>Service</th><th class="fg-num">Customer paid</th><th class="fg-num">Your cost</th><th class="fg-num">Markup</th><th class="fg-num">Commission</th><th class="fg-num">TDS</th><th class="fg-num">Net</th><th class="fg-num">Margin</th></tr></thead><tbody>'
          + (r.data.data.length ? r.data.data.map(function (b) {
            return '<tr><td>' + esc(b.booking) + (b.status === 'cancelled' || b.status === 'refunded' ? ' <span class="fg-tag fg-bad">' + esc(b.status) + '</span>' : '') + '</td><td>' + day(b.date) + '</td><td>' + esc(b.module) + '</td><td class="fg-num">' + money(b.customer_paid) + '</td><td class="fg-num">' + money(b.your_cost) + '</td><td class="fg-num">' + money(b.markup) + '</td><td class="fg-num">' + money(b.commission_net) + '</td><td class="fg-num">' + money(b.tds) + '</td><td class="fg-num"><b>' + money(b.net_earning) + '</b></td><td class="fg-num">' + (b.margin_percent == null ? '' : b.margin_percent + '%') + '</td></tr>';
          }).join('') : '<tr><td colspan="10">No bookings in this period.</td></tr>') + '</tbody></table></div>';
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    if (!staff) load(); else body.innerHTML = '<p>Enter the partner account ID to see its earnings.</p>';
  }

  function gstMatch(root) {
    var tenant = null;
    root.innerHTML = '<div class="fg"><h1>GST input credit match</h1><p class="fg-lead">Our GST invoices and credit notes to you for a month, with the tax split. Upload your GSTR-2B (JSON from the GST portal, or the Excel saved as CSV) to see which input credit you can take now and which is still missing.</p><div id="fg-m"></div>'
      + '<div class="fg-card fg-row"><label>Month<input class="fg-in" id="fg-mo" type="month" value="' + lastMonth() + '"></label><button type="button" class="fg-btn sec" id="fg-go">Show our invoices</button><label>Your GSTR-2B file<input class="fg-in" id="fg-file" type="file" accept=".json,.csv"></label><button type="button" class="fg-btn" id="fg-up">Match</button></div><div id="fg-body"></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), q = function (s) { return root.querySelector(s); };
    var staff = staffTenantBox(root, function (id) { tenant = id; load(); });
    q('#fg-go').onclick = function () { load(); };
    q('#fg-up').onclick = function () {
      var f = q('#fg-file').files[0]; if (!f) { msgBox(m, 'Pick your GSTR-2B file first.'); return; }
      var fd = new FormData(); fd.append('month', q('#fg-mo').value); fd.append('file', f); if (tenant) fd.append('tenant_id', tenant);
      api().post('/gst-match', fd).then(function (r) { show(r.data); }).catch(function (e) { msgBox(m, errText(e)); });
    };
    function load() { api().get('/gst-match', { params: { month: q('#fg-mo').value, tenant_id: tenant || undefined } }).then(function (r) { show(r.data); }).catch(function (e) { msgBox(m, errText(e)); }); }
    var LABEL = { matched: ['In your 2B', 'fg-ok'], amount_differs: ['Tax differs', 'fg-wait'], missing_in_2b: ['Not in your 2B yet', 'fg-bad'] };
    function show(d) {
      msgBox(m, d.meta.note || '');
      var S = d.summary;
      body.innerHTML = '<div class="fg-card"><small>Our GSTIN ' + esc(d.meta.our_gstin || 'not set') + ' · your GSTIN ' + esc(d.meta.your_gstin || 'not set') + ' · ' + (d.meta.inter_state ? 'IGST' : 'CGST + SGST') + '</small></div>'
        + (S ? '<div class="fg-kpi"><div><span>Matched</span><b>' + S.matched + '</b></div><div><span>Tax you can claim now</span><b>' + money(S.tax_matched) + '</b></div><div><span>Tax differs</span><b>' + S.amount_differs + '</b></div><div><span>Not in your 2B yet</span><b>' + S.missing_in_2b + ' (' + money(S.tax_missing) + ')</b></div></div>' : '')
        + '<div class="fg-card fg-scroll"><table><thead><tr><th>Invoice</th><th>Date</th><th>Booking</th><th class="fg-num">Taxable</th><th class="fg-num">IGST</th><th class="fg-num">CGST</th><th class="fg-num">SGST</th>' + (S ? '<th>In GSTR-2B</th>' : '') + '</tr></thead><tbody>'
        + (d.data.length ? d.data.map(function (x) {
          var st = x.match ? LABEL[x.match] : null;
          return '<tr><td>' + esc(x.number) + (x.type === 'credit_note' ? ' <small>(credit note)</small>' : '') + '</td><td>' + day(x.date) + '</td><td>' + esc(x.booking || '') + '</td><td class="fg-num">' + money(x.taxable_value) + '</td><td class="fg-num">' + money(x.igst) + '</td><td class="fg-num">' + money(x.cgst) + '</td><td class="fg-num">' + money(x.sgst) + '</td>'
            + (S ? '<td><span class="fg-tag ' + st[1] + '">' + st[0] + '</span>' + (x.in_2b && x.match === 'amount_differs' ? '<br><small>2B shows ' + money(x.in_2b.total_tax) + '</small>' : '') + '</td>' : '') + '</tr>';
        }).join('') : '<tr><td colspan="8">No invoices from us in this month.</td></tr>') + '</tbody></table></div>'
        + (d.extra_in_2b && d.extra_in_2b.length ? '<div class="fg-card"><b>In your 2B under our GSTIN but not in our list for this month</b><ul>' + d.extra_in_2b.map(function (x) { return '<li>' + esc(x.number) + ': ' + money(Number(x.igst) + Number(x.cgst) + Number(x.sgst)) + '</li>'; }).join('') + '</ul><small>Usually an invoice of another month. Raise a support ticket if it is not.</small></div>' : '');
    }
    if (!staff) load(); else body.innerHTML = '<p>Enter the partner account ID.</p>';
  }

  function creditSuggestions(root) {
    root.innerHTML = '<div class="fg"><h1>Suggested credit limits</h1><p class="fg-lead" id="fg-how"></p><div id="fg-m"></div><div class="fg-card fg-row"><input class="fg-in" id="fg-s" placeholder="Search partner name or email" style="width:260px"><button type="button" class="fg-btn sec" id="fg-csv">Download CSV</button><a href="/credit-management">Change a limit on Credit management</a></div><div id="fg-body"><p>Loading…</p></div></div>';
    var m = root.querySelector('#fg-m'), body = root.querySelector('#fg-body'), t;
    root.querySelector('#fg-s').oninput = function () { clearTimeout(t); var v = this.value; t = setTimeout(function () { load(v); }, 400); };
    root.querySelector('#fg-csv').onclick = function () { download('/credit-suggestions', { format: 'csv', search: root.querySelector('#fg-s').value || undefined }, 'credit-suggestions.csv'); };
    function load(search) {
      api().get('/credit-suggestions', { params: { search: search || undefined } }).then(function (r) {
        root.querySelector('#fg-how').textContent = r.data.meta.how;
        body.innerHTML = '<div class="fg-card fg-scroll"><table><thead><tr><th>Partner</th><th class="fg-num">Limit now</th><th class="fg-num">Booked a month</th><th class="fg-num">Paid on time</th><th class="fg-num">Most days late</th><th class="fg-num">Overdue now</th><th class="fg-num">Suggested</th><th>Why</th></tr></thead><tbody>'
          + (r.data.data.length ? r.data.data.map(function (x) {
            var ch = x.change == null ? '' : (x.change > 0 ? ' <span class="fg-tag fg-ok">+' + money(x.change) + '</span>' : (x.change < 0 ? ' <span class="fg-tag fg-wait">' + money(x.change) + '</span>' : ''));
            return '<tr><td>' + esc(x.name) + '<br><small>' + esc(x.account || '') + ' · ' + esc(x.credit_terms || '') + '</small></td><td class="fg-num">' + money(x.current_limit) + '</td><td class="fg-num">' + money(x.average_month) + '</td><td class="fg-num">' + (x.paid_on_time_percent == null ? '-' : x.paid_on_time_percent + '%') + '</td><td class="fg-num">' + x.most_days_late + '</td><td class="fg-num">' + money(x.overdue_now) + '</td><td class="fg-num"><b>' + (x.suggested_limit == null ? '-' : money(x.suggested_limit)) + '</b>' + ch + '</td><td><small>' + esc(x.reason) + '</small></td></tr>';
          }).join('') : '<tr><td colspan="8">No partners with credit or bookings yet.</td></tr>') + '</tbody></table></div>';
      }).catch(function (e) { body.innerHTML = ''; msgBox(m, errText(e)); });
    }
    load();
  }

  /* ---------------- Code to confirm a new login (gaps-4) ----------------
     The server answers 422 {verification_code_required} when a partner admin adds a login;
     ask for the emailed code and send the same request again with it. */
  function codeInterceptor() {
    var a = window.FMTApi;
    if (!a || !a.interceptors || a.__fgCode) { if (!a) setTimeout(codeInterceptor, 200); return; }
    a.__fgCode = true;
    a.interceptors.response.use(null, function (err) {
      var res = err && err.response, cfg = err && err.config;
      if (!res || res.status !== 422 || !res.data || !res.data.verification_code_required || !cfg || (cfg.__fgTries || 0) >= 5) return Promise.reject(err);
      var code = window.prompt((res.data.message || 'Enter the 6-digit code we emailed you.') + '\n\nCode:');
      if (!code) return Promise.reject(err);
      var body = cfg.data;
      try { body = typeof body === 'string' ? JSON.parse(body) : (body || {}); } catch (e) { return Promise.reject(err); }
      if (body instanceof FormData) body.set('verification_code', code.trim()); else body.verification_code = code.trim();
      cfg.data = body; cfg.__fgTries = (cfg.__fgTries || 0) + 1;
      return a.request(cfg);
    });
  }
  codeInterceptor();

  var PAGES = { 'my-earnings': myEarnings, 'gst-match': gstMatch, 'credit-suggestions': creditSuggestions, mailbox: mailbox, 'partner-staff': partnerStaff, 'markup-types': markupTypes, 'booking-finder': bookingFinder, 'download-centre': downloadCentre, 'gst-claims': gstClaims, 'credit-bills': creditBills, 'tds-centre': tdsCentre, 'account-managers': accountManagers, dashboard: dashboard, deposit: deposit };
  window.FMTGaps = {
    mount: function (el, page) {
      if (!el || !PAGES[page]) return;
      style();
      var go = function (n) { if (window.FMTApi) PAGES[page](el); else if (n < 50) setTimeout(function () { go(n + 1); }, 100); };
      go(0);
    },
  };
})();
