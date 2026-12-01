/* ---------- international card markup (Stripe) ---------- */
// Before an international card payment: show the extra card fee and what the
// card is charged in the customer's currency, and let them go back.
function fmtCfMoney(v,c){try{return new Intl.NumberFormat(`en-IN`,{style:`currency`,currency:c||`INR`,maximumFractionDigits:2}).format(Number(v||0))}catch(_){return`${c||``} ${Number(v||0).toFixed(2)}`}}
async function fmtCardFeeConfirm(id,currency){
let{data:r}=await K.get(`/payments/quote`,{params:{booking_id:Number(id),method:`international_card`,currency:currency||void 0}});
let q=r.data||{},fee=Number(q.card_fee||0);
if(!(fee>0)&&(!q.charge_currency||q.charge_currency===q.base_currency))return q;
return new Promise((ok,bad)=>{
let w=document.createElement(`div`);w.setAttribute(`role`,`dialog`);w.setAttribute(`aria-modal`,`true`);w.setAttribute(`data-card-fee-dialog`,``);
w.style.cssText=`position:fixed;inset:0;z-index:9999;display:flex;align-items:center;justify-content:center;background:rgba(15,23,42,.55);padding:16px`;
let cur=q.charge_currency&&q.charge_currency!==q.base_currency?`<p style="margin:8px 0 0;font-size:14px;color:#334155">Your card is charged <b>${q.charge_currency} ${Number(q.charge_amount).toLocaleString(`en`,{minimumFractionDigits:2,maximumFractionDigits:3})}</b> at today's rate.</p>`:``;
w.innerHTML=`<div style="max-width:420px;width:100%;background:#fff;border-radius:14px;padding:20px;box-shadow:0 20px 50px rgba(0,0,0,.25);font-family:inherit"><h3 style="margin:0 0 6px;font-size:18px;font-weight:700;color:#0b2545">Pay with an international card</h3>`+
(fee>0?`<p style="margin:0;font-size:14px;color:#334155">Cards issued outside India have an international card fee of <b>${fmtCfMoney(fee,q.base_currency)}</b>.</p><div style="margin-top:10px;display:flex;justify-content:space-between;font-weight:700;border-top:1px solid #e2e8f0;padding-top:8px"><span>New total</span><span data-card-fee-total>${fmtCfMoney(q.booking_total,q.base_currency)}</span></div>`:``)+
cur+(q.test_mode?`<p style="margin:8px 0 0;font-size:12px;color:#b45309">Test mode: no real money is taken.</p>`:``)+
`<div style="margin-top:16px;display:flex;gap:8px;justify-content:flex-end"><button type="button" data-cf-back style="padding:8px 14px;border-radius:8px;border:1px solid #cbd5e1;background:#fff">Choose another method</button><button type="button" data-cf-ok style="padding:8px 14px;border-radius:8px;border:0;background:#0b2545;color:#fff;font-weight:600">Continue to pay</button></div></div>`;
let done=v=>{w.remove();v?ok(q):bad(Error(`Payment not started. Your booking is still on hold, so you can choose another method.`))};
w.querySelector(`[data-cf-ok]`).onclick=()=>done(!0);w.querySelector(`[data-cf-back]`).onclick=()=>done(!1);
document.body.appendChild(w);w.querySelector(`[data-cf-ok]`).focus()})}
// Admin → International card markup: extra margin per service and currency.
function FmtCardFeesPage(){
let[d,setD]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[f,setF]=(0,x.useState)({module:``,currency:``,audience:`all`,percent:`3.5`,fixed_amount:`0`,min_fee:`0`,max_fee:``,is_active:!0,notes:``}),[edit,setEdit]=(0,x.useState)(null),[pv,setPv]=(0,x.useState)({module:`flight`,currency:`USD`,audience:`b2c`,amount:`25000`}),[pr,setPr]=(0,x.useState)(null);
let load=()=>K.get(`/admin/card-fee-rules`).then(r=>setD(r.data)).catch(e=>setM({ok:!1,text:q(e)}));
(0,x.useEffect)(()=>{load()},[]);
let up=(k,v)=>setF(o=>({...o,[k]:v}));
async function save(){setM(null);let body={...f,module:f.module||null,currency:f.currency||null,max_fee:f.max_fee===``?null:f.max_fee};try{edit?await K.put(`/admin/card-fee-rules/${edit}`,body):await K.post(`/admin/card-fee-rules`,body);setM({ok:!0,text:`Saved.`});setEdit(null);load()}catch(e){setM({ok:!1,text:q(e)})}}
async function del(id){if(!confirm(`Delete this rule?`))return;try{await K.delete(`/admin/card-fee-rules/${id}`);load()}catch(e){setM({ok:!1,text:q(e)})}}
async function preview(){try{let{data:r}=await K.post(`/admin/card-fee-rules/preview`,{...pv,currency:pv.currency||null});setPr(r.data)}catch(e){setM({ok:!1,text:q(e)})}}
let o=d?.options||{modules:[],currencies:[],audiences:{}};
let sel=(v,on,opts,all)=>fmtAsH(`select`,{className:fmtAsIn,value:v,onChange:e=>on(e.target.value)},all&&fmtAsH(`option`,{value:``},all),...opts.map(([k,l])=>fmtAsH(`option`,{key:k,value:k},l)));
let fld=(l,c)=>fmtAsH(`label`,{className:`block text-xs font-medium text-slate-600`},l,c);
let modName=v=>v?v[0].toUpperCase()+v.slice(1):`Every service`;
return fmtAsH(`div`,{className:`mx-auto max-w-5xl space-y-5`,"data-card-fees":``},
fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`International card markup`),fmtAsH(`p`,{className:`mt-1 text-sm text-slate-600`},`Extra margin added when a customer pays with a card issued outside India (Stripe), because those gateway and currency fees are higher. Set it per service and per currency; the most specific rule wins (service + currency, then service, then currency, then everything). Direct customers see it inside the Base Fare; partners see it in the convenience fee with GST. Not added when a partner's own gateway takes the payment. Stripe keys go in Payment & notification gateways.`)),
fmtAsMsg(m),
fmtAsH(X,{className:`space-y-3`},fmtAsH(`h3`,{className:`text-base font-semibold text-brand-navy`},edit?`Edit rule`:`Add a rule`),
fmtAsH(`div`,{className:`grid grid-cols-2 gap-3 md:grid-cols-4`},
fld(`Service`,sel(f.module,v=>up(`module`,v),o.modules.map(k=>[k,modName(k)]),`Every service`)),
fld(`Charge currency`,sel(f.currency,v=>up(`currency`,v),o.currencies.filter(c=>c!==`INR`).map(c=>[c,c]),`Every currency`)),
fld(`Who`,sel(f.audience,v=>up(`audience`,v),Object.entries(o.audiences||{}))),
fld(`Percent of card amount`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,step:`0.01`,min:0,max:25,value:f.percent,onChange:e=>up(`percent`,e.target.value),"data-cf-percent":``})),
fld(`Plus fixed (₹)`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,min:0,value:f.fixed_amount,onChange:e=>up(`fixed_amount`,e.target.value)})),
fld(`Minimum fee (₹)`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,min:0,value:f.min_fee,onChange:e=>up(`min_fee`,e.target.value)})),
fld(`Maximum fee (₹, optional)`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,min:0,value:f.max_fee,onChange:e=>up(`max_fee`,e.target.value)})),
fld(`Active`,fmtAsH(`select`,{className:fmtAsIn,value:f.is_active?`1`:`0`,onChange:e=>up(`is_active`,e.target.value===`1`)},fmtAsH(`option`,{value:`1`},`On`),fmtAsH(`option`,{value:`0`},`Off`)))),
fld(`Note`,fmtAsH(`input`,{className:fmtAsIn,value:f.notes||``,maxLength:190,onChange:e=>up(`notes`,e.target.value)})),
fmtAsH(`div`,{className:`flex gap-2`},fmtAsH(J,{onClick:save,"data-cf-save":``},edit?`Save changes`:`Add rule`),edit&&fmtAsH(J,{variant:`secondary`,onClick:()=>setEdit(null)},`Cancel`))),
fmtAsH(X,{className:`overflow-x-auto`},fmtAsH(`table`,{className:`w-full text-sm`},fmtAsH(`thead`,{},fmtAsH(`tr`,{className:`text-left text-xs uppercase text-slate-500`},fmtAsH(`th`,{className:`py-2`},`Service`),fmtAsH(`th`,{},`Currency`),fmtAsH(`th`,{},`Who`),fmtAsH(`th`,{},`Markup`),fmtAsH(`th`,{},`Min / max`),fmtAsH(`th`,{},`Status`),fmtAsH(`th`,{},``))),
fmtAsH(`tbody`,{},...(d?.data||[]).map(r=>fmtAsH(`tr`,{key:r.id,className:`border-t border-slate-100`,"data-cf-row":r.id},fmtAsH(`td`,{className:`py-2`},modName(r.module)),fmtAsH(`td`,{},r.currency||`Every currency`),fmtAsH(`td`,{},o.audiences?.[r.audience]||r.audience),fmtAsH(`td`,{},`${Number(r.percent)}%${Number(r.fixed_amount)>0?` + ₹${Number(r.fixed_amount)}`:``}`),fmtAsH(`td`,{},`${Number(r.min_fee)>0?`₹${Number(r.min_fee)}`:`–`} / ${r.max_fee?`₹${Number(r.max_fee)}`:`–`}`),fmtAsH(`td`,{},r.is_active?`On`:`Off`),
fmtAsH(`td`,{className:`whitespace-nowrap text-right`},fmtAsH(`button`,{className:`text-brand-teal hover:underline`,onClick:()=>{setEdit(r.id);setF({module:r.module||``,currency:r.currency||``,audience:r.audience,percent:String(r.percent),fixed_amount:String(r.fixed_amount),min_fee:String(r.min_fee),max_fee:r.max_fee?String(r.max_fee):``,is_active:!!r.is_active,notes:r.notes||``});window.scrollTo(0,0)}},`Edit`),` `,fmtAsH(`button`,{className:`ml-3 text-red-600 hover:underline`,onClick:()=>del(r.id)},`Delete`))))),
!(d?.data||[]).length&&fmtAsH(`p`,{className:`py-3 text-sm text-slate-500`},d?`No rules: international cards pay the normal price.`:`Loading…`))),
fmtAsH(X,{className:`space-y-3`},fmtAsH(`h3`,{className:`text-base font-semibold text-brand-navy`},`Try it`),
fmtAsH(`div`,{className:`grid grid-cols-2 gap-3 md:grid-cols-5`},fld(`Service`,sel(pv.module,v=>setPv({...pv,module:v}),o.modules.map(k=>[k,modName(k)]))),fld(`Currency`,sel(pv.currency,v=>setPv({...pv,currency:v}),o.currencies.map(c=>[c,c]))),fld(`Who`,sel(pv.audience,v=>setPv({...pv,audience:v}),[[`b2c`,`Direct customer`],[`b2b`,`Partner`]])),fld(`Card amount (₹)`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:pv.amount,onChange:e=>setPv({...pv,amount:e.target.value})})),fmtAsH(`div`,{className:`flex items-end`},fmtAsH(J,{onClick:preview,"data-cf-preview":``},`Work it out`))),
pr&&fmtAsH(`p`,{className:`text-sm`,"data-cf-result":``},`International card fee `,fmtAsH(`b`,{},`₹${Number(pr.fee).toLocaleString(`en-IN`,{minimumFractionDigits:2})}`),` · customer pays `,fmtAsH(`b`,{},`₹${Number(pr.total).toLocaleString(`en-IN`,{minimumFractionDigits:2})}`),pr.rule_id?``:` (no rule matches)`)))}
