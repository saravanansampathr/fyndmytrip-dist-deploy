/* fyndmytrip admin studio layer: Theme studio (preview every storefront
   template's whole journey on desktop and phone before choosing it) and the
   admin dashboard command center. Spliced into the compiled portal bundle by
   patch_admin_studio.py, after tools/ota-ui. Bundle names used:
   U = react/jsx-runtime, x = React, zi = useQuery, K = API client (axios),
   Xs = auth store selector, Mn = Link, fmtH = element helper (booking-ux). */

// ---- where the storefront (and its Theme studio) lives ----------------------
// Same deploy: the storefront is served at /store/ next to the portal. A
// different host can be set with window.FMT_STOREFRONT_URL.
function fmtStoreBase(){let b=window.FMT_STOREFRONT_URL||`/store/`;try{return new URL(b,location.origin).href.replace(/\/?$/,`/`)}catch(_){return`/store/`}}
function fmtStudioUrl(p){let q=new URLSearchParams();Object.entries(p||{}).forEach(([k,v])=>{v!=null&&v!==``&&q.set(k,v)});return fmtStoreBase()+`studio.html?`+q}

// ---- template picker: the Theme studio, embedded -----------------------------
// Replaces the old homepage-only thumbnails. The studio shows the full
// booking journey; "Use this template" there picks it here (the form still
// needs Save, as before).
function FmtStudioPicker({templates:e,selectedId:t,onSelect:n,fmtBrand:b}){
 let[viewing,setViewing]=(0,x.useState)(t??1),[full,setFull]=(0,x.useState)(!1),[q,setQ]=(0,x.useState)(``),ref=(0,x.useRef)(null);
 let origin=(0,x.useMemo)(()=>{try{return new URL(fmtStoreBase()).origin}catch(_){return location.origin}},[]);
 (0,x.useEffect)(()=>{function on(m){if(m.origin!==origin||!m.data||ref.current&&m.source!==ref.current.contentWindow)return;
  if(m.data.type===`fmt-studio-view`)setViewing(m.data.templateId);
  if(m.data.type===`fmt-studio-use`){let tpl=e.find(x=>x.id===m.data.templateId);tpl&&n(tpl)}
  if(m.data.type===`fmt-studio-focus`)setFull(!!m.data.on)}
  window.addEventListener(`message`,on);return()=>window.removeEventListener(`message`,on)},[e,n,origin]);
 (0,x.useEffect)(()=>{if(!full)return;let k=ev=>{ev.key===`Escape`&&setFull(!1)};window.addEventListener(`keydown`,k);document.body.style.overflow=`hidden`;return()=>{window.removeEventListener(`keydown`,k);document.body.style.overflow=``}},[full]);
 // Full screen = the overlay here + the studio's own full-screen layout (no list, frames as large as the window).
 (0,x.useEffect)(()=>{try{ref.current&&ref.current.contentWindow&&ref.current.contentWindow.postMessage({type:`fmt-studio-set-focus`,on:full},origin)}catch(_){}},[full,origin]);
 let first=(0,x.useRef)(t),list=e||[];
 let cur=list.find(x=>x.id===t),src=(0,x.useMemo)(()=>fmtStudioUrl({embed:1,selected:first.current||``,template:first.current||1,brand:b&&b.name?String(b.name).replace(/\s*\((master|default)\)\s*$/i,``):``,logo:b&&b.logo_url||``}),[b&&b.name,b&&b.logo_url]);
 // The live template is the one saved when the page opened; picking another
 // does not reload the preview (the studio keeps its page, device and full-screen state).
 // A gallery card's Preview shows that template in the studio, full screen.
 let show=id=>{setViewing(id);try{ref.current&&ref.current.contentWindow&&ref.current.contentWindow.postMessage({type:`fmt-studio-show`,templateId:id},origin)}catch(_){}setFull(!0)};
 let shown=list.filter(x=>!q||String(x.name||``).toLowerCase().includes(q.toLowerCase())||String(x.id)===q.trim());
 return fmtH(`div`,{className:`fmt-studio-pick`,"data-testid":`fmt-studio-picker`},
  fmtH(`div`,{className:`fmt-studio-bar`},
   fmtH(`div`,null,fmtH(`b`,null,cur?`Current: ${cur.name}`:`Current: Classic Navy (default)`,cur&&first.current!==t&&fmtH(`em`,{className:`fmt-unsaved`},`Chosen, not saved yet`)),fmtH(`span`,null,`Preview any template before it goes live: step through Home, Results, Fare details, Travellers, Payment and Confirmation on a laptop and a phone. Full screen shows it as large as your screen allows; use ← and → to move between templates. Nothing changes on the live site until you press Save.`)),
   fmtH(`div`,{className:`fmt-studio-acts`},
    fmtH(`a`,{href:`/theme-preview?template=${viewing}`,target:`_blank`,rel:`noreferrer`,className:`fmt-btn fmt-btn-ghost`},`Main-site homepage`),
    fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-primary`,onClick:()=>setFull(!0),"data-testid":`fmt-studio-full`},`Preview full screen`))),
  list.length>0&&fmtH(`div`,{className:`fmt-tpl-strip`},
   fmtH(`div`,{className:`fmt-tpl-head`},fmtH(`b`,null,`${list.length} templates`),fmtH(`input`,{type:`search`,value:q,placeholder:`Find a template`,"aria-label":`Find a template`,onChange:ev=>setQ(ev.target.value)})),
   fmtH(`div`,{className:`fmt-tpl-row`,role:`list`},shown.map(tp=>fmtH(`div`,{key:tp.id,role:`listitem`,className:`fmt-tpl-card`+(tp.id===t?` on`:``)+(tp.id===viewing?` vw`:``)},
    fmtH(`i`,{"aria-hidden":!0,style:tp.accent_color?{background:`linear-gradient(135deg,${tp.accent_color},#fff)`,color:`#fff`}:null},String(tp.name||`T`).slice(0,1)),
    fmtH(`b`,null,tp.name||`Template ${tp.id}`),tp.id===t&&fmtH(`em`,null,`Selected`),
    fmtH(`div`,null,fmtH(`button`,{type:`button`,onClick:()=>show(tp.id),"data-testid":`fmt-tpl-preview-${tp.id}`},`Preview`),tp.id!==t&&fmtH(`button`,{type:`button`,className:`use`,onClick:()=>n(tp)},`Choose`)))))),
  fmtH(`div`,{className:full?`fmt-studio-frame full`:`fmt-studio-frame`},
   // Same children in both states (Close is only hidden), so opening full
   // screen never remounts, and so reloads, the iframe.
   fmtH(`iframe`,{ref,src,title:`Theme studio`,className:`fmt-studio-iframe`,"data-testid":`fmt-studio-frame`}),
   fmtH(`button`,{type:`button`,className:`fmt-studio-close`,hidden:!full,onClick:()=>setFull(!1),"aria-label":`Close full screen`},`Close`)))}

// ---- standalone page: /theme-studio ------------------------------------------
function FmtThemeStudioPage(){
 let u=Xs(e=>e.auth.user);
 return fmtH(`div`,{className:`fmt-studio-page`},
  fmtH(`div`,{className:`fmt-page-head`},fmtH(`div`,null,fmtH(`h1`,null,`Theme studio`),fmtH(`p`,null,`Every storefront template, page by page, on a laptop and a phone. Choose one for a partner under Tenants › White-label settings.`)),
   fmtH(`a`,{href:fmtStudioUrl({}),target:`_blank`,rel:`noreferrer`,className:`fmt-btn fmt-btn-ghost`},`Open in a new tab`)),
  fmtH(`div`,{className:`fmt-studio-frame tall`},fmtH(`iframe`,{src:fmtStudioUrl({embed:1}),title:`Theme studio`,className:`fmt-studio-iframe`,"data-testid":`fmt-studio-frame`})),
  u&&u.role===`partner_admin`&&fmtH(`p`,{className:`fmt-muted`},`Your own storefront template is set in White-label settings.`))}

// ---- dashboard command center -----------------------------------------------
var FMT_MODS={flight:[`Flights`,`#2563eb`],hotel:[`Hotels`,`#0d9488`],bus:[`Buses`,`#d97706`],cab:[`Cabs`,`#7c3aed`],holiday:[`Holidays`,`#db2777`],cruise:[`Cruises`,`#0891b2`],activity:[`Activities`,`#65a30d`],insurance:[`Insurance`,`#475569`],visa:[`Visa`,`#9333ea`]};
var FMT_RANGES=[[`today`,`Today`,0],[`7d`,`7 days`,6],[`month`,`This month`,null]];
function fmtIsoDay(d){return d.getFullYear()+`-`+String(d.getMonth()+1).padStart(2,`0`)+`-`+String(d.getDate()).padStart(2,`0`)}
function fmtRange(k){let to=new Date(),from=new Date();let r=FMT_RANGES.find(x=>x[0]===k);r&&r[2]!=null?from.setDate(from.getDate()-r[2]):from.setDate(1);return{from:fmtIsoDay(from),to:fmtIsoDay(to)}}
function fmtInr(v,compact){let n=Number(v)||0;if(compact&&n>=1e5)return`₹`+(n>=1e7?(n/1e7).toFixed(2)+` Cr`:(n/1e5).toFixed(2)+` L`);return`₹`+Math.round(n).toLocaleString(`en-IN`)}
function FmtCommandCenter({user:u}){
 let[range,setRange]=(0,x.useState)(`month`),r=fmtRange(range);
 let sum=zi({queryKey:[`fmt-cc-summary`,r.from,r.to],queryFn:async()=>(await K.get(`/reports/summary`,{params:r})).data.data,refetchInterval:6e4});
 let wal=zi({queryKey:[`wallet`,`fmt-cc`],queryFn:async()=>(await K.get(`/wallet`)).data.data}),tix=zi({queryKey:[`fmt-cc-tickets`],queryFn:async()=>(await K.get(`/support-tickets`,{params:{status:`open`}})).data,retry:!1});
 let d=sum.data,t=d&&d.totals||{},held=(d&&d.by_status||[]).find(s=>s.status===`held`),mods=(d&&d.by_module||[]).filter(m=>Number(m.total_amount)>0).sort((a,b)=>b.total_amount-a.total_amount),tot=mods.reduce((a,m)=>a+Number(m.total_amount),0);
 let hour=new Date().getHours(),greet=hour<12?`Good morning`:hour<17?`Good afternoon`:`Good evening`;
 let platform=d&&d.scope&&d.scope.is_platform_wide;
 let kpi=(label,val,sub,test)=>fmtH(`div`,{className:`fmt-kpi`,"data-testid":test},fmtH(`span`,null,label),fmtH(`b`,null,sum.isLoading?`…`:val),sub&&fmtH(`small`,null,sub));
 let tCount=tix.data&&tix.data.meta?tix.data.meta.total:tix.data&&tix.data.data?tix.data.data.length:null;
 let acts=[[`/flights`,`New booking`,`Search and book for a customer`],[`/reports`,`Bookings & reports`,`Every booking, refunds, exports`],[`/markup-rules`,`Margins`,`Markup rules by service`],[`/commission-rules`,`Commissions`,`What partners earn`],[`/tenants`,`Partners`,`White-label, agents, API`],[`/analytics`,`Analytics`,`Sales, funnel, map, forecasts`],[`/bookings-desk`,`Bookings desk`,`Search, filter, act on bookings`],[`/group-desk`,`Group desk`,`Group requests for every service`],[`/ai-automation`,`AI & automation`,`Auto-ticketing, rules, ask your data`],[`/holiday-pricing`,`Holiday & group pricing`,`Seasonal, month-wise and group prices`],[`/theme-studio`,`Theme studio`,`Preview storefront templates`],[`/partner-finance`,`Partner finance`,`Balances and invoices`],[`/support-tickets`,`Support`,`Customer and partner tickets`]].filter(a=>(a[0]!==`/ai-automation`||[`super_admin`,`staff`].includes(u.role))&&(u.role!==`agent`||[`/flights`,`/reports`,`/support-tickets`,`/analytics`,`/bookings-desk`,`/group-desk`,`/holiday-pricing`].includes(a[0])));
 return fmtH(`section`,{className:`fmt-cc`,"data-testid":`fmt-command-center`},
  fmtH(`div`,{className:`fmt-cc-head`},
   fmtH(`div`,null,fmtH(`p`,{className:`fmt-cc-date`},new Date().toLocaleDateString(`en-IN`,{weekday:`long`,day:`numeric`,month:`long`})),fmtH(`h1`,null,`${greet}, ${String(u.name||``).split(` `)[0]}`),fmtH(`p`,{className:`fmt-muted`},platform?`Here is how the whole platform is doing.`:`Here is how your business is doing.`)),
   fmtH(`div`,{className:`fmt-seg`,role:`radiogroup`,"aria-label":`Period`},FMT_RANGES.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,role:`radio`,"aria-checked":range===k,onClick:()=>setRange(k)},l)))),
  fmtH(`div`,{className:`fmt-kpis`},
   kpi(`Bookings`,String(t.bookings_count??0),held&&held.count?`${held.count} on hold`:`All confirmed`,`fmt-kpi-bookings`),
   kpi(`Gross sales`,fmtInr(t.total_amount,!0),t.avg_booking_value?`Avg ${fmtInr(t.avg_booking_value)} per booking`:null,`fmt-kpi-sales`),
   kpi(`Net profit`,fmtInr(t.net_profit_amount,!0),t.profit_margin_pct?`${Number(t.profit_margin_pct).toFixed(1)}% margin`:null,`fmt-kpi-profit`),
   kpi(`Wallet`,wal.isLoading?`…`:fmtInr(wal.data&&wal.data.balance),`Available balance`,`fmt-kpi-wallet`)),
  fmtH(`div`,{className:`fmt-mix`},
   fmtH(`div`,{className:`fmt-mix-head`},fmtH(`h2`,null,`Sales by service`),fmtH(`span`,{className:`fmt-muted`},tot?fmtInr(tot):``)),
   tot?fmtH(`div`,null,
    fmtH(`div`,{className:`fmt-mix-bar`,role:`img`,"aria-label":mods.map(m=>`${(FMT_MODS[m.module]||[m.module])[0]} ${Math.round(m.total_amount/tot*100)}%`).join(`, `)},mods.map(m=>fmtH(`i`,{key:m.module,style:{width:Math.max(1.5,m.total_amount/tot*100)+`%`,background:(FMT_MODS[m.module]||[0,`#64748b`])[1]}}))),
    fmtH(`ul`,{className:`fmt-mix-legend`},mods.map(m=>fmtH(`li`,{key:m.module},fmtH(`i`,{style:{background:(FMT_MODS[m.module]||[0,`#64748b`])[1]}}),fmtH(`span`,null,(FMT_MODS[m.module]||[m.module])[0]),fmtH(`b`,null,fmtInr(m.total_amount,!0)),fmtH(`small`,null,`${m.count} booking${m.count==1?``:`s`}`)))))
   :fmtH(`p`,{className:`fmt-muted`},sum.isLoading?`Loading…`:`No bookings in this period yet. Start one from New booking.`)),
  fmtH(`div`,{className:`fmt-cc-grid`},
   fmtH(`div`,{className:`fmt-panel`},fmtH(`h2`,null,`Needs attention`),
    fmtH(`ul`,{className:`fmt-todo`},
     fmtH(`li`,null,fmtH(Mn,{to:`/reports`},fmtH(`b`,null,held?held.count:0),fmtH(`span`,null,`Bookings on hold, waiting for payment`))),
     tCount!=null&&fmtH(`li`,null,fmtH(Mn,{to:`/support-tickets`},fmtH(`b`,null,tCount),fmtH(`span`,null,`Open support tickets`))),
     fmtH(`li`,null,fmtH(Mn,{to:`/reports`},fmtH(`b`,null,((d&&d.by_status||[]).find(s=>s.status===`refunded`)||{}).count||0),fmtH(`span`,null,`Refunds this period`))))),
   d&&(d.top_tenants||[]).length>0&&fmtH(`div`,{className:`fmt-panel`},fmtH(`h2`,null,platform?`Top partners`:`Top accounts`),
    fmtH(`ol`,{className:`fmt-top`},(d.top_tenants||[]).slice(0,5).map(p=>{let mx=Number(d.top_tenants[0].total_amount)||1;return fmtH(`li`,{key:p.tenant_id},fmtH(`span`,null,p.tenant_name),fmtH(`b`,null,fmtInr(p.total_amount,!0)),fmtH(`i`,{style:{width:Math.max(4,p.total_amount/mx*100)+`%`}}))})))),
  fmtH(`nav`,{className:`fmt-acts`,"aria-label":`Shortcuts`},acts.map(([to,l,h])=>fmtH(Mn,{key:to,to,className:`fmt-act`},fmtH(`b`,null,l),fmtH(`small`,null,h)))))}
