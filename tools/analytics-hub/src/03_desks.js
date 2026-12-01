
// ---- /bookings-desk: every booking, every service -------------------------------
var FA_BK_COLS=[[`code`,`Booking`],[`service`,`Service`],[`customer`,`Customer`],[`travel`,`Travel date`],[`account`,`Account`],[`by`,`Booked by`],[`supplier`,`Supplier`],[`status`,`Status`],[`amount`,`Amount`],[`created`,`Booked on`]];
function faColsSaved(){try{let v=JSON.parse(localStorage.getItem(`fa.bk.cols`)||`null`);return Array.isArray(v)?v:FA_BK_COLS.map(c=>c[0])}catch(_){return FA_BK_COLS.map(c=>c[0])}}
function FaBookingsDesk(){
 kY(`Bookings desk`);
 let init=faQS(),[f,setF]=(0,x.useState)({range:init.range||`last_30`,from:init.from||``,to:init.to||``,module:init.module||``,status:init.status||``,channel:init.channel||``,source:init.source||``,search:init.search||``,user_search:``,created_by_user_id:init.user_id||``,tenant_id:init.tenant_id||``,market:``,date_field:``,stuck:init.stuck||``});
 let[page,setPage]=(0,x.useState)(1),[per,setPer]=(0,x.useState)(Number(init.per_page)||25),[sort,setSort]=(0,x.useState)({key:`created_at`,dir:`desc`}),[open,setOpen]=(0,x.useState)(init.open?Number(init.open):null),[cols,setCols]=(0,x.useState)(faColsSaved),[showCols,setShowCols]=(0,x.useState)(!1),[term,setTerm]=(0,x.useState)(f.search);
 let set=p=>{setF(o=>{let n={...o,...p};if(p.range&&p.range!==`custom`){n.from=``;n.to=``}return n});setPage(1)};
 (0,x.useEffect)(()=>{let t=setTimeout(()=>term!==f.search&&set({search:term}),350);return()=>clearTimeout(t)},[term]);
 (0,x.useEffect)(()=>faSyncUrl({...f,per_page:per===25?``:per}),[f,per]);
 (0,x.useEffect)(()=>{try{localStorage.setItem(`fa.bk.cols`,JSON.stringify(cols))}catch(_){}},[cols]);
 let ready=f.range!==`custom`||f.from&&f.to,params={...faClean(f),page,per_page:per,sort:sort.key,dir:sort.dir};
 let qy=zi({queryKey:[`fa-bookings`,params],queryFn:async()=>(await K.get(`/reports/bookings`,{params})).data,enabled:!!ready,placeholderData:p=>p});
 let opts=zi({queryKey:[`fa-analytics-filters`],queryFn:async()=>(await K.get(`/analytics/overview`,{params:{range:`today`}})).data.data.filters,staleTime:3e5,retry:!1});
 let d=qy.data,rows=d&&d.data||[],meta=d&&d.meta,sc=meta&&meta.status_counts||{},all=Object.values(sc).reduce((a,b)=>a+Number(b),0);
 let C={
  code:{key:`code`,label:`Booking`,sort:`booking_code`,render:r=>fmtH(`div`,null,fmtH(`b`,null,r.booking_code),fmtH(`span`,{className:`sub`},r.supplier_booking_ref||``))},
  service:{key:`service`,label:`Service`,sort:`module`,render:r=>fmtH(`span`,{className:`fa-row`,style:{gap:`6px`}},fmtH(`i`,{style:{width:`8px`,height:`8px`,borderRadius:`2px`,background:FA_MOD_COLOR[r.module]||`#64748b`,display:`inline-block`}}),faModName(r.module),r.is_international&&fmtH(`small`,{className:`fa-muted`},`Intl`))},
  customer:{key:`customer`,label:`Customer`,render:r=>fmtH(`div`,null,r.contact_email||`—`,fmtH(`span`,{className:`sub`},(r.contact_phone||``)+(r.passenger_count?` · ${r.passenger_count} pax`:``)))},
  travel:{key:`travel`,label:`Travel date`,sort:`travel_date_start`,render:r=>faDate(r.travel_date_start)},
  account:{key:`account`,label:`Account`,render:r=>fmtH(`div`,null,r.tenant_name||`—`,fmtH(`span`,{className:`sub`},FA_CH[r.channel]||faLabel(r.channel)))},
  by:{key:`by`,label:`Booked by`,render:r=>fmtH(`div`,null,r.created_by_name||`Guest`,fmtH(`span`,{className:`sub`},r.created_by_email||``))},
  supplier:{key:`supplier`,label:`Supplier`,render:r=>r.supplier_code||`—`},
  status:{key:`status`,label:`Status`,sort:`status`,render:r=>faStatus(r.status)},
  amount:{key:`amount`,label:`Amount`,num:1,sort:`total_amount`,render:r=>fmtH(`b`,null,(r.currency&&r.currency!==`INR`?r.currency+` `:`₹`)+Number(r.total_amount||0).toLocaleString(`en-IN`,{maximumFractionDigits:2}))},
  created:{key:`created`,label:`Booked on`,sort:`created_at`,render:r=>faDateTime(r.created_at)}};
 let exp=fmt=>faServerExport(`/reports/bookings`,{...faClean(f),format:fmt,sort:sort.key,dir:sort.dir},`bookings.${fmt}`).catch(()=>{});
 return fmtH(`div`,{className:`fa`,"data-testid":`fa-bookings-desk`},
  fmtH(`div`,{className:`fa-head`},fmtH(`div`,null,fmtH(`h1`,null,`Bookings desk`),fmtH(`p`,null,`Every booking across flights, hotels, buses, cabs, holidays, visa, cruises, activities and insurance. Search, filter, open, act and export.`)),
   fmtH(`div`,{className:`fa-row`},fmtH(`button`,{type:`button`,className:`fa-btn`,onClick:()=>exp(`csv`)},`Export CSV`),fmtH(`button`,{type:`button`,className:`fa-btn`,onClick:()=>exp(`xlsx`)},`Export Excel`),fmtH(Mn,{to:`/analytics?`+new URLSearchParams(faClean({range:f.range,from:f.from,to:f.to,module:f.module})),className:`fa-btn pri`},`Analytics →`))),
  fmtH(FaTabs,{items:FA_MODS,value:f.module,onChange:v=>set({module:v})}),
  fmtH(`div`,{className:`fa-filters`},
   fmtH(`div`,{className:`fa-row`},fmtH(`input`,{className:`fa-in`,style:{flex:`2 1 260px`,maxWidth:`420px`},type:`search`,placeholder:`Search booking ID, PNR, email, phone or traveller name`,"aria-label":`Search bookings`,value:term,onChange:e=>setTerm(e.target.value),"data-testid":`fa-bk-search`}),
    fmtH(FaSeg,{items:[[``,`Booked on`],[`travel`,`Travel date`]],value:f.date_field,onChange:v=>set({date_field:v}),label:`Date is`})),
   fmtH(FaRange,{f,set}),
   fmtH(`div`,{className:`fa-row`},
    opts.data&&fmtH(FaSelect,{label:`Suppliers`,value:f.source,onChange:v=>set({source:v}),options:(meta&&meta.available_sources||opts.data.suppliers).map(s=>[s,s])}),
    fmtH(FaSelect,{label:`Channels`,value:f.channel,onChange:v=>set({channel:v}),options:Object.entries(FA_CH)}),
    fmtH(FaSelect,{label:`Markets`,value:f.market,onChange:v=>set({market:v}),options:[[`domestic`,`Domestic`],[`international`,`International`]],all:`Domestic + international`}),
    opts.data&&opts.data.tenants.length>1&&fmtH(FaSelect,{label:`Accounts`,value:f.tenant_id,onChange:v=>set({tenant_id:v}),options:opts.data.tenants.map(t=>[String(t.id),t.name])}),
    opts.data&&opts.data.users.length>0&&fmtH(FaSelect,{label:`Users`,value:f.created_by_user_id,onChange:v=>set({created_by_user_id:v}),options:opts.data.users.map(t=>[String(t.id),t.name])}),
    fmtH(`label`,{className:`fa-row fa-muted`},fmtH(`input`,{type:`checkbox`,checked:!!f.stuck,onChange:e=>set({stuck:e.target.checked?`1`:``})}),`Paid but not ticketed (review queue)`),
    fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>{setTerm(``);setF({range:`last_30`,from:``,to:``,module:f.module,status:``,channel:``,source:``,search:``,user_search:``,created_by_user_id:``,tenant_id:``,market:``,date_field:``,stuck:``});setPage(1)}},`Clear filters`),
    fmtH(`button`,{type:`button`,className:`fa-btn sm`,"aria-expanded":showCols,onClick:()=>setShowCols(!showCols)},`Columns`)),
   showCols&&fmtH(`div`,{className:`fa-chipbar`},FA_BK_COLS.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,className:`fa-chip`,"aria-pressed":cols.includes(k),onClick:()=>setCols(c=>c.includes(k)?c.filter(v=>v!==k):FA_BK_COLS.map(z=>z[0]).filter(z=>z===k||c.includes(z)))},l))),
   fmtH(`div`,{className:`fa-chipbar`,role:`group`,"aria-label":`Status`},fmtH(`button`,{type:`button`,className:`fa-chip`,"aria-pressed":!f.status,onClick:()=>set({status:``})},`All `,fmtH(`b`,null,faNum(all))),
    [`held`,`confirmed`,`ticketed`,`cancelled`,`refund_processing`,`refunded`,`failed`,`cart`].map(s=>fmtH(`button`,{key:s,type:`button`,className:`fa-chip`,"aria-pressed":f.status===s,onClick:()=>set({status:f.status===s?``:s})},faLabel(s),` `,fmtH(`b`,null,faNum(sc[s]||0)))))),
  qy.error&&faMsg({ok:!1,text:faErr(qy.error)}),
  fmtH(FaTable,{testid:`fa-bk-table`,loading:qy.isLoading,rows,sort,setSort:s=>{setSort(s);setPage(1)},onRow:r=>setOpen(r.id),cols:cols.map(k=>C[k]).filter(Boolean)}),
  fmtH(FaPager,{meta,page,per,setPage,setPer}),
  fmtH(FaBookingDrawer,{id:open,onClose:()=>{setOpen(null);qy.refetch()}}))}
function FaBookingDrawer({id,onClose}){let[m,setM]=(0,x.useState)(null),[note,setNote]=(0,x.useState)(``),[busy,setBusy]=(0,x.useState)(!1);
 let qy=zi({queryKey:[`fa-booking`,id],queryFn:async()=>(await K.get(`/reports/bookings/${id}`)).data.data,enabled:!!id});
 let b=qy.data;
 let act=async(fn,ok)=>{setBusy(!0);setM(null);try{await fn();await qy.refetch();setM({ok:!0,text:ok})}catch(e){setM({ok:!1,text:faErr(e)})}setBusy(!1)};
 let tl=b?[...(b.status_history||[]).map(h=>({at:h.created_at,t:`Status ${faLabel(h.from_status||`new`)} → ${faLabel(h.to_status)}`,n:h.reason})),...(b.events||[]).map(e=>({at:e.created_at,t:faLabel(e.event_type),n:e.message,by:e.actor_name}))].sort((a,c)=>String(c.at).localeCompare(String(a.at))):[];
 return fmtH(FaDrawer,{open:!!id,onClose,title:b?`Booking ${b.booking_code}`:`Booking`},
  !b?fmtH(`div`,{className:`fa-skel`,style:{height:`120px`}}):fmtH(`div`,{style:{display:`flex`,flexDirection:`column`,gap:`14px`},"data-testid":`fa-bk-drawer`},
   fmtH(`div`,{className:`fa-row`},faStatus(b.status),fmtH(`span`,{className:`fa-muted`},faModName(b.module)+` · `+(FA_CH[b.channel]||faLabel(b.channel)))),
   fmtH(`dl`,{className:`fa-dl`},[[`Amount`,(b.currency||`INR`)+` `+Number(b.total_amount).toLocaleString(`en-IN`,{maximumFractionDigits:2})],[`Supplier`,(b.supplier_code||`—`)+(b.supplier_booking_ref?` · `+b.supplier_booking_ref:``)],[`Travel`,faDate(b.travel_date_start)+(b.travel_date_end&&b.travel_date_end!==b.travel_date_start?` – `+faDate(b.travel_date_end):``)],[`Travellers`,b.passenger_count],[`Contact`,(b.contact_email||``)+` `+(b.contact_phone||``)],[`Account`,b.tenant_name||`—`],[`Booked by`,b.created_by_name||`Guest`],[`Booked on`,faDateTime(b.created_at)],b.markup_amount!=null&&[`Margin`,`₹`+Number(b.markup_amount).toLocaleString(`en-IN`)],b.ticket_numbers&&b.ticket_numbers.length&&[`Tickets`,b.ticket_numbers.join(`, `)]].filter(Boolean).map(([k,v])=>[fmtH(`dt`,{key:`t`+k},k),fmtH(`dd`,{key:`d`+k},String(v))])),
   (b.segments||[]).length>0&&fmtH(`div`,null,fmtH(`h2`,null,`Itinerary`),fmtH(`ul`,{className:`fa-tl`,style:{marginTop:`8px`}},b.segments.map(s=>fmtH(`li`,{key:s.id},fmtH(`b`,null,`${s.origin} → ${s.destination}`),` · ${s.carrier_or_provider||``} · ${faDateTime(s.departure_at)}`)))),
   (b.passengers||[]).length>0&&fmtH(`div`,null,fmtH(`h2`,null,`Travellers`),fmtH(`ul`,{className:`fa-tl`,style:{marginTop:`8px`}},b.passengers.map(p=>fmtH(`li`,{key:p.id},fmtH(`b`,null,[p.title,p.first_name||p.name,p.last_name].filter(Boolean).join(` `)),` · `+faLabel(p.passenger_type||``))))),
   fmtH(`div`,null,fmtH(`h2`,null,`Actions`),fmtH(`div`,{className:`fa-row`,style:{marginTop:`8px`}},
    b.status===`confirmed`&&fmtH(`button`,{type:`button`,className:`fa-btn`,disabled:busy,onClick:()=>act(()=>K.post(`/reports/bookings/${b.id}/status`,{to_status:`ticketed`,reason:`Confirmed with supplier`}),`Marked ticketed.`)},`Mark ticketed`),
    [`held`,`confirmed`,`cart`].includes(b.status)&&fmtH(`button`,{type:`button`,className:`fa-btn dan`,disabled:busy,onClick:()=>confirm(`Cancel booking ${b.booking_code}?`)&&act(()=>K.post(`/reports/bookings/${b.id}/status`,{to_status:`cancelled`,reason:`Cancelled from bookings desk`}),`Booking cancelled.`)},`Cancel booking`),
    fmtH(Mn,{to:`/reports`,className:`fa-btn`},`Refund / reissue in Reports`)),faMsg(m)),
   fmtH(`div`,null,fmtH(`h2`,null,`Add a note`),fmtH(`div`,{className:`fa-row`,style:{marginTop:`8px`}},fmtH(`input`,{className:`fa-in`,style:{flex:1},value:note,placeholder:`Internal note, visible to your team`,onChange:e=>setNote(e.target.value)}),fmtH(`button`,{type:`button`,className:`fa-btn pri`,disabled:!note.trim()||busy,onClick:()=>act(()=>K.post(`/reports/bookings/${b.id}/notes`,{message:note}).then(()=>setNote(``)),`Note added.`)},`Add`))),
   fmtH(`div`,null,fmtH(`h2`,null,`Timeline`),tl.length?fmtH(`ul`,{className:`fa-tl`,style:{marginTop:`8px`}},tl.map((t,i)=>fmtH(`li`,{key:i},fmtH(`b`,null,t.t),` · ${faDateTime(t.at)}${t.by?` · `+t.by:``}`,t.n&&fmtH(`div`,null,t.n)))):fmtH(`p`,{className:`fa-muted`},`No history yet.`))))}

// ---- /group-desk: group bookings for every service --------------------------------
var FA_GROUP_MODS=[[``,`All services`],[`flight`,`Flights`],[`hotel`,`Hotels`],[`bus`,`Buses`],[`holiday`,`Holidays`],[`visa`,`Visa`],[`cab`,`Cabs`],[`cruise`,`Cruises`],[`activity`,`Activities`],[`insurance`,`Insurance`],[`other`,`Other`]];
var FA_STAGES=[[`new`,`New`],[`quoted`,`Quoted`],[`accepted`,`Accepted`],[`confirmed`,`Confirmed`],[`closed`,`Closed`]];
function FaGroupDesk(){
 kY(`Group desk`);
 let init=faQS(),[f,setF]=(0,x.useState)({range:init.range||`last_365`,from:``,to:``,module:init.module||``,status:``,q:``});
 let[page,setPage]=(0,x.useState)(1),[per,setPer]=(0,x.useState)(25),[sort,setSort]=(0,x.useState)({key:`created_at`,dir:`desc`}),[term,setTerm]=(0,x.useState)(``);
 let set=p=>{setF(o=>({...o,...p}));setPage(1)};
 (0,x.useEffect)(()=>{let t=setTimeout(()=>set({q:term}),300);return()=>clearTimeout(t)},[term]);
 let ready=f.range!==`custom`||f.from&&f.to,params={...faClean(f),page,per_page:per,sort:sort.key,dir:sort.dir};
 let qy=zi({queryKey:[`fa-group-desk`,params],queryFn:async()=>(await K.get(`/group-desk`,{params})).data,enabled:!!ready,placeholderData:p=>p});
 let d=qy.data,ex=d&&d.meta_extra||{},st=ex.stages||{};
 let nav=ht(),row=r=>nav(r.link);
 return fmtH(`div`,{className:`fa`,"data-testid":`fa-group-desk`},
  fmtH(`div`,{className:`fa-head`},fmtH(`div`,null,fmtH(`h1`,null,`Group desk`),fmtH(`p`,null,`Every group request in one list: flights, hotels, buses, holidays, visa, cabs, cruises, activities, insurance and more. Open one to quote, take the deposit, add names and finalise.`)),
   fmtH(`div`,{className:`fa-row`},fmtH(`button`,{type:`button`,className:`fa-btn`,onClick:()=>faDownload((d&&d.data||[]).map(r=>({reference:r.reference,service:r.module,title:r.title,travel_date:r.travel_date,travellers:r.pax,status:r.status,quoted_total:r.quoted_total,contact:r.contact_name,email:r.contact_email,account:r.account,created_at:r.created_at})),`group-requests.csv`)},`Export CSV`),
    fmtH(Mn,{to:`/group-bookings`,className:`fa-btn pri`,"data-testid":`fa-group-new`},`+ New group request`),fmtH(Mn,{to:`/hotel-group-bookings`,className:`fa-btn`},`+ Hotel group`))),
  fmtH(`div`,{className:`fa-stages`},FA_STAGES.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,className:`fa-stage`,"aria-pressed":f.status===k,onClick:()=>set({status:f.status===k?``:k}),style:{borderTop:`4px solid `+(FA_ST_COLOR[k]||`#64748b`)}},fmtH(`span`,null,l),fmtH(`b`,null,faNum(st[k]||0))))),
  fmtH(FaTabs,{items:FA_GROUP_MODS,value:f.module,onChange:v=>set({module:v}),counts:ex.modules}),
  fmtH(`div`,{className:`fa-filters`},fmtH(`div`,{className:`fa-row`},fmtH(`input`,{className:`fa-in`,type:`search`,style:{flex:`2 1 240px`,maxWidth:`380px`},placeholder:`Search reference, destination, contact or account`,"aria-label":`Search group requests`,value:term,onChange:e=>setTerm(e.target.value)})),fmtH(FaRange,{f,set})),
  qy.error&&faMsg({ok:!1,text:faErr(qy.error)}),
  fmtH(FaTable,{testid:`fa-group-table`,loading:qy.isLoading,rows:d&&d.data||[],sort,setSort,onRow:row,empty:`No group requests in this period. Use “New group request” to add one.`,cols:[
   {key:`reference`,label:`Reference`,render:r=>fmtH(`b`,null,r.reference)},
   {key:`module`,label:`Service`,render:r=>faModName(r.module)},
   {key:`title`,label:`Trip`,render:r=>fmtH(`div`,null,r.title,fmtH(`span`,{className:`sub`},r.account||``))},
   {key:`travel_date`,label:`Travel`,sort:`travel_date`,render:r=>faDate(r.travel_date)},
   {key:`pax`,label:`Travellers`,num:1,sort:`pax`,render:r=>faNum(r.pax)},
   {key:`status`,label:`Status`,render:r=>faStatus(r.stage===`closed`?r.status:r.stage,faLabel(r.status))},
   {key:`quoted_total`,label:`Quote`,num:1,sort:`quoted_total`,render:r=>r.quoted_total?faMoney(r.quoted_total):`—`},
   {key:`contact`,label:`Contact`,render:r=>fmtH(`div`,null,r.contact_name,fmtH(`span`,{className:`sub`},r.contact_email||``))},
   {key:`created_at`,label:`Requested`,sort:`created_at`,render:r=>faDateTime(r.created_at)}]}),
  fmtH(FaPager,{meta:d&&d.meta,page,per,setPage,setPer}))}
