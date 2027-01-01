/*
 * FyndMyTrip portal: Booking activity and Booking accounts (Dec 26).
 * Built into frontend/fmt-booking-accounts.js by tools/booking-accounts/patch_booking_accounts.py.
 *
 *   /booking-activity?id=123  (or /booking-activity/123)
 *     One booking from start to finish: milestones (started, supplier and its
 *     response time, held, payment gateway and status, ticket / PNR, cancelled,
 *     refund), the full timeline (who did what, when), the money statement
 *     (customer side, supplier side, gateway charges, commission, margin,
 *     checks), refunds (to the wallet, back to the card / UPI, or to a bank
 *     account; staff refunds go through Money approvals when that is on) and
 *     the supplier lines (record a supplier refund received, a payment made).
 *     Partners and agents see the history without supplier money or margin.
 *
 *   /booking-accounts  (FyndMyTrip team)
 *     Every booking's money with filters, totals and a CSV download; supplier
 *     refunds due and late, per supplier; settings (supplier refunds emails,
 *     gateway charges, days until a supplier refund is late).
 *
 * All rules live in the API (BookingAccountsController, RefundService,
 * MoneyApprovalService); this file only shows what the API returns.
 *
 *   FMTBookingAccounts.mountActivity(el)   FMTBookingAccounts.mountAccounts(el)
 */
(function () {
  'use strict';
  if (window.FMTBookingAccounts) return;

  /* ---------------------------------------------------------------- helpers */
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function when(iso) { return iso ? new Date(iso).toLocaleString('en-IN', { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : ''; }
  function day(iso) { return iso ? new Date(iso).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : ''; }
  function money(v, cur) {
    if (v === null || v === undefined || v === '') return '<span class="ba-muted">Not set</span>';
    var n = Number(v);
    var s = n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return esc(((cur || 'INR') === 'INR' ? '₹' : (cur + ' ')) + s);
  }
  function label(code) { code = String(code || '').replace(/_/g, ' '); return code.charAt(0).toUpperCase() + code.slice(1); }
  function api() { return window.FMTApi; }
  function errText(e) {
    var d = e && e.response && e.response.data;
    return (d && (d.message || (d.errors && Object.values(d.errors)[0]))) || 'Something went wrong. Try again.';
  }
  function me() {
    try { var s = window.FMTStore && window.FMTStore.getState && window.FMTStore.getState(); return (s && (s.user || (s.auth && s.auth.user))) || null; } catch (e) { return null; }
  }
  var STATUS_TONE = { ticketed: 'good', confirmed: 'good', refunded: 'good', failed: 'bad', cancelled: 'warn', refund_processing: 'warn', held: 'info' };
  function pill(text, tone) { return '<span class="ba-pill ba-' + (tone || 'info') + '">' + esc(text) + '</span>'; }

  var CSS = '' +
    '.ba{font-size:14px;color:#0f172a}.ba *{box-sizing:border-box}' +
    '.ba h1{font-size:20px;font-weight:700;margin:0}.ba h2{font-size:15px;font-weight:700;margin:0 0 10px}' +
    '.ba-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px;margin-bottom:14px}' +
    '.ba-muted{color:#64748b}.ba-small{font-size:12px}' +
    '.ba-pill{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap}' +
    '.ba-good{background:#ecfdf5;color:#047857}.ba-bad{background:#fff1f2;color:#be123c}.ba-warn{background:#fffbeb;color:#92400e}.ba-info{background:#eff6ff;color:#1d4ed8}' +
    '.ba-row{display:flex;gap:12px;flex-wrap:wrap;align-items:center}.ba-grow{flex:1 1 auto}' +
    '.ba-grid{display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:14px}@media(max-width:900px){.ba-grid{grid-template-columns:1fr}}' +
    // Wide screens: both columns end where the screen ends and scroll on their own (see fitColumns).
    '.ba-grid.ba-fit>div{overflow-y:auto;overscroll-behavior:contain;padding-right:4px;scrollbar-width:thin}.ba-grid.ba-fit>div>.ba-card:last-child{margin-bottom:0}' +
    '.ba-steps{display:flex;gap:8px;flex-wrap:wrap}.ba-step{flex:1 1 130px;border:1px solid #e2e8f0;border-radius:12px;padding:10px;min-width:120px}' +
    '.ba-step b{display:block;font-size:13px}.ba-step.done{border-color:#a7f3d0;background:#f0fdf4}.ba-step.failed{border-color:#fecdd3;background:#fff1f2}.ba-step.active{border-color:#fde68a;background:#fffbeb}' +
    '.ba-tl{list-style:none;margin:0;padding:0}.ba-tl li{position:relative;padding:0 0 14px 22px;border-left:2px solid #e2e8f0;margin-left:6px}' +
    '.ba-tl li:before{content:"";position:absolute;left:-7px;top:3px;width:12px;height:12px;border-radius:50%;background:#94a3b8}' +
    '.ba-tl li.good:before{background:#10b981}.ba-tl li.bad:before{background:#f43f5e}.ba-tl li.warn:before{background:#f59e0b}.ba-tl li.info:before{background:#3b82f6}' +
    '.ba-kv{display:flex;justify-content:space-between;gap:10px;padding:5px 0;border-bottom:1px dashed #f1f5f9}.ba-kv:last-child{border-bottom:0}' +
    '.ba-kv.total{font-weight:700;border-top:1px solid #e2e8f0;border-bottom:0;margin-top:4px;padding-top:8px}' +
    '.ba input,.ba select,.ba textarea{border:1px solid #cbd5e1;border-radius:10px;padding:8px 10px;font-size:14px;background:#fff;min-width:0;max-width:100%}' +
    '.ba button{border-radius:10px;padding:8px 14px;font-size:14px;font-weight:600;border:1px solid #cbd5e1;background:#fff;cursor:pointer}' +
    '.ba button.ba-primary{background:#ff234f;border-color:#ff234f;color:#fff}.ba button:disabled{opacity:.6;cursor:default}' +
    '.ba-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:12px 0}.ba-tabs button.on{background:#0f172a;color:#fff;border-color:#0f172a}' +
    '.ba-stats{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px;margin-bottom:14px}' +
    '.ba-stat{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px}.ba-stat span{display:block;font-size:12px;color:#64748b}.ba-stat b{font-size:17px}' +
    '.ba-table{width:100%;border-collapse:collapse}.ba-table th{text-align:left;font-size:12px;color:#64748b;font-weight:600;padding:8px;border-bottom:1px solid #e2e8f0;white-space:nowrap}' +
    '.ba-table td{padding:8px;border-bottom:1px solid #f1f5f9;vertical-align:top}.ba-scroll{overflow-x:auto}.ba-num{text-align:right;white-space:nowrap}' +
    '.ba-err{background:#fff1f2;color:#be123c;border-radius:10px;padding:10px 12px;margin-bottom:12px}' +
    '.ba-ok{background:#ecfdf5;color:#047857;border-radius:10px;padding:10px 12px;margin-bottom:12px}' +
    '.ba-form{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:8px;margin-top:10px}' +
    '.ba a{color:#1d4ed8}';
  function style() {
    if (document.getElementById('fmt-ba-css')) return;
    var s = document.createElement('style'); s.id = 'fmt-ba-css'; s.textContent = CSS; document.head.appendChild(s);
  }
  function waitApi(cb) { if (api()) cb(); else setTimeout(function () { waitApi(cb); }, 150); }

  /* -------------------------------------------------------- activity page */
  function bookingIdFromUrl() {
    var m = location.pathname.match(/\/booking-activity\/(\d+)/);
    if (m) return m[1];
    var q = new URLSearchParams(location.search).get('id');
    return q && /^\d+$/.test(q) ? q : null;
  }

  function mountActivity(el) {
    style();
    var st = { id: bookingIdFromUrl(), data: null, error: '', ok: '', busy: false, refundOpen: false, lineOpen: null, addOpen: false };
    el.className = 'ba';
    waitApi(function () { st.id ? loadActivity(el, st) : drawActivity(el, st); });
  }

  function loadActivity(el, st) {
    st.busy = true; drawActivity(el, st);
    api().get('/admin/bookings/' + st.id + '/activity').then(function (r) {
      st.data = r.data.data; st.error = ''; st.busy = false; drawActivity(el, st);
    }, function (e) { st.error = errText(e); st.busy = false; st.data = null; drawActivity(el, st); });
  }

  function searchBox(st) {
    return '<form data-ba="search" class="ba-row" style="margin-bottom:14px"><input name="q" class="ba-grow" placeholder="Booking ID, e.g. FMT-FL-000123, or supplier PNR" aria-label="Booking ID" value="">' +
      '<button class="ba-primary" type="submit">Open</button>' + (st.data && st.data.level !== 'accounts' ? '' : '<a href="/booking-accounts" style="margin-left:4px">All booking accounts</a>') + '</form>';
  }

  function drawActivity(el, st) {
    var d = st.data, h = '<h1 style="margin-bottom:12px">Booking activity</h1>' + searchBox(st);
    if (st.error) h += '<div class="ba-err" role="alert">' + esc(st.error) + '</div>';
    if (st.ok) h += '<div class="ba-ok" role="status">' + esc(st.ok) + '</div>';
    if (st.busy && !d) h += '<p class="ba-muted">Loading…</p>';
    if (!d) { if (!st.id && !st.busy) h += '<p class="ba-muted">Open a booking to see everything that happened to it and its money.</p>'; el.innerHTML = h; bindActivity(el, st); return; }
    var b = d.booking, cur = b.currency;

    h += '<div class="ba-card"><div class="ba-row"><div class="ba-grow"><h1>' + esc(b.booking_code) + ' ' + pill(label(b.status), STATUS_TONE[b.status]) + '</h1>' +
      '<div class="ba-muted" style="margin-top:4px">' + esc(label(b.module)) + (b.trip ? ' · ' + esc(b.trip) : '') + (b.travel_date_start ? ' · travel ' + esc(day(b.travel_date_start)) : '') + '</div>' +
      '<div class="ba-small ba-muted" style="margin-top:4px">' + esc(b.account || '') + (b.customer && b.customer.name ? ' · ' + esc(b.customer.name) : '') + (b.customer && b.customer.email ? ' · ' + esc(b.customer.email) : '') + '</div></div>' +
      '<div style="text-align:right"><div class="ba-small ba-muted">Booking total</div><div style="font-size:20px;font-weight:700">' + money(b.total_amount, cur) + '</div>' +
      (b.ticket_numbers && b.ticket_numbers.length ? '<div class="ba-small">Ticket / PNR: <b>' + esc(b.ticket_numbers.join(', ')) + '</b></div>' : '') +
      (b.supplier_refs ? '<div class="ba-small ba-muted">Supplier ' + esc(b.supplier_code || '') + ' · ref ' + esc(b.supplier_refs) + '</div>' : '') + '</div></div></div>';

    var milestones = '<div class="ba-card"><h2>Milestones</h2><div class="ba-steps">' + d.milestones.map(function (m) {
      return '<div class="ba-step ' + esc(m.state) + '"><b>' + esc(m.label) + '</b><div class="ba-small ba-muted">' + (m.at ? esc(when(m.at)) : esc(m.state === 'pending' ? 'Not yet' : label(m.state))) + '</div>' +
        (m.detail ? '<div class="ba-small" style="margin-top:3px">' + esc(m.detail) + '</div>' : '') + '</div>';
    }).join('') + '</div></div>';

    // Left column: milestones, then the timeline. Right column: money and refunds.
    h += '<div class="ba-grid"><div>' + milestones + '<div class="ba-card"><h2>Timeline <span class="ba-muted ba-small">(' + d.timeline.length + ' steps, oldest first)</span></h2><ul class="ba-tl">' +
      d.timeline.map(function (t) {
        return '<li class="' + esc(t.tone) + '"><div class="ba-row" style="gap:6px"><b class="ba-grow">' + esc(t.title) + '</b>' + (t.amount != null ? '<span>' + money(t.amount, cur) + '</span>' : '') + '</div>' +
          '<div class="ba-small ba-muted">' + esc(when(t.at)) + (t.actor ? ' · by ' + esc(t.actor.name) + (t.actor.role ? ' (' + esc(t.actor.role) + ')' : '') : '') + '</div>' +
          (t.detail ? '<div class="ba-small" style="margin-top:2px">' + esc(t.detail) + '</div>' : '') + '</li>';
      }).join('') + '</ul></div></div><div>';

    if (d.accounts) h += statementCard(d.accounts);
    h += paymentsCard(d);
    h += refundsCard(d, st);
    if (d.accounts) h += supplierCard(d, st);
    if (!d.accounts && d.level === 'team') h += '<div class="ba-card ba-small ba-muted">Supplier cost, selling price and profit are shown only to the accounts team. A super admin can give the accounts right in Users → Rights.</div>';
    h += '</div></div>';
    var keep = keepScroll(el);
    el.innerHTML = h;
    fitColumns(el);
    keep();
    bindActivity(el, st);
  }

  /* Wide screens: the timeline and the money column end where the screen
     ends (level with the sidebar) and each scrolls on its own, so the page
     itself does not grow. Phones and narrow windows keep one long page. */
  function scroller(el) {
    for (var p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      var o = getComputedStyle(p).overflowY;
      if ((o === 'auto' || o === 'scroll') && p.scrollHeight > p.clientHeight + 1) return p;
    }
    return document.scrollingElement || document.documentElement;
  }
  var MIN_COL = 240; // below this (very short windows) the page scrolls as well
  function fitColumns(el) {
    var g = el.querySelector('.ba-grid');
    if (!g) return;
    g.classList.remove('ba-fit'); g.style.height = '';
    Array.prototype.forEach.call(g.children, function (c) { c.style.height = ''; });
    if (window.innerWidth <= 900) return;
    var sc = scroller(el), view = sc === document.scrollingElement || sc === document.documentElement ? window.innerHeight : sc.clientHeight;
    var isDoc = sc === document.scrollingElement || sc === document.documentElement;
    // Where the columns start inside the scrolling area, as if it were scrolled to the top.
    var top = g.getBoundingClientRect().top - (isDoc ? 0 : sc.getBoundingClientRect().top) + sc.scrollTop;
    var hgt = Math.max(MIN_COL, Math.floor(view - top - 16));
    g.classList.add('ba-fit'); g.style.height = hgt + 'px';
    Array.prototype.forEach.call(g.children, function (c) { c.style.height = hgt + 'px'; });
    // Whatever still sits below (page padding, footer) would make the page scroll: take it off.
    var extra = sc.scrollHeight - sc.clientHeight;
    if (extra > 0 && hgt - extra >= MIN_COL) {
      hgt -= extra; g.style.height = hgt + 'px';
      Array.prototype.forEach.call(g.children, function (c) { c.style.height = hgt + 'px'; });
    }
  }
  // Redrawing (after a refund, a saved line) keeps each column where it was.
  function keepScroll(el) {
    var g = el.querySelector('.ba-grid.ba-fit'), pos = g ? Array.prototype.map.call(g.children, function (c) { return c.scrollTop; }) : null;
    return function () {
      var n = el.querySelector('.ba-grid.ba-fit');
      if (n && pos) Array.prototype.forEach.call(n.children, function (c, i) { c.scrollTop = pos[i] || 0; });
    };
  }
  var fitTimer = null;
  window.addEventListener('resize', function () {
    clearTimeout(fitTimer);
    fitTimer = setTimeout(function () { var el = document.querySelector('.ba .ba-grid'); if (el) fitColumns(el.closest('.ba')); }, 120);
  });

  function kv(k, v, cls) { return '<div class="ba-kv ' + (cls || '') + '"><span>' + k + '</span><span>' + v + '</span></div>'; }

  function statementCard(a) {
    var c = a.customer, s = a.supplier, x = a.costs, cur = a.currency;
    var h = '<div class="ba-card"><h2>Money on this booking</h2>';
    if (a.checks.length) h += a.checks.map(function (k) { return '<div class="ba-' + (k.tone === 'bad' ? 'err' : 'ok') + '" style="' + (k.tone === 'warn' ? 'background:#fffbeb;color:#92400e' : '') + '">' + esc(k.text) + '</div>'; }).join('');
    h += '<div class="ba-small ba-muted" style="margin:4px 0">From the customer</div>' +
      kv('Booking total', money(c.charged, cur)) +
      c.by_gateway.map(function (g) { return kv('Paid on ' + esc(label(g.gateway)) + (g.test_mode ? ' <span class="ba-pill ba-warn">test</span>' : ''), money(g.amount, cur)); }).join('') +
      (c.received_wallet ? kv('Paid from wallet', money(c.received_wallet, cur)) : '') +
      (c.refunded_by.wallet ? kv('Refunded to wallet', '− ' + money(c.refunded_by.wallet, cur)) : '') +
      (c.refunded_by.source ? kv('Refunded to card / UPI', '− ' + money(c.refunded_by.source, cur)) : '') +
      (c.refunded_by.bank ? kv('Refunded to bank', '− ' + money(c.refunded_by.bank, cur)) : '') +
      (c.refund_pending ? kv('Refund in progress', money(c.refund_pending, cur)) : '') +
      kv('Kept from the customer', money(c.net, cur), 'total');
    h += '<div class="ba-small ba-muted" style="margin:12px 0 4px">With the supplier' + (s.code ? ' (' + esc(s.code) + ')' : '') + '</div>' +
      kv('Supplier cost' + (s.cost_recorded ? '' : ' <span class="ba-pill ba-warn">from booking</span>'), money(s.cost, cur)) +
      (s.cost_unpaid ? kv('Still to pay the supplier', money(s.cost_unpaid, cur)) : '') +
      (s.refund_received ? kv('Refund received', '− ' + money(s.refund_received, cur)) : '') +
      (s.refund_due ? kv('Refund due' + (s.refund_late ? ' <span class="ba-pill ba-bad">late</span>' : ''), money(s.refund_due, cur)) : '') +
      (s.charges ? kv('Kept by the supplier', money(s.charges, cur)) : '') +
      kv('Paid to the supplier', money(s.net, cur), 'total');
    h += '<div class="ba-small ba-muted" style="margin:12px 0 4px">Other costs</div>' +
      kv('Gateway charges' + (x.gateway_charges_partly_unset ? ' <span class="ba-pill ba-warn">rate not set</span>' : ''), money(x.gateway_charges, cur)) +
      kv('Agent commission', money(x.commission, cur)) +
      (x.discount ? kv('Discounts given', money(x.discount, cur)) : '') +
      kv('Our margin on this booking', money(a.margin, cur), 'total') +
      (s.refund_due ? '<div class="ba-small ba-muted" style="margin-top:4px">Counts the ' + money(s.refund_due, cur) + ' still due from the supplier. Today, before it arrives: ' + money(a.margin_now, cur) + '.</div>' : '') + '</div>';
    return h;
  }

  // Every payment: gateway, mode, amount, fee, status, reference; MDR + GST and net for the accounts level.
  var GATEWAYS = { razorpay: 'Razorpay', cashfree: 'Cashfree', payu: 'PayU', ccavenue: 'CCAvenue', phonepe: 'PhonePe', stripe: 'Stripe', wallet: 'Wallet' };
  function paymentsCard(d) {
    var cur = d.booking.currency, list = d.payments || [];
    var h = '<div class="ba-card" data-ba-card="payments"><h2>Payments</h2>';
    if (!list.length) return h + '<p class="ba-muted ba-small" style="margin:0">No payment on this booking yet.</p></div>';
    h += list.map(function (p) {
      var tone = { success: 'good', failed: 'bad', initiated: 'warn', refunded: 'info' }[p.status] || 'info';
      var name = GATEWAYS[String(p.gateway || '').toLowerCase()] || label(p.gateway || 'gateway');
      var r = '<div style="border-top:1px solid #f1f5f9;padding:8px 0"><div class="ba-row" style="gap:6px"><b class="ba-grow">' + esc(name) + (p.mode && p.gateway !== 'wallet' ? ' · ' + esc(p.mode) : '') + '</b>' +
        pill(label(p.status), tone) + '<b>' + money(p.amount, p.currency || cur) + '</b></div>' +
        '<div class="ba-small ba-muted">' + esc(when(p.at)) + (Number(p.convenience_fee) > 0 ? ' · fee ' + money(p.convenience_fee, p.currency || cur) : '') +
        (p.reference ? ' · ref ' + esc(p.reference) : '') + (p.test_mode && p.gateway !== 'wallet' ? ' · test mode' : '') + '</div>';
      if (p.mdr_total !== undefined && p.gateway !== 'wallet') {
        r += p.mdr_total == null
          ? '<div class="ba-small" style="margin-top:2px">Gateway charge (MDR): <span class="ba-pill ba-warn">not set</span> <span class="ba-muted">' + esc(p.mdr_note || '') + '</span></div>'
          : '<div class="ba-small" style="margin-top:2px" title="' + esc(p.mdr_note || '') + '">Gateway charge (MDR) ' + money(p.mdr, p.currency || cur) + ' + GST ' + money(p.mdr_gst, p.currency || cur) + ' · net ' + money(p.net, p.currency || cur) + '</div>';
      }
      return r + '</div>';
    }).join('');
    return h + '</div>';
  }

  function refundsCard(d, st) {
    var b = d.booking, cur = b.currency;
    var h = '<div class="ba-card"><div class="ba-row"><h2 class="ba-grow" style="margin:0">Refunds</h2>' +
      ((d.level === 'accounts' || d.level === 'team') && Number(b.refundable) > 0 ? '<button data-ba="refund-open">Refund the customer</button>' : '') + '</div>';
    if (!d.refunds.length) h += '<p class="ba-muted ba-small" style="margin:8px 0 0">No refund on this booking.</p>';
    h += d.refunds.map(function (r) {
      var tone = r.status === 'completed' ? 'good' : r.status === 'failed' ? 'bad' : 'warn';
      return '<div style="border-top:1px solid #f1f5f9;padding-top:8px;margin-top:8px"><div class="ba-row"><b class="ba-grow">' + money(r.amount, r.currency) + ' to ' + esc(r.to) + '</b>' + pill(label(r.status), tone) + '</div>' +
        '<div class="ba-small ba-muted">Started ' + esc(when(r.started_at)) + (r.started_by ? ' by ' + esc(r.started_by.name) : '') +
        (r.completed_at ? ' · ' + (r.status === 'failed' ? 'failed ' : 'done ') + esc(when(r.completed_at)) + (r.completed_by ? ' by ' + esc(r.completed_by.name) : '') : '') +
        (r.reference ? ' · ref ' + esc(r.reference) : '') + (r.failure_reason ? ' · ' + esc(r.failure_reason) : '') + '</div>' +
        ((d.level === 'accounts' || d.level === 'team') && r.status === 'processing' ? '<div class="ba-row" style="margin-top:6px"><input data-ba-ref="' + r.id + '" placeholder="Gateway / bank reference" class="ba-grow">' +
          '<button data-ba="refund-complete" data-id="' + r.id + '">Mark done</button><button data-ba="refund-fail" data-id="' + r.id + '">Did not go through</button></div>' : '') + '</div>';
    }).join('');
    if (st.refundOpen) {
      h += '<form data-ba="refund" style="margin-top:12px;border-top:1px solid #e2e8f0;padding-top:12px"><div class="ba-small ba-muted">Up to ' + money(b.refundable, cur) + ' can be refunded. With money approvals on, the refund waits for a check and a super admin.</div>' +
        '<div class="ba-form"><label class="ba-small">Amount<br><input name="amount" type="number" min="1" step="0.01" max="' + esc(b.refundable) + '" value="' + esc(b.refundable) + '" required></label>' +
        '<label class="ba-small">Refund to<br><select name="method"><option value="wallet">Customer wallet (instant)</option>' + (b.paid_by_gateway ? '<option value="gateway">Card / UPI they paid with</option>' : '') + '<option value="bank_transfer">Bank account</option></select></label>' +
        '<label class="ba-small">Account name<br><input name="bank_account_name"></label><label class="ba-small">Account number<br><input name="bank_account_number"></label><label class="ba-small">IFSC<br><input name="bank_ifsc"></label></div>' +
        '<label class="ba-small" style="display:block;margin-top:8px">Note<br><input name="notes" style="width:100%" maxlength="500" placeholder="Why (shown in the timeline)"></label>' +
        '<div class="ba-row" style="margin-top:10px"><button class="ba-primary" type="submit">Start refund</button><button type="button" data-ba="refund-close">Cancel</button></div></form>';
    }
    return h + '</div>';
  }

  function supplierCard(d, st) {
    var cur = d.booking.currency;
    var h = '<div class="ba-card"><div class="ba-row"><h2 class="ba-grow" style="margin:0">Supplier money</h2><button data-ba="line-add">Add a line</button></div>';
    if (!d.supplier_lines.length) h += '<p class="ba-muted ba-small" style="margin:8px 0 0">Nothing recorded with the supplier yet.</p>';
    h += d.supplier_lines.map(function (s) {
      var name = { cost: 'Cost', refund: 'Refund from supplier', charge: 'Supplier charge' }[s.kind] || s.kind;
      var tone = s.status === 'settled' ? 'good' : s.late ? 'bad' : s.status === 'expected' ? 'warn' : 'info';
      var stText = s.status === 'settled' ? (s.kind === 'refund' ? 'Received' : 'Paid') : s.late ? 'Late' : s.status === 'expected' ? (s.kind === 'refund' ? 'Due' : 'To pay') : label(s.status);
      var open = st.lineOpen === s.id;
      return '<div style="border-top:1px solid #f1f5f9;padding-top:8px;margin-top:8px"><div class="ba-row"><b class="ba-grow">' + esc(name) + ' · ' + esc(s.supplier_code) + '</b>' + pill(stText, tone) + '</div>' +
        '<div class="ba-small">' + (s.status === 'settled' ? money(s.settled_amount, cur) + ' on ' + esc(day(s.settled_at)) + (s.settled_by ? ' by ' + esc(s.settled_by.name) : '') : 'Expected ' + money(s.expected_amount, cur) + (s.is_estimate ? ' (our estimate)' : '') + (s.expected_on ? ' by ' + esc(day(s.expected_on)) : '')) + (s.reference ? ' · ref ' + esc(s.reference) : '') + '</div>' +
        (s.notes ? '<div class="ba-small ba-muted">' + esc(s.notes) + '</div>' : '') +
        (s.status !== 'settled' && s.status !== 'written_off' ? (open ? '<form data-ba="settle" data-id="' + s.id + '"><div class="ba-form"><label class="ba-small">Amount ' + (s.kind === 'refund' ? 'received' : 'paid') + '<br><input name="amount" type="number" step="0.01" min="0" value="' + esc(s.expected_amount) + '" required></label>' +
          '<label class="ba-small">Date<br><input name="settled_on" type="date" value="' + new Date().toISOString().slice(0, 10) + '"></label><label class="ba-small">Reference / UTR<br><input name="reference" value="' + esc(s.reference || '') + '"></label>' +
          '<label class="ba-small">Mark as<br><select name="status"><option value="settled">' + (s.kind === 'refund' ? 'Received' : 'Paid') + '</option><option value="disputed">Disputed</option><option value="written_off">Written off</option></select></label></div>' +
          '<div class="ba-row" style="margin-top:8px"><button class="ba-primary" type="submit">Save</button><button type="button" data-ba="line-close">Cancel</button></div></form>'
          : '<button style="margin-top:6px" data-ba="line-open" data-id="' + s.id + '">Record ' + (s.kind === 'refund' ? 'refund received' : 'payment') + '</button>') : '') + '</div>';
    }).join('');
    if (st.addOpen) {
      h += '<form data-ba="line-new" style="margin-top:12px;border-top:1px solid #e2e8f0;padding-top:12px"><div class="ba-form"><label class="ba-small">Type<br><select name="kind"><option value="charge">Supplier charge</option><option value="refund">Refund from supplier</option><option value="cost">Cost</option></select></label>' +
        '<label class="ba-small">Amount<br><input name="amount" type="number" step="0.01" min="0" required></label><label class="ba-small">Status<br><select name="status"><option value="expected">Expected</option><option value="settled">Done</option></select></label>' +
        '<label class="ba-small">Reference<br><input name="reference"></label><label class="ba-small">Expected by<br><input name="expected_on" type="date"></label></div>' +
        '<label class="ba-small" style="display:block;margin-top:8px">Note<br><input name="notes" style="width:100%" maxlength="500"></label>' +
        '<div class="ba-row" style="margin-top:8px"><button class="ba-primary" type="submit">Add</button><button type="button" data-ba="line-close">Cancel</button></div></form>';
    }
    return h + '</div>';
  }

  function formData(f) { var o = {}; new FormData(f).forEach(function (v, k) { if (v !== '') o[k] = v; }); return o; }

  function bindActivity(el, st) {
    el.onclick = function (ev) {
      var t = ev.target.closest('[data-ba]'); if (!t || t.tagName === 'FORM') return;
      var a = t.getAttribute('data-ba'), id = t.getAttribute('data-id');
      if (a === 'refund-open') { st.refundOpen = true; drawActivity(el, st); }
      if (a === 'refund-close') { st.refundOpen = false; drawActivity(el, st); }
      if (a === 'line-open') { st.lineOpen = Number(id); drawActivity(el, st); }
      if (a === 'line-add') { st.addOpen = true; drawActivity(el, st); }
      if (a === 'line-close') { st.lineOpen = null; st.addOpen = false; drawActivity(el, st); }
      if (a === 'refund-complete' || a === 'refund-fail') {
        var body = {};
        if (a === 'refund-fail') { var why = window.prompt('Why did the refund not go through?'); if (!why) return; body.reason = why; }
        else { var ref = el.querySelector('[data-ba-ref="' + id + '"]'); body.gateway_reference = ref && ref.value || undefined; }
        t.disabled = true;
        api().post('/reports/bookings/' + st.id + '/refunds/' + id + '/' + (a === 'refund-fail' ? 'fail' : 'complete'), body)
          .then(function () { st.ok = a === 'refund-fail' ? 'Marked as not gone through. The booking is back to its earlier status.' : 'Refund marked as done. The customer has been emailed.'; loadActivity(el, st); },
            function (e) { st.error = errText(e); drawActivity(el, st); });
      }
    };
    el.onsubmit = function (ev) {
      var f = ev.target, a = f.getAttribute('data-ba'); ev.preventDefault();
      var btn = f.querySelector('button[type=submit]'); if (btn) btn.disabled = true;
      var done = function (msg) { return function (r) { st.ok = (r && r.status === 202 && r.data && r.data.message) || msg; st.error = ''; st.refundOpen = false; st.lineOpen = null; st.addOpen = false; loadActivity(el, st); }; };
      var fail = function (e) { st.error = errText(e); st.ok = ''; if (btn) btn.disabled = false; drawActivity(el, st); };
      if (a === 'search') {
        var q = (f.q.value || '').trim(); if (!q) return;
        api().get('/admin/bookings/lookup', { params: { q: q } }).then(function (r) {
          st.id = String(r.data.data.id); st.ok = ''; history.replaceState(null, '', '/booking-activity?id=' + st.id); loadActivity(el, st);
        }, fail);
      } else if (a === 'refund') {
        api().post('/reports/bookings/' + st.id + '/refunds', formData(f)).then(done('Refund started. The customer and the team have been emailed.'), fail);
      } else if (a === 'settle') {
        api().post('/admin/supplier-lines/' + f.getAttribute('data-id') + '/settle', formData(f)).then(done('Saved. The supplier line is updated.'), fail);
      } else if (a === 'line-new') {
        api().post('/admin/bookings/' + st.id + '/supplier-lines', formData(f)).then(done('Supplier line added.'), fail);
      }
    };
  }

  /* -------------------------------------------------------- accounts page */
  var ISSUES = [['', 'All bookings'], ['money_issue', 'Money does not add up'], ['customer_refund_pending', 'Customer refunds in progress'],
    ['supplier_refund_due', 'Supplier refunds due'], ['supplier_refund_late', 'Supplier refunds late'], ['supplier_unpaid', 'Supplier still to pay']];
  var MODULES = ['', 'flight', 'hotel', 'bus', 'cab', 'holiday', 'cruise', 'activity', 'insurance', 'visa'];
  var STATUSES = ['', 'held', 'ticketed', 'confirmed', 'cancelled', 'refund_processing', 'refunded', 'failed'];

  function mountAccounts(el) {
    style();
    el.className = 'ba';
    var st = { tab: 'list', f: { page: 1, per_page: 25 }, list: null, dues: null, settings: null, error: '', ok: '', busy: false };
    waitApi(function () { loadTab(el, st); });
  }

  function loadTab(el, st) {
    st.busy = true; drawAccounts(el, st);
    var req = st.tab === 'list' ? api().get('/admin/booking-accounts', { params: st.f }) : st.tab === 'dues' ? api().get('/admin/booking-accounts/supplier-dues') : api().get('/admin/booking-accounts/settings');
    req.then(function (r) {
      if (st.tab === 'list') st.list = r.data; else if (st.tab === 'dues') st.dues = r.data; else st.settings = r.data.data;
      st.busy = false; st.error = ''; drawAccounts(el, st);
    }, function (e) { st.busy = false; st.error = errText(e); drawAccounts(el, st); });
  }

  function opts(list, cur, labels) { return list.map(function (v) { return '<option value="' + esc(v) + '"' + (String(cur || '') === v ? ' selected' : '') + '>' + esc(labels ? labels(v) : v) + '</option>'; }).join(''); }

  function drawAccounts(el, st) {
    var h = '<div class="ba-row"><h1 class="ba-grow">Booking accounts</h1><a href="/booking-activity">Open one booking</a></div>' +
      '<p class="ba-muted ba-small" style="margin:4px 0 0">Money in and out on every booking: from customers, back to customers, with suppliers, gateway charges, commission and margin.</p>' +
      '<div class="ba-tabs" role="tablist">' + [['list', 'Bookings'], ['dues', 'Supplier dues'], ['settings', 'Settings']].map(function (t) {
        return '<button role="tab" data-bt="' + t[0] + '" class="' + (st.tab === t[0] ? 'on' : '') + '" aria-selected="' + (st.tab === t[0]) + '">' + t[1] + '</button>';
      }).join('') + '</div>';
    if (st.error) h += '<div class="ba-err" role="alert">' + esc(st.error) + '</div>';
    if (st.ok) h += '<div class="ba-ok" role="status">' + esc(st.ok) + '</div>';
    if (st.tab === 'list') h += listTab(st);
    if (st.tab === 'dues') h += duesTab(st);
    if (st.tab === 'settings') h += settingsTab(st);
    el.innerHTML = h;
    bindAccounts(el, st);
  }

  function listTab(st) {
    var f = st.f, L = st.list;
    var h = '<form data-bf="filters" class="ba-card"><div class="ba-form" style="margin-top:0">' +
      '<label class="ba-small">From<br><input type="date" name="from" value="' + esc(f.from || '') + '"></label><label class="ba-small">To<br><input type="date" name="to" value="' + esc(f.to || '') + '"></label>' +
      '<label class="ba-small">Service<br><select name="module">' + opts(MODULES, f.module, function (v) { return v ? label(v) : 'All'; }) + '</select></label>' +
      '<label class="ba-small">Status<br><select name="status">' + opts(STATUSES, f.status, function (v) { return v ? label(v) : 'All'; }) + '</select></label>' +
      '<label class="ba-small">Supplier code<br><input name="supplier" value="' + esc(f.supplier || '') + '" placeholder="Supplier code"></label>' +
      '<label class="ba-small">Search<br><input name="search" value="' + esc(f.search || '') + '" placeholder="Booking ID, PNR, email"></label>' +
      '<label class="ba-small">Show<br><select name="issue">' + ISSUES.map(function (i) { return '<option value="' + i[0] + '"' + ((f.issue || '') === i[0] ? ' selected' : '') + '>' + esc(i[1]) + '</option>'; }).join('') + '</select></label></div>' +
      '<div class="ba-row" style="margin-top:10px"><button class="ba-primary" type="submit">Apply</button><button type="button" data-bc="reset">Clear</button><span class="ba-grow"></span><button type="button" data-bc="csv">Download CSV</button></div></form>';
    if (!L) return h + (st.busy ? '<p class="ba-muted">Loading…</p>' : '');
    var t = L.totals;
    h += '<div class="ba-stats">' + [
      ['Bookings', t.bookings, true], ['Received from customers', t.received], ['Refunded to customers', t.refunded], ['Refunds in progress', t.refund_pending],
      ['Supplier cost', t.supplier_cost], ['Supplier refunds received', t.supplier_refund_received], ['Supplier refunds due', t.supplier_refund_due],
      ['Gateway charges', t.gateway_charges], ['Commission', t.commission], ['Margin', t.margin], ['Need a look', t.flagged, true],
    ].map(function (s) { return '<div class="ba-stat"><span>' + esc(s[0]) + '</span><b>' + (s[2] ? esc(s[1]) : money(s[1])) + '</b></div>'; }).join('') + '</div>';
    h += '<div class="ba-card ba-scroll"><table class="ba-table"><thead><tr><th>Booking</th><th>Status</th><th class="ba-num">Received</th><th class="ba-num">Refunded</th><th class="ba-num">Supplier cost</th><th class="ba-num">Supplier refund</th><th class="ba-num">Margin</th><th>Checks</th></tr></thead><tbody>' +
      (L.data.length ? L.data.map(function (r) {
        var s = r.statement, sup = s.supplier.refund_received ? money(s.supplier.refund_received) + ' in' : s.supplier.refund_due ? money(s.supplier.refund_due) + (s.supplier.refund_late ? ' late' : ' due') : '—';
        return '<tr><td><a href="/booking-activity?id=' + r.id + '"><b>' + esc(r.booking_code) + '</b></a><div class="ba-small ba-muted">' + esc(label(r.module)) + ' · ' + esc(day(r.created_at)) + (r.supplier_code ? ' · ' + esc(r.supplier_code) : '') + '</div></td>' +
          '<td>' + pill(label(r.status), STATUS_TONE[r.status]) + '</td><td class="ba-num">' + money(s.customer.received) + '</td><td class="ba-num">' + money(s.customer.refunded) + (s.customer.refund_pending ? '<div class="ba-small ba-muted">' + money(s.customer.refund_pending) + ' pending</div>' : '') + '</td>' +
          '<td class="ba-num">' + money(s.supplier.cost) + '</td><td class="ba-num">' + sup + '</td><td class="ba-num">' + money(s.margin) + '</td>' +
          '<td>' + (s.checks.length ? s.checks.map(function (k) { return pill(label(k.code), k.tone === 'bad' ? 'bad' : 'warn'); }).join(' ') : pill('OK', 'good')) + '</td></tr>';
      }).join('') : '<tr><td colspan="8" class="ba-muted">No bookings match.</td></tr>') + '</tbody></table>' +
      '<div class="ba-row" style="margin-top:10px"><span class="ba-muted ba-small ba-grow">' + L.meta.total + ' bookings · page ' + L.meta.page + ' of ' + L.meta.last_page + '</span>' +
      '<button data-bc="prev"' + (L.meta.page <= 1 ? ' disabled' : '') + '>Previous</button><button data-bc="next"' + (L.meta.page >= L.meta.last_page ? ' disabled' : '') + '>Next</button></div></div>';
    return h;
  }

  function duesTab(st) {
    var D = st.dues;
    if (!D) return st.busy ? '<p class="ba-muted">Loading…</p>' : '';
    var h = '<div class="ba-stats">' + (D.by_supplier.length ? D.by_supplier.map(function (s) {
      return '<div class="ba-stat"><span>' + esc(s.supplier_code) + '</span><b>' + money(s.refunds_due) + '</b><div class="ba-small">refunds due' + (s.refunds_late ? ', <span style="color:#be123c">' + money(s.refunds_late) + ' late</span>' : '') + '</div>' +
        (s.to_pay ? '<div class="ba-small">' + money(s.to_pay) + ' to pay</div>' : '') + '</div>';
    }).join('') : '<div class="ba-stat"><span>Suppliers</span><b>Nothing open</b></div>') + '</div>';
    h += '<div class="ba-card ba-scroll"><table class="ba-table"><thead><tr><th>Booking</th><th>Supplier</th><th>What</th><th class="ba-num">Expected</th><th>Due by</th><th>Supplier ref</th></tr></thead><tbody>' +
      (D.data.length ? D.data.map(function (s) {
        return '<tr><td>' + (s.booking ? '<a href="/booking-activity?id=' + s.booking.id + '"><b>' + esc(s.booking.booking_code) + '</b></a>' : '') + '</td><td>' + esc(s.supplier_code) + '</td>' +
          '<td>' + esc(s.kind === 'refund' ? 'Refund to us' : s.kind === 'cost' ? 'We pay' : 'Charge') + (s.status === 'disputed' ? ' ' + pill('Disputed', 'info') : '') + '</td>' +
          '<td class="ba-num">' + money(s.expected_amount, s.currency) + (s.is_estimate ? '<div class="ba-small ba-muted">estimate</div>' : '') + '</td>' +
          '<td>' + esc(day(s.expected_on)) + (s.late ? ' ' + pill('Late', 'bad') : '') + (s.reminded_at ? '<div class="ba-small ba-muted">reminded ' + esc(day(s.reminded_at)) + '</div>' : '') + '</td><td>' + esc(s.reference || '') + '</td></tr>';
      }).join('') : '<tr><td colspan="6" class="ba-muted">No supplier money is open.</td></tr>') + '</tbody></table>' +
      '<p class="ba-small ba-muted" style="margin:10px 0 0">Open a booking to record what the supplier paid back. Late refunds get a reminder email to the supplier every 3 days.</p></div>';
    return h;
  }

  function settingsTab(st) {
    var S = st.settings;
    if (!S) return st.busy ? '<p class="ba-muted">Loading…</p>' : '';
    var u = me(), canEdit = !u || u.role === 'super_admin';
    var dis = canEdit ? '' : ' disabled';
    var h = '<form data-bf="settings" class="ba-card">' + (canEdit ? '' : '<div class="ba-ok" style="background:#eff6ff;color:#1d4ed8">Only a super admin can change these.</div>') +
      '<h2>Supplier refunds email</h2><p class="ba-small ba-muted" style="margin-top:-4px">Cancellation and refund requests, and reminders when a refund is late, go here. No email: the supplier is not emailed and the timeline says so.</p>' +
      '<div class="ba-form">' + (S.suppliers || []).map(function (s) {
        return '<label class="ba-small">' + esc(s.name) + ' (' + esc(s.code) + ')<br><input type="email" name="se:' + esc(s.code) + '" value="' + esc((S.supplier_emails || {})[s.code] || '') + '" placeholder="refunds@supplier.com"' + dis + '></label>';
      }).join('') + '</div>' +
      '<h2 style="margin-top:16px">Gateway charges</h2><p class="ba-small ba-muted" style="margin-top:-4px">Each gateway\'s charge in % of the amount taken, from your agreement. Leave empty if you do not know it yet: the accounts show "not set" instead of guessing.</p>' +
      '<div class="ba-form">' + (S.gateways || []).map(function (g) {
        var v = (S.gateway_charge_percent || {})[g];
        return '<label class="ba-small">' + esc(label(g)) + ' (%)<br><input type="number" step="0.01" min="0" max="10" name="gw:' + esc(g) + '" value="' + esc(v == null ? '' : v) + '"' + dis + '></label>';
      }).join('') + '<label class="ba-small">GST on the charge (%)<br><input type="number" step="0.01" min="0" max="28" name="gateway_charge_gst" value="' + esc(S.gateway_charge_gst) + '"' + dis + '></label></div>' +
      '<h2 style="margin-top:16px">Timing and emails</h2><div class="ba-form"><label class="ba-small">Supplier refund is late after (days)<br><input type="number" min="1" max="120" name="supplier_refund_days" value="' + esc(S.supplier_refund_days) + '"' + dis + '></label></div>' +
      [['email_supplier_on_cancel', 'Email the supplier when a booking with them is cancelled'], ['remind_supplier_when_late', 'Remind the supplier when its refund is late'], ['email_staff_on_money_steps', 'Email the alert list at every money step (refund started, done, supplier refund in)']].map(function (c) {
        return '<label style="display:flex;gap:8px;align-items:center;margin-top:8px"><input type="checkbox" name="' + c[0] + '"' + (S[c[0]] ? ' checked' : '') + dis + '> ' + esc(c[1]) + '</label>';
      }).join('') +
      (canEdit ? '<div class="ba-row" style="margin-top:14px"><button class="ba-primary" type="submit">Save settings</button></div>' : '') + '</form>';
    return h;
  }

  function bindAccounts(el, st) {
    el.onclick = function (ev) {
      var t = ev.target.closest('[data-bt],[data-bc]'); if (!t) return;
      if (t.hasAttribute('data-bt')) { st.tab = t.getAttribute('data-bt'); st.ok = ''; st.error = ''; loadTab(el, st); return; }
      var a = t.getAttribute('data-bc');
      if (a === 'prev') { st.f.page = Math.max(1, st.f.page - 1); loadTab(el, st); }
      if (a === 'next') { st.f.page = st.f.page + 1; loadTab(el, st); }
      if (a === 'reset') { st.f = { page: 1, per_page: 25 }; loadTab(el, st); }
      if (a === 'csv') {
        t.disabled = true;
        api().get('/admin/booking-accounts', { params: Object.assign({}, st.f, { format: 'csv' }), responseType: 'blob' }).then(function (r) {
          var url = URL.createObjectURL(r.data), link = document.createElement('a');
          link.href = url; link.download = 'booking-accounts.csv'; document.body.appendChild(link); link.click(); link.remove(); URL.revokeObjectURL(url); t.disabled = false;
        }, function (e) { st.error = errText(e); t.disabled = false; drawAccounts(el, st); });
      }
    };
    el.onsubmit = function (ev) {
      ev.preventDefault();
      var f = ev.target, kind = f.getAttribute('data-bf');
      if (kind === 'filters') {
        var o = formData(f); o.page = 1; o.per_page = st.f.per_page; st.f = o; loadTab(el, st);
      }
      if (kind === 'settings') {
        var body = { supplier_emails: {}, gateway_charge_percent: {} };
        Array.prototype.forEach.call(f.elements, function (i) {
          if (!i.name) return;
          if (i.name.indexOf('se:') === 0) body.supplier_emails[i.name.slice(3)] = i.value.trim() || null;
          else if (i.name.indexOf('gw:') === 0) body.gateway_charge_percent[i.name.slice(3)] = i.value === '' ? null : Number(i.value);
          else if (i.type === 'checkbox') body[i.name] = i.checked;
          else if (i.value !== '') body[i.name] = Number(i.value);
        });
        api().put('/admin/booking-accounts/settings', body).then(function () { st.ok = 'Settings saved.'; loadTab(el, st); }, function (e) { st.error = errText(e); drawAccounts(el, st); });
      }
    };
  }

  window.FMTBookingAccounts = { mountActivity: mountActivity, mountAccounts: mountAccounts };
})();
