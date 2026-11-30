/* ===== Supplier routing (spliced into the portal bundle by patch_supplier_routing.py) ===== */
var fmtSrStatus={live:[`Live`,`bg-emerald-100 text-emerald-800 border-emerald-300`],not_connected:[`Not connected`,`bg-slate-100 text-slate-600 border-slate-300`],waiting_for_api:[`Waiting for API docs`,`bg-amber-50 text-amber-800 border-amber-300`]};
function fmtSrBadge(st){let s=fmtSrStatus[st]||fmtSrStatus.not_connected;return fmtAsH(`span`,{className:`inline-block rounded-full border px-2 py-0.5 text-xs font-medium ${s[1]}`,"data-status":st},s[0])}
function fmtSrList(v){return(v||[]).join(`, `)}
function fmtSrParse(t){return String(t||``).split(/[,\s]+/).map(s=>s.trim()).filter(Boolean)}
function fmtSrStat(label,value){return fmtAsH(`div`,{style:{minWidth:`6.5rem`}},fmtAsH(`p`,{className:`text-xs text-slate-400`},label),fmtAsH(`p`,{className:`text-sm font-semibold text-slate-700`},value))}
function fmtSrEditable(mod){return{mode:mod.mode,merge_duplicates:!!mod.merge_duplicates,fallback_enabled:!!mod.fallback_enabled,max_fallback_increase_pct:Number(mod.max_fallback_increase_pct||0),suppliers:mod.suppliers.map(s=>({code:s.code,is_enabled:!!s.is_enabled,priority:s.priority,include:fmtSrList(s.include_carriers),exclude:fmtSrList(s.exclude_carriers)}))}}
function FmtSupplierRoutingModule({mod,modes,onSaved}){
let[ed,setEd]=(0,x.useState)(()=>fmtSrEditable(mod)),[m,setM]=(0,x.useState)(null);
(0,x.useEffect)(()=>{setEd(fmtSrEditable(mod))},[mod.module,mod.mode,mod.suppliers.map(s=>s.code+s.is_enabled+s.priority).join()]);
let isFlight=mod.module===`flight`,byCode=Object.fromEntries(mod.suppliers.map(s=>[s.code,s]));
let setS=(code,k,v)=>setEd(e=>({...e,suppliers:e.suppliers.map(s=>s.code===code?{...s,[k]:v}:s)}));
let move=(code,d)=>setEd(e=>{let l=[...e.suppliers].sort((a,b)=>a.priority-b.priority),i=l.findIndex(s=>s.code===code),j=i+d;if(j<0||j>=l.length)return e;[l[i],l[j]]=[l[j],l[i]];return{...e,suppliers:l.map((s,k)=>({...s,priority:k+1}))}});
let save=fmtP2Save(async()=>{await K.put(`/admin/supplier-routing/${mod.module}`,{mode:ed.mode,merge_duplicates:ed.merge_duplicates,fallback_enabled:ed.fallback_enabled,max_fallback_increase_pct:Number(ed.max_fallback_increase_pct||0),suppliers:ed.suppliers.map(s=>({code:s.code,is_enabled:s.is_enabled,priority:Number(s.priority)||1,include_carriers:isFlight?fmtSrParse(s.include):[],exclude_carriers:isFlight?fmtSrParse(s.exclude):[]}))});onSaved&&await onSaved()},setM,`${mod.label} routing saved. It applies to the next search.`);
let reset=fmtP2Save(async()=>{if(!confirm(`Remove your own ${mod.label.toLowerCase()} routing? The routing of the account above (or the default: lowest price across every connected supplier) applies again.`))throw Error(`Not changed.`);await K.delete(`/admin/supplier-routing/${mod.module}`);onSaved&&await onSaved()},setM,`Back to the default routing.`);
let rows=[...ed.suppliers].sort((a,b)=>(byCode[a.code]?.status===`live`?0:1)-(byCode[b.code]?.status===`live`?0:1)||a.priority-b.priority);
return fmtP2Card(
fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtP2Title(`${mod.label}: how suppliers are used`),mod.inherited?fmtAsH(`span`,{className:`rounded bg-sky-50 px-2 py-1 text-xs text-sky-800`},`Following the account above until you save your own`):mod.is_default?fmtAsH(`span`,{className:`rounded bg-slate-100 px-2 py-1 text-xs text-slate-600`},`Default settings`):null),
fmtAsH(`div`,{className:`grid gap-2 md:grid-cols-3`,"data-testid":`sr-modes`},...modes.map(o=>fmtAsH(`label`,{key:o.value,className:`flex cursor-pointer gap-2 rounded-lg border p-3 text-sm ${ed.mode===o.value?`border-brand-teal bg-teal-50`:`border-slate-200`}`},fmtAsH(`input`,{type:`radio`,name:`sr-mode-${mod.module}`,value:o.value,checked:ed.mode===o.value,onChange:()=>setEd(e=>({...e,mode:o.value})),className:`mt-1`}),fmtAsH(`span`,{},fmtAsH(`span`,{className:`block font-semibold`},o.label),fmtAsH(`span`,{className:`block text-xs text-slate-600`},o.help))))),
fmtAsH(`div`,{className:`flex flex-wrap items-center gap-x-6 gap-y-2 text-sm`},
fmtAsH(`label`,{className:`flex items-center gap-2`},fmtAsH(`input`,{type:`checkbox`,checked:ed.merge_duplicates,onChange:e=>setEd(p=>({...p,merge_duplicates:e.target.checked})),"data-testid":`sr-merge`}),`List the same ${isFlight?`flight`:`product`} once (remove duplicates)`),
fmtAsH(`label`,{className:`flex items-center gap-2`},fmtAsH(`input`,{type:`checkbox`,checked:ed.fallback_enabled,onChange:e=>setEd(p=>({...p,fallback_enabled:e.target.checked}))}),`If the supplier cannot book it, use the next one`),
fmtAsH(`label`,{className:`flex items-center gap-2`},`Next supplier may cost up to`,fmtAsH(`input`,{type:`number`,min:0,max:50,step:`0.5`,className:fmtAsIn,style:{width:`5rem`},value:ed.max_fallback_increase_pct,onChange:e=>setEd(p=>({...p,max_fallback_increase_pct:e.target.value})),disabled:!ed.fallback_enabled}),`% more`)),
fmtP2Note(`Customers see one listing per ${isFlight?`flight`:`product`} with the lowest price (after your margin), and the booking goes to that supplier. They never see supplier names. A hold that fails later only moves to a supplier that is not dearer.`),
fmtAsH(`div`,{className:`space-y-2`,"data-testid":`sr-suppliers`},...rows.map((s,i)=>{let info=byCode[s.code]||{},st=info.stats||{};return fmtAsH(`div`,{key:s.code,"data-sr-supplier":s.code,className:`rounded-lg border p-3 ${s.is_enabled&&info.status===`live`?`border-slate-200 bg-white`:`border-dashed border-slate-200 bg-slate-50`}`},
fmtAsH(`div`,{className:`flex flex-wrap items-center gap-3`},
fmtAsH(`label`,{className:`flex items-center gap-2`},fmtAsH(`input`,{type:`checkbox`,checked:s.is_enabled,onChange:e=>setS(s.code,`is_enabled`,e.target.checked),"aria-label":`Use ${info.name} for ${mod.label}`,"data-testid":`sr-on-${s.code}`}),fmtAsH(`span`,{className:`font-semibold text-slate-800`},info.name||s.code)),
fmtSrBadge(info.status),
fmtAsH(`span`,{className:`ml-auto flex items-center gap-1 text-xs text-slate-500`},`Priority`,fmtAsH(`input`,{type:`number`,min:1,max:99,className:fmtAsIn,style:{width:`4.5rem`,paddingTop:`.25rem`,paddingBottom:`.25rem`},value:s.priority,onChange:e=>setS(s.code,`priority`,e.target.value),"aria-label":`Priority of ${info.name}`}),fmtAsH(`button`,{type:`button`,className:`rounded border px-2 py-1 hover:bg-slate-100`,onClick:()=>move(s.code,-1),"aria-label":`Move ${info.name} up`},`▲`),fmtAsH(`button`,{type:`button`,className:`rounded border px-2 py-1 hover:bg-slate-100`,onClick:()=>move(s.code,1),"aria-label":`Move ${info.name} down`},`▼`))),
info.status===`waiting_for_api`&&fmtP2Note(`Credentials can be saved in Supplier connections now; it starts giving prices once its API integration is built from the supplier's documentation.`),
info.status===`not_connected`&&fmtP2Note(`Connect it in Supplier connections (API key) to use it.`),
isFlight&&fmtAsH(`div`,{className:`mt-2 grid gap-2 sm:grid-cols-2`},
fmtAsField(`Only these airlines (codes, e.g. 6E, AI; empty = all)`,fmtAsH(`input`,{className:fmtAsIn,value:s.include,placeholder:`All airlines`,onChange:e=>setS(s.code,`include`,e.target.value),"data-testid":`sr-include-${s.code}`})),
fmtAsField(`Never these airlines`,fmtAsH(`input`,{className:fmtAsIn,value:s.exclude,placeholder:`None`,onChange:e=>setS(s.code,`exclude`,e.target.value)}))),
fmtAsH(`div`,{className:`mt-2 flex flex-wrap gap-x-6 gap-y-1 border-t border-slate-100 pt-2`},
fmtSrStat(`Searches`,st.searches||0),fmtSrStat(`Results`,st.offers||0),fmtSrStat(`Avg reply`,st.avg_ms!=null?`${st.avg_ms} ms`:`–`),fmtSrStat(`Errors`,st.errors||0),
fmtSrStat(`Cheapest`,st.compared?`${st.wins} of ${st.compared} (${st.win_rate}%)`:`–`),fmtSrStat(`Saved customers`,fmtAsMoney(st.savings_total||0))))})),
fmtP2Row(fmtAsH(J,{onClick:save,"data-testid":`sr-save`},`Save ${mod.label.toLowerCase()} routing`),!mod.inherited&&!mod.is_default&&fmtAsH(J,{variant:`secondary`,onClick:reset},`Use default`),fmtAsMsg(m)))}
function FmtSupplierCompare({modules}){
let[f,setF]=(0,x.useState)({module:`flight`,origin:`DEL`,destination:`BOM`,date:new Date(Date.now()+864e6).toISOString().slice(0,10),return_date:``}),[r,setR]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
let set=(k,v)=>setF(p=>({...p,[k]:v}));let hotel=f.module===`hotel`;
async function run(){setM(null);setBusy(!0);try{let p={...f};if(!p.return_date)delete p.return_date;if(hotel)delete p.destination;setR((await K.post(`/admin/supplier-routing/compare`,p)).data.data)}catch(e){setM({ok:!1,text:q(e)})}finally{setBusy(!1)}}
let codes=r?r.summary.map(s=>s.supplier_code):[];
return fmtP2Card(fmtP2Title(`Live price comparison`),fmtP2Note(`Ask every supplier switched on for one search and see each supplier's customer price (after margin) side by side.`),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-6`},
fmtAsField(`Service`,fmtP2Sel(f.module,v=>set(`module`,v),modules.map(mm=>[mm.module,mm.label]))),
fmtAsField(hotel?`City`:`From`,fmtAsH(`input`,{className:fmtAsIn,value:f.origin,onChange:e=>set(`origin`,e.target.value),"data-testid":`sr-cmp-origin`})),
!hotel&&fmtAsField(`To`,fmtAsH(`input`,{className:fmtAsIn,value:f.destination,onChange:e=>set(`destination`,e.target.value)})),
fmtAsField(hotel?`Check-in`:`Date`,fmtAsH(`input`,{type:`date`,className:fmtAsIn,value:f.date,onChange:e=>set(`date`,e.target.value)})),
hotel&&fmtAsField(`Check-out`,fmtAsH(`input`,{type:`date`,className:fmtAsIn,value:f.return_date,onChange:e=>set(`return_date`,e.target.value)})),
fmtAsH(`div`,{className:`flex items-end`},fmtAsH(J,{onClick:run,disabled:busy,"data-testid":`sr-compare`},busy?`Comparing…`:`Compare prices`))),
fmtAsMsg(m),
r&&fmtAsH(`div`,{className:`space-y-3`,"data-testid":`sr-compare-result`},
fmtAsH(`p`,{className:`text-sm text-slate-600`},`${r.products} ${r.module===`flight`?`flights`:`products`} found, ${r.shared_products} sold by more than one supplier.`),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},...r.summary.map(s=>fmtAcTile(s.supplier_name,`${s.cheapest} cheapest`,`${s.products} results · ${s.shared} shared · ${s.only_here} only here`))),
fmtAsH(`div`,{className:`overflow-x-auto`},fmtAsH(`table`,{className:`min-w-full text-sm`},
fmtAsH(`thead`,{},fmtAsH(`tr`,{className:`border-b text-left text-xs text-slate-500`},fmtAsH(`th`,{className:`py-2 pr-3`},r.module===`flight`?`Flight`:`Product`),...codes.map(c=>fmtAsH(`th`,{key:c,className:`py-2 pr-3 text-right`},(r.summary.find(s=>s.supplier_code===c)||{}).supplier_name||c)),fmtAsH(`th`,{className:`py-2 text-right`},`Saving`))),
fmtAsH(`tbody`,{},...r.groups.map((g,i)=>fmtAsH(`tr`,{key:i,className:`border-b border-slate-100`},fmtAsH(`td`,{className:`py-2 pr-3`},g.label),...codes.map(c=>{let s=g.suppliers.find(x=>x.supplier_code===c);return fmtAsH(`td`,{key:c,className:`py-2 pr-3 text-right whitespace-nowrap ${s&&c===g.cheapest_supplier&&g.suppliers.length>1?`font-bold text-emerald-700`:``}`},s?fmtAsMoney(s.gross_amount):`–`,s&&c===g.selected_supplier&&g.suppliers.length>1?fmtAsH(`span`,{className:`ml-1 rounded bg-teal-100 px-1 text-xs text-teal-800`},`listed`):null)}),fmtAsH(`td`,{className:`py-2 text-right whitespace-nowrap`},g.saving!=null?fmtAsMoney(g.saving):`–`))))))))}
function FmtSupplierRoutingPage(){
kY(`Supplier routing`);
let[mod,setMod]=(0,x.useState)(`flight`),[days,setDays]=(0,x.useState)(30);
let lq=zi({queryKey:[`fmt-supplier-routing`,days],queryFn:async()=>(await K.get(`/admin/supplier-routing`,{params:{days}})).data.data});
let d=lq.data,cur=d?.modules?.find(m=>m.module===mod);
let live=m=>m.suppliers.filter(s=>s.status===`live`&&s.is_enabled).length;
return fmtAsH(`div`,{className:`mx-auto max-w-7xl space-y-5`,"data-testid":`supplier-routing-page`},
fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Supplier routing`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Choose which supplier serves each service (for example Akbar for flights, OYO for hotels) or use them all. When two suppliers sell the same flight or hotel, customers see it once at the lowest price and the booking goes to that supplier.`)),
!d?fmtAsH(`p`,{className:`text-sm text-slate-500`},lq.error?q(lq.error):`Loading…`):fmtAsH(`div`,{className:`space-y-5`},
fmtAsH(`div`,{className:`flex flex-wrap gap-2`,role:`tablist`},...d.modules.map(m=>fmtAsH(`button`,{key:m.module,type:`button`,role:`tab`,"aria-selected":m.module===mod,onClick:()=>setMod(m.module),"data-testid":`sr-tab-${m.module}`,className:`rounded-full border px-3 py-1.5 text-sm ${m.module===mod?`border-brand-navy bg-brand-navy text-white`:`border-slate-300 bg-white text-slate-700 hover:bg-slate-50`}`},`${m.label} · ${live(m)} live`))),
cur&&(0,U.jsx)(FmtSupplierRoutingModule,{mod:cur,modes:d.modes,onSaved:()=>lq.refetch()},cur.module),
fmtP2Card(fmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtP2Title(`Recommendations`),fmtAcSel(String(days),v=>setDays(Number(v)),[[`7`,`Last 7 days`],[`30`,`Last 30 days`],[`90`,`Last 90 days`]],`10rem`)),
d.recommendations.length?fmtAsH(`ul`,{className:`space-y-2`,"data-testid":`sr-recommendations`},...d.recommendations.map((r,i)=>fmtAsH(`li`,{key:i,className:`rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm`},fmtAsH(`p`,{className:`font-medium text-emerald-900`},r.text),fmtAsH(`p`,{className:`text-xs text-emerald-800`},`${r.module_label}${r.carrier?` · ${r.carrier}`:``} · average saving ${fmtAsMoney(r.avg_saving)} when cheapest`+(r.others.length?` · others: `+r.others.map(o=>`${o.supplier_name} ${o.wins} of ${o.compared}`).join(`, `):``))))):fmtP2Note(`Recommendations appear once two or more suppliers have offered the same flights or hotels in at least 5 searches.`)),
(0,U.jsx)(FmtSupplierCompare,{modules:d.modules}),
fmtP2Card(fmtP2Title(`Bookings by supplier (last ${d.days} days)`),fmtP2Table(d.bookings,[[r=>fmtAsSvc[r.module]||r.module,`Service`],[`supplier_name`,`Supplier`],[`bookings`,`Bookings`],[`compared`,`Price compared`],[`fallbacks`,`Moved to next supplier`],[r=>fmtAsMoney(r.sales),`Sales`]]))))}
