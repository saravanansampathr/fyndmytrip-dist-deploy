/* ===== Sign-up (traveller / travel agent), business verification, Customer journeys admin.
   Spliced into the portal bundle by patch_engagement.py. Bundle names used:
   U = jsx runtime, x = React, K = axios client, J = Button, X = Card, Mn = Link,
   kY = page title, Ys = useDispatch, ht = useNavigate, Rn = useSearchParams,
   zs = signed-in action, qs = store, q = error text. ===== */
var fmtEgSvc={flight:`Flights`,hotel:`Hotels`,bus:`Buses`,cab:`Cabs`,holiday:`Holidays`,insurance:`Insurance`,visa:`Visa`,cruise:`Cruises`,activity:`Activities`};
function fmtEgNum(v){return Number(v||0).toLocaleString(`en-IN`)}
function fmtEgRs(v){return `₹`+Number(v||0).toLocaleString(`en-IN`,{maximumFractionDigits:0})}
function fmtEgRole(){return qs.getState()?.auth?.user?.role||``}

/* ---------------------------------------------------------------- sign-up */
var fmtEgPerks={
customer:[[`✈️`,`Flights, hotels, holidays, buses and visas`,`Everything for your trip in one place.`],[`🎟️`,`Member-only coupon codes`,`Offers and price drops straight to your inbox (if you want them).`],[`🧾`,`All your bookings in My Trips`,`Tickets, invoices, cancellations and refunds in one place.`],[`👛`,`Wallet and quick checkout`,`Refunds come back to your wallet; saved travellers fill in for you.`]],
agent:[[`💼`,`Live B2B fares`,`Flights, hotels, buses, cabs and holidays at partner prices.`],[`💰`,`Commission on every booking`,`Plus your own markup, with a monthly statement.`],[`⚡`,`Instant ticketing from your wallet`,`Top up once, refunds come straight back.`],[`🌐`,`Your own brand`,`Branded quotations, and a white-label website and app when you grow.`]]};

function FmtSignup({agent:startAgent}){
let[params]=Rn(),nav=ht(),dispatch=Ys(),redirect=params.get(`redirect`);
let[type,setType]=(0,x.useState)(startAgent||params.get(`type`)===`agent`?`agent`:`customer`);
kY(type===`agent`?`Create a partner account`:`Create your free account`);
let[f,setF]=(0,x.useState)({name:``,email:``,phone:``,password:``,confirm:``,company_name:``,pan:``,gstin:``,city:``,state:``,address:``,offers:!1,terms:!1});
let[files,setFiles]=(0,x.useState)({}),[showDocs,setShowDocs]=(0,x.useState)(!1),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[done,setDone]=(0,x.useState)(null);
let set=(k,v)=>setF(p=>({...p,[k]:v})),isA=type===`agent`,brand=fmtEgBrand();
function inp(k,label,props,hint){return fmtEgIn(`su-`+k,label,{value:f[k],onChange:e=>set(k,e.target.value),...(props||{})},hint)}
async function submit(e){e.preventDefault();setM(null);
 if(f.password!==f.confirm){setM({ok:!1,text:`Passwords do not match.`});return}
 if(isA&&!f.terms){setM({ok:!1,text:`Please agree to the terms and privacy policy.`});return}
 setBusy(!0);
 try{let r;
  if(isA){let fd=new FormData;[[`company_name`,f.company_name],[`contact_name`,f.name],[`email`,f.email],[`phone`,f.phone],[`password`,f.password],[`pan`,f.pan],[`gstin`,f.gstin],[`city`,f.city],[`state`,f.state],[`address`,f.address]].forEach(([k,v])=>fd.append(k,v));
   fd.append(`consent`,`1`);fd.append(`marketing_consent`,f.offers?`1`:`0`);Object.entries(files).forEach(([k,v])=>v&&fd.append(`documents[${k}]`,v));
   r=(await K.post(`/agent-signup`,fd)).data;
   if(r.token&&r.user){dispatch(zs({user:r.user,token:r.token}));nav(`/business-verification?welcome=1`);return}
   setDone(r.message);return}
  r=(await K.post(`/auth/register`,{name:f.name,email:f.email,phone:f.phone||void 0,password:f.password,marketing_consent:f.offers})).data;
  dispatch(zs({user:r.user,token:r.token}));nav(redirect&&redirect.startsWith(`/`)?redirect:`/?welcome=1`)
 }catch(er){setM({ok:!1,text:q(er)})}finally{setBusy(!1)}}
if(done)return fmtAsH(`div`,{className:`mx-auto max-w-xl p-6`},fmtP2Card(fmtP2Title(`Application received`),fmtAsH(`p`,{className:`text-sm`},done),fmtAsH(Mn,{to:`/login`,className:`text-sm font-medium text-brand-teal-dark underline`},`Back to sign in`)));
let choice=(k,icon,title,sub)=>fmtAsH(`button`,{type:`button`,role:`radio`,"aria-checked":type===k,"data-testid":`signup-type-`+k,onClick:()=>{setType(k);setM(null)},
 className:`flex w-full items-start gap-3 rounded-xl border-2 p-3 text-left transition sm:p-4 `+(type===k?`border-brand-teal bg-teal-50/60 shadow-sm`:`border-slate-200 bg-white hover:border-slate-300`)},
 fmtAsH(`span`,{className:`text-2xl leading-none`,"aria-hidden":`true`},icon),
 fmtAsH(`span`,{className:`min-w-0`},fmtAsH(`span`,{className:`block text-sm font-bold text-brand-navy`},title),fmtAsH(`span`,{className:`block text-xs text-slate-600`},sub)),
 fmtAsH(`span`,{className:`ml-auto mt-0.5 h-4 w-4 shrink-0 rounded-full border-2 `+(type===k?`border-brand-teal bg-brand-teal`:`border-slate-300`),"aria-hidden":`true`}));
let docs=[[`pan`,`PAN card`],[`id_proof`,`Owner ID proof (Aadhaar or passport)`],[`gst`,`GST certificate`],[`address_proof`,`Office address proof`],[`iata`,`IATA certificate`]];
let perks=fmtEgPerks[type];
return fmtAsH(`div`,{className:`py-2`,"data-testid":`signup-page`},
fmtAsH(`div`,{className:`mx-auto grid max-w-5xl gap-6 lg:grid-cols-[1fr_340px]`},
fmtAsH(X,{className:`space-y-5`},
 fmtAsH(`div`,{className:`space-y-1`},fmtAsH(`h1`,{className:`text-xl font-bold text-brand-navy sm:text-2xl`},`Create your free ${brand} account`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`It takes a minute. Choose how you will use ${brand}.`)),
 fmtAsH(`div`,{role:`radiogroup`,"aria-label":`Account type`,className:`grid gap-3 sm:grid-cols-2`},
  choice(`customer`,`🧳`,`I'm a traveller`,`Book trips for myself, family or friends`),
  choice(`agent`,`🏢`,`I'm a travel agent / partner`,`B2B fares and commission for my agency`)),
 fmtAsH(`form`,{onSubmit:submit,className:`space-y-4`,"data-testid":`signup-form`,"data-type":type},
  isA&&inp(`company_name`,`Agency / company name`,{required:!0,autoComplete:`organization`}),
  fmtAsH(`div`,{className:`grid gap-4 sm:grid-cols-2`},
   inp(`name`,isA?`Your name (contact person)`:`Full name`,{required:!0,autoComplete:`name`}),
   inp(`email`,isA?`Business email`:`Email`,{type:`email`,required:!0,autoComplete:`email`},isA?`Bookings, invoices and commission statements come here.`:`Your tickets and booking updates come here.`),
   inp(`phone`,isA?`Business mobile`:`Mobile number (optional)`,{type:`tel`,required:isA,autoComplete:`tel`,inputMode:`tel`}),
   isA&&inp(`pan`,`Company or owner PAN`,{required:!0,maxLength:10,style:{textTransform:`uppercase`}},`10 characters, e.g. ABCDE1234F`),
   isA&&inp(`gstin`,`GSTIN (optional)`,{maxLength:15,style:{textTransform:`uppercase`}},`Add it to get GST invoices for your bookings.`),
   isA&&inp(`city`,`City`,{required:!0}),
   isA&&inp(`state`,`State`,{required:!0}),
   fmtAsH(FmtEgPw,{id:`su-password`,label:`Password`,value:f.password,onChange:e=>set(`password`,e.target.value),minLength:8,autoComplete:`new-password`,hint:`At least 8 characters.`}),
   fmtAsH(FmtEgPw,{id:`su-confirm`,label:`Confirm password`,value:f.confirm,onChange:e=>set(`confirm`,e.target.value),minLength:8,autoComplete:`new-password`})),
  isA&&fmtAsField(`Office address`,fmtAsH(`textarea`,{id:`su-address`,rows:2,required:!0,className:fmtAsIn,value:f.address,onChange:e=>set(`address`,e.target.value)})),
  isA&&fmtAsH(`div`,{className:`rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-3`},
   fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},
    fmtAsH(`p`,{className:`text-sm text-slate-700`},fmtAsH(`b`,{},`Your account is created right away.`),` To start booking we check your PAN and ID proof, usually within one working day.`),
    fmtAsH(`button`,{type:`button`,className:`text-sm font-semibold text-brand-teal-dark underline`,onClick:()=>setShowDocs(v=>!v),"data-testid":`signup-docs-toggle`},showDocs?`Upload later`:`Upload documents now`)),
   showDocs&&fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-2`},...docs.map(([k,l])=>fmtAsField(l,fmtAsH(`input`,{type:`file`,accept:`.pdf,.jpg,.jpeg,.png`,className:`block w-full text-sm`,onChange:e=>setFiles(p=>({...p,[k]:e.target.files[0]}))})))),
   !showDocs&&fmtAsH(`p`,{className:`text-xs text-slate-500`},`You can also upload them later from Business verification in your account.`)),
  fmtAsH(`label`,{className:`flex items-start gap-2 text-sm text-slate-700`},fmtAsH(`input`,{type:`checkbox`,className:`mt-0.5`,checked:f.offers,onChange:e=>set(`offers`,e.target.checked),"data-testid":`signup-offers`}),
   fmtAsH(`span`,{},isA?`Send me partner offers, new fares, coupon codes and product updates by email. You can stop any time.`:`Send me offers, coupon codes and price drops by email. You can stop any time.`)),
  isA?fmtAsH(`label`,{className:`flex items-start gap-2 text-sm text-slate-700`},fmtAsH(`input`,{type:`checkbox`,className:`mt-0.5`,checked:f.terms,onChange:e=>set(`terms`,e.target.checked),"data-testid":`signup-terms`}),
   fmtAsH(`span`,{},`I agree to the `,fmtAsH(`a`,{href:`/terms-and-conditions`,target:`_blank`,className:`underline`},`terms`),` and the `,fmtAsH(`a`,{href:`/privacy-policy`,target:`_blank`,className:`underline`},`privacy policy`),`, and allow my documents to be checked.`))
   :fmtAsH(`p`,{className:`text-xs text-slate-500`},`By creating an account you agree to the `,fmtAsH(`a`,{href:`/terms-and-conditions`,target:`_blank`,className:`underline`},`terms`),` and `,fmtAsH(`a`,{href:`/privacy-policy`,target:`_blank`,className:`underline`},`privacy policy`),`.`),
  fmtAsMsg(m),
  fmtAsH(J,{type:`submit`,disabled:busy,className:`w-full`,"data-testid":`signup-submit`},busy?`Creating your account…`:isA?`Create partner account`:`Create free account`),
  fmtAsH(`p`,{className:`text-center text-sm text-slate-500`},`Already have an account? `,fmtAsH(Mn,{to:redirect?`/login?redirect=${encodeURIComponent(redirect)}`:`/login`,className:`font-medium text-brand-teal-dark hover:underline`},`Sign in`)))),
fmtAsH(`aside`,{className:`space-y-3`,"aria-label":`Why create an account`},
 fmtAsH(`div`,{className:`rounded-xl bg-brand-navy p-5 text-white shadow-sm`},
  fmtAsH(`p`,{className:`text-xs font-semibold uppercase tracking-wide text-white/70`},isA?`For travel agents`:`For travellers`),
  fmtAsH(`h2`,{className:`mt-1 text-lg font-bold`},isA?`Grow your agency with ${brand}`:`Travel smarter with ${brand}`),
  fmtAsH(`ul`,{className:`mt-4 space-y-3`},...perks.map(([i,t,d])=>fmtAsH(`li`,{className:`flex gap-3`},fmtAsH(`span`,{className:`text-xl leading-none`,"aria-hidden":`true`},i),fmtAsH(`span`,{},fmtAsH(`span`,{className:`block text-sm font-semibold`},t),fmtAsH(`span`,{className:`block text-xs text-white/75`},d)))))),
 fmtAsH(`p`,{className:`px-1 text-xs text-slate-500`},`Free to join. No card needed.`))))}
function FmtAgentSignupRoute(){return fmtAsH(FmtSignup,{agent:!0})}

/* --------------------------------------------------- business verification */
var fmtEgKyc={awaiting_documents:[`Upload your documents`,`Upload your PAN and an ID proof. We check them, usually within one working day, and then you can book.`,`border-amber-200 bg-amber-50 text-amber-900`],
pending:[`Documents under review`,`Thanks! We are checking your documents and will email you as soon as you can book.`,`border-sky-200 bg-sky-50 text-sky-900`],
rejected:[`Please upload new documents`,``,`border-red-200 bg-red-50 text-red-900`],
verified:[`Your business is verified`,`You can book at partner fares and earn commission on every booking.`,`border-emerald-200 bg-emerald-50 text-emerald-900`]};
function FmtBizVerify(){kY(`Business verification`);
let[params]=Rn(),[d,setD]=(0,x.useState)(null),[files,setFiles]=(0,x.useState)({}),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[err,setErr]=(0,x.useState)(null);
let load=()=>K.get(`/agent/verification`).then(r=>setD(r.data.data)).catch(e=>setErr(q(e)));
(0,x.useEffect)(()=>{load()},[]);
if(err)return fmtAsH(`div`,{className:`p-6`},fmtAsMsg({ok:!1,text:err}));
if(!d)return fmtAsH(`div`,{className:`p-6 text-sm text-slate-500`},`Loading…`);
let[title,text,cls]=fmtEgKyc[d.status]||fmtEgKyc.verified,have={};(d.documents||[]).forEach(x=>{have[x.type]=x});
async function upload(e){e.preventDefault();setBusy(!0);setM(null);let fd=new FormData;Object.entries(files).forEach(([k,v])=>v&&fd.append(`documents[${k}]`,v));
 try{let r=await K.post(`/agent/verification`,fd);setD(r.data.data);setFiles({});setM({ok:!0,text:`Uploaded. Thank you!`});e.target.reset()}catch(er){setM({ok:!1,text:q(er)})}finally{setBusy(!1)}}
let open=d.status!==`verified`;
return fmtAsH(`div`,{className:`mx-auto max-w-3xl space-y-4 p-4 sm:p-6`},
 params.get(`welcome`)&&fmtAsH(`div`,{className:`rounded-xl border border-emerald-200 bg-white p-4 shadow-sm`,"data-testid":`agent-welcome`},fmtAsH(`p`,{className:`text-lg font-bold text-brand-navy`},`🎉 Welcome, ${d.company_name}!`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Your partner account is ready and we have emailed you the next steps. You can look around, search fares and set up your markup now.`)),
 fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Business verification`),
 fmtAsH(`div`,{className:`rounded-xl border p-4 `+cls,"data-testid":`kyc-status`,"data-status":d.status},fmtAsH(`p`,{className:`font-semibold`},title),fmtAsH(`p`,{className:`text-sm`},d.status===`rejected`?`We could not verify your business: ${d.rejection_reason||`please check the documents`}. Upload corrected documents below.`:text),
  !d.can_book&&fmtAsH(`p`,{className:`mt-1 text-xs`},`Booking unlocks once your business is verified.`)),
 fmtP2Card(fmtP2Title(`Your documents`),
  fmtAsH(`form`,{onSubmit:upload,className:`space-y-3`},
   fmtAsH(`ul`,{className:`divide-y divide-slate-100`},...(d.types||[]).map(t=>{let h=have[t.type];return fmtAsH(`li`,{className:`flex flex-wrap items-center justify-between gap-2 py-3`},
    fmtAsH(`div`,{},fmtAsH(`p`,{className:`text-sm font-medium text-slate-800`},t.label,t.required?` *`:` (optional)`),
     fmtAsH(`p`,{className:`text-xs `+(h?(h.status===`verified`?`text-emerald-700`:h.status===`rejected`?`text-red-700`:`text-sky-700`):`text-slate-500`)},h?(h.status===`verified`?`✓ Verified`:h.status===`rejected`?`Not accepted, upload again`:`Uploaded, under review`):`Not uploaded yet`)),
    open&&fmtAsH(`input`,{type:`file`,accept:`.pdf,.jpg,.jpeg,.png`,"aria-label":`Upload `+t.label,className:`max-w-full text-sm`,onChange:e=>setFiles(p=>({...p,[t.type]:e.target.files[0]}))}))})),
   open&&fmtP2Row(fmtAsH(J,{type:`submit`,disabled:busy||!Object.values(files).some(Boolean),"data-testid":`kyc-upload`},busy?`Uploading…`:`Upload`),fmtAsH(`span`,{className:`text-xs text-slate-500`},`PDF, JPG or PNG, up to 5 MB each.`),fmtAsMsg(m)))),
 fmtAsH(`div`,{className:`flex flex-wrap gap-3`},fmtAsH(Mn,{to:`/dashboard`,className:`text-sm font-medium text-brand-teal-dark underline`},`Go to my dashboard`),fmtAsH(Mn,{to:`/support-tickets`,className:`text-sm font-medium text-brand-teal-dark underline`},`Need help? Contact us`)))}

/* -------------------------------------------------------- Customer journeys */
var fmtEgTrig={after_signup:[`Send`,`days after sign-up`],no_booking:[`Send`,`days after sign-up, if no booking yet`],idle:[`After`,`days without a visit or booking`],repeat:[`Every`,`days`]};
var fmtEgKind={offer:`Offer`,coupon:`New coupon`,new_service:`New service`,news:`News`};
var fmtEgAct={any:`Everyone`,new:`Joined in the last 30 days`,active:`Active in the last 30 days`,idle:`Quiet for 30+ days`,never_booked:`Never booked`,booked:`Booked before`};
var fmtEgAud={all:`Customers and agents`,customers:`Customers only`,agents:`Agents only`};
function fmtEgSel(v,on,opts,extra){return fmtAsH(`select`,{className:fmtAsIn,value:v??``,onChange:e=>on(e.target.value),...(extra||{})},...Object.entries(opts).map(([k,l])=>fmtAsH(`option`,{value:k},l)))}
function fmtEgTile(label,v,sub){return fmtAsH(`div`,{className:`rounded-xl border border-slate-200 bg-white p-3`},fmtAsH(`p`,{className:`text-xs font-medium text-slate-500`},label),fmtAsH(`p`,{className:`text-xl font-bold text-brand-navy`},v),sub&&fmtAsH(`p`,{className:`text-xs text-slate-500`},sub))}
function fmtEgChip(t,c){return fmtAsH(`span`,{className:`rounded-full px-2 py-0.5 text-[11px] font-semibold `+c},t)}

function FmtJourneysPage(){kY(`Customer journeys`);
let[d,setD]=(0,x.useState)(null),[tab,setTab]=(0,x.useState)(`journey`),[err,setErr]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
let load=()=>K.get(`/engagement`).then(r=>setD(r.data.data)).catch(e=>setErr(q(e)));
(0,x.useEffect)(()=>{load()},[]);
if(err)return fmtAsH(`div`,{className:`p-6`},fmtAsMsg({ok:!1,text:err}));
if(!d)return fmtAsH(`div`,{className:`p-6 text-sm text-slate-500`},`Loading…`);
let master=d.scope.type===`master`,t=d.stats.totals;
async function save(body,ok){setBusy(!0);setM(null);try{let r=await K.put(`/engagement`,body);setD(r.data.data);setM({ok:!0,text:ok||`Saved.`})}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
async function runNow(){setBusy(!0);setM(null);try{let r=await K.post(`/engagement/run-now`);let x2=r.data.data;setM({ok:!0,text:`Sent ${x2.sent} journey emails, ${x2.announcements} announcements processed, ${x2.conversions} new bookings credited.${x2.skipped?` `+x2.skipped:``}`});load()}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
let tabs=[[`journey`,`Journey`],[`announce`,`Announcements`],[`results`,`Results`]].concat(master?[[`settings`,`Settings`]]:[]);
return fmtAsH(`div`,{className:`mx-auto max-w-6xl space-y-4 p-4 sm:p-6`,"data-testid":`journeys-page`},
 fmtAsH(`div`,{className:`flex flex-wrap items-start justify-between gap-3`},
  fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Customer journeys`),
   fmtAsH(`p`,{className:`max-w-2xl text-sm text-slate-600`},`Automatic emails after sign-up and to quiet accounts, plus announcements. Every button is a tracked link to the right page, so you can see which emails bring bookings.`)),
  fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},
   fmtEgChip(d.enabled&&d.mode!==`off`?`● Running`:`● Off`,d.enabled&&d.mode!==`off`?`bg-emerald-100 text-emerald-800`:`bg-slate-200 text-slate-700`),
   master&&fmtAsH(J,{variant:`secondary`,disabled:busy,onClick:runNow,"data-testid":`journeys-run`},`Run now`))),
 fmtAsH(`div`,{className:`grid grid-cols-2 gap-3 sm:grid-cols-5`},fmtEgTile(`Emails sent`,fmtEgNum(t.sent),`last ${d.stats.days} days`),fmtEgTile(`Opened`,fmtEgNum(t.opened),t.sent?Math.round(100*t.opened/t.sent)+`%`:null),fmtEgTile(`Clicked`,fmtEgNum(t.clicked),t.sent?Math.round(100*t.clicked/t.sent)+`%`:null),fmtEgTile(`Bookings`,fmtEgNum(t.booked),t.clicked?Math.round(100*t.booked/t.clicked)+`% of clicks`:null),fmtEgTile(`Revenue`,fmtEgRs(t.revenue),`from email clicks`)),
 !master&&fmtAsH(FmtEgMode,{d,save,busy}),
 fmtAsH(`div`,{role:`tablist`,className:`flex gap-1 overflow-x-auto border-b border-slate-200`},...tabs.map(([k,l])=>fmtAsH(`button`,{type:`button`,role:`tab`,"aria-selected":tab===k,onClick:()=>setTab(k),"data-testid":`journeys-tab-`+k,
  className:`whitespace-nowrap border-b-2 px-3 py-2 text-sm font-semibold `+(tab===k?`border-brand-teal text-brand-navy`:`border-transparent text-slate-500 hover:text-slate-700`)},l))),
 fmtAsMsg(m),
 tab===`journey`&&fmtAsH(FmtEgSteps,{d,save,busy,editable:master||d.mode===`own`}),
 tab===`announce`&&fmtAsH(FmtEgAnnounce,{d,reload:load}),
 tab===`results`&&fmtAsH(FmtEgResults,{d}),
 tab===`settings`&&master&&fmtAsH(FmtEgSettings,{d,save,busy}))}

function FmtEgMode({d,save,busy}){let opts=[[`master`,`Follow ${`FyndMyTrip`}'s journey`,`Same emails and timings, in your brand.`],[`own`,`Run my own`,`Your own timings, coupon codes and on/off per email.`],[`off`,`Off`,`No journey emails or announcements to your customers and agents.`]].filter(o=>o[0]!==`own`||d.may_run_own);
return fmtP2Card(fmtP2Title(`Your customers' journey`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Emails go out with your name, colours and support details, from your own mail provider if you have connected one (Partner gateways). Edit the texts in Admin settings → Messages.`),
 fmtAsH(`div`,{className:`grid gap-2 sm:grid-cols-3`,role:`radiogroup`},...opts.map(([k,l,s])=>fmtAsH(`button`,{type:`button`,role:`radio`,"aria-checked":d.mode===k,disabled:busy,"data-testid":`journeys-mode-`+k,onClick:()=>d.mode!==k&&save({mode:k},`Saved.`),
  className:`rounded-lg border-2 p-3 text-left `+(d.mode===k?`border-brand-teal bg-teal-50/60`:`border-slate-200 hover:border-slate-300`)},fmtAsH(`p`,{className:`text-sm font-semibold text-brand-navy`},l),fmtAsH(`p`,{className:`text-xs text-slate-600`},s)))))}

function FmtEgSteps({d,save,busy,editable}){
let[s,setS]=(0,x.useState)(()=>Object.fromEntries(d.steps.map(st=>[st.key,{enabled:!!st.enabled,days:st.days,cooldown:st.cooldown,audience:st.audience,coupon_code:st.coupon_code||``,path:st.path||``}])));
let[tm,setTm]=(0,x.useState)({}),stats=Object.fromEntries(d.stats.steps.map(r=>[r.step,r]));
(0,x.useEffect)(()=>{setS(Object.fromEntries(d.steps.map(st=>[st.key,{enabled:!!st.enabled,days:st.days,cooldown:st.cooldown,audience:st.audience,coupon_code:st.coupon_code||``,path:st.path||``}])))},[d]);
let up=(k,f,v)=>setS(p=>({...p,[k]:{...p[k],[f]:v}}));
async function test(k,as){setTm(p=>({...p,[k]:{ok:!0,text:`Sending…`}}));try{let r=await K.post(`/engagement/test`,{step:k,as});setTm(p=>({...p,[k]:{ok:!0,text:r.data.message}}))}catch(e){setTm(p=>({...p,[k]:{ok:!1,text:q(e)}}))}}
let dirty=JSON.stringify(s)!==JSON.stringify(Object.fromEntries(d.steps.map(st=>[st.key,{enabled:!!st.enabled,days:st.days,cooldown:st.cooldown,audience:st.audience,coupon_code:st.coupon_code||``,path:st.path||``}])));
return fmtAsH(`div`,{className:`space-y-3`},
 !editable&&fmtAsH(`p`,{className:`rounded-lg bg-slate-100 p-3 text-sm text-slate-600`},`You are following FyndMyTrip's journey. Choose "Run my own" above to change timings.`),
 ...d.steps.map(st=>{let v=s[st.key]||{},r=stats[st.key]||{},[pre,post]=fmtEgTrig[st.trigger]||[`After`,`days`],dis=!editable;
 return fmtAsH(`div`,{className:`space-y-3 rounded-lg border border-slate-200 bg-white p-4 shadow-sm sm:p-5`,"data-testid":`journey-step-`+st.key},
  fmtAsH(`div`,{className:`flex flex-wrap items-start justify-between gap-3`},
   fmtAsH(`div`,{className:`min-w-0 flex-1`},
    fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},fmtAsH(`h3`,{className:`text-base font-semibold text-brand-navy`},st.label),
     st.marketing?fmtEgChip(`Offer · needs consent`,`bg-pink-100 text-pink-800`):fmtEgChip(`Account tip`,`bg-indigo-100 text-indigo-800`),st.ai&&fmtEgChip(d.ai_connected?`AI written`:`AI (rules until a model is connected)`,`bg-emerald-100 text-emerald-800`)),
    fmtAsH(`p`,{className:`text-sm text-slate-600`},st.about)),
   fmtAsH(`label`,{className:`flex items-center gap-2 text-sm font-medium`},fmtAsH(`input`,{type:`checkbox`,checked:!!v.enabled,disabled:dis,onChange:e=>up(st.key,`enabled`,e.target.checked),"aria-label":`Send `+st.label}),v.enabled?`On`:`Off`)),
  fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`},
   st.key===`welcome`?fmtAsField(`When`,fmtAsH(`p`,{className:`py-2 text-sm text-slate-700`},`Right after sign-up`)):
   fmtAsField(pre+` … `+post,fmtAsH(`input`,{type:`number`,min:st.trigger===`repeat`?1:0,max:730,className:fmtAsIn,value:v.days??0,disabled:dis,onChange:e=>up(st.key,`days`,Number(e.target.value))})),
   st.trigger===`idle`&&fmtAsField(`Not again for (days)`,fmtAsH(`input`,{type:`number`,min:1,max:730,className:fmtAsIn,value:v.cooldown??60,disabled:dis,onChange:e=>up(st.key,`cooldown`,Number(e.target.value))})),
   fmtAsField(`Who`,fmtEgSel(v.audience,x2=>up(st.key,`audience`,x2),st.key===`verify_reminder`?{agents:`Agents only`}:fmtEgAud,{disabled:dis})),
   st.coupon&&fmtAsField(`Coupon code`,fmtAsH(`input`,{className:fmtAsIn,value:v.coupon_code,disabled:dis,placeholder:`e.g. FIRST10`,onChange:e=>up(st.key,`coupon_code`,e.target.value.toUpperCase())}),`Must be a live coupon.`),
   fmtAsField(`Button opens`,fmtAsH(`input`,{className:fmtAsIn,value:v.path,disabled:dis,placeholder:`Default page`,onChange:e=>up(st.key,`path`,e.target.value)}),`A page like /holidays, or leave empty.`)),
  fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-2`},
   fmtAsH(`p`,{className:`text-xs text-slate-500`},`Sent ${fmtEgNum(r.sent)} · clicked ${fmtEgNum(r.clicked)} (${r.click_rate||0}%) · bookings ${fmtEgNum(r.booked)} · ${fmtEgRs(r.revenue)}`),
   fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},...(st.events.length>1?[[`customer`,`Test (traveller)`],[`agent`,`Test (agent)`]]:[[st.key===`verify_reminder`?`agent`:`customer`,`Send me a test`]]).map(([as,l])=>fmtAsH(`button`,{type:`button`,className:`text-xs font-semibold text-brand-teal-dark underline`,onClick:()=>test(st.key,as)},l)),fmtAsMsg(tm[st.key]))))}),
 editable&&fmtAsH(`div`,{className:`sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-white/95 p-3 shadow-sm backdrop-blur`},
  fmtAsH(J,{disabled:busy||!dirty,onClick:()=>save({steps:s},`Journey saved.`),"data-testid":`journeys-save`},busy?`Saving…`:`Save journey`),
  fmtAsH(`p`,{className:`text-xs text-slate-500`},`Texts and subjects: `,fmtAsH(Mn,{to:`/admin-settings`,className:`underline`},`Admin settings → Messages`),` (look for "Journey:").`)))}

function FmtEgAnnounce({d,reload}){
let blank={kind:`offer`,title:``,body:``,coupon_code:``,cta_label:`Book now`,cta_path:``,audience:`all`,interest:``,activity:`any`};
let[f,setF]=(0,x.useState)(blank),[count,setCount]=(0,x.useState)(null),[when,setWhen]=(0,x.useState)(``),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
let set=(k,v)=>setF(p=>({...p,[k]:v}));
(0,x.useEffect)(()=>{let off=!1,tm=setTimeout(()=>K.get(`/engagement/audience`,{params:{audience:f.audience,interest:f.interest||void 0,activity:f.activity}}).then(r=>{off||setCount(r.data.data.count)}).catch(()=>{}),250);return()=>{off=!0;clearTimeout(tm)}},[f.audience,f.interest,f.activity]);
async function go(send){setBusy(!0);setM(null);try{let body={...f,interest:f.interest||null,coupon_code:f.coupon_code||null,cta_path:f.cta_path||null};
 let id=(await K.post(`/engagement/announcements`,body)).data.data.id;
 if(send){let r=await K.post(`/engagement/announcements/${id}/send`,when?{send_at:new Date(when).toISOString()}:{});setM({ok:!0,text:r.data.message})}else setM({ok:!0,text:`Saved as a draft.`});
 setF(blank);setWhen(``);reload()}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
async function sendDraft(a){try{await K.post(`/engagement/announcements/${a.id}/send`,{});reload()}catch(e){setM({ok:!1,text:q(e)})}}
async function del(a){try{await K.delete(`/engagement/announcements/${a.id}`);reload()}catch(e){setM({ok:!1,text:q(e)})}}
let svc={'':`Any service`};(d.services||[]).forEach(k=>svc[k]=`Interested in `+(fmtEgSvc[k]||k));
return fmtAsH(`div`,{className:`grid gap-4 lg:grid-cols-[1fr_380px]`},
 fmtP2Card(fmtP2Title(`New announcement`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`For a new coupon, a new service or an offer. Goes once to the people you choose who agreed to offers.`+(d.settings?.auto_announce_coupons?` New coupons are also announced automatically.`:``)),
  fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-2`},
   fmtAsField(`Type`,fmtEgSel(f.kind,v=>set(`kind`,v),fmtEgKind)),
   fmtAsField(`Coupon code (optional)`,fmtAsH(`input`,{className:fmtAsIn,value:f.coupon_code,onChange:e=>set(`coupon_code`,e.target.value.toUpperCase())}))),
  fmtAsField(`Subject / headline`,fmtAsH(`input`,{className:fmtAsIn,value:f.title,maxLength:150,"data-testid":`ann-title`,onChange:e=>set(`title`,e.target.value),placeholder:`e.g. Now book cruises from Chennai`})),
  fmtAsField(`Message`,fmtAsH(`textarea`,{rows:4,className:fmtAsIn,value:f.body,"data-testid":`ann-body`,onChange:e=>set(`body`,e.target.value)})),
  fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-2`},
   fmtAsField(`Button text`,fmtAsH(`input`,{className:fmtAsIn,value:f.cta_label,maxLength:28,onChange:e=>set(`cta_label`,e.target.value)})),
   fmtAsField(`Button opens`,fmtAsH(`input`,{className:fmtAsIn,value:f.cta_path,placeholder:`/cruises`,onChange:e=>set(`cta_path`,e.target.value)}),`Empty: the service page, or home.`)),
  fmtP2Title(`Who gets it`),
  fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},fmtAsField(`People`,fmtEgSel(f.audience,v=>set(`audience`,v),fmtEgAud)),fmtAsField(`Interest`,fmtEgSel(f.interest,v=>set(`interest`,v),svc)),fmtAsField(`Activity`,fmtEgSel(f.activity,v=>set(`activity`,v),fmtEgAct))),
  fmtAsH(`p`,{className:`rounded-lg bg-slate-50 p-2 text-sm text-slate-700`,"data-testid":`ann-count`},count===null?`Counting…`:`Will reach ${fmtEgNum(count)} ${count===1?`person`:`people`} (only those who agreed to offers).`),
  fmtAsH(`div`,{className:`flex flex-wrap items-end gap-3`},
   fmtAsField(`Send later (optional)`,fmtAsH(`input`,{type:`datetime-local`,className:fmtAsIn,value:when,onChange:e=>setWhen(e.target.value)})),
   fmtAsH(J,{disabled:busy||!f.title||!f.body,onClick:()=>go(!0),"data-testid":`ann-send`},when?`Schedule`:`Send now`),
   fmtAsH(J,{variant:`secondary`,disabled:busy||!f.title||!f.body,onClick:()=>go(!1)},`Save draft`)),fmtAsMsg(m)),
 fmtP2Card(fmtP2Title(`Sent and scheduled`),(d.announcements||[]).length?fmtAsH(`ul`,{className:`divide-y divide-slate-100`},...d.announcements.map(a=>fmtAsH(`li`,{className:`py-2`},
  fmtAsH(`div`,{className:`flex items-start justify-between gap-2`},fmtAsH(`p`,{className:`text-sm font-medium text-slate-800`},a.title),fmtEgChip(a.status,a.status===`sent`?`bg-emerald-100 text-emerald-800`:a.status===`draft`?`bg-slate-100 text-slate-700`:`bg-amber-100 text-amber-800`)),
  fmtAsH(`p`,{className:`text-xs text-slate-500`},`${fmtEgKind[a.kind]||a.kind} · ${fmtEgAud[a.audience]||a.audience}${a.interest?` · `+(fmtEgSvc[a.interest]||a.interest):``} · sent to ${fmtEgNum(a.sent_count)}`),
  a.status===`draft`&&fmtAsH(`div`,{className:`mt-1 flex gap-3`},fmtAsH(`button`,{type:`button`,className:`text-xs font-semibold text-brand-teal-dark underline`,onClick:()=>sendDraft(a)},`Send now`),fmtAsH(`button`,{type:`button`,className:`text-xs font-semibold text-red-700 underline`,onClick:()=>del(a)},`Delete`))))):fmtAsH(`p`,{className:`text-sm text-slate-500`},`Nothing yet.`)))}

function FmtEgResults({d}){let rows=d.stats.steps.filter(r=>r.sent>0||r.step!==`announcement`);
return fmtAsH(`div`,{className:`space-y-4`},fmtP2Card(fmtP2Title(`By email (last ${d.stats.days} days)`),
 fmtAsH(`div`,{className:`overflow-x-auto`},fmtAsH(`table`,{className:`min-w-full text-sm`},
  fmtAsH(`thead`,{},fmtAsH(`tr`,{className:`text-left text-xs uppercase tracking-wide text-slate-500`},...[`Email`,`Sent`,`Opened`,`Clicked`,`Bookings`,`Revenue`].map(h=>fmtAsH(`th`,{className:`px-2 py-2`},h)))),
  fmtAsH(`tbody`,{},...rows.map(r=>fmtAsH(`tr`,{className:`border-t border-slate-100`},fmtAsH(`td`,{className:`px-2 py-2 font-medium text-slate-800`},r.label),fmtAsH(`td`,{className:`px-2 py-2`},fmtEgNum(r.sent)),fmtAsH(`td`,{className:`px-2 py-2`},fmtEgNum(r.opened)),fmtAsH(`td`,{className:`px-2 py-2`},`${fmtEgNum(r.clicked)} (${r.click_rate}%)`),fmtAsH(`td`,{className:`px-2 py-2`},`${fmtEgNum(r.booked)} (${r.booking_rate}%)`),fmtAsH(`td`,{className:`px-2 py-2`},fmtEgRs(r.revenue))))))),
 fmtAsH(`p`,{className:`text-xs text-slate-500`},`Opens are counted when the email's images load, so the real number is higher. A booking counts when it is paid within ${d.settings?.attribution_days||7} days of a click.`)),
 fmtP2Card(fmtP2Title(`Latest emails`),(d.recent||[]).length?fmtAsH(`ul`,{className:`divide-y divide-slate-100`},...d.recent.map(r=>fmtAsH(`li`,{className:`flex flex-wrap items-center justify-between gap-2 py-2 text-sm`},
  fmtAsH(`span`,{},fmtAsH(`b`,{},(d.stats.steps.find(s=>s.step===r.step)||{}).label||r.step),` to ${r.to}`,r.ai?` · AI`:``),fmtAsH(`span`,{className:`text-xs text-slate-500`},[r.opened&&`opened`,r.clicked&&`clicked`,r.booked&&`booked ${fmtEgRs(r.revenue)}`].filter(Boolean).join(` · `)||`sent`,` · `,new Date(r.sent_at).toLocaleString(`en-IN`))))):fmtAsH(`p`,{className:`text-sm text-slate-500`},`No emails yet. Journey emails start with new sign-ups.`)))}

function FmtEgSettings({d,save,busy}){let[s,setS]=(0,x.useState)(()=>JSON.parse(JSON.stringify(d.settings||{})));let set=fmtP2Set(setS);
let num=(path,label,hint,min,max)=>fmtAsField(label,fmtAsH(`input`,{type:`number`,min,max,className:fmtAsIn,value:fmtP2Get(s,path)??``,onChange:e=>set(path,Number(e.target.value))}),hint);
let body=()=>({settings:{enabled:!!s.enabled,send_from_hour:s.send_from_hour,send_until_hour:s.send_until_hour,timezone:s.timezone,max_marketing_per_week:s.max_marketing_per_week,attribution_days:s.attribution_days,batch_size:s.batch_size,auto_announce_coupons:!!s.auto_announce_coupons,use_ai:!!s.use_ai,partners_may_run_own:!!s.partners_may_run_own,agent_signup:{mode:s.agent_signup?.mode||`instant`,book_before_verification:!!s.agent_signup?.book_before_verification}}});
return fmtAsH(`div`,{className:`space-y-4`},
 fmtP2Card(fmtP2Title(`Sending`),fmtP2Chk(s,set,`enabled`,`Customer journeys are on`),
  fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},num(`send_from_hour`,`Send from (hour)`,`Local time, 0-23`,0,23),num(`send_until_hour`,`Send until (hour)`,null,1,24),fmtP2Txt(s,set,`timezone`,`Time zone`)),
  fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},num(`max_marketing_per_week`,`Most offer emails per person per week`,`Journey offers and announcements together. Never more than one journey email a day.`,0,14),num(`attribution_days`,`Count a booking within (days of a click)`,null,1,60),num(`batch_size`,`Most emails per run (every 15 min)`,null,10,5000)),
  fmtP2Chk(s,set,`auto_announce_coupons`,`Announce new coupons automatically to the people they apply to`),
  fmtP2Chk(s,set,`use_ai`,`Let the AI model write the personal "can we help you book?" note`),
  fmtAsH(`p`,{className:`text-xs text-slate-500`},d.ai_connected?`An AI model is connected (AI & automation).`:`No AI model is connected, so built-in rules write it from the person's last search or booking. Connect one in AI & automation → Your AI.`)),
 fmtP2Card(fmtP2Title(`Travel agent sign-up`),
  fmtAsField(`New agent accounts`,fmtEgSel(s.agent_signup?.mode||`instant`,v=>set(`agent_signup.mode`,v),{instant:`Created instantly; documents checked after`,approval:`Created only after staff approve the documents`})),
  fmtP2Chk(s,set,`agent_signup.book_before_verification`,`Allow booking before documents are verified (not recommended)`),
  fmtAsH(`p`,{className:`text-xs text-slate-500`},`Check documents in Admin settings → Agent sign-ups.`)),
 fmtP2Card(fmtP2Title(`White-label partners`),fmtP2Chk(s,set,`partners_may_run_own`,`Partners may run their own journey`),
  (d.partners||[]).length?fmtAsH(`ul`,{className:`divide-y divide-slate-100 text-sm`},...d.partners.map(p=>fmtAsH(`li`,{className:`flex justify-between py-1.5`},fmtAsH(`span`,{},p.name),fmtAsH(`span`,{className:`text-slate-500`},{master:`Follows FyndMyTrip`,own:`Own journey`,off:`Off`}[p.mode]||p.mode)))):fmtAsH(`p`,{className:`text-sm text-slate-500`},`No white-label partners yet.`)),
 fmtAsH(J,{disabled:busy,onClick:()=>save(body(),`Settings saved.`),"data-testid":`journeys-settings-save`},busy?`Saving…`:`Save settings`))}

/* ------------------------------------------------- shared: password field, brand */
function fmtEgBrand(){return String(fmtBN()).replace(/\s*\((master|default)\)\s*$/i,``)}
function FmtEgPw({id,label,value,onChange,autoComplete,minLength,extra,hint}){let[show,setShow]=(0,x.useState)(!1);
return fmtAsH(`div`,{className:`space-y-1`},
 extra?fmtAsH(`div`,{className:`flex items-center justify-between gap-2`},fmtAsH(`label`,{htmlFor:id,className:`block text-sm font-medium text-slate-700`},label),extra):fmtAsH(`label`,{htmlFor:id,className:`block text-sm font-medium text-slate-700`},label),
 fmtAsH(`div`,{className:`relative`},
  fmtAsH(`input`,{id,name:id,type:show?`text`:`password`,value,onChange,required:!0,minLength,autoComplete,className:fmtAsIn+` pr-16`}),
  fmtAsH(`button`,{type:`button`,onClick:()=>setShow(v=>!v),"aria-label":show?`Hide password`:`Show password`,"aria-pressed":show,"data-testid":`pw-toggle-`+id,
   className:`absolute inset-y-0 right-0 flex items-center gap-1 px-3 text-xs font-semibold text-slate-500 hover:text-brand-navy`},fmtAsH(`span`,{"aria-hidden":`true`},show?`🙈`:`👁`),show?`Hide`:`Show`)),
 hint&&fmtAsH(`p`,{className:`text-xs text-slate-500`},hint))}
function fmtEgIn(id,label,props,hint){return fmtAsH(`div`,{className:`space-y-1`},fmtAsH(`label`,{htmlFor:id,className:`block text-sm font-medium text-slate-700`},label),fmtAsH(`input`,{id,name:id,className:fmtAsIn,...props}),hint&&fmtAsH(`p`,{className:`text-xs text-slate-500`},hint))}

/* ------------------------------------------------- offers side panel (slides) */
var fmtEgArt={flight:`flight`,hotel:`hotel`,bus:`bus`,cab:`cab`,holiday:`beach`,insurance:`insurance`,visa:`visa`,cruise:`cruise`,activity:`activity`};
function fmtEgTill(d){let t=new Date(d);return t.toLocaleDateString(`en-IN`,t.getFullYear()===new Date().getFullYear()?{day:`numeric`,month:`short`}:{day:`numeric`,month:`short`,year:`numeric`})}
function fmtEgCouponSlide(c){let mods=(c.applicable_modules||[]).filter(Boolean),m=mods[0];let off=c.discount_type===`percent`||c.discount_type===`percentage`?`${Number(c.value)}% off`:`₹${Number(c.value).toLocaleString(`en-IN`)} off`;
 return{art:fmtEgArt[m]||`city`,tag:`Live offer`,title:`${off} ${mods.length===1?`on `+(fmtEgSvc[m]||m).toLowerCase():`on your booking`}`,text:Number(c.min_booking_amount)>0?`On bookings over ₹${Number(c.min_booking_amount).toLocaleString(`en-IN`)}. Valid till ${fmtEgTill(c.valid_to)}.`:`Valid till ${fmtEgTill(c.valid_to)}.`,code:c.code,to:m?`/`+({flight:`flights`,hotel:`hotels`,bus:`buses`,cab:`cabs`,holiday:`packages`,cruise:`cruises`,activity:`activities`}[m]||``):`/`}}
function FmtEgPromo({agent}){let b=fmtEgBrand();
let base=agent?[{art:`city`,tag:`For travel agents`,title:`Live B2B fares and commission`,text:`Flights, hotels, buses, cabs and holidays at partner prices, with your own markup.`,to:`/partners`},{art:`dubai`,tag:`Holidays`,title:`800+ ready holiday packages`,text:`Dubai, Bali, Singapore, Kerala and more. Sell them under your brand.`,to:`/packages`},{art:`hotel`,tag:`Your brand`,title:`White-label website and app`,text:`Your own name, logo and domain, powered by ${b}.`,to:`/partners`}]
 :[{art:`beach`,tag:`Holidays`,title:`Holiday packages from ₹9,999`,text:`Goa, Kerala, Dubai, Bali and more, with hotels and transfers.`,to:`/packages`},{art:`flight`,tag:`Flights`,title:`Lowest fares, instant e-tickets`,text:`Domestic and international flights with free date changes on select fares.`,to:`/flights`},{art:`visa`,tag:`Visa`,title:`Visas made simple`,text:`Apply online for Dubai, Singapore, Thailand and more.`,to:`/visa`}];
let[cp,setCp]=(0,x.useState)([]),[i,setI]=(0,x.useState)(0),[pause,setPause]=(0,x.useState)(!1);
(0,x.useEffect)(()=>{K.get(`/coupons/active`).then(r=>setCp((r.data.data||[]).slice(0,3).map(fmtEgCouponSlide))).catch(()=>{})},[]);
let slides=[...cp,...base],n=slides.length;
(0,x.useEffect)(()=>{if(pause||n<2)return;let t=setInterval(()=>setI(v=>(v+1)%n),5000);return()=>clearInterval(t)},[pause,n]);
let s=slides[i%n]||base[0];
return fmtAsH(`aside`,{className:`relative flex min-h-[280px] flex-col overflow-hidden rounded-2xl bg-brand-navy text-white shadow-sm lg:min-h-[560px]`,"aria-label":`Offers`,"data-testid":`signin-promo`,onMouseEnter:()=>setPause(!0),onMouseLeave:()=>setPause(!1)},
 fmtAsH(`img`,{src:`/img/art/${s.art}.svg`,alt:``,"aria-hidden":`true`,className:`absolute inset-0 h-full w-full object-cover opacity-90`}),
 fmtAsH(`div`,{className:`fmt-eg-shade absolute inset-0`}),
 fmtAsH(`div`,{className:`relative mt-auto space-y-2 p-5 sm:p-7`,"aria-live":`polite`},
  fmtAsH(`span`,{className:`inline-block rounded-full bg-white/20 px-2.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide`},s.tag),
  fmtAsH(`p`,{className:`text-xl font-bold leading-tight sm:text-2xl`},s.title),
  fmtAsH(`p`,{className:`text-sm text-white/90`},s.text),
  fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2 pt-1`},
   s.code&&fmtAsH(`span`,{className:`rounded-md border border-dashed border-white/70 px-2 py-1 font-mono text-sm font-bold tracking-wider`,"data-testid":`promo-code`},s.code),
   fmtAsH(Mn,{to:s.to,className:`rounded-md bg-white px-3 py-1.5 text-sm font-semibold text-brand-navy hover:bg-slate-100`},s.code?`Use this offer`:`Explore`)),
  fmtAsH(`div`,{className:`flex gap-1.5 pt-3`,role:`tablist`,"aria-label":`Choose offer`},...slides.map((_,k)=>fmtAsH(`button`,{type:`button`,role:`tab`,"aria-selected":k===i%n,"aria-label":`Offer ${k+1} of ${n}`,onClick:()=>setI(k),className:`h-1.5 rounded-full transition-all `+(k===i%n?`w-6 bg-white`:`w-2.5 bg-white/50 hover:bg-white/80`)})))))}

/* ------------------------------------------------- sign in */
var fmtEgPartnerRoles=[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`,`api_partner`];
function FmtSignIn(){let[params]=Rn(),nav=ht(),dispatch=Ys(),b=fmtEgBrand(),redirect=params.get(`redirect`),reset=params.get(`reset`)===`success`;
let[who,setWho]=(0,x.useState)(params.get(`as`)===`partner`?`partner`:`customer`),[how,setHow]=(0,x.useState)(params.get(`method`)===`otp`?`otp`:`password`);
kY(who===`partner`?`Partner sign in`:`Sign in`);
let[email,setEmail]=(0,x.useState)(``),[pw,setPw]=(0,x.useState)(``),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[bot,setBot]=(0,x.useState)(!1);
(0,x.useEffect)(()=>{K.get(`/bot-check`).then(r=>setBot(!!r.data?.enabled)).catch(()=>{})},[]);
function done(user,token){dispatch(zs({user,token}));let setup=(()=>{try{return sessionStorage.getItem(`fmt_2fa_setup`)===`1`}catch(_){return!1}})();
 let partner=fmtEgPartnerRoles.includes(user?.role);nav(setup?`/account-security`:redirect&&redirect.startsWith(`/`)?redirect:partner?`/dashboard`:`/`)}
async function submit(e){e.preventDefault();setM(null);setBusy(!0);try{let r=await Hf({email:email.trim(),password:pw});done(r.user,r.token)}catch(er){setM({ok:!1,text:q(er)})}finally{setBusy(!1)}}
let isP=who===`partner`,reg=redirect?`?redirect=${encodeURIComponent(redirect)}`:``;
let seg=(cur,set,opts,label,dark)=>fmtAsH(`div`,{role:`tablist`,"aria-label":label,className:`grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1`},...opts.map(([k,l,extra])=>fmtAsH(`button`,{type:`button`,role:`tab`,"aria-selected":cur===k,onClick:()=>{set(k);setM(null)},...(extra||{}),
 className:`rounded-lg px-3 py-2 text-sm font-semibold transition `+(cur===k?(dark?`bg-brand-navy text-white shadow-sm`:`bg-white text-brand-navy shadow-sm`):`text-slate-600 hover:text-brand-navy`)},l)));
return fmtAsH(`div`,{className:`mx-auto grid max-w-5xl gap-6 lg:grid-cols-[1fr_440px]`,"data-testid":`signin-page`},
 fmtAsH(`div`,{className:`rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8`},
  fmtAsH(`div`,{className:`space-y-1`},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},isP?`Partner sign in`:`Welcome back`),
   fmtAsH(`p`,{className:`text-sm text-slate-600`},isP?`For travel agents, sub-agents, white-label and API partners and their staff.`:`Sign in to see your trips, wallet and saved travellers.`)),
  fmtAsH(`div`,{className:`mt-5 space-y-3`},
   seg(who,setWho,[[`customer`,`🧳 Traveller`,{"data-testid":`signin-as-customer`}],[`partner`,`🏢 Agent / Partner`,{"data-testid":`signin-as-partner`}]],`Who is signing in`,!0),
   seg(how,setHow,[[`password`,`Password`,{"data-testid":`signin-password`}],[`otp`,`Email OTP`,{"data-otp-open":``,"data-testid":`signin-otp`}]],`Sign-in method`)),
  reset&&fmtAsH(`p`,{className:`mt-4 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700`},`Password updated. Sign in with your new password.`),
  how===`password`?fmtAsH(`form`,{onSubmit:submit,className:`mt-5 space-y-4`,"data-testid":`signin-form`},
   fmtEgIn(`email`,isP?`Business email or user ID`:`Email`,{type:`email`,value:email,onChange:e=>setEmail(e.target.value),required:!0,autoComplete:`username`,autoCapitalize:`none`,spellCheck:!1}),
   fmtAsH(FmtEgPw,{id:`password`,label:`Password`,value:pw,onChange:e=>setPw(e.target.value),autoComplete:`current-password`,extra:fmtAsH(Mn,{to:`/forgot-password`,className:`text-xs font-medium text-brand-teal-dark hover:underline`},`Forgot password?`)}),
   fmtAsMsg(m),
   fmtAsH(J,{type:`submit`,disabled:busy,className:`w-full`},busy?`Signing in…`:isP?`Sign in to partner portal`:`Sign in`))
  :fmtAsH(FmtEgOtp,{onDone:done,isP}),
  fmtAsH(`p`,{className:`mt-4 flex items-center gap-1.5 text-xs text-slate-500`,"data-testid":`signin-secure`},fmtAsH(`span`,{"aria-hidden":`true`},`🔒`),bot?`Protected by Cloudflare Turnstile. We never ask for your password or OTP by phone.`:`Secure sign-in. We never ask for your password or OTP by phone.`),
  fmtAsH(`div`,{className:`mt-6 border-t border-slate-200 pt-5`,"data-testid":`signin-new`},
   fmtAsH(`p`,{className:`text-sm font-semibold text-slate-800`},`New here? Create a free account`),
   fmtAsH(`div`,{className:`mt-3 grid gap-2 sm:grid-cols-2`},
    fmtAsH(Mn,{to:`/register`+reg,className:`flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2.5 text-sm hover:border-brand-teal`},fmtAsH(`span`,{"aria-hidden":`true`},`🧳`),fmtAsH(`span`,{},fmtAsH(`b`,{className:`block text-brand-navy`},`I'm a traveller`),fmtAsH(`span`,{className:`text-xs text-slate-500`},`Book trips for myself and family`))),
    fmtAsH(Mn,{to:`/register?type=agent`,className:`flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2.5 text-sm hover:border-brand-teal`},fmtAsH(`span`,{"aria-hidden":`true`},`🏢`),fmtAsH(`span`,{},fmtAsH(`b`,{className:`block text-brand-navy`},`I'm a travel agent`),fmtAsH(`span`,{className:`text-xs text-slate-500`},`B2B fares and commission`)))))),
 fmtAsH(FmtEgPromo,{agent:isP}))}

function FmtEgOtp({onDone,isP}){let[l,setL]=(0,x.useState)(``),[c,setC]=(0,x.useState)(``),[t2,setT2]=(0,x.useState)(``),[need2,setNeed2]=(0,x.useState)(!1),[sent,setSent]=(0,x.useState)(!1),[note,setNote]=(0,x.useState)(``),[err,setErr]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[left,setLeft]=(0,x.useState)(0);
(0,x.useEffect)(()=>{if(left<=0)return;let t=setTimeout(()=>setLeft(v=>v-1),1e3);return()=>clearTimeout(t)},[left]);
async function ask(){let{data:r}=await K.post(`/auth/otp/request`,{login:l.trim()});setSent(!0);setC(``);setNote((r?.message||`We have sent you a 6-digit code.`)+` It works once and expires in 10 minutes.`);setLeft(Number(r?.resend_after)||60)}
function fail(n){let d=n?.response?.data;if(n?.response?.status===422&&d?.two_factor_required){setNeed2(!0);setErr(`Enter the 6-digit code from your authenticator app.`);return}
 if(n?.response?.status===404||n?.response?.status===405){setErr(`Email OTP sign-in is not switched on yet. Please use your password, or Forgot password.`);return}if(typeof d?.resend_after==`number`)setLeft(d.resend_after);setErr(q(n))}
async function go(e){e.preventDefault();setErr(null);setBusy(!0);try{if(!sent)await ask();else{let{data:r}=await K.post(`/auth/otp/verify`,{login:l.trim(),code:c.trim(),two_factor_code:need2&&t2.trim()||void 0});try{r?.two_factor_setup_required?sessionStorage.setItem(`fmt_2fa_setup`,`1`):sessionStorage.removeItem(`fmt_2fa_setup`)}catch(_){}onDone(r.user,r.token)}}catch(n){fail(n)}finally{setBusy(!1)}}
async function again(){setErr(null);setBusy(!0);try{await ask()}catch(n){fail(n)}finally{setBusy(!1)}}
return fmtAsH(`form`,{onSubmit:go,"data-otp-form":``,className:`mt-5 space-y-4`},
 fmtAsH(`p`,{className:`text-sm text-slate-600`},note||`No password needed. Enter the email or mobile number on your account and we will send you a 6-digit code.`),
 fmtEgIn(`otp-login`,isP?`Business email or mobile number`:`Email or mobile number`,{value:l,onChange:e=>{setL(e.target.value);if(sent){setSent(!1);setC(``);setNote(``);setLeft(0)}},required:!0,autoComplete:`username`,autoCapitalize:`none`,spellCheck:!1}),
 sent&&fmtEgIn(`otp-code`,`6-digit code`,{value:c,onChange:e=>setC(e.target.value.replace(/\D/g,``).slice(0,6)),required:!0,inputMode:`numeric`,autoComplete:`one-time-code`,className:fmtAsIn+` tracking-[0.4em] text-center text-lg font-semibold`}),
 sent&&need2&&fmtEgIn(`otp-2fa`,`Code from your authenticator app`,{value:t2,onChange:e=>setT2(e.target.value),inputMode:`numeric`}),
 err&&fmtAsMsg({ok:!1,text:err}),
 fmtAsH(J,{type:`submit`,disabled:busy,className:`w-full`},busy?`Please wait…`:sent?`Verify and sign in`:`Send code`),
 sent&&fmtAsH(`button`,{type:`button`,onClick:again,disabled:busy||left>0,className:`block w-full text-center text-xs text-brand-teal-dark hover:underline disabled:text-slate-400 disabled:no-underline`},left>0?`Send a new code in ${left}s`:`Send a new code`))}
