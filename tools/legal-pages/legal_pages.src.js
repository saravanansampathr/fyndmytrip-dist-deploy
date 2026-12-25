/* fyndmytrip legal pages layer (Dec 2026): company details entered once, visual page editor, every published page has its own address */
/* Spliced into the site bundle by patch_legal_pages.php: it replaces the old FmtAsPages (Admin settings → Pages) and adds FmtCmsAny,
   which the router's catch-all uses so /cookie-policy, /grievance-redressal and any page added in the admin open at /<page-address>.
   __NAV__ is the router's Navigate component, read from the bundle by the patcher. */
(function(){if(typeof document===`undefined`||document.getElementById(`fmt-cms-style`))return;let st=document.createElement(`style`);st.id=`fmt-cms-style`;st.textContent=`@media (min-width:64rem){.fmt-lp-main{grid-column:span 3/span 3}}.fmt-cms h2{font-size:1.15rem;font-weight:700;color:#1f1d5e;margin-top:1.5rem}.fmt-cms h3{font-size:1rem;font-weight:600;color:#1f1d5e;margin-top:1rem}.fmt-cms ul{list-style:disc;padding-left:1.4rem}.fmt-cms ol{list-style:decimal;padding-left:1.4rem}.fmt-cms li{margin:.3rem 0}.fmt-cms a{color:#ff234f;text-decoration:underline}.fmt-cms table{width:100%;border-collapse:collapse;display:block;overflow-x:auto}.fmt-cms th,.fmt-cms td{border:1px solid #e2e8f0;padding:.5rem .65rem;text-align:left;vertical-align:top}.fmt-cms th{background:#f8fafc;font-weight:600}.fmt-cms em{color:#475569}`;document.head.appendChild(st)})();
function fmtLpFill(h,v){return String(h||``).replace(/\{\{\s*([a-z_]+)\s*\}\}/g,(m,k)=>v&&v[k]!=null?String(v[k]).replace(/&/g,`&amp;`).replace(/</g,`&lt;`):m)}
function FmtCmsAny(){let s=location.pathname.replace(/^\/+|\/+$/g,``).toLowerCase(),home=()=>(0,U.jsx)(__NAV__,{to:`/`,replace:!0});return /^[a-z0-9]+(-[a-z0-9]+)*$/.test(s)?(0,U.jsx)(FmtCmsPage,{slug:s,fallback:home},s):home()}
function FmtLpEditor({value:v,onChange:ch,tokens:tk}){
let r=(0,x.useRef)(null),[raw,setRaw]=(0,x.useState)(!1);
(0,x.useEffect)(()=>{r.current&&r.current.innerHTML!==(v||``)&&(r.current.innerHTML=v||``)},[v,raw]);
let cmd=(c,a)=>{if(!r.current)return;r.current.focus();document.execCommand(c,!1,a);ch(r.current.innerHTML)};
let btn=(label,fn)=>fmtAsH(`button`,{type:`button`,onMouseDown:e=>e.preventDefault(),onClick:fn,disabled:raw,className:`rounded border border-slate-200 px-2 py-1 text-xs text-slate-700 hover:bg-slate-50 disabled:opacity-40`},label);
return fmtAsH(`div`,{className:`space-y-2`},
fmtAsH(`div`,{className:`flex flex-wrap items-center gap-1`},
btn(`Heading`,()=>cmd(`formatBlock`,`h2`)),btn(`Subheading`,()=>cmd(`formatBlock`,`h3`)),btn(`Paragraph`,()=>cmd(`formatBlock`,`p`)),btn(`Bold`,()=>cmd(`bold`)),btn(`Bullets`,()=>cmd(`insertUnorderedList`)),btn(`Numbered`,()=>cmd(`insertOrderedList`)),
btn(`Link`,()=>{let u=prompt(`Link address, for example /privacy-policy or https://...`);u&&cmd(`createLink`,u)}),btn(`Remove link`,()=>cmd(`unlink`)),btn(`Undo`,()=>cmd(`undo`)),btn(`Redo`,()=>cmd(`redo`)),
tk&&fmtAsH(`select`,{className:`rounded border border-slate-200 px-2 py-1 text-xs`,value:``,disabled:raw,onChange:e=>{let k=e.target.value;k&&cmd(`insertText`,`{{${k}}}`)}},fmtAsH(`option`,{value:``},`Insert company detail…`),...Object.entries(tk).map(([k,l])=>fmtAsH(`option`,{key:k,value:k},l))),
fmtAsH(`button`,{type:`button`,onClick:()=>setRaw(!raw),className:`ml-auto rounded border border-slate-200 px-2 py-1 text-xs text-brand-navy`},raw?`Back to visual editor`:`Edit HTML`)),
raw?fmtAsH(`textarea`,{className:fmtAsIn+` font-mono`,rows:20,value:v||``,onChange:e=>ch(e.target.value)})
:fmtAsH(`div`,{ref:r,contentEditable:!0,suppressContentEditableWarning:!0,onInput:e=>ch(e.currentTarget.innerHTML),className:`fmt-cms min-h-[360px] max-h-[70vh] overflow-y-auto space-y-3 rounded-md border border-slate-300 p-4 text-sm leading-relaxed text-slate-700 focus:outline-none focus:ring-1 focus:ring-brand-teal`}))}
function FmtAsPages(){
let qc=vr(),pq=zi({queryKey:[`fmt-pages`],queryFn:async()=>(await K.get(`/admin/pages`)).data.data}),dq=zi({queryKey:[`fmt-page-legal`],queryFn:async()=>(await K.get(`/admin/page-legal-details`)).data.data}),[f,setF]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[d,setD]=(0,x.useState)(null);
let dd=dq.data,vals=dd&&dd.values,miss=dd?dd.missing.filter(k=>k!==`whatsapp`):[];
async function save(pub){setM(null);try{await K.put(`/admin/pages/${f.slug}`,{title:f.title,body:f.body,meta_description:f.meta_description||null,is_published:pub});await qc.invalidateQueries({queryKey:[`fmt-pages`]});setF({...f,is_published:pub,is_saved:!0});setM({ok:!0,text:pub?`Published. Visitors now see this page at /${f.slug}.`:`Saved as draft. Visitors do not see it yet.`})}catch(e){setM({ok:!1,text:q(e)})}}
async function saveD(){setM(null);try{let{data:r}=await K.put(`/admin/page-legal-details`,d);qc.setQueryData([`fmt-page-legal`],r.data);setD({...r.data.fields});setM({ok:!0,text:`Saved. Every legal page now shows these details.`})}catch(e){setM({ok:!1,text:q(e)})}}
if(!pq.data)return fmtAsH(`p`,{className:`text-sm text-slate-500`},`Loading…`);
let field=(k,label,hint,area)=>fmtAsField(label,fmtAsH(area?`textarea`:`input`,{className:fmtAsIn,rows:area?3:void 0,value:d[k]||``,onChange:e=>setD({...d,[k]:e.target.value})}),hint);
let details=d&&fmtAsH(X,{className:`space-y-3`},fmtAsH(`h3`,{className:`text-base font-semibold text-brand-navy`},`Company details on the legal pages`),
fmtAsH(`p`,{className:`text-xs text-slate-500`},`Enter these once: every legal page fills them in where its text says {{legal_name}}, {{cin}} and so on. They are the same company details used on invoices and emails. Anything left blank shows on the pages in [brackets].`),
fmtAsH(`div`,{className:`grid gap-3 md:grid-cols-2`},field(`legal_name`,`Company legal name`,`As registered, for example Afynd Private Limited`),field(`cin`,`CIN`,`Corporate Identification Number`),
fmtAsH(`div`,{className:`md:col-span-2`},field(`business_address`,`Registered office address`,null,!0)),field(`business_registration_no`,`GSTIN`),field(`support_email`,`Support email`),field(`support_phone`,`Support phone`),field(`privacy_email`,`Privacy email`,`Optional: the support email is used if blank`),
field(`grievance_name`,`Grievance officer name`),field(`grievance_designation`,`Grievance officer designation`),field(`grievance_email`,`Grievance officer email`,`Optional: the support email is used if blank`),field(`grievance_phone`,`Grievance officer phone`,`Optional: the support phone is used if blank`)),
fmtAsH(`p`,{className:`text-xs text-slate-500`},`The WhatsApp number comes from Platform settings → social links.`),
fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},fmtAsH(J,{onClick:saveD},`Save details`),fmtAsH(J,{variant:`secondary`,onClick:()=>{setD(null);setM(null)}},`Close`),fmtAsMsg(m)));
let editor=f&&fmtAsH(X,{className:`space-y-3`},
fmtAsH(`p`,{className:`text-xs text-slate-500`},`Shown at /${f.slug}. Words in {{double braces}} are filled in from Company details. Have your lawyer check the wording, then publish.`),
fmtAsField(`Title`,fmtAsH(`input`,{className:fmtAsIn,value:f.title,onChange:e=>setF({...f,title:e.target.value})})),
fmtAsField(`Search engine description`,fmtAsH(`input`,{className:fmtAsIn,maxLength:300,value:f.meta_description||``,onChange:e=>setF({...f,meta_description:e.target.value})})),
fmtAsField(`Content`,fmtAsH(FmtLpEditor,{key:f.slug,value:f.body,onChange:b=>setF(o=>({...o,body:b})),tokens:dd&&dd.tokens})),
fmtAsH(`div`,{className:`flex flex-wrap items-center gap-2`},fmtAsH(J,{onClick:()=>save(!0)},`Publish`),fmtAsH(J,{variant:`secondary`,onClick:()=>save(!1)},`Save as draft`),
f.starter_body&&f.body!==f.starter_body&&fmtAsH(J,{variant:`secondary`,onClick:()=>confirm(`Replace the text in the editor with FyndMyTrip's original text? Nothing changes on the site until you publish.`)&&setF({...f,body:f.starter_body})},`Use original text`),
f.is_published&&fmtAsH(`a`,{href:`/${f.slug}`,target:`_blank`,rel:`noopener`,className:`text-sm text-brand-teal underline`},`Open page`),fmtAsMsg(m)),
fmtAsH(`div`,{className:`rounded-md border border-slate-200 p-4`},fmtAsH(`div`,{className:`mb-2 text-xs uppercase text-slate-400`},`Preview with company details`),fmtAsH(`div`,{className:`fmt-cms space-y-3 text-sm text-slate-700`,dangerouslySetInnerHTML:{__html:fmtLpFill(f.body,vals)}})));
return fmtAsH(`div`,{className:`grid gap-5 lg:grid-cols-4`},
fmtAsH(X,{className:`space-y-2`},fmtAsH(`h3`,{className:`text-base font-semibold text-brand-navy`},`Pages`),
fmtAsH(`button`,{type:`button`,onClick:()=>{dd&&setD({...dd.fields});setF(null);setM(null)},className:`block w-full rounded-md border px-3 py-2 text-left text-sm ${d?`border-brand-teal`:`border-slate-200`}`},`Company details`,fmtAsH(`span`,{className:`ml-2 text-xs ${miss.length?`text-amber-600`:`text-emerald-600`}`},miss.length?`${miss.length} to fill`:`Complete`)),
...pq.data.map(p=>fmtAsH(`button`,{key:p.slug,type:`button`,onClick:()=>{setF({...p});setD(null);setM(null)},className:`block w-full rounded-md border px-3 py-2 text-left text-sm ${f&&f.slug===p.slug?`border-brand-teal`:`border-slate-200`}`},p.title,fmtAsH(`span`,{className:`ml-2 text-xs ${p.is_published?`text-emerald-600`:`text-amber-600`}`},p.is_published?`Published`:`Not published`))),
fmtAsH(J,{variant:`secondary`,onClick:()=>{let s=prompt(`Page address (for example baggage-rules)`);s&&(setD(null),setM(null),setF({slug:s.toLowerCase().replace(/[^a-z0-9]+/g,`-`).replace(/^-|-$/g,``),title:``,body:``,is_published:!1}))}},`Add a page`)),
fmtAsH(`div`,{className:`fmt-lp-main`},details||editor||fmtAsH(X,{className:`space-y-2`},fmtAsH(`p`,{className:`text-sm text-slate-600`},`Pick a page to edit, or open Company details to fill in the address, CIN, GSTIN and grievance officer shown on every legal page.`),
miss.length>0&&fmtAsH(`p`,{className:`text-sm text-amber-700`},`Still to fill: ${miss.map(k=>dd.tokens[k]).join(`, `)}.`))))}
