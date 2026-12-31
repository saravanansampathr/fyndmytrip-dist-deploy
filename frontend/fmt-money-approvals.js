/*
 * FyndMyTrip portal: Money approvals (page /money-approvals, FyndMyTrip logins).
 * Built into frontend/fmt-money-approvals.js by tools/money-approvals/patch_money_approvals.py.
 *
 * With "Money needs two approvals" on (Admin settings → security group,
 * two_step_money_approval), a staff login's deposit approvals, credit limits,
 * loyalty points, refunds and settlement payouts are stored instead of done.
 * This page lists them: a login with "Check money requests" (money.check)
 * checks, then a super admin approves, and only then the money moves.
 * The rules live in the API (MoneyApprovalService); this page only shows
 * the buttons the API says you may use.
 *
 * It also shows a notice whenever any screen gets the API's 202
 * "sent for approval" answer, so a staff member never thinks a refund or
 * deposit went through when it is waiting, and it opens Login security when
 * the API says this login must set up two-factor first.
 *
 * Profile page: an admin or agent login that changes its email or mobile
 * number must also give its current password (AuthController::updateProfile).
 * The compiled profile form doesn't have that box, so when the API asks for
 * it, askPassword() shows one and the save is sent again with it.
 *
 *   FMTMoneyApprovals.mount(el)
 */
(function () {
  'use strict';
  if (window.FMTMoneyApprovals) return;

  var STATUS = {
    pending_check: ['Waiting for a check', '#fffbeb', '#92400e'],
    pending_final: ['Waiting for super admin', '#eff6ff', '#1d4ed8'],
    approved: ['Approved and done', '#ecfdf5', '#047857'],
    rejected: ['Turned down', '#f1f5f9', '#475569'],
    failed: ['Could not be done', '#fff1f2', '#be123c'],
  };
  var FILTERS = [['open', 'Waiting'], ['approved', 'Approved'], ['rejected', 'Turned down'], ['failed', 'Failed'], ['all', 'All']];

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function when(iso) { return iso ? new Date(iso).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }) : ''; }
  function who(p) { return p ? esc(p.name || p.email) : ''; }
  function money(a, cur, kind) {
    if (kind === 'loyalty_points') return esc(a) + ' points';
    var n = Number(a);
    return esc((cur || 'INR') === 'INR' ? '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 2 }) : (cur + ' ' + n));
  }
  function errText(e) {
    var d = e && e.response && e.response.data;
    return (d && (d.message || (d.errors && Object.values(d.errors)[0]))) || 'Something went wrong. Try again.';
  }

  // ---- Notice for any 202 "sent for approval" answer ---------------------
  function notice(text) {
    var n = document.getElementById('fmt-ma-notice');
    if (!n) {
      n = document.createElement('div');
      n.id = 'fmt-ma-notice';
      n.setAttribute('role', 'status');
      n.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:9999;max-width:560px;padding:14px 18px;border-radius:14px;background:#1d4ed8;color:#fff;font-size:14px;box-shadow:0 10px 30px rgba(0,0,0,.2)';
      document.body.appendChild(n);
    }
    n.innerHTML = esc(text) + ' <a href="/money-approvals" style="color:#fff;text-decoration:underline;font-weight:600;margin-left:6px">Open Money approvals</a>';
    clearTimeout(n._t);
    n._t = setTimeout(function () { n.remove(); }, 9000);
  }
  function hook() {
    if (!window.FMTApi || window.FMTApi._fmtMoneyHook) return !!window.FMTApi;
    window.FMTApi._fmtMoneyHook = true;
    window.FMTApi.interceptors.response.use(function (r) {
      if (r && r.status === 202 && r.data && r.data.approval_required) notice(r.data.message || 'Sent for approval. Nothing has changed yet.');
      return r;
    }, function (e) {
      // Two-factor is compulsory for this login's role and not set up yet
      // (EnforceTwoFactorSetup): open Login security instead of leaving the
      // page full of errors. Applies to every portal page, not only this one.
      var d = e && e.response && e.response.data;
      if (e && e.response && e.response.status === 403 && d && d.two_factor_setup_required && location.pathname !== '/account-security') {
        location.assign('/account-security');
      }
      if (needsPassword(e)) return askPassword(e.config, ((e.response.data.errors || {}).current_password || [])[0]);
      return Promise.reject(e);
    });
    return true;
  }
  // A profile save that changes email or mobile came back asking for the
  // current password (and wasn't already a retry with one).
  function needsPassword(e) {
    var c = e && e.config, r = e && e.response;
    if (!c || !r || r.status !== 422 || !/\/auth\/profile$/.test(c.url || '')) return false;
    var body = typeof c.data === 'string' ? JSON.parse(c.data || '{}') : (c.data || {});
    return !!(r.data && r.data.errors && r.data.errors.current_password) && !body.current_password;
  }
  // Travellers may confirm with a code sent to the email or mobile already on
  // the account instead (many sign in with codes and have no password).
  function askPassword(config, firstError) {
    var traveller = /code we send/i.test(firstError || '');
    return new Promise(function (resolve, reject) {
      var wrap = document.createElement('div');
      wrap.setAttribute('role', 'dialog');
      wrap.setAttribute('aria-modal', 'true');
      wrap.setAttribute('aria-labelledby', 'fmt-pw-title');
      wrap.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(15,23,42,.45);display:flex;align-items:center;justify-content:center;padding:16px';
      wrap.innerHTML = '<form class="w-full max-w-sm rounded-2xl bg-white p-5 shadow-xl">' +
        '<h2 id="fmt-pw-title" class="text-base font-semibold text-slate-900">Confirm it\'s you</h2>' +
        '<p class="mt-1 text-sm text-slate-600">' + (traveller ? 'Enter your current password, or a code we send to the email or mobile already on your account.' : 'Enter your current password to change your email or mobile number.') + '</p>' +
        '<label class="mt-4 block text-sm font-medium text-slate-700" for="fmt-pw">' + (traveller ? 'Current password or code' : 'Current password') + '</label>' +
        '<input id="fmt-pw" type="password" autocomplete="current-password" required class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">' +
        (traveller ? '<button type="button" data-code class="mt-2 text-sm font-medium text-sky-700 underline">Send me a code instead</button><p data-sent class="mt-1 hidden text-sm text-emerald-700"></p>' : '') +
        '<p data-err class="mt-2 hidden text-sm text-rose-600"></p>' +
        '<div class="mt-4 flex justify-end gap-2">' +
        '<button type="button" data-cancel class="rounded-lg px-3 py-2 text-sm text-slate-700">Cancel</button>' +
        '<button type="submit" class="rounded-lg bg-slate-900 px-3 py-2 text-sm font-medium text-white">Save</button></div></form>';
      document.body.appendChild(wrap);
      var form = wrap.querySelector('form'), input = wrap.querySelector('input'), err = wrap.querySelector('[data-err]');
      input.focus();
      function close() { wrap.remove(); }
      var codeBtn = wrap.querySelector('[data-code]'), sent = wrap.querySelector('[data-sent]');
      if (codeBtn) codeBtn.addEventListener('click', function () {
        codeBtn.disabled = true;
        window.FMTApi.post('/auth/profile/contact-code').then(function (r) {
          sent.textContent = (r.data && r.data.message) || 'Code sent.';
          sent.classList.remove('hidden'); err.classList.add('hidden');
          input.type = 'text'; input.setAttribute('inputmode', 'numeric'); input.setAttribute('autocomplete', 'one-time-code'); input.value = ''; input.focus();
          setTimeout(function () { codeBtn.disabled = false; }, ((r.data && r.data.resend_after) || 60) * 1000);
        }, function (e3) {
          codeBtn.disabled = false;
          err.textContent = errText(e3); err.classList.remove('hidden');
        });
      });
      wrap.querySelector('[data-cancel]').addEventListener('click', function () {
        close();
        reject({ response: { status: 422, data: { message: 'Email and mobile were not changed.' } }, config: config });
      });
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var body = typeof config.data === 'string' ? JSON.parse(config.data || '{}') : Object.assign({}, config.data);
        body.current_password = input.value;
        if (traveller && /^\d{6}$/.test(input.value.trim())) body.contact_code = input.value.trim();
        window.FMTApi.request(Object.assign({}, config, { data: body })).then(function (r) { close(); resolve(r); }, function (e2) {
          var m = e2 && e2.response && e2.response.data;
          err.textContent = (m && m.errors && m.errors.current_password && m.errors.current_password[0]) || errText(e2);
          err.classList.remove('hidden');
          input.value = ''; input.focus();
        });
      });
    });
  }
  if (!hook()) { var tries = 0; var iv = setInterval(function () { if (hook() || ++tries > 40) clearInterval(iv); }, 250); }

  // ---- The page -----------------------------------------------------------
  function row(a, you) {
    var s = STATUS[a.status] || [a.status, '#f1f5f9', '#475569'];
    var mine = you.id === (a.requested_by && a.requested_by.id);
    var btns = '';
    if (a.status === 'pending_check' && you.can_check && !mine) btns += '<button data-ma="check" data-id="' + a.id + '" class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-semibold text-white">Mark as checked</button>';
    if (a.status === 'pending_final' && you.can_approve && !mine && you.id !== (a.checked_by && a.checked_by.id)) btns += '<button data-ma="approve" data-id="' + a.id + '" class="rounded-lg px-3 py-1.5 text-sm font-semibold text-white" style="background:#047857">Approve and do it</button>';
    if ((a.status === 'pending_check' || a.status === 'pending_final') && (you.can_check || you.can_approve || mine)) btns += '<button data-ma="reject" data-id="' + a.id + '" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700">Turn down</button>';
    var steps = '<li>Asked by ' + who(a.requested_by) + ' · ' + when(a.requested_at) + (a.request_note ? ' · “' + esc(a.request_note) + '”' : '') + '</li>' +
      (a.checked_by ? '<li>Checked by ' + who(a.checked_by) + ' · ' + when(a.checked_at) + (a.check_note ? ' · “' + esc(a.check_note) + '”' : '') + '</li>' : '') +
      (a.approved_by ? '<li>' + (a.status === 'failed' ? 'Tried by ' : 'Approved by ') + who(a.approved_by) + ' · ' + when(a.approved_at) + (a.approval_note ? ' · “' + esc(a.approval_note) + '”' : '') + '</li>' : '') +
      (a.rejected_by ? '<li>Turned down by ' + who(a.rejected_by) + ' · ' + when(a.rejected_at) + ' · “' + esc(a.rejection_reason) + '”</li>' : '') +
      (a.result ? '<li>' + esc(a.result) + '</li>' : '');
    return '<li class="px-4 py-4" data-ma-row="' + a.id + '" data-ma-status="' + esc(a.status) + '">' +
      '<div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between"><div>' +
      '<p class="font-semibold text-slate-900">#' + a.id + ' ' + esc(a.kind_label) + ' <span class="ml-1 rounded-full px-2 py-0.5 text-xs font-semibold" style="background:' + s[1] + ';color:' + s[2] + '">' + s[0] + '</span></p>' +
      '<p class="text-sm text-slate-700">' + esc(a.summary) + '</p>' +
      '<p class="text-lg font-bold text-slate-900">' + money(a.amount, a.currency, a.kind) + '</p>' +
      '<ul class="mt-1 space-y-0.5 text-xs text-slate-500">' + steps + '</ul></div>' +
      (btns ? '<div class="flex shrink-0 flex-wrap gap-2">' + btns + '</div>' : '') + '</div></li>';
  }

  function render(el, data, meta, state) {
    var you = meta.you || {};
    var html = '<div class="space-y-5" data-testid="money-approvals">' +
      '<div class="flex flex-wrap items-center justify-between gap-2"><h1 class="text-2xl font-bold text-slate-900">Money approvals</h1>' +
      '<div class="flex flex-wrap gap-1">' + FILTERS.map(function (f) {
        return '<button data-ma-filter="' + f[0] + '" class="rounded-full px-3 py-1 text-sm font-semibold ' + (state.status === f[0] ? 'bg-slate-900 text-white' : 'border border-slate-300 bg-white text-slate-700') + '">' + f[1] + '</button>';
      }).join('') + '</div></div>';
    html += '<div class="rounded-2xl border border-slate-200 bg-white p-4 text-sm text-slate-600">' +
      '<p><b>How it works:</b> when a staff login approves a deposit, changes a credit limit, adds points, refunds or marks a settlement paid, it happens straight away only if it is within that person\'s own limit. ' +
      'Above it, nothing happens yet: an accountant or manager checks it (and completes it if it is within their limit), otherwise a super admin approves it. The person who asked never approves their own request.</p>' +
      (you.amount_limit != null || you.points_limit != null ? '<p class="mt-2">Your own limit: ' + (you.amount_limit != null ? '₹' + Number(you.amount_limit).toLocaleString('en-IN') : 'none') + ' · ' + (you.points_limit != null ? you.points_limit + ' points' : 'no points limit') + (you.daily_amount_limit != null ? ' · ₹' + Number(you.daily_amount_limit).toLocaleString('en-IN') + ' a day, ₹' + Number(you.used_today || 0).toLocaleString('en-IN') + ' used in the last 24 hours' : '') + '.</p>' : '') +
      '<p class="mt-2">Money approval is <b>' + (meta.enabled ? 'on' : 'off') + '</b>.' + (meta.enabled ? ' Staff without a limit send every money action here for approval; a super admin can approve it straight away.' : ' Staff actions happen straight away until a super admin turns this on.') +
      (you.can_approve ? ' <button data-ma-toggle="' + (meta.enabled ? '0' : '1') + '" class="ml-2 rounded-lg border border-slate-300 px-2 py-1 text-xs font-semibold text-slate-700">' + (meta.enabled ? 'Turn off' : 'Turn on') + '</button>' : '') +
      '</p></div>' + (you.can_approve ? '<section class="rounded-2xl border border-slate-200 bg-white p-4" data-ma-checkers><h2 class="text-sm font-bold uppercase tracking-wide text-slate-500">Who checks (accountant / manager)</h2><p class="text-sm text-slate-500">Loading staff logins…</p></section>' : '');
    if (state.error) html += '<p class="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">' + esc(state.error) + '</p>';
    html += data.length
      ? '<ul class="divide-y divide-slate-100 rounded-2xl border border-slate-200 bg-white">' + data.map(function (a) { return row(a, you); }).join('') + '</ul>'
      : '<p class="rounded-2xl border border-slate-200 bg-white p-6 text-center text-slate-500">Nothing here.</p>';
    html += '</div>';
    el.innerHTML = html;

    var box = el.querySelector('[data-ma-checkers]');
    if (box) checkers(box);
    el.querySelectorAll('[data-ma-filter]').forEach(function (b) {
      b.addEventListener('click', function () { state.status = b.getAttribute('data-ma-filter'); load(el, state); });
    });
    var t = el.querySelector('[data-ma-toggle]');
    if (t) t.addEventListener('click', function () {
      var on = t.getAttribute('data-ma-toggle') === '1';
      if (!window.confirm(on ? 'Turn on money approval for staff money actions?' : 'Turn off money approval? Staff money actions will then happen straight away, whatever their limit.')) return;
      window.FMTApi.put('/admin/settings/security', { two_step_money_approval: on }).then(function () { load(el, state); })
        .catch(function (e) { state.error = errText(e); load(el, state); });
    });
    el.querySelectorAll('[data-ma]').forEach(function (b) {
      b.addEventListener('click', function () {
        var act = b.getAttribute('data-ma'), id = b.getAttribute('data-id'), body = {};
        if (act === 'reject') {
          var r = window.prompt('Why are you turning this down?');
          if (!r || !r.trim()) return;
          body.reason = r.trim();
        } else {
          var note = window.prompt(act === 'approve' ? 'Approve and do it now? Add a note if you like (optional).' : 'What did you check? (optional)', '');
          if (note === null) return;
          if (note.trim()) body.note = note.trim();
        }
        b.disabled = true;
        window.FMTApi.post('/money-approvals/' + id + '/' + act, body).then(function () { state.error = ''; load(el, state); })
          .catch(function (e) { state.error = errText(e); load(el, state); });
      });
    });
  }

  // Super admin only: who may check, and each staff login's own limit.
  function checkers(box) {
    window.FMTApi.get('/money-approvals/checkers').then(function (r) {
      var list = (r.data && r.data.data) || [];
      var input = 'class="w-28 rounded-lg border border-slate-300 px-2 py-1 text-sm"';
      var h = '<h2 class="text-sm font-bold uppercase tracking-wide text-slate-500">Accountants and managers</h2>' +
        '<p class="mb-3 text-sm text-slate-500">Within their own limit a staff login approves money actions itself. Above it, a super admin approves. ' +
        'Leave a limit empty and everything they do goes for approval. "Per day" adds up what they do on their own in any 24 hours; above it, the rest goes for approval too. Tick "Checks requests" for the people who check other staff members\' requests.</p>';
      h += list.length ? '<ul class="divide-y divide-slate-100">' + list.map(function (u) {
        return '<li class="flex flex-col gap-2 py-2 sm:flex-row sm:items-center sm:justify-between" data-ma-person="' + u.id + '">' +
          '<div class="text-sm text-slate-700">' + esc(u.name) + ' <span class="text-slate-400">' + esc(u.email) + (u.status !== 'active' ? ' · ' + esc(u.status) : '') + '</span></div>' +
          '<div class="flex flex-wrap items-center gap-2 text-sm">' +
          '<label class="flex items-center gap-1"><input type="checkbox" data-f="can_check"' + (u.can_check ? ' checked' : '') + '> Checks requests</label>' +
          '<label class="flex items-center gap-1">Limit ₹ <input type="number" min="0" step="1" inputmode="numeric" data-f="amount_limit" ' + input + ' value="' + (u.amount_limit == null ? '' : esc(u.amount_limit)) + '" placeholder="none"></label>' +
          '<label class="flex items-center gap-1">Points <input type="number" min="0" step="1" inputmode="numeric" data-f="points_limit" ' + input + ' value="' + (u.points_limit == null ? '' : esc(u.points_limit)) + '" placeholder="none"></label>' +
          '<label class="flex items-center gap-1">Per day ₹ <input type="number" min="0" step="1" inputmode="numeric" data-f="daily_amount_limit" ' + input + ' value="' + (u.daily_amount_limit == null ? '' : esc(u.daily_amount_limit)) + '" placeholder="no total"></label>' +
          '<label class="flex items-center gap-1">Points per day <input type="number" min="0" step="1" inputmode="numeric" data-f="daily_points_limit" ' + input + ' value="' + (u.daily_points_limit == null ? '' : esc(u.daily_points_limit)) + '" placeholder="no total"></label>' +
          '<button type="button" data-ma-save class="rounded-lg bg-slate-900 px-3 py-1 text-sm font-semibold text-white">Save</button></div></li>';
      }).join('') + '</ul>' : '<p class="text-sm text-slate-500">No staff logins yet. Add one in Tenants → FyndMyTrip (Master) → Manage users.</p>';
      box.innerHTML = h;
      box.querySelectorAll('[data-ma-person]').forEach(function (row) {
        var btn = row.querySelector('[data-ma-save]');
        btn.addEventListener('click', function () {
          var val = function (f) { var v = row.querySelector('[data-f="' + f + '"]').value.trim(); return v === '' ? null : Number(v); };
          btn.disabled = true; btn.textContent = 'Saving…';
          window.FMTApi.put('/money-approvals/checkers/' + row.getAttribute('data-ma-person'), {
            can_check: row.querySelector('[data-f="can_check"]').checked, amount_limit: val('amount_limit'), points_limit: val('points_limit'),
            daily_amount_limit: val('daily_amount_limit'), daily_points_limit: val('daily_points_limit'),
          }).then(function () { btn.textContent = 'Saved'; setTimeout(function () { btn.textContent = 'Save'; btn.disabled = false; }, 1500); })
            .catch(function (e) { window.alert(errText(e)); btn.textContent = 'Save'; btn.disabled = false; });
        });
      });
    }).catch(function (e) { box.innerHTML = '<p class="text-sm text-rose-600">' + esc(errText(e)) + '</p>'; });
  }

  function load(el, state) {
    state = state || { status: 'open' };
    if (!window.FMTApi) { el.innerHTML = '<p class="p-6 text-rose-600">The page could not load. Refresh the browser.</p>'; return; }
    window.FMTApi.get('/money-approvals', { params: { status: state.status, per_page: 100 } })
      .then(function (r) { render(el, (r.data && r.data.data) || [], (r.data && r.data.meta) || {}, state); })
      .catch(function (e) {
        var st = e && e.response && e.response.status;
        el.innerHTML = '<p class="p-6 text-rose-600">' + (st === 403 ? 'Only FyndMyTrip logins can see this page.' : errText(e)) + '</p>';
      });
  }

  window.FMTMoneyApprovals = { mount: function (el) { load(el); }, render: render };
})();
