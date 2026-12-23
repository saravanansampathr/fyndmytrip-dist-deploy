/* fyndmytrip list kit: one set of list tools on every portal table.
 *
 * Every data table in the signed-in portal gets
 *   - S.No (CSS counter, continues across pages),
 *   - "Showing 1–25 of 132" and the sum of money columns for the rows shown,
 *   - rows per page 25 / 50 / 100 / custom,
 *   - date range (From / To), status, user and text filters.
 *
 * Three modes, picked per table:
 *   native  the screen already pages on the server with its own 25/50/100
 *           picker (bookings desk, accounting, holidays...): S.No only.
 *   server  the screen uses the shared Prev/Next pager (offline payments,
 *           tickets, credit, group requests...): page size and dates go to
 *           the API (per_page, from, to) and the pager refetches.
 *   client  the screen loads the whole list and shows it in one go (rules,
 *           tenants, webhooks...): the kit pages and filters in the browser.
 *           Lists the API used to cut at 25 rows with no pager at all
 *           (tenants, wallet statement, cashback/cancellation/payment
 *           routes, passport uploads) are fetched whole (up to 500).
 */
(function () {
  if (window.FMTListKit) return;
  var PUBLIC = /^\/(?:$|(?:login|register|signup|forgot-password|reset-password|agent-signup|partners|flights|hotels|buses|cabs|packages|holidays|cruises|activities|insurance|visa|offers|about|contact|privacy|terms|refund|blog|destinations|book|checkout|payment|theme-preview|theme-studio|marketing-kit|p|q|trip)(?:\/|$))/;
  var SKIP_PATH = /^\/(dashboard|analytics|ai-automation|supplier-routing|holiday-pricing)(\/|$)/;
  // Lists the API pages at 25 although the screen has no pager: fetch them whole.
  var WIDEN = [/^\/tenants\/?$/, /^\/tenants\/\d+\/users\/?$/, /^\/cashback-rules\/?$/, /^\/cancellation-policies\/?$/, /^\/payment-method-routes\/?$/,
    /^\/admin\/passport-scans\/?$/, /^\/wallet\/statement\/?$/, /^\/wallet\/tenant\/statement\/?$/];
  var store = {
    get: function (k, d) { try { var v = localStorage.getItem('fmt-lk:' + k); return v == null ? d : JSON.parse(v); } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem('fmt-lk:' + k, JSON.stringify(v)); } catch (e) {} },
  };
  function route() { return location.pathname.replace(/\/+$/, '') || '/'; }
  function serverPrefs() { return store.get('srv:' + route(), {}); }

  /* ---------- API side (axios request interceptor) ---------- */
  function request(cfg) {
    try {
      if ((cfg.method || 'get').toLowerCase() !== 'get' || PUBLIC.test(route())) return cfg;
      var url = String(cfg.url || '').split('?')[0];
      var p = cfg.params = Object.assign({}, cfg.params || {});
      if (WIDEN.some(function (r) { return r.test(url); }) && p.per_page == null) p.per_page = 500;
      var pager = state.server[url];
      if (pager || (p.page != null && p.per_page != null && !WIDEN.some(function (r) { return r.test(url); }))) {
        var pref = serverPrefs();
        if (pref.size && p.per_page != null) p.per_page = pref.size;
        if (pref.from && p.from == null && p.range == null) p.from = pref.from;
        if (pref.to && p.to == null && p.range == null) p.to = pref.to;
        if (p.page === 0) p.page = 1;
        state.lastUrl = url;
      }
    } catch (e) { /* never break a request */ }
    return cfg;
  }

  /* ---------- shared server pager (S9) ---------- */
  var state = { server: {}, pagers: [], lastUrl: null };
  function pagerMeta(meta, onPage) {
    // Called by the shared pager on every render: remembers how to refetch.
    var size = meta.per_page || serverPrefs().size || 25;
    return {
      from: meta.total ? (meta.current_page - 1) * size + 1 : 0,
      to: Math.min(meta.total, meta.current_page * size),
      size: size,
      refetch: function () { onPage(meta.current_page === 1 ? 0 : 1); },
    };
  }
  function setServerPref(patch, refetch) {
    var pref = Object.assign(serverPrefs(), patch);
    Object.keys(pref).forEach(function (k) { if (pref[k] === '' || pref[k] == null) delete pref[k]; });
    store.set('srv:' + route(), pref);
    if (refetch) refetch();
  }

  /* ---------- DOM side ---------- */
  var MONTHS = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
  function parseDate(t) {
    t = (t || '').trim();
    if (!t || t === '—' || t === '-') return null;
    var m = t.match(/(\d{4})-(\d{2})-(\d{2})/);
    if (m) return new Date(+m[1], +m[2] - 1, +m[3]);
    m = t.match(/(\d{1,2})\s+([A-Za-z]{3})[a-z]*,?\s+(\d{4})/);
    if (m && MONTHS[m[2].toLowerCase()] != null) return new Date(+m[3], MONTHS[m[2].toLowerCase()], +m[1]);
    m = t.match(/([A-Za-z]{3})[a-z]*\s+(\d{1,2}),?\s+(\d{4})/);
    if (m && MONTHS[m[1].toLowerCase()] != null) return new Date(+m[3], MONTHS[m[1].toLowerCase()], +m[2]);
    m = t.match(/(\d{1,2})\/(\d{1,2})\/(\d{4})/);
    if (m) return new Date(+m[3], +m[2] - 1, +m[1]);
    return null;
  }
  function money(t) {
    t = (t || '').replace(/\s+/g, ' ').trim();
    var m = t.match(/^([+\-−]?)\s*(₹|INR|USD|\$|AED|EUR|€|GBP|£|SGD|AUD)?\s*([+\-−]?)([\d,]+(\.\d+)?)/);
    if (!m || !(m[2] || /amount|total|fare|price|sales|revenue|commission|markup|profit|value|paid|due|refund|limit/i.test(t))) return null;
    var n = parseFloat(m[4].replace(/,/g, ''));
    return isNaN(n) ? null : ((m[1] || m[3]) && /[-−]/.test(m[1] + m[3]) ? -n : n);
  }
  function txt(el) { return (el && (el.innerText || el.textContent) || '').replace(/\s+/g, ' ').trim(); }
  // A cell's value for the filters: the picked choice when the cell holds a dropdown (role and status
  // pickers on the users page), otherwise its text.
  function cellVal(c) {
    var s = c && c.querySelector && c.querySelector('select');
    if (s && s.selectedIndex >= 0) return txt(s.options[s.selectedIndex]);
    return txt(c);
  }
  function heads(table) {
    var row = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
    return row ? [].map.call(row.cells, function (c) { return txt(c).replace(/[↕↓↑]/g, '').trim(); }) : [];
  }
  function dataRows(table) {
    var out = [];
    [].forEach.call(table.tBodies, function (tb) {
      [].forEach.call(tb.rows, function (tr) {
        if (tr.cells.length === 1 && tr.cells[0].colSpan > 1) return; // empty state / detail row
        out.push(tr);
      });
    });
    return out;
  }
  function colIndex(h, re) { for (var i = 0; i < h.length; i++) if (re.test(h[i])) return i; return -1; }
  var DATE_RE = /^(date|created|created on|created at|requested|requested on|submitted|booked on|raised|raised on|updated|last updated|depart|departure|check-in|travel|travel date|issued|issued on|paid on|when|at|on|valid from)$/i;
  var USER_RE = /^(user|requested by|submitted by|raised by|booked by|created by|wallet owner|owner|customer|agent|assigned to|account|partner|for)$/i;
  // Columns that get their own dropdown: [header, first choice, class].
  var FILTER_COLS = [[/^(type|user type|account type|tenant type)$/i, 'All types', 'lk-type'], [/^role$/i, 'All roles', 'lk-role'], [/^status$/i, 'All statuses', 'lk-status']];
  var MONEY_RE = /amount|total|fare|price|sales|revenue|commission|markup|profit|paid|refund|value|credit used|net/i;

  function modeOf(table) {
    var card = table.closest('section,article,[class*="rounded"]') || table.parentElement;
    for (var n = card; n && n !== document.body; n = n.parentElement) {
      // The screen's own 25/50/100 picker wins over the shared pager next to it.
      var sels = n.querySelectorAll('select');
      for (var i = 0; i < sels.length; i++) {
        var o = [].map.call(sels[i].options, function (x) { return txt(x); }).join('|');
        if (/\b25\b/.test(o) && /\b50\b/.test(o) && /\b100\b/.test(o) && !sels[i].closest('.lk-bar')) return { mode: 'native', el: n };
      }
      if (n.querySelector('[data-lk-pager]')) return { mode: 'server', pager: n.querySelector('[data-lk-pager]') };
      if (n.tagName === 'MAIN') break;
    }
    return { mode: 'client' };
  }

  function nativeOffset(scope) {
    var t = txt(scope);
    var m = t.match(/Showing\s+([\d,]+)\s*[–-]/i);
    if (m) return parseInt(m[1].replace(/,/g, ''), 10);
    m = t.match(/Page\s+(\d+)\s+of\s+\d+/i);
    var sel = [].filter.call(scope.querySelectorAll('select'), function (s) { return /\b25\b/.test(txt(s)) && /\b100\b/.test(txt(s)); })[0];
    var size = sel ? parseInt(sel.value, 10) || 25 : 25;
    return m ? (parseInt(m[1], 10) - 1) * size + 1 : 1;
  }

  function opt(v, label, sel) { var o = document.createElement('option'); o.value = v; o.textContent = label; if (sel) o.selected = true; return o; }
  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
  function esc(v) { return String(v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function fmtINR(n) { return '₹' + Math.round(n).toLocaleString('en-IN'); }

  function sizeSelect(value, onChange) {
    var wrap = el('label', 'lk-size');
    wrap.appendChild(el('span', 'lk-lbl', 'Rows'));
    var s = el('select');
    [25, 50, 100].forEach(function (n) { s.appendChild(opt(n, n + ' / page', n === value)); });
    var custom = [25, 50, 100].indexOf(value) < 0;
    s.appendChild(opt('custom', custom ? value + ' / page' : 'Custom…', custom));
    var num = el('input'); num.type = 'number'; num.min = 1; num.max = 500; num.placeholder = 'Rows'; num.className = 'lk-custom'; num.hidden = true;
    s.addEventListener('change', function () {
      if (s.value === 'custom') { num.hidden = false; num.focus(); return; }
      onChange(parseInt(s.value, 10));
    });
    function applyNum() { var n = Math.max(1, Math.min(500, parseInt(num.value, 10) || 0)); if (n) { num.hidden = true; onChange(n); } }
    num.addEventListener('keydown', function (e) { if (e.key === 'Enter') applyNum(); });
    num.addEventListener('blur', applyNum);
    wrap.appendChild(s); wrap.appendChild(num);
    return wrap;
  }
  function dateBox(label, value, onChange) {
    var w = el('label', 'lk-date'); w.appendChild(el('span', 'lk-lbl', label));
    var i = el('input'); i.type = 'date'; i.value = value || '';
    i.addEventListener('change', function () { onChange(i.value); });
    w.appendChild(i); return w;
  }

  function anchorOf(table) {
    // The table's own scroll box, so the bar sits above the box, not inside it.
    var a = table;
    while (a.parentElement && a.parentElement.children.length === 1 && a.parentElement.tagName !== 'MAIN') a = a.parentElement;
    return a;
  }

  function enhance(table) {
    var key = route() + '#' + [].indexOf.call(document.querySelectorAll('main table'), table);
    var m = modeOf(table);
    table.classList.add('lk-table');
    table.dataset.lkMode = m.mode;
    if (m.mode === 'native') { table._lk = { mode: 'native', scope: m.el }; return; }
    var bar = el('div', 'lk-bar'); bar.dataset.lkFor = key;
    var foot = el('div', 'lk-foot');
    var anchor = anchorOf(table);
    anchor.parentNode.insertBefore(bar, anchor);
    anchor.parentNode.insertBefore(foot, anchor.nextSibling);
    var st = { mode: m.mode, key: key, bar: bar, foot: foot, page: 1, size: store.get('size:' + key, 25), q: '', picked: {}, cols: [], user: '', from: '', to: '', sig: '' };
    table._lk = st;
    if (m.mode === 'server') {
      var pref = serverPrefs();
      st.from = pref.from || ''; st.to = pref.to || '';
    }
    build(table);
  }

  function build(table) {
    var st = table._lk, bar = st.bar;
    bar.innerHTML = '';
    var h = heads(table);
    if (st.mode === 'server') {
      var pg = table._lkPager || {};
      bar.appendChild(dateBox('From', st.from, function (v) { st.from = v; setServerPref({ from: v }, pg.refetch); }));
      bar.appendChild(dateBox('To', st.to, function (v) { st.to = v; setServerPref({ to: v }, pg.refetch); }));
      if (st.from || st.to) {
        var clr = el('button', 'lk-clear', 'Clear dates'); clr.type = 'button';
        clr.onclick = function () { st.from = st.to = ''; setServerPref({ from: '', to: '' }, pg.refetch); build(table); };
        bar.appendChild(clr);
      }
      bar.appendChild(el('span', 'lk-spacer'));
      bar.appendChild(sizeSelect(pg.size || 25, function (n) { setServerPref({ size: n }, pg.refetch); }));
      return;
    }
    var rows = dataRows(table);
    var search = el('input', 'lk-search'); search.type = 'search'; search.placeholder = 'Search this list…'; search.value = st.q;
    search.addEventListener('input', function () { st.q = search.value.toLowerCase(); st.page = 1; apply(table); });
    bar.appendChild(search);
    // A dropdown for each kind column: type, role, status. Each choice shows how many rows have it
    // (Saravanan, Dec 23 2026: "no option to list separately the user type and filter option").
    st.cols = [];
    FILTER_COLS.forEach(function (fc) {
      var ci = colIndex(h, fc[0]);
      if (ci < 0 || st.cols.some(function (c) { return c.i === ci; })) return;
      var vals = {}; rows.forEach(function (r) { var v = cellVal(r.cells[ci]); if (v && v !== '—') vals[v] = (vals[v] || 0) + 1; });
      var keys = Object.keys(vals).sort();
      if (!keys.length) return;
      var col = { i: ci, v: st.picked[ci] && vals[st.picked[ci]] ? st.picked[ci] : '' };
      var s = el('select', 'lk-filter ' + fc[2]); s.setAttribute('aria-label', fc[1]);
      s.appendChild(opt('', fc[1] + ' (' + rows.length + ')'));
      keys.forEach(function (v) { s.appendChild(opt(v, v.charAt(0).toUpperCase() + v.slice(1) + ' (' + vals[v] + ')', v === col.v)); });
      s.onchange = function () { col.v = s.value; st.picked[ci] = s.value; st.page = 1; apply(table); };
      st.cols.push(col);
      bar.appendChild(s);
    });
    var ui = colIndex(h, USER_RE);
    if (ui >= 0) {
      var users = {}; rows.forEach(function (r) { var v = txt(r.cells[ui]).split(' ').slice(0, 6).join(' '); if (v && v !== '—') users[v] = 1; });
      var names = Object.keys(users).sort();
      if (names.length > 1 && names.length <= 300) {
        var u = el('select', 'lk-user'); u.appendChild(opt('', 'All ' + h[ui].toLowerCase().replace(/^(requested|submitted|raised|booked|created) by$/, 'users').replace(/^(account|user|customer|agent|owner|partner|wallet owner)$/, '$1s')));
        names.forEach(function (v) { u.appendChild(opt(v, v, v === st.user)); });
        u.onchange = function () { st.user = u.value; st.page = 1; apply(table); };
        bar.appendChild(u);
      }
    }
    st.di = colIndex(h, DATE_RE);
    if (st.di < 0) {
      // No date header: use the first column whose cells read as dates.
      for (var c = 0; c < h.length && st.di < 0; c++) if (rows.length && rows.slice(0, 5).every(function (r) { return r.cells[c] && parseDate(txt(r.cells[c])); })) st.di = c;
    }
    if (st.di >= 0) {
      bar.appendChild(dateBox('From', st.from, function (v) { st.from = v; st.page = 1; apply(table); }));
      bar.appendChild(dateBox('To', st.to, function (v) { st.to = v; st.page = 1; apply(table); }));
    }
    st.ui = ui;
    st.money = []; h.forEach(function (x, i) { if (MONEY_RE.test(x) && !/balance|%|percent|rate|priority|bands/i.test(x)) st.money.push(i); });
    bar.appendChild(el('span', 'lk-spacer'));
    bar.appendChild(sizeSelect(st.size, function (n) { st.size = n; st.page = 1; store.set('size:' + st.key, n); build(table); }));
    apply(table);
  }

  function apply(table) {
    var st = table._lk; if (!st || st.mode !== 'client') return;
    var rows = dataRows(table), from = st.from ? new Date(st.from + 'T00:00:00') : null, to = st.to ? new Date(st.to + 'T23:59:59') : null;
    if (from && to && from > to) { var x = from; from = new Date(st.to + 'T00:00:00'); to = new Date(x.getFullYear(), x.getMonth(), x.getDate(), 23, 59, 59); }
    var match = rows.filter(function (r) {
      if (st.q && txt(r).toLowerCase().indexOf(st.q) < 0) return false;
      if (st.cols.some(function (c) { return c.v && cellVal(r.cells[c.i]) !== c.v; })) return false;
      if (st.user && txt(r.cells[st.ui]).split(' ').slice(0, 6).join(' ') !== st.user) return false;
      if ((from || to) && st.di >= 0) {
        var d = parseDate(txt(r.cells[st.di]));
        if (!d || (from && d < from) || (to && d > to)) return false;
      }
      return true;
    });
    var total = match.length, pages = Math.max(1, Math.ceil(total / st.size));
    if (st.page > pages) st.page = pages;
    var a = (st.page - 1) * st.size, b = Math.min(total, a + st.size);
    var shown = {};
    match.slice(a, b).forEach(function (r) { shown[rows.indexOf(r)] = 1; });
    rows.forEach(function (r, i) { if (shown[i]) r.removeAttribute('data-lk-off'); else r.setAttribute('data-lk-off', ''); });
    // Detail rows (single wide cell) follow the row above them.
    [].forEach.call(table.tBodies, function (tb) {
      var prevOff = false;
      [].forEach.call(tb.rows, function (tr) {
        if (tr.cells.length === 1 && tr.cells[0].colSpan > 1) { if (prevOff && rows.length) tr.setAttribute('data-lk-off', ''); else tr.removeAttribute('data-lk-off'); }
        else prevOff = tr.hasAttribute('data-lk-off');
      });
    });
    table.style.setProperty('--lk-start', a);
    var sums = st.money.map(function (i) {
      var s = 0, any = false;
      match.forEach(function (r) { var v = money(txt(r.cells[i])); if (v != null) { s += v; any = true; } });
      return any ? '<span class="lk-sum">' + esc(heads(table)[i]) + ': <b>' + fmtINR(s) + '</b></span>' : '';
    }).join('');
    var f = st.foot;
    f.innerHTML = '<span class="lk-count">' + (total ? 'Showing <b>' + (a + 1) + '–' + b + '</b> of <b>' + total.toLocaleString('en-IN') + '</b>' : 'No rows match') +
      (total !== rows.length ? ' <span class="lk-muted">(filtered from ' + rows.length.toLocaleString('en-IN') + ')</span>' : '') +
      (rows.length >= 500 ? ' <span class="lk-muted">· first 500 loaded, narrow with filters</span>' : '') + '</span>' + (sums ? '<span class="lk-sums">' + (total !== rows.length ? 'Total of filtered rows · ' : 'Total · ') + sums + '</span>' : '');
    if (pages > 1) {
      var nav = el('span', 'lk-pages');
      function btn(label, p, dis, cur) { var bt = el('button', cur ? 'lk-cur' : '', label); bt.type = 'button'; bt.disabled = !!dis; bt.onclick = function () { st.page = p; apply(table); }; nav.appendChild(bt); }
      btn('‹ Prev', st.page - 1, st.page <= 1);
      var lo = Math.max(1, st.page - 2), hi = Math.min(pages, lo + 4); lo = Math.max(1, hi - 4);
      if (lo > 1) { btn('1', 1); if (lo > 2) nav.appendChild(el('span', 'lk-muted', '…')); }
      for (var p = lo; p <= hi; p++) btn(String(p), p, false, p === st.page);
      if (hi < pages) { if (hi < pages - 1) nav.appendChild(el('span', 'lk-muted', '…')); btn(String(pages), pages); }
      btn('Next ›', st.page + 1, st.page >= pages);
      f.appendChild(nav);
    }
    st.sig = sig(table);
  }

  function sig(table) { var r = dataRows(table); return r.length + ':' + (r[0] ? txt(r[0]).slice(0, 60) : '') + ':' + (r.length ? txt(r[r.length - 1]).slice(0, 60) : ''); }

  function eligible(table) {
    if (!table.tHead || !table.tBodies.length || table.closest('.lk-bar,[data-lk-skip],dialog,[role=dialog]')) return false;
    var h = heads(table);
    if (h.length < 2) return false;
    var rows = dataRows(table);
    // Editable grids (inputs in the cells) are settings, not lists.
    if (rows.slice(0, 3).some(function (r) { return r.querySelector('input:not([type=checkbox]),select,textarea'); })) return false;
    return true;
  }

  function scan() {
    var path = route();
    document.querySelectorAll('.lk-bar,.lk-foot').forEach(function (b) {
      var t = b.classList.contains('lk-bar') ? b.nextElementSibling : b.previousElementSibling;
      if (!t || !t.querySelector || !(t.matches('table.lk-table') || t.querySelector('table.lk-table'))) b.remove();
    });
    if (PUBLIC.test(path) || SKIP_PATH.test(path) || !document.querySelector('main')) return;
    document.querySelectorAll('main table').forEach(function (table) {
      if (!table._lk) { if (eligible(table)) enhance(table); return; }
      var st = table._lk;
      if (st.mode === 'native') { table.style.setProperty('--lk-start', nativeOffset(st.scope) - 1); return; }
      if (st.mode === 'server') {
        var pager = (table.closest('section,article,[class*="rounded"]') || document).querySelector('[data-lk-pager]');
        if (pager && pager._lk) {
          table._lkPager = pager._lk;
          table.style.setProperty('--lk-start', Math.max(0, pager._lk.from - 1));
          if (st.lastSize !== pager._lk.size) { st.lastSize = pager._lk.size; build(table); }
        }
        return;
      }
      if (sig(table) !== st.sig) build(table);
    });
  }

  var timer = null;
  function later() { clearTimeout(timer); timer = setTimeout(scan, 120); }
  function start() {
    new MutationObserver(function (muts) {
      for (var i = 0; i < muts.length; i++) {
        var t = muts[i].target;
        if (t.closest && t.closest('.lk-bar,.lk-foot')) continue;
        later(); return;
      }
    }).observe(document.body, { childList: true, subtree: true, characterData: true });
    window.addEventListener('popstate', later);
    later();
  }
  if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);

  window.FMTListKit = {
    request: request,
    // Shared pager hook: <S9> registers itself and its meta on every render.
    pager: function (node, meta, onPage) {
      if (!node) return;
      node.setAttribute('data-lk-pager', '');
      node._lk = pagerMeta(meta, onPage);
      if (state.lastUrl) state.server[state.lastUrl] = true;
      later();
    },
    size: function () { return serverPrefs().size || 25; },
    setSize: function (n, onPage, meta) { setServerPref({ size: n }, function () { onPage(meta.current_page === 1 ? 0 : 1); }); },
    rescan: later,
  };
})();
