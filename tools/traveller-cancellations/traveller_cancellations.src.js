// Staff page: travellers that bookers asked to cancel on their own (Dec 30 2026).
// Staff cancel them with the airline or bus operator, then confirm the refund the
// supplier gave back. Confirming goes through money approvals when they are on.
function FmtTravellerCancellationsPage(){kY(`Traveller cancellations`);
let [status,setStatus]=(0,x.useState)(`requested`),[rows,setRows]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null),[open,setOpen]=(0,x.useState)(null),[amt,setAmt]=(0,x.useState)(``),[note,setNote]=(0,x.useState)(``),[busy,setBusy]=(0,x.useState)(!1),[msg,setMsg]=(0,x.useState)(null);
let money=(v,c)=>(c&&c!==`INR`?c+` `:`₹`)+parseFloat(v||0).toLocaleString(`en-IN`,{minimumFractionDigits:2,maximumFractionDigits:2});
async function load(){setErr(null);try{let{data:r}=await K.get(`/reports/traveller-cancellations`,{params:{status}});setRows(r.data)}catch(e){setErr(q(e));setRows([])}}
(0,x.useEffect)(()=>{setRows(null);load()},[status]);
let start=(r,kind)=>{setMsg(null);setErr(null);setOpen({id:r.id,kind});setAmt(kind===`confirm`?String(r.estimate_amount):``);setNote(``)};
async function decide(r){setErr(null);setBusy(!0);try{let res=open.kind===`confirm`?await K.post(`/reports/traveller-cancellations/${r.id}/confirm`,{refund_amount:amt,note:note.trim()||void 0}):await K.post(`/reports/traveller-cancellations/${r.id}/reject`,{reason:note.trim()});setMsg(res.data.message);setOpen(null);load()}catch(e){setErr(q(e))}finally{setBusy(!1)}}
let tabs=[[`requested`,`Waiting`],[`confirmed`,`Refunded`],[`rejected`,`Closed`],[`all`,`All`]];
return(0,U.jsxs)(`div`,{className:`mx-auto max-w-4xl space-y-4`,"data-testid":`traveller-cancellations`,children:[
(0,U.jsx)(`h1`,{className:`text-xl font-bold text-slate-900`,children:`Traveller cancellations`}),
(0,U.jsx)(`p`,{className:`text-sm text-slate-600`,children:`Travellers and agents asked to cancel some travellers on these bookings. Cancel them with the airline or bus operator first, then confirm the refund the supplier gave back. The rest of the booking stays as it is.`}),
(0,U.jsx)(`div`,{className:`flex flex-wrap gap-2`,role:`tablist`,children:tabs.map(([v,l])=>(0,U.jsx)(`button`,{type:`button`,role:`tab`,"aria-selected":status===v,onClick:()=>setStatus(v),className:`rounded-full px-3 py-1 text-sm `+(status===v?`bg-slate-900 text-white`:`bg-slate-100 text-slate-700`),children:l},v))}),
msg&&(0,U.jsx)(`div`,{className:`rounded-md bg-emerald-50 p-3 text-sm text-emerald-700`,role:`status`,children:msg}),
(0,U.jsx)(Jp,{message:err}),
rows===null?(0,U.jsx)(`p`,{className:`text-sm text-slate-500`,children:`Loading…`}):rows.length===0?(0,U.jsx)(`p`,{className:`text-sm text-slate-500`,children:`Nothing here.`}):
rows.map(r=>(0,U.jsxs)(`div`,{className:`space-y-2 rounded-lg border border-slate-200 bg-white p-4 text-sm`,"data-testid":`tc-row-${r.id}`,children:[
(0,U.jsxs)(`div`,{className:`flex flex-wrap items-baseline justify-between gap-2`,children:[(0,U.jsx)(`span`,{className:`font-semibold text-slate-900`,children:(r.booking_code||`#`+r.booking_id)+(r.module?` · `+r.module:``)+(r.travel_date?` · travels `+r.travel_date:``)}),(0,U.jsx)(`span`,{className:`text-xs text-slate-500`,children:r.status===`requested`?`Asked `+new Date(r.requested_at).toLocaleString(`en-IN`,{dateStyle:`medium`,timeStyle:`short`}):r.status})]}),
(0,U.jsx)(`div`,{children:`Cancel: `+(r.passengers||[]).join(`, `)}),
(0,U.jsx)(`div`,{className:`text-slate-600`,children:`Estimate shown to them: `+money(r.estimate_amount,r.currency)+(r.confirmed_amount!==null?` · refunded `+money(r.confirmed_amount,r.currency):``)+` · refund to `+(r.refund_to===`source`?`card / UPI`:`wallet`)}),
r.reason&&(0,U.jsx)(`div`,{className:`text-slate-600`,children:`Their reason: `+r.reason}),
r.requested_by&&(0,U.jsx)(`div`,{className:`text-xs text-slate-500`,children:`Asked by `+r.requested_by.name}),
r.decision_note&&(0,U.jsx)(`div`,{className:`text-xs text-slate-500`,children:`Note: `+r.decision_note}),
r.status===`requested`&&open?.id!==r.id&&(0,U.jsxs)(`div`,{className:`flex justify-end gap-2`,children:[(0,U.jsx)(J,{variant:`secondary`,onClick:()=>start(r,`reject`),children:`Close without cancelling`}),(0,U.jsx)(J,{onClick:()=>start(r,`confirm`),children:`Confirm refund`})]}),
open?.id===r.id&&(0,U.jsxs)(`div`,{className:`space-y-2 rounded-md bg-slate-50 p-3`,children:[
open.kind===`confirm`&&(0,U.jsxs)(`label`,{className:`block`,children:[(0,U.jsx)(`span`,{className:`text-xs font-semibold text-slate-700`,children:`Refund the supplier gave back (`+(r.currency||`INR`)+`)`+(r.max_refund!==null&&r.max_refund!==void 0?` · at most `+money(r.max_refund,r.currency):``)}),(0,U.jsx)(`input`,{type:`number`,min:`0`,step:`0.01`,max:r.max_refund||void 0,value:amt,onChange:e=>setAmt(e.target.value),className:`mt-1 w-full rounded border border-slate-300 px-2 py-1`})]}),
(0,U.jsxs)(`label`,{className:`block`,children:[(0,U.jsx)(`span`,{className:`text-xs font-semibold text-slate-700`,children:open.kind===`confirm`?`Note (optional)`:`Why it can't be cancelled (the booker sees this)`}),(0,U.jsx)(`input`,{value:note,maxLength:500,onChange:e=>setNote(e.target.value),className:`mt-1 w-full rounded border border-slate-300 px-2 py-1`})]}),
(0,U.jsxs)(`div`,{className:`flex justify-end gap-2`,children:[(0,U.jsx)(J,{variant:`secondary`,onClick:()=>setOpen(null),children:`Back`}),(0,U.jsx)(J,{onClick:()=>decide(r),disabled:busy||(open.kind===`confirm`?amt===``:!note.trim()),className:open.kind===`reject`?`bg-slate-700`:``,children:busy?`Saving…`:open.kind===`confirm`?`Refund and mark cancelled`:`Close it`})]})]})]},r.id))]})}
