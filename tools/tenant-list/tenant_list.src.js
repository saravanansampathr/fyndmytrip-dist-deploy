/* fyndmytrip tenant list layer (tools/tenant-list). Spliced into the compiled portal by
   patch_tenant_list.py. From Saravanan (Dec 23 2026): "here we need to know the balance details
   too like Wallet balance, credit and total bookings". Later the same day: "no option to list
   separately the user type and filter option", so Type is its own column (filtered by the list kit).
   The Tenants page table gains each account's wallet, credit, bookings and sales, with a
   sort and a "needs attention" filter. The money comes from GET /tenants (stats on each row).
   Bundle names used: x = React, fmtH = element helper, Mn = router Link. */

var FMT_TL_LOW = 5000; // "Low balance": an account that books (has bookings) with less than this to spend (wallet + unused credit)
var FMT_TL_SORT = [[`name`, `Name`], [`type`, `Type`], [`status`, `Status`], [`balance`, `Wallet balance`], [`credit_limit`, `Credit limit`], [`credit_used`, `Amount due`],
  [`bookings`, `Total bookings`], [`sales_month`, `Sales this month`], [`last_booking_at`, `Last booking`]];
var FMT_TL_TEXT = {name: 1, type: 1, status: 1}; // sorted A to Z first; the rest highest first

var FMT_TL_TYPE = {agent: `Agent`, sub_agent: `Sub-agent`, white_label: `White label`, api_partner: `API`, corporate: `Corporate`};
function fmtTlType(t) { return FMT_TL_TYPE[t] || String(t || ``).replace(/_/g, ` `).replace(/^./, c => c.toUpperCase()); }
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
  return {low: (+s.bookings || 0) > 0 && spend < FMT_TL_LOW, overdue: (+s.credit_used || 0) > 0 && !!s.credit_due_at && s.credit_due_at < fmtTlToday(), spend};
}
function fmtTlSortVal(r, k) {
  let s = r.stats || {};
  if (k === `type`) return fmtTlType(r.type).toLowerCase();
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
      fmtH(`table`, {className: `text-sm fmt-tl-table`},
        fmtH(`thead`, null, fmtH(`tr`, {className: `border-b border-slate-200 text-left text-slate-500`},
          th(`name`, `Name`, `tl-name-h`), th(`type`, `Type`), th(`status`, `Status`, `tl-md`),
          hasStats && th(`balance`, `Balance`, `num`), hasStats && th(`credit_limit`, `Credit`, `num tl-md`),
          hasStats && th(`credit_used`, `Due`, `num`), hasStats && th(`bookings`, `Bookings`, `num`),
          hasStats && th(`sales_month`, `This month`, `num tl-lg`), hasStats && th(`last_booking_at`, `Last booking`, `tl-lg`), fmtH(`th`, {className: `tl-acts-h`}, fmtH(`span`, {className: `sr-only`}, `Actions`)))),
        fmtH(`tbody`, null, rows.map(e => {
          let s = e.stats || {}, f = fmtTlFlags(s), dom = e.custom_domain || (e.subdomain ? e.subdomain : ``);
          let tip = [e.name, String(e.type || ``).replace(`_`, ` `), dom, e.custom_domain && e.dns_status ? `DNS ${String(e.dns_status).replace(`_`, ` `)}` : ``].filter(Boolean).join(` · `);
          return fmtH(`tr`, {key: e.id, "data-testid": `fmt-tl-row-${e.id}`},
            fmtH(`td`, {className: `tl-name`, title: tip, "data-fmt-profile": `account:${e.id}`}, fmtH(`span`, {className: `tl-nw`}, fmtH(`span`, {className: `tl-nm`}, e.name))),
            // Type has its own column so the list kit can filter by it ("All types").
            fmtH(`td`, null, fmtH(`span`, {className: `tl-type`}, fmtTlType(e.type))),
            fmtH(`td`, {className: `tl-md`}, fmtH(`span`, {className: `tl-st tl-st-${e.status}`}, e.status)),
            hasStats && fmtH(`td`, {className: `num`, title: `Can spend ${fmtTlInr(f.spend)} (wallet + unused credit)`},
              f.low && fmtH(`span`, {className: `tl-badge tl-badge-warn`}, `Low`), fmtTlInr(Math.max(0, +s.balance || 0))),
            hasStats && fmtH(`td`, {className: `num tl-md`, title: +s.credit_limit > 0 ? `${fmtTlInr(s.credit_used)} of ${fmtTlInr(s.credit_limit)} used` : undefined},
              +s.credit_limit > 0 ? fmtTlInr(s.credit_limit, 1) : `—`),
            hasStats && fmtH(`td`, {className: `num` + (f.overdue ? ` tl-bad` : ``), "data-testid": `fmt-tl-due-${e.id}`,
              title: +s.credit_used > 0 && s.credit_due_at ? (f.overdue ? `Overdue since ${fmtTlDay(s.credit_due_at)}` : `Due ${fmtTlDay(s.credit_due_at)}`) : undefined},
              +s.credit_used > 0 ? fmtH(x.Fragment, null, f.overdue && fmtH(`span`, {className: `tl-badge tl-badge-bad`}, `Overdue`), fmtTlInr(s.credit_used)) : `—`),
            hasStats && fmtH(`td`, {className: `num`}, (+s.bookings || 0).toLocaleString(`en-IN`)),
            hasStats && fmtH(`td`, {className: `num tl-lg`}, +s.bookings_month ? `${s.bookings_month} · ${fmtTlInr(s.sales_month, 1)}` : `—`),
            hasStats && fmtH(`td`, {className: `tl-lg`}, s.last_booking_at ? fmtTlDay(s.last_booking_at) : `—`),
            fmtH(`td`, {className: `tl-acts`},
              link(`/tenants/${e.id}/users`, `Users`),
              e.type === `white_label` && link(`/tenants/${e.id}/whitelabel`, `Site`),
              e.type === `api_partner` && link(`/tenants/${e.id}/api-credentials`, `Keys`)));
        })))),
    show !== `all` && rows.length === 0 && fmtH(`p`, {className: `py-4 text-center text-sm text-slate-500`}, show === `low` ? `No account is low on balance.` : `No account has overdue credit.`));
}
