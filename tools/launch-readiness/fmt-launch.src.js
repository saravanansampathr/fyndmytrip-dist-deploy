/*
 * FyndMyTrip portal: Launch readiness (page /launch-readiness, platform staff).
 * Built into frontend/fmt-launch.js by tools/launch-readiness/patch_launch_readiness.py.
 * Reads GET /admin/launch-readiness (LaunchReadiness service) through window.FMTApi
 * and lists, in order, what still blocks real bookings, each with a link to the
 * admin page that fixes it.
 *
 *   FMTLaunch.mount(el, navigate)
 */
(function () {
  'use strict';
  if (window.FMTLaunch) return;
  var GROUPS = [
    ['payments', 'Take payments'],
    ['supply', 'Something to sell'],
    ['messages', 'Tickets, invoices and messages'],
    ['site', 'Site safety'],
    ['business', 'Business details'],
  ];
  var LEVEL = {
    fail: { label: 'Blocks bookings', bg: '#fff1f2', fg: '#be123c', bd: '#fecdd3', dot: '#e11d48' },
    warn: { label: 'Check', bg: '#fffbeb', fg: '#92400e', bd: '#fde68a', dot: '#d97706' },
    ok: { label: 'Ready', bg: '#ecfdf5', fg: '#047857', bd: '#a7f3d0', dot: '#059669' },
  };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  function render(el, d, nav) {
    var items = d.items || [];
    var head = d.ready
      ? '<div class="rounded-2xl p-5" style="background:#059669;color:#fff"><p class="text-lg font-bold">Ready to take real bookings</p><p class="text-sm opacity-90">Nothing blocks a booking. ' + d.warn + ' item(s) worth a look below.</p></div>'
      : '<div class="rounded-2xl p-5" style="background:#e11d48;color:#fff"><p class="text-lg font-bold">' + d.fail + ' item(s) still block real bookings</p><p class="text-sm opacity-90">Fix the red items first, from the top. ' + d.ok + ' ready, ' + d.warn + ' to check.</p></div>';
    var html = '<div class="space-y-5" data-testid="launch-readiness">' +
      '<div class="flex flex-wrap items-center justify-between gap-2"><h1 class="text-2xl font-bold text-slate-900">Launch readiness</h1>' +
      '<button type="button" data-lr-refresh class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">Check again</button></div>' + head;
    GROUPS.forEach(function (g) {
      var rows = items.filter(function (i) { return i.group === g[0]; });
      if (!rows.length) return;
      html += '<section class="rounded-2xl border border-slate-200 bg-white"><h2 class="border-b border-slate-100 px-4 py-3 text-sm font-bold uppercase tracking-wide text-slate-500">' + esc(g[1]) + '</h2><ul class="divide-y divide-slate-100">';
      rows.forEach(function (i) {
        var L = LEVEL[i.level] || LEVEL.warn;
        html += '<li class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-start sm:justify-between" data-lr-item="' + esc(i.key) + '" data-lr-level="' + esc(i.level) + '">' +
          '<div class="flex gap-3"><span aria-hidden="true" style="margin-top:7px;width:10px;height:10px;border-radius:9999px;flex:none;background:' + L.dot + '"></span>' +
          '<div><p class="font-semibold text-slate-900">' + esc(i.title) + ' <span class="ml-1 rounded-full px-2 py-0.5 text-xs font-semibold" style="background:' + L.bg + ';color:' + L.fg + ';border:1px solid ' + L.bd + '">' + L.label + '</span></p>' +
          '<p class="text-sm text-slate-600">' + esc(i.message) + '</p></div></div>' +
          (i.where && i.level !== 'ok' ? '<a href="' + esc(i.where) + '" data-lr-go="' + esc(i.where) + '" class="shrink-0 rounded-lg px-3 py-1.5 text-sm font-semibold" style="align-self:flex-start;margin-left:22px;background:#0f172a;color:#fff;white-space:nowrap">Fix it</a>' : '') +
          '</li>';
      });
      html += '</ul></section>';
    });
    html += '<p class="text-xs text-slate-400">Checked ' + esc(new Date(d.checked_at || Date.now()).toLocaleString()) + '. Same list on the server: php artisan launch:check</p></div>';
    el.innerHTML = html;
    el.querySelectorAll('[data-lr-go]').forEach(function (a) {
      a.addEventListener('click', function (e) { if (nav) { e.preventDefault(); nav(a.getAttribute('data-lr-go')); } });
    });
    var btn = el.querySelector('[data-lr-refresh]');
    if (btn) btn.addEventListener('click', function () { load(el, nav); });
  }

  function load(el, nav) {
    el.innerHTML = '<p class="p-6 text-slate-500">Checking…</p>';
    if (!window.FMTApi) { el.innerHTML = '<p class="p-6 text-rose-600">The page could not load. Refresh the browser.</p>'; return; }
    window.FMTApi.get('/admin/launch-readiness').then(function (r) { render(el, (r.data && r.data.data) || {}, nav); })
      .catch(function (e) {
        var st = e && e.response && e.response.status;
        el.innerHTML = '<p class="p-6 text-rose-600">' + (st === 403 ? 'Only FyndMyTrip admins can see this page.' : 'Could not run the checks. Try again in a minute.') + '</p>';
      });
  }

  window.FMTLaunch = { mount: load, render: render };
})();
