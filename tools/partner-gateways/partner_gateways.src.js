/* ===== Partner gateways page (spliced into the portal bundle by patch_partner_gateways.py) ===== */
/* The platform's name, kept as is on white-label sites: these screens are about FyndMyTrip vs the partner. */
var fmtPgP=`FyndMyTrip`;
var fmtPgKinds=[[`payment`,`Online payments`,`💳`],[`sms`,`SMS`,`💬`],[`whatsapp`,`WhatsApp`,`🟢`],[`email`,`Email`,`✉️`]];
var fmtPgProviderLabel={razorpay:`Razorpay`,stripe:`Stripe`,msg91:`MSG91`,twilio:`Twilio`,gupshup:`Gupshup`,interakt:`Interakt`,ses:`Amazon SES`,sendgrid:`SendGrid`,smtp:`SMTP server`};
var fmtPgPartnerRoles=[`partner_admin`,`agent`,`sub_agent`,`api_user`];
function fmtPgMoney(v,c){return (c&&c!==`INR`?c+` `:`₹`)+Number(v||0).toLocaleString(`en-IN`,{minimumFractionDigits:2,maximumFractionDigits:2})}
function fmtPgBadge(text,tone){let c=tone===`bad`?`bg-red-50 text-red-700`:tone===`warn`?`bg-amber-50 text-amber-800`:tone===`info`?`bg-slate-100 text-brand-navy`:tone===`muted`?`bg-slate-100 text-slate-600`:`bg-emerald-100 text-emerald-700`;return fmtAsH(`span`,{className:`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap `+c},text)}
function fmtPgKeyState(c){return !c?fmtPgBadge(`No keys yet`,`muted`):c.verified?fmtPgBadge(`✓ Working`):c.last_test_status===`failed`?fmtPgBadge(`✕ Test failed`,`bad`):fmtPgBadge(`Not tested`,`warn`)}
function fmtPgTestMsg(t){return t?fmtAsH(`p`,{className:`rounded-md px-3 py-2 text-sm `+(t.ok?`bg-emerald-50 text-emerald-800`:`bg-red-50 text-red-700`)},(t.ok?`✓ `:`✕ `)+t.message):null}
function fmtPgCopy(text){return fmtAsH(`span`,{className:`flex items-center gap-2`},fmtAsH(`code`,{className:`rounded bg-slate-100 px-2 py-1 text-xs`,style:{wordBreak:`break-all`}},text),fmtAsH(J,{variant:`secondary`,onClick:()=>{try{navigator.clipboard.writeText(text)}catch(_){}}},`Copy`))}

/* Two big choices: ours or own */
function FmtPgChoice({kind,s,ready,staff,platformReady,onPick,busy}){
let own=s.mode===`own`,lockedOff=!s.allow_own;
let ourText=kind===`payment`?`Customers pay into ${fmtPgP}'s account. You need nothing set up, and your commission is credited as usual.`+(s.platform_fee_percent>0?` Collection fee: ${s.platform_fee_percent}% of each online payment, taken from your wallet.`:``):kind===`email`?`Emails go out from ${fmtPgP}'s mail service, with your brand name and reply-to address.`:`Messages go out from ${fmtPgP}'s ${kind===`sms`?`SMS`:`WhatsApp`} account, with your brand name in the text.`;
let ownText=kind===`payment`?`Customers pay straight into your own Razorpay or Stripe account. ${fmtPgP}'s price for each booking is then ${s.settlement===`invoice`?`billed to you`:`taken from your wallet`}.`:`Messages go out from your own account and sender name. You pay your provider directly.`;
let tile=(active,title,text,disabled,why,click)=>fmtAsH(`button`,{type:`button`,disabled:disabled||busy,onClick:click,style:{minWidth:`14rem`},className:`flex-1 rounded-xl border-2 p-4 text-left transition `+(active?`border-brand-teal bg-white shadow-sm`:`border-slate-200 bg-white hover:border-slate-300`)+(disabled?` opacity-60 cursor-not-allowed`:``)},
fmtAsH(`div`,{className:`flex items-center justify-between gap-2`},fmtAsH(`span`,{className:`font-semibold text-brand-navy`},title),active?fmtPgBadge(`In use`):null),fmtAsH(`p`,{className:`mt-1 text-sm text-slate-600`},text),why&&fmtAsH(`p`,{className:`mt-2 text-xs font-medium text-amber-700`},why));
return fmtAsH(`div`,{className:`flex flex-wrap gap-3`},
tile(!own,`Use ${fmtPgP}'s`,ourText,!1,!platformReady&&kind!==`email`?(kind===`payment`?`${fmtPgP}'s payment gateway is not connected yet (demo payments only).`:`${fmtPgP}'s ${kind} account is not connected yet, so these messages are skipped.`):null,()=>!own||onPick(`platform`)),
tile(own,`Use my own`,ownText,lockedOff||(!own&&!ready),lockedOff?`Not enabled for this account${staff?` (tick "Allow own" below)`:`. Ask ${fmtPgP} to enable it.`}`:!ready&&!own?`Add your keys below and pass the test first.`:null,()=>own||onPick(`own`)))}

/* Own payment keys (Razorpay / Stripe) */
function FmtPgPaymentKeys({base,d,reload}){
let first=d.payment.own[0]?.gateway||`razorpay`;
let[g,setG]=(0,x.useState)(first),[f,setF]=(0,x.useState)({}),[busy,setBusy]=(0,x.useState)(!1),[t,setT]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
let def=d.payment.gateways.find(z=>z.gateway===g)||d.payment.gateways[0],cur=d.payment.own.find(z=>z.gateway===g);
async function save(){setBusy(!0);setM(null);setT(null);try{let{data:r}=await K.post(`${base}/payment`,{gateway:g,credentials:f});setT(r.test);setF({});await reload()}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
async function test(){setBusy(!0);setM(null);setT(null);try{let{data:r}=await K.post(`${base}/payment/${cur.id}/test`);setT(r.test);await reload()}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
async function del(){if(!confirm(`Remove these ${fmtPgProviderLabel[g]} keys?`))return;setM(null);try{await K.delete(`${base}/payment/${cur.id}`);setT(null);await reload()}catch(e){setM({ok:!1,text:q(e)})}}
return fmtAsH(`div`,{className:`space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`p`,{className:`text-sm font-semibold text-brand-navy`},`Your own payment gateway`),fmtAsH(`div`,{className:`flex flex-wrap gap-2`},...d.payment.gateways.map(z=>{let o=d.payment.own.find(y=>y.gateway===z.gateway);return fmtAsH(`button`,{key:z.gateway,type:`button`,onClick:()=>{setG(z.gateway);setF({});setT(null)},className:`rounded-full border px-3 py-1 text-sm `+(g===z.gateway?`border-brand-navy bg-brand-navy text-white`:`border-slate-300 bg-white`)},z.label,o?(o.verified?` ✓`:` •`):``)}))),
fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2 text-sm`},fmtPgKeyState(cur),cur&&cur.live===!1&&fmtPgBadge(`Test mode`,`info`),cur&&cur.live===!0&&fmtPgBadge(`Live`,`info`),cur?.last_tested_at&&fmtAsH(`span`,{className:`text-xs text-slate-500`},`Last tested ${new Date(cur.last_tested_at).toLocaleString()}`)),
cur?.last_test_message&&!t&&fmtP2Note(cur.last_test_message),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},...def.credential_fields.map(fl=>fmtAsField(fl.label,fmtAsH(`input`,{className:fmtAsIn,type:fl.secret?`password`:`text`,autoComplete:`off`,value:f[fl.key]??``,placeholder:cur?.hints?.[fl.key]?(fl.secret?`Saved. Leave blank to keep`:cur.hints[fl.key]):(fl.placeholder||``),onChange:e=>setF({...f,[fl.key]:e.target.value})})))),
fmtAsField(`Webhook address to add in your ${def.label} dashboard`,fmtPgCopy(def.webhook_url),`So a payment is still recorded if the customer closes the page. Paste the webhook secret you set there in the field above.`),
fmtAsH(`div`,{className:`flex flex-wrap gap-2`},fmtAsH(J,{onClick:save,disabled:busy||!Object.values(f).some(v=>String(v).trim())},busy?`Checking…`:cur?`Save & test`:`Add & test`),cur&&fmtAsH(J,{variant:`secondary`,onClick:test,disabled:busy},`Test again`),cur&&fmtAsH(J,{variant:`secondary`,onClick:del,disabled:busy},`Remove`)),
fmtPgTestMsg(t),fmtAsMsg(m),fmtP2Note(`Keys are stored encrypted and never shown again. The test only reads your account; no money moves.`))}

/* Own messaging keys (SMS / WhatsApp / email) */
function FmtPgMessagingKeys({base,kind,d,reload}){
let md=d.messaging[kind],cur=md.own;
let[p,setP]=(0,x.useState)(cur?.provider||md.providers[0].provider),[f,setF]=(0,x.useState)({}),[sender,setSender]=(0,x.useState)(cur?.sender_id||``),[to,setTo]=(0,x.useState)(``),[busy,setBusy]=(0,x.useState)(!1),[t,setT]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
let def=md.providers.find(z=>z.provider===p)||md.providers[0],same=cur&&cur.provider===p;
async function save(){setBusy(!0);setM(null);setT(null);try{let{data:r}=await K.post(`${base}/messaging`,{channel:kind,provider:p,credentials:f,sender_id:sender||null,test_to:to||null});setT(r.test);setF({});await reload()}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
async function test(){setBusy(!0);setM(null);setT(null);try{let{data:r}=await K.post(`${base}/messaging/${cur.id}/test`,{test_to:to||null});setT(r.test);await reload()}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
async function del(){if(!confirm(`Remove your own ${kind} keys?`))return;setM(null);try{await K.delete(`${base}/messaging/${cur.id}`);setT(null);await reload()}catch(e){setM({ok:!1,text:q(e)})}}
let changed=Object.values(f).some(v=>String(v).trim())||(!same&&!!cur)||(sender||``)!==(cur?.sender_id||``);
return fmtAsH(`div`,{className:`space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4`},
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`p`,{className:`text-sm font-semibold text-brand-navy`},`Your own ${kind===`email`?`email provider`:kind===`sms`?`SMS gateway`:`WhatsApp provider`}`),fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},fmtPgKeyState(same?cur:null),cur&&!same&&fmtPgBadge(`Replacing ${fmtPgProviderLabel[cur.provider]||cur.provider}`,`warn`))),
cur?.last_test_message&&same&&!t&&fmtP2Note(cur.last_test_message),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},fmtAsField(`Provider`,fmtP2Sel(p,v=>{setP(v);setF({});setT(null)},md.providers.map(z=>[z.provider,fmtPgProviderLabel[z.provider]||z.provider]))),
kind!==`email`&&fmtAsField(kind===`sms`?`Sender ID`:`Sender number`,fmtAsH(`input`,{className:fmtAsIn,value:sender,placeholder:kind===`sms`?`e.g. SUNTRV`:`e.g. +9198…`,onChange:e=>setSender(e.target.value)})),
fmtAsField(kind===`email`?`Send a test email to (optional)`:`Send a test to mobile (optional)`,fmtAsH(`input`,{className:fmtAsIn,value:to,placeholder:kind===`email`?`you@yourcompany.com`:`+91 98…`,onChange:e=>setTo(e.target.value)}))),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},...def.credential_fields.map(fl=>fmtAsField(fl.label,fmtAsH(`input`,{className:fmtAsIn,type:fl.secret?`password`:`text`,autoComplete:`off`,value:f[fl.key]??``,placeholder:same&&cur?.hints?.[fl.key]?(fl.secret?`Saved. Leave blank to keep`:cur.hints[fl.key]):(fl.placeholder||``),onChange:e=>setF({...f,[fl.key]:e.target.value})})))),
fmtAsH(`div`,{className:`flex flex-wrap gap-2`},fmtAsH(J,{onClick:save,disabled:busy||!changed},busy?`Checking…`:cur?`Save & test`:`Add & test`),same&&fmtAsH(J,{variant:`secondary`,onClick:test,disabled:busy},to?`Test & send`:`Test again`),cur&&fmtAsH(J,{variant:`secondary`,onClick:del,disabled:busy},`Remove`)),
fmtPgTestMsg(t),fmtAsMsg(m),kind===`sms`&&fmtP2Note(`Indian SMS needs DLT-approved templates: put each template id against its message in Admin settings → Messages.`))}

/* Staff-only terms for one partner */
function FmtPgTerms({base,d,reload}){let s=d.settings;
let[f,setF]=(0,x.useState)(()=>({allow:Object.fromEntries(fmtPgKinds.map(([k])=>[k,s[k].allow_own])),fee:s.payment.platform_fee_percent,settlement:s.payment.settlement})),[m,setM]=(0,x.useState)(null);
async function save(){setM(null);try{let body=Object.fromEntries(fmtPgKinds.map(([k])=>[k,{allow_own:!!f.allow[k]}]));body.payment.platform_fee_percent=Number(f.fee||0);body.payment.settlement=f.settlement;await K.put(`${base}/settings`,body);setM({ok:!0,text:`Saved.`});await reload()}catch(e){setM({ok:!1,text:q(e)})}}
return fmtAsH(`div`,{className:`space-y-3 rounded-lg border border-amber-200 bg-amber-50 p-4`},fmtAsH(`p`,{className:`text-sm font-semibold text-brand-navy`},`${fmtPgP} terms for ${d.tenant.name} (staff only)`),
fmtAsH(`div`,{className:`flex flex-wrap gap-4`},...fmtPgKinds.map(([k,l])=>fmtAsH(`label`,{key:k,className:`flex items-center gap-2 text-sm`},fmtAsH(`input`,{type:`checkbox`,checked:!!f.allow[k],onChange:e=>setF({...f,allow:{...f.allow,[k]:e.target.checked}})}),`Allow own ${l.toLowerCase()}`))),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},fmtAsField(`Fee when using our payment gateway (%)`,fmtAsH(`input`,{type:`number`,step:`0.01`,min:0,max:10,className:fmtAsIn,value:f.fee,onChange:e=>setF({...f,fee:e.target.value})}),`Taken from the partner's wallet per online payment. 0 = free.`),
fmtAsField(`How the partner pays us`,fmtP2Sel(f.settlement,v=>setF({...f,settlement:v}),[[`wallet`,`From their wallet, at once`],[`invoice`,`Recorded as due, billed later`]]),`Applies to the price of bookings paid on their own gateway, and to the fee.`)),
fmtAsH(`div`,{className:`flex gap-2`},fmtAsH(J,{onClick:save},`Save terms`)),fmtAsMsg(m),fmtP2Note(`Turning "Allow own" off moves that service back to ${fmtPgP}'s at once.`))}

/* The editor for one account */
function FmtPgEditor({base,staff}){
let lq=zi({queryKey:[`fmt-pg`,base],queryFn:async()=>(await K.get(base)).data.data});let[busy,setBusy]=(0,x.useState)(!1),[m,setM]=(0,x.useState)(null),[open,setOpen]=(0,x.useState)(null);
let reload=async()=>{await lq.refetch()};let d=lq.data;
if(!d)return fmtP2Card(fmtP2Note(lq.error?q(lq.error):`Loading…`));
async function pick(kind,mode){setBusy(!0);setM(null);try{await K.put(`${base}/settings`,{[kind]:{mode}});await reload();setM({ok:!0,text:mode===`own`?`Now using your own ${kind===`payment`?`payment gateway`:kind}.`:`Now using ${fmtPgP}'s ${kind===`payment`?`payment gateway`:kind}.`})}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
let ready=k=>k===`payment`?d.payment.own.some(c=>c.verified&&c.is_active):!!(d.messaging[k].own&&d.messaging[k].own.verified&&d.messaging[k].own.is_active);
let platformReady=k=>k===`payment`?d.platform.payment.length>0:!!d.platform[k];
return fmtAsH(`div`,{className:`space-y-4`},
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`},...fmtPgKinds.map(([k,l,ic])=>{let own=d.settings[k].mode===`own`;return fmtAsH(`a`,{key:k,href:`#pg-${k}`,className:`rounded-xl border border-slate-200 bg-white p-3 shadow-sm hover:border-brand-teal`},fmtAsH(`p`,{className:`text-xs text-slate-500`},`${ic} ${l}`),fmtAsH(`p`,{className:`mt-1 font-semibold text-brand-navy`},own?`Own account`:`${fmtPgP}'s`),own&&!ready(k)?fmtPgBadge(`Keys not working`,`bad`):own?fmtPgBadge(`✓ Working`):!platformReady(k)&&k!==`email`?fmtPgBadge(`Not connected`,`warn`):fmtPgBadge(`Ready`,`muted`))})),
fmtAsMsg(m),
d.settings.payment.mode===`own`&&d.wallet&&fmtAsH(`p`,{className:`rounded-md bg-slate-100 px-3 py-2 text-sm text-slate-700`},d.settings.payment.settlement===`wallet`?`Wallet available ${fmtPgMoney(d.wallet.available,d.wallet.currency)}. Each booking paid on your own gateway takes ${fmtPgP}'s price from it; if it runs low, customers still pay online through ${fmtPgP}'s gateway and you get your commission in your wallet instead.`:`Bookings paid on your own gateway are recorded as due to ${fmtPgP} and billed to you.`),
...fmtPgKinds.map(([k,l,ic])=>fmtAsH(`div`,{key:k,id:`pg-${k}`},fmtP2Card(
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtP2Title(`${ic} ${l}`),fmtAsH(J,{variant:`secondary`,onClick:()=>setOpen(open===k?null:k)},open===k?`Hide keys`:(k===`payment`?d.payment.own.length:d.messaging[k].own)?`Manage own keys`:`Add own keys`)),
fmtAsH(FmtPgChoice,{kind:k,s:d.settings[k],ready:ready(k),staff,platformReady:platformReady(k),busy,onPick:mode=>pick(k,mode)}),
(open===k||(d.settings[k].mode===`own`&&!ready(k)))&&(k===`payment`?fmtAsH(FmtPgPaymentKeys,{base,d,reload}):fmtAsH(FmtPgMessagingKeys,{key:k,base,kind:k,d,reload}))))),
staff&&d.can_edit_terms&&fmtAsH(FmtPgTerms,{key:d.tenant.id,base,d,reload}))}

/* Collections & settlements */
function FmtPgSettlements({staff,accounts}){let today=new Date().toISOString().slice(0,10);
let[f,setF]=(0,x.useState)({from:today.slice(0,8)+`01`,to:today,status:``,tenant_id:``}),[res,setRes]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
let path=staff?`/admin/gateway-settlements`:`/my/gateway-settlements`;let params=()=>Object.fromEntries(Object.entries(f).filter(([k,v])=>v!==``));
async function run(){setM(null);try{setRes((await K.get(path,{params:params()})).data)}catch(e){setM({ok:!1,text:q(e)})}}
(0,x.useEffect)(()=>{run()},[]);
async function paid(r){let note=prompt(`Mark ${fmtPgMoney(r.partner_owes,r.currency)} from ${r.account} as paid. Payment reference (optional):`,``);if(note===null)return;try{await K.post(`/admin/gateway-settlements/${r.id}/mark-paid`,{note});run()}catch(e){setM({ok:!1,text:q(e)})}}
let st=r=>r.status===`settled`?fmtPgBadge(`Paid`):r.status===`due`?fmtPgBadge(`Due`,`warn`):r.status===`reversed`?fmtPgBadge(`Refunded`,`muted`):fmtPgBadge(`Nothing owed`,`muted`);
let cols=[[r=>new Date(r.date.replace(` `,`T`)).toLocaleDateString(),`Date`],staff&&[`account`,`Account`],[`booking_code`,`Booking`],[r=>r.collected_by===`partner`?`Own gateway`+(r.simulated?` (demo)`:``):`${fmtPgP}`+(r.simulated?` (demo)`:``),`Paid into`],[r=>fmtPgMoney(r.gross_amount,r.currency),`Amount`],[r=>r.fee_amount?`${fmtPgMoney(r.fee_amount,r.currency)} (${r.fee_percent}%)`:`–`,`Fee`],[r=>fmtPgMoney(r.partner_owes,r.currency),staff?`Partner owes us`:`You owe ${fmtPgP}`],[r=>r.refunded_amount?fmtPgMoney(r.refunded_amount,r.currency):`–`,`Refunded`],[st,`Status`],[r=>r.notes||``,`Notes`]].filter(Boolean);
return fmtP2Card(fmtP2Title(`Collections & settlements`),fmtP2Note(staff?`Every online payment taken on a partner's site: whose account it went into and what the partner owes ${fmtPgP} for it.`:`Every online payment on your site: whose account it went into and what you owe ${fmtPgP} for it. Commission is credited separately, as usual.`),
fmtP2Row(fmtAsH(`input`,{type:`date`,className:fmtAsIn,style:{width:`11rem`},value:f.from,onChange:e=>setF({...f,from:e.target.value})}),fmtAsH(`input`,{type:`date`,className:fmtAsIn,style:{width:`11rem`},value:f.to,onChange:e=>setF({...f,to:e.target.value})}),
staff&&fmtAsH(`div`,{style:{width:`14rem`}},fmtP2Sel(f.tenant_id,v=>setF({...f,tenant_id:v}),[[``,`All partners`],...(accounts||[]).map(a=>[String(a.id),a.name])])),fmtAsH(`div`,{style:{width:`11rem`}},fmtP2Sel(f.status,v=>setF({...f,status:v}),[[``,`Any status`],[`due`,`Due`],[`settled`,`Paid`],[`none`,`Nothing owed`],[`reversed`,`Refunded`]])),
fmtAsH(J,{onClick:run},`Show`),fmtAsH(J,{variant:`secondary`,onClick:()=>fmtP2Download(path,{...params(),format:`csv`},`collections.csv`).catch(e=>setM({ok:!1,text:q(e)}))},`Download CSV`)),fmtAsMsg(m),
res&&fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`},...[[`Paid into ${fmtPgP}`,res.totals.collected_by_platform],[`Paid into own gateways`,res.totals.collected_by_partner],[`Settled`,res.totals.settled],[`Due`,res.totals.due]].map(([l,v])=>fmtAsH(`div`,{key:l,className:`rounded-lg border border-slate-200 bg-white p-3`},fmtAsH(`p`,{className:`text-xs text-slate-500`},l),fmtAsH(`p`,{className:`text-lg font-semibold text-brand-navy`},fmtPgMoney(v))))),
res&&fmtP2Table(res.data,cols,staff?(r=>r.status===`due`?fmtAsH(J,{variant:`secondary`,onClick:()=>paid(r)},`Mark paid`):null):null))}

/* Staff: list of partner accounts */
function FmtPgPartners({onOpen,list}){let[qq,setQ]=(0,x.useState)(``);let d=list.data;
let mode=(r,k)=>r.modes[k]===`own`?fmtPgBadge(`Own`,`info`):fmtPgBadge(`${fmtPgP}`,`muted`);
return fmtP2Card(fmtP2Title(`Partner accounts`),fmtP2Note(`Choose, for each white-label, API partner or agent, whether its customers pay and get messages through ${fmtPgP}'s accounts or the partner's own. Open an account to change it, add its keys for it, or set its terms.`),
fmtAsH(`input`,{className:fmtAsIn,style:{maxWidth:`24rem`},placeholder:`Search accounts`,value:qq,onChange:e=>setQ(e.target.value)}),
!d?fmtP2Note(list.error?q(list.error):`Loading…`):fmtP2Table(d.data.filter(r=>!qq||r.name.toLowerCase().includes(qq.toLowerCase())),[[`name`,`Account`],[r=>fmtP2Label(r.type),`Type`],[r=>mode(r,`payment`),`Payments`],[r=>mode(r,`sms`),`SMS`],[r=>mode(r,`whatsapp`),`WhatsApp`],[r=>mode(r,`email`),`Email`],[r=>r.platform_fee_percent?`${r.platform_fee_percent}%`:`–`,`Our fee`],[r=>r.settlement===`invoice`?`Invoice`:`Wallet`,`Settles by`]],r=>fmtAsH(J,{variant:`secondary`,onClick:()=>onOpen(r)},`Open`)))}

/* The page */
function FmtPartnerGateways(){kY(`Payment & SMS gateways`);let me=Xs(e=>e.auth.user),role=me?.role,staff=[`super_admin`,`staff`].includes(role),partner=fmtPgPartnerRoles.includes(role);
let list=zi({queryKey:[`fmt-pg-list`],queryFn:async()=>(await K.get(`/admin/partner-gateways`)).data,enabled:staff});
let[tab,setTab]=(0,x.useState)(()=>((location.hash||``).slice(1)===`settlements`?`settlements`:`gateways`)),[sel,setSel]=(0,x.useState)(null);
if(!staff&&!partner)return fmtAsH(`p`,{className:`p-6 text-sm text-slate-500`},`This page is for ${fmtPgP} staff and partner account admins.`);
let tabs=[[`gateways`,staff?`Partner gateways`:`My gateways`],[`settlements`,`Collections & settlements`]];
return fmtAsH(`div`,{className:`space-y-4`},fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-semibold text-brand-navy`},`Payment & SMS gateways`),fmtAsH(`p`,{className:`text-sm text-slate-500`},staff?`${fmtPgP}'s own gateways are set in Payment & notification gateways. Here you choose what each partner uses.`:`Use ${fmtPgP}'s payment gateway, SMS, WhatsApp and email, or connect your own. You can switch at any time.`)),
fmtAsH(`div`,{className:`flex flex-wrap gap-2 border-b border-slate-200 pb-2`},...tabs.map(([k,l])=>fmtAsH(`button`,{key:k,onClick:()=>{setTab(k);try{history.replaceState(null,``,`#`+k)}catch(_){}},className:`rounded-md px-3 py-1.5 text-sm font-medium `+(tab===k?`bg-brand-navy text-white`:`text-slate-600 hover:bg-slate-100`)},l))),
tab===`settlements`?fmtAsH(FmtPgSettlements,{staff,accounts:list.data?.data}):staff?(sel?fmtAsH(`div`,{className:`space-y-3`},fmtAsH(`div`,{className:`flex flex-wrap items-center gap-3`},fmtAsH(J,{variant:`secondary`,onClick:()=>{setSel(null);list.refetch()}},`← All partners`),fmtAsH(`h2`,{className:`text-lg font-semibold text-brand-navy`},sel.name),fmtPgBadge(fmtP2Label(sel.type),`muted`)),fmtAsH(FmtPgEditor,{key:sel.id,base:`/admin/partner-gateways/${sel.id}`,staff:!0})):fmtAsH(FmtPgPartners,{list,onOpen:setSel})):fmtAsH(FmtPgEditor,{base:`/my/gateways`,staff:!1}))}
