/* ===== Loyalty points (spliced into the portal bundle by patch_loyalty.py) ===== */
var fmtLySvc={flight:`Flights`,hotel:`Hotels`,bus:`Buses`,cab:`Cabs`,holiday:`Holidays`,insurance:`Insurance`,visa:`Visas`,cruise:`Cruises`,activity:`Activities`};
var fmtLySvcList=[`flight`,`hotel`,`bus`,`cab`,`holiday`,`insurance`,`visa`,`cruise`,`activity`];
var fmtLyReason={earn:`Earned`,referral:`Referral`,adjust:`Adjustment`,checkout:`Used on a booking`,return:`Returned`,reverse:`Taken back`,redeem:`Moved to wallet`,expire:`Expired`};
function fmtLyNum(v){return Number(v||0).toLocaleString(`en-IN`)}
function fmtLyRs(v){return `₹`+Number(v||0).toLocaleString(`en-IN`,{minimumFractionDigits:2,maximumFractionDigits:2})}
function fmtLyWhen(e){if(!e)return``;return e.when===`booking_confirmed`?`once the booking is confirmed`:`after your trip${e.delay_days?` (${e.delay_days} day${e.delay_days===1?``:`s`} after you travel)`:``}`}
function fmtLyIsCustomer(){let u=qs.getState()?.auth?.user;return!!u&&u.role===`customer`&&!fmtGuest()}

/* ---------- checkout: use points on a held booking ---------- */
function FmtPointsBox({booking:b,onBooking}){
let cust=fmtLyIsCustomer(),[o,setO]=(0,x.useState)(null),[pts,setPts]=(0,x.useState)(``),[busy,setBusy]=(0,x.useState)(!1),[m,setM]=(0,x.useState)(null);
let id=b?.id,held=b?.status===`held`;
(0,x.useEffect)(()=>{if(!cust||!id)return;let off=!1;K.get(`/loyalty/bookings/${id}`).then(r=>{if(off)return;setO(r.data.data);setPts(String(r.data.data.applied_points||r.data.data.max_points||``))}).catch(()=>{off||setO(null)});return()=>{off=!0}},[id,cust,b?.coupon_code,b?.gross_amount]);
if(!cust||!o||!held)return null;
let earn=o.earn&&o.earn.points>0?o.earn:null;
if(!o.available&&!o.applied_points&&!earn&&!(o.balance>0))return null;
let n=Math.max(0,Math.floor(Number(pts)||0)),worth=n*Number(o.point_value||0);
async function apply(v){setBusy(!0);setM(null);try{let r=v>0?await K.put(`/loyalty/bookings/${id}`,{points:v}):await K.delete(`/loyalty/bookings/${id}`);setO(r.data.loyalty);setPts(String(r.data.loyalty.applied_points||r.data.loyalty.max_points||``));onBooking&&onBooking(r.data.data);setM(null)}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
return fmtAsH(`div`,{className:`rounded-lg border border-amber-200 bg-amber-50 p-3 space-y-2`,"data-testid":`points-box`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`p`,{className:`text-sm font-semibold text-amber-900`},`🎁 Your points`),fmtAsH(`p`,{className:`text-xs text-amber-900`,"data-testid":`points-balance`},`Balance ${fmtLyNum(o.balance)} points`,o.point_value?` · 1 point = ${fmtLyRs(o.point_value)}`:``)),
o.applied_points>0?fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`p`,{className:`text-sm text-emerald-800`,"data-testid":`points-applied`},`✓ ${fmtLyNum(o.applied_points)} points used: ${fmtLyRs(o.applied_amount)} off`),fmtAsH(J,{variant:`secondary`,disabled:busy,onClick:()=>apply(0),"data-testid":`points-remove`},`Remove`)):null,
o.available?fmtAsH(`div`,{className:`space-y-1`},
 fmtAsH(`p`,{className:`text-xs text-slate-600`},`Use up to ${fmtLyNum(o.max_points)} points (${fmtLyRs(o.max_amount)}, up to ${o.max_percent}% of this booking). Minimum ${fmtLyNum(o.min_points)}.`),
 fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},fmtAsH(`input`,{type:`number`,min:o.min_points,max:o.max_points,step:1,value:pts,onChange:e=>setPts(e.target.value),"aria-label":`Points to use`,className:`w-32 rounded-md border border-slate-300 px-2 py-1 text-sm`,"data-testid":`points-input`}),
  fmtAsH(J,{disabled:busy||n<o.min_points||n>o.max_points||n===o.applied_points,onClick:()=>apply(n),"data-testid":`points-apply`},busy?`Saving…`:o.applied_points?`Update`:`Use ${fmtLyRs(worth)}`),
  n!==o.max_points&&fmtAsH(`button`,{type:`button`,className:`text-xs font-medium text-brand-teal-dark underline`,onClick:()=>setPts(String(o.max_points))},`Use the most`))):(!o.applied_points&&o.reason?fmtAsH(`p`,{className:`text-xs text-slate-600`},o.reason):null),
earn&&fmtAsH(`p`,{className:`text-xs text-amber-900`,"data-testid":`points-earn`},`You'll earn ${fmtLyNum(earn.points)} points on this booking ${fmtLyWhen(earn)}`,earn.campaign?` · ${earn.campaign} (${earn.multiplier}x)`:``,`.`),
fmtAsMsg(m))}

/* review step: a "Points used" line in the wallet / gateway summary */
function fmtLyRow(b){let v=parseFloat(b?.loyalty_discount||0);if(!(v>0))return null;return fmtAsH(`div`,{className:`flex items-center justify-between text-emerald-700`,"data-testid":`points-row`},fmtAsH(`span`,{},`Points used (${fmtLyNum(b.loyalty_points_used)})`),fmtAsH(`span`,{},`−`+fmtLyRs(v)))}

/* ---------- confirmation: points used and earned ---------- */
function fmtLyConfirm(b){if(!b)return null;let used=Number(b.loyalty_points_used||0),e=b.loyalty_earn;if(!used&&!(e&&e.points>0))return null;
return fmtAsH(`div`,{className:`rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900`,"data-testid":`confirm-points`},used>0&&fmtAsH(`p`,{},`🎁 ${fmtLyNum(used)} points used: ${fmtLyRs(b.loyalty_discount)} off.`),e&&e.points>0&&fmtAsH(`p`,{},`🎁 You'll earn ${fmtLyNum(e.points)} points ${fmtLyWhen(e)}.`))}

/* ---------- programme editor (platform admin and white-label partner) ---------- */
function FmtLyProgrammeForm({v,set,master}){
let pv=Number(v.point_value||0),camps=v.campaigns||[];
let setCamp=(i,k,val)=>set(`campaigns`,camps.map((c,j)=>j===i?{...c,[k]:val}:c));
let togCampSvc=(i,s)=>{let c=camps[i],l=c.services||[];setCamp(i,`services`,l.includes(s)?l.filter(z=>z!==s):[...l,s])};
let cell=`px-2 py-1`,num=`w-20 rounded-md border border-slate-300 px-2 py-1 text-sm`;
return fmtAsH(`div`,{className:`space-y-5`},
fmtP2Card(fmtP2Title(`Programme`),fmtP2Chk(v,set,`enabled`,`Customers earn and use points`),
 fmtP2Grid(fmtP2Num(v,set,`point_value`,`Value of 1 point (₹)`,`What a point is worth when used.`),fmtP2Num(v,set,`min_redeem_points`,`Smallest number of points to use`),fmtP2Num(v,set,`expiry_months`,`Points expire after (months)`)),
 fmtP2Grid(fmtAsField(`Points are added`,fmtP2Sel(v.earn_when,val=>set(`earn_when`,val),[[`trip_completed`,`After the trip is completed`],[`booking_confirmed`,`When the booking is confirmed`]])),
  v.earn_when!==`booking_confirmed`?fmtP2Num(v,set,`earn_delay_days`,`Days after travel`,`Gives time for no-shows and refunds.`):fmtAsH(`div`,{}),fmtAsH(`div`,{})),
 fmtP2Chk(v,set,`redeem_at_checkout`,`Customers can use points at checkout`),fmtP2Chk(v,set,`wallet_transfer`,`Customers can also move points into their wallet`),
 master&&fmtP2Chk(v,set,`partners_may_run_own`,`White-label partners may run their own programme`)),
fmtP2Card(fmtP2Title(`By service`),fmtP2Note(`Earn % is the share of the amount paid that comes back as points. Max use % caps how much of a booking points can pay for.`),
 fmtAsH(`div`,{className:`overflow-x-auto`},fmtAsH(`table`,{className:`w-full text-sm`,"data-testid":`ly-services`},
  fmtAsH(`thead`,{},fmtAsH(`tr`,{className:`text-left text-slate-500`},fmtAsH(`th`,{className:cell},`Service`),fmtAsH(`th`,{className:cell},`On`),fmtAsH(`th`,{className:cell},`Earn %`),fmtAsH(`th`,{className:cell},`Points per ₹100`),fmtAsH(`th`,{className:cell},`Max use %`))),
  fmtAsH(`tbody`,{},...fmtLySvcList.map(s=>{let r=(v.services||{})[s]||{},e=Number(r.earn_percent||0);return fmtAsH(`tr`,{key:s,className:`border-t border-slate-100`},
   fmtAsH(`td`,{className:cell+` font-medium`},fmtLySvc[s]),
   fmtAsH(`td`,{className:cell},fmtAsH(`input`,{type:`checkbox`,checked:!!r.enabled,"aria-label":`${fmtLySvc[s]} on`,onChange:ev=>set(`services.${s}.enabled`,ev.target.checked)})),
   fmtAsH(`td`,{className:cell},fmtAsH(`input`,{type:`number`,step:`0.05`,min:0,max:25,className:num,value:r.earn_percent??``,"aria-label":`${fmtLySvc[s]} earn percent`,"data-testid":`ly-earn-${s}`,onChange:ev=>set(`services.${s}.earn_percent`,ev.target.value===``?``:Number(ev.target.value))})),
   fmtAsH(`td`,{className:cell+` text-slate-600`},pv>0?String(Math.round(100*e/pv)/100):`–`),
   fmtAsH(`td`,{className:cell},fmtAsH(`input`,{type:`number`,step:`1`,min:0,max:100,className:num,value:r.max_redeem_percent??``,"aria-label":`${fmtLySvc[s]} max use percent`,"data-testid":`ly-max-${s}`,onChange:ev=>set(`services.${s}.max_redeem_percent`,ev.target.value===``?``:Number(ev.target.value))})))}))))),
fmtP2Card(fmtP2Title(`Bonus campaigns`),fmtP2Note(`Multiply the points earned for a period, for example 2x on holidays during a sale. No services ticked means every service.`),
 ...camps.map((c,i)=>fmtAsH(`div`,{key:`c${i}`,className:`space-y-2 rounded-lg border border-slate-200 p-3`,"data-testid":`ly-campaign`},
  fmtAsH(`div`,{className:`grid gap-2 sm:grid-cols-4`},fmtAsField(`Name`,fmtAsH(`input`,{className:fmtAsIn,value:c.name||``,maxLength:60,onChange:e=>setCamp(i,`name`,e.target.value)})),fmtAsField(`Multiplier`,fmtAsH(`input`,{type:`number`,step:`0.5`,min:1,max:10,className:fmtAsIn,value:c.multiplier??``,onChange:e=>setCamp(i,`multiplier`,e.target.value===``?``:Number(e.target.value))})),
   fmtAsField(`Starts`,fmtAsH(`input`,{type:`date`,className:fmtAsIn,value:c.starts_on||``,onChange:e=>setCamp(i,`starts_on`,e.target.value||null)})),fmtAsField(`Ends`,fmtAsH(`input`,{type:`date`,className:fmtAsIn,value:c.ends_on||``,onChange:e=>setCamp(i,`ends_on`,e.target.value||null)}))),
  fmtAsH(`div`,{className:`flex flex-wrap gap-2`},...fmtLySvcList.map(s=>fmtAsH(`button`,{key:s,type:`button`,onClick:()=>togCampSvc(i,s),className:`rounded-full border px-3 py-1 text-xs ${(c.services||[]).includes(s)?`border-brand-navy bg-brand-navy text-white`:`border-slate-300 text-slate-700`}`},fmtLySvc[s]))),
  fmtP2Row(fmtAsH(`label`,{className:`flex items-center gap-2 text-sm`},fmtAsH(`input`,{type:`checkbox`,checked:c.enabled!==!1,onChange:e=>setCamp(i,`enabled`,e.target.checked)}),`Active`),fmtAsH(J,{variant:`secondary`,onClick:()=>set(`campaigns`,camps.filter((_,j)=>j!==i))},`Remove`)))),
 camps.length<20&&fmtAsH(J,{variant:`secondary`,"data-testid":`ly-add-campaign`,onClick:()=>set(`campaigns`,[...camps,{name:``,multiplier:2,services:[],starts_on:null,ends_on:null,enabled:!0}])},`+ Add a campaign`)),
fmtP2Card(fmtP2Title(`Refer a friend`),fmtP2Chk(v,set,`referral.enabled`,`Customers get a referral link`),fmtP2Grid(
 fmtP2Num(v,set,`referral.referrer_points`,`Points for the person who referred`),fmtP2Num(v,set,`referral.referee_points`,`Points for the new customer`),fmtP2Num(v,set,`referral.min_booking_amount`,`Their first booking must be at least (₹)`))))}
function fmtLyClean(v,master){let o=JSON.parse(JSON.stringify(v||{}));delete o.points_per_100;if(!master)delete o.partners_may_run_own;o.campaigns=(o.campaigns||[]).map(c=>({...c,starts_on:c.starts_on||null,ends_on:c.ends_on||null}));return o}
function fmtLyStats(st){if(!st)return null;let tile=(l,v,t)=>fmtAsH(`div`,{key:l,className:`rounded-lg border border-slate-200 bg-white p-3`,"data-testid":t},fmtAsH(`p`,{className:`text-xs text-slate-500`},l),fmtAsH(`p`,{className:`text-lg font-bold text-brand-navy`},v));
return fmtAsH(`div`,{className:`grid gap-3`,style:{gridTemplateColumns:`repeat(auto-fit,minmax(9rem,1fr))`}},tile(`Members`,fmtLyNum(st.members)),tile(`Points out there`,fmtLyNum(st.outstanding),`ly-outstanding`),tile(`Worth (liability)`,fmtLyRs(st.liability),`ly-liability`),tile(`Earned`,fmtLyNum(st.earned)),tile(`Used at checkout`,fmtLyNum(st.used_at_checkout)),tile(`Expired`,fmtLyNum(st.expired)))}

/* ---------- platform admin: overview, customers, adjust (Admin settings → Rewards) ---------- */
function FmtLyAdminOverview(){
let oq=zi({queryKey:[`fmt-ly-admin`],queryFn:async()=>(await K.get(`/admin/loyalty`)).data.data});
let[s,setS]=(0,x.useState)(``),[rows,setRows]=(0,x.useState)(null),[adj,setAdj]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
async function find(){setM(null);try{setRows((await K.get(`/admin/loyalty/customers`,{params:{q:s}})).data.data)}catch(e){setM({ok:!1,text:q(e)})}}
async function save(){setM(null);try{let r=(await K.post(`/admin/loyalty/adjust`,{user_id:adj.id,points:Number(adj.points),note:adj.note})).data;setM({ok:!0,text:`${r.message} New balance ${fmtLyNum(r.data.points)}.`});setRows(rs=>(rs||[]).map(x2=>x2.id===adj.id?{...x2,points:r.data.points}:x2));setAdj(null);oq.refetch()}catch(e){setM({ok:!1,text:q(e)})}}
let d=oq.data;
return fmtAsH(`div`,{className:`space-y-5`},
fmtP2Card(fmtP2Title(`Points overview`),!d?fmtP2Note(oq.error?q(oq.error):`Loading…`):fmtAsH(`div`,{className:`space-y-4`},fmtLyStats(d.stats),
 fmtP2Table(d.by_service,[[r=>fmtLySvc[r.service]||r.service,`Service`],[r=>fmtLyNum(r.earned),`Earned`],[r=>fmtLyNum(r.used),`Used`]]),
 d.partners?.length>0&&fmtAsH(`div`,{},fmtAsH(`p`,{className:`mb-1 text-sm font-medium text-slate-700`},`White-label partners`),fmtP2Table(d.partners,[[`name`,`Partner`],[r=>({master:`Uses FyndMyTrip's programme`,own:`Runs its own`,off:`Points off`})[r.mode]||r.mode,`Programme`]])),
 fmtAsH(`div`,{},fmtAsH(`p`,{className:`mb-1 text-sm font-medium text-slate-700`},`Recent activity`),fmtP2Table(d.recent,[[r=>new Date(r.created_at).toLocaleDateString(),`Date`],[`customer`,`Customer`],[r=>fmtLyReason[r.reason]||r.reason,`What`],[r=>(r.points>0?`+`:``)+fmtLyNum(r.points),`Points`],[`note`,`Note`]])))),
fmtP2Card(fmtP2Title(`Customer points`),fmtP2Row(fmtAsH(`input`,{className:fmtAsIn+` max-w-xs`,placeholder:`Email, phone or name`,value:s,onChange:e=>setS(e.target.value),onKeyDown:e=>{e.key===`Enter`&&find()},"data-testid":`ly-search`}),fmtAsH(J,{variant:`secondary`,onClick:find,disabled:s.trim().length<2},`Find`)),
 rows&&fmtP2Table(rows,[[`name`,`Name`],[`email`,`Email`],[`site`,`Website`],[r=>fmtLyNum(r.points),`Points`]],r=>fmtAsH(J,{variant:`secondary`,onClick:()=>setAdj({id:r.id,name:r.name,points:``,note:``})},`Add / remove`)),
 adj&&fmtAsH(`div`,{className:`space-y-2 rounded-lg border border-slate-200 p-3`},fmtAsH(`p`,{className:`text-sm font-medium`},`Adjust points for ${adj.name}`),fmtP2Row(fmtAsH(`input`,{type:`number`,className:fmtAsIn+` max-w-[9rem]`,placeholder:`+500 or -200`,value:adj.points,onChange:e=>setAdj({...adj,points:e.target.value})}),fmtAsH(`input`,{className:fmtAsIn+` max-w-sm`,placeholder:`Reason (customer sees this)`,maxLength:150,value:adj.note,onChange:e=>setAdj({...adj,note:e.target.value})}),fmtAsH(J,{onClick:save,disabled:!Number(adj.points)||!adj.note.trim()},`Save`),fmtAsH(J,{variant:`secondary`,onClick:()=>setAdj(null)},`Cancel`))),
 fmtAsMsg(m)))}

/* ---------- customer: My account → Rewards ---------- */
function FmtLyMyPoints({l,onChange}){
let[pts,setPts]=(0,x.useState)(``),[m,setM]=(0,x.useState)(null);
let redeem=fmtP2Save(async()=>{let{data:r}=await K.post(`/loyalty/redeem`,{points:Number(pts)});setPts(``);onChange&&onChange();setM({ok:!0,text:r.message})},setM,``);
let camps=l.campaigns||[];
return fmtP2Card(fmtP2Title(`Your points`),
fmtAsH(`div`,{className:`flex flex-wrap items-end gap-6`},fmtAsH(`div`,{},fmtAsH(`p`,{className:`text-3xl font-bold text-brand-teal-dark`,"data-testid":`my-points`},`${fmtLyNum(l.points)} points`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Worth ${fmtLyRs(l.worth)} · 1 point = ${fmtLyRs(l.point_value)}`)),
 l.pending?.points>0&&fmtAsH(`div`,{"data-testid":`my-points-pending`},fmtAsH(`p`,{className:`text-lg font-semibold text-amber-700`},`+${fmtLyNum(l.pending.points)}`),fmtAsH(`p`,{className:`text-xs text-slate-500`},`on the way from ${l.pending.bookings.length} booking${l.pending.bookings.length===1?``:`s`}`)),
 l.expiring?.points>0&&fmtAsH(`div`,{},fmtAsH(`p`,{className:`text-lg font-semibold text-red-700`},fmtLyNum(l.expiring.points)),fmtAsH(`p`,{className:`text-xs text-slate-500`},`expire from ${l.expiring.first_date}`))),
camps.length>0&&fmtAsH(`div`,{className:`space-y-1`},...camps.map((c,i)=>fmtAsH(`p`,{key:i,className:`rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900`},`🎉 ${c.name}: ${c.multiplier}x points`,(c.services||[]).length?` on ${c.services.map(s=>fmtLySvc[s]||s).join(`, `)}`:` on everything`,c.ends_on?` until ${c.ends_on}`:``))),
(l.services||[]).length>0&&fmtAsH(`div`,{},fmtAsH(`p`,{className:`mb-1 text-sm font-medium text-slate-700`},`How you earn and use points`),fmtP2Table(l.services,[[r=>fmtLySvc[r.service]||r.service,`Service`],[r=>`${r.points_per_100} per ₹100`+(r.bonus?.multiplier>1?` (${r.bonus.multiplier}x now)`:``),`You earn`],[r=>r.max_redeem_percent>0?`Up to ${r.max_redeem_percent}%`:`–`,`Points can pay`]])),
fmtP2Note(`Points are added ${l.earn_when===`booking_confirmed`?`when your booking is confirmed`:`after your trip`}, last ${l.expiry_months} months, and can be used at checkout from ${fmtLyNum(l.min_redeem_points)} points. If a booking is cancelled, points used on it come back and points earned on it are taken back.`),
l.wallet_transfer&&fmtP2Row(fmtAsH(`input`,{type:`number`,className:fmtAsIn+` max-w-[10rem]`,placeholder:`Min ${l.min_redeem_points}`,value:pts,onChange:e=>setPts(e.target.value)}),fmtAsH(J,{onClick:redeem,disabled:!pts},`Move to my wallet`)),fmtAsMsg(m),
l.referral&&fmtAsH(`div`,{className:`rounded-md bg-slate-50 p-3 text-sm`},fmtAsH(`p`,{className:`font-medium`},`Invite friends: you get ${l.referral.you_get} points and they get ${l.referral.friend_gets} when they make their first booking.`),fmtAsH(`p`,{},`Your code: `,fmtAsH(`code`,{className:`select-all`},l.referral.code),` · Link: `,fmtAsH(`code`,{className:`select-all break-all`},l.referral.link)),fmtAsH(`p`,{className:`text-xs text-slate-500`},`${l.referral.friends_joined} friend(s) joined so far.`)),
fmtP2Table((l.history||[]).slice(0,30),[[r=>new Date(r.created_at).toLocaleDateString(),`Date`],[r=>fmtAsH(`div`,{},fmtAsH(`p`,{},fmtLyReason[r.reason]||r.reason),r.note&&fmtAsH(`p`,{className:`text-xs text-slate-500 break-words`},r.note)),`What`],[r=>(r.points>0?`+`:``)+fmtLyNum(r.points),`Points`]]))}

/* ---------- white-label partner admin: choose the programme ---------- */
function FmtLyPartnerPage(){
kY(`Loyalty points`);
let[d,setD]=(0,x.useState)(null),[mode,setMode]=(0,x.useState)(`master`),[v,setV]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null);
let set=fmtP2Set(setV);
let load=()=>K.get(`/loyalty/programme`).then(r=>{let x2=r.data.data;setD(x2);setMode(x2.mode);setV(x2.own)}).catch(e=>setErr(q(e)));
(0,x.useEffect)(()=>{load()},[]);
let save=fmtP2Save(async()=>{let b=mode===`own`?{...fmtLyClean(v,!1),mode}:{mode};let r=(await K.put(`/loyalty/programme`,b)).data.data;setD(r);setMode(r.mode);setV(r.own)},setM,`Saved. Applies to your website straight away.`);
if(err)return fmtAsH(`div`,{className:`mx-auto max-w-3xl`},fmtAsH(`p`,{className:`text-sm text-red-600`},err));
if(!d||!v)return fmtAsH(`p`,{className:`text-sm text-slate-500`},`Loading…`);
let opt=(k,t,sub,dis)=>fmtAsH(`label`,{key:k,className:`flex cursor-pointer items-start gap-3 rounded-lg border p-3 ${mode===k?`border-brand-teal bg-brand-teal/5`:`border-slate-200`} ${dis?`opacity-50`:``}`},fmtAsH(`input`,{type:`radio`,name:`ly-mode`,checked:mode===k,disabled:dis,onChange:()=>setMode(k),"data-testid":`ly-mode-${k}`}),fmtAsH(`span`,{},fmtAsH(`span`,{className:`block text-sm font-semibold text-slate-800`},t),fmtAsH(`span`,{className:`block text-xs text-slate-500`},sub)));
let ms=d.master||{};
return fmtAsH(`div`,{className:`mx-auto max-w-4xl space-y-5`,"data-testid":`ly-partner`},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Loyalty points`),
fmtP2Note(`Points are for customers who sign in on ${d.tenant.name}. Agents and B2B logins earn commission, not points.`),
fmtP2Card(fmtP2Title(`Your customers' points`),fmtLyStats(d.stats)),
fmtP2Card(fmtP2Title(`Which programme runs on your website?`),
 opt(`master`,`Use FyndMyTrip's programme`,ms.enabled?`Customers earn and use points with FyndMyTrip's rates (flights ${ms.services?.flight?.earn_percent??0}% back, hotels ${ms.services?.hotel?.earn_percent??0}%). Nothing to set up.`:`FyndMyTrip's programme is switched off at the moment, so no points either.`,!1),
 opt(`own`,`Run my own programme`,d.may_run_own?`Your own rates, campaigns and limits. You fund the discounts points give.`:`FyndMyTrip has not allowed partners to run their own programme.`,!d.may_run_own&&d.mode!==`own`),
 opt(`off`,`No points on my website`,`Customers on your site don't earn or use points.`,!1)),
mode===`own`&&fmtAsH(FmtLyProgrammeForm,{v,set,master:!1}),
fmtP2Row(fmtAsH(J,{onClick:save,"data-testid":`ly-partner-save`},`Save`),fmtAsMsg(m)))}
