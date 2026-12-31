// Interest on overdue partner credit (Dec 31 2026). Partner terms: 18% a year from
// the due date until paid. Staff see what has built up on the Credit page and charge
// or waive it there (money approvals apply); partners see it on their wallet page.
function FmtCreditDueCell({w}){
let qc=__QC__(),oi=w.overdue_interest||{},amt=parseFloat(oi.amount||0),[open,setOpen]=(0,x.useState)(null),[reason,setReason]=(0,x.useState)(``),[busy,setBusy]=(0,x.useState)(!1),[msg,setMsg]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null);
let rs=v=>`₹`+parseFloat(v||0).toLocaleString(`en-IN`,{minimumFractionDigits:2,maximumFractionDigits:2});
async function go(kind){setBusy(!0);setErr(null);try{let{data:r}=await K.post(`/credit/${w.owner_id}/interest/${kind}`,kind===`waive`?{reason:reason.trim()}:{});setMsg(r.message||`Done.`);setOpen(null);setReason(``);qc.invalidateQueries({queryKey:[`credit-accounts`]})}catch(e){setErr(q(e))}finally{setBusy(!1)}}
return(0,U.jsxs)(`div`,{className:`space-y-1`,"data-testid":`credit-due-${w.owner_id}`,children:[
(0,U.jsx)(`div`,{children:w.credit_next_due_at?new Date(w.credit_next_due_at).toLocaleDateString():`—`}),
amt>0&&(0,U.jsx)(`div`,{className:`text-xs font-medium text-amber-700`,children:rs(amt)+` interest, `+oi.days+(oi.days===1?` day`:` days`)+` at `+oi.rate_percent+`% a year`}),
amt>0&&open===null&&(0,U.jsxs)(`div`,{className:`flex gap-2 text-xs`,children:[(0,U.jsx)(`button`,{type:`button`,className:`font-semibold text-brand-navy underline`,onClick:()=>setOpen(`charge`),children:`Charge`}),(0,U.jsx)(`button`,{type:`button`,className:`text-slate-600 underline`,onClick:()=>setOpen(`waive`),children:`Waive`})]}),
open&&(0,U.jsxs)(`div`,{className:`space-y-1 rounded bg-slate-50 p-2 text-xs`,children:[
(0,U.jsx)(`div`,{children:open===`charge`?`Charge `+rs(amt)+` to this wallet? The partner gets the usual wallet email.`:`Waive `+rs(amt)+`? No money moves.`}),
open===`waive`&&(0,U.jsx)(`input`,{value:reason,maxLength:255,placeholder:`Reason (kept with the record)`,onChange:e=>setReason(e.target.value),className:`w-full rounded border border-slate-300 px-2 py-1`}),
(0,U.jsxs)(`div`,{className:`flex gap-2`,children:[(0,U.jsx)(`button`,{type:`button`,disabled:busy||(open===`waive`&&!reason.trim()),onClick:()=>go(open),className:`rounded bg-brand-navy px-2 py-1 font-semibold text-white disabled:opacity-50`,children:busy?`Saving…`:open===`charge`?`Charge it`:`Waive it`}),(0,U.jsx)(`button`,{type:`button`,onClick:()=>{setOpen(null);setErr(null)},className:`px-2 py-1 text-slate-600`,children:`Back`})]})]}),
msg&&(0,U.jsx)(`div`,{className:`text-xs text-emerald-700`,role:`status`,children:msg}),
err&&(0,U.jsx)(`div`,{className:`text-xs text-red-600`,role:`alert`,children:err})]})}
function FmtMyCreditInterest({w}){
let oi=w&&w.overdue_interest||{},amt=parseFloat(oi.amount||0);if(!(amt>0))return null;
return(0,U.jsx)(`p`,{className:`mt-2 rounded-md bg-amber-50 p-2 text-xs text-amber-800`,"data-testid":`my-credit-interest`,children:`Interest on overdue credit so far: ₹`+amt.toLocaleString(`en-IN`,{minimumFractionDigits:2,maximumFractionDigits:2})+` (`+oi.days+(oi.days===1?` day`:` days`)+` at `+oi.rate_percent+`% a year from the due date). Paying the overdue amount stops it growing.`})}
