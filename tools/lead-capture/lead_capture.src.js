/* fyndmytrip lead capture layer (tools/lead-capture) */
// Leads from the website (Saravanan, 2026-12-22): a holiday itinerary download and the visa
// checklist ask for name, email and mobile (with country code) and email the details; visa
// Apply signs the visitor up in one step (code by email). "Send me deals and offers" is a
// separate box, unticked by default (DPDP Act). Every lead lands in CRM → Leads.

// A small dialog: dark backdrop, white panel, Esc / backdrop click closes, page scroll locked.
function FmtSheet({title,sub,onClose,children,wide}){let ref=(0,x.useRef)(null);
 (0,x.useEffect)(()=>{let k=e=>{e.key===`Escape`&&onClose()};document.addEventListener(`keydown`,k);let bs=document.body.style,ov=bs.overflow,pr=bs.paddingRight,sw=window.innerWidth-document.documentElement.clientWidth;bs.overflow=`hidden`;sw>0&&(bs.paddingRight=`${sw}px`);ref.current&&ref.current.focus();
  return()=>{document.removeEventListener(`keydown`,k);bs.overflow=ov;bs.paddingRight=pr}},[]);
 return(0,S.createPortal)(fmtH(`div`,{className:`flc-back`,onClick:e=>{e.target===e.currentTarget&&onClose()}},
  fmtH(`div`,{className:`flc-sheet${wide?` is-wide`:``}`,role:`dialog`,"aria-modal":`true`,"aria-label":title,tabIndex:-1,ref,"data-testid":`flc-sheet`},
   fmtH(`div`,{className:`flc-head`},fmtH(`div`,{},fmtH(`h2`,{},title),sub&&fmtH(`p`,{},sub)),fmtH(`button`,{type:`button`,className:`flc-x`,onClick:onClose,"aria-label":`Close`},`✕`)),
   children)),document.body)}

// Name, email, mobile with country code, and the unticked offers box.
function FmtLeadFields({v,set,phoneRequired}){let up=(k,val)=>set(o=>({...o,[k]:val}));
 return fmtH(`div`,{className:`flc-fields`},
  fmtH(`label`,{className:`flc-f`},fmtH(`span`,{},`Full name`),fmtH(`input`,{value:v.name,onChange:e=>up(`name`,e.target.value),autoComplete:`name`,required:!0,"data-testid":`flc-name`})),
  fmtH(`label`,{className:`flc-f`},fmtH(`span`,{},`Email`),fmtH(`input`,{type:`email`,value:v.email,onChange:e=>up(`email`,e.target.value),autoComplete:`email`,required:!0,"data-testid":`flc-email`})),
  fmtH(`div`,{className:`flc-f flc-phone`},fmtH(U5,{id:`flc-phone`,label:phoneRequired?`Mobile number`:`Mobile number (optional)`,value:v.phone,onChange:val=>up(`phone`,val)})),
  fmtH(`label`,{className:`flc-opt`},fmtH(`input`,{type:`checkbox`,checked:!!v.consent,onChange:e=>up(`consent`,e.target.checked),"data-testid":`flc-consent`}),
   fmtH(`span`,{},`Send me travel deals and offers by email, SMS or WhatsApp. You can stop them any time.`)))}
function fmtLeadBlank(u){return{name:u?.name||``,email:u?.email||``,phone:u?.phone||``,consent:!1}}
function fmtLeadCheck(v,phoneRequired){if(!v.name.trim())return `Enter your name.`;if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.email.trim()))return `Enter a valid email address.`;
 let d=String(v.phone||``).replace(/\D/g,``);if((phoneRequired||d.length>3)&&d.length<10)return `Enter your mobile number with the country code.`;return null}
function fmtLeadBody(v){let d=String(v.phone||``).replace(/\D/g,``);return{name:v.name.trim(),email:v.email.trim(),phone:d.length>3?v.phone:void 0,marketing_consent:!!v.consent}}

// Holiday package page: "Download PDF". Signed-in travellers download straight away; anyone
// else gives name, email and mobile, gets the itinerary by email and the PDF downloads.
function FmtHolidayDl({busy,slug,pkg,onDownload}){let user=Xs(e=>e.auth.user),[open,setOpen]=(0,x.useState)(!1),[v,setV]=(0,x.useState)(()=>fmtLeadBlank(null)),[err,setErr]=(0,x.useState)(null),[sending,setSending]=(0,x.useState)(!1),[done,setDone]=(0,x.useState)(null);
 async function go(e){e.preventDefault();let m=fmtLeadCheck(v,!0);if(m){setErr(m);return}setErr(null);setSending(!0);
  try{let{data:r}=await K.post(`/packages/${slug}/enquire`,{...fmtLeadBody(v),itinerary_pdf:!0});setDone(r?.message||`Itinerary sent to ${v.email.trim()}.`);onDownload()}catch(n){setErr(q(n))}finally{setSending(!1)}}
 return fmtH(x.Fragment,{},
  fmtH(`button`,{type:`button`,disabled:busy,"data-testid":`hol-download`,onClick:()=>user?onDownload():setOpen(!0),className:`rounded-md border border-brand-teal px-3 py-1.5 text-sm font-medium text-brand-teal-dark hover:bg-brand-teal/5 disabled:opacity-60`},busy?`Preparing…`:`⬇ Download PDF`),
  open&&fmtH(FmtSheet,{title:`Get the itinerary`,sub:pkg?.name?`${pkg.name}: day-wise plan, prices and inclusions as a PDF. We email you a copy too.`:`We email you a copy too.`,onClose:()=>{setOpen(!1);setDone(null)}},
   done?fmtH(`div`,{className:`flc-done`,"data-testid":`flc-done`},fmtH(`strong`,{},`✓ ${done}`),fmtH(`p`,{},`Your download has started. Check your inbox for the email copy.`),fmtH(`button`,{type:`button`,className:`flc-btn`,onClick:()=>{setOpen(!1);setDone(null)}},`Done`))
   :fmtH(`form`,{onSubmit:go,noValidate:!0},fmtH(FmtLeadFields,{v,set:setV,phoneRequired:!0}),err&&fmtH(`p`,{className:`flc-err`,role:`alert`},err),
    fmtH(`button`,{type:`submit`,className:`flc-btn`,disabled:sending,"data-testid":`flc-submit`},sending?`Sending…`:`Download itinerary`),
    fmtH(`p`,{className:`flc-small`},`We use these details to send this itinerary and help with your trip.`))))}

// Visa page: "Email me this checklist" (country's documents by email).
function FmtVisaChecklistBtn({cc,name,productId}){let user=Xs(e=>e.auth.user),[open,setOpen]=(0,x.useState)(!1),[v,setV]=(0,x.useState)(()=>fmtLeadBlank(user)),[err,setErr]=(0,x.useState)(null),[sending,setSending]=(0,x.useState)(!1),[done,setDone]=(0,x.useState)(null);
 async function go(e){e.preventDefault();let m=fmtLeadCheck(v,!1);if(m){setErr(m);return}setErr(null);setSending(!0);
  try{let{data:r}=await K.post(`/visa-checklists/${String(cc).toLowerCase()}`,{...fmtLeadBody(v),visa_product_id:productId||void 0});setDone(r?.message||`Checklist sent.`)}catch(n){setErr(q(n))}finally{setSending(!1)}}
 return fmtH(x.Fragment,{},
  fmtH(`button`,{type:`button`,className:`flc-link`,"data-testid":`visa-checklist-email`,onClick:()=>setOpen(!0)},fmtH(`span`,{"aria-hidden":`true`},`✉`),` Email me this checklist`),
  open&&fmtH(FmtSheet,{title:`Email the ${name} checklist`,sub:`Every document you need, in your inbox to tick off as you go.`,onClose:()=>{setOpen(!1);setDone(null)}},
   done?fmtH(`div`,{className:`flc-done`,"data-testid":`flc-done`},fmtH(`strong`,{},`✓ ${done}`),fmtH(`button`,{type:`button`,className:`flc-btn`,onClick:()=>{setOpen(!1);setDone(null)}},`Done`))
   :fmtH(`form`,{onSubmit:go,noValidate:!0},fmtH(FmtLeadFields,{v,set:setV,phoneRequired:!1}),err&&fmtH(`p`,{className:`flc-err`,role:`alert`},err),
    fmtH(`button`,{type:`submit`,className:`flc-btn`,disabled:sending,"data-testid":`flc-submit`},sending?`Sending…`:`Email me the checklist`))))}

// Visa Apply, not signed in: one step to sign up (or in) and carry on with the application.
function FmtQuickSignup({cc,country,note}){let dispatch=Ys(),[v,setV]=(0,x.useState)(()=>fmtLeadBlank(null)),[step,setStep]=(0,x.useState)(`details`),[code,setCode]=(0,x.useState)(``),[t2,setT2]=(0,x.useState)(``),[need2,setNeed2]=(0,x.useState)(!1),[msg,setMsg]=(0,x.useState)(``),[err,setErr]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[left,setLeft]=(0,x.useState)(0);
 (0,x.useEffect)(()=>{if(left<=0)return;let t=setTimeout(()=>setLeft(n=>n-1),1e3);return()=>clearTimeout(t)},[left]);
 async function ask(){let{data:r}=await K.post(`/auth/quick-signup`,{...fmtLeadBody(v),phone:v.phone,source:`visa_apply`,subject:country||void 0,subject_ref:cc||void 0});setMsg(r?.message||`We have sent you a 6-digit code.`);setLeft(Number(r?.resend_after)||60);setStep(`code`)}
 function fail(n){let d=n?.response?.data;if(n?.response?.status===422&&d?.two_factor_required){setNeed2(!0);setErr(`Enter the 6-digit code from your authenticator app.`);return}if(typeof d?.resend_after==`number`)setLeft(d.resend_after);setErr(q(n))}
 async function go(e){e.preventDefault();setErr(null);
  if(step===`details`){let m=fmtLeadCheck(v,!0);if(m){setErr(m);return}setBusy(!0);try{await ask()}catch(n){fail(n)}finally{setBusy(!1)}return}
  if(code.length!==6){setErr(`Enter the 6-digit code from the email.`);return}setBusy(!0);
  try{let{data:r}=await K.post(`/auth/quick-signup/verify`,{email:v.email.trim(),code,two_factor_code:need2&&t2.trim()||void 0});dispatch(zs({user:r.user,token:r.token}))}catch(n){fail(n)}finally{setBusy(!1)}}
 return fmtH(`form`,{className:`flc-quick`,onSubmit:go,noValidate:!0,"data-testid":`visa-quick-signup`},
  fmtH(`div`,{className:`flc-quick-h`},fmtH(`strong`,{},step===`details`?`Start your application`:`Check your email`),
   fmtH(`small`,{},step===`details`?note||`Your details create your account, so you can track the application and get updates.`:msg)),
  step===`details`?fmtH(FmtLeadFields,{v,set:setV,phoneRequired:!0})
  :fmtH(`div`,{className:`flc-fields`},
    fmtH(`label`,{className:`flc-f`},fmtH(`span`,{},`6-digit code`),fmtH(`input`,{value:code,inputMode:`numeric`,autoComplete:`one-time-code`,autoFocus:!0,onChange:e=>setCode(e.target.value.replace(/\D/g,``).slice(0,6)),"data-testid":`flc-code`})),
    need2&&fmtH(`label`,{className:`flc-f`},fmtH(`span`,{},`Code from your authenticator app`),fmtH(`input`,{value:t2,inputMode:`numeric`,onChange:e=>setT2(e.target.value)})),
    fmtH(`div`,{className:`flc-row`},fmtH(`button`,{type:`button`,className:`flc-link`,onClick:()=>{setStep(`details`);setCode(``);setErr(null)}},`Change details`),
     fmtH(`button`,{type:`button`,className:`flc-link`,disabled:left>0||busy,onClick:async()=>{setErr(null);setBusy(!0);try{await ask()}catch(n){fail(n)}finally{setBusy(!1)}}},left>0?`Send again in ${left}s`:`Send the code again`))),
  err&&fmtH(`p`,{className:`flc-err`,role:`alert`},err),
  fmtH(`button`,{type:`submit`,className:`flc-btn`,disabled:busy,"data-testid":`flc-submit`},busy?`Please wait…`:step===`details`?`Continue`:`Verify and continue`),
  fmtH(`p`,{className:`flc-small`},`Already have an account? `,fmtH(`a`,{href:`/login?redirect=${encodeURIComponent(location.pathname)}`},`Sign in`),`. By continuing you agree to our `,fmtH(`a`,{href:`/terms-and-conditions`},`terms`),`.`))}

// CRM → Leads.
var FMT_LEAD_SRC={holiday_itinerary:`Holiday itinerary`,visa_checklist:`Visa checklist`,visa_apply:`Visa apply`};
function FmtLeadsPage(){let[page,setPage]=(0,x.useState)(1),[src,setSrc]=(0,x.useState)(`all`),[qq,setQq]=(0,x.useState)(``),[consent,setConsent]=(0,x.useState)(``),[busy,setBusy]=(0,x.useState)(!1),
 params={page,per_page:25,source:src,q:qq||void 0,consent:consent||void 0},
 r=zi({queryKey:[`crm-leads`,params],queryFn:async()=>(await K.get(`/leads`,{params})).data}),d=r.data,rows=d?.data||[];
 async function csv(){setBusy(!0);try{let res=await K.get(`/leads/export`,{params:{...params,page:void 0},responseType:`blob`}),u=URL.createObjectURL(res.data),a=document.createElement(`a`);a.href=u;a.download=`leads.csv`;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(u),6e4)}finally{setBusy(!1)}}
 let fd=t=>t?new Date(t).toLocaleString(`en-IN`,{day:`2-digit`,month:`short`,year:`numeric`,hour:`2-digit`,minute:`2-digit`}):``;
 return fmtH(`div`,{className:`space-y-6`,"data-testid":`crm-leads`},
  fmtH(`div`,{},fmtH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Leads`),fmtH(`p`,{className:`text-sm text-slate-500`},`People who asked for a holiday itinerary, a visa checklist or started a visa application. Use for offers only where "Offers" says yes.`)),
  fmtH(X,{},
   fmtH(`div`,{className:`mb-4 flex flex-wrap items-end gap-2`},
    fmtH(`label`,{className:`space-y-1 text-xs font-medium text-slate-500`},`Source`,fmtH(`select`,{value:src,onChange:e=>{setPage(1);setSrc(e.target.value)},className:`block rounded-md border border-slate-300 px-2 py-1.5 text-sm`},fmtH(`option`,{value:`all`},`All sources`),Object.entries(FMT_LEAD_SRC).map(([k,l])=>fmtH(`option`,{key:k,value:k},`${l}${d?.counts?.[k]?` (${d.counts[k]})`:``}`)))),
    fmtH(`label`,{className:`space-y-1 text-xs font-medium text-slate-500`},`Offers`,fmtH(`select`,{value:consent,onChange:e=>{setPage(1);setConsent(e.target.value)},className:`block rounded-md border border-slate-300 px-2 py-1.5 text-sm`},fmtH(`option`,{value:``},`Everyone`),fmtH(`option`,{value:`yes`},`Agreed to offers`))),
    fmtH(`label`,{className:`space-y-1 text-xs font-medium text-slate-500`},`Search`,fmtH(`input`,{value:qq,placeholder:`Name, email, phone, holiday or country`,onChange:e=>{setPage(1);setQq(e.target.value)},className:`block w-72 rounded-md border border-slate-300 px-2 py-1.5 text-sm`})),
    fmtH(J,{variant:`secondary`,onClick:csv,disabled:busy},busy?`Exporting…`:`Export CSV`)),
   r.isLoading&&fmtH(`p`,{className:`py-8 text-center text-sm text-slate-500`},`Loading leads…`),
   !r.isLoading&&!rows.length&&fmtH(`p`,{className:`py-8 text-center text-sm text-slate-500`},`No leads match these filters.`),
   rows.length>0&&fmtH(`div`,{className:`overflow-x-auto`},fmtH(`table`,{className:`w-full text-sm`},
    fmtH(`thead`,{},fmtH(`tr`,{className:`border-b border-slate-200 text-left text-slate-500`},[`#`,`Date`,`Source`,`For`,`Name`,`Email`,`Phone`,`Offers`,`Account`].map(h=>fmtH(`th`,{key:h,className:`py-2 pr-3`},h)))),
    fmtH(`tbody`,{},rows.map((l,i)=>fmtH(`tr`,{key:l.id,className:`border-b border-slate-100`},
     fmtH(`td`,{className:`py-2 pr-3 text-slate-400`},(d.current_page-1)*d.per_page+i+1),fmtH(`td`,{className:`pr-3 text-slate-500`},fd(l.created_at)),
     fmtH(`td`,{className:`pr-3`},fmtH(Z,{tone:`neutral`},FMT_LEAD_SRC[l.source]||l.source)),fmtH(`td`,{className:`pr-3`},l.subject||`—`),
     fmtH(`td`,{className:`pr-3 font-medium text-brand-navy`},l.name),fmtH(`td`,{className:`pr-3`},fmtH(`a`,{href:`mailto:${l.email}`,className:`text-brand-teal-dark hover:underline`},l.email)),
     fmtH(`td`,{className:`pr-3`},l.phone||`—`),fmtH(`td`,{className:`pr-3`},l.marketing_consent?fmtH(Z,{tone:`green`},`Yes`):`No`),fmtH(`td`,{className:`pr-3`},l.user_id?`Yes`:`—`)))))),
   d&&d.last_page>1&&fmtH(`div`,{className:`mt-3 flex items-center justify-end gap-2 text-sm`},
    fmtH(J,{variant:`secondary`,disabled:page<=1,onClick:()=>setPage(p=>p-1)},`Previous`),fmtH(`span`,{className:`text-slate-500`},`Page ${d.current_page} of ${d.last_page}`),fmtH(J,{variant:`secondary`,disabled:page>=d.last_page,onClick:()=>setPage(p=>p+1)},`Next`))))}
