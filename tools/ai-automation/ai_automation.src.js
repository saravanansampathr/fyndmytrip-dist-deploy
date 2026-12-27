/* ===== AI & automation (spliced into the portal bundle by patch_ai_automation.py) =====
   Platform staff: morning briefing, forecast, anomalies, demand, segments,
   the auto-ticketing robot, workflow rules, "Ask your data" and the optional
   bring-your-own AI connection. Bundle names used: U = react/jsx-runtime,
   x = React, K = API client, Xs = auth store selector, fmtH = element helper. */
var faiSvc={flight:`Flights`,hotel:`Hotels`,bus:`Buses`,cab:`Cabs`,holiday:`Holidays`,insurance:`Insurance`,visa:`Visa`,cruise:`Cruises`,activity:`Activities`};
var faiChannels={direct:`Direct customers`,agent:`Agents`,sub_agent:`Sub-agents`,white_label:`White-label`,api_partner:`API partners`};
function faiMoney(v){return`₹`+Number(v||0).toLocaleString(`en-IN`,{maximumFractionDigits:0})}
function faiNum(v){return Number(v||0).toLocaleString(`en-IN`,{maximumFractionDigits:1})}
function faiErr(e){return e?.response?.data?.message||Object.values(e?.response?.data?.errors||{})[0]?.[0]||e?.message||`Something went wrong.`}
function faiWhen(t){if(!t)return`–`;let d=new Date(t);return d.toLocaleString(`en-IN`,{day:`numeric`,month:`short`,hour:`2-digit`,minute:`2-digit`})}
function FaiMsg({m}){return m?fmtH(`p`,{className:`fai-msg ${m.ok?`ok`:`err`}`,role:`status`},m.text):null}
function faiCard(title,sub,...c){return fmtH(`section`,{className:`fai-card`},title&&fmtH(`div`,{className:`fai-card-h`},fmtH(`h3`,null,title),sub&&fmtH(`span`,null,sub)),...c)}
function faiPill(t,k){return fmtH(`span`,{className:`fai-pill ${k||``}`},t)}

// ---- charts (inline SVG, no library) ----------------------------------------
function FaiForecastChart({hist,fc,metric,money}){
 let past=hist.slice(-28).map(d=>Number(d[metric]||0)),f=fc[metric]||[],lo=fc[metric+`_low`]||[],hi=fc[metric+`_high`]||[];
 let all=[...past,...hi,1],max=Math.max(...all)*1.1,W=720,H=200,P=28,n=past.length+f.length,step=(W-P*2)/Math.max(1,n-1);
 let X=i=>P+i*step,Y=v=>H-P-(v/max)*(H-P*2),line=(arr,off)=>arr.map((v,i)=>`${i?`L`:`M`}${X(i+off).toFixed(1)},${Y(v).toFixed(1)}`).join(``);
 let band=f.length?`M${X(past.length).toFixed(1)},${Y(hi[0]).toFixed(1)}`+hi.map((v,i)=>`L${X(past.length+i).toFixed(1)},${Y(v).toFixed(1)}`).join(``)+lo.map((v,i)=>[i,v]).reverse().map(([i,v])=>`L${X(past.length+i).toFixed(1)},${Y(v).toFixed(1)}`).join(``)+`Z`:``;
 let ticks=[0,.5,1].map(t=>max/1.1*t);
 return fmtH(`svg`,{viewBox:`0 0 ${W} ${H}`,className:`fai-chart`,role:`img`,"aria-label":`${metric} for the last 28 days and the forecast for the next 14 days`},
  ...ticks.map(t=>fmtH(`g`,{key:t},fmtH(`line`,{x1:P,x2:W-P,y1:Y(t),y2:Y(t),className:`fai-grid`}),fmtH(`text`,{x:2,y:Y(t)-3,className:`fai-axis`},money?faiMoney(t):Math.round(t)))),
  band&&fmtH(`path`,{d:band,className:`fai-band`}),
  fmtH(`path`,{d:line(past,0),className:`fai-line`}),
  f.length&&fmtH(`path`,{d:line([past[past.length-1]??f[0],...f],past.length-1),className:`fai-line fai-fc`}),
  fmtH(`line`,{x1:X(past.length-.5),x2:X(past.length-.5),y1:P/2,y2:H-P,className:`fai-today`}),
  fmtH(`text`,{x:X(past.length-.5)+4,y:P/2+8,className:`fai-axis`},`forecast →`),
  fmtH(`text`,{x:P,y:H-6,className:`fai-axis`},hist.slice(-28)[0]?.date||``),
  fmtH(`text`,{x:W-P,y:H-6,className:`fai-axis`,textAnchor:`end`},fc.days?.[fc.days.length-1]||``))}
function FaiBars({rows,money}){let max=Math.max(1,...rows.map(r=>Number(r.value)||0));
 return fmtH(`div`,{className:`fai-bars`},...rows.map(r=>fmtH(`div`,{key:r.label,className:`fai-bar`},fmtH(`span`,{className:`fai-bar-l`,title:r.label},r.label),fmtH(`span`,{className:`fai-bar-t`},fmtH(`i`,{style:{width:`${Math.max(2,(Number(r.value)||0)/max*100)}%`}})),fmtH(`b`,null,money?faiMoney(r.value):faiNum(r.value)))))}
function FaiDonut({parts}){let total=parts.reduce((a,p)=>a+p.value,0)||1,acc=0,R=42,C=2*Math.PI*R;
 return fmtH(`div`,{className:`fai-donut`},fmtH(`svg`,{viewBox:`0 0 120 120`,width:120,height:120,role:`img`,"aria-label":`Customer segments`},fmtH(`circle`,{cx:60,cy:60,r:R,className:`fai-donut-bg`}),
  ...parts.map((p,i)=>{let len=p.value/total*C,el=fmtH(`circle`,{key:i,cx:60,cy:60,r:R,fill:`none`,stroke:p.color,strokeWidth:16,strokeDasharray:`${len} ${C-len}`,strokeDashoffset:-acc,transform:`rotate(-90 60 60)`});acc+=len;return el}),
  fmtH(`text`,{x:60,y:64,textAnchor:`middle`,className:`fai-donut-n`},String(parts.reduce((a,p)=>a+p.value,0)))),
  fmtH(`ul`,null,...parts.map(p=>fmtH(`li`,{key:p.label},fmtH(`i`,{style:{background:p.color}}),p.label,fmtH(`b`,null,p.value)))))}

// ---- tabs ---------------------------------------------------------------------
function FaiOverview({d,reload}){
 let i=d.insights,f=i.forecast,[metric,setMetric]=(0,x.useState)(`bookings`);
 let trend=f.last_7_bookings?Math.round((f.next_7_bookings-f.last_7_bookings)/f.last_7_bookings*100):null;
 let seg=i.segments.counts||{};
 let sevIcon={high:`🔴`,medium:`🟠`,good:`🟢`};
 return fmtH(`div`,{className:`fai-stack`},
  fmtH(`section`,{className:`fai-brief`,"data-testid":`fai-briefing`},fmtH(`div`,{className:`fai-brief-h`},fmtH(`span`,{className:`fai-spark`},`✦`),fmtH(`div`,null,fmtH(`h3`,null,`Today's briefing`),fmtH(`p`,null,i.briefing.source===`ai`?`Written by your AI model from the numbers below`:`Worked out on this server from your bookings, searches and suppliers. No paid AI used.`)),fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:reload},`Refresh`)),
   fmtH(`ul`,null,...(i.briefing.lines||[]).map((l,k)=>fmtH(`li`,{key:k},l)))),
  fmtH(`div`,{className:`fai-kpis`},
   fmtH(`div`,{className:`fai-kpi`},fmtH(`span`,null,`Bookings, last 7 days`),fmtH(`b`,null,faiNum(f.last_7_bookings)),fmtH(`small`,null,faiMoney(f.last_7_revenue))),
   fmtH(`div`,{className:`fai-kpi`},fmtH(`span`,null,`Forecast, next 7 days`),fmtH(`b`,null,faiNum(f.next_7_bookings)),fmtH(`small`,{className:trend==null?``:trend>=0?`up`:`down`},trend==null?faiMoney(f.next_7_revenue):`${trend>=0?`▲`:`▼`} ${Math.abs(trend)}% · ${faiMoney(f.next_7_revenue)}`)),
   fmtH(`div`,{className:`fai-kpi`},fmtH(`span`,null,`Rescued by auto-ticketing (30 days)`),fmtH(`b`,null,faiNum(i.automation.auto_ticketed)),fmtH(`small`,null,`${i.automation.waiting_retry} retrying now`)),
   fmtH(`div`,{className:`fai-kpi`},fmtH(`span`,null,`Workflow actions (30 days)`),fmtH(`b`,null,faiNum(i.automation.rule_actions)),fmtH(`small`,null,`messages, alerts, tickets`)),
   fmtH(`div`,{className:`fai-kpi`},fmtH(`span`,null,`Flyers without a hotel`),fmtH(`b`,null,faiNum(i.cross_sell.count)),fmtH(`small`,null,`trip in the next 30 days`))),
  faiCard(`Forecast`,`Holt-Winters with a weekly pattern · shaded = likely range`,
   fmtH(`div`,{className:`fai-seg`,role:`tablist`},...[[`bookings`,`Bookings`],[`revenue`,`Sales`]].map(([k,l])=>fmtH(`button`,{key:k,type:`button`,role:`tab`,"aria-selected":metric===k,className:metric===k?`on`:``,onClick:()=>setMetric(k)},l))),
   fmtH(FaiForecastChart,{hist:i.history,fc:f,metric,money:metric===`revenue`})),
  fmtH(`div`,{className:`fai-grid2`},
   faiCard(`Unusual today`,`Yesterday against the 4 weeks before`,i.anomalies.length?fmtH(`ul`,{className:`fai-list`,"data-testid":`fai-anomalies`},...i.anomalies.map((a,k)=>fmtH(`li`,{key:k},fmtH(`span`,null,sevIcon[a.severity]||`•`),a.text))):fmtH(`p`,{className:`fmt-muted`},`Nothing unusual. Bookings, sales, failures and supplier errors are in their normal range.`)),
   faiCard(`Ideas`,`From searches and bookings this week`,i.demand.suggestions.length?fmtH(`ul`,{className:`fai-list`},...i.demand.suggestions.map((s,k)=>fmtH(`li`,{key:k},fmtH(`span`,null,s.kind===`lower_price`?`💡`:`📈`),s.text))):fmtH(`p`,{className:`fmt-muted`},`Ideas appear once routes have enough searches (10 a week) or bookings.`))),
  fmtH(`div`,{className:`fai-grid2`},
   faiCard(`Top routes and cities`,`Last 7 days`,i.demand.top.length?fmtH(`table`,{className:`fai-table`},fmtH(`thead`,null,fmtH(`tr`,null,fmtH(`th`,null,`Route`),fmtH(`th`,null,`Searches`),fmtH(`th`,null,`Bookings`),fmtH(`th`,null,`Conversion`),fmtH(`th`,null,`Week on week`))),
    fmtH(`tbody`,null,...i.demand.top.map(r=>fmtH(`tr`,{key:r.route},fmtH(`td`,null,r.route),fmtH(`td`,null,r.searches),fmtH(`td`,null,r.bookings),fmtH(`td`,null,r.conversion==null?`–`:r.conversion+`%`),fmtH(`td`,{className:r.growth>=0?`up`:`down`},(r.growth>=0?`+`:``)+r.growth+`%`))))):fmtH(`p`,{className:`fmt-muted`},`No searches or bookings in the last 7 days.`)),
   faiCard(`Customers`,`Last 12 months, by how recently and often they book`,fmtH(FaiDonut,{parts:[{label:`Champions`,value:seg.champions||0,color:`#0f9d58`},{label:`Loyal`,value:seg.loyal||0,color:`#2563eb`},{label:`New`,value:seg.new||0,color:`#06b6d4`},{label:`Regular`,value:seg.regular||0,color:`#94a3b8`},{label:`At risk`,value:seg.at_risk||0,color:`#f59e0b`},{label:`Lost`,value:seg.lost||0,color:`#ef4444`}]}),
    i.segments.win_back.length?fmtH(`div`,null,fmtH(`p`,{className:`fai-sub`},`Win back (repeat customers quiet for 4+ months):`),fmtH(`ul`,{className:`fai-mini`},...i.segments.win_back.slice(0,5).map(c=>fmtH(`li`,{key:c.email},c.email,fmtH(`span`,null,`${c.bookings} trips · ${faiMoney(c.value)} · ${c.days_since} days ago`))))):null)),
  i.cross_sell.count?faiCard(`Sell a hotel`,`Flyers with a trip coming up and no hotel booked`,fmtH(`table`,{className:`fai-table`},fmtH(`thead`,null,fmtH(`tr`,null,fmtH(`th`,null,`Booking`),fmtH(`th`,null,`Traveller`),fmtH(`th`,null,`To`),fmtH(`th`,null,`Date`))),fmtH(`tbody`,null,...i.cross_sell.list.map(r=>fmtH(`tr`,{key:r.booking_id},fmtH(`td`,null,r.booking_code),fmtH(`td`,null,r.email),fmtH(`td`,null,r.destination||`–`),fmtH(`td`,null,r.travel_date)))))):null)}

function FaiTicketing({d,setD}){
 let[s,setS]=(0,x.useState)(()=>JSON.parse(JSON.stringify(d.settings))),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
 let at=s.auto_ticketing;let set=(k,v)=>setS(p=>({...p,auto_ticketing:{...p.auto_ticketing,[k]:v}}));
 let save=async()=>{setM(null);try{let r=await K.put(`/admin/ai/settings`,{auto_ticketing:{...at,retry_minutes:String(at.retry_minutes).split(/[,\s]+/).filter(Boolean).map(Number)},smart_ranking:!!s.smart_ranking,workflows_enabled:!!s.workflows_enabled,daily_briefing:s.daily_briefing});setD(p=>({...p,settings:r.data.data}));setM({ok:!0,text:`Saved. The robot checks every minute.`})}catch(e){setM({ok:!1,text:faiErr(e)})}};
 let run=async()=>{setBusy(!0);setM(null);try{let r=await K.post(`/admin/ai/run-now`);let t=r.data.data;setD(p=>({...p,queue:t.queue,runs:t.runs}));setM({ok:!0,text:`Checked ${t.checked}: ${t.ticketed} ticketed, ${t.retrying} will retry, ${t.gave_up} handed to staff. Rules: ${t.rule_actions} actions.`})}catch(e){setM({ok:!1,text:faiErr(e)})}setBusy(!1)};
 let stateLbl={waiting:`Waiting`,retrying:`Retrying`,gave_up:`Handed to staff`};
 return fmtH(`div`,{className:`fai-stack`},
  faiCard(`Auto-ticketing robot`,`Paid but not ticketed? It asks the supplier again, on its own.`,
   fmtH(`p`,{className:`fai-sub`},`When a supplier refuses or times out after the customer has paid, the booking is retried on a back-off schedule. Before each try the robot asks the supplier whether it was ticketed after all, so nothing is issued twice. Success = ticketed, customer gets the e-ticket, cashback and commission are paid.`),
   fmtH(`div`,{className:`fai-form`},
    fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!at.enabled,onChange:e=>set(`enabled`,e.target.checked),"data-testid":`fai-at-enabled`}),`Retry paid bookings automatically`),
    fmtH(`label`,null,`Attempts`,fmtH(`input`,{type:`number`,min:1,max:10,value:at.max_attempts,onChange:e=>set(`max_attempts`,Number(e.target.value))})),
    fmtH(`label`,null,`Wait before each attempt (minutes)`,fmtH(`input`,{value:Array.isArray(at.retry_minutes)?at.retry_minutes.join(`, `):at.retry_minutes,onChange:e=>set(`retry_minutes`,e.target.value)})),
    fmtH(`label`,null,`Confirmed but not ticketed counts as stuck after (minutes)`,fmtH(`input`,{type:`number`,min:2,value:at.stuck_after_minutes,onChange:e=>set(`stuck_after_minutes`,Number(e.target.value))})),
    fmtH(`label`,null,`After the last attempt`,fmtH(`select`,{value:at.give_up_action,onChange:e=>set(`give_up_action`,e.target.value)},fmtH(`option`,{value:`alert`},`Alert staff (issue by hand or refund on Failed bookings)`),fmtH(`option`,{value:`refund`},`Refund the customer automatically`)))),
   fmtH(`div`,{className:`fai-form`},
    fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!s.smart_ranking,onChange:e=>setS(p=>({...p,smart_ranking:e.target.checked}))}),`"Recommended" score on flight results (price, journey time, stops, timing, what travellers choose)`),
    fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!s.workflows_enabled,onChange:e=>setS(p=>({...p,workflows_enabled:e.target.checked}))}),`Run workflow rules`),
    fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!s.daily_briefing?.enabled,onChange:e=>setS(p=>({...p,daily_briefing:{...p.daily_briefing,enabled:e.target.checked}}))}),`Email the morning briefing to the alert list at`,fmtH(`select`,{value:s.daily_briefing?.hour??8,onChange:e=>setS(p=>({...p,daily_briefing:{...p.daily_briefing,hour:Number(e.target.value)}})),style:{width:`5.5rem`,marginLeft:`6px`}},...Array.from({length:24},(_,h)=>fmtH(`option`,{key:h,value:h},`${String(h).padStart(2,`0`)}:00`))))),
   fmtH(`div`,{className:`fai-row`},fmtH(`button`,{type:`button`,className:`fai-btn`,onClick:save,"data-testid":`fai-save-settings`},`Save`),fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:run,disabled:busy},busy?`Checking…`:`Run now`)),fmtH(FaiMsg,{m})),
  faiCard(`Queue`,`Bookings the robot is working on`,d.queue.length?fmtH(`table`,{className:`fai-table`,"data-testid":`fai-queue`},fmtH(`thead`,null,fmtH(`tr`,null,fmtH(`th`,null,`Booking`),fmtH(`th`,null,`Service`),fmtH(`th`,null,`Amount`),fmtH(`th`,null,`State`),fmtH(`th`,null,`Attempts`),fmtH(`th`,null,`Next try`),fmtH(`th`,null,`Last error`))),
   fmtH(`tbody`,null,...d.queue.map(q=>fmtH(`tr`,{key:q.id},fmtH(`td`,null,q.booking_code),fmtH(`td`,null,faiSvc[q.module]||q.module),fmtH(`td`,null,faiMoney(q.amount)),fmtH(`td`,null,faiPill(stateLbl[q.state]||q.state,q.state)),fmtH(`td`,null,q.attempts),fmtH(`td`,null,q.state===`gave_up`?`–`:faiWhen(q.next_at)),fmtH(`td`,{className:`fai-err`},q.last_error||`–`))))):fmtH(`p`,{className:`fmt-muted`},`Nothing waiting. Every paid booking is ticketed.`)),
  faiCard(`Activity`,`What the robot and the rules did`,fmtH(FaiRuns,{runs:d.runs})))}
function FaiRuns({runs}){return runs.length?fmtH(`ul`,{className:`fai-log`},...runs.map(r=>fmtH(`li`,{key:r.id},fmtH(`time`,null,faiWhen(r.at)),faiPill(r.kind===`auto_ticketing`?`Robot`:r.kind===`rule`?`Rule`:`Briefing`,r.kind),faiPill(r.outcome,r.outcome),r.booking_code&&fmtH(`b`,null,r.booking_code),fmtH(`span`,null,r.summary)))):fmtH(`p`,{className:`fmt-muted`},`Nothing yet.`)}

var faiBlankRule={name:``,trigger:`booking_paid`,is_enabled:!0,conditions:{international:`any`},actions:[{type:`message_customer`,channels:[`email`],subject:``,body:``}]};
function FaiRuleEditor({meta,rule,onDone,onCancel}){
 let[r,setR]=(0,x.useState)(()=>JSON.parse(JSON.stringify(rule||faiBlankRule))),[m,setM]=(0,x.useState)(null);
 let c=r.conditions||{},setC=(k,v)=>setR(p=>({...p,conditions:{...p.conditions,[k]:v}}));
 let setA=(i,k,v)=>setR(p=>({...p,actions:p.actions.map((a,j)=>j===i?{...a,[k]:v}:a)}));
 let trg=meta.triggers[r.trigger]||{};
 let toggle=(arr,v)=>(arr||[]).includes(v)?(arr||[]).filter(x=>x!==v):[...(arr||[]),v];
 let save=async()=>{setM(null);try{let body={name:r.name,trigger:r.trigger,is_enabled:!!r.is_enabled,conditions:{...c,min_amount:c.min_amount===``?null:c.min_amount,max_amount:c.max_amount===``?null:c.max_amount},actions:r.actions};r.id?await K.put(`/admin/ai/rules/${r.id}`,body):await K.post(`/admin/ai/rules`,body);onDone()}catch(e){setM({ok:!1,text:faiErr(e)})}};
 return fmtH(`div`,{className:`fai-editor`,"data-testid":`fai-rule-editor`},
  fmtH(`div`,{className:`fai-form`},
   fmtH(`label`,null,`Name`,fmtH(`input`,{value:r.name,onChange:e=>setR(p=>({...p,name:e.target.value})),placeholder:`e.g. Remind customers to pay`})),
   fmtH(`label`,null,`When`,fmtH(`select`,{value:r.trigger,onChange:e=>setR(p=>({...p,trigger:e.target.value}))},...Object.entries(meta.triggers).map(([k,t])=>fmtH(`option`,{key:k,value:k},t.label)))),
   trg.timed&&fmtH(`label`,null,`How many ${trg.unit}`,fmtH(`input`,{type:`number`,min:0,value:c.wait??``,onChange:e=>setC(`wait`,e.target.value===``?``:Number(e.target.value))}))),
  fmtH(`p`,{className:`fai-sub`},trg.help),
  fmtH(`fieldset`,{className:`fai-fs`},fmtH(`legend`,null,`Only if (leave empty for all)`),
   fmtH(`div`,{className:`fai-chips`},...Object.entries(faiSvc).map(([k,l])=>fmtH(`button`,{key:k,type:`button`,className:(c.modules||[]).includes(k)?`on`:``,onClick:()=>setC(`modules`,toggle(c.modules,k))},l))),
   fmtH(`div`,{className:`fai-chips`},...Object.entries(faiChannels).map(([k,l])=>fmtH(`button`,{key:k,type:`button`,className:(c.channels||[]).includes(k)?`on`:``,onClick:()=>setC(`channels`,toggle(c.channels,k))},l))),
   fmtH(`div`,{className:`fai-form`},
    fmtH(`label`,null,`Amount at least (₹)`,fmtH(`input`,{type:`number`,min:0,value:c.min_amount??``,onChange:e=>setC(`min_amount`,e.target.value)})),
    fmtH(`label`,null,`Amount at most (₹)`,fmtH(`input`,{type:`number`,min:0,value:c.max_amount??``,onChange:e=>setC(`max_amount`,e.target.value)})),
    fmtH(`label`,null,`Domestic / international`,fmtH(`select`,{value:c.international||`any`,onChange:e=>setC(`international`,e.target.value)},fmtH(`option`,{value:`any`},`Both`),fmtH(`option`,{value:`no`},`Domestic only`),fmtH(`option`,{value:`yes`},`International only`))),
    fmtH(`label`,null,`Fraud score at least`,fmtH(`input`,{type:`number`,min:0,max:100,value:c.min_risk_score??``,onChange:e=>setC(`min_risk_score`,e.target.value===``?``:Number(e.target.value))})))),
  fmtH(`fieldset`,{className:`fai-fs`},fmtH(`legend`,null,`Then`),
   ...r.actions.map((a,i)=>fmtH(`div`,{key:i,className:`fai-action`},
    fmtH(`div`,{className:`fai-row`},fmtH(`select`,{value:a.type,onChange:e=>setA(i,`type`,e.target.value)},...Object.entries(meta.actions).map(([k,l])=>fmtH(`option`,{key:k,value:k},l))),r.actions.length>1&&fmtH(`button`,{type:`button`,className:`fai-x`,"aria-label":`Remove this action`,onClick:()=>setR(p=>({...p,actions:p.actions.filter((_,j)=>j!==i)}))},`✕`)),
    a.type===`message_customer`&&fmtH(`div`,{className:`fai-form`},
     fmtH(`div`,{className:`fai-chips`},...[`email`,`sms`,`whatsapp`].map(ch=>fmtH(`button`,{key:ch,type:`button`,className:(a.channels||[]).includes(ch)?`on`:``,onClick:()=>setA(i,`channels`,toggle(a.channels,ch))},ch===`sms`?`SMS`:ch===`whatsapp`?`WhatsApp`:`Email`))),
     fmtH(`label`,null,`Subject (email)`,fmtH(`input`,{value:a.subject||``,onChange:e=>setA(i,`subject`,e.target.value)})),
     fmtH(`label`,{className:`wide`},`Message`,fmtH(`textarea`,{rows:3,value:a.body||``,onChange:e=>setA(i,`body`,e.target.value)})),
     fmtH(`p`,{className:`fai-sub wide`},`Placeholders: `+meta.placeholders.map(p=>`{{${p}}}`).join(` `))),
    a.type===`alert_staff`&&fmtH(`label`,null,`Alert text`,fmtH(`input`,{value:a.text||``,onChange:e=>setA(i,`text`,e.target.value)})),
    a.type===`tag`&&fmtH(`label`,null,`Tag`,fmtH(`input`,{value:a.tag||``,onChange:e=>setA(i,`tag`,e.target.value)})),
    a.type===`create_ticket`&&fmtH(`div`,{className:`fai-form`},fmtH(`label`,null,`Ticket subject`,fmtH(`input`,{value:a.subject||``,onChange:e=>setA(i,`subject`,e.target.value)})),fmtH(`label`,null,`Priority`,fmtH(`select`,{value:a.priority||`normal`,onChange:e=>setA(i,`priority`,e.target.value)},fmtH(`option`,{value:`low`},`Low`),fmtH(`option`,{value:`normal`},`Normal`),fmtH(`option`,{value:`high`},`High`)))))),
   r.actions.length<6&&fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>setR(p=>({...p,actions:[...p.actions,{type:`alert_staff`,text:``}]}))},`+ Add action`)),
  fmtH(`div`,{className:`fai-row`},fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!r.is_enabled,onChange:e=>setR(p=>({...p,is_enabled:e.target.checked}))}),`On`),fmtH(`button`,{type:`button`,className:`fai-btn`,onClick:save,"data-testid":`fai-rule-save`},`Save rule`),fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:onCancel},`Cancel`)),fmtH(FaiMsg,{m}))}
function FaiWorkflows(){
 let[data,setData]=(0,x.useState)(null),[edit,setEdit]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[prev,setPrev]=(0,x.useState)({});
 let load=async()=>{try{let r=await K.get(`/admin/ai/rules`);setData(r.data)}catch(e){setM({ok:!1,text:faiErr(e)})}};
 (0,x.useEffect)(()=>{load()},[]);
 if(!data)return fmtH(`p`,{className:`fmt-muted`},m?m.text:`Loading rules…`);
 let meta=data.meta;
 let install=async(rc)=>{setM(null);try{await K.post(`/admin/ai/rules`,{recipe:rc});await load();setM({ok:!0,text:`Added, switched off. Check the text, then turn it on.`})}catch(e){setM({ok:!1,text:faiErr(e)})}};
 let flip=async(r)=>{await K.put(`/admin/ai/rules/${r.id}`,{is_enabled:!r.is_enabled});load()};
 let del=async(r)=>{if(!confirm(`Delete the rule "${r.name}"?`))return;await K.delete(`/admin/ai/rules/${r.id}`);load()};
 let test=async(r)=>{let x2=await K.post(`/admin/ai/rules/${r.id}/preview`);setPrev(p=>({...p,[r.id]:x2.data.data}))};
 let describe=r=>{let c=r.conditions||{},bits=[];c.modules?.length&&bits.push(c.modules.map(k=>faiSvc[k]||k).join(`/`));c.channels?.length&&bits.push(c.channels.map(k=>faiChannels[k]||k).join(`/`));c.min_amount&&bits.push(`≥ `+faiMoney(c.min_amount));c.max_amount&&bits.push(`≤ `+faiMoney(c.max_amount));c.international&&c.international!==`any`&&bits.push(c.international===`yes`?`international`:`domestic`);c.min_risk_score&&bits.push(`fraud score ≥ ${c.min_risk_score}`);let t=meta.triggers[r.trigger];return`${t?.label||r.trigger}${t?.timed?` (${c.wait??0} ${t.unit})`:``}${bits.length?` · `+bits.join(`, `):``} → ${(r.actions||[]).map(a=>meta.actions[a.type]?.split(` (`)[0]||a.type).join(`, `)}`};
 if(edit)return faiCard(edit.id?`Edit rule`:`New rule`,null,fmtH(FaiRuleEditor,{meta,rule:edit===`new`?null:edit,onDone:()=>{setEdit(null);load()},onCancel:()=>setEdit(null)}));
 return fmtH(`div`,{className:`fai-stack`},
  faiCard(`Ready-made automations`,`Add one, read it, switch it on`,fmtH(`div`,{className:`fai-recipes`},...meta.recipes.map(rc=>fmtH(`div`,{key:rc.recipe,className:`fai-recipe`},fmtH(`b`,null,rc.name),fmtH(`span`,null,meta.triggers[rc.trigger]?.label),rc.installed?faiPill(`Added`,`done`):fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>install(rc.recipe),"data-testid":`fai-recipe-${rc.recipe}`},`Add`)))),fmtH(FaiMsg,{m})),
  faiCard(`Your rules`,`Each rule acts once per booking`,
   fmtH(`div`,{className:`fai-row`},fmtH(`button`,{type:`button`,className:`fai-btn`,onClick:()=>setEdit(`new`),"data-testid":`fai-new-rule`},`+ New rule`)),
   data.data.length?fmtH(`ul`,{className:`fai-rules`,"data-testid":`fai-rules`},...data.data.map(r=>fmtH(`li`,{key:r.id,className:r.is_enabled?`on`:``},
    fmtH(`label`,{className:`fai-switch`,title:r.is_enabled?`On`:`Off`},fmtH(`input`,{type:`checkbox`,checked:!!r.is_enabled,onChange:()=>flip(r),"aria-label":`Switch ${r.name} ${r.is_enabled?`off`:`on`}`}),fmtH(`i`,null)),
    fmtH(`div`,{className:`fai-rule-b`},fmtH(`b`,null,r.name),fmtH(`span`,null,describe(r)),fmtH(`small`,null,`Ran ${r.run_count} times${r.last_run_at?` · last `+faiWhen(r.last_run_at):``}`),prev[r.id]&&fmtH(`small`,{className:`fai-prev`},`Last ${prev[r.id].days} days: would have acted on ${prev[r.id].matches} bookings${prev[r.id].examples.length?` (e.g. `+prev[r.id].examples.map(e=>e.booking_code).join(`, `)+`)`:``}.`)),
    fmtH(`div`,{className:`fai-rule-a`},fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>test(r)},`Test on past bookings`),fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>setEdit(r)},`Edit`),fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>del(r)},`Delete`))))):fmtH(`p`,{className:`fmt-muted`},`No rules yet. Add a ready-made one above or make your own.`)))}

function FaiAsk({examples}){
 let[q,setQ]=(0,x.useState)(``),[res,setRes]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[m,setM]=(0,x.useState)(null);
 let ask=async(text)=>{let t=(text??q).trim();if(t.length<3)return;setQ(t);setBusy(!0);setM(null);try{let r=await K.post(`/admin/ai/ask`,{question:t});setRes(r.data.data)}catch(e){setM({ok:!1,text:faiErr(e)})}setBusy(!1)};
 return fmtH(`div`,{className:`fai-stack`},
  faiCard(`Ask your data`,`Plain English questions about bookings, sales, margin, failures and routes`,
   fmtH(`form`,{className:`fai-ask`,onSubmit:e=>{e.preventDefault();ask()}},fmtH(`input`,{value:q,onChange:e=>setQ(e.target.value),placeholder:`e.g. Sales by service last month`,"aria-label":`Your question`,"data-testid":`fai-ask-input`}),fmtH(`button`,{type:`submit`,className:`fai-btn`,disabled:busy},busy?`Working…`:`Ask`)),
   fmtH(`div`,{className:`fai-chips`},...examples.map(ex=>fmtH(`button`,{key:ex,type:`button`,onClick:()=>ask(ex)},ex))),fmtH(FaiMsg,{m})),
  res&&faiCard(null,null,fmtH(`p`,{className:`fai-answer`,"data-testid":`fai-answer`},res.answer),
   fmtH(`p`,{className:`fai-sub`},`Understood as: ${res.metric_label}${res.plan.group?` by `+res.plan.group:``}${res.plan.modules?.length?` · `+res.plan.modules.map(k=>faiSvc[k]||k).join(`, `):``} · ${res.plan.from} to ${res.plan.to}${res.plan.by_ai?` (with your AI model)`:``}`),
   res.rows?.length?(res.chart===`line`?fmtH(FaiForecastChart,{hist:res.rows.map(r=>({date:r.label,v:r.value})),fc:{v:[],days:[res.rows[res.rows.length-1].label]},metric:`v`,money:res.money}):fmtH(FaiBars,{rows:res.rows,money:res.money})):null))}

/* fyndmytrip assistant admin layer: several AI services in turn, the assistant's name, questions to answer */
function FaiProvider({d,setD,isSuper}){
 let presets=d.ai.presets||{},keys=Object.keys(presets);
 let toRows=ai=>(ai.connections||[]).map(c=>({...c,key:``}));
 let[rows,setRows]=(0,x.useState)(()=>toRows(d.ai)),[use,setUse]=(0,x.useState)(()=>({use_for_chat:d.ai.use_for_chat,use_for_insights:d.ai.use_for_insights})),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
 let set=(i,k,v)=>setRows(r=>r.map((x2,j)=>j===i?{...x2,[k]:v}:x2));
 let move=(i,by)=>setRows(r=>{let n=[...r],j=i+by;if(j<0||j>=n.length)return r;[n[i],n[j]]=[n[j],n[i]];return n});
 let add=()=>setRows(r=>{let used=r.map(x2=>x2.preset),k=[`cerebras`,`groq`,`gemini`,`openrouter`].find(k2=>!used.includes(k2))||`custom`;return[...r,{id:``,preset:k,model:``,base_url:``,key:``,on:!0,has_key:!1}]});
 let state=r=>!r.on?[`Off`,``]:r.resting_until?[`Resting until `+faiWhen(r.resting_until),`warn`]:(!r.has_key&&!r.key&&r.preset!==`custom`)?[`Needs a key`,`warn`]:(!r.model&&!presets[r.preset]?.model)?[`Needs a model name`,`warn`]:[`Ready`,`done`];
 let save=async()=>{setM(null);setBusy(!0);try{let body={...use,connections:rows.map(r=>({...(r.id?{id:r.id}:{}),preset:r.preset,model:r.model||``,base_url:presets[r.preset]?.needs_address?r.base_url||``:``,on:!!r.on,...(r.key?{api_key:r.key}:{})}))};let res=await K.put(`/admin/ai/provider`,body);setD(x2=>({...x2,ai:res.data.data}));setRows(toRows(res.data.data));setM({ok:!0,text:res.data.data.active?`Saved. Messages go to the first ready service; when its free limit runs out, the next one answers.`:`Saved. Built-in rules only (free).`})}catch(e){setM({ok:!1,text:faiErr(e)})}setBusy(!1)};
 let test=async()=>{setM(null);setBusy(!0);try{let r=await K.post(`/admin/ai/provider/test`);setM({ok:!0,text:r.data.message})}catch(e){setM({ok:!1,text:e?.response?.data?.message||faiErr(e)})}setBusy(!1)};
 return faiCard(`Your AI services (optional)`,`Nothing here is required. No subscription is ever needed.`,
  fmtH(`p`,{className:`fai-sub`},`Add one or more AI services, in the order to try them. Each message goes to the first one that is ready; when its free limit runs out or it is busy, the next one answers, and if all are resting the built-in rules answer. You create each key yourself on the service's own website.`),
  fmtH(`p`,{className:`fai-sub`},`Before anything is sent to an AI service, email addresses, phone numbers and booking codes are hidden. Prices, fees, refunds and bookings always come from your own data, never from the AI.`),
  d.ai.env_fallback&&fmtH(`p`,{className:`fai-msg ok`},`A Gemini key is set in the server .env file and is in use until you add services here.`),
  rows.length?fmtH(`ol`,{className:`fai-svc`,"data-testid":`fai-services`},...rows.map((r,i)=>{let p=presets[r.preset]||{},[st,tone]=state(r);return fmtH(`li`,{key:(r.id||`new`)+i},
   fmtH(`div`,{className:`fai-row`},fmtH(`b`,null,`${i+1}.`),
    fmtH(`select`,{value:r.preset,onChange:e=>set(i,`preset`,e.target.value),disabled:!isSuper,"aria-label":`AI service ${i+1}`},...keys.map(k=>fmtH(`option`,{key:k,value:k},presets[k].label))),
    faiPill(st,tone),
    isSuper&&fmtH(`span`,{className:`fai-svc-a`},fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>move(i,-1),disabled:i===0,"aria-label":`Try earlier`},`↑`),fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>move(i,1),disabled:i===rows.length-1,"aria-label":`Try later`},`↓`),fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>setRows(x2=>x2.filter((_,j)=>j!==i))},`Remove`))),
   fmtH(`small`,{className:`fai-sub`},p.free||``),
   fmtH(`div`,{className:`fai-form`},
    p.needs_address&&fmtH(`label`,null,`API address`,fmtH(`input`,{value:r.base_url||``,onChange:e=>set(i,`base_url`,e.target.value),placeholder:`http://your-server:11434/v1`,disabled:!isSuper})),
    fmtH(`label`,null,`Model`,fmtH(`input`,{value:r.model===p.model?``:r.model||``,onChange:e=>set(i,`model`,e.target.value),placeholder:p.model||`model name from the service`,disabled:!isSuper})),
    fmtH(`label`,null,`API key ${r.has_key?`(saved ${r.key_hint||``}; leave blank to keep)`:``}`,fmtH(`input`,{type:`password`,autoComplete:`off`,value:r.key,onChange:e=>set(i,`key`,e.target.value),disabled:!isSuper})),
    fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!r.on,onChange:e=>set(i,`on`,e.target.checked),disabled:!isSuper}),`Use this service`)))})):fmtH(`p`,{className:`fmt-muted`},`No AI service yet: the built-in rules answer everything.`),
  isSuper&&rows.length<8&&fmtH(`div`,{className:`fai-row`},fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:add,"data-testid":`fai-add-service`},`+ Add an AI service`)),
  fmtH(`div`,{className:`fai-row`},
   fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!use.use_for_chat,onChange:e=>setUse(u=>({...u,use_for_chat:e.target.checked})),disabled:!isSuper}),`Travel assistant (website, app, WhatsApp, calls)`),
   fmtH(`label`,{className:`fai-check`},fmtH(`input`,{type:`checkbox`,checked:!!use.use_for_insights,onChange:e=>setUse(u=>({...u,use_for_insights:e.target.checked})),disabled:!isSuper}),`Briefing and Ask your data`)),
  isSuper?fmtH(`div`,{className:`fai-row`},fmtH(`button`,{type:`button`,className:`fai-btn`,onClick:save,disabled:busy,"data-testid":`fai-provider-save`},`Save`),d.ai.active&&fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:test,disabled:busy},`Test each service`)):fmtH(`p`,{className:`fmt-muted`},`Only a super admin can change this.`),
  fmtH(FaiMsg,{m}))}

function FaiAssistant({isSuper}){
 let[s,setS]=(0,x.useState)(null),[q,setQ]=(0,x.useState)(null),[name,setName]=(0,x.useState)(``),[m,setM]=(0,x.useState)(null),[open,setOpen]=(0,x.useState)(null),[ans,setAns]=(0,x.useState)(``),[err,setErr]=(0,x.useState)(null);
 let load=async()=>{try{let[a,b]=await Promise.all([K.get(`/admin/assistant/settings`),K.get(`/admin/assistant/unanswered`)]);setS(a.data.data);setName(a.data.data.name||``);setQ(b.data.data)}catch(e){setErr(faiErr(e))}};
 (0,x.useEffect)(()=>{load()},[]);
 let saveName=async()=>{setM(null);try{let r=await K.put(`/admin/assistant/settings`,{name:name.trim()||null});setS(r.data.data);setM({ok:!0,text:name.trim()?`Saved. The assistant is called ${name.trim()} on the website, in the app, on WhatsApp and on calls.`:`Saved. The assistant is called by your brand name.`})}catch(e){setM({ok:!1,text:faiErr(e)})}};
 let addAnswer=async(question,list)=>{setM(null);try{await K.post(`/admin/assistant/answers`,{question,answer:ans});setQ(x2=>({...x2,[list]:x2[list].filter(r=>r.question!==question)}));setOpen(null);setAns(``);setM({ok:!0,text:`Added to your FAQ. The assistant uses this answer from now on.`})}catch(e){setM({ok:!1,text:faiErr(e)})}};
 let list=(rows,key,empty,label)=>rows.length?fmtH(`ul`,{className:`fai-qs`,"data-testid":`fai-${key}`},...rows.map(r=>fmtH(`li`,{key:r.question},
  fmtH(`div`,{className:`fai-row`},fmtH(`span`,{className:`fai-q`},`“${r.question}”`),faiPill(r.times>1?`${r.times} times`:`once`,``),fmtH(`small`,{className:`fmt-muted`},faiWhen(r.last_at)),
   fmtH(`button`,{type:`button`,className:`fmt-btn fmt-btn-ghost`,onClick:()=>{setOpen(open===key+r.question?null:key+r.question);setAns(``)}},label)),
  open===key+r.question&&fmtH(`div`,{className:`fai-form`},fmtH(`label`,{className:`wide`},`Your answer`,fmtH(`textarea`,{rows:3,value:ans,onChange:e=>setAns(e.target.value),maxLength:2000})),
   fmtH(`div`,{className:`fai-row`},fmtH(`button`,{type:`button`,className:`fai-btn`,onClick:()=>addAnswer(r.question,key),disabled:ans.trim().length<2},`Add to FAQ`)))))):fmtH(`p`,{className:`fmt-muted`},empty);
 if(err)return fmtH(`p`,{className:`fai-msg err`},err);
 if(!s||!q)return fmtH(`p`,{className:`fmt-muted`},`Loading…`);
 return fmtH(`div`,{className:`fai-stack`},
  faiCard(`Assistant name`,`One name everywhere`,
   fmtH(`p`,{className:`fai-sub`},`Shown in the website chat and the app, and used when it greets customers on WhatsApp and calls. Partner sites can set their own name; a partner without one shows its brand name.`),
   fmtH(`div`,{className:`fai-form`},fmtH(`label`,null,`Name`,fmtH(`input`,{value:name,onChange:e=>setName(e.target.value),maxLength:30,disabled:!isSuper,"data-testid":`fai-assistant-name`}))),
   isSuper?fmtH(`div`,{className:`fai-row`},fmtH(`button`,{type:`button`,className:`fai-btn`,onClick:saveName},`Save name`)):fmtH(`p`,{className:`fmt-muted`},`Only a super admin can change this.`)),
  faiCard(`Questions to answer`,`Last 30 days, most asked first`,
   fmtH(`p`,{className:`fai-sub`},`What customers asked that the assistant could not answer. Write an answer once and it goes into your FAQ (Admin settings → Banners, offers & FAQ), and the assistant uses it from then on.`),
   list(q.unanswered||[],`unanswered`,`Nothing unanswered in the last 30 days.`,`Answer`)),
  faiCard(`Answers the AI wrote`,`Check these from time to time`,
   fmtH(`p`,{className:`fai-sub`},`Questions your connected AI answered on its own. If one needs your official answer, add it here.`),
   list(q.ai_answered||[],`ai_answered`,`None yet.`,`Write our answer`)),
  fmtH(FaiMsg,{m}))}

function FmtAiAutomationPage(){
 let user=Xs(e=>e.auth.user),[tab,setTab]=(0,x.useState)(()=>{try{return sessionStorage.getItem(`fai-tab`)||`overview`}catch(_){return`overview`}}),[d,setD]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null);
 let load=async()=>{setErr(null);try{let r=await K.get(`/admin/ai/overview`);setD(r.data.data)}catch(e){setErr(faiErr(e))}};
 (0,x.useEffect)(()=>{load()},[]);
 let go=t=>{setTab(t);try{sessionStorage.setItem(`fai-tab`,t)}catch(_){}};
 let tabs=[[`overview`,`Insights`],[`ticketing`,`Auto-ticketing`],[`workflows`,`Workflows`],[`ask`,`Ask your data`],[`assistant`,`Travel assistant`],[`ai`,`Your AI (optional)`]];
 return fmtH(`div`,{className:`fai-page`,"data-testid":`fai-page`},
  fmtH(`header`,{className:`fai-head`},fmtH(`div`,null,fmtH(`h1`,null,`AI & automation`),fmtH(`p`,null,`Bookings that fix themselves, forecasts and ideas from your own data. Runs on your server: no subscription.`)),faiPill(d?.ai?.active?`Your AI model connected`:`Free built-in AI`,d?.ai?.active?`done`:`free`)),
  fmtH(`nav`,{className:`fai-tabs`,role:`tablist`},...tabs.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,role:`tab`,"aria-selected":tab===k,className:tab===k?`on`:``,onClick:()=>go(k),"data-testid":`fai-tab-${k}`},l))),
  err?fmtH(`p`,{className:`fai-msg err`},err):!d?fmtH(`p`,{className:`fmt-muted`},`Working out today's numbers…`):
  tab===`overview`?fmtH(FaiOverview,{d,reload:load}):tab===`ticketing`?fmtH(FaiTicketing,{d,setD}):tab===`workflows`?fmtH(FaiWorkflows,null):tab===`ask`?fmtH(FaiAsk,{examples:d.examples}):tab===`assistant`?fmtH(FaiAssistant,{isSuper:user?.role===`super_admin`}):fmtH(FaiProvider,{d,setD,isSuper:user?.role===`super_admin`}))}
