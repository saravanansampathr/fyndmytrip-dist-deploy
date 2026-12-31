/* ===== Saved travellers + Manage trip (spliced into the portal bundle by patch_trip_tools.py) ===== */
var fmtTtTitles=[`Mr`,`Mrs`,`Ms`,`Miss`,`Master`];
// Prefix only on traveller forms (owner's rule, 29 Dec 2026): gender follows the prefix.
var fmtTtGenderOf={Mr:`male`,Master:`male`,Mrs:`female`,Ms:`female`,Miss:`female`};
function fmtTtDate(v,withTime){if(!v)return`–`;let d=new Date(v.length<=10?v+`T00:00:00`:v);if(isNaN(d))return v;return d.toLocaleDateString(`en-IN`,{day:`numeric`,month:`short`,year:`numeric`})+(withTime?` · `+d.toLocaleTimeString(`en-IN`,{hour:`2-digit`,minute:`2-digit`}):``)}
function fmtTtPill(text,tone){let c={ok:`bg-emerald-100 text-emerald-800`,warn:`bg-amber-100 text-amber-800`,bad:`bg-red-100 text-red-700`,info:`bg-sky-100 text-sky-800`,plain:`bg-slate-100 text-slate-700`}[tone||`plain`];return fmtAsH(`span`,{className:`inline-block rounded-full px-2 py-0.5 text-xs font-medium `+c},text)}
function fmtTtBlank(){return{title:``,first_name:``,last_name:``,gender:``,dob:``,nationality:`IN`,email:``,phone:``,passport_number:``,passport_issue_date:``,passport_expiry_date:``,passport_country:`IN`,frequent_flyer:[],meal_preference:``,seat_preference:``,is_self:!1}}
function fmtTtClean(t){let o={};for(let[k,v]of Object.entries(t)){if([`id`,`full_name`,`age`,`type`,`passport_expires_soon`,`last_used_at`,`from_booking_id`].includes(k))continue;if(k===`frequent_flyer`){o[k]=(v||[]).filter(f=>f.airline&&f.number);continue}o[k]=v===``?null:v}return o}

/* ---------- Saved travellers page ---------- */
function FmtTtForm({initial,onDone,onCancel}){
let[t,setT]=(0,x.useState)(()=>({...fmtTtBlank(),...(initial||{}),passport_number:initial?.passport_number||``})),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
let set=fmtP2Set(setT);
let save=async e=>{e.preventDefault();setBusy(!0);setM(null);try{let body=fmtTtClean(t);if(initial?.from_booking_id)body.from_booking_id=initial.from_booking_id;if(initial?.id)await K.put(`/my/travellers/${initial.id}`,body);else await K.post(`/my/travellers`,body);onDone&&onDone()}catch(err){setM({ok:!1,text:q(err)})}finally{setBusy(!1)}};
let ff=t.frequent_flyer||[];
return fmtAsH(`form`,{onSubmit:save,className:`space-y-4 rounded-xl border border-slate-200 bg-slate-50 p-4`,"data-testid":`tt-form`},
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},
fmtAsField(`Title`,fmtP2Sel(t.title,v=>{set(`title`,v);set(`gender`,fmtTtGenderOf[v]||``)},[[``,`–`],...fmtTtTitles])),
fmtP2Txt(t,set,`first_name`,`First name`,`As on passport or ID`,{required:!0,"data-testid":`tt-first`}),
fmtP2Txt(t,set,`last_name`,`Last name`,null,{"data-testid":`tt-last`}),),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`},
fmtP2Txt(t,set,`dob`,`Date of birth`,null,{type:`date`,"data-testid":`tt-dob`}),
fmtP2Txt(t,set,`nationality`,`Nationality (2 letters)`,null,{maxLength:2}),
fmtP2Txt(t,set,`email`,`Email`,null,{type:`email`}),
fmtP2Txt(t,set,`phone`,`Mobile`,null,{inputMode:`tel`})),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`},
fmtP2Txt(t,set,`passport_number`,`Passport number`,`Stored encrypted`,{"data-testid":`tt-passport`,autoComplete:`off`}),
fmtP2Txt(t,set,`passport_issue_date`,`Issue date`,null,{type:`date`}),
fmtP2Txt(t,set,`passport_expiry_date`,`Expiry date`,null,{type:`date`}),
fmtP2Txt(t,set,`passport_country`,`Issuing country`,null,{maxLength:2})),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`},
fmtAsField(`Seat`,fmtP2Sel(t.seat_preference,v=>set(`seat_preference`,v),[[``,`No preference`],[`window`,`Window`],[`aisle`,`Aisle`],[`middle`,`Middle`]])),
fmtAsField(`Meal`,fmtP2Sel(t.meal_preference,v=>set(`meal_preference`,v),[[``,`No preference`],[`veg`,`Vegetarian`],[`non_veg`,`Non-vegetarian`],[`jain`,`Jain`],[`vegan`,`Vegan`],[`diabetic`,`Diabetic`],[`child`,`Child meal`]])),
fmtAsH(`div`,{className:`sm:col-span-2 space-y-1`},fmtAsH(`label`,{className:fmtAsLbl},`Frequent flyer numbers`),
...ff.map((f,i)=>fmtAsH(`div`,{key:i,className:`flex gap-2`},fmtAsH(`input`,{className:fmtAsIn+` max-w-[5rem]`,placeholder:`6E`,maxLength:3,value:f.airline,"aria-label":`Airline code`,onChange:e=>setT(p=>({...p,frequent_flyer:p.frequent_flyer.map((x,j)=>j===i?{...x,airline:e.target.value.toUpperCase()}:x)}))}),fmtAsH(`input`,{className:fmtAsIn,placeholder:`Membership number`,value:f.number,"aria-label":`Membership number`,onChange:e=>setT(p=>({...p,frequent_flyer:p.frequent_flyer.map((x,j)=>j===i?{...x,number:e.target.value}:x)}))}),fmtAsH(`button`,{type:`button`,className:`text-sm text-red-600`,"aria-label":`Remove`,onClick:()=>setT(p=>({...p,frequent_flyer:p.frequent_flyer.filter((x,j)=>j!==i)}))},`✕`))),
ff.length<10&&fmtAsH(`button`,{type:`button`,className:`text-sm font-medium text-brand-teal-dark`,onClick:()=>setT(p=>({...p,frequent_flyer:[...(p.frequent_flyer||[]),{airline:``,number:``}]}))},`+ Add frequent flyer number`))),
fmtP2Chk(t,set,`is_self`,`This is me (fill my details first at checkout)`),
fmtAsMsg(m),
fmtAsH(`div`,{className:`flex gap-2`},fmtAsH(J,{type:`submit`,disabled:busy,"data-testid":`tt-save`},busy?`Saving…`:initial?.id?`Save changes`:`Save traveller`),fmtAsH(J,{type:`button`,variant:`secondary`,onClick:onCancel},`Cancel`)))}

function FmtTravellersPage(){
kY(`Saved travellers`);
let lq=zi({queryKey:[`fmt-travellers`],queryFn:async()=>(await K.get(`/my/travellers`,{params:{masked:1}})).data});
let[edit,setEdit]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
let d=lq.data,list=d?.data||[],sug=d?.suggestions||[];
let full=async t=>{try{let all=(await K.get(`/my/travellers`,{params:{suggest:0}})).data.data;setEdit(all.find(a=>a.id===t.id)||t)}catch(e){setM({ok:!1,text:q(e)})}};
let remove=async t=>{if(!confirm(`Remove ${t.full_name} from your saved travellers?`))return;try{await K.delete(`/my/travellers/${t.id}`);setM({ok:!0,text:`${t.full_name} removed.`});lq.refetch()}catch(e){setM({ok:!1,text:q(e)})}};
let done=()=>{setEdit(null);setM({ok:!0,text:`Saved. Pick this traveller on any booking's traveller step.`});lq.refetch()};
return fmtAsH(`div`,{className:`mx-auto max-w-5xl space-y-5`,"data-testid":`travellers-page`},
fmtAsH(`div`,{className:`flex flex-wrap items-end justify-between gap-3`},fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Saved travellers`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Save the people you travel with once. On the traveller step of any booking, click a name box and pick them to fill names, date of birth and passport in one tap.`)),
!edit&&fmtAsH(J,{onClick:()=>setEdit({}),"data-testid":`tt-add`},`+ Add traveller`)),
fmtAsMsg(m),
edit&&(0,U.jsx)(FmtTtForm,{initial:edit,onDone:done,onCancel:()=>setEdit(null)},edit.id||edit.first_name||`new`),
!d?fmtAsH(`p`,{className:`text-sm text-slate-500`},lq.error?q(lq.error):`Loading…`):
list.length===0&&!edit?fmtP2Card(fmtAsH(`div`,{className:`py-6 text-center`},fmtAsH(`p`,{className:`text-4xl`},`🧳`),fmtAsH(`p`,{className:`mt-2 font-medium text-slate-700`},`No saved travellers yet`),fmtAsH(`p`,{className:`text-sm text-slate-500`},`Add yourself and your family to book faster next time.`))):
fmtAsH(`div`,{style:{display:`grid`,gap:`.75rem`,gridTemplateColumns:`repeat(auto-fit,minmax(min(100%,20rem),1fr))`},"data-testid":`tt-list`},...list.map(t=>fmtAsH(`div`,{key:t.id,className:`rounded-xl border border-slate-200 bg-white p-4 shadow-sm`,"data-testid":`tt-card`},
fmtAsH(`div`,{className:`flex items-start justify-between gap-2`},fmtAsH(`div`,{className:`flex items-center gap-3`},fmtAsH(`span`,{className:`flex h-10 w-10 items-center justify-center rounded-full bg-brand-navy text-sm font-bold text-white`,"aria-hidden":!0},(t.first_name[0]||``)+(t.last_name?.[0]||``)),fmtAsH(`div`,{},fmtAsH(`p`,{className:`font-semibold text-slate-800`},t.full_name),fmtAsH(`p`,{className:`text-xs text-slate-500`},[t.type[0].toUpperCase()+t.type.slice(1),t.age!=null?`${t.age} yrs`:null,t.gender].filter(Boolean).join(` · `)))),
fmtAsH(`div`,{className:`flex flex-wrap gap-1`},t.is_self&&fmtTtPill(`You`,`info`),t.passport_expires_soon&&fmtTtPill(`Passport expires soon`,`warn`))),
fmtAsH(`dl`,{className:`mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-xs`},fmtAsH(`dt`,{className:`text-slate-500`},`Passport`),fmtAsH(`dd`,{className:`text-slate-700`},t.passport_number?`${t.passport_number} · exp ${fmtTtDate(t.passport_expiry_date)}`:`–`),fmtAsH(`dt`,{className:`text-slate-500`},`Frequent flyer`),fmtAsH(`dd`,{className:`text-slate-700`},(t.frequent_flyer||[]).map(f=>`${f.airline} ${f.number}`).join(`, `)||`–`),fmtAsH(`dt`,{className:`text-slate-500`},`Seat / meal`),fmtAsH(`dd`,{className:`text-slate-700`},[t.seat_preference,t.meal_preference].filter(Boolean).join(` · `)||`–`)),
fmtAsH(`div`,{className:`mt-3 flex gap-2`},fmtAsH(J,{variant:`secondary`,onClick:()=>full(t)},`Edit`),fmtAsH(J,{variant:`secondary`,onClick:()=>remove(t)},`Remove`))))),
sug.length>0&&fmtP2Card(fmtP2Title(`From your past trips`),fmtP2Note(`People you booked for before. Save them with one click.`),fmtAsH(`div`,{className:`flex flex-wrap gap-2`,"data-testid":`tt-suggestions`},...sug.map((s,i)=>fmtAsH(`button`,{key:i,type:`button`,className:`rounded-full border border-slate-300 bg-white px-3 py-1.5 text-sm hover:border-brand-teal`,onClick:()=>setEdit(s)},`+ ${[s.title,s.first_name,s.last_name].filter(Boolean).join(` `)}`)))))}

/* ---------- Saved traveller picker on every checkout's traveller step ---------- */
var fmtTtPick={list:null,at:0,box:null};
function fmtTtLabelOf(el){let p=(el.getAttribute(`placeholder`)||el.getAttribute(`aria-label`)||el.name||``).trim();if(p)return p.toLowerCase();let w=el.closest(`div`),l=w&&w.querySelector(`label`);return(l?l.textContent:``).toLowerCase()}
function fmtTtKind(el){let t=fmtTtLabelOf(el);if(el.tagName===`SELECT`){let o=[...el.options].map(o=>o.value.toLowerCase());if(o.includes(`mr`)&&o.includes(`mrs`))return`title`;if(o.includes(`male`)||o.includes(`female`))return`gender`;if(/national|country/.test(t))return/passport|issu/.test(t)?`passport_country`:`nationality`;return null}
if(/first\s*name|given/.test(t))return`first_name`;if(/last\s*name|surname|family/.test(t))return`last_name`;if(/^full name|^name$|traveller name|guest name|passenger name/.test(t))return`full_name`;if(/birth|dob/.test(t))return`dob`;if(/^age/.test(t))return`age`;if(/passport.*(number|no)/.test(t))return`passport_number`;if(/expir/.test(t))return`passport_expiry_date`;if(/issue/.test(t))return`passport_issue_date`;if(/national/.test(t))return`nationality`;if(/issu.*country|passport country/.test(t))return`passport_country`;if(/frequent|ff /.test(t))return`ff`;return null}
function fmtTtSetVal(el,v){if(v==null)return;let proto=el.tagName===`SELECT`?HTMLSelectElement.prototype:HTMLInputElement.prototype;if(el.tagName===`SELECT`){let o=[...el.options].find(o=>o.value.toLowerCase()===String(v).toLowerCase()||o.textContent.trim().toLowerCase()===String(v).toLowerCase());if(!o)return;v=o.value}Object.getOwnPropertyDescriptor(proto,`value`).set.call(el,v);el.dispatchEvent(new Event(el.tagName===`SELECT`?`change`:`input`,{bubbles:!0}));el.tagName!==`SELECT`&&el.dispatchEvent(new Event(`change`,{bubbles:!0}))}
function fmtTtRow(input){let k=fmtTtKind(input),n=input.parentElement;while(n&&n!==document.body){let names=[...n.querySelectorAll(`input,select`)].filter(e=>[`first_name`,`full_name`].includes(fmtTtKind(e)));if(names.length>1)return input.parentElement;if([...n.querySelectorAll(`input,select`)].length>=3&&(k!==`first_name`||[...n.querySelectorAll(`input`)].some(e=>fmtTtKind(e)===`last_name`)))return n;n=n.parentElement}return input.parentElement}
function fmtTtFill(input,t){let row=fmtTtRow(input);let vals={title:t.title,first_name:t.first_name,last_name:t.last_name,full_name:[t.first_name,t.last_name].filter(Boolean).join(` `),dob:t.dob,age:t.age,gender:t.gender,passport_number:t.passport_number,passport_expiry_date:t.passport_expiry_date,passport_issue_date:t.passport_issue_date,nationality:t.nationality,passport_country:t.passport_country,ff:(t.frequent_flyer||[])[0]?.number};
let n=0;[...row.querySelectorAll(`input,select`)].forEach(el=>{let k=fmtTtKind(el);if(k&&vals[k]!=null&&vals[k]!==``){fmtTtSetVal(el,vals[k]);n++}});try{K.post(`/my/travellers/${t.id}/used`)}catch(e){}return n}
function fmtTtClose(){fmtTtPick.box&&fmtTtPick.box.remove();fmtTtPick.box=null}
async function fmtTtOpen(input){try{if(!qs.getState()?.auth?.user)return}catch(e){return}
if(!fmtTtPick.list||Date.now()-fmtTtPick.at>6e4){try{fmtTtPick.list=(await K.get(`/my/travellers`,{params:{suggest:0}})).data.data;fmtTtPick.at=Date.now()}catch(e){fmtTtPick.list=[];fmtTtPick.at=Date.now();return}}
let list=fmtTtPick.list||[];if(!list.length||document.activeElement!==input)return;fmtTtClose();
let r=input.getBoundingClientRect(),box=document.createElement(`div`);box.className=`fmt-tt-pick`;box.setAttribute(`role`,`listbox`);box.setAttribute(`data-testid`,`tt-picker`);
box.style.cssText=`position:absolute;z-index:9999;left:${r.left+scrollX}px;top:${r.bottom+scrollY+4}px;min-width:${Math.max(r.width,240)}px;max-width:340px;background:#fff;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 10px 30px rgba(15,23,42,.18);padding:6px;font-size:14px`;
let h=document.createElement(`div`);h.textContent=`Saved travellers`;h.style.cssText=`font-size:11px;font-weight:600;color:#64748b;padding:4px 8px;text-transform:uppercase;letter-spacing:.04em`;box.appendChild(h);
list.slice(0,8).forEach(t=>{let b=document.createElement(`button`);b.type=`button`;b.setAttribute(`role`,`option`);b.style.cssText=`display:flex;width:100%;justify-content:space-between;gap:8px;padding:8px;border-radius:8px;text-align:left;background:none;border:0;cursor:pointer`;b.onmouseenter=()=>b.style.background=`#f1f5f9`;b.onmouseleave=()=>b.style.background=`none`;
let a=document.createElement(`span`);a.textContent=t.full_name;a.style.fontWeight=`500`;let s=document.createElement(`span`);s.textContent=[t.type,t.age!=null?t.age+` yrs`:null].filter(Boolean).join(` · `);s.style.cssText=`color:#64748b;font-size:12px`;b.append(a,s);
b.addEventListener(`mousedown`,e=>{e.preventDefault();fmtTtFill(input,t);fmtTtClose()});box.appendChild(b)});
document.body.appendChild(box);fmtTtPick.box=box}
if(typeof document!==`undefined`&&!window.__fmtTtPicker){window.__fmtTtPicker=1;
document.addEventListener(`focusin`,e=>{let el=e.target;if(!(el instanceof HTMLInputElement))return;let k=fmtTtKind(el);if((k===`first_name`||k===`full_name`)&&!el.value&&!el.closest(`[data-testid=tt-form]`))fmtTtOpen(el);else fmtTtClose()});
document.addEventListener(`mousedown`,e=>{fmtTtPick.box&&!fmtTtPick.box.contains(e.target)&&fmtTtClose()});
document.addEventListener(`keydown`,e=>{e.key===`Escape`&&fmtTtClose()});
document.addEventListener(`input`,e=>{e.isTrusted&&fmtTtPick.box&&fmtTtClose()})}

/* ---------- Manage trip page ---------- */
function FmtTtCheckin({f}){
let st={open:[`Web check-in is open`,`ok`],not_open:[`Opens ${fmtTtDate(f.checkin_opens_at,!0)}`,`info`],closed:[`Web check-in closed`,`plain`],unavailable:[`Available once ticketed`,`plain`]}[f.checkin_state]||[`–`,`plain`];
return fmtAsH(`div`,{className:`rounded-xl border border-slate-200 bg-white p-4`,"data-testid":`mt-flight`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`div`,{},fmtAsH(`p`,{className:`text-lg font-semibold text-brand-navy`},`${f.origin} → ${f.destination}`),fmtAsH(`p`,{className:`text-sm text-slate-600`},[f.airline,f.flight_number,fmtTtDate(f.departure_at,!0)].filter(Boolean).join(` · `))),fmtTtPill(st[0],st[1])),
fmtAsH(`div`,{className:`mt-3 flex flex-wrap gap-2`},
f.checkin_url&&fmtAsH(`a`,{href:f.checkin_url,target:`_blank`,rel:`noopener noreferrer`,"data-testid":`mt-checkin`,className:`inline-flex items-center rounded-lg px-3 py-2 text-sm font-semibold ${f.checkin_state===`open`?`bg-brand-teal text-white`:`border border-slate-300 text-slate-700`}`},`✈ Web check-in`),
fmtAsH(`a`,{href:f.status_url,target:`_blank`,rel:`noopener noreferrer`,className:`inline-flex items-center rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700`},`🛰 Flight status`)),
f.checkin_state===`not_open`&&fmtP2Note(`Airlines open web check-in before departure; we will remind you by email the day before.`))}
function FmtTtPayments({b}){
let gw=g=>({razorpay:`Razorpay`,cashfree:`Cashfree`,payu:`PayU`,ccavenue:`CCAvenue`,phonepe:`PhonePe`,stripe:`Stripe`,wallet:`Wallet`}[String(g||``).toLowerCase()]||g||`Gateway`);
let tone={success:`ok`,failed:`bad`,initiated:`warn`,refunded:`info`};
return fmtAsH(`ul`,{className:`divide-y divide-slate-100 text-sm`,"data-testid":`mt-payments`},...b.payments.map((p,i)=>fmtAsH(`li`,{key:i,className:`py-2`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`span`,{className:`font-medium text-slate-800`},[gw(p.gateway),p.mode&&p.gateway!==`wallet`?p.mode:null].filter(Boolean).join(` · `)),fmtAsH(`span`,{className:`flex items-center gap-2`},fmtTtPill(String(p.status).replace(/_/g,` `),tone[p.status]||`plain`),fmtAsH(`b`,{},fmtAsMoney(p.amount,p.currency||b.currency)))),
fmtAsH(`p`,{className:`text-xs text-slate-500`},[fmtTtDate(p.at,!0),Number(p.convenience_fee)>0?`fee ${fmtAsMoney(p.convenience_fee,p.currency||b.currency)}`:null,p.reference?`ref ${p.reference}`:null,p.test_mode&&p.gateway!==`wallet`?`test mode`:null].filter(Boolean).join(` · `)),
p.mdr_total!==void 0&&p.gateway!==`wallet`&&fmtAsH(`p`,{className:`text-xs text-slate-600`,title:p.mdr_note||``},p.mdr_total==null?`Gateway charge (MDR): not set in Booking accounts settings`:`Gateway charge (MDR) ${fmtAsMoney(p.mdr,p.currency||b.currency)} + GST ${fmtAsMoney(p.mdr_gst,p.currency||b.currency)} · net ${fmtAsMoney(p.net,p.currency||b.currency)}`))))}
function FmtTtRefund({r}){
return fmtAsH(`div`,{className:`rounded-xl border border-slate-200 bg-white p-4`,"data-testid":`mt-refund`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`p`,{className:`font-semibold text-slate-800`},`Refund ${fmtAsMoney(r.amount,r.currency)}`),fmtTtPill(r.status===`completed`?`Received`:r.status===`failed`?`Failed`:`On the way`,r.status===`completed`?`ok`:r.status===`failed`?`bad`:`warn`)),
fmtAsH(`ol`,{className:`mt-3 flex flex-col gap-0 sm:flex-row`},...r.steps.map((s,i)=>fmtAsH(`li`,{key:s.key,className:`flex flex-1 items-start gap-2 sm:flex-col sm:items-center sm:text-center`},
fmtAsH(`span`,{className:`flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold ${s.error?`bg-red-500 text-white`:s.done?`bg-emerald-500 text-white`:`border-2 border-slate-300 bg-white text-slate-400`}`,"aria-hidden":!0},s.error?`!`:s.done?`✓`:i+1),
fmtAsH(`div`,{},fmtAsH(`p`,{className:`text-sm font-medium ${s.done?`text-slate-800`:`text-slate-500`}`},s.label),fmtAsH(`p`,{className:`text-xs text-slate-500`},s.at?fmtTtDate(s.at,!0):``))))),
r.eta&&fmtP2Note(`Expected: ${r.eta}.`+(r.reference?` Reference ${r.reference}.`:``)),r.failure_reason&&fmtAsH(`p`,{className:`text-sm text-red-600`},r.failure_reason))}
function FmtTtChangeForm({b,onSent}){
let[f,setF]=(0,x.useState)({type:b.change_types[0]?.type||`other`,details:``,new_date:``,traveller:``,corrected_name:``}),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
let set=fmtP2Set(setF);
let send=async e=>{e.preventDefault();setBusy(!0);setM(null);try{let r=await K.post(`/my-bookings/${b.id}/change-requests`,{type:f.type,details:f.details,new_date:f.new_date||void 0,traveller:f.traveller||void 0,corrected_name:f.corrected_name||void 0});setM({ok:!0,text:r.data.message});setF(p=>({...p,details:``,new_date:``,corrected_name:``}));onSent&&onSent()}catch(err){setM({ok:!1,text:q(err)})}finally{setBusy(!1)}};
return fmtAsH(`form`,{onSubmit:send,className:`space-y-3`,"data-testid":`mt-change-form`},
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-2`},fmtAsField(`What do you need?`,fmtP2Sel(f.type,v=>set(`type`,v),b.change_types.map(t=>[t.type,t.label]))),
b.travellers.length>1&&fmtAsField(`Traveller`,fmtP2Sel(f.traveller,v=>set(`traveller`,v),[[``,`Everyone`],...b.travellers.map(t=>t.name)]))),
f.type===`date_change`&&fmtP2Txt(f,set,`new_date`,`New date`,null,{type:`date`,required:!0,min:new Date().toISOString().slice(0,10),"data-testid":`mt-new-date`}),
f.type===`name_correction`&&fmtP2Txt(f,set,`corrected_name`,`Correct name (as on ID)`,null,{required:!0}),
fmtAsField(`Details`,fmtAsH(`textarea`,{className:fmtAsIn,rows:3,required:!0,minLength:5,maxLength:2e3,value:f.details,placeholder:`Tell us what to change. We reply with any fare difference or fee before changing anything.`,onChange:e=>set(`details`,e.target.value),"data-testid":`mt-details`})),
fmtAsMsg(m),fmtAsH(J,{type:`submit`,disabled:busy,"data-testid":`mt-send`},busy?`Sending…`:`Send request`))}
function FmtManageTripPage(){
let{fmtTripId:id}=yt();kY(`Manage trip`);
let lq=zi({queryKey:[`fmt-manage-trip`,id],queryFn:async()=>(await K.get(`/my-bookings/${id}/manage`)).data.data});
let b=lq.data,[dl,setDl]=(0,x.useState)(null);
let open=async(path,name)=>{setDl(path);try{await fmtP2Download(path,{},name)}catch(e){alert(q(e))}finally{setDl(null)}};
let tone={ticketed:`ok`,confirmed:`ok`,held:`warn`,cancelled:`bad`,failed:`bad`,refund_processing:`warn`,refunded:`info`}[b?.status]||`plain`;
return fmtAsH(`div`,{className:`mx-auto max-w-5xl space-y-5`,"data-testid":`manage-trip-page`},
fmtAsH(Mn,{to:`/my-bookings`,className:`text-sm font-medium text-brand-teal-dark hover:underline`},`← My Trips`),
!b?fmtAsH(`p`,{className:`text-sm text-slate-500`},lq.error?q(lq.error):`Loading…`):fmtAsH(`div`,{className:`space-y-5`},
fmtAsH(`div`,{className:`rounded-2xl bg-gradient-to-r from-brand-navy to-slate-700 p-5 text-white shadow`},
fmtAsH(`div`,{className:`flex flex-wrap items-start justify-between gap-3`},fmtAsH(`div`,{},fmtAsH(`p`,{className:`text-xs uppercase tracking-wide text-white/70`},`${b.module} · ${b.booking_code||b.booking_reference}`),fmtAsH(`h1`,{className:`text-2xl font-bold`},b.summary),fmtAsH(`p`,{className:`text-sm text-white/80`},[b.travel?.departure_date||b.travel?.check_in?fmtTtDate(b.travel.departure_date||b.travel.check_in):null,b.travel?.return_date||b.travel?.check_out?`to ${fmtTtDate(b.travel.return_date||b.travel.check_out)}`:null,`${b.travellers.length} traveller${b.travellers.length===1?``:`s`}`].filter(Boolean).join(` · `))),
fmtAsH(`div`,{className:`text-right`},fmtTtPill(b.status.replace(/_/g,` `),tone),fmtAsH(`p`,{className:`mt-2 text-xl font-bold`},fmtAsMoney(b.total_amount,b.currency)))),
fmtAsH(`div`,{className:`mt-4 flex flex-wrap gap-2`},b.pdf_url&&fmtAsH(`button`,{type:`button`,onClick:()=>open(b.pdf_url,`${b.booking_code}.pdf`),className:`rounded-lg bg-white/15 px-3 py-2 text-sm font-semibold hover:bg-white/25`},dl===b.pdf_url?`Opening…`:`⬇ Ticket / voucher`),b.invoice_url&&fmtAsH(`button`,{type:`button`,onClick:()=>open(b.invoice_url,`invoice-${b.booking_code}.pdf`),className:`rounded-lg bg-white/15 px-3 py-2 text-sm font-semibold hover:bg-white/25`},dl===b.invoice_url?`Opening…`:`🧾 Invoice`),b.can_cancel&&fmtAsH(Mn,{to:`/my-bookings`,className:`rounded-lg bg-white/15 px-3 py-2 text-sm font-semibold hover:bg-white/25`},`Cancel booking`),b.activity_url&&fmtAsH(Mn,{to:b.activity_url,className:`rounded-lg bg-white/15 px-3 py-2 text-sm font-semibold hover:bg-white/25`,"data-testid":`mt-activity-link`},`🧾 Activity and accounts`))),
b.flights.length>0&&fmtAsH(`section`,{className:`space-y-3`},fmtP2Title(`Check-in and flight status`),...b.flights.map((f,i)=>(0,U.jsx)(FmtTtCheckin,{f},i))),
b.refunds.length>0&&fmtAsH(`section`,{className:`space-y-3`},fmtP2Title(`Refund tracker`),...b.refunds.map(r=>(0,U.jsx)(FmtTtRefund,{r},r.id))),
(b.payments||[]).length>0&&fmtP2Card(fmtP2Title(`Payments`),(0,U.jsx)(FmtTtPayments,{b})),
fmtAsH(`div`,{style:{display:`grid`,gap:`1.25rem`,gridTemplateColumns:`repeat(auto-fit,minmax(min(100%,22rem),1fr))`}},
fmtP2Card(fmtP2Title(`Need a change?`),b.change_blocked_reason?fmtP2Note(b.change_blocked_reason):(0,U.jsx)(FmtTtChangeForm,{b,onSent:()=>lq.refetch()})),
fmtP2Card(fmtP2Title(`Your requests`),b.requests.length?fmtAsH(`ul`,{className:`space-y-2`,"data-testid":`mt-requests`},...b.requests.map(r=>fmtAsH(`li`,{key:r.id,className:`rounded-lg border border-slate-200 p-3 text-sm`},fmtAsH(`div`,{className:`flex items-center justify-between gap-2`},fmtAsH(`span`,{className:`font-medium text-slate-800`},r.subject),fmtTtPill(r.status.replace(/_/g,` `),r.status===`resolved`||r.status===`closed`?`ok`:`warn`)),fmtAsH(`p`,{className:`text-xs text-slate-500`},`#${r.id} · ${fmtTtDate(r.created_at,!0)}`),r.last_reply&&fmtAsH(`p`,{className:`mt-1 rounded bg-slate-50 p-2 text-xs text-slate-700`},`Reply: ${r.last_reply.message}`)))):fmtP2Note(`No requests yet.`),fmtAsH(Mn,{to:`/support-tickets`,className:`text-sm font-medium text-brand-teal-dark hover:underline`},`Open support desk →`))),
fmtAsH(`div`,{style:{display:`grid`,gap:`1.25rem`,gridTemplateColumns:`repeat(auto-fit,minmax(min(100%,22rem),1fr))`}},
fmtP2Card(fmtP2Title(`Travellers`),fmtAsH(`ul`,{className:`divide-y divide-slate-100 text-sm`},...b.travellers.map((t,i)=>fmtAsH(`li`,{key:i,className:`flex justify-between py-2`},fmtAsH(`span`,{},t.name),fmtAsH(`span`,{className:`text-slate-500`},[t.type,t.seat?`Seat ${t.seat}`:null].filter(Boolean).join(` · `))))),fmtAsH(Mn,{to:`/my-travellers`,className:`text-sm font-medium text-brand-teal-dark hover:underline`},`Saved travellers →`)),
fmtP2Card(fmtP2Title(`Booking timeline`),b.activity&&b.activity.length?fmtAsH(`ol`,{className:`space-y-3 text-sm`,style:{borderLeft:`2px solid #e2e8f0`,paddingLeft:`1rem`},"data-testid":`mt-activity`},...b.activity.map((h,i)=>fmtAsH(`li`,{key:i,style:{position:`relative`}},fmtAsH(`span`,{className:`rounded-full`,style:{position:`absolute`,left:`calc(-1rem - 7px)`,top:`.3rem`,width:`12px`,height:`12px`,background:{good:`#10b981`,bad:`#f43f5e`,warn:`#f59e0b`}[h.tone]||`#0ea5a4`},"aria-hidden":!0}),fmtAsH(`div`,{className:`flex justify-between gap-2`},fmtAsH(`p`,{className:`font-medium text-slate-800`},h.title),h.amount!=null?fmtAsH(`span`,{className:`whitespace-nowrap text-slate-700`},fmtAsMoney(h.amount,b.currency)):null),fmtAsH(`p`,{className:`text-xs text-slate-500`},[fmtTtDate(h.at,!0),h.detail].filter(Boolean).join(` · `))))):fmtAsH(`ol`,{className:`space-y-3 text-sm`,style:{borderLeft:`2px solid #e2e8f0`,paddingLeft:`1rem`}},...[...b.history,...b.changes.map(c=>({to:`changed`,at:c.at,reason:`${c.type}${c.new_travel_date_start?` to ${fmtTtDate(c.new_travel_date_start)}`:``}${Number(c.fee_amount)?` · fee ${fmtAsMoney(c.fee_amount,c.currency)}`:``}`}))].sort((a,b)=>String(a.at).localeCompare(String(b.at))).map((h,i)=>fmtAsH(`li`,{key:i,style:{position:`relative`}},fmtAsH(`span`,{className:`rounded-full bg-brand-teal`,style:{position:`absolute`,left:`calc(-1rem - 7px)`,top:`.3rem`,width:`12px`,height:`12px`},"aria-hidden":!0}),fmtAsH(`p`,{className:`font-medium capitalize text-slate-800`},String(h.to).replace(/_/g,` `)),fmtAsH(`p`,{className:`text-xs text-slate-500`},[fmtTtDate(h.at,!0),h.reason].filter(Boolean).join(` · `)))))))))}
