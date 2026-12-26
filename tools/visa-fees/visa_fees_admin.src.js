/* fyndmytrip visa fees by country (Dec 23, 2026). CRM page where the visa team keeps the embassy's
   own visa fee per destination, for Indian passport holders. The website shows every visa as
   visa fee + FyndMyTrip charge + GST; a country marked "Not confirmed" keeps showing
   "plus the embassy visa fee". Rows first came from official embassy and government sites. */
function FmtVisaFeesPage(){
 let[rows,setRows]=(0,x.useState)(null),[msg,setMsg]=(0,x.useState)(null),[q2,setQ2]=(0,x.useState)(``),[st,setSt]=(0,x.useState)(`all`),[edit,setEdit]=(0,x.useState)({}),[busy,setBusy]=(0,x.useState)(``);
 let load=()=>K.get(`/admin/visa-country-fees`).then(r=>setRows(r.data?.data||[])).catch(e=>setMsg({ok:!1,text:q(e)}));
 (0,x.useEffect)(()=>{load()},[]);
 let name=cc=>{let p=typeof FMT_VISA_PLACES!==`undefined`&&FMT_VISA_PLACES.find(v=>v.cc===cc);return p?p.short.replace(/ \(.*/,``):cc};
 let nq=q2.trim().toLowerCase(),list=(rows||[]).filter(r=>(st===`all`||r.status===st)&&(!nq||`${r.country_code} ${name(r.country_code)}`.toLowerCase().includes(nq)));
 let val=(r,k)=>edit[r.country_code]&&k in edit[r.country_code]?edit[r.country_code][k]:(r[k]??``);
 let set=(cc,k,v)=>setEdit(o=>({...o,[cc]:{...(o[cc]||{}),[k]:v}}));
 async function save(r){let cc=r.country_code,e=edit[cc]||{},body={status:val(r,`status`),fee_inr:val(r,`fee_inr`)===``?null:Number(val(r,`fee_inr`)),visa_label:val(r,`visa_label`)||null,fee_amount:val(r,`fee_amount`)===``?null:Number(val(r,`fee_amount`)),fee_currency:val(r,`fee_currency`)||null,source_url:val(r,`source_url`)||null,notes:val(r,`notes`)||null};
  setBusy(cc);setMsg(null);
  try{let{data:d}=await K.put(`/admin/visa-country-fees/${cc}`,body);setRows(rs=>rs.map(x2=>x2.country_code===cc?d.data:x2));setEdit(o=>{let n={...o};delete n[cc];return n});setMsg({ok:!0,text:`${name(cc)} saved. The website shows it within a minute.`})}
  catch(err){setMsg({ok:!1,text:q(err)})}finally{setBusy(``)}}
 let n={fee:0,free:0,unconfirmed:0};(rows||[]).forEach(r=>{n[r.status]=(n[r.status]||0)+1});
 let inp=`rounded-md border border-slate-300 px-2 py-1 text-sm`;
 return fmtH(`div`,{className:`space-y-4`,"data-testid":`visa-fees-page`},
  fmtH(`div`,{},fmtH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Visa fees by country`),
   fmtH(`p`,{className:`mt-1 text-sm text-slate-600`},`The embassy's own visa fee for Indian passport holders. The website adds the FyndMyTrip charge and GST on that charge, and shows all three. Countries marked Not confirmed show "plus the embassy visa fee" until you enter the fee.`)),
  rows&&fmtH(`p`,{className:`text-sm text-slate-700`},`${n.fee} with an official fee · ${n.free} with no visa fee · ${n.unconfirmed} not confirmed`),
  fmtH(`div`,{className:`flex flex-wrap gap-2`},
   fmtH(`input`,{className:inp,placeholder:`Search country`,value:q2,onChange:e=>setQ2(e.target.value),"aria-label":`Search country`}),
   fmtH(`select`,{className:inp,value:st,onChange:e=>setSt(e.target.value),"aria-label":`Status`},[[`all`,`All countries`],[`fee`,`Official fee`],[`free`,`No visa fee`],[`unconfirmed`,`Not confirmed`]].map(([v,l])=>fmtH(`option`,{key:v,value:v},l)))),
  msg&&fmtH(`p`,{className:`rounded-md px-3 py-2 text-sm ${msg.ok?`bg-emerald-50 text-emerald-800`:`bg-red-50 text-red-700`}`,role:`status`},msg.text),
  !rows?fmtH(`p`,{className:`text-sm text-slate-500`},`Loading…`):
  fmtH(`div`,{className:`overflow-x-auto rounded-lg border border-slate-200 bg-white`},fmtH(`table`,{className:`min-w-full text-sm`},
   fmtH(`thead`,{className:`bg-slate-50 text-left text-xs uppercase text-slate-500`},fmtH(`tr`,{},[`Country`,`Status`,`Visa fee (₹)`,`Embassy currency`,`Visa`,`Source`,`Checked`,``].map(h=>fmtH(`th`,{key:h,className:`px-3 py-2`},h)))),
   fmtH(`tbody`,{},list.map(r=>{let cc=r.country_code,dirty=!!edit[cc];return fmtH(`tr`,{key:cc,className:`border-t border-slate-100 align-top`,"data-cc":cc},
    fmtH(`td`,{className:`px-3 py-2 font-medium text-slate-800`},name(cc),fmtH(`div`,{className:`text-xs text-slate-400`},cc)),
    fmtH(`td`,{className:`px-3 py-2`},fmtH(`select`,{className:inp,value:val(r,`status`),onChange:e=>set(cc,`status`,e.target.value)},[[`fee`,`Official fee`],[`free`,`No visa fee`],[`unconfirmed`,`Not confirmed`]].map(([v,l])=>fmtH(`option`,{key:v,value:v},l)))),
    fmtH(`td`,{className:`px-3 py-2`},fmtH(`input`,{className:`${inp} w-28`,type:`number`,min:0,step:`1`,value:val(r,`fee_inr`),disabled:val(r,`status`)!==`fee`,onChange:e=>set(cc,`fee_inr`,e.target.value),"aria-label":`Visa fee in rupees for ${name(cc)}`})),
    fmtH(`td`,{className:`px-3 py-2 whitespace-nowrap`},fmtH(`input`,{className:`${inp} w-24`,type:`number`,min:0,step:`any`,value:val(r,`fee_amount`),onChange:e=>set(cc,`fee_amount`,e.target.value),"aria-label":`Fee in embassy currency`}),` `,fmtH(`input`,{className:`${inp} w-16 uppercase`,maxLength:3,value:val(r,`fee_currency`),onChange:e=>set(cc,`fee_currency`,e.target.value),"aria-label":`Currency`})),
    fmtH(`td`,{className:`px-3 py-2`},fmtH(`input`,{className:`${inp} w-56`,value:val(r,`visa_label`),onChange:e=>set(cc,`visa_label`,e.target.value),"aria-label":`Which visa`})),
    fmtH(`td`,{className:`px-3 py-2`},fmtH(`input`,{className:`${inp} w-56`,type:`url`,placeholder:`https://`,value:val(r,`source_url`),onChange:e=>set(cc,`source_url`,e.target.value),"aria-label":`Official source page`}),
     r.source_url&&fmtH(`a`,{href:r.source_url,target:`_blank`,rel:`noopener noreferrer`,className:`ml-1 text-xs text-brand-teal underline`},`Open`),
     r.notes&&fmtH(`div`,{className:`mt-1 max-w-xs text-xs text-slate-500`},r.notes)),
    fmtH(`td`,{className:`px-3 py-2 whitespace-nowrap text-xs text-slate-500`},r.checked_on||`–`,r.updated_by?fmtH(`div`,{},`edited in CRM`):null),
    fmtH(`td`,{className:`px-3 py-2`},fmtH(J,{size:`sm`,disabled:!dirty||busy===cc,onClick:()=>save(r)},busy===cc?`Saving…`:`Save`)))})))))}
