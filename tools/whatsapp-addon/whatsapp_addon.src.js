/* fyndmytrip WhatsApp add-on layer (tools/whatsapp-addon). Spliced into the compiled portal by
   patch_whatsapp_addon.py. From Saravanan (Dec 28 2026): "While creating the Tenant we need a option to
   choose the WhatsApp, As its a additional services like paid to our tenants so we need a option to
   choose and use their numbers to config".
   - Create tenant: the platform super admin can tick "WhatsApp add-on", type its monthly price and choose how it
     is paid: from the tenant's wallet each month, or by invoice (Dec 28: "Need a option on both").
   - Tenants list: a WhatsApp column shows On (price, linked number) or Off; the super admin switches it there.
   The API keeps the setting (PUT /tenants/{id}/whatsapp-addon) and only lets the super admin change it.
   Bundle names used: x = React, fmtH = element helper. */

var fmtWaNew = {on: false, fee: ``, billing: `invoice`};
var FMT_WA_BILL = [[`invoice`, `Invoice by hand`], [`wallet`, `From wallet monthly`]];
var fmtWaSubs = new Set();
function fmtWaNotify() { fmtWaSubs.forEach(f => f()); }
function fmtWaAddonPayload() {
  if (!fmtWaNew.on) return {};
  let fee = String(fmtWaNew.fee).trim(), out = {whatsapp_addon: true, whatsapp_billing: fmtWaNew.billing};
  if (fee !== `` && !isNaN(+fee)) out.whatsapp_monthly_fee = +fee;
  return out;
}
function fmtWaAddonReset() { fmtWaNew = {on: false, fee: ``, billing: `invoice`}; fmtWaNotify(); }
function fmtWaBillSelect(value, onChange, testid) {
  return fmtH(`label`, {className: `fmt-wa-fee`}, `Paid by`,
    fmtH(`select`, {value, onChange: e => onChange(e.target.value), "data-testid": testid}, FMT_WA_BILL.map(([v, l]) => fmtH(`option`, {key: v, value: v}, l))));
}
function fmtWaIsSuper() { try { return window.FMTStore.getState().auth.user.role === `super_admin`; } catch (_) { return false; } }
function fmtWaInr(v) { return `₹` + Math.round(+v || 0).toLocaleString(`en-IN`); }

/* Create tenant: one checkbox and the price, beside the name. */
function FmtWaAddonField() {
  let [, tick] = (0, x.useState)(0);
  (0, x.useEffect)(() => { let f = () => tick(n => n + 1); fmtWaSubs.add(f); return () => fmtWaSubs.delete(f); }, []);
  return fmtH(`div`, {className: `fmt-wa-new sm:col-span-3`, "data-testid": `fmt-wa-addon-field`},
    fmtH(`label`, {className: `fmt-wa-check`},
      fmtH(`input`, {type: `checkbox`, checked: fmtWaNew.on, onChange: e => { fmtWaNew.on = e.target.checked; fmtWaNotify(); }, "data-testid": `fmt-wa-addon-on`}),
      fmtH(`span`, null, fmtH(`b`, null, `WhatsApp add-on`), ` (paid): their own WhatsApp number, inbox, teams and automations`)),
    fmtWaNew.on && fmtH(`label`, {className: `fmt-wa-fee`}, `Price per month (₹)`,
      fmtH(`input`, {type: `number`, min: 0, step: 1, inputMode: `numeric`, value: fmtWaNew.fee, placeholder: `e.g. 999`,
        onChange: e => { fmtWaNew.fee = e.target.value; fmtWaNotify(); }, "data-testid": `fmt-wa-addon-fee`})),
    fmtWaNew.on && fmtWaBillSelect(fmtWaNew.billing, v => { fmtWaNew.billing = v; fmtWaNotify(); }, `fmt-wa-addon-billing`));
}

/* Tenants list: On or Off, and the super admin's switch. */
function FmtWaAddonCell({tenant}) {
  let [info, setInfo] = (0, x.useState)(tenant.whatsapp_addon || {enabled: false});
  let [edit, setEdit] = (0, x.useState)(false);
  let [on, setOn] = (0, x.useState)(!!info.enabled);
  let [fee, setFee] = (0, x.useState)(info.monthly_fee != null ? String(info.monthly_fee) : ``);
  let [bill, setBill] = (0, x.useState)(info.billing || `invoice`);
  let [busy, setBusy] = (0, x.useState)(false);
  let [err, setErr] = (0, x.useState)(``);
  (0, x.useEffect)(() => { if (tenant.whatsapp_addon) setInfo(tenant.whatsapp_addon); }, [tenant.whatsapp_addon]);
  let can = fmtWaIsSuper() && tenant.type !== `master`;
  let label = info.enabled ? `On` : `Off`;
  let tip = info.enabled
    ? [info.monthly_fee != null ? `${fmtWaInr(info.monthly_fee)} a month` : ``, info.billing === `wallet` ? `from wallet` : `by invoice`,
      info.this_month ? `This month: ${({charged: `paid from wallet`, due: `due, wallet low`, to_invoice: `to invoice`, invoiced: `invoiced`})[info.this_month.status] || info.this_month.status}` : ``, info.number ? `Number ${info.number}` : `No number linked yet`, info.since ? `Since ${info.since}` : ``].filter(Boolean).join(` · `)
    : `WhatsApp add-on not taken`;
  function open() { setOn(!!info.enabled); setFee(info.monthly_fee != null ? String(info.monthly_fee) : ``); setBill(info.billing || `invoice`); setErr(``); setEdit(true); }
  function save() {
    let body = {enabled: on, billing: bill};
    if (String(fee).trim() !== ``) { if (isNaN(+fee) || +fee < 0) { setErr(`Enter the price as a number.`); return; } body.monthly_fee = +fee; }
    setBusy(true); setErr(``);
    window.FMTApi.put(`/tenants/${tenant.id}/whatsapp-addon`, body)
      .then(r => { setInfo(r.data.data); setEdit(false); })
      .catch(e => setErr((e && e.response && e.response.data && e.response.data.message) || `Could not save. Try again.`))
      .finally(() => setBusy(false));
  }
  let badge = fmtH(`span`, {className: `fmt-wa-badge ` + (info.enabled ? `on` : `off`)}, label, info.enabled && info.monthly_fee != null && fmtH(`small`, null, ` ${fmtWaInr(info.monthly_fee)}/mo${info.billing === `wallet` ? ` · wallet` : ``}`));
  return fmtH(`span`, {className: `fmt-wa-cell`, title: tip, "data-testid": `fmt-wa-addon-${tenant.id}`},
    can ? fmtH(`button`, {type: `button`, className: `fmt-wa-open`, onClick: open, "aria-label": `WhatsApp add-on for ${tenant.name}: ${label}. Change`}, badge) : badge,
    edit && fmtH(`span`, {className: `fmt-wa-pop`, role: `dialog`, "aria-label": `WhatsApp add-on for ${tenant.name}`},
      fmtH(`b`, null, `WhatsApp add-on`),
      fmtH(`label`, {className: `fmt-wa-check`}, fmtH(`input`, {type: `checkbox`, checked: on, onChange: e => setOn(e.target.checked)}), ` Switched on`),
      fmtH(`label`, {className: `fmt-wa-fee`}, `Price per month (₹)`, fmtH(`input`, {type: `number`, min: 0, step: 1, value: fee, onChange: e => setFee(e.target.value)})),
      fmtWaBillSelect(bill, setBill),
      bill === `wallet` && fmtH(`small`, {className: `fmt-wa-hint`}, `Taken from their wallet once a month while wallet charging is on in WhatsApp > Settings.`),
      !on && info.enabled && fmtH(`small`, {className: `fmt-wa-note`}, `Their WhatsApp number is paused, not deleted. Switch on again to bring it back.`),
      err && fmtH(`small`, {className: `fmt-wa-err`}, err),
      fmtH(`span`, {className: `fmt-wa-acts`},
        fmtH(`button`, {type: `button`, className: `fmt-wa-cancel`, onClick: () => setEdit(false)}, `Cancel`),
        fmtH(`button`, {type: `button`, className: `fmt-wa-save`, disabled: busy, onClick: save}, busy ? `Saving…` : `Save`))));
}
