/*
 * FyndMyTrip portal: payment charges and payment offers (Dec 28 2026).
 * Built into frontend/fmt-pay-offers.js by tools/payment-offers/patch_payment_offers.py.
 *
 * On the payment step ("Choose a payment method"):
 *   - each method shows its payment charge ("+ ₹243 payment charge") or "No extra charge"
 *     when the charge is passed to the customer (Admin -> Payment charges);
 *   - the summary gets "Payment charge" and "You pay" lines for the chosen method;
 *   - "Offers for you": bank, wallet, UPI and code offers like other travel sites show,
 *     with the code to copy, what it gives, how it is given and its terms;
 *   - before the gateway opens with a charge, a short dialog shows the new total;
 *   - the Razorpay window is kept to the chosen method when the price depends on it.
 * Admin pages: FMTPayOffers.mountCharges(el) (/payment-charges), FMTPayOffers.mountOffers(el) (/payment-offers).
 * All rules live in the API (PaymentChargeService, PaymentOfferService, AfterPaymentService).
 */
(function () {
  'use strict';
  if (window.FMTPayOffers) return;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function money(v) { return '₹' + Number(v || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function api() { return window.FMTApi; }
  function errText(e) {
    var d = e && e.response && e.response.data;
    return (d && (d.message || (d.errors && Object.values(d.errors)[0]))) || (e && e.message) || 'Something went wrong. Try again.';
  }
  var LABELS = { credit_card: 'Credit card', debit_card: 'Debit card', upi: 'UPI', netbanking: 'Netbanking', wallet: 'Wallet', international_card: 'International cards' };
  var PROVIDER_COLORS = { paytm: '#00b9f1', phonepe: '#5f259f', amazonpay: '#ff9900', mobikwik: '#1e3a8a', gpay: '#1a73e8', cred: '#111827', freecharge: '#f97316' };

  var CSS = '' +
    '.po-tag{display:block;margin-top:2px;font-size:11px;font-weight:600}.po-tag.po-free{color:#047857}.po-tag.po-fee{color:#b45309}' +
    '.po-badge{position:absolute;left:8px;bottom:-9px;background:#ff234f;color:#fff;border-radius:999px;font-size:10px;font-weight:700;padding:1px 7px}' +
    '.po-row{display:flex;align-items:center;justify-content:space-between}.po-row .po-l{color:#64748b}.po-row .po-v{font-weight:600;color:#1f1d5e}' +
    '.po-panel{margin-top:14px;border:1px solid #e2e8f0;border-radius:14px;padding:14px;background:#fff}' +
    '.po-panel h3{margin:0 0 2px;font-size:15px;font-weight:700;color:#1f1d5e}.po-sub{font-size:12px;color:#64748b;margin:0 0 10px}' +
    '.po-list{display:grid;gap:10px}@media(min-width:900px){.po-list{grid-template-columns:1fr 1fr}}' +
    '.po-card{border:1px dashed #cbd5e1;border-radius:12px;padding:10px 12px;display:flex;gap:10px;align-items:flex-start;background:#f8fafc}' +
    '.po-card.po-match{border:1px solid #ff234f;background:#fff5f7}' +
    '.po-logo{flex:0 0 36px;height:36px;border-radius:9px;color:#fff;font-weight:800;font-size:13px;display:flex;align-items:center;justify-content:center;background:#1f1d5e}' +
    '.po-t{font-weight:700;color:#0f172a;font-size:14px}.po-val{display:inline-block;margin-left:6px;font-size:11px;font-weight:700;color:#047857;background:#ecfdf5;border-radius:999px;padding:1px 8px}' +
    '.po-d{font-size:12px;color:#334155;margin-top:2px}.po-how{font-size:12px;color:#64748b;margin-top:2px}' +
    '.po-acts{display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;align-items:center}' +
    '.po-code{font-family:ui-monospace,monospace;font-weight:700;font-size:12px;border:1px dashed #1f1d5e;border-radius:6px;padding:2px 8px;background:#fff;color:#1f1d5e;cursor:pointer}' +
    '.po-btn{font-size:12px;font-weight:600;color:#ff234f;background:none;border:0;padding:0;cursor:pointer}.po-btn:hover{text-decoration:underline}' +
    '.po-tnc{font-size:11px;color:#475569;margin-top:6px;white-space:pre-line}' +
    '.po-test{margin-top:12px;border:1px solid #fcd34d;background:#fffbeb;color:#78350f;border-radius:12px;padding:10px 12px;font-size:12.5px;line-height:1.5}.po-test ul{margin:6px 0 0 16px;padding:0}.po-test li{margin:2px 0}' +
    '.po-mtag{font-size:10px;font-weight:700;color:#ff234f;text-transform:uppercase;letter-spacing:.04em}' +
    '.po-dlg{position:fixed;inset:0;z-index:9999;display:flex;align-items:center;justify-content:center;background:rgba(15,23,42,.55);padding:16px}' +
    '.po-dlg>div{max-width:420px;width:100%;background:#fff;border-radius:14px;padding:20px;box-shadow:0 20px 50px rgba(0,0,0,.25)}' +
    '.po-dlg h3{margin:0 0 6px;font-size:18px;font-weight:700;color:#1f1d5e}.po-dlg p{margin:0;font-size:14px;color:#334155}' +
    '.po-dlg .po-sum{margin-top:10px;border-top:1px solid #e2e8f0;padding-top:8px;font-size:14px}.po-dlg .po-sum div{display:flex;justify-content:space-between;margin:3px 0}' +
    '.po-dlg .po-sum .po-total{font-weight:700;font-size:15px}' +
    '.po-dlg .po-b{margin-top:16px;display:flex;gap:8px;justify-content:flex-end}' +
    '.po-dlg button{padding:8px 14px;border-radius:8px;font-weight:600;cursor:pointer}.po-dlg .po-no{border:1px solid #cbd5e1;background:#fff}.po-dlg .po-yes{border:0;background:#ff234f;color:#fff}' +
    /* admin */
    '.pa{max-width:1100px;margin:0 auto;font-size:14px;color:#0f172a}.pa h1{font-size:22px;font-weight:700;color:#1f1d5e;margin:0}.pa h2{font-size:16px;font-weight:700;color:#1f1d5e;margin:0 0 8px}' +
    '.pa-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px;margin:14px 0}.pa-muted{color:#64748b;font-size:13px}' +
    '.pa table{width:100%;border-collapse:collapse;font-size:13px}.pa th{text-align:left;font-size:11px;text-transform:uppercase;color:#64748b;padding:6px 4px}.pa td{border-top:1px solid #f1f5f9;padding:7px 4px;vertical-align:top}' +
    '.pa-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px}.pa label{display:block;font-size:12px;font-weight:600;color:#475569}' +
    '.pa input,.pa select,.pa textarea{width:100%;margin-top:3px;border:1px solid #cbd5e1;border-radius:8px;padding:7px 9px;font-size:13px;box-sizing:border-box;background:#fff}' +
    '.pa-btn{border:0;border-radius:8px;padding:8px 14px;font-weight:600;background:#1f1d5e;color:#fff;cursor:pointer}.pa-btn.pa-2{background:#fff;color:#1f1d5e;border:1px solid #cbd5e1}.pa-btn.pa-danger{background:#fff;color:#be123c;border:1px solid #fecdd3}' +
    '.pa-msg{padding:8px 12px;border-radius:8px;margin:10px 0;font-size:13px}.pa-ok{background:#ecfdf5;color:#047857}.pa-bad{background:#fff1f2;color:#be123c}' +
    '.pa-switch{display:flex;gap:12px;align-items:center;padding:10px 0;border-top:1px solid #f1f5f9}.pa-switch:first-of-type{border-top:0}.pa-switch b{display:block}' +
    '.pa-pill{display:inline-block;border-radius:999px;padding:1px 8px;font-size:11px;font-weight:700}.pa-on{background:#ecfdf5;color:#047857}.pa-off{background:#f1f5f9;color:#475569}.pa-draft{background:#fffbeb;color:#92400e}' +
    '.pa-tabs{display:flex;gap:8px;margin-top:12px}.pa-tabs button{border:1px solid #cbd5e1;background:#fff;border-radius:999px;padding:6px 14px;font-weight:600;cursor:pointer}.pa-tabs button.on{background:#1f1d5e;color:#fff;border-color:#1f1d5e}';
  function css() { if (!document.getElementById('po-css')) { var s = document.createElement('style'); s.id = 'po-css'; s.textContent = CSS; document.head.appendChild(s); } }

  /* ================================================================ payment page */
  var state = { bookingId: null, methods: null, charges: {}, customerPays: false, label: 'Payment charge', offers: [], selected: null, loading: false, locks: {}, testServer: false, orderTxn: {}, lastTxn: null };

  function load(id) {
    if (!id || !api()) return;
    if (state.bookingId === id && state.methods) { schedule(); return; }
    state.bookingId = id; state.methods = null; state.charges = {}; state.offers = []; state.selected = null;
    Promise.all([
      api().get('/payments/charges', { params: { booking_id: id } }).catch(function () { return null; }),
      api().get('/payments/offers', { params: { booking_id: id } }).catch(function () { return null; }),
    ]).then(function (res) {
      if (state.bookingId !== id) return;
      var c = res[0] && res[0].data && res[0].data.data;
      if (c) {
        state.customerPays = !!c.customer_pays; state.label = c.label || 'Payment charge'; state.testServer = !!c.test_server;
        state.methods = c.methods.map(function (m) { return m.method; });
        c.methods.forEach(function (m) { state.charges[m.method] = m; });
      } else { state.methods = []; }
      state.offers = (res[1] && res[1].data && res[1].data.data) || [];
      schedule();
    });
  }

  function methodGrid() {
    var hs = document.querySelectorAll('h3');
    for (var i = 0; i < hs.length; i++) {
      if (/choose a payment method/i.test(hs[i].textContent || '') && hs[i].nextElementSibling) return hs[i].nextElementSibling;
    }
    return null;
  }
  function methodOf(btn) {
    var t = btn.querySelector('span.block.font-medium');
    var label = t ? t.textContent.trim() : '';
    for (var k in LABELS) if (LABELS[k] === label) return k;
    return null;
  }
  function offersFor(method) {
    return state.offers.filter(function (o) { return !method || (o.page_methods || []).indexOf(method) >= 0 || o.payment_method === 'any'; });
  }

  function decorate() {
    var grid = methodGrid();
    if (!grid || !state.methods) return;
    css();
    var buttons = grid.querySelectorAll('button');
    Array.prototype.forEach.call(buttons, function (b) {
      var m = methodOf(b);
      if (!m) return;
      if (b.getAttribute('aria-pressed') === 'true' || /ring-1/.test(b.className)) state.selected = m;
      if (!b.__poClick) { b.__poClick = true; b.addEventListener('click', function () { state.selected = m; setTimeout(schedule, 30); }); }
      var c = state.charges[m];
      var text = '', cls = '';
      if (state.customerPays && c) {
        if (Number(c.charge) > 0) { text = '+ ' + money(c.charge) + ' ' + state.label.toLowerCase(); cls = 'po-fee'; }
        else if (m !== 'international_card') { text = 'No extra charge'; cls = 'po-free'; }
      }
      var holder = b.querySelector('span > span.block.text-xs') || b.lastElementChild;
      var tag = b.querySelector('.po-tag');
      if (text) {
        if (!tag) { tag = document.createElement('span'); holder && holder.parentNode.appendChild(tag); }
        if (tag && tag.textContent !== text) { tag.className = 'po-tag ' + cls; tag.textContent = text; }
      } else if (tag) tag.remove();
      var n = state.offers.filter(function (o) { return (o.page_methods || []).indexOf(m) >= 0; }).length;
      var badge = b.querySelector('.po-badge');
      if (n) {
        if (!badge) { badge = document.createElement('span'); badge.className = 'po-badge'; b.appendChild(badge); }
        var bt = n === 1 ? '1 offer' : n + ' offers';
        if (badge.textContent !== bt) badge.textContent = bt;
      } else if (badge) badge.remove();
    });
    summary(grid);
    panel(grid);
  }

  function summary(grid) {
    var box = grid.parentNode && grid.parentNode.parentNode;
    var spans = box ? box.querySelectorAll('span') : [];
    var row = null;
    for (var i = 0; i < spans.length; i++) if ((spans[i].textContent || '').trim() === 'Amount via gateway') { row = spans[i].parentNode; break; }
    var old = box ? box.querySelector('[data-po-sum]') : null;
    var c = state.selected && state.charges[state.selected];
    var fee = c && state.customerPays && c.kind === 'pay_charge' ? Number(c.charge) : 0;
    if (!row || !(fee > 0)) { if (old) old.remove(); return; }
    var html = '<div class="po-row"><span class="po-l">' + esc(state.label) + ' (' + esc(LABELS[state.selected] || state.selected) + ')</span><span class="po-v">' + money(fee) + '</span></div>' +
      '<div class="po-row" style="border-top:1px solid #e2e8f0;padding-top:6px;margin-top:4px"><span class="po-l" style="color:#0f172a;font-weight:700">You pay</span><span class="po-v" style="font-size:15px">' + money(c.card_amount) + '</span></div>';
    if (old && old.getAttribute('data-po-sum') === state.selected + fee) return;
    if (old) old.remove();
    var d = document.createElement('div'); d.setAttribute('data-po-sum', state.selected + fee); d.className = 'space-y-2'; d.innerHTML = html;
    row.parentNode.insertBefore(d, row.nextSibling);
  }

  function logo(o) {
    var p = String(o.provider || '').toLowerCase();
    var label = o.provider_label || o.provider || (o.payment_method === 'upi' ? 'UPI' : o.code || '%');
    var initials = label.replace(/[^A-Za-z0-9 ]/g, '').split(' ').map(function (w) { return w.charAt(0); }).join('').slice(0, 3).toUpperCase() || '%';
    return '<div class="po-logo" style="background:' + (PROVIDER_COLORS[p] || '#1f1d5e') + '" aria-hidden="true">' + esc(initials) + '</div>';
  }
  /* Test site only: the gateway's test details, so a test booking can be paid, failed or left (Dec 29). */
  var TEST_HELP = {
    test: '<b>Test payment: no real money is taken.</b> On the payment window use:' +
      '<ul><li><b>Card (success):</b> Visa 4100 2800 0000 1007, Mastercard 5500 6700 0000 1002 or RuPay 6527 6589 0000 1005, any future expiry, any CVV. On the bank page press Success or Failure.</li>' +
      '<li><b>UPI:</b> success@razorpay pays, failure@razorpay fails. On Cashfree: testsuccess@gocash pays, testfailure@gocash fails, testuserdropped@gocash leaves.</li>' +
      '<li><b>Net banking / wallet:</b> pick any bank or wallet, then press Success or Failure on the test bank page (Cashfree: TEST Bank).</li>' +
      '<li><b>Stop midway:</b> close the payment window. The booking stays on hold.</li></ul>',
    simulated: '<b>Test site without gateway test keys:</b> this method is paid at once without a payment window. Add Razorpay and Cashfree test keys in Payment gateways to try real-looking payments, failures and stopping midway.',
  };
  function testBox(host, grid) {
    var el = host.querySelector('[data-po-test]');
    var c = state.selected && state.charges[state.selected];
    var mode = state.testServer && c ? c.mode : null;
    if (!mode || !TEST_HELP[mode]) { if (el) el.remove(); return; }
    if (el && el.getAttribute('data-po-test') === mode) return;
    if (!el) { el = document.createElement('div'); el.className = 'po-test'; host.insertBefore(el, grid.nextSibling); }
    el.setAttribute('data-po-test', mode);
    el.innerHTML = TEST_HELP[mode];
  }

  function panel(grid) {
    var host = grid.parentNode;
    testBox(host, grid);
    var el = host.querySelector('[data-po-panel]');
    if (!state.offers.length) { if (el) el.remove(); return; }
    var sel = state.selected;
    var list = state.offers.slice().sort(function (a, b) {
      var am = sel && (a.page_methods || []).indexOf(sel) >= 0 ? 0 : 1, bm = sel && (b.page_methods || []).indexOf(sel) >= 0 ? 0 : 1;
      return am - bm;
    });
    var key = (sel || '') + '|' + list.map(function (o) { return o.id; }).join(',');
    if (el && el.getAttribute('data-po-key') === key) return;
    var html = '<h3>Offers for you</h3><p class="po-sub">Bank, wallet and UPI offers for this booking. Pick the payment method an offer needs.</p><div class="po-list">' +
      list.map(function (o) {
        var match = sel && (o.page_methods || []).indexOf(sel) >= 0;
        var pm = (o.page_methods || [])[0];
        return '<div class="po-card' + (match ? ' po-match' : '') + '" data-po-offer="' + o.id + '">' + logo(o) + '<div style="flex:1;min-width:0">' +
          (match ? '<div class="po-mtag">Works with your choice</div>' : '') +
          '<div class="po-t">' + esc(o.title) + (o.value_text ? '<span class="po-val">' + esc(o.value_text) + '</span>' : '') + '</div>' +
          (o.description ? '<div class="po-d">' + esc(o.description) + '</div>' : '') +
          '<div class="po-how">' + esc(o.how) + (o.reward ? ' You get about ' + money(o.reward) + ' on this booking.' : '') + '</div>' +
          '<div class="po-acts">' + (o.code ? '<button type="button" class="po-code" data-po-copy="' + esc(o.code) + '" title="Copy code">' + esc(o.code) + '</button>' : '') +
          (pm && !match && LABELS[pm] ? '<button type="button" class="po-btn" data-po-pick="' + pm + '">Pay with ' + esc((o.provider_label && pm === 'wallet' ? o.provider_label : LABELS[pm])) + '</button>' : '') +
          (o.terms ? '<button type="button" class="po-btn" data-po-tnc>Terms</button>' : '') +
          (o.valid_to ? '<span class="pa-muted" style="font-size:11px">Valid till ' + esc(new Date(o.valid_to).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })) + '</span>' : '') + '</div>' +
          (o.terms ? '<div class="po-tnc" hidden>' + esc(o.terms) + '</div>' : '') + '</div></div>';
      }).join('') + '</div>';
    if (!el) {
      el = document.createElement('div'); el.className = 'po-panel'; el.setAttribute('data-po-panel', '');
      host.insertBefore(el, grid.nextSibling);
      el.addEventListener('click', function (ev) {
        var t = ev.target.closest('[data-po-copy],[data-po-pick],[data-po-tnc]');
        if (!t) return;
        if (t.hasAttribute('data-po-copy')) {
          var code = t.getAttribute('data-po-copy');
          try { navigator.clipboard.writeText(code); } catch (e) { /* ignore */ }
          var old = t.textContent; t.textContent = 'Copied'; setTimeout(function () { t.textContent = old; }, 1200);
        } else if (t.hasAttribute('data-po-pick')) {
          var want = t.getAttribute('data-po-pick');
          var g = methodGrid();
          Array.prototype.forEach.call(g ? g.querySelectorAll('button') : [], function (b) { if (methodOf(b) === want) b.click(); });
        } else {
          var tn = t.closest('.po-card').querySelector('.po-tnc'); if (tn) tn.hidden = !tn.hidden;
        }
      });
    }
    el.setAttribute('data-po-key', key);
    el.innerHTML = html;
  }

  var timer = null;
  function schedule() { if (!timer) timer = setTimeout(function () { timer = null; try { decorate(); } catch (e) { /* never break the page */ } }, 120); }

  function confirmCharge(bookingId, method) {
    return api().get('/payments/quote', { params: { booking_id: bookingId, method: method } }).then(function (r) {
      var q = (r.data && r.data.data) || {};
      if (!(Number(q.card_fee) > 0) || q.card_fee_kind !== 'pay_charge') return true;
      css();
      return new Promise(function (ok, bad) {
        var w = document.createElement('div'); w.className = 'po-dlg'; w.setAttribute('role', 'dialog'); w.setAttribute('aria-modal', 'true'); w.setAttribute('data-po-dialog', '');
        var base = Number(q.card_amount) - Number(q.card_fee);
        w.innerHTML = '<div><h3>' + esc(LABELS[method] || method) + ' payment</h3><p>Paying by ' + esc((LABELS[method] || method).toLowerCase()) + ' adds a ' + esc((q.card_fee_label || 'payment charge').toLowerCase()) + ' of <b>' + money(q.card_fee) + '</b> (GST included). UPI has no charge.</p>' +
          '<div class="po-sum"><div><span>Amount</span><span>' + money(base) + '</span></div><div><span>' + esc(q.card_fee_label || 'Payment charge') + '</span><span>' + money(q.card_fee) + '</span></div><div class="po-total"><span>You pay</span><span>' + money(q.card_amount) + '</span></div></div>' +
          (q.test_mode ? '<p style="margin-top:8px;font-size:12px;color:#b45309">Test mode: no real money is taken.</p>' : '') +
          '<div class="po-b"><button type="button" class="po-no">Choose another method</button><button type="button" class="po-yes">Continue to pay</button></div></div>';
        function done(v) { w.remove(); v ? ok(true) : bad(new Error('Payment not started. Your booking is still on hold, so you can choose another method.')); }
        w.querySelector('.po-yes').onclick = function () { done(true); };
        w.querySelector('.po-no').onclick = function () { done(false); };
        document.body.appendChild(w); w.querySelector('.po-yes').focus();
      });
    }).catch(function (e) { if (e && /Payment not started/.test(e.message || '')) throw e; return true; });
  }

  /* Keep Razorpay's window to the method the price was worked out for. */
  (function wrapRazorpay() {
    var Real = window.Razorpay;
    function adjust(opts) {
      try {
        var lock = opts && opts.order_id && state.locks[opts.order_id];
        if (lock && lock.razorpay) opts = Object.assign({}, opts, { method: Object.assign({}, lock.razorpay, opts.method || {}) });
      } catch (e) { /* keep the original options */ }
      return opts;
    }
    function Wrapped(opts) {
      var rz = new Real(adjust(opts));
      try {
        var txn = opts && opts.order_id && state.orderTxn[opts.order_id];
        if (txn && rz.on) rz.on('payment.failed', function () { closed(txn, 'failed'); });
      } catch (e) { /* keep Razorpay as it is */ }
      return rz;
    }
    try {
      Object.defineProperty(window, 'Razorpay', {
        configurable: true, enumerable: true,
        get: function () { if (!Real) return undefined; Wrapped.prototype = Real.prototype; return Wrapped; },
        set: function (v) { Real = v; },
      });
    } catch (e) { /* leave Razorpay as it is */ }
  })();

  /* The payment window closed without success: the attempts go on the booking, and the customer sees the gateway's reason. */
  function closed(txn, how) {
    if (!txn || !api()) return Promise.resolve(null);
    return api().post('/payments/checkout/' + txn + '/closed', { how: how || 'dismissed' }).then(function (r) { return r.data && r.data.data; }).catch(function () { return null; });
  }

  function bookingIdFromUrl(url) {
    var m = /\/(?:flights|hotels|bus|cabs|cruises|insurance|activities)\/bookings\/(\d+)\/confirm$|\/(?:holiday|visa)-bookings\/(\d+)\/confirm$/.exec(url || '');
    return m ? Number(m[1] || m[2]) : null;
  }
  function hook() {
    var a = api();
    if (!a || !a.interceptors) return false;
    if (a.__fmtPayOffers) return true;
    a.__fmtPayOffers = true;
    a.interceptors.request.use(function (cfg) {
      var url = String(cfg.url || '');
      if (String(cfg.method).toLowerCase() === 'post' && /\/payments\/checkout$/.test(url)) {
        var body = typeof cfg.data === 'string' ? JSON.parse(cfg.data || '{}') : (cfg.data || {});
        if (body.method && body.method !== 'international_card' && body.booking_id) {
          return confirmCharge(body.booking_id, body.method).then(function () { return cfg; });
        }
      }
      return cfg;
    });
    a.interceptors.response.use(function (r) {
      try {
        var url = String((r.config && r.config.url) || '');
        var d = r.data || {};
        if (d.payment && d.payment.available_methods) load((d.data && d.data.id) || bookingIdFromUrl(url));
        if (/\/payments\/checkout$/.test(url) && d.data && d.data.order_id && d.data.lock_method) state.locks[d.data.order_id] = d.data.lock_method;
        if (/\/payments\/checkout$/.test(url) && d.data && d.data.transaction_id) {
          state.lastTxn = d.data.transaction_id;
          if (d.data.order_id) state.orderTxn[d.data.order_id] = d.data.transaction_id;
        }
      } catch (e) { /* never break the page */ }
      return r;
    }, function (err) {
      // The portal's checkout step ends with "Payment was cancelled / not completed": record it and say why, as the page's own message.
      var m = String((err && err.message) || '');
      if (!state.lastTxn || !/^Payment was (cancelled|not completed)/.test(m)) return Promise.reject(err);
      var txn = state.lastTxn;
      return closed(txn, 'dismissed').then(function (d) {
        var text = (d && d.message) || m;
        var e2 = new Error(text);
        e2.isAxiosError = true; e2.config = err.config; e2.response = { status: 402, data: { message: text } };
        return Promise.reject(e2);
      });
    });
    return true;
  }

  /* ================================================================ admin: payment charges */
  function msg(el, ok, text) { el.innerHTML = text ? '<div class="pa-msg ' + (ok ? 'pa-ok' : 'pa-bad') + '">' + esc(text) + '</div>' : ''; }
  function sel(name, opts, val, attrs) {
    return '<select name="' + name + '" ' + (attrs || '') + '>' + Object.keys(opts).map(function (k) { return '<option value="' + esc(k) + '"' + (String(val == null ? '' : val) === k ? ' selected' : '') + '>' + esc(opts[k]) + '</option>'; }).join('') + '</select>';
  }

  function mountCharges(root) {
    css();
    root.innerHTML = '<div class="pa" data-pa-charges><h1>Payment charges</h1><p class="pa-muted">What the payment gateway keeps on each method (its MDR). Switch on "customer pays" and the payment page adds a payment charge line, worked out so that you still receive the full fare after the gateway takes its percentage and 18% GST. Switch it off to absorb the charge again. UPI and RuPay debit cards never carry a charge (Government of India notification of 14 Sep 2026 and NPCI rules); if someone picks a card and then pays by UPI or a RuPay debit card on the gateway page, the charge is refunded at once.</p><div data-msg></div><div data-body class="pa-muted">Loading…</div></div>';
    var box = root.querySelector('[data-body]'), m = root.querySelector('[data-msg]');
    var data = null, edit = null;
    function draw() {
      var o = data.options, s = data.settings, can = data.can_edit;
      var methodName = function (k) { return o.methods[k] || k; };
      box.className = '';
      box.innerHTML =
        '<div class="pa-card"><h2>Who pays the charge</h2>' +
        [['b2c_customer_pays', 'Direct customers (B2C)', 'Customers on the website and app'], ['b2b_customer_pays', 'Partners (B2B)', 'Agents, sub-agents, white-label and API partners']].map(function (x) {
          return '<div class="pa-switch"><input type="checkbox" style="width:auto" data-sw="' + x[0] + '"' + (s[x[0]] ? ' checked' : '') + (can ? '' : ' disabled') + '><div><b>' + x[1] + ': ' + (s[x[0]] ? 'customer pays the charge' : 'we absorb the charge') + '</b><span class="pa-muted">' + x[2] + '</span></div></div>';
        }).join('') +
        '<p class="pa-muted">' + (can ? 'Before switching on, tell Razorpay and Cashfree that you add a payment-method charge, so it stays within their terms.' : 'Only a super admin can change these.') + '</p></div>' +
        '<div class="pa-card"><h2>' + (edit ? 'Edit rule' : 'Add a rule') + '</h2><form data-form class="pa-grid">' +
        '<label>Who' + sel('audience', o.audiences, edit ? edit.audience : 'b2c') + '</label>' +
        '<label>Method' + sel('payment_method', o.methods, edit ? edit.payment_method : 'credit_card') + '</label>' +
        '<label>Gateway' + sel('gateway', o.gateways, edit ? (edit.gateway || '') : '') + '</label>' +
        '<label>Service' + sel('module', Object.assign({ '': 'Every service' }, o.modules.reduce(function (a, k) { a[k] = k.charAt(0).toUpperCase() + k.slice(1); return a; }, {})), edit ? (edit.module || '') : '') + '</label>' +
        '<label>Gateway keeps (%)<input name="percent" type="number" step="0.01" min="0" max="10" value="' + esc(edit ? edit.percent : '2') + '"></label>' +
        '<label>Plus fixed (₹)<input name="fixed_amount" type="number" step="0.01" min="0" value="' + esc(edit ? edit.fixed_amount : '0') + '"></label>' +
        '<label>Minimum charge (₹)<input name="min_fee" type="number" step="0.01" min="0" value="' + esc(edit ? edit.min_fee : '0') + '"></label>' +
        '<label>Maximum charge (₹)<input name="max_fee" type="number" step="0.01" min="0" value="' + esc(edit && edit.max_fee ? edit.max_fee : '') + '"></label>' +
        '<label>Active' + sel('is_active', { '1': 'On', '0': 'Off' }, edit ? (edit.is_active ? '1' : '0') : '1') + '</label>' +
        '<label style="grid-column:1/-1">Note<input name="notes" maxlength="190" value="' + esc(edit && edit.notes || '') + '"></label>' +
        '<div style="grid-column:1/-1;display:flex;gap:8px"><button class="pa-btn" type="submit"' + (can ? '' : ' disabled') + '>' + (edit ? 'Save changes' : 'Add rule') + '</button>' + (edit ? '<button class="pa-btn pa-2" type="button" data-cancel>Cancel</button>' : '') + '</div></form>' +
        '<p class="pa-muted" style="margin-top:8px">Never charged: ' + esc(o.never.join(' and ')) + '. The most specific rule wins (service and gateway first).</p></div>' +
        '<div class="pa-card"><h2>Rules</h2><table><thead><tr><th>Who</th><th>Method</th><th>Gateway</th><th>Service</th><th>Gateway keeps</th><th>Min / max</th><th>Status</th><th></th></tr></thead><tbody>' +
        (data.data.length ? data.data.map(function (r) {
          return '<tr data-rule="' + r.id + '"><td>' + esc(o.audiences[r.audience] || r.audience) + '</td><td>' + esc(methodName(r.payment_method)) + '</td><td>' + esc(o.gateways[r.gateway || ''] || r.gateway) + '</td><td>' + esc(r.module || 'Every service') + '</td><td>' + Number(r.percent) + '%' + (Number(r.fixed_amount) > 0 ? ' + ₹' + Number(r.fixed_amount) : '') + '</td><td>' + (Number(r.min_fee) > 0 ? '₹' + Number(r.min_fee) : '–') + ' / ' + (r.max_fee ? '₹' + Number(r.max_fee) : '–') + '</td><td>' + (r.is_active ? '<span class="pa-pill pa-on">On</span>' : '<span class="pa-pill pa-off">Off</span>') + '</td><td style="white-space:nowrap">' + (can ? '<button class="po-btn" data-edit="' + r.id + '">Edit</button> &nbsp; <button class="po-btn" style="color:#be123c" data-del="' + r.id + '">Delete</button>' : '') + '</td></tr>';
        }).join('') : '<tr><td colspan="8" class="pa-muted">No rules yet: no charge is added anywhere.</td></tr>') + '</tbody></table></div>' +
        '<div class="pa-card"><h2>Try it</h2><form data-try class="pa-grid"><label>Fare (₹)<input name="amount" type="number" value="10000"></label><label>Gateway keeps (%)<input name="percent" type="number" step="0.01" value="2"></label><label>Plus fixed (₹)<input name="fixed_amount" type="number" step="0.01" value="0"></label><div style="display:flex;align-items:flex-end"><button class="pa-btn pa-2" type="submit">Work it out</button></div></form><p data-try-out class="pa-muted"></p></div>';
    }
    function reload() { return api().get('/admin/payment-charges').then(function (r) { data = r.data; draw(); }).catch(function (e) { msg(m, false, errText(e)); }); }
    root.addEventListener('change', function (ev) {
      var sw = ev.target.getAttribute && ev.target.getAttribute('data-sw');
      if (!sw) return;
      var body = {}; body[sw] = ev.target.checked;
      api().put('/admin/payment-charges/settings', body).then(function (r) { data.settings = r.data.settings; draw(); msg(m, true, 'Saved.'); }).catch(function (e) { msg(m, false, errText(e)); reload(); });
    });
    root.addEventListener('click', function (ev) {
      var t = ev.target;
      if (t.hasAttribute('data-edit')) { edit = data.data.filter(function (r) { return String(r.id) === t.getAttribute('data-edit'); })[0]; draw(); window.scrollTo(0, 0); }
      if (t.hasAttribute('data-cancel')) { edit = null; draw(); }
      if (t.hasAttribute('data-del')) {
        if (!window.confirm('Delete this rule?')) return;
        api().delete('/admin/payment-charge-rules/' + t.getAttribute('data-del')).then(function () { msg(m, true, 'Deleted.'); reload(); }).catch(function (e) { msg(m, false, errText(e)); });
      }
    });
    root.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var f = ev.target, fd = new FormData(f), body = {};
      fd.forEach(function (v, k) { body[k] = v; });
      if (f.hasAttribute('data-try')) {
        api().post('/admin/payment-charges/preview', body).then(function (r) {
          var p = r.data.data;
          root.querySelector('[data-try-out]').innerHTML = 'Payment charge <b>' + money(p.charge) + '</b>, customer pays <b>' + money(p.customer_pays) + '</b>. The gateway keeps ' + money(p.gateway_keeps) + ' plus ' + money(p.gst_on_it) + ' GST, and you receive <b>' + money(p.you_receive) + '</b>.';
        }).catch(function (e) { msg(m, false, errText(e)); });
        return;
      }
      body.is_active = body.is_active === '1';
      if (body.max_fee === '') body.max_fee = null;
      var req = edit ? api().put('/admin/payment-charge-rules/' + edit.id, body) : api().post('/admin/payment-charge-rules', body);
      req.then(function () { msg(m, true, 'Saved.'); edit = null; reload(); }).catch(function (e) { msg(m, false, errText(e)); });
    });
    reload();
  }

  /* ================================================================ admin: payment offers */
  function mountOffers(root) {
    css();
    root.innerHTML = '<div class="pa" data-pa-offers><h1>Payment offers</h1><p class="pa-muted">Offers shown on the payment page, the way other travel sites show bank, wallet and UPI offers. Paytm, PhonePe and Amazon Pay already come through Razorpay and Cashfree, so nothing extra is needed to take those payments.</p><div class="pa-tabs"><button data-tab="offers" class="on">Offers on the payment page</button><button data-tab="codes">Discount code conditions</button></div><div data-msg></div><div data-body class="pa-muted">Loading…</div></div>';
    var box = root.querySelector('[data-body]'), m = root.querySelector('[data-msg]');
    var data = null, edit = null, tab = 'offers', editCode = null;
    var KIND_HELP = {
      code: 'Our own discount. Create the discount code in Coupons first; it gives the discount. Lock it to a payment method under "Discount code conditions".',
      gateway: 'Create the offer on Razorpay (Offers) or Cashfree (Offers), then paste its id or code here. The gateway checks the card, bank or wallet and takes the discount off on its page.',
      cashback: 'Cashback to the customer\'s FyndMyTrip wallet when the booking is confirmed, only if the gateway shows it was paid the way the offer needs.',
      provider: 'Run by Paytm, PhonePe, Amazon Pay or a bank in their own app. Shown for information; nothing moves on our side.',
    };
    function v(o, k, d) { return o && o[k] != null ? o[k] : d; }
    function drawOffers() {
      var o = data.options, e = edit || {};
      var kind = v(e, 'kind', 'provider');
      return '<div class="pa-card"><h2>' + (edit && edit.id ? 'Edit offer' : 'Add an offer') + '</h2><form data-offer class="pa-grid">' +
        '<label style="grid-column:1/-1">How it is given' + sel('kind', o.kinds, kind, 'data-kind') + '<span class="pa-muted" data-kind-help>' + esc(KIND_HELP[kind]) + '</span></label>' +
        '<label style="grid-column:span 2">Title<input name="title" required maxlength="120" value="' + esc(v(e, 'title', '')) + '" placeholder="Paytm wallet: 5% cashback up to ₹150"></label>' +
        '<label>Code shown<input name="code" maxlength="45" value="' + esc(v(e, 'code', '')) + '" placeholder="PAYTM150"></label>' +
        '<label>Payment method' + sel('payment_method', o.methods, v(e, 'payment_method', 'wallet')) + '</label>' +
        '<label>Wallet or bank<input name="provider" list="po-providers" maxlength="60" value="' + esc(v(e, 'provider', '')) + '" placeholder="paytm, phonepe, HDFC…"><datalist id="po-providers">' + Object.keys(o.providers).map(function (k) { return '<option value="' + k + '">' + esc(o.providers[k]) + '</option>'; }).join('') + '</datalist></label>' +
        '<label>Value type' + sel('value_type', { flat: 'Flat ₹', percentage: 'Percent' }, v(e, 'value_type', 'flat')) + '</label>' +
        '<label>Value<input name="value" type="number" step="0.01" min="0" value="' + esc(v(e, 'value', '0')) + '"></label>' +
        '<label>Up to (₹)<input name="max_reward" type="number" step="0.01" min="0" value="' + esc(v(e, 'max_reward', '')) + '"></label>' +
        '<label>Minimum booking (₹)<input name="min_amount" type="number" step="0.01" min="0" value="' + esc(v(e, 'min_amount', '0')) + '"></label>' +
        '<label>Who' + sel('audience', o.audiences, v(e, 'audience', 'b2c')) + '</label>' +
        '<label>First booking only' + sel('first_booking_only', { '0': 'No', '1': 'Yes' }, v(e, 'first_booking_only', false) ? '1' : '0') + '</label>' +
        '<label>Card networks (comma separated)<input name="card_networks" value="' + esc((v(e, 'card_networks', []) || []).join(', ')) + '" placeholder="Visa, MasterCard"></label>' +
        '<label>Card number starts (comma separated)<input name="bin_prefixes" value="' + esc((v(e, 'bin_prefixes', []) || []).join(', ')) + '" placeholder="438628, 552260"></label>' +
        '<label>Services (comma separated, empty = all)<input name="modules" value="' + esc((v(e, 'modules', []) || []).join(', ')) + '" placeholder="flight, hotel"></label>' +
        '<label>Razorpay offer id<input name="razorpay_offer_id" value="' + esc(v(e, 'razorpay_offer_id', '')) + '" placeholder="offer_…"></label>' +
        '<label>Cashfree offer code<input name="cashfree_offer_code" value="' + esc(v(e, 'cashfree_offer_code', '')) + '"></label>' +
        '<label>Uses in total<input name="max_uses_total" type="number" min="1" value="' + esc(v(e, 'max_uses_total', '')) + '"></label>' +
        '<label>Uses per customer<input name="max_uses_per_user" type="number" min="1" value="' + esc(v(e, 'max_uses_per_user', '')) + '"></label>' +
        '<label>Starts<input name="valid_from" type="date" value="' + esc(String(v(e, 'valid_from', '') || '').slice(0, 10)) + '"></label>' +
        '<label>Ends<input name="valid_to" type="date" value="' + esc(String(v(e, 'valid_to', '') || '').slice(0, 10)) + '"></label>' +
        '<label>Order on the page<input name="priority" type="number" min="1" value="' + esc(v(e, 'priority', '10')) + '"></label>' +
        '<label>Status' + sel('status', { draft: 'Draft', active: 'Active', paused: 'Paused' }, v(e, 'status', 'draft')) + '</label>' +
        '<label style="grid-column:1/-1">Short description<input name="description" maxlength="255" value="' + esc(v(e, 'description', '')) + '"></label>' +
        '<label style="grid-column:1/-1">Terms<textarea name="terms" rows="3">' + esc(v(e, 'terms', '')) + '</textarea></label>' +
        '<div style="grid-column:1/-1;display:flex;gap:8px"><button class="pa-btn" type="submit">' + (edit && edit.id ? 'Save changes' : 'Add offer') + '</button>' + (edit ? '<button class="pa-btn pa-2" type="button" data-cancel>Cancel</button>' : '') + '</div></form>' +
        (data.can_switch_on_money ? '' : '<p class="pa-muted">Only a super admin can switch on an offer that gives money (code, cashback, gateway). Save it as a draft.</p>') + '</div>' +
        '<div class="pa-card"><h2>Offers</h2><table><thead><tr><th>Offer</th><th>How</th><th>Method</th><th>Value</th><th>Used</th><th>Status</th><th></th></tr></thead><tbody>' +
        (data.data.length ? data.data.map(function (x) {
          var used = x.uses || {}; var u = (used.credited ? used.credited.count + ' cashback (' + money(used.credited.total) + ')' : '') + (used.discounted ? (used.credited ? ', ' : '') + used.discounted.count + ' discounts (' + money(used.discounted.total) + ')' : '');
          return '<tr data-offer-row="' + x.id + '"><td><b>' + esc(x.title) + '</b>' + (x.code ? '<br><span class="po-code" style="cursor:default">' + esc(x.code) + '</span>' : '') + '</td><td>' + esc(x.kind) + '</td><td>' + esc((o.methods[x.payment_method] || x.payment_method) + (x.provider ? ' · ' + (o.providers[x.provider] || x.provider) : '')) + '</td><td>' + esc(x.value_text) + '</td><td>' + (u || '–') + '</td><td><span class="pa-pill ' + (x.status === 'active' ? 'pa-on' : x.status === 'draft' ? 'pa-draft' : 'pa-off') + '">' + esc(x.status) + '</span></td><td style="white-space:nowrap"><button class="po-btn" data-edit="' + x.id + '">Edit</button> &nbsp; <button class="po-btn" style="color:#be123c" data-del="' + x.id + '">Delete</button></td></tr>';
        }).join('') : '<tr><td colspan="7" class="pa-muted">No offers yet.</td></tr>') + '</tbody></table></div>';
    }
    function drawCodes() {
      var c = editCode;
      return (c ? '<div class="pa-card"><h2>Conditions for ' + esc(c.code) + '</h2><form data-code class="pa-grid">' +
        '<label style="grid-column:span 2">Title on the payment page<input name="title" maxlength="120" value="' + esc(c.title || '') + '"></label>' +
        '<label>First booking only' + sel('first_booking_only', { '0': 'No', '1': 'Yes' }, c.first_booking_only ? '1' : '0') + '</label>' +
        '<label>Discount up to (₹, for % codes)<input name="max_discount" type="number" min="0" step="0.01" value="' + esc(c.max_discount || '') + '"></label>' +
        '<fieldset style="grid-column:1/-1;border:0;padding:0"><legend style="font-size:12px;font-weight:600;color:#475569">Works only when paying by (none ticked = any method)</legend>' +
        ['credit_card', 'debit_card', 'netbanking', 'wallet', 'upi'].map(function (k) { return '<label style="display:inline-flex;gap:6px;align-items:center;margin-right:14px;font-weight:500"><input style="width:auto" type="checkbox" name="pm" value="' + k + '"' + ((c.payment_methods || []).indexOf(k) >= 0 ? ' checked' : '') + '>' + esc(data.options.methods[k]) + '</label>'; }).join('') + '</fieldset>' +
        '<label style="grid-column:1/-1">Terms<textarea name="terms" rows="3">' + esc(c.terms || '') + '</textarea></label>' +
        '<div style="grid-column:1/-1;display:flex;gap:8px"><button class="pa-btn" type="submit">Save</button><button class="pa-btn pa-2" type="button" data-cancel-code>Cancel</button></div></form></div>' : '') +
        '<div class="pa-card"><h2>Discount codes</h2><p class="pa-muted">Codes are made in Coupons. Here you add what the payment page needs: first booking only, a cap for percentage codes, a payment method lock (for a bank, wallet or UPI code) and the terms.</p><table><thead><tr><th>Code</th><th>Discount</th><th>Conditions</th><th>Status</th><th></th></tr></thead><tbody>' +
        (data.coupons.length ? data.coupons.map(function (x) {
          var cond = [x.first_booking_only ? 'First booking only' : '', x.max_discount ? 'Up to ₹' + Number(x.max_discount) : '', (x.payment_methods || []).length ? 'Only ' + x.payment_methods.map(function (k) { return data.options.methods[k] || k; }).join(' / ') : ''].filter(Boolean).join(' · ');
          return '<tr><td><span class="po-code" style="cursor:default">' + esc(x.code) + '</span></td><td>' + (x.discount_type === 'percentage' ? Number(x.value) + '%' : '₹' + Number(x.value)) + '</td><td>' + esc(cond || 'None') + '</td><td>' + esc(x.status) + '</td><td><button class="po-btn" data-code-edit="' + x.id + '">Edit conditions</button></td></tr>';
        }).join('') : '<tr><td colspan="5" class="pa-muted">No platform codes yet.</td></tr>') + '</tbody></table></div>';
    }
    function draw() { box.className = ''; box.innerHTML = tab === 'offers' ? drawOffers() : drawCodes(); }
    function reload() { return api().get('/admin/payment-offers').then(function (r) { data = r.data; draw(); }).catch(function (e) { msg(m, false, errText(e)); }); }
    function list(s) { return String(s || '').split(',').map(function (x) { return x.trim(); }).filter(Boolean); }
    root.addEventListener('change', function (ev) {
      if (ev.target.hasAttribute('data-kind')) { var h = root.querySelector('[data-kind-help]'); if (h) h.textContent = KIND_HELP[ev.target.value] || ''; }
    });
    root.addEventListener('click', function (ev) {
      var t = ev.target;
      if (t.hasAttribute('data-tab')) { tab = t.getAttribute('data-tab'); Array.prototype.forEach.call(root.querySelectorAll('[data-tab]'), function (b) { b.classList.toggle('on', b === t); }); msg(m, true, ''); draw(); }
      if (t.hasAttribute('data-edit')) { edit = data.data.filter(function (x) { return String(x.id) === t.getAttribute('data-edit'); })[0]; draw(); window.scrollTo(0, 0); }
      if (t.hasAttribute('data-cancel')) { edit = null; draw(); }
      if (t.hasAttribute('data-code-edit')) { editCode = data.coupons.filter(function (x) { return String(x.id) === t.getAttribute('data-code-edit'); })[0]; draw(); window.scrollTo(0, 0); }
      if (t.hasAttribute('data-cancel-code')) { editCode = null; draw(); }
      if (t.hasAttribute('data-del')) {
        if (!window.confirm('Delete this offer?')) return;
        api().delete('/admin/payment-offers/' + t.getAttribute('data-del')).then(function () { msg(m, true, 'Deleted.'); reload(); }).catch(function (e) { msg(m, false, errText(e)); });
      }
    });
    root.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var f = ev.target, fd = new FormData(f), body = {};
      if (f.hasAttribute('data-code')) {
        fd.forEach(function (val, k) { if (k !== 'pm') body[k] = val; });
        body.payment_methods = fd.getAll('pm'); body.first_booking_only = body.first_booking_only === '1'; if (body.max_discount === '') body.max_discount = null;
        api().put('/admin/coupons/' + editCode.id + '/extras', body).then(function () { msg(m, true, 'Saved.'); editCode = null; reload(); }).catch(function (e) { msg(m, false, errText(e)); });
        return;
      }
      fd.forEach(function (val, k) { body[k] = val; });
      body.first_booking_only = body.first_booking_only === '1';
      body.card_networks = list(body.card_networks); body.bin_prefixes = list(body.bin_prefixes); body.modules = list(body.modules).map(function (s) { return s.toLowerCase(); });
      var req = edit && edit.id ? api().put('/admin/payment-offers/' + edit.id, body) : api().post('/admin/payment-offers', body);
      req.then(function () { msg(m, true, 'Saved.'); edit = null; reload(); }).catch(function (e) { msg(m, false, errText(e)); });
    });
    reload();
  }

  window.FMTPayOffers = { mountCharges: mountCharges, mountOffers: mountOffers, _state: state };

  var started = false;
  function start() {
    if (started || !document.body) return;
    started = true;
    new MutationObserver(function () { if (state.methods) schedule(); }).observe(document.body, { childList: true, subtree: true });
  }
  if (hook()) start();
  else {
    var client = window.FMTApi;
    try {
      var desc = Object.getOwnPropertyDescriptor(window, 'FMTApi');
      if (desc && desc.set) {
        // Another layer already watches FMTApi: wait for the client the usual way.
        var tries = 0;
        (function wait() { if (hook()) { start(); return; } if (tries++ < 300) setTimeout(wait, 100); })();
      } else {
        Object.defineProperty(window, 'FMTApi', {
          configurable: true, enumerable: true,
          get: function () { return client; },
          set: function (v) { client = v; try { if (hook()) start(); } catch (e) { /* never break the portal */ } },
        });
      }
    } catch (e) {
      var n = 0;
      (function wait2() { if (hook()) { start(); return; } if (n++ < 300) setTimeout(wait2, 100); })();
    }
  }
  // Another layer may take over the FMTApi setter after us: keep looking for the client as well.
  (function poll(n) { if (hook()) { start(); return; } if (n < 600) setTimeout(function () { poll(n + 1); }, 100); })(0);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
