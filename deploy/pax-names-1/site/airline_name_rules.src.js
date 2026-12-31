// Admin → Airline name rules (Dec 31 2026): how each airline wants the name of a
// passenger whose passport shows only one name. The FyndMyTrip team sees the list
// with each rule's source; a super admin adds, changes or removes rows. The row
// "*" is used for every airline without a row of its own. API: AirlineNameRuleController.
function FmtAirlineNameRulesPage(){kY(`Airline name rules`);
let [d,setD]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null),[msg,setMsg]=(0,x.useState)(null),[edit,setEdit]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[find,setFind]=(0,x.useState)(``),[tryName,setTryName]=(0,x.useState)(`Ranveer`);
async function load(){setErr(null);try{let{data:r}=await K.get(`/admin/airline-name-rules`);setD(r)}catch(e){setErr(q(e));setD({data:[],options:{rules:{},source_types:{},confidence:{}},can_edit:!1})}}
(0,x.useEffect)(()=>{load()},[]);
let blank={airline_code:``,airline_name:``,no_surname_rule:`fnu_first`,no_first_name_rule:`fnu_first`,first_filler:`FNU`,last_filler:`LNU`,note:``,source_url:``,source_type:`airline`,confidence:`high`,is_active:!0};
async function save(){setErr(null);setBusy(!0);try{let body={...edit,note:edit.note||null,source_url:edit.source_url||null};edit.id?await K.put(`/admin/airline-name-rules/${edit.id}`,body):await K.post(`/admin/airline-name-rules`,body);setMsg(`Saved. New bookings use it straight away.`);setEdit(null);fmtNameRulesCache=null;fmtNameRulesWait=null;load()}catch(e){setErr(q(e))}finally{setBusy(!1)}}
async function remove(r){if(!window.confirm(`Remove the rule for ${r.airline_name} (${r.airline_code})? Bookings on it will use the default rule.`))return;setErr(null);try{await K.delete(`/admin/airline-name-rules/${r.id}`);setMsg(`Removed.`);fmtNameRulesCache=null;fmtNameRulesWait=null;load()}catch(e){setErr(q(e))}}
let o=d?.options||{rules:{},source_types:{},confidence:{}},can=!!d?.can_edit;
let asRule=r=>({airline:r.airline_name,no_surname:r.no_surname_rule,no_first_name:r.no_first_name_rule,first_filler:r.first_filler,last_filler:r.last_filler});
let shows=(r,k)=>{let n=fmtNameClean(tryName)||`Ranveer`,[f,l]=fmtNameFill(asRule(r),k,n,`Mr`,``,``);return`${f||`(they type)`} / ${l||`(they type)`}`};
let rows=(d?.data||[]).filter(r=>!find.trim()||`${r.airline_code} ${r.airline_name}`.toLowerCase().includes(find.trim().toLowerCase()));
let inp=`w-full rounded-md border border-slate-300 px-3 py-2 text-sm`,lab=`mb-1 block text-xs font-medium text-slate-600`;
let field=(k,label,props={})=>(0,U.jsxs)(`label`,{className:`block`,children:[(0,U.jsx)(`span`,{className:lab,children:label}),(0,U.jsx)(`input`,{className:inp,value:edit[k]??``,onChange:e=>setEdit({...edit,[k]:e.target.value}),...props})]});
let choose=(k,label,opts)=>(0,U.jsxs)(`label`,{className:`block`,children:[(0,U.jsx)(`span`,{className:lab,children:label}),(0,U.jsx)(`select`,{className:inp,value:edit[k]??``,onChange:e=>setEdit({...edit,[k]:e.target.value}),children:Object.entries(opts).map(([v,l])=>(0,U.jsx)(`option`,{value:v,children:l},v))})]});
return(0,U.jsxs)(`div`,{className:`mx-auto max-w-6xl space-y-4`,"data-testid":`airline-name-rules`,children:[
(0,U.jsx)(`h1`,{className:`text-xl font-bold text-slate-900`,children:`Airline name rules`}),
(0,U.jsx)(`p`,{className:`text-sm text-slate-600`,children:`When a passport shows only one name, airlines still want a first and a last name, and each airline fills the empty box its own way. The passenger form fills the boxes with the rule of the airline being booked, and every booking sent to an airline follows it. Airlines without a row use the default rule (*).`}),
msg&&(0,U.jsx)(`div`,{className:`rounded-md bg-emerald-50 p-3 text-sm text-emerald-700`,role:`status`,children:msg}),
(0,U.jsx)(Jp,{message:err}),
(0,U.jsxs)(`div`,{className:`flex flex-wrap items-end gap-3`,children:[
(0,U.jsxs)(`label`,{className:`block`,children:[(0,U.jsx)(`span`,{className:lab,children:`Find an airline`}),(0,U.jsx)(`input`,{className:inp,value:find,onChange:e=>setFind(e.target.value),placeholder:`Code or name`,"data-testid":`anr-find`})]}),
(0,U.jsxs)(`label`,{className:`block`,children:[(0,U.jsx)(`span`,{className:lab,children:`Example name`}),(0,U.jsx)(`input`,{className:inp,value:tryName,onChange:e=>setTryName(e.target.value)})]}),
can&&(0,U.jsx)(J,{onClick:()=>{setMsg(null);setEdit({...blank})},"data-testid":`anr-add`,children:`Add an airline`})]}),
edit&&(0,U.jsxs)(`div`,{className:`space-y-3 rounded-lg border border-slate-200 bg-white p-4`,"data-testid":`anr-form`,children:[
(0,U.jsx)(`h2`,{className:`text-base font-semibold text-slate-900`,children:edit.id?`Change ${edit.airline_name}`:`New airline rule`}),
(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-3 sm:grid-cols-2`,children:[
edit.airline_code===`*`&&edit.id?(0,U.jsx)(`p`,{className:`text-sm text-slate-600`,children:`Default rule (*): used for every airline without its own row.`}):field(`airline_code`,`Airline code (2 letters, such as 6E)`,{maxLength:3,style:{textTransform:`uppercase`}}),
field(`airline_name`,`Airline name`),
choose(`no_surname_rule`,`Passport shows only a given name (no surname)`,o.rules),
choose(`no_first_name_rule`,`Passport shows only a surname (no given name)`,o.rules),
field(`first_filler`,`First-name filler (usually FNU)`,{maxLength:10}),
field(`last_filler`,`Last-name filler (usually LNU)`,{maxLength:10}),
field(`source_url`,`Source page (https)`),
choose(`source_type`,`Source`,o.source_types),
choose(`confidence`,`How sure`,o.confidence),
edit.airline_code!==`*`&&(0,U.jsxs)(`label`,{className:`inline-flex items-center gap-2 text-sm`,children:[(0,U.jsx)(`input`,{type:`checkbox`,checked:!!edit.is_active,onChange:e=>setEdit({...edit,is_active:e.target.checked})}),`In use`]})]}),
(0,U.jsxs)(`label`,{className:`block`,children:[(0,U.jsx)(`span`,{className:lab,children:`Note shown to the traveller (optional)`}),(0,U.jsx)(`textarea`,{className:inp,rows:2,maxLength:500,value:edit.note??``,onChange:e=>setEdit({...edit,note:e.target.value})})]}),
(0,U.jsxs)(`p`,{className:`text-xs text-slate-600`,children:[`With these settings "`,fmtNameClean(tryName)||`Ranveer`,`" is booked as `,(0,U.jsx)(`b`,{children:shows(edit,`no_surname`)}),` (no surname) and `,(0,U.jsx)(`b`,{children:shows(edit,`no_first_name`)}),` (no first name), shown as first name / last name.`]}),
(0,U.jsxs)(`div`,{className:`flex gap-2`,children:[(0,U.jsx)(J,{onClick:save,disabled:busy,"data-testid":`anr-save`,children:busy?`Saving…`:`Save`}),(0,U.jsx)(J,{variant:`secondary`,onClick:()=>setEdit(null),children:`Cancel`})]})]}),
d===null?(0,U.jsx)(`p`,{className:`text-sm text-slate-500`,children:`Loading…`}):
(0,U.jsx)(`div`,{className:`overflow-x-auto rounded-lg border border-slate-200 bg-white`,children:(0,U.jsxs)(`table`,{className:`w-full text-left text-sm`,children:[
(0,U.jsx)(`thead`,{className:`bg-slate-50 text-xs text-slate-600`,children:(0,U.jsxs)(`tr`,{children:[[`Airline`,`No surname: booked as`,`No first name: booked as`,`Source`,``].map((h,k)=>(0,U.jsx)(`th`,{className:`px-3 py-2 whitespace-nowrap`,children:h},k))]})}),
(0,U.jsx)(`tbody`,{className:`divide-y`,children:rows.map(r=>(0,U.jsxs)(`tr`,{"data-testid":`anr-row-${r.airline_code}`,style:r.is_active?void 0:{opacity:.55},children:[
(0,U.jsxs)(`td`,{className:`px-3 py-2`,children:[(0,U.jsx)(`b`,{className:`font-mono`,children:r.airline_code}),` `,r.airline_name,r.is_active?null:` (not in use)`]}),
(0,U.jsxs)(`td`,{className:`px-3 py-2`,children:[(0,U.jsx)(`div`,{className:`whitespace-nowrap`,children:shows(r,`no_surname`)}),(0,U.jsx)(`div`,{className:`text-xs text-slate-500`,children:o.rules[r.no_surname_rule]||r.no_surname_rule})]}),
(0,U.jsxs)(`td`,{className:`px-3 py-2`,children:[(0,U.jsx)(`div`,{className:`whitespace-nowrap`,children:shows(r,`no_first_name`)}),(0,U.jsx)(`div`,{className:`text-xs text-slate-500`,children:o.rules[r.no_first_name_rule]||r.no_first_name_rule})]}),
(0,U.jsxs)(`td`,{className:`px-3 py-2 text-xs`,children:[r.source_url?(0,U.jsx)(`a`,{href:r.source_url,target:`_blank`,rel:`noopener noreferrer nofollow`,className:`text-brand-teal underline`,children:o.source_types[r.source_type]||r.source_type}):(o.source_types[r.source_type]||`No source`),(0,U.jsx)(`div`,{className:`text-slate-500`,children:`How sure: `+(o.confidence[r.confidence]||r.confidence)})]}),
(0,U.jsx)(`td`,{className:`px-3 py-2 whitespace-nowrap`,children:can&&(0,U.jsxs)(`div`,{className:`flex gap-2`,children:[(0,U.jsx)(`button`,{type:`button`,className:`text-sm text-brand-teal underline`,onClick:()=>{setMsg(null);setEdit({...r,note:r.note??``,source_url:r.source_url??``})},"data-testid":`anr-edit-${r.airline_code}`,children:`Change`}),r.airline_code!==`*`&&(0,U.jsx)(`button`,{type:`button`,className:`text-sm text-red-600 underline`,onClick:()=>remove(r),children:`Remove`})]})})]},r.id))})]})}),
!can&&d&&(0,U.jsx)(`p`,{className:`text-xs text-slate-500`,children:`Only a super admin can change these rules.`})]})}
