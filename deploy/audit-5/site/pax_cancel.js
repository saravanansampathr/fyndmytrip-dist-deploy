// Cancel some travellers on a flight or bus booking (Dec 30 2026). The booker picks who,
// sees an estimate, and our team confirms the final refund with the supplier.
function FmtPaxCancel({booking:b,onDone:done,onClose:close}){
let left=(b.travellers||[]).filter(t=>!t.cancelled&&!t.cancel_requested),[pick,setPick]=(0,x.useState)([]),[quote,setQuote]=(0,x.useState)(null),[reason,setReason]=(0,x.useState)(``),[err,setErr]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
let money=v=>`₹`+parseFloat(v||0).toFixed(2),ids=()=>pick.map(i=>`passenger_ids[]=${i}`).join(`&`);
let toggle=id=>{setQuote(null);setErr(null);setPick(pick.includes(id)?pick.filter(i=>i!==id):[...pick,id])};
async function estimate(){setErr(null);if(!pick.length){setErr(`Choose at least one traveller.`);return}setBusy(!0);try{let{data:r}=await K.get(`/my-bookings/${b.id}/travellers/cancel-quote?`+ids());setQuote(r.data)}catch(e){setErr(q(e))}finally{setBusy(!1)}}
async function send(){setErr(null);setBusy(!0);try{let{data:r}=await K.post(`/my-bookings/${b.id}/travellers/cancel`,{passenger_ids:pick,reason:reason.trim()||void 0});done(r.message)}catch(e){setErr(q(e))}finally{setBusy(!1)}}
return(0,U.jsxs)(`div`,{className:`space-y-2 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm`,"data-testid":`pax-cancel`,children:[
(0,U.jsx)(`div`,{className:`font-semibold text-amber-800`,children:`Which travellers should we cancel?`}),
(0,U.jsx)(`p`,{className:`text-xs text-slate-600`,children:`The others keep their seats. At least one adult has to stay on the booking.`}),
(0,U.jsx)(`fieldset`,{className:`space-y-1`,children:left.map(t=>(0,U.jsxs)(`label`,{className:`flex items-center gap-2`,children:[(0,U.jsx)(`input`,{type:`checkbox`,checked:pick.includes(t.id),onChange:()=>toggle(t.id),"data-testid":`pax-cancel-${t.id}`}),t.name+(t.type&&t.type!==`adult`?` (${t.type})`:``)]},t.id))}),
quote&&(0,U.jsxs)(`div`,{className:`space-y-1 rounded border border-amber-200 bg-white p-2`,"data-testid":`pax-cancel-quote`,children:[
(0,U.jsxs)(`div`,{className:`flex justify-between`,children:[(0,U.jsx)(`span`,{className:`text-slate-600`,children:`Their share of the booking`}),(0,U.jsx)(`span`,{children:money(quote.share_amount)})]}),
(0,U.jsxs)(`div`,{className:`flex justify-between font-semibold`,children:[(0,U.jsx)(`span`,{children:`Estimated refund`+(quote.band_label?` (${quote.band_label})`:``)}),(0,U.jsx)(`span`,{"data-testid":`pax-cancel-estimate`,children:money(quote.estimate_amount)})]}),
(0,U.jsx)(`p`,{className:`text-xs text-slate-600`,children:quote.note}),
(0,U.jsx)(`input`,{className:`w-full rounded border border-slate-300 px-2 py-1`,placeholder:`Reason (optional)`,maxLength:500,value:reason,onChange:e=>setReason(e.target.value),"aria-label":`Reason for cancelling`})]}),
(0,U.jsxs)(`div`,{className:`flex justify-end gap-2`,children:[(0,U.jsx)(J,{variant:`secondary`,onClick:close,children:`Back`}),quote?(0,U.jsx)(J,{onClick:send,disabled:busy,className:`bg-red-600 hover:bg-red-700`,children:busy?`Sending…`:`Cancel these travellers`}):(0,U.jsx)(J,{onClick:estimate,disabled:busy||!pick.length,children:busy?`Checking…`:`See refund estimate`})]}),
(0,U.jsx)(Jp,{message:err})]})}
