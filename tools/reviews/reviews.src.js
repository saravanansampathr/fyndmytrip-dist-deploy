/* ===== Reviews and wishlist (spliced into the portal bundle by patch_reviews.py) ===== */
var fmtRvAspectLabel={cleanliness:`Cleanliness`,service:`Service`,location:`Location`,value:`Value for money`,itinerary:`Itinerary`,hotels:`Hotels`,guide:`Guide & transfers`,punctuality:`On time`,comfort:`Comfort`,staff:`Staff`};
var fmtRvTypes=[[`solo`,`Solo`],[`couple`,`Couple`],[`family`,`Family`],[`friends`,`Friends`],[`business`,`Business`]];
var fmtRvModuleIcon={hotel:`🏨`,holiday:`🏝`,flight:`✈`,bus:`🚌`,cab:`🚕`,activity:`🎟`,cruise:`🚢`,visa:`🛂`,insurance:`🛡`,flight_route:`✈`,bus_route:`🚌`,other:`⭐`};
function fmtRvStars(n,size){let v=Math.round(Number(n||0));return fmtAsH(`span`,{"aria-label":`${n} out of 5`,style:{color:`#f59e0b`,fontSize:size||`1rem`,letterSpacing:`1px`,whiteSpace:`nowrap`}},`★`.repeat(v)+`☆`.repeat(Math.max(0,5-v)))}
function fmtRvMoney(v,c){return v==null?`–`:(c||`INR`)+` `+Math.round(Number(v)).toLocaleString(`en-IN`)}
function FmtRvStarInput({value,onChange,label,testid}){return fmtAsH(`div`,{className:`flex items-center gap-1`,role:`radiogroup`,"aria-label":label,"data-testid":testid},...[1,2,3,4,5].map(s=>fmtAsH(`button`,{key:s,type:`button`,role:`radio`,"aria-checked":value===s,"aria-label":`${s} star${s>1?`s`:``}`,onClick:()=>onChange(s),style:{fontSize:`1.75rem`,lineHeight:1,color:s<=(value||0)?`#f59e0b`:`#cbd5e1`,padding:`0 2px`}},`★`)),value?fmtAsH(`span`,{className:`ml-2 text-sm text-slate-600`},[``,`Poor`,`Fair`,`Good`,`Very good`,`Excellent`][value]):null)}

/* ---------- public reviews block (package page) ---------- */
function FmtReviewsBlock({subject,title}){
let[f,setF]=(0,x.useState)({sort:`newest`,rating:``,page:1}),[d,setD]=(0,x.useState)(null),[liked,setLiked]=(0,x.useState)({});
(0,x.useEffect)(()=>{let off=!1;K.get(`/public/reviews`,{params:{subject,sort:f.sort,rating:f.rating||void 0,page:f.page,per_page:5}}).then(r=>{off||setD(r.data)}).catch(()=>{off||setD({data:[],summary:{count:0}})});return()=>{off=!0}},[subject,f]);
if(!d)return null;let s=d.summary||{};
let helpful=async id=>{if(liked[id])return;setLiked(l=>({...l,[id]:!0}));try{let r=(await K.post(`/public/reviews/${id}/helpful`)).data;setD(p=>({...p,data:p.data.map(x2=>x2.id===id?{...x2,helpful_count:r.helpful_count}:x2)}))}catch(e){}};
return fmtAsH(`section`,{id:`reviews`,className:`mx-auto max-w-6xl px-4 py-6`,"data-testid":`rv-block`},fmtAsH(`div`,{className:`rounded-2xl border border-slate-200 bg-white p-5 shadow-sm space-y-4`},
fmtAsH(`h2`,{className:`text-xl font-bold text-brand-navy`},title||`Traveller reviews`),
!s.count?fmtAsH(`p`,{className:`text-sm text-slate-600`},`No reviews yet. Travellers who book this can rate it after their trip.`):
fmtAsH(`div`,{style:{display:`grid`,gap:`1.25rem`,gridTemplateColumns:`repeat(auto-fit,minmax(min(100%,16rem),1fr))`}},
fmtAsH(`div`,{className:`flex items-center gap-4`},fmtAsH(`div`,{className:`rounded-xl bg-brand-navy px-4 py-3 text-center text-white`,"data-testid":`rv-average`},fmtAsH(`p`,{className:`text-3xl font-bold`},Number(s.average).toFixed(1)),fmtAsH(`p`,{className:`text-xs`},`out of 5`)),fmtAsH(`div`,{},fmtAsH(`p`,{className:`text-lg font-semibold text-slate-800`},s.label),fmtAsH(`p`,{className:`text-sm text-slate-600`},`${s.count} verified review${s.count===1?``:`s`}`),s.recommend_pct!=null&&fmtAsH(`p`,{className:`text-sm text-emerald-700`},`${s.recommend_pct}% would recommend`))),
fmtAsH(`div`,{className:`space-y-1`},...[5,4,3,2,1].map(n=>{let c=Number(s.distribution?.[n]||0),pct=s.count?Math.round(100*c/s.count):0;return fmtAsH(`button`,{key:n,type:`button`,onClick:()=>setF(p=>({...p,rating:p.rating===String(n)?``:String(n),page:1})),className:`flex w-full items-center gap-2 text-xs ${f.rating===String(n)?`font-bold text-brand-navy`:`text-slate-600`}`},fmtAsH(`span`,{style:{width:`2.2rem`,textAlign:`left`}},`${n} ★`),fmtAsH(`span`,{style:{flex:1,height:`8px`,background:`#e2e8f0`,borderRadius:`4px`,overflow:`hidden`}},fmtAsH(`span`,{style:{display:`block`,height:`100%`,width:`${pct}%`,background:`#f59e0b`}})),fmtAsH(`span`,{style:{width:`2rem`,textAlign:`right`}},c))})),
Object.keys(s.aspects||{}).length>0&&fmtAsH(`div`,{className:`space-y-1 text-sm`},...Object.entries(s.aspects).map(([k,v])=>fmtAsH(`div`,{key:k,className:`flex justify-between gap-2`},fmtAsH(`span`,{className:`text-slate-600`},fmtRvAspectLabel[k]||k),fmtAsH(`span`,{className:`font-semibold text-slate-800`},Number(v).toFixed(1)))))),
s.count>0&&fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3`},fmtAsH(`span`,{className:`text-xs text-slate-500`},`Sort`),fmtAsH(`div`,{style:{width:`12rem`}},fmtP2Sel(f.sort,v=>setF(p=>({...p,sort:v,page:1})),[[`newest`,`Newest`],[`helpful`,`Most helpful`],[`highest`,`Highest rated`],[`lowest`,`Lowest rated`]],fmtAsIn+` w-44`)),f.rating&&fmtAsH(`button`,{type:`button`,className:`text-xs font-medium text-brand-teal-dark underline`,onClick:()=>setF(p=>({...p,rating:``,page:1}))},`Show all ratings`)),
...(d.data||[]).map(r=>fmtAsH(`article`,{key:r.id,className:`border-t border-slate-100 pt-3`,"data-testid":`rv-item`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`div`,{className:`flex items-center gap-2`},fmtRvStars(r.rating),r.title&&fmtAsH(`p`,{className:`font-semibold text-slate-800`},r.title)),fmtAsH(`p`,{className:`text-xs text-slate-500`},[r.display_name,r.traveller_type?(fmtRvTypes.find(t=>t[0]===r.traveller_type)||[0,r.traveller_type])[1]:null,r.travel_month?`travelled ${r.travel_month}`:null].filter(Boolean).join(` · `),` `,fmtTtPill(`✓ Verified stay`,`ok`))),
r.body&&fmtAsH(`p`,{className:`mt-1 text-sm text-slate-700`,style:{whiteSpace:`pre-line`}},r.body),
r.reply&&fmtAsH(`div`,{className:`mt-2 rounded-lg bg-slate-50 p-3 text-sm text-slate-700`},fmtAsH(`p`,{className:`text-xs font-semibold text-slate-500`},`Reply from the team`),r.reply),
fmtAsH(`button`,{type:`button`,disabled:!!liked[r.id],onClick:()=>helpful(r.id),className:`mt-1 text-xs text-slate-500 hover:text-brand-navy`},liked[r.id]?`Thanks for your feedback · ${r.helpful_count} found this helpful`:`👍 Helpful${r.helpful_count?` (${r.helpful_count})`:``}`))),
d.last_page>1&&fmtAsH(`div`,{className:`flex items-center justify-between border-t border-slate-100 pt-3 text-sm`},fmtAsH(`span`,{className:`text-slate-500`},`Page ${d.current_page} of ${d.last_page}`),fmtAsH(`div`,{className:`flex gap-2`},fmtAsH(J,{variant:`secondary`,disabled:d.current_page<=1,onClick:()=>setF(p=>({...p,page:p.page-1}))},`← Newer`),fmtAsH(J,{variant:`secondary`,disabled:d.current_page>=d.last_page,onClick:()=>setF(p=>({...p,page:p.page+1}))},`Older →`)))))}

/* ---------- heart button ---------- */
function FmtWishHeart({module,slug,item}){
let nav=ht(),signed=!!qs.getState()?.auth?.user,key=module===`holiday`?`holiday:${slug}`:item?.subject_key;
let[saved,setSaved]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[note,setNote]=(0,x.useState)(``);
(0,x.useEffect)(()=>{if(!signed)return;K.get(`/my/wishlist`).then(r=>setSaved((r.data.data||[]).find(w=>w.subject_key===key)||null)).catch(()=>{})},[key,signed]);
let toggle=async()=>{if(!signed){nav(`/login`);return}setBusy(!0);try{if(saved){await K.delete(`/my/wishlist/${saved.id}`);setSaved(null);setNote(`Removed`)}else{let r=(await K.post(`/my/wishlist`,module===`holiday`?{module,slug}:{module,...item})).data;setSaved(r.data);setNote(module===`holiday`?`Saved. We'll email you if the price drops.`:`Saved`)}}catch(e){setNote(q(e))}finally{setBusy(!1)}};
return fmtAsH(`span`,{className:`inline-flex items-center gap-2`},fmtAsH(`button`,{type:`button`,disabled:busy,onClick:toggle,"aria-pressed":!!saved,"data-testid":`wish-heart`,className:`inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-sm font-semibold ${saved?`border-rose-300 bg-rose-50 text-rose-700`:`border-slate-300 bg-white text-slate-700`}`},fmtAsH(`span`,{"aria-hidden":!0,style:{fontSize:`1.1rem`,color:saved?`#e11d48`:`#64748b`}},saved?`♥`:`♡`),saved?`Saved`:`Save`),note&&fmtAsH(`span`,{className:`text-xs text-slate-600`,role:`status`},note))}

/* ---------- package page: heart + rating strip on top, reviews below ---------- */
function FmtPackagePage(){
let{slug}=yt(),subject=`holiday:${slug}`,[s,setS]=(0,x.useState)(null);
(0,x.useEffect)(()=>{K.get(`/public/reviews`,{params:{subject,per_page:5}}).then(r=>setS(r.data.summary)).catch(()=>setS(null))},[subject]);
return fmtAsH(`div`,{},fmtAsH(`div`,{key:`fmt-pkg-strip`,className:`mx-auto flex max-w-6xl flex-wrap items-center justify-end gap-3 px-4 pt-3`,"data-testid":`pkg-strip`},s?.count?fmtAsH(`a`,{href:`#reviews`,className:`flex items-center gap-1 text-sm text-slate-700`,"data-testid":`pkg-rating`},fmtRvStars(s.average,`.95rem`),fmtAsH(`span`,{className:`font-semibold`},Number(s.average).toFixed(1)),`· ${s.count} review${s.count===1?``:`s`}`):null,(0,U.jsx)(FmtWishHeart,{module:`holiday`,slug})),(0,U.jsx)(Use,{},`fmt-pkg-${slug}`),(0,U.jsx)(FmtReviewsBlock,{subject,title:`What travellers say`},`fmt-rv-${slug}`))}

/* ---------- my reviews ---------- */
function FmtRvForm({card,onDone,existing}){
let[v,setV]=(0,x.useState)(existing?{rating:existing.rating,title:existing.title||``,body:existing.body||``,traveller_type:existing.traveller_type||``,sub_ratings:existing.sub_ratings||{}}:{rating:0,title:``,body:``,traveller_type:``,sub_ratings:{}}),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
let submit=async e=>{e.preventDefault();if(!v.rating){setM({ok:!1,text:`Choose a star rating.`});return}setBusy(!0);setM(null);try{let body={...v,traveller_type:v.traveller_type||null,title:v.title||null,body:v.body||null};let r=existing?(await K.put(`/my/reviews/${existing.id}`,body)).data:(await K.post(`/my/reviews`,{booking_id:card.booking_id,...body})).data;onDone(r.message)}catch(e2){setM({ok:!1,text:q(e2)})}finally{setBusy(!1)}};
return fmtAsH(`form`,{onSubmit:submit,className:`space-y-3`,"data-testid":`rv-form`},
fmtAsField(`Overall rating`,fmtAsH(FmtRvStarInput,{value:v.rating,onChange:n=>setV(p=>({...p,rating:n})),label:`Overall rating`,testid:`rv-stars`})),
fmtAsH(`div`,{style:{display:`grid`,gap:`.5rem`,gridTemplateColumns:`repeat(auto-fit,minmax(12rem,1fr))`}},...(card.aspects||[]).map(a=>fmtAsH(`div`,{key:a,className:`flex items-center justify-between gap-2 rounded-lg border border-slate-200 px-3 py-1.5`},fmtAsH(`span`,{className:`text-sm text-slate-700`},fmtRvAspectLabel[a]||a),fmtAsH(`div`,{className:`flex`},...[1,2,3,4,5].map(n=>fmtAsH(`button`,{key:n,type:`button`,"aria-label":`${fmtRvAspectLabel[a]||a} ${n}`,onClick:()=>setV(p=>({...p,sub_ratings:{...p.sub_ratings,[a]:n}})),style:{fontSize:`1.15rem`,color:n<=(v.sub_ratings[a]||0)?`#f59e0b`:`#cbd5e1`}},`★`)))))),
fmtAsField(`Who did you travel with?`,fmtAsH(`div`,{className:`flex flex-wrap gap-2`},...fmtRvTypes.map(([k,l])=>fmtAsH(`button`,{key:k,type:`button`,onClick:()=>setV(p=>({...p,traveller_type:p.traveller_type===k?``:k})),className:`rounded-full border px-3 py-1 text-xs ${v.traveller_type===k?`border-brand-navy bg-brand-navy text-white`:`border-slate-300 text-slate-700`}`},l)))),
fmtAsField(`Title (optional)`,fmtAsH(`input`,{className:fmtAsIn,maxLength:120,value:v.title,placeholder:`Sum it up in a few words`,"data-testid":`rv-title`,onChange:e=>setV(p=>({...p,title:e.target.value}))})),
fmtAsField(`Your review (optional)`,fmtAsH(`textarea`,{className:fmtAsIn,rows:3,maxLength:2e3,value:v.body,placeholder:`What did you like? What could be better?`,"data-testid":`rv-body`,onChange:e=>setV(p=>({...p,body:e.target.value}))})),
fmtAsMsg(m),fmtAsH(J,{type:`submit`,disabled:busy,"data-testid":`rv-submit`},busy?`Sending…`:existing?`Update review`:`Submit review`))}
function FmtMyReviewsPage(){
kY(`My reviews`);
let want=Number(new URLSearchParams(location.search).get(`booking`)||0);
let[d,setD]=(0,x.useState)(null),[open,setOpen]=(0,x.useState)(want||null),[edit,setEdit]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
let load=()=>K.get(`/my/reviews`).then(r=>setD(r.data)).catch(e=>setM({ok:!1,text:q(e)}));
(0,x.useEffect)(()=>{load()},[]);
let done=msg=>{setM({ok:!0,text:msg});setOpen(null);setEdit(null);load()};
if(!d)return fmtAsH(`p`,{className:`text-sm text-slate-500`},m?.text||`Loading…`);
let st={pending:[`Being checked`,`warn`],approved:[`Live`,`ok`],rejected:[`Not published`,`bad`]};
return fmtAsH(`div`,{className:`mx-auto max-w-4xl space-y-5`,"data-testid":`my-reviews`},
fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`My reviews`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Rate your finished trips. Verified reviews help other travellers choose, and we read every one.`)),
fmtAsMsg(m),
fmtP2Card(fmtP2Title(`Waiting for your review (${d.to_review.length})`),
d.to_review.length===0?fmtP2Note(d.upcoming_trips?`Nothing to rate yet. You can review your ${d.upcoming_trips} upcoming trip${d.upcoming_trips===1?``:`s`} after you travel.`:`You're all caught up.`):
fmtAsH(`ul`,{className:`space-y-3`},...d.to_review.map(c=>fmtAsH(`li`,{key:c.booking_id,className:`rounded-xl border p-4 ${open===c.booking_id?`border-brand-teal`:`border-slate-200`}`,"data-testid":`rv-todo`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`div`,{},fmtAsH(`p`,{className:`font-semibold text-slate-800`},`${fmtRvModuleIcon[c.module]||``} ${c.subject_name}`),fmtAsH(`p`,{className:`text-xs text-slate-500`},`${c.booking_code} · ${fmtTtDate(c.travel_date)}`)),open!==c.booking_id&&fmtAsH(J,{onClick:()=>setOpen(c.booking_id),"data-testid":`rv-open`},`★ Rate this trip`)),
open===c.booking_id&&fmtAsH(`div`,{className:`mt-3`},(0,U.jsx)(FmtRvForm,{card:c,onDone:done})))))),
fmtP2Card(fmtP2Title(`Your reviews (${d.data.length})`),d.data.length===0?fmtP2Note(`Reviews you write appear here.`):
fmtAsH(`ul`,{className:`divide-y divide-slate-100`},...d.data.map(r=>fmtAsH(`li`,{key:r.id,className:`py-3`,"data-testid":`rv-mine`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`div`,{className:`flex items-center gap-2`},fmtRvStars(r.rating),fmtAsH(`span`,{className:`font-semibold text-slate-800`},r.subject_name)),fmtTtPill(...(st[r.status]||[r.status,`plain`]))),
r.title&&fmtAsH(`p`,{className:`mt-1 text-sm font-medium text-slate-800`},r.title),r.body&&fmtAsH(`p`,{className:`text-sm text-slate-600`},r.body),
r.status===`rejected`&&r.moderation_note&&fmtAsH(`p`,{className:`mt-1 text-xs text-red-700`},`Reason: ${r.moderation_note}`),
r.reply&&fmtAsH(`p`,{className:`mt-1 rounded bg-slate-50 p-2 text-xs text-slate-700`},`Reply: ${r.reply}`),
r.status!==`approved`&&(edit===r.id?fmtAsH(`div`,{className:`mt-2`},(0,U.jsx)(FmtRvForm,{card:r,existing:r,onDone:done})):fmtAsH(`button`,{type:`button`,className:`mt-1 text-xs font-medium text-brand-teal-dark underline`,onClick:()=>setEdit(r.id)},`Edit`)))))))}

/* ---------- wishlist ---------- */
function FmtWishlistPage(){
kY(`Wishlist`);
let[d,setD]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
let load=()=>K.get(`/my/wishlist`).then(r=>setD(r.data.data)).catch(e=>setM({ok:!1,text:q(e)}));
(0,x.useEffect)(()=>{load()},[]);
let remove=async w=>{try{await K.delete(`/my/wishlist/${w.id}`);setD(l=>l.filter(x2=>x2.id!==w.id));setM({ok:!0,text:`Removed ${w.title}.`})}catch(e){setM({ok:!1,text:q(e)})}};
let alerts=async w=>{try{let r=(await K.patch(`/my/wishlist/${w.id}`,{notify_price_drop:!w.notify_price_drop})).data;setD(l=>l.map(x2=>x2.id===w.id?{...x2,...r.data}:x2));setM({ok:!0,text:r.message})}catch(e){setM({ok:!1,text:q(e)})}};
if(!d)return fmtAsH(`p`,{className:`text-sm text-slate-500`},m?.text||`Loading…`);
return fmtAsH(`div`,{className:`mx-auto max-w-6xl space-y-5`,"data-testid":`wishlist-page`},
fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Wishlist`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Trips you saved for later. We check package prices every day and email you when one gets cheaper.`)),
fmtAsMsg(m),
d.length===0?fmtP2Card(fmtAsH(`div`,{className:`py-8 text-center`},fmtAsH(`p`,{className:`text-4xl`},`♡`),fmtAsH(`p`,{className:`mt-2 font-medium text-slate-700`},`Your wishlist is empty`),fmtAsH(`p`,{className:`text-sm text-slate-500`},`Tap “♡ Save” on any holiday package to keep it here.`),fmtAsH(Mn,{to:`/packages`,className:`mt-3 inline-flex rounded-lg bg-brand-teal px-4 py-2 text-sm font-semibold text-white`},`Browse holidays`))):
fmtAsH(`div`,{style:{display:`grid`,gap:`1rem`,gridTemplateColumns:`repeat(auto-fill,minmax(min(100%,17rem),1fr))`}},...d.map(w=>fmtAsH(`article`,{key:w.id,className:`overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm`,"data-testid":`wish-item`},
w.image_url?fmtAsH(`img`,{src:w.image_url,alt:``,loading:`lazy`,onError:e=>{e.currentTarget.style.display=`none`},style:{width:`100%`,height:`9rem`,objectFit:`cover`,background:`#f1f5f9`}}):fmtAsH(`div`,{className:`flex items-center justify-center bg-slate-100 text-4xl`,style:{height:`6rem`}},fmtRvModuleIcon[w.module]||`⭐`),
fmtAsH(`div`,{className:`space-y-2 p-4`},
fmtAsH(`div`,{},fmtAsH(`p`,{className:`font-semibold text-slate-800`},w.title),w.subtitle&&fmtAsH(`p`,{className:`text-xs text-slate-500`},w.subtitle),w.rating&&fmtAsH(`p`,{className:`text-xs text-slate-600`},fmtRvStars(w.rating,`.85rem`),` ${w.rating} (${w.reviews})`)),
fmtAsH(`div`,{className:`flex flex-wrap items-baseline gap-2`},fmtAsH(`span`,{className:`text-lg font-bold text-brand-navy`,"data-testid":`wish-price`},fmtRvMoney(w.last_price,w.currency)),w.module===`holiday`&&w.last_price&&fmtAsH(`span`,{className:`text-xs text-slate-500`},`per person`),Number(w.price_drop)>0&&fmtTtPill(`↓ ${fmtRvMoney(w.price_drop,w.currency)} since you saved`,`ok`)),
fmtAsH(`label`,{className:`flex items-center gap-2 text-xs text-slate-600`},fmtAsH(`input`,{type:`checkbox`,checked:!!w.notify_price_drop,onChange:()=>alerts(w),"data-testid":`wish-alert`}),`Email me when the price drops`),
fmtAsH(`div`,{className:`flex items-center justify-between gap-2 pt-1`},w.url?fmtAsH(Mn,{to:w.url,className:`text-sm font-semibold text-brand-teal-dark`},`View & book →`):fmtAsH(`span`,{}),fmtAsH(`button`,{type:`button`,onClick:()=>remove(w),className:`text-xs text-red-600`,"data-testid":`wish-remove`},`Remove`)))))))}

/* ---------- moderation (admin, staff, partners) ---------- */
function FmtReviewsAdminPage(){
kY(`Reviews`);
let[f,setF]=(0,x.useState)({status:`pending`,module:``,rating:``,period:``,from:``,to:``,search:``,per_page:25,page:1}),[srch,setSrch]=(0,x.useState)(``),[reply,setReply]=(0,x.useState)({}),[m,setM]=(0,x.useState)(null);
let lq=zi({queryKey:[`fmt-reviews-admin`,f],queryFn:async()=>(await K.get(`/admin/reviews`,{params:Object.fromEntries(Object.entries(f).filter(([k,v])=>v!==``))})).data});
let d=lq.data,s=d?.stats;
let act=async(r,body,msg)=>{try{await K.put(`/admin/reviews/${r.id}`,body);setM({ok:!0,text:msg});lq.refetch()}catch(e){setM({ok:!1,text:q(e)})}};
let tile=(l,v,tone)=>fmtAsH(`div`,{className:`rounded-xl border border-slate-200 bg-white p-4 shadow-sm`},fmtAsH(`p`,{className:`text-xs font-medium uppercase tracking-wide text-slate-500`},l),fmtAsH(`p`,{className:`mt-1 text-2xl font-bold ${tone||`text-brand-navy`}`},v));
return fmtAsH(`div`,{className:`mx-auto max-w-7xl space-y-5`,"data-testid":`reviews-admin`},
fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Reviews`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Verified reviews from travellers after their trips. Approve to publish on the website, reject spam or abuse, and reply publicly.`)),
s&&fmtAsH(`div`,{style:{display:`grid`,gap:`.75rem`,gridTemplateColumns:`repeat(auto-fit,minmax(10rem,1fr))`}},tile(`Waiting`,s.pending,`text-amber-700`),tile(`Live`,s.approved,`text-emerald-700`),tile(`Rejected`,s.rejected,`text-slate-600`),tile(`Average rating`,s.average!=null?`${s.average} ★`:`–`)),
fmtAsMsg(m),
fmtP2Card(fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},
fmtAsH(`form`,{className:`flex gap-2`,style:{flex:`1 1 16rem`},onSubmit:e=>{e.preventDefault();setF(p=>({...p,search:srch,page:1}))}},fmtAsH(`input`,{className:fmtAsIn,placeholder:`Search hotel, package, text, name…`,value:srch,"aria-label":`Search reviews`,onChange:e=>setSrch(e.target.value)}),fmtAsH(J,{type:`submit`,variant:`secondary`},`Search`)),
...[[`pending`,`Waiting`],[`approved`,`Live`],[`rejected`,`Rejected`],[``,`All`]].map(([k,l])=>fmtAsH(`button`,{key:k||`all`,type:`button`,onClick:()=>setF(p=>({...p,status:k,page:1})),className:`rounded-full border px-3 py-1 text-xs ${f.status===k?`border-brand-navy bg-brand-navy text-white`:`border-slate-300 text-slate-700`}`,"data-testid":`rva-status-${k||`all`}`},l))),
fmtAsH(`div`,{style:{display:`grid`,gap:`.5rem`,gridTemplateColumns:`repeat(auto-fit,minmax(9rem,1fr))`}},
fmtP2Sel(f.module,v=>setF(p=>({...p,module:v,page:1})),[[``,`All services`],[`hotel`,`Hotels`],[`holiday`,`Holidays`],[`flight`,`Flights`],[`bus`,`Buses`],[`activity`,`Activities`],[`cab`,`Cabs`],[`cruise`,`Cruises`]],fmtAsIn+` w-40`),
fmtP2Sel(f.rating,v=>setF(p=>({...p,rating:v,page:1})),[[``,`Any rating`],[`5`,`5 ★`],[`4`,`4 ★`],[`3`,`3 ★`],[`2`,`2 ★`],[`1`,`1 ★`]],fmtAsIn+` w-32`),
fmtP2Sel(f.period,v=>setF(p=>({...p,period:v,page:1})),[[``,`Any time`],[`today`,`Today`],[`7d`,`Last 7 days`],[`30d`,`Last 30 days`],[`90d`,`Last 90 days`],[`180d`,`Last 180 days`],[`365d`,`Last year`],[`custom`,`Custom dates`]],fmtAsIn+` w-40`),
f.period===`custom`&&fmtAsH(`input`,{type:`date`,className:fmtAsIn+` w-40`,value:f.from,"aria-label":`From`,onChange:e=>setF(p=>({...p,from:e.target.value,page:1}))}),
f.period===`custom`&&fmtAsH(`input`,{type:`date`,className:fmtAsIn+` w-40`,value:f.to,"aria-label":`To`,onChange:e=>setF(p=>({...p,to:e.target.value,page:1}))}),
fmtP2Sel(String(f.per_page),v=>setF(p=>({...p,per_page:Number(v),page:1})),[[`25`,`25 / page`],[`50`,`50 / page`],[`100`,`100 / page`]],fmtAsIn+` w-32`)),
!d?fmtAsH(`p`,{className:`text-sm text-slate-500`},lq.error?q(lq.error):`Loading…`):d.data.length===0?fmtAsH(`p`,{className:`py-6 text-center text-sm text-slate-500`},`No reviews match these filters.`):
fmtAsH(`ul`,{className:`divide-y divide-slate-100`,"data-testid":`rva-list`},...d.data.map((r,i)=>fmtAsH(`li`,{key:r.id,className:`py-3`,"data-testid":`rva-item`},
fmtAsH(`div`,{className:`flex flex-wrap items-start justify-between gap-2`},fmtAsH(`div`,{style:{minWidth:0,flex:`1 1 20rem`}},fmtAsH(`p`,{className:`text-xs text-slate-400`},`#${(d.from||1)+i} · ${fmtTtDate(r.created_at)}`),fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},fmtRvStars(r.rating),fmtAsH(`span`,{className:`font-semibold text-slate-800`},`${fmtRvModuleIcon[r.module]||``} ${r.subject_name}`),fmtTtPill(...({pending:[`Waiting`,`warn`],approved:[`Live`,`ok`],rejected:[`Rejected`,`bad`]}[r.status]||[r.status,`plain`]))),
r.title&&fmtAsH(`p`,{className:`mt-1 text-sm font-medium text-slate-800`},r.title),r.body&&fmtAsH(`p`,{className:`text-sm text-slate-600`},r.body),
fmtAsH(`p`,{className:`text-xs text-slate-500`},[r.display_name,r.traveller_type,r.travel_month,`booking #${r.booking_id}`].filter(Boolean).join(` · `)),
Object.keys(r.sub_ratings||{}).length>0&&fmtAsH(`p`,{className:`text-xs text-slate-500`},Object.entries(r.sub_ratings).map(([k,v])=>`${fmtRvAspectLabel[k]||k} ${v}/5`).join(` · `)),
r.reply&&fmtAsH(`p`,{className:`mt-1 rounded bg-slate-50 p-2 text-xs text-slate-700`},`Your reply: ${r.reply}`)),
fmtAsH(`div`,{className:`flex flex-wrap gap-2`},r.status!==`approved`&&fmtAsH(J,{onClick:()=>act(r,{status:`approved`},`Review published.`),"data-testid":`rva-approve`},`Approve`),r.status!==`rejected`&&fmtAsH(J,{variant:`secondary`,onClick:()=>act(r,{status:`rejected`,moderation_note:`Does not meet our review guidelines.`},`Review rejected.`),"data-testid":`rva-reject`},`Reject`))),
fmtAsH(`form`,{className:`mt-2 flex gap-2`,onSubmit:e=>{e.preventDefault();act(r,{reply:reply[r.id]??r.reply??``},`Reply saved.`)}},fmtAsH(`input`,{className:fmtAsIn,placeholder:`Write a public reply…`,value:reply[r.id]??r.reply??``,"aria-label":`Reply`,"data-testid":`rva-reply`,onChange:e=>setReply(p=>({...p,[r.id]:e.target.value}))}),fmtAsH(J,{type:`submit`,variant:`secondary`},`Reply`)))))),
d&&d.last_page>1&&fmtAsH(`div`,{className:`flex items-center justify-between text-sm`},fmtAsH(`span`,{className:`text-slate-500`},`Showing ${d.from}–${d.to} of ${d.total} · page ${d.current_page} of ${d.last_page}`),fmtAsH(`div`,{className:`flex gap-2`},fmtAsH(J,{variant:`secondary`,disabled:d.current_page<=1,onClick:()=>setF(p=>({...p,page:p.page-1}))},`← Prev`),fmtAsH(J,{variant:`secondary`,disabled:d.current_page>=d.last_page,onClick:()=>setF(p=>({...p,page:p.page+1}))},`Next →`))))}
