/* fyndmytrip tenant list layer (tools/tenant-list). Spliced into the compiled portal by
   patch_tenant_list.py. From Saravanan (Dec 23 2026): "here we need to know the balance details
   too like Wallet balance, credit and total bookings".
   The Tenants page table gains each account's wallet, credit, bookings and sales, with a
   sort and a "needs attention" filter. The money comes from GET /tenants (stats on each row).
   Bundle names used: x = React, fmtH = element helper, Mn = router Link. */

var FMT_TL_LOW = 5000; // "Low balance": less than this to spend (wallet + unused credit)
var FMT_TL_SORT = [[`name`, `Name`], [`type`, `Type`], [`status`, `Status`], [`balance`, `Wallet balance`], [`credit_limit`, `Credit limit`], [`credit_used`, `Amount due`],
  [`bookings`, `Total bookings`], [`sales_month`, `Sales this month`], [`last_booking_at`, `Last booking`]];
var FMT_TL_TEXT = {name: 1, type: 1, status: 1}; // sorted A to Z first; the rest highest first

function fmtTlInr(v, compact) {
  let n = Number(v) || 0, neg = n < 0, a = Math.abs(n), s;
  if (compact && a >= 1e7) s = (a / 1e7).toFixed(1).replace(/\.0$/, ``) + ` Cr`;
  else if (compact && a >= 1e5) s = (a / 1e5).toFixed(1).replace(/\.0$/, ``) + ` L`;
  else s = Math.round(a).toLocaleString(`en-IN`);
  return (neg ? `−₹` : `₹`) + s;
}
function fmtTlDay(iso) {
  if (!iso) return ``;
  let d = new Date(iso.length === 10 ? iso + `T00:00:00` : iso);
  return isNaN(d) ? `` : d.toLocaleDateString(`en-IN`, {day: `numeric`, month: `short`, year: d.getFullYear() === new Date().getFullYear() ? void 0 : `numeric`});
}
function fmtTlToday() { let d = new Date(); return d.getFullYear() + `-` + String(d.getMonth() + 1).padStart(2, `0`) + `-` + String(d.getDate()).padStart(2, `0`); }
function fmtTlFlags(s) {
  s = s || {};
  let spend = (+s.balance || 0) + (+s.credit_limit || 0);
  return {low: spend < FMT_TL_LOW, overdue: (+s.credit_used || 0) > 0 && !!s.credit_due_at && s.credit_due_at < fmtTlToday(), spend};
}
function fmtTlSortVal(r, k) {
  let s = r.stats || {};
  if (FMT_TL_TEXT[k]) return String(r[k] || ``).toLowerCase();
  if (k === `last_booking_at`) return s.last_booking_at || ``;
  return +s[k] || 0;
}

function FmtTenantTable({rows: all}) {
  let saved = () => { try { let v = JSON.parse(localStorage.getItem(`fmt-tl-sort`) || `null`); return v && v.k ? v : null; } catch (_) { return null; } };
  let [sort, setSortState] = (0, x.useState)(() => saved() || {k: `name`, d: 1});
  let [show, setShow] = (0, x.useState)(`all`);
  (0, x.useEffect)(() => { try { localStorage.setItem(`fmt-tl-sort`, JSON.stringify(sort)); } catch (_) {} }, [sort.k, sort.d]);
  // Clicking a heading sorts by it; clicking it again turns the order round.
  let setSort = k => setSortState(o => o.k === k ? {k, d: -o.d} : {k, d: FMT_TL_TEXT[k] ? 1 : -1});
  all = all || [];
  let hasStats = all.some(r => r.stats);
  let count = k => all.filter(r => fmtTlFlags(r.stats)[k]).length;
  let rows = all.filter(r => show === `all` || fmtTlFlags(r.stats)[show]);
  rows = rows.slice().sort((a, b) => {
    let va = fmtTlSortVal(a, sort.k), vb = fmtTlSortVal(b, sort.k);
    if (va === vb) return String(a.name).localeCompare(String(b.name));
    return (va < vb ? -1 : 1) * sort.d;
  });
  let th = (k, label, cls) => fmtH(`th`, {className: (cls || ``) + ` tl-th`, "aria-sort": sort.k === k ? (sort.d > 0 ? `ascending` : `descending`) : `none`},
    fmtH(`button`, {type: `button`, onClick: () => setSort(k), "data-testid": `fmt-tl-th-${k}`}, label, fmtH(`i`, {"aria-hidden": `true`}, sort.k === k ? (sort.d > 0 ? `↑` : `↓`) : `↕`)));
  let chip = (k, label, n) => fmtH(`button`, {type: `button`, className: `fmt-tl-chip` + (show === k ? ` on` : ``), onClick: () => setShow(k), "data-testid": `fmt-tl-show-${k}`}, label, n != null && fmtH(`b`, null, n));
  let link = (to, label) => fmtH(Mn, {to, className: `text-brand-teal-dark hover:underline`}, label);
  return fmtH(`div`, {className: `fmt-tl`, "data-testid": `fmt-tenant-table`},
    hasStats && fmtH(`div`, {className: `fmt-tl-bar`},
      fmtH(`div`, {className: `fmt-tl-chips`, role: `group`, "aria-label": `Show`},
        chip(`all`, `All`, all.length), chip(`low`, `Low balance`, count(`low`)), chip(`overdue`, `Credit overdue`, count(`overdue`))),
      fmtH(`label`, {className: `fmt-tl-sort`}, `Sort by `,
        fmtH(`select`, {value: sort.k, onChange: e => setSortState({k: e.target.value, d: FMT_TL_TEXT[e.target.value] ? 1 : -1}), "data-testid": `fmt-tl-sort`}, FMT_TL_SORT.map(([k, l]) => fmtH(`option`, {key: k, value: k}, l))))),
    fmtH(`div`, {className: `fmt-tl-wrap`},
      fmtH(`table`, {className: `w-full text-sm fmt-tl-table`},
        fmtH(`thead`, null, fmtH(`tr`, {className: `border-b border-slate-200 text-left text-slate-500`},
          th(`name`, `Name`, `py-2`), th(`type`, `Type`, `tl-md`), th(`status`, `Status`, `tl-md`),
          hasStats && th(`balance`, `Wallet balance`, `num`), hasStats && th(`credit_limit`, `Credit`, `num tl-md`),
          hasStats && th(`credit_used`, `Amount due`, `num`), hasStats && th(`bookings`, `Total bookings`, `num`),
          hasStats && th(`sales_month`, `This month`, `num tl-lg`), hasStats && th(`last_booking_at`, `Last booking`, `tl-lg`), fmtH(`th`, null))),
        fmtH(`tbody`, null, rows.map(e => {
          let s = e.stats || {}, f = fmtTlFlags(s), dom = e.custom_domain || (e.subdomain ? e.subdomain : ``);
          return fmtH(`tr`, {key: e.id, className: `border-b border-slate-100`, "data-testid": `fmt-tl-row-${e.id}`},
            fmtH(`td`, {className: `py-2 tl-name`}, fmtH(`b`, null, e.name),
              dom && fmtH(`small`, null, dom, e.custom_domain && e.dns_status ? ` · DNS ${String(e.dns_status).replace(`_`, ` `)}` : ``)),
            fmtH(`td`, {className: `tl-md`}, String(e.type || ``).replace(`_`, ` `)),
            fmtH(`td`, {className: `tl-md`}, e.status),
            hasStats && fmtH(`td`, {className: `num` + (f.low ? ` tl-warn` : ``), title: `Can spend ${fmtTlInr(f.spend)} (wallet + unused credit)`}, fmtTlInr(Math.max(0, +s.balance || 0)),
              f.low && fmtH(`small`, null, `Low`)),
            hasStats && fmtH(`td`, {className: `num tl-md`},
              +s.credit_limit > 0 ? fmtH(x.Fragment, null, fmtTlInr(s.credit_limit, 1), fmtH(`small`, null, `${fmtTlInr(s.credit_used, 1)} used`)) : `—`),
            hasStats && fmtH(`td`, {className: `num` + (f.overdue ? ` tl-bad` : ``), "data-testid": `fmt-tl-due-${e.id}`},
              +s.credit_used > 0 ? fmtH(x.Fragment, null, fmtTlInr(s.credit_used),
                s.credit_due_at && fmtH(`small`, null, f.overdue ? `Overdue since ${fmtTlDay(s.credit_due_at)}` : `Due ${fmtTlDay(s.credit_due_at)}`)) : `—`),
            hasStats && fmtH(`td`, {className: `num`}, (+s.bookings || 0).toLocaleString(`en-IN`)),
            hasStats && fmtH(`td`, {className: `num tl-lg`}, +s.bookings_month ? `${s.bookings_month} · ${fmtTlInr(s.sales_month, 1)}` : `—`),
            hasStats && fmtH(`td`, {className: `tl-lg`}, s.last_booking_at ? fmtTlDay(s.last_booking_at) : `—`),
            fmtH(`td`, {className: `text-right tl-acts`},
              link(`/tenants/${e.id}/users`, `Manage users`),
              e.type === `white_label` && link(`/tenants/${e.id}/whitelabel`, `White-label settings`),
              e.type === `api_partner` && link(`/tenants/${e.id}/api-credentials`, `API credentials`)));
        })))),
    show !== `all` && rows.length === 0 && fmtH(`p`, {className: `py-4 text-center text-sm text-slate-500`}, show === `low` ? `No account is low on balance.` : `No account has overdue credit.`));
}
