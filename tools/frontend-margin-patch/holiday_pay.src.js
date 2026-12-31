function FmtChargeNote({amount:a}){let c=Zf(),v=parseFloat(a||0);if(!v||c.currency===c.base||c.isLoading)return null;return(0,U.jsxs)(`p`,{className:`rounded-md bg-sky-50 px-3 py-2 text-xs text-sky-800`,"data-testid":`charge-note`,children:[`Your card will be charged `,(0,U.jsx)(`strong`,{children:c.format(v)+` `+c.currency}),` (₹${v.toFixed(2)}) at today's rate. Change the currency at the top of the page to pay in another one.`]})}
function FmtHolidayPay({booking:b0,onPaid:done,base:base=`holiday-bookings`,next:next=`Our holidays team will send your vouchers before travel.`,title:title=`Pay for your holiday`}){
// Points used at checkout change the money fields only; the status stays the parent's.
let[ptsB,setPtsB]=(0,x.useState)(null),b=ptsB&&ptsB.id===b0.id?{...b0,total_amount:ptsB.total_amount,loyalty_points_used:ptsB.loyalty_points_used,loyalty_discount:ptsB.loyalty_discount}:b0;
let total=parseFloat(b.total_amount||b.gross_amount||0),
[wal,setWal]=(0,x.useState)(null),[useW,setUseW]=(0,x.useState)(!0),[amt,setAmt]=(0,x.useState)(null),
[pay,setPay]=(0,x.useState)(null),[meth,setMeth]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
(0,x.useEffect)(()=>{Up().then(w=>{setWal(w);let bal=parseFloat(w?.balance??0);setAmt(Math.min(bal,total).toFixed(2))}).catch(()=>setAmt(`0`))},[]);
// Bring the payment step into view: the booking card scrolls inside itself, so it can sit below the fold.
(0,x.useEffect)(()=>{let t=setTimeout(()=>{let el=document.querySelector(`.fmt-hpay`);el&&el.scrollIntoView({block:`nearest`,behavior:`smooth`})},60);return()=>clearTimeout(t)},[b.status,!!pay]);
if(b.status!==`held`)return(0,U.jsxs)(X,{className:`fmt-hpay mt-3 space-y-1 border-emerald-200 bg-emerald-50`,"data-testid":`holiday-paid`,children:[(0,U.jsx)(`div`,{className:`text-sm font-semibold text-emerald-700`,children:`✓ Payment received — booking confirmed`}),(0,U.jsxs)(`div`,{className:`text-xs text-slate-600`,children:[`Booking ID `,b.booking_code||b.booking_reference.slice(0,8),` · Total paid ₹`,total.toFixed(2)]}),(0,U.jsx)(`div`,{className:`text-xs text-slate-500`,children:`${next} You can find this booking under My Trips.`})]});
let bal=parseFloat(wal?.balance??0),fromW=useW?Math.max(0,Math.min(parseFloat(amt||0)||0,bal,total)):0,rest=Math.max(0,total-fromW);
async function go(){setErr(null);setBusy(!0);try{let{data:r}=await K.post(`/${base}/${b.id}/confirm`,{wallet_amount:fromW.toFixed(2)});if(r.requires_payment){setPay(r.payment)}else done(r.data)}catch(e){setErr(q(e))}finally{setBusy(!1)}}
async function finish(){setErr(null);if(!meth){setErr(`Choose a payment method.`);return}setBusy(!0);try{let{data:r}=await K.post(`/${base}/${b.id}/pay`,{method:meth});done(r.data)}catch(e){setErr(q(e))}finally{setBusy(!1)}}
return(0,U.jsxs)(X,{className:`fmt-hpay mt-3 space-y-3`,"data-testid":`holiday-pay`,children:[
(0,U.jsx)(`div`,{className:`text-sm font-semibold text-brand-navy`,children:title}),
...[[`GST (${b.metadata?.package_gst_rate}%)`,b.metadata?.package_gst_amount,`pay-gst`],[`TCS (${b.metadata?.tcs_rate}%) on overseas tour package`,b.metadata?.tcs_amount,`pay-tcs`]].filter(r=>parseFloat(r[1]||0)>0).map(r=>(0,U.jsxs)(`div`,{className:`flex items-center justify-between text-xs text-slate-500`,"data-testid":r[2],children:[(0,U.jsx)(`span`,{children:r[0]}),(0,U.jsxs)(`span`,{children:[`₹`,parseFloat(r[1]).toFixed(2)]})]},r[2])),
(0,U.jsxs)(`div`,{className:`flex items-center justify-between text-sm`,children:[(0,U.jsx)(`span`,{className:`text-slate-500`,children:`Total payable`}),(0,U.jsxs)(`span`,{className:`font-bold text-brand-navy`,children:[`₹`,total.toFixed(2)]})]}),
!pay&&(0,U.jsx)(FmtPointsBox,{booking:b,onBooking:setPtsB}),
pay?(0,U.jsxs)(U.Fragment,{children:[
(0,U.jsxs)(`p`,{className:`text-xs text-slate-500`,children:[`₹`,parseFloat(pay.wallet_amount_applied||0).toFixed(2),` from your wallet once payment is confirmed · ₹`,parseFloat(pay.amount).toFixed(2),` via payment gateway (transaction #`,pay.transaction_id,`)`]}),(0,U.jsx)(FmtChargeNote,{amount:pay.amount}),
(0,U.jsx)(`div`,{className:`grid grid-cols-2 gap-2`,children:(pay.available_methods??[]).map(m=>(0,U.jsx)(`button`,{type:`button`,onClick:()=>setMeth(m.method),className:`rounded-md border px-2 py-2 text-xs ${meth===m.method?`border-brand-teal bg-brand-teal/5 ring-1 ring-brand-teal`:`border-slate-300`}`,children:(Yne[m.method]?.icon??``)+` `+(bf[m.method]??m.method)},m.method))}),
(0,U.jsx)(`p`,{className:`text-xs text-slate-400`,children:`In production this step opens the payment gateway's hosted checkout and returns here once it calls back.`}),
(0,U.jsx)(J,{className:`w-full`,onClick:finish,disabled:busy,children:busy?`Confirming…`:`I've completed payment`})]}):(0,U.jsxs)(U.Fragment,{children:[
(0,U.jsxs)(`label`,{className:`flex items-center gap-2 text-sm`,children:[(0,U.jsx)(`input`,{type:`checkbox`,checked:useW,onChange:e=>setUseW(e.target.checked)}),`Use my wallet balance`,(0,U.jsxs)(`span`,{className:`text-xs text-slate-400`,children:[`(₹`,bal.toFixed(2),` available)`]})]}),
useW&&(0,U.jsx)(`input`,{type:`number`,min:0,step:`0.01`,value:amt??``,onChange:e=>setAmt(e.target.value),"aria-label":`Amount from wallet`,className:`w-full rounded-md border border-slate-300 px-2 py-1 text-sm`}),
(0,U.jsxs)(`div`,{className:`text-xs text-slate-500`,children:[`From wallet ₹`,fromW.toFixed(2),` · Via payment gateway ₹`,rest.toFixed(2)]}),
(0,U.jsx)(J,{className:`w-full`,onClick:go,disabled:busy||amt===null,children:busy?`Processing…`:rest>0?`Proceed to payment gateway`:`Pay ₹${total.toFixed(2)} from wallet`})]}),
(0,U.jsx)(Jp,{message:err})]})}

function FmtVisaApply({product:p}){
let user=Xs(e=>e.auth.user),[date,setDate]=(0,x.useState)(``),[apps,setApps]=(0,x.useState)([{name:``,passport_number:``,date_of_birth:``,passport_issue_date:``,passport_expiry_date:``}]),[bk,setBk]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
if(!user)return(0,U.jsxs)(`div`,{className:`mt-2 rounded-md bg-slate-50 p-3 text-xs text-slate-600`,"data-testid":`visa-login`,children:[`Please `,(0,U.jsx)(`a`,{href:`/login`,className:`font-medium text-brand-teal-dark underline`,children:`sign in`}),` to apply for this visa.`]});
if(bk)return(0,U.jsx)(FmtHolidayPay,{booking:bk,onPaid:setBk,base:`visa-bookings`,title:`Pay for your visa application`,next:`Our visa team will email you the document checklist and keep you posted until the visa is issued.`});
let set=(i,k,v)=>setApps(a=>a.map((r,j)=>j===i?{...r,[k]:v}:r));
async function go(){setErr(null);if(!date){setErr(`Choose your travel date.`);return}let list=apps.filter(a=>a.name.trim());if(!list.length||list.some(a=>!a.passport_number.trim())){setErr(`Enter each applicant's name and passport number.`);return}for(let i=0;i<list.length;i++){let pe=fmtPaxPassportProblem(list[i],date);if(pe){setErr(`Applicant ${i+1}: ${pe}.`);return}if(list[i].date_of_birth&&list[i].date_of_birth>=fmtPaxToday()){setErr(`Applicant ${i+1}: date of birth can't be today or a future date.`);return}}list=list.map(a=>{let o={...a};for(let k of[`date_of_birth`,`passport_issue_date`])if(!o[k])delete o[k];return o});setBusy(!0);try{let{data:r}=await K.post(`/visa/${p.id}/applications`,{travel_date:date,applicants:list});setBk(r.data)}catch(e){setErr(q(e))}finally{setBusy(!1)}}
let est=parseFloat(p.sell_price||0)*Math.max(1,apps.filter(a=>a.name.trim()).length);
return(0,U.jsxs)(`div`,{className:`mt-2 space-y-2 border-t border-slate-100 pt-2`,"data-testid":`visa-apply`,children:[
(0,U.jsx)(`label`,{className:`block text-xs font-medium text-slate-600`,children:`Travel date`}),
(0,U.jsx)(`input`,{type:`date`,value:date,onChange:e=>setDate(e.target.value),"aria-label":`Travel date`,className:`w-full rounded-md border border-slate-300 px-2 py-1 text-sm`}),
(0,U.jsxs)(`div`,{className:`flex items-center justify-between`,children:[(0,U.jsx)(`span`,{className:`text-xs font-medium text-slate-600`,children:`Applicants`}),(0,U.jsx)(`button`,{type:`button`,onClick:()=>setApps(a=>[...a,{name:``,passport_number:``,date_of_birth:``,passport_issue_date:``,passport_expiry_date:``}]),className:`text-xs font-medium text-brand-teal-dark hover:underline`,children:`+ Add applicant`})]}),
apps.map((a,i)=>(0,U.jsxs)(`div`,{className:`space-y-1 rounded-md border border-slate-100 p-2`,"data-testid":`visa-applicant`,children:[(0,U.jsxs)(`div`,{className:`flex gap-1`,children:[(0,U.jsx)(`input`,{placeholder:`Full name (as on passport)`,value:a.name,onChange:e=>set(i,`name`,e.target.value),className:`min-w-0 flex-1 rounded-md border border-slate-300 px-2 py-1 text-sm`}),(0,U.jsx)(`input`,{placeholder:`Passport no.`,value:a.passport_number,onChange:e=>set(i,`passport_number`,e.target.value.toUpperCase()),className:`w-28 rounded-md border border-slate-300 px-2 py-1 text-sm`}),apps.length>1&&(0,U.jsx)(`button`,{type:`button`,onClick:()=>setApps(x2=>x2.filter((r,j)=>j!==i)),className:`text-xs text-red-600`,children:`✕`})]}),
(0,U.jsxs)(`div`,{className:`grid grid-cols-3 gap-1`,children:[[`date_of_birth`,`Date of birth`,{min:`1900-01-02`,max:fmtPaxShift(fmtPaxToday(),0,0,-1)}],[`passport_issue_date`,`Passport issued`,{max:fmtPaxToday()}],[`passport_expiry_date`,`Passport expiry *`,{min:fmtPaxMinExpiry(date||fmtPaxToday())}]].map(([k,l,lim])=>(0,U.jsxs)(`label`,{className:`block text-[11px] text-slate-500`,children:[l,(0,U.jsx)(`input`,{type:`date`,...lim,value:a[k]||``,onChange:e=>set(i,k,e.target.value),"aria-label":`Applicant ${i+1} ${l}`,className:`w-full rounded-md border border-slate-300 px-1 py-1 text-xs`})]},k))})]},i)),
date&&(0,U.jsx)(FmtPaxPassportNote,{last:date,what:`travel date`}),
(0,U.jsxs)(`div`,{className:`flex items-center justify-between text-sm`,children:[(0,U.jsx)(`span`,{className:`text-slate-500`,children:`Estimated total`}),(0,U.jsxs)(`span`,{className:`font-bold text-brand-navy`,children:[`₹`,est.toFixed(2)]})]}),
(0,U.jsx)(J,{className:`w-full`,onClick:go,disabled:busy,children:busy?`Submitting…`:`Continue to payment`}),
(0,U.jsx)(Jp,{message:err})]})}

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
function FmtTripActions({booking:b}){
let qc=vr(),[mode,setMode]=(0,x.useState)(null),[quote,setQuote]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[done,setDone]=(0,x.useState)(null),[refundTo,setRefundTo]=(0,x.useState)(`wallet`);
let refresh=()=>{qc.invalidateQueries({queryKey:[`my-bookings`]});qc.invalidateQueries({queryKey:[`wallet`]})};
if(done)return(0,U.jsx)(`div`,{className:`mt-4 rounded-md bg-emerald-50 p-3 text-sm font-medium text-emerald-700`,"data-testid":`trip-action-done`,children:done});
let paxNotes=(b.travellers||[]).filter(t=>t.cancelled||t.cancel_requested);
if(!b.pay_path&&!b.can_cancel&&!b.can_cancel_travellers&&!paxNotes.length)return null;
let money=v=>`₹`+parseFloat(v||0).toFixed(2);
async function openCancel(){setErr(null);setBusy(!0);try{let{data:r}=await K.get(`/my-bookings/${b.id}/cancellation-quote`);setQuote(r.data);setMode(`cancel`)}catch(e){setErr(q(e))}finally{setBusy(!1)}}
async function doCancel(){setErr(null);setBusy(!0);try{let{data:r}=await K.post(`/my-bookings/${b.id}/cancel`,{refund_to:refundTo});setDone(r.message);refresh()}catch(e){setErr(q(e))}finally{setBusy(!1)}}
return(0,U.jsxs)(`div`,{className:`mt-4 space-y-3 border-t border-slate-100 pt-4`,"data-testid":`trip-actions`,children:[
paxNotes.length>0&&(0,U.jsx)(`ul`,{className:`space-y-1 text-xs`,"data-testid":`pax-cancel-status`,children:paxNotes.map(t=>(0,U.jsx)(`li`,{className:t.cancelled?`text-slate-500 line-through`:`text-amber-700`,children:t.name+(t.cancelled?` · cancelled`:` · cancellation asked, our team is confirming the refund`)},t.id))}),
mode===`pax`&&(0,U.jsx)(FmtPaxCancel,{booking:b,onClose:()=>setMode(null),onDone:m=>{setDone(m);refresh()}}),
mode===`pay`&&(0,U.jsx)(FmtHolidayPay,{booking:{...b,status:`held`},base:b.pay_path,title:`Complete your payment`,next:`Your booking is confirmed.`,onPaid:()=>{setDone(`✓ Payment received — your booking is confirmed.`);refresh()}}),
mode===`cancel`&&quote&&(0,U.jsxs)(`div`,{className:`space-y-2 rounded-md border border-red-200 bg-red-50 p-3 text-sm`,"data-testid":`cancel-quote`,children:[
(0,U.jsx)(`div`,{className:`font-semibold text-red-700`,children:`Cancel this booking?`}),
quote.paid?(0,U.jsxs)(U.Fragment,{children:[
(0,U.jsxs)(`div`,{className:`flex justify-between`,children:[(0,U.jsx)(`span`,{className:`text-slate-600`,children:`Cancellation charge`+(quote.band_label?` (${quote.band_label})`:``)}),(0,U.jsx)(`span`,{children:money(quote.fee_amount)})]}),
parseFloat(quote.cashback_deducted||0)>0&&(0,U.jsxs)(`div`,{className:`flex justify-between`,children:[(0,U.jsx)(`span`,{className:`text-slate-600`,children:`Cashback already credited`}),(0,U.jsx)(`span`,{children:`− `+money(quote.cashback_deducted)})]}),
(0,U.jsxs)(`div`,{className:`flex justify-between font-semibold`,children:[(0,U.jsx)(`span`,{children:refundTo===`source`||!(quote.refund_options||[`wallet`]).includes(`wallet`)?`Refund to the card / UPI you paid with`:`Refund to your wallet`}),(0,U.jsx)(`span`,{"data-testid":`refund-amount`,children:money(quote.refund_amount)})]}),
(quote.refund_options||[]).length>1&&parseFloat(quote.refund_amount||0)>0&&(0,U.jsxs)(`fieldset`,{className:`space-y-1 pt-1`,"data-testid":`refund-to`,children:[(0,U.jsx)(`legend`,{className:`text-xs font-semibold text-slate-700`,children:`Where should the refund go?`}),[[`wallet`,`My wallet (instant, use it for your next booking)`],[`source`,`The card / UPI I paid with (5 to 7 working days)`]].map(([v,l])=>(0,U.jsxs)(`label`,{className:`flex items-center gap-2 text-sm`,children:[(0,U.jsx)(`input`,{type:`radio`,name:`fmt-refund-to-${b.id}`,value:v,checked:refundTo===v,onChange:()=>setRefundTo(v)}),l]},v))]})]}):(0,U.jsx)(`p`,{className:`text-slate-600`,children:`You haven't paid for this booking yet, so nothing will be charged.`}),
quote.reason&&(0,U.jsx)(`p`,{className:`text-xs text-red-700`,children:quote.reason}),
(0,U.jsxs)(`div`,{className:`flex justify-end gap-2`,children:[(0,U.jsx)(J,{variant:`secondary`,onClick:()=>setMode(null),children:`Keep booking`}),quote.cancellable&&(0,U.jsx)(J,{onClick:doCancel,disabled:busy,className:`bg-red-600 hover:bg-red-700`,children:busy?`Cancelling…`:`Yes, cancel booking`})]})]}),
!mode&&(0,U.jsxs)(`div`,{className:`flex flex-wrap justify-end gap-2`,children:[
b.can_cancel_travellers&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>{setErr(null);setMode(`pax`)},"data-testid":`pax-cancel-open`,children:`Cancel some travellers`}),
b.can_cancel&&(0,U.jsx)(J,{variant:`secondary`,onClick:openCancel,disabled:busy,children:busy?`Checking…`:`Cancel booking`}),
b.pay_path&&(0,U.jsx)(J,{onClick:()=>setMode(`pay`),children:`Pay now `+money(b.total_amount)})]}),
(0,U.jsx)(Jp,{message:err})]})}
