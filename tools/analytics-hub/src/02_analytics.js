
// ---- /analytics: the analytics hub --------------------------------------------
function FaKpi({k,series,color}){let up=k.change_pct>0,dn=k.change_pct<0,good=k.better===`neutral`?null:k.better===`down`?dn:up,cls=k.change_pct==null||k.change_pct===0||good==null?`flat`:good?`good`:`bad`;
 return fmtH(`div`,{className:`fa-kpi`,"data-testid":`fa-kpi-`+k.key},fmtH(`span`,null,k.label),fmtH(`b`,{title:String(k.value)},faFmt(k.value,k.format)),
  fmtH(`div`,{className:`fa-row`,style:{gap:`6px`}},fmtH(`span`,{className:`fa-delta `+cls,title:`Previous period: `+faFmt(k.prev,k.format)},k.change_pct==null?`new`:(up?`▲ `:dn?`▼ `:``)+Math.abs(k.change_pct)+`%`),fmtH(`small`,{className:`fa-muted`},`vs previous`)),
  series&&fmtH(FaSpark,{values:series,color}))}
function FaInsights({items}){return fmtH(`div`,{className:`fa-ins`,"data-testid":`fa-insights`},items&&items.length?items.map((it,i)=>fmtH(`div`,{key:i,className:`fa-in-item `+it.level},fmtH(`i`),fmtH(`div`,null,fmtH(`b`,null,it.title),fmtH(`p`,null,it.text),it.link&&fmtH(Mn,{to:it.link},`Open →`)))):fmtH(`p`,{className:`fa-muted`},`No findings for this period yet.`))}
function FaAnalyticsPage(){
 kY(`Analytics`);
 let u=faRole(),init=faQS(),[f,setF]=(0,x.useState)({range:init.range||`last_30`,from:init.from||``,to:init.to||``,module:init.module||``,supplier:init.supplier||``,channel:init.channel||``,status:init.status||``,tenant_id:init.tenant_id||``,user_id:init.user_id||``,market:init.market||``});
 let[metric,setMetric]=(0,x.useState)(`sales`),[tbl,setTbl]=(0,x.useState)(`supplier`);
 let set=p=>setF(o=>{let n={...o,...p};if(p.range&&p.range!==`custom`){n.from=``;n.to=``}return n});
 (0,x.useEffect)(()=>faSyncUrl(f),[f]);
 let ready=f.range!==`custom`||f.from&&f.to,params=faClean(f);
 let qy=zi({queryKey:[`fa-analytics`,params],queryFn:async()=>(await K.get(`/analytics/overview`,{params})).data.data,enabled:!!ready,placeholderData:p=>p,refetchInterval:12e4});
 let d=qy.data,fo=d&&d.filters,isStaff=[`super_admin`,`staff`].includes(u.role);
 let kp=d?Object.fromEntries(d.kpis.map(k=>[k.key,k])):{},ser=d?d.series:[],labels=ser.map(s=>s.label);
 let sparkOf={sales:ser.map(s=>s.sales),bookings:ser.map(s=>s.paid),profit:ser.map(s=>s.profit),aov:ser.map(s=>s.paid?s.sales/s.paid:0),pax:null};
 let fc=d&&d.forecast&&metric===`sales`?d.forecast.sales:[];
 let fLabels=fc.length?fc.map((_,i)=>{let t=new Date(d.forecast.start+`T00:00:00`);t.setDate(t.getDate()+i);return t.toLocaleDateString(`en-GB`,{day:`2-digit`,month:`short`})}):[];
 let mVals=ser.map(s=>metric===`sales`?s.sales:metric===`profit`?s.profit:s.paid);
 let lineSeries=[{name:metric===`sales`?`Gross sales`:metric===`profit`?`Net profit`:`Paid bookings`,color:`#4f46e5`,area:!0,values:[...mVals,...fc.map(()=>null)]}];
 fc.length&&lineSeries.push({name:`Forecast (next 14 days)`,color:`#4f46e5`,dashed:!0,values:[...mVals.map((v,i)=>i===mVals.length-1?v:null),...fc]});
 let mods=d?[...new Set(ser.flatMap(s=>Object.keys(s.by_module||{})))]:[];
 let modTabCounts=null;
 let exportRows=()=>faDownload(ser.map(s=>({period:s.period,bookings_started:s.bookings,paid_bookings:s.paid,gross_sales:s.sales,net_profit:Math.round(s.profit*100)/100,...Object.fromEntries(mods.map(m=>[`sales_`+m,s.by_module[m]||0]))})),`analytics-${d.range.from}-to-${d.range.to}.csv`);
 let tables={supplier:[`Suppliers`,d&&d.by_supplier],user:[`Booked by`,d&&d.by_user],tenant:[`Accounts`,d&&d.by_tenant],channel:[`Channels`,d&&d.by_channel],module:[`Services`,d&&d.by_module]};
 let deskLink=s=>`/bookings-desk?`+new URLSearchParams(faClean({range:f.range,from:f.from,to:f.to,module:f.module,status:s}));
 return fmtH(`div`,{className:`fa`,"data-testid":`fa-analytics`},
  fmtH(`div`,{className:`fa-head`},fmtH(`div`,null,fmtH(`h1`,null,`Analytics`),fmtH(`p`,null,d?`${faDate(d.range.from)} – ${faDate(d.range.to)} · compared with ${faDate(d.range.prev_from)} – ${faDate(d.range.prev_to)}${d.scope.is_platform_wide?` · whole platform`:``}`:`Sales, profit, bookings and operations for every service, with trends, forecasts and plain-English insights.`)),
   fmtH(`div`,{className:`fa-row`},fmtH(`button`,{type:`button`,className:`fa-btn`,onClick:()=>qy.refetch(),disabled:qy.isFetching},qy.isFetching?`Refreshing…`:`Refresh`),fmtH(`button`,{type:`button`,className:`fa-btn`,onClick:exportRows,disabled:!d},`Export CSV`),fmtH(`button`,{type:`button`,className:`fa-btn`,onClick:()=>window.print()},`Print / PDF`),fmtH(Mn,{to:deskLink(``),className:`fa-btn pri`},`Open bookings →`))),
  fmtH(FaTabs,{items:FA_MODS,value:f.module,onChange:v=>set({module:v}),counts:modTabCounts}),
  fmtH(`div`,{className:`fa-filters`},fmtH(FaRange,{f,set}),
   fo&&fmtH(`div`,{className:`fa-row`},
    fmtH(FaSelect,{label:`Suppliers`,value:f.supplier,onChange:v=>set({supplier:v}),options:fo.suppliers.map(s=>[s,s])}),
    fmtH(FaSelect,{label:`Channels`,value:f.channel,onChange:v=>set({channel:v}),options:fo.channels.map(c=>[c.value,c.label])}),
    fmtH(FaSelect,{label:`Statuses`,value:f.status,onChange:v=>set({status:v}),options:fo.statuses.map(c=>[c.value,c.label])}),
    fmtH(FaSelect,{label:`Markets`,value:f.market,onChange:v=>set({market:v}),options:[[`domestic`,`Domestic`],[`international`,`International`]],all:`Domestic + international`}),
    fo.tenants.length>1&&fmtH(FaSelect,{label:`Accounts`,value:f.tenant_id,onChange:v=>set({tenant_id:v}),options:fo.tenants.map(t=>[String(t.id),t.name])}),
    fo.users.length>0&&fmtH(FaSelect,{label:`Users`,value:f.user_id,onChange:v=>set({user_id:v}),options:fo.users.map(t=>[String(t.id),t.name+` (`+faLabel(t.role)+`)`])}),
    fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>setF({range:`last_30`,from:``,to:``,module:``,supplier:``,channel:``,status:``,tenant_id:``,user_id:``,market:``})},`Clear filters`))),
  qy.error&&faMsg({ok:!1,text:faErr(qy.error)}),
  !ready&&fmtH(`p`,{className:`fa-muted`},`Pick a start and end date.`),
  fmtH(`div`,{className:`fa-kpis`},d?d.kpis.map(k=>fmtH(FaKpi,{key:k.key,k,series:sparkOf[k.key],color:k.key===`profit`?`#16a34a`:`#4f46e5`})):[0,1,2,3,4,5].map(i=>fmtH(`div`,{key:i,className:`fa-kpi`},fmtH(`div`,{className:`fa-skel`}),fmtH(`div`,{className:`fa-skel`,style:{height:`26px`,marginTop:`8px`}})))),
  d&&fmtH(`div`,{className:`fa-grid`},
   fmtH(`div`,{className:`fa-card fa-c8`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Trend`),fmtH(FaSeg,{items:[[`sales`,`Sales`],[`profit`,`Profit`],[`bookings`,`Bookings`]],value:metric,onChange:setMetric,label:`Metric`})),
    fmtH(FaLine,{labels:[...labels,...fLabels],series:lineSeries,fmt:metric===`bookings`?`number`:`money`,testid:`fa-trend`})),
   fmtH(`div`,{className:`fa-card fa-c4`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Insights`),fmtH(`span`,{className:`fa-ai`},`✦ AI`)),fmtH(FaInsights,{items:d.insights})),
   !f.module&&fmtH(`div`,{className:`fa-card fa-c8`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Sales by service`),fmtH(`small`,null,d.range.grain===`day`?`per day`:d.range.grain===`week`?`per week`:`per month`)),
    fmtH(FaStack,{labels,fmt:`money`,stacks:mods.map(m=>({key:m,name:faModName(m),color:FA_MOD_COLOR[m]||`#64748b`,values:ser.map(s=>s.by_module[m]||0)}))})),
   !f.module&&fmtH(`div`,{className:`fa-card fa-c4`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Service mix`)),
    fmtH(FaDonut,{fmt:`money`,testid:`fa-mix`,items:d.by_module.map(m=>({label:faModName(m.key),value:m.sales,color:FA_MOD_COLOR[m.key]||`#64748b`}))}),
    fmtH(`div`,{style:{marginTop:`12px`}},fmtH(FaHBars,{fmt:`number`,items:d.by_module.map(m=>({label:faModName(m.key),value:m.paid,color:FA_MOD_COLOR[m.key],sub:m.change_pct!=null?(m.change_pct>=0?`▲`:`▼`)+Math.abs(m.change_pct)+`%`:``}))}))),
   fmtH(`div`,{className:`fa-card fa-c12`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Booking pipeline`),fmtH(`small`,null,`Click a stage to see those bookings`)),
    fmtH(`div`,{className:`fa-pipe`,"data-testid":`fa-pipeline`},d.by_status.map(s=>fmtH(Mn,{key:s.status,to:deskLink(s.status),className:`fa-lane`,style:{"--c":FA_ST_COLOR[s.status]}},fmtH(`span`,null,faLabel(s.status)),fmtH(`b`,null,faNum(s.count)),fmtH(`small`,null,faMoney(s.amount,!0)))))),
   fmtH(`div`,{className:`fa-card fa-c6`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Conversion funnel`),fmtH(`small`,null,`Searches are tracked for customers who allow marketing`)),fmtH(FaFunnel,{steps:d.funnel})),
   fmtH(`div`,{className:`fa-card fa-c6`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Status & channel`)),
    fmtH(`div`,{className:`fa-grid`},fmtH(`div`,{className:`fa-c6`},fmtH(FaDonut,{sub:`bookings`,items:d.by_status.filter(s=>s.count).map(s=>({label:faLabel(s.status),value:s.count,color:FA_ST_COLOR[s.status]}))})),
     fmtH(`div`,{className:`fa-c6`},fmtH(FaDonut,{fmt:`money`,items:d.by_channel.map((c,i)=>({label:c.label,value:c.sales,color:[`#4f46e5`,`#0ea5e9`,`#14b8a6`,`#f97316`,`#e11d48`][i%5]}))})))),
   fmtH(`div`,{className:`fa-card fa-c12`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Booking flow`),fmtH(`small`,null,`Channel → service → outcome`)),fmtH(FaSankey,{flow:d.flow,testid:`fa-flow`})),
   fmtH(`div`,{className:`fa-card fa-c8`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Destinations`),fmtH(`small`,null,`Flights by destination country`)),fmtH(FaMap,{countries:d.countries})),
   fmtH(`div`,{className:`fa-card fa-c4`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Top routes`)),d.routes.length?fmtH(FaHBars,{fmt:`number`,color:`#0ea5e9`,items:d.routes.slice(0,10).map(r=>({label:`${r.from_city} → ${r.to_city}`,value:r.count}))}):fmtH(`p`,{className:`fa-muted`},`No flight bookings in this period.`),
    fmtH(`div`,{style:{marginTop:`14px`}},fmtH(FaDonut,{fmt:`money`,items:d.domestic_international.map((m,i)=>({label:m.label,value:m.sales,color:i?`#f97316`:`#0d9488`}))}))),
   fmtH(`div`,{className:`fa-card fa-c8`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`When people book`),fmtH(`small`,null,`Weekday × hour`)),fmtH(FaHeat,{grid:d.heatmap})),
   fmtH(`div`,{className:`fa-card fa-c4`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Booking lead time`),fmtH(`small`,null,`Days between booking and travel`)),fmtH(FaHBars,{fmt:`number`,color:`#8b5cf6`,items:d.lead_time.map(l=>({label:l.bucket,value:l.count}))})),
   fmtH(`div`,{className:`fa-card fa-c12`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Leaderboards`),fmtH(FaSeg,{items:Object.entries(tables).map(([k,v])=>[k,v[0]]),value:tbl,onChange:setTbl,label:`Leaderboard`}),
     fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>faDownload((tables[tbl][1]||[]).map(r=>({name:r.label,bookings:r.count,paid:r.paid,failed:r.failed,cancelled:r.cancelled,success_rate:r.success_rate,sales:r.sales,profit:r.profit,avg_value:r.avg_value,travellers:r.pax})),`analytics-${tbl}.csv`)},`Export`)),
    fmtH(FaLeader,{rows:tables[tbl][1]||[],kind:tbl}))))}
function FaLeader({rows,kind}){let[sort,setSort]=(0,x.useState)({key:`sales`,dir:`desc`});let r=[...rows].sort((a,b)=>((Number(a[sort.key])||0)-(Number(b[sort.key])||0))*(sort.dir===`asc`?1:-1));
 let label=kind===`module`?(x2=>faModName(x2.key)):(x2=>x2.label);
 return fmtH(FaTable,{testid:`fa-leader`,sort,setSort,rows:r,cols:[
  {key:`label`,label:kind===`supplier`?`Supplier`:kind===`user`?`Booked by`:kind===`tenant`?`Account`:kind===`channel`?`Channel`:`Service`,render:label},
  {key:`count`,label:`Bookings`,num:1,sort:`count`,render:x2=>faNum(x2.count)},
  {key:`paid`,label:`Paid`,num:1,sort:`paid`,render:x2=>faNum(x2.paid)},
  {key:`success_rate`,label:`Success`,num:1,sort:`success_rate`,render:x2=>x2.success_rate==null?`—`:fmtH(`span`,{style:{color:x2.success_rate<90?`#b91c1c`:`#166534`,fontWeight:700}},x2.success_rate+`%`)},
  {key:`cancelled`,label:`Cancelled`,num:1,sort:`cancelled`,render:x2=>faNum(x2.cancelled)},
  {key:`sales`,label:`Sales`,num:1,sort:`sales`,render:x2=>faMoney(x2.sales)},
  {key:`profit`,label:`Profit`,num:1,sort:`profit`,render:x2=>faMoney(x2.profit)},
  {key:`avg_value`,label:`Avg value`,num:1,sort:`avg_value`,render:x2=>faMoney(x2.avg_value)},
  {key:`pax`,label:`Travellers`,num:1,sort:`pax`,render:x2=>faNum(x2.pax)}]})}
