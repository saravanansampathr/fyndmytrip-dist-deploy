/* ===== White-label mobile apps (spliced into the portal bundle by patch_mobile_apps.py) ===== */
var fmtMaGroups=[[`branding`,`Branding`],[`apple`,`Apple App Store`],[`google`,`Google Play`],[`listing`,`Store listing`],[`review`,`App review`]];
var fmtMaStepStates=[[`todo`,`To do`],[`in_progress`,`In progress`],[`done`,`Done`],[`blocked`,`Blocked`]];
var fmtMaCats=[`Travel`,`Navigation`,`Business`,`Lifestyle`];
function fmtMaPill(text,tone){let st={good:[`#dcfce7`,`#166534`],warn:[`#fef3c7`,`#92400e`],bad:[`#fee2e2`,`#991b1b`],info:[`#e0f2fe`,`#075985`],muted:[`#f1f5f9`,`#475569`]}[tone||`muted`];return fmtAsH(`span`,{style:{background:st[0],color:st[1],borderRadius:999,padding:`2px 10px`,fontSize:12,fontWeight:600,whiteSpace:`nowrap`}},text)}
function fmtMaTone(s){return s===`live`||s===`done`?`good`:s===`changes_needed`||s===`blocked`?`bad`:s===`draft`||s===`todo`||s===`not_started`?`muted`:`info`}
function fmtMaCount(v,max){let n=String(v||``).length;return fmtAsH(`span`,{style:{fontSize:11,color:n>max?`#b91c1c`:`#64748b`}},`${n}/${max}`)}
function fmtMaColor(label,value,onChange,hint,testid){return fmtAsField(label,fmtAsH(`div`,{style:{display:`flex`,gap:8,alignItems:`center`}},fmtAsH(`input`,{type:`color`,value:/^#[0-9a-fA-F]{6}$/.test(value||``)?value:`#000000`,onChange:e=>onChange(e.target.value),style:{width:44,height:38,border:`1px solid #cbd5e1`,borderRadius:6,padding:2,background:`#fff`},"aria-label":label}),fmtAsH(`input`,{className:fmtAsIn,value:value||``,onChange:e=>onChange(e.target.value.trim()),placeholder:`#0055aa`,style:{maxWidth:`9rem`},"data-testid":testid})),hint)}
/* A phone mock-up painted with the partner's colours: what customers see. */
function FmtMaPreview({d}){
let p=/^#[0-9a-fA-F]{6}$/.test(d.primary_color||``)?d.primary_color:`#0b5fff`,s=/^#[0-9a-fA-F]{6}$/.test(d.secondary_color||``)?d.secondary_color:`#14213d`,name=d.app_name||`Your app`;
let tile=(t,i)=>fmtAsH(`div`,{key:t,style:{display:`flex`,flexDirection:`column`,alignItems:`center`,gap:4,fontSize:10,color:`#334155`}},fmtAsH(`div`,{style:{width:34,height:34,borderRadius:10,background:i===0?p:`#eef2f7`,color:i===0?`#fff`:p,display:`flex`,alignItems:`center`,justifyContent:`center`,fontSize:15}},[`✈`,`🏨`,`🚌`,`🏝`][i]),t);
return fmtAsH(`div`,{style:{display:`flex`,gap:16,flexWrap:`wrap`,alignItems:`flex-start`},"data-testid":`ma-preview`},
fmtAsH(`div`,{style:{width:220,height:440,borderRadius:30,border:`8px solid #0f172a`,overflow:`hidden`,background:`#f3f5f9`,boxShadow:`0 10px 30px rgba(15,23,42,.18)`,flexShrink:0}},
fmtAsH(`div`,{style:{background:p,padding:`26px 12px 34px`,borderBottomLeftRadius:20,borderBottomRightRadius:20}},
d.logo_url?fmtAsH(`div`,{style:{background:`#fff`,borderRadius:8,padding:`3px 8px`,display:`inline-block`}},fmtAsH(`img`,{src:d.logo_url,alt:name,style:{height:18,maxWidth:110,objectFit:`contain`}})):fmtAsH(`div`,{style:{color:`#fff`,fontWeight:800,fontSize:15}},name),
fmtAsH(`div`,{style:{color:`#fff`,fontWeight:800,fontSize:16,marginTop:14}},`Where to next?`),fmtAsH(`div`,{style:{color:`rgba(255,255,255,.85)`,fontSize:10}},`Flights, hotels, buses and holidays`)),
fmtAsH(`div`,{style:{margin:`-20px 10px 0`,background:`#fff`,borderRadius:14,padding:10,boxShadow:`0 4px 14px rgba(15,23,42,.08)`}},
fmtAsH(`div`,{style:{display:`flex`,justifyContent:`space-between`}},...[`Flights`,`Hotels`,`Bus`,`Holidays`].map(tile)),
fmtAsH(`div`,{style:{marginTop:10,border:`1px solid #e7eaf0`,borderRadius:10,padding:`6px 8px`,fontSize:10,color:`#64748b`}},`From`,fmtAsH(`div`,{style:{color:`#0f172a`,fontWeight:700,fontSize:12}},`Delhi (DEL)`)),
fmtAsH(`div`,{style:{marginTop:6,border:`1px solid #e7eaf0`,borderRadius:10,padding:`6px 8px`,fontSize:10,color:`#64748b`}},`To`,fmtAsH(`div`,{style:{color:`#0f172a`,fontWeight:700,fontSize:12}},`Mumbai (BOM)`)),
fmtAsH(`div`,{style:{marginTop:10,background:p,color:`#fff`,borderRadius:10,textAlign:`center`,padding:`8px 0`,fontWeight:700,fontSize:12}},`Search`)),
fmtAsH(`div`,{style:{margin:`12px 10px`,background:s,color:`#fff`,borderRadius:12,padding:10,fontSize:10}},fmtAsH(`div`,{style:{fontWeight:700,fontSize:12}},`Partner login`),`Agents and staff sign in here`)),
fmtAsH(`div`,{style:{display:`flex`,flexDirection:`column`,gap:10,alignItems:`center`}},
fmtAsH(`div`,{style:{fontSize:11,color:`#64748b`}},`On the home screen`),
fmtAsH(`div`,{style:{width:110,padding:14,borderRadius:18,background:`linear-gradient(160deg,#1e3a8a,#0f766e)`,display:`flex`,flexDirection:`column`,alignItems:`center`,gap:6}},
d.icon_url?fmtAsH(`img`,{src:d.icon_url,alt:`App icon`,style:{width:60,height:60,borderRadius:14}}):fmtAsH(`div`,{style:{width:60,height:60,borderRadius:14,background:p,color:`#fff`,display:`flex`,alignItems:`center`,justifyContent:`center`,fontWeight:800,fontSize:22}},(name[0]||`A`).toUpperCase()),
fmtAsH(`div`,{style:{color:`#fff`,fontSize:11,textAlign:`center`,maxWidth:90,overflow:`hidden`,textOverflow:`ellipsis`,whiteSpace:`nowrap`}},d.short_name||name)),
fmtAsH(`div`,{style:{width:110,height:150,borderRadius:14,background:d.splash_color||`#fff`,border:`1px solid #e2e8f0`,display:`flex`,alignItems:`center`,justifyContent:`center`}},
(d.splash_url||d.icon_url)?fmtAsH(`img`,{src:d.splash_url||d.icon_url,alt:`Splash`,style:{width:56,height:56,objectFit:`contain`}}):fmtAsH(`span`,{style:{fontSize:10,color:`#94a3b8`}},`Splash`)),
fmtAsH(`div`,{style:{fontSize:11,color:`#64748b`}},`Opening screen`)))}
function FmtMaChecklist({items,readiness:r}){
return fmtAsH(`div`,{className:`space-y-4`,"data-testid":`ma-checklist`},
fmtAsH(`div`,{},fmtAsH(`div`,{style:{display:`flex`,justifyContent:`space-between`,fontSize:13,color:`#334155`,marginBottom:4}},fmtAsH(`span`,{},`Ready for the stores`),fmtAsH(`strong`,{"data-testid":`ma-ready-count`},`${r.done} of ${r.total}`)),
fmtAsH(`div`,{style:{height:8,background:`#e2e8f0`,borderRadius:99,overflow:`hidden`}},fmtAsH(`div`,{style:{height:8,width:`${r.total?Math.round(r.done*100/r.total):0}%`,background:r.store_ready?`#16a34a`:`#0b5fff`}}))),
...fmtMaGroups.map(([g,label])=>{let list=items.filter(i=>i.group===g);return list.length?fmtAsH(`div`,{key:g},fmtAsH(`p`,{className:`mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500`},label),
...list.map(i=>fmtAsH(`div`,{key:i.key,style:{display:`flex`,gap:8,padding:`6px 0`,borderTop:`1px solid #f1f5f9`},"data-testid":`ma-check-${i.key}`,"data-ok":i.ok?`1`:`0`},
fmtAsH(`span`,{style:{width:20,height:20,borderRadius:99,flexShrink:0,display:`flex`,alignItems:`center`,justifyContent:`center`,fontSize:12,fontWeight:700,background:i.ok?`#dcfce7`:i.required?`#fee2e2`:`#fef3c7`,color:i.ok?`#166534`:i.required?`#991b1b`:`#92400e`}},i.ok?`✓`:i.required?`✕`:`!`),
fmtAsH(`div`,{style:{minWidth:0}},fmtAsH(`div`,{style:{fontSize:14,color:`#0f172a`,fontWeight:500}},i.label,i.required===`build`&&!i.ok&&fmtAsH(`span`,{style:{marginLeft:6}},fmtMaPill(`needed to build`,`bad`))),!i.ok&&fmtAsH(`div`,{style:{fontSize:12,color:`#64748b`}},i.help))))):null}))}
function FmtMaGuide(){
let li=t=>fmtAsH(`li`,{style:{marginBottom:6}},t);
return fmtAsH(`div`,{className:`space-y-3 text-sm text-slate-700`,"data-testid":`ma-guide`},
fmtAsH(`p`,{},`Your app is our proven booking app with your name, icon, colours, prices and services. Here is how it gets into the stores:`),
fmtAsH(`ol`,{style:{paddingLeft:18,listStyle:`decimal`}},
li(`Fill in branding, store details and the review login on this page, then press "Send for build".`),
li(`Apple: enrol your company in the Apple Developer Program (USD 99 a year; it needs a free D-U-N-S number). In App Store Connect → Users and Access, add our team email as App Manager. Apple accepts apps built from a shared design only when the brand publishes them from its own account (guideline 4.2.6).`),
li(`Google Play: create a Play developer account (USD 25 once, organisation) and invite us under Users and permissions. We can also publish under our account for you, but your own account keeps the app yours.`),
li(`We build a test version and send it to you on TestFlight (iPhone) and Google Play internal testing (Android). Check every screen and book a test trip.`),
li(`When you approve it, we submit it for review. Google usually answers in 1 to 7 days, Apple in 1 to 3 days. If a store asks for changes, we fix them and send it again.`),
li(`Once live, your website shows "Get the app" links, and every update you make here goes out with the next version.`)),
fmtP2Note(`What reviewers check: a working demo login, a privacy policy link, account deletion inside the app (built in), a listing in your own words, and an icon without transparency. This page checks all of these for you.`))}
function FmtMobileAppEditor({tid,staff,onBack}){
let[d,setD]=(0,x.useState)(null),[res,setRes]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(``),[pw,setPw]=(0,x.useState)(``),[tab,setTab]=(0,x.useState)(`branding`);
let load=r=>{setRes(r);setD({...r.data});setPw(``)};
let q0=zi({queryKey:[`fmt-mobile-app`,tid],queryFn:async()=>(await K.get(`/tenants/${tid}/mobile-app`)).data,enabled:!!tid,retry:!1});
(0,x.useEffect)(()=>{q0.data&&load(q0.data)},[q0.data]);
if(q0.error)return fmtAsH(`p`,{className:`text-sm text-red-600`},q(q0.error));
if(!d||!res)return fmtAsH(`p`,{className:`text-sm text-slate-500`},`Loading…`);
let set=(k,v)=>setD(p=>({...p,[k]:v}));
let fields=[`app_name`,`short_name`,`app_id`,`primary_color`,`secondary_color`,`splash_color`,`apple_team_id`,`apple_account_email`,`apple_access_granted`,`asc_app_id`,`play_publisher`,`play_developer_id`,`play_account_email`,`play_access_granted`,`short_description`,`full_description`,`keywords`,`category`,`privacy_policy_url`,`support_url`,`marketing_url`,`support_email`,`reviewer_email`,`reviewer_notes`];
let staffFields=[`status`,`version`,`build_number`,`app_store_url`,`play_store_url`,`staff_note`];
let save=async(extra)=>{setM(null);setBusy(`save`);try{let body={};for(let k of fields){let v=d[k];body[k]=v===``?null:v}if(pw)body.reviewer_password=pw;if(staff){for(let k of staffFields){let v=d[k];body[k]=v===``?null:v}body.build_number=Number(d.build_number||0);body.steps=Object.fromEntries((d.step_list||[]).map(s=>[s.key,{status:s.status,note:s.note||null}]))}if(!body.version)delete body.version;if(!body.status)delete body.status;Object.assign(body,extra||{});let r=(await K.put(`/tenants/${tid}/mobile-app`,body)).data;load(r);setM({ok:!0,text:`Saved.`})}catch(e){setM({ok:!1,text:q(e)})}setBusy(``)};
let upload=async(kind,file)=>{if(!file)return;setM(null);setBusy(kind);try{/* read it first: the input is cleared right after */let data=new Blob([await file.arrayBuffer()],{type:file.type||`image/png`}),f=new FormData;f.append(`kind`,kind);f.append(`file`,data,file.name);let r=(await K.post(`/tenants/${tid}/mobile-app/assets`,f)).data;load(r);setM({ok:!0,text:kind===`screenshot`?`Screenshot added.`:`Uploaded.`})}catch(e){setM({ok:!1,text:q(e)})}setBusy(``)};
let removeShot=async id=>{if(!confirm(`Remove this screenshot?`))return;try{load((await K.delete(`/tenants/${tid}/mobile-app/screenshots/${id}`)).data)}catch(e){setM({ok:!1,text:q(e)})}};
let submit=async()=>{setM(null);setBusy(`submit`);try{let r=(await K.post(`/tenants/${tid}/mobile-app/submit`)).data;load(r);setM({ok:!0,text:r.message})}catch(e){setM({ok:!1,text:q(e)})}setBusy(``)};
let download=async()=>{try{let r=(await K.get(`/tenants/${tid}/mobile-app/build-config`)).data;let b=new Blob([JSON.stringify(r,null,2)],{type:`application/json`}),u=URL.createObjectURL(b),a=document.createElement(`a`);a.href=u;a.download=`${r.data.slug}-build-config.json`;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(u),2e3)}catch(e){setM({ok:!1,text:q(e)})}};
let fileIn=(kind,label,hint,accept)=>fmtAsField(label,fmtAsH(`input`,{type:`file`,accept:accept||`image/png`,disabled:!!busy,onChange:e=>{let fl=e.target.files[0];upload(kind,fl).finally(()=>{e.target.value=``})},className:`block w-full text-sm`,"data-testid":`ma-upload-${kind}`}),hint);
let txt=(k,label,hint,extra)=>fmtAsField(label,fmtAsH(`input`,{className:fmtAsIn,value:d[k]??``,onChange:e=>set(k,e.target.value),"data-testid":`ma-${k}`,...(extra||{})}),hint);
let chk=(k,label)=>fmtAsH(`label`,{className:`flex items-start gap-2 text-sm`},fmtAsH(`input`,{type:`checkbox`,checked:!!d[k],onChange:e=>set(k,e.target.checked),style:{marginTop:3},"data-testid":`ma-${k}`}),label);
let r=res.readiness,locked=Number(res.data.build_number||0)>0&&!!res.data.app_id;
let tabs=[[`branding`,`Branding`],[`stores`,`Store accounts`],[`listing`,`Listing & review`],[`progress`,`Progress`],[`guide`,`How approval works`]];
let shots=d.screenshots||[];
return fmtAsH(`div`,{className:`space-y-5`,"data-testid":`ma-editor`},
fmtAsH(`div`,{style:{display:`flex`,flexWrap:`wrap`,gap:12,alignItems:`center`,justifyContent:`space-between`}},
fmtAsH(`div`,{},onBack&&fmtAsH(`button`,{type:`button`,onClick:onBack,className:`text-sm text-brand-teal hover:underline`},`← All partner apps`),fmtAsH(`h2`,{className:`text-xl font-bold text-brand-navy`},d.app_name||d.tenant_name),fmtAsH(`p`,{className:`text-sm text-slate-600`},`${d.tenant_name}${d.storefront_host?` · ${d.storefront_host}`:``}`)),
fmtAsH(`div`,{style:{display:`flex`,gap:8,alignItems:`center`,flexWrap:`wrap`}},fmtAsH(`span`,{"data-testid":`ma-status`},fmtMaPill(d.status_label||`Draft`,fmtMaTone(d.status||`draft`))),fmtMaPill(`${r.done}/${r.total} ready`,r.store_ready?`good`:r.build_ready?`info`:`warn`),
fmtAsH(J,{onClick:()=>save(),disabled:!!busy,"data-testid":`ma-save`},busy===`save`?`Saving…`:`Save`),
![`submitted`,`building`].includes(d.status)&&fmtAsH(J,{variant:`secondary`,onClick:submit,disabled:!!busy||!r.build_ready,title:r.build_ready?``:`Finish: ${r.missing_for_build.join(`, `)}`,"data-testid":`ma-submit`},busy===`submit`?`Sending…`:`Send for build`),
staff&&d.saved&&fmtAsH(J,{variant:`secondary`,onClick:download,"data-testid":`ma-download`},`Download build config`))),
fmtAsMsg(m),
!r.build_ready&&fmtAsH(`p`,{className:`rounded-md bg-amber-50 p-2 text-sm text-amber-900`,"data-testid":`ma-missing`},`Before we can build: ${r.missing_for_build.join(`, `)}.`),
d.staff_note&&fmtAsH(`p`,{className:`rounded-md bg-sky-50 p-2 text-sm text-sky-900`,style:{whiteSpace:`pre-line`}},d.staff_note),
fmtAsH(`div`,{style:{display:`flex`,gap:6,flexWrap:`wrap`,borderBottom:`1px solid #e2e8f0`},role:`tablist`},...tabs.map(([k,l])=>fmtAsH(`button`,{key:k,type:`button`,role:`tab`,"aria-selected":tab===k,onClick:()=>setTab(k),"data-testid":`ma-tab-${k}`,style:{padding:`8px 12px`,fontSize:14,fontWeight:600,borderBottom:tab===k?`3px solid #0b5fff`:`3px solid transparent`,color:tab===k?`#0f172a`:`#64748b`,background:`none`}},l))),
fmtAsH(`div`,{style:{display:`grid`,gap:20,gridTemplateColumns:`repeat(auto-fit,minmax(min(100%,340px),1fr))`,alignItems:`start`}},
fmtAsH(`div`,{className:`space-y-5`,style:{minWidth:0}},
tab===`branding`&&fmtP2Card(fmtP2Title(`Branding`),fmtP2Note(`What people see on their phone. Your logo, prices and services come from your white-label site automatically.`),
fmtAsH(`div`,{style:{display:`flex`,gap:6,alignItems:`flex-end`}},fmtAsH(`div`,{style:{flex:1}},txt(`app_name`,`App name`,`Up to 30 characters, your own brand.`,{maxLength:30})),fmtMaCount(d.app_name,30)),
txt(`short_name`,`Name under the icon (optional)`,`Up to 12 characters, for small screens.`,{maxLength:12}),
txt(`app_id`,`App ID`,locked?`Locked: the stores tie the app to this ID after the first build.`:`Like com.yourbrand.app. It cannot change after the first store build.`,{disabled:locked,spellCheck:!1,autoCapitalize:`off`}),
fmtAsH(`div`,{style:{display:`grid`,gap:12,gridTemplateColumns:`repeat(auto-fit,minmax(150px,1fr))`}},fmtMaColor(`Main colour`,d.primary_color,v=>set(`primary_color`,v),`Buttons, header`,`ma-primary_color`),fmtMaColor(`Dark colour`,d.secondary_color,v=>set(`secondary_color`,v),`Partner screens`,`ma-secondary_color`),fmtMaColor(`Opening screen`,d.splash_color,v=>set(`splash_color`,v),`Splash background`,`ma-splash_color`)),
fileIn(`icon`,`App icon`,busy===`icon`?`Uploading…`:`PNG, exactly 1024 × 1024, no transparency. Keep the logo in the middle two thirds.`),
fileIn(`splash`,`Opening screen image (optional)`,busy===`splash`?`Uploading…`:`PNG, at least 512 × 512, shown centred on the opening colour. Without it the icon is used.`)),
tab===`stores`&&fmtAsH(`div`,{className:`space-y-5`},
fmtP2Card(fmtP2Title(`Apple App Store (your account)`),fmtP2Note(`Apple accepts apps built from a shared design only when the brand publishes them from its own developer account, so your app is published under your Apple account and we manage it as a team member.`),
txt(`apple_team_id`,`Apple Team ID`,`10 letters and numbers: developer.apple.com → Account → Membership details.`,{maxLength:10,autoCapitalize:`characters`}),
txt(`apple_account_email`,`Apple account holder email`,`So we can reach the account holder for agreements and tax forms.`),
chk(`apple_access_granted`,`I added the FyndMyTrip team email as App Manager in App Store Connect → Users and Access.`),
staff&&txt(`asc_app_id`,`App Store Connect app ID (Apple ID number)`,`Set by us after creating the app record.`)),
fmtP2Card(fmtP2Title(`Google Play`),
fmtAsH(`div`,{className:`space-y-2 text-sm`},
fmtAsH(`label`,{className:`flex items-start gap-2`},fmtAsH(`input`,{type:`radio`,name:`ma-play`,checked:d.play_publisher!==`fyndmytrip`,onChange:()=>set(`play_publisher`,`partner`),style:{marginTop:3},"data-testid":`ma-play-partner`}),fmtAsH(`span`,{},fmtAsH(`strong`,{},`My own Play developer account`),` (recommended: the app and its reviews stay yours)`)),
fmtAsH(`label`,{className:`flex items-start gap-2`},fmtAsH(`input`,{type:`radio`,name:`ma-play`,checked:d.play_publisher===`fyndmytrip`,onChange:()=>set(`play_publisher`,`fyndmytrip`),style:{marginTop:3},"data-testid":`ma-play-ours`}),fmtAsH(`span`,{},fmtAsH(`strong`,{},`Publish under FyndMyTrip's account`),` (faster to start; the listing says it is provided for your brand)`))),
d.play_publisher!==`fyndmytrip`&&fmtAsH(`div`,{className:`space-y-3`},txt(`play_developer_id`,`Play developer account ID`,`The long number in the Play Console address (…/developers/1234…).`),txt(`play_account_email`,`Play account owner email`),chk(`play_access_granted`,`I invited the FyndMyTrip team email in Play Console → Users and permissions (Admin or Release manager).`)))),
tab===`listing`&&fmtAsH(`div`,{className:`space-y-5`},
fmtP2Card(fmtP2Title(`Store listing`),fmtP2Note(`Write it in your own words. Google removes apps whose listing copies another app, including other partners' apps.`),
fmtAsH(`div`,{style:{display:`flex`,gap:6,alignItems:`flex-end`}},fmtAsH(`div`,{style:{flex:1}},txt(`short_description`,`Short description`,`Play shows it under the name; Apple uses the first 30 characters as the subtitle.`,{maxLength:80})),fmtMaCount(d.short_description,80)),
fmtAsField(fmtAsH(`span`,{style:{display:`flex`,justifyContent:`space-between`}},`Full description`,fmtMaCount(d.full_description,4000)),fmtAsH(`textarea`,{className:fmtAsIn,rows:7,value:d.full_description??``,onChange:e=>set(`full_description`,e.target.value),"data-testid":`ma-full_description`}),`What you offer, why book with you, how to get help.`),
fmtAsH(`div`,{style:{display:`grid`,gap:12,gridTemplateColumns:`repeat(auto-fit,minmax(180px,1fr))`}},
fmtAsH(`div`,{},txt(`keywords`,`Keywords (App Store)`,`Comma separated, up to 100 characters.`,{maxLength:100})),
fmtAsField(`Category`,fmtP2Sel(d.category||`Travel`,v=>set(`category`,v),fmtMaCats))),
txt(`privacy_policy_url`,`Privacy policy link`,`Must start with https://.`),
fmtAsH(`div`,{style:{display:`grid`,gap:12,gridTemplateColumns:`repeat(auto-fit,minmax(180px,1fr))`}},txt(`support_email`,`Support email`),txt(`support_url`,`Support page`),txt(`marketing_url`,`Website`))),
fmtP2Card(fmtP2Title(`Screenshots`),fmtP2Note(`iPhone: at least 3 at 1290 × 2796. Android: at least 2 whose long side is at most twice the short side (e.g. 1080 × 1920). We can make both from your test build.`),
fileIn(`screenshot`,`Add a screenshot`,busy===`screenshot`?`Uploading…`:`PNG or JPEG, portrait.`,`image/png,image/jpeg`),
shots.length>0&&fmtAsH(`div`,{style:{display:`flex`,gap:10,flexWrap:`wrap`},"data-testid":`ma-shots`},...shots.map(s=>fmtAsH(`div`,{key:s.id,style:{width:96,textAlign:`center`,fontSize:11}},fmtAsH(`img`,{src:s.url,alt:`Screenshot`,style:{width:96,height:170,objectFit:`cover`,borderRadius:8,border:`1px solid #e2e8f0`}}),fmtAsH(`div`,{style:{color:`#64748b`}},`${s.width}×${s.height}`),fmtAsH(`div`,{style:{display:`flex`,gap:4,justifyContent:`center`,marginTop:2}},s.apple&&fmtMaPill(`iPhone`,`info`),s.play&&fmtMaPill(`Android`,`good`)),fmtAsH(`button`,{type:`button`,onClick:()=>removeShot(s.id),className:`text-red-600 hover:underline`},`Remove`))))),
fmtP2Card(fmtP2Title(`Login for the store reviewers`),fmtP2Note(`Apple and Google sign in to test booking. Use a customer account on your site (not an admin) that stays active. The password is stored encrypted and only our build team can read it.`),
txt(`reviewer_email`,`Reviewer email (a customer login on your site)`),
fmtAsField(`Reviewer password`,fmtAsH(`input`,{type:`password`,autoComplete:`new-password`,className:fmtAsIn,value:pw,onChange:e=>setPw(e.target.value),placeholder:d.has_reviewer_password?`Saved. Type to change`:`Password`,"data-testid":`ma-reviewer_password`})),
fmtAsField(`Notes for the reviewer (optional)`,fmtAsH(`textarea`,{className:fmtAsIn,rows:3,value:d.reviewer_notes??``,onChange:e=>set(`reviewer_notes`,e.target.value),placeholder:`E.g. search Delhi to Mumbai and stop at the payment page.`})))),
tab===`progress`&&fmtAsH(`div`,{className:`space-y-5`},
fmtP2Card(fmtP2Title(`Store steps`),
fmtAsH(`div`,{"data-testid":`ma-steps`},...(d.step_list||[]).map((s,i)=>fmtAsH(`div`,{key:s.key,style:{display:`flex`,gap:10,alignItems:`flex-start`,padding:`8px 0`,borderTop:i?`1px solid #f1f5f9`:`none`,flexWrap:`wrap`}},
fmtAsH(`div`,{style:{flex:`1 1 220px`,minWidth:0}},fmtAsH(`div`,{style:{fontSize:14,fontWeight:500,color:`#0f172a`}},s.label),s.at&&fmtAsH(`div`,{style:{fontSize:11,color:`#94a3b8`}},new Date(s.at).toLocaleString(`en-IN`)),!staff&&s.note&&fmtAsH(`div`,{style:{fontSize:12,color:`#64748b`}},s.note)),
staff?fmtAsH(`div`,{style:{display:`flex`,gap:6,flexWrap:`wrap`}},fmtP2Sel(s.status,v=>setD(p=>({...p,step_list:p.step_list.map(x2=>x2.key===s.key?{...x2,status:v}:x2)})),fmtMaStepStates,fmtHpSm),fmtAsH(`input`,{className:fmtHpSm,style:{width:`12rem`},placeholder:`Note`,value:s.note||``,onChange:e=>{let v=e.target.value;setD(p=>({...p,step_list:p.step_list.map(x2=>x2.key===s.key?{...x2,note:v}:x2)}))}})):fmtMaPill((fmtMaStepStates.find(x2=>x2[0]===s.status)||[0,s.status])[1],fmtMaTone(s.status)))))),
staff&&fmtP2Card(fmtP2Title(`Build and release (platform team)`),
fmtAsH(`div`,{style:{display:`grid`,gap:12,gridTemplateColumns:`repeat(auto-fit,minmax(160px,1fr))`}},
fmtAsField(`Status`,fmtP2Sel(d.status||`draft`,v=>set(`status`,v),Object.entries(res.statuses))),txt(`version`,`Version`,`e.g. 1.0.0`),txt(`build_number`,`Last build number`,`From the GitHub run.`,{type:`number`,min:0})),
txt(`app_store_url`,`App Store link (when live)`),txt(`play_store_url`,`Google Play link (when live)`),
fmtAsField(`Note to the partner`,fmtAsH(`textarea`,{className:fmtAsIn,rows:3,value:d.staff_note??``,onChange:e=>set(`staff_note`,e.target.value)})),
fmtP2Note(`To build: GitHub → Actions → Mobile store release → partner = the slug in the downloaded build config. Put the partner's own Apple and Play keys in the GitHub environment "partner-<slug>".`))),
tab===`guide`&&fmtP2Card(fmtP2Title(`How approval works`),fmtAsH(FmtMaGuide,{}))),
fmtAsH(`div`,{className:`space-y-5`,style:{minWidth:0}},
fmtP2Card(fmtP2Title(`Preview`),fmtAsH(FmtMaPreview,{d})),
fmtP2Card(fmtP2Title(`Checklist`),fmtAsH(FmtMaChecklist,{items:res.checklist,readiness:r})))))}
/* FyndMyTrip's own app: which builds are current (Saravanan, Dec 23 2026: "if any update on mobile/app why not
   getting the push notifications?"). The app checks these on opening: older than the latest build offers
   Update, older than the lowest supported build must update first. */
function FmtAppVersions(){
let[v,setV]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
(0,x.useEffect)(()=>{K.get(`/platform-settings/public`).then(r=>{let a=r.data?.data?.mobile_app||{};setV({android_latest_build:a.android_latest_build||``,android_min_build:a.android_min_build||``,ios_latest_build:a.ios_latest_build||``,ios_min_build:a.ios_min_build||``,message:a.message||``})}).catch(()=>setV({}))},[]);
if(!v)return null;
let num=(k,l,hint)=>fmtAsH(`label`,{className:`block text-sm`},fmtAsH(`span`,{className:`font-medium text-slate-700`},l),fmtAsH(`input`,{type:`number`,min:0,className:fmtAsIn,value:v[k],onChange:e=>setV(o=>({...o,[k]:e.target.value})),"data-testid":`av-${k}`}),hint&&fmtAsH(`span`,{className:`text-xs text-slate-500`},hint));
let save=fmtP2Save(async()=>{let b={};[`android_latest_build`,`android_min_build`,`ios_latest_build`,`ios_min_build`].forEach(k=>b[k]=v[k]===``?0:+v[k]);b.message=v.message||null;await K.put(`/platform-settings`,{app_versions:b})},setM,`Saved. Phones check this when the app opens.`);
return fmtP2Card(fmtP2Title(`FyndMyTrip app updates`),fmtP2Note(`Use build numbers (Android version code, iOS build). People on an older build than the latest see "A new version is available" with an Update button. Below the lowest supported build, the app asks them to update before they continue. Leave 0 to switch a check off.`),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-2 lg:grid-cols-4`},num(`android_latest_build`,`Android latest build`,`e.g. 57 for version 1.1.2`),num(`android_min_build`,`Android lowest supported`),num(`ios_latest_build`,`iOS latest build`),num(`ios_min_build`,`iOS lowest supported`)),
fmtAsH(`label`,{className:`block text-sm`},fmtAsH(`span`,{className:`font-medium text-slate-700`},`What's new (optional, shown in the update message)`),fmtAsH(`input`,{className:fmtAsIn,maxLength:200,value:v.message,onChange:e=>setV(o=>({...o,message:e.target.value})),placeholder:`Round trip and multi-city on the home screen`,"data-testid":`av-message`})),
fmtAsH(`div`,{className:`flex items-center gap-3`},fmtAsH(J,{onClick:save,"data-testid":`av-save`},`Save`),m&&fmtAsH(`span`,{className:m.ok?`text-sm text-emerald-700`:`text-sm text-red-600`},m.text)))}
function FmtMobileAppPage(){
kY(`Mobile app`);
let u=Xs(e=>e.auth.user),staff=[`super_admin`,`staff`].includes(u?.role),[tid,setTid]=(0,x.useState)(null);
let lq=zi({queryKey:[`fmt-mobile-apps`,tid],queryFn:async()=>(await K.get(`/admin/mobile-apps`)).data,enabled:staff&&!tid});
let head=fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},staff?`Partner mobile apps`:`Your mobile app`),fmtAsH(`p`,{className:`text-sm text-slate-600`},staff?`Each white-label partner gets their own app on Google Play and the App Store, built from our app with their brand. Track every partner's app here.`:`Get your own app on Google Play and the App Store, with your name, logo and colours. Your prices, services and logins are the same as on your website.`));
if(!staff){if(u?.role!==`partner_admin`)return fmtAsH(`div`,{className:`mx-auto max-w-6xl space-y-5`},head,fmtP2Card(fmtP2Note(`Only the white-label partner admin can set up the app.`)));
return fmtAsH(`div`,{className:`mx-auto max-w-6xl space-y-5`,"data-testid":`mobile-app-page`},head,fmtAsH(FmtMobileAppEditor,{tid:u.tenant_id,staff:!1}))}
if(tid)return fmtAsH(`div`,{className:`mx-auto max-w-6xl space-y-5`,"data-testid":`mobile-app-page`},fmtAsH(FmtMobileAppEditor,{key:tid,tid,staff:!0,onBack:()=>setTid(null)}));
let d=lq.data,st=d?.stats;
return fmtAsH(`div`,{className:`mx-auto max-w-6xl space-y-5`,"data-testid":`mobile-app-page`},head,u?.role===`super_admin`&&fmtAsH(FmtAppVersions,null),
!d?fmtAsH(`p`,{className:`text-sm text-slate-500`},lq.error?q(lq.error):`Loading…`):fmtAsH(`div`,{className:`space-y-5`},
fmtAsH(`div`,{style:{display:`grid`,gap:12,gridTemplateColumns:`repeat(auto-fit,minmax(140px,1fr))`}},...[[`White-label partners`,st.partners],[`Apps started`,st.started],[`Waiting for build`,st.waiting_build],[`In testing or review`,st.in_progress],[`Live`,st.live]].map(([l,v])=>fmtAsH(`div`,{key:l,className:`rounded-lg border border-slate-200 bg-white p-3`},fmtAsH(`p`,{className:`text-xs text-slate-500`},l),fmtAsH(`p`,{className:`text-2xl font-bold text-brand-navy`},String(v))))),
fmtP2Card(fmtP2Title(`Partners`),d.data.length===0?fmtP2Note(`No white-label partners yet.`):fmtAsH(`div`,{className:`overflow-x-auto`},fmtAsH(`table`,{className:`min-w-full text-sm`,"data-testid":`ma-list`},
fmtAsH(`thead`,{},fmtAsH(`tr`,{className:`text-left text-xs text-slate-500`},...[`Partner`,`App`,`Status`,`Ready`,`Version`,``].map(h=>fmtAsH(`th`,{key:h,className:`py-2 pr-3 whitespace-nowrap`},h)))),
fmtAsH(`tbody`,{},...d.data.map(r=>fmtAsH(`tr`,{key:r.tenant_id,className:`border-t border-slate-100`},
fmtAsH(`td`,{className:`py-2 pr-3`},fmtAsH(`div`,{className:`font-medium text-brand-navy`},r.tenant_name),fmtAsH(`div`,{className:`text-xs text-slate-500`},r.domain||`No domain yet`)),
fmtAsH(`td`,{className:`py-2 pr-3`},r.app_name||`–`,r.app_id&&fmtAsH(`div`,{className:`text-xs text-slate-500`},r.app_id)),
fmtAsH(`td`,{className:`py-2 pr-3`},fmtMaPill(r.status_label,fmtMaTone(r.status))),
fmtAsH(`td`,{className:`py-2 pr-3 whitespace-nowrap`},r.has_app?`${r.ready_done}/${r.ready_total}`:`–`),
fmtAsH(`td`,{className:`py-2 pr-3 whitespace-nowrap`},r.has_app?`${r.version} (${r.build_number})`:`–`),
fmtAsH(`td`,{className:`py-2`},fmtAsH(J,{variant:`secondary`,onClick:()=>setTid(r.tenant_id),"data-testid":`ma-open-${r.tenant_id}`},r.has_app?`Open`:`Set up`))))))))))}
