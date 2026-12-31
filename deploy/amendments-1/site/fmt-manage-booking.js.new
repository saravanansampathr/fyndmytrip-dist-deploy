/*
 * FyndMyTrip website: Find my booking (page /manage-booking), for people who
 * booked as a guest and so have no "My trips".
 * Built into frontend/fmt-manage-booking.js by tools/manage-booking/patch_manage_booking.py.
 * API: ManageBookingController + MyBookingCancellationController, through window.FMTApi.
 *
 *  1. Booking ID + email  -> POST /manage-booking/request (we email a one-time link)
 *  2. /manage-booking?t=… -> POST /manage-booking/open (link -> guest session for that booking)
 *  3. The booking: GET /manage-booking/{id}; ticket and invoice PDFs; cancellation
 *     charges (GET /my-bookings/{id}/cancellation-quote) and cancel (POST …/cancel).
 * The guest session is kept in this tab only (sessionStorage).
 *
 *   FMTManageBooking.mount(el)
 */
(function () {
  'use strict';
  if (window.FMTManageBooking) return;

  var KEY = 'fmt:manage-booking';
  var STATUS = {
    held: 'Waiting for payment', confirmed: 'Confirmed', ticketed: 'Confirmed',
    cancelled: 'Cancelled', refund_processing: 'Cancelled, refund in progress', refunded: 'Cancelled and refunded',
    failed: 'Not completed',
  };

  var CSS = '' +
    '.fmt-mb{max-width:640px;margin:0 auto;padding:8px 0 32px;color:#1e1b4b}' +
    '.fmt-mb-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:24px;box-shadow:0 1px 2px rgba(15,23,42,.05);margin-bottom:16px}' +
    '.fmt-mb h1{font-size:24px;font-weight:700;margin:0 0 4px}' +
    '.fmt-mb h2{font-size:16px;font-weight:700;margin:0 0 12px}' +
    '.fmt-mb p{margin:0 0 12px;color:#475569;font-size:14px;line-height:1.5}' +
    '.fmt-mb label{display:block;font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#64748b;margin:12px 0 4px}' +
    '.fmt-mb input{width:100%;box-sizing:border-box;border:1px solid #cbd5e1;border-radius:10px;padding:10px 12px;font-size:15px}' +
    '.fmt-mb input:focus{outline:2px solid #ff234f33;border-color:#ff234f}' +
    '.fmt-mb-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;border:0;border-radius:10px;padding:10px 16px;font-size:14px;font-weight:600;cursor:pointer;background:#ff234f;color:#fff;margin:12px 8px 0 0}' +
    '.fmt-mb-btn[disabled]{opacity:.6;cursor:default}' +
    '.fmt-mb-btn.sec{background:#fff;color:#1e1b4b;border:1px solid #cbd5e1}' +
    '.fmt-mb-btn.danger{background:#b91c1c}' +
    '.fmt-mb-note{border-radius:10px;padding:10px 12px;font-size:14px;margin-top:12px}' +
    '.fmt-mb-note.ok{background:#ecfdf5;color:#065f46}.fmt-mb-note.err{background:#fef2f2;color:#991b1b}.fmt-mb-note.info{background:#f1f5f9;color:#334155}' +
    '.fmt-mb-grid{display:grid;grid-template-columns:140px 1fr;gap:6px 12px;font-size:14px}' +
    '.fmt-mb-grid dt{color:#64748b}.fmt-mb-grid dd{margin:0;font-weight:600}' +
    '.fmt-mb-code{font-family:ui-monospace,monospace;font-size:18px;font-weight:700;letter-spacing:.04em}' +
    '.fmt-mb-check{display:flex;align-items:center;gap:8px;font-size:14px;padding:6px 0;min-height:32px}' +
    '@media(max-width:520px){.fmt-mb-card{padding:18px}.fmt-mb-grid{grid-template-columns:1fr}.fmt-mb-grid dd{margin-bottom:6px}}';

  function h(tag, attrs, kids) {
    var e = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') e.textContent = attrs[k];
      else if (k === 'onclick' || k === 'onsubmit') e[k] = attrs[k];
      else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) e.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return e;
  }
  function api() { return window.FMTApi; }
  function errText(e, fallback) {
    var d = e && e.response && e.response.data;
    if (d && d.errors) { var k = Object.keys(d.errors)[0]; if (k) return d.errors[k][0]; }
    return (d && d.message) || fallback;
  }
  function money(cur, v) {
    var n = Number(v || 0);
    return (cur === 'INR' || !cur ? '₹' : cur + ' ') + n.toLocaleString('en-IN', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 });
  }
  function niceDate(d) {
    if (!d) return '';
    var t = new Date(d + 'T00:00:00');
    return isNaN(t) ? d : t.toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
  }
  function readSession() { try { return JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (e) { return null; } }
  function writeSession(v) { try { v ? sessionStorage.setItem(KEY, JSON.stringify(v)) : sessionStorage.removeItem(KEY); } catch (e) { /* private mode */ } }
  function auth(s) { return { headers: { Authorization: 'Bearer ' + s.token } }; }

  function mount(root) {
    if (!document.getElementById('fmt-mb-css')) document.head.appendChild(h('style', { id: 'fmt-mb-css', text: CSS }));
    root.innerHTML = '';
    var wrap = h('div', { class: 'fmt-mb', 'data-testid': 'manage-booking' });
    root.appendChild(wrap);

    var q = new URLSearchParams(location.search);
    var linkToken = q.get('t');
    if (linkToken) {
      // Keep the one-time token out of the address bar and the history.
      q.delete('t');
      history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : ''));
      wrap.appendChild(h('div', { class: 'fmt-mb-card' }, [h('p', { text: 'Opening your booking…' })]));
      api().post('/manage-booking/open', { token: linkToken }).then(function (r) {
        var s = { token: r.data.token, id: r.data.booking.id };
        writeSession(s);
        showBooking(wrap, s, r.data.booking);
      }).catch(function (e) {
        showForm(wrap, q.get('booking') || '', errText(e, 'This link has expired or was already used. Ask for a new one below.'));
      });
      return;
    }

    var s = readSession();
    if (s && s.token && s.id) return loadBooking(wrap, s);
    showForm(wrap, q.get('booking') || '');
  }

  function showForm(wrap, code, error) {
    wrap.innerHTML = '';
    var idIn = h('input', { id: 'fmt-mb-code', name: 'booking', autocomplete: 'off', placeholder: 'e.g. FMTFL26122601', value: code, required: 'required', 'data-testid': 'mb-booking' });
    var emIn = h('input', { id: 'fmt-mb-email', name: 'email', type: 'email', autocomplete: 'email', placeholder: 'you@example.com', required: 'required', 'data-testid': 'mb-email' });
    var btn = h('button', { class: 'fmt-mb-btn', type: 'submit', 'data-testid': 'mb-send' }, ['Email me a link']);
    var out = h('div', {});
    if (error) out.appendChild(h('div', { class: 'fmt-mb-note err', role: 'alert', text: error }));
    var form = h('form', {
      onsubmit: function (ev) {
        ev.preventDefault();
        btn.disabled = true; btn.textContent = 'Sending…'; out.innerHTML = '';
        api().post('/manage-booking/request', { booking: idIn.value.trim(), email: emIn.value.trim() }).then(function (r) {
          out.appendChild(h('div', { class: 'fmt-mb-note ok', role: 'status', 'data-testid': 'mb-sent', text: r.data.message }));
        }).catch(function (e) {
          out.appendChild(h('div', { class: 'fmt-mb-note err', role: 'alert', text: errText(e, 'We could not send the link just now. Please try again.') }));
        }).then(function () { btn.disabled = false; btn.textContent = 'Email me a link'; });
      },
    }, [
      h('label', { for: 'fmt-mb-code', text: 'Booking ID' }), idIn,
      h('label', { for: 'fmt-mb-email', text: 'Email used for the booking' }), emIn,
      btn, out,
    ]);
    wrap.appendChild(h('div', { class: 'fmt-mb-card' }, [
      h('h1', { text: 'Find my booking' }),
      h('p', { text: 'Booked as a guest? Enter your booking ID and the email you booked with. We will email you a link to see the booking, download your ticket and invoice, or cancel it.' }),
      form,
    ]));
    wrap.appendChild(h('div', { class: 'fmt-mb-card' }, [
      h('p', {}, ['Booked from an account? ', h('a', { href: '/login?redirect=%2Fmy-bookings', text: 'Sign in to My trips' }), '.']),
      h('p', { text: 'Your booking ID is in the confirmation email and text message, for example FMTFL26122601.' }),
    ]));
  }

  function loadBooking(wrap, s, notice) {
    wrap.innerHTML = '';
    wrap.appendChild(h('div', { class: 'fmt-mb-card' }, [h('p', { text: 'Loading your booking…' })]));
    api().get('/manage-booking/' + s.id, auth(s)).then(function (r) {
      showBooking(wrap, s, r.data.data);
      var c = notice && wrap.querySelector('[data-testid="mb-cancel-card"]');
      if (c) alertBox(c, notice, 'ok');
    }).catch(function () {
      writeSession(null);
      showForm(wrap, '', 'Your session for this booking has ended. Ask for a new link below.');
    });
  }

  function download(s, path, name, btn) {
    var label = btn.textContent;
    btn.disabled = true; btn.textContent = 'Opening…';
    api().get('/' + path, Object.assign({ responseType: 'blob' }, auth(s))).then(function (r) {
      var url = URL.createObjectURL(r.data);
      var a = h('a', { href: url, download: name });
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 30000);
    }).catch(function () {
      alertBox(btn.parentNode, 'This document is not ready yet. Please try again in a few minutes or contact support.');
    }).then(function () { btn.disabled = false; btn.textContent = label; });
  }

  function alertBox(parent, text, kind) {
    var old = parent.querySelector('.fmt-mb-note');
    if (old) old.remove();
    parent.appendChild(h('div', { class: 'fmt-mb-note ' + (kind || 'err'), role: kind === 'ok' ? 'status' : 'alert', text: text }));
  }

  function showBooking(wrap, s, b) {
    wrap.innerHTML = '';
    var rows = [
      ['Booking ID', h('span', { class: 'fmt-mb-code', text: b.booking_code })],
      ['Service', b.service], ['Trip', b.trip], ['Travel date', niceDate(b.travel_date)],
      ['Lead traveller', b.lead_traveller], ['Status', STATUS[b.status] || b.status],
      ['Amount', money(b.currency, b.total_amount)], ['Contact email', b.contact_email],
    ].filter(function (r) { return r[1]; });
    var dl = h('dl', { class: 'fmt-mb-grid' });
    rows.forEach(function (r) { dl.appendChild(h('dt', { text: r[0] })); dl.appendChild(h('dd', {}, [r[1]])); });

    var docs = h('div', {});
    if (b.ticket_path) {
      var tb = h('button', { class: 'fmt-mb-btn', type: 'button', 'data-testid': 'mb-ticket' }, [b.module === 'hotel' ? 'Download voucher' : 'Download e-ticket']);
      tb.onclick = function () { download(s, b.ticket_path, b.booking_code + (b.module === 'hotel' ? '-voucher.pdf' : '-ticket.pdf'), tb); };
      docs.appendChild(tb);
    }
    if (b.invoice_path) {
      var ib = h('button', { class: 'fmt-mb-btn sec', type: 'button', 'data-testid': 'mb-invoice' }, ['Download invoice']);
      ib.onclick = function () { download(s, b.invoice_path, b.booking_code + '-invoice.pdf', ib); };
      docs.appendChild(ib);
    }

    wrap.appendChild(h('div', { class: 'fmt-mb-card' }, [h('h1', { text: 'Your booking' }), dl, docs]));

    var cancelCard = h('div', { class: 'fmt-mb-card', 'data-testid': 'mb-cancel-card' }, [h('h2', { text: 'Cancel this booking' })]);
    if (!b.can_cancel) {
      cancelCard.appendChild(h('p', { text: ['cancelled', 'refund_processing', 'refunded'].indexOf(b.status) >= 0
        ? 'This booking is already cancelled.'
        : 'This booking can no longer be cancelled online. Please contact support and our team will help.' }));
    } else {
      var qb = h('button', { class: 'fmt-mb-btn sec', type: 'button', 'data-testid': 'mb-quote' }, ['See cancellation charges']);
      qb.onclick = function () {
        qb.disabled = true; qb.textContent = 'Checking…';
        api().get('/my-bookings/' + b.id + '/cancellation-quote', auth(s)).then(function (r) {
          showQuote(cancelCard, s, b, r.data.data, wrap);
          qb.remove();
        }).catch(function (e) {
          qb.disabled = false; qb.textContent = 'See cancellation charges';
          alertBox(cancelCard, errText(e, 'We could not work out the charges just now. Please try again.'));
        });
      };
      cancelCard.appendChild(h('p', { text: 'See what you get back before you decide. Nothing is cancelled until you confirm.' }));
      cancelCard.appendChild(qb);
    }
    wrap.appendChild(cancelCard);
    var paxCard = travellersCard(wrap, s, b);
    if (paxCard) wrap.appendChild(paxCard);
    if (['held', 'confirmed', 'ticketed'].indexOf(b.status) >= 0) wrap.appendChild(changesCard(wrap, s, b));
    wrap.appendChild(h('p', {}, [h('a', { href: '#', 'data-testid': 'mb-done', onclick: function (ev) { ev.preventDefault(); writeSession(null); showForm(wrap, ''); }, text: 'Finished? Close this booking on this device' })]));
  }

  // Ask for a change (31 Dec 2026): date change, name fix, baggage, meals and more.
  // We send it to the airline or supplier and show the guest their charges to accept
  // or decline here; nothing changes before that.
  function changesCard(wrap, s, b) {
    var card = h('div', { class: 'fmt-mb-card', 'data-testid': 'mb-changes' }, [h('h2', { text: 'Ask for a change' })]);
    var body = h('div', {}, [h('p', { text: 'Loading…' })]);
    card.appendChild(body);
    api().get('/my-bookings/' + b.id + '/amendments', auth(s)).then(function (r) {
      var d = r.data.data;
      body.innerHTML = '';
      (d.requests || []).forEach(function (a) { body.appendChild(changeRow(wrap, s, a)); });
      if (!d.enabled) { body.appendChild(h('p', { text: 'Online changes are switched off. Please contact support.' })); return; }
      var types = (d.options.types || []).filter(function (t) { return t.type !== 'cancellation'; });
      if (!types.length) return;
      var sel = h('select', { 'data-testid': 'mb-change-type' }, [h('option', { value: '', text: 'Choose what to change' })].concat(types.map(function (t) { return h('option', { value: t.type, text: t.label }); })));
      var help = h('p', { text: '' });
      var date = h('input', { type: 'date', style: 'display:none', 'aria-label': 'New date' });
      var detail = h('textarea', { rows: '2', maxlength: '1000', placeholder: 'Tell us exactly what you need (for example 15 kg extra baggage, or the correct spelling of a name)' });
      var people = [];
      var pbox = h('div', {});
      (d.options.travellers || []).filter(function (t) { return !t.cancelled; }).forEach(function (t) {
        var box = h('input', { type: 'checkbox', value: String(t.id) });
        people.push(box);
        pbox.appendChild(h('label', { class: 'fmt-mb-check' }, [box, ' ' + t.name]));
      });
      sel.onchange = function () {
        var t = types.filter(function (x) { return x.type === sel.value; })[0];
        help.textContent = t ? t.help + ' Nothing changes or is charged until you accept the charges.' : '';
        date.style.display = sel.value === 'date_change' ? '' : 'none';
      };
      var go = h('button', { class: 'fmt-mb-btn', type: 'button', 'data-testid': 'mb-change-send' }, ['Send request']);
      go.onclick = function () {
        if (!sel.value) { alertBox(card, 'Choose what you would like to change.'); return; }
        var ids = people.filter(function (x) { return x.checked; }).map(function (x) { return Number(x.value); });
        var text = detail.value.trim(), details = {};
        if (sel.value === 'date_change') details = { new_date: date.value };
        if (['add_baggage', 'add_meal', 'add_seat', 'special_service'].indexOf(sel.value) >= 0) details = { add_on: text };
        if (sel.value === 'name_correction') {
          // The guest writes the corrected name; staff check it against the passport.
          details = { corrected_names: ids.map(function (id) { var parts = text.split(/\s+/); return { passenger_id: id, first_name: parts.shift() || '', last_name: parts.join(' ') }; }) };
        }
        go.disabled = true; go.textContent = 'Sending…';
        api().post('/my-bookings/' + b.id + '/amendments', { type: sel.value, passenger_ids: ids, details: details, reason: text || undefined }, auth(s)).then(function (r2) {
          loadBooking(wrap, s, r2.data.message);
        }).catch(function (e) {
          go.disabled = false; go.textContent = 'Send request';
          alertBox(card, errText(e, 'We could not send this just now. Please contact support.'));
        });
      };
      body.appendChild(sel); body.appendChild(help); body.appendChild(date);
      if (people.length > 1) { body.appendChild(h('p', { text: 'Which travellers? (leave empty for everyone)' })); body.appendChild(pbox); }
      body.appendChild(detail); body.appendChild(go);
    }).catch(function () { body.innerHTML = ''; body.appendChild(h('p', { text: 'Changes can be asked for once this page reloads.' })); });
    return card;
  }

  function changeRow(wrap, s, a) {
    var row = h('div', { class: 'fmt-mb-grid', 'data-testid': 'mb-change-' + a.reference }, []);
    row.appendChild(h('p', { text: a.type_label + ' (' + a.reference + '): ' + a.status_label }));
    var q = a.quote;
    if (q && parseFloat(q.you_get_back) > 0) row.appendChild(h('p', { text: 'You get back ' + money(a.currency, q.you_get_back) }));
    if (q && parseFloat(q.you_pay) > 0) row.appendChild(h('p', { text: 'You pay ' + money(a.currency, q.you_pay) + (parseFloat(q.airline_or_supplier_charges) > 0 ? ' (airline charges ' + money(a.currency, q.airline_or_supplier_charges) + ')' : '') }));
    if (a.closed_reason) row.appendChild(h('p', { text: a.closed_reason }));
    var act = function (path, body, label) {
      api().post('/amendments/' + a.reference + '/' + path, body, auth(s)).then(function (r) { loadBooking(wrap, s, r.data.message); })
        .catch(function (e) { alertBox(row, errText(e, 'We could not do that just now.')); });
    };
    if (a.can_decide) {
      var yes = h('button', { class: 'fmt-mb-btn', type: 'button', 'data-testid': 'mb-change-accept' }, ['Accept']);
      yes.onclick = function () { yes.disabled = true; act('decide', { accept: true }); };
      var no = h('button', { class: 'fmt-mb-btn sec', type: 'button' }, ['Decline']);
      no.onclick = function () { no.disabled = true; act('decide', { accept: false }); };
      row.appendChild(yes); row.appendChild(no);
    } else if (a.can_withdraw) {
      var wd = h('button', { class: 'fmt-mb-btn sec', type: 'button' }, ['Withdraw']);
      wd.onclick = function () { wd.disabled = true; act('withdraw', {}); };
      row.appendChild(wd);
    }
    return row;
  }

  // Cancel some travellers (Dec 30 2026): flights and buses. The guest ticks who,
  // sees an estimate, and our team confirms the final refund with the supplier.
  function travellersCard(wrap, s, b) {
    var list = b.travellers || [];
    var marked = list.filter(function (t) { return t.cancelled || t.cancel_requested; });
    if (!b.can_cancel_travellers && !marked.length) return null;
    var card = h('div', { class: 'fmt-mb-card', 'data-testid': 'mb-pax-card' }, [h('h2', { text: 'Cancel some travellers' })]);
    marked.forEach(function (t) {
      card.appendChild(h('p', { text: t.name + (t.cancelled ? ': cancelled' : ': cancellation asked, our team is confirming the refund') }));
    });
    if (!b.can_cancel_travellers) return card;
    card.appendChild(h('p', { text: 'The others keep their seats. At least one adult has to stay on the booking.' }));
    var picks = [];
    list.filter(function (t) { return !t.cancelled && !t.cancel_requested; }).forEach(function (t) {
      var box = h('input', { type: 'checkbox', value: String(t.id), 'data-testid': 'mb-pax-' + t.id });
      picks.push(box);
      card.appendChild(h('label', { class: 'fmt-mb-check' }, [box, ' ' + t.name + (t.type && t.type !== 'adult' ? ' (' + t.type + ')' : '')]));
    });
    var chosen = function () { return picks.filter(function (x) { return x.checked; }).map(function (x) { return Number(x.value); }); };
    var out = h('div', {});
    var est = h('button', { class: 'fmt-mb-btn sec', type: 'button', 'data-testid': 'mb-pax-quote' }, ['See refund estimate']);
    est.onclick = function () {
      var ids = chosen();
      out.innerHTML = '';
      if (!ids.length) { alertBox(card, 'Choose at least one traveller.'); return; }
      est.disabled = true;
      api().get('/my-bookings/' + b.id + '/travellers/cancel-quote', Object.assign({ params: { passenger_ids: ids } }, auth(s))).then(function (r) {
        var q = r.data.data, dl = h('dl', { class: 'fmt-mb-grid' });
        dl.appendChild(h('dt', { text: 'Estimated refund' })); dl.appendChild(h('dd', { 'data-testid': 'mb-pax-estimate', text: money(q.currency, q.estimate_amount) }));
        if (q.band_label) { dl.appendChild(h('dt', { text: 'Policy' })); dl.appendChild(h('dd', { text: q.band_label })); }
        out.appendChild(dl);
        out.appendChild(h('p', { text: q.note + ' The refund goes back to the card, UPI or bank account you paid with.' }));
        var go = h('button', { class: 'fmt-mb-btn danger', type: 'button', 'data-testid': 'mb-pax-cancel' }, ['Cancel these travellers']);
        go.onclick = function () {
          go.disabled = true; go.textContent = 'Sending…';
          api().post('/my-bookings/' + b.id + '/travellers/cancel', { passenger_ids: ids, reason: 'Asked by the guest from Find my booking' }, auth(s)).then(function (r2) {
            loadBooking(wrap, s, r2.data.message);
          }).catch(function (e) {
            go.disabled = false; go.textContent = 'Cancel these travellers';
            alertBox(card, errText(e, 'We could not send this just now. Please contact support.'));
          });
        };
        out.appendChild(go);
      }).catch(function (e) {
        alertBox(card, errText(e, 'We could not work out the refund just now. Please try again.'));
      }).then(function () { est.disabled = false; });
    };
    card.appendChild(est);
    card.appendChild(out);
    return card;
  }

  function showQuote(card, s, b, qt, wrap) {
    if (!qt.cancellable) {
      card.appendChild(h('p', { text: qt.reason || 'This booking can no longer be cancelled online.' }));
      return;
    }
    var lines = h('dl', { class: 'fmt-mb-grid' });
    function row(k, v) { lines.appendChild(h('dt', { text: k })); lines.appendChild(h('dd', { text: v })); }
    if (qt.paid) {
      row('You get back', money(qt.currency, qt.refund_amount));
      row('Cancellation charges', money(qt.currency, qt.fee_amount));
      if (qt.band_label) row('Policy', qt.band_label);
    } else {
      row('Charges', 'None: this booking was not paid.');
    }
    card.appendChild(lines);
    if (qt.paid && Number(qt.refund_amount) > 0) {
      card.appendChild(h('p', { text: 'The refund goes back to the card, UPI or bank account you paid with.' }));
    }
    var yes = h('button', { class: 'fmt-mb-btn danger', type: 'button', 'data-testid': 'mb-cancel' }, ['Yes, cancel this booking']);
    yes.onclick = function () {
      yes.disabled = true; yes.textContent = 'Cancelling…';
      api().post('/my-bookings/' + b.id + '/cancel', { reason: 'Cancelled by the guest from Find my booking' }, auth(s)).then(function (r) {
        loadBooking(wrap, s, r.data.message);
      }).catch(function (e) {
        yes.disabled = false; yes.textContent = 'Yes, cancel this booking';
        alertBox(card, errText(e, 'We could not cancel this booking just now. Please contact support.'));
      });
    };
    card.appendChild(yes);
  }

  window.FMTManageBooking = { mount: mount };
})();
