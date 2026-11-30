
// ---- /holiday-pricing: fixed, month-wise and date-range prices -------------------
var FA_OCC=[[`adult_sharing`,`Adult (sharing)`],[`adult_single`,`Adult (single)`],[`child_with_bed`,`Child with bed`],[`child_without_bed`,`Child no bed`],[`infant`,`Infant`]];
var FA_MON=[`Jan`,`Feb`,`Mar`,`Apr`,`May`,`Jun`,`Jul`,`Aug`,`Sep`,`Oct`,`Nov`,`Dec`];
function FaHolidayPricing(){
 kY(`Holiday pricing`);
 let init=faQS(),[pid,setPid]=(0,x.useState)(init.package?Number(init.package):null),[term,setTerm]=(0,x.useState)(``),[dq,setDq]=(0,x.useState)(``);
 (0,x.useEffect)(()=>{let t=setTimeout(()=>setDq(term),300);return()=>clearTimeout(t)},[term]);
 let list=zi({queryKey:[`fa-pkgs`,dq],queryFn:async()=>(await K.get(`/holiday-packages`,{params:faClean({q:dq,per_page:100})})).data,placeholderData:p=>p});
 let pk=list.data&&list.data.data||[];
 (0,x.useEffect)(()=>{!pid&&pk.length&&setPid(pk[0].id)},[pk.length]);
 (0,x.useEffect)(()=>{pid&&faSyncUrl({package:pid})},[pid]);
 return fmtH(`div`,{className:`fa`,"data-testid":`fa-holiday-pricing`},
  fmtH(`div`,{className:`fa-head`},fmtH(`div`,null,fmtH(`h1`,null,`Holiday pricing`),fmtH(`p`,null,`Price each package at one fixed price, or by season: a price for each month, plus date ranges for festivals and peak weeks that override the month. Quotes and bookings use the price of the travel date.`))),
  fmtH(`div`,{className:`fa-split`},
   fmtH(`div`,{className:`fa-card`,style:{display:`flex`,flexDirection:`column`,gap:`10px`}},fmtH(`input`,{className:`fa-in`,type:`search`,placeholder:`Search packages`,"aria-label":`Search packages`,value:term,onChange:e=>setTerm(e.target.value)}),
    fmtH(`div`,{className:`fa-plist`},list.isLoading?fmtH(`div`,{className:`fa-skel`}):pk.length?pk.map(p=>fmtH(`button`,{key:p.id,type:`button`,className:`fa-pitem`,"aria-current":p.id===pid,onClick:()=>setPid(p.id)},fmtH(`b`,null,p.name),fmtH(`small`,null,[p.destination_city,p.destination_country].filter(Boolean).join(`, `)+` · from ${p.currency||`INR`} ${faNum(p.sell_price)}`))):fmtH(`p`,{className:`fa-muted`},`No packages found.`))),
   pid?fmtH(FaRateEditor,{key:pid,id:pid}):fmtH(`div`,{className:`fa-card fa-empty`},`Choose a package.`)))}
function FaRateEditor({id}){let qy=zi({queryKey:[`fa-rates`,id],queryFn:async()=>(await K.get(`/holiday-packages/${id}/rates`)).data.data});
 let[mode,setMode]=(0,x.useState)(`fixed`),[rates,setRates]=(0,x.useState)([]),[m,setM]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1),[dirty,setDirty]=(0,x.useState)(!1);
 (0,x.useEffect)(()=>{if(qy.data){setMode(qy.data.pricing_mode);setRates((qy.data.rates||[]).map(r=>({...r,prices:r.prices||{}})));setDirty(!1)}},[qy.data]);
 let d=qy.data;if(!d)return fmtH(`div`,{className:`fa-card`},qy.error?faMsg({ok:!1,text:faErr(qy.error)}):fmtH(`div`,{className:`fa-skel`,style:{height:`200px`}}));
 let upd=(i,p)=>{setRates(r=>r.map((x2,j)=>j===i?{...x2,...p}:x2));setDirty(!0)};
 let add=t=>{setRates(r=>[...r,t===`month`?{label:`Peak season`,rate_type:`month`,months:[],adjustment:`percent`,adjustment_value:10,prices:{},is_active:!0}:{label:`Festival week`,rate_type:`dates`,date_from:``,date_to:``,adjustment:`price`,adjustment_value:0,prices:{},is_active:!0}]);setDirty(!0);setMode(`seasonal`)};
 let save=async()=>{setBusy(!0);setM(null);try{await K.put(`/holiday-packages/${id}/rates`,{pricing_mode:mode,rates:rates.map(r=>({label:r.label,rate_type:r.rate_type,months:r.rate_type===`month`?r.months:null,date_from:r.rate_type===`dates`?r.date_from:null,date_to:r.rate_type===`dates`?r.date_to:null,adjustment:r.adjustment,adjustment_value:r.adjustment===`price`?0:Number(r.adjustment_value)||0,prices:r.adjustment===`price`?Object.fromEntries(Object.entries(r.prices||{}).filter(([,v])=>v!==``&&v!=null).map(([k,v])=>[k,Number(v)])):null,is_active:!!r.is_active}))});await qy.refetch();setM({ok:!0,text:`Prices saved. New quotes and bookings use them now.`})}catch(e){setM({ok:!1,text:faErr(e)})}setBusy(!1)};
 let cal=d.calendar,vals=cal.months.map(c=>Number(c.sell_price)),mx=Math.max(...vals,1),mn=Math.min(...vals),cur=d.package.currency||`INR`;
 return fmtH(`div`,{style:{display:`flex`,flexDirection:`column`,gap:`14px`,minWidth:0}},
  fmtH(`div`,{className:`fa-card`},fmtH(`div`,{className:`fa-card-h`},fmtH(`div`,null,fmtH(`h2`,null,d.package.name),fmtH(`small`,null,d.package.destination)),fmtH(FaSeg,{items:[[`fixed`,`Fixed price`],[`seasonal`,`Seasonal (month & dates)`]],value:mode,onChange:v=>{setMode(v);setDirty(!0)},label:`Pricing`})),
   fmtH(`p`,{className:`fa-muted`},`Base prices per person (from the package, before your sales margin):`),
   fmtH(`div`,{className:`fa-row`,style:{marginTop:`6px`}},d.tiers.map(t=>fmtH(`span`,{key:t.occupancy_type,className:`fa-chip`},(FA_OCC.find(o=>o[0]===t.occupancy_type)||[0,t.occupancy_type])[1]+`: `,fmtH(`b`,null,`${cur} ${faNum(t.sell_price)}`))))),
  fmtH(`div`,{className:`fa-card`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Next 12 months`),fmtH(`small`,null,mode===`fixed`?`Fixed price: every month is the same`:`Green = cheapest month, orange = most expensive`)),
   fmtH(`div`,{className:`fa-cal`,"data-testid":`fa-price-cal`},cal.months.map((c,i)=>fmtH(`div`,{key:c.month,className:vals[i]===mn&&mn!==mx?`low`:vals[i]===mx&&mn!==mx?`hi`:``,title:`${c.label}: ${cur} ${faNum(c.sell_price)}${c.season?` (${c.season})`:``}`},fmtH(`b`,null,faMoney(c.sell_price,!0).replace(`₹`,``)),fmtH(`i`,{style:{height:Math.max(6,vals[i]/mx*120)+`px`}}),fmtH(`span`,null,c.label.slice(0,3))))),
   cal.ranges.length>0&&fmtH(`ul`,{className:`fa-legend`},cal.ranges.map(r=>fmtH(`li`,{key:r.label+r.from},fmtH(`i`,{style:{background:`#f97316`}}),`${r.label}: ${faDate(r.from)} – ${faDate(r.to)} · `,fmtH(`b`,null,`${cur} ${faNum(r.sell_price)}`))))),
  fmtH(`div`,{className:`fa-card`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Seasons and price changes`),fmtH(`div`,{className:`fa-row`},fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>add(`month`)},`+ Month price`),fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>add(`dates`)},`+ Date range price`))),
   mode===`fixed`&&rates.length>0&&fmtH(`p`,{className:`fa-msg err`},`Fixed price is on, so these seasons are saved but not used. Switch to Seasonal to use them.`),
   fmtH(`div`,{style:{display:`flex`,flexDirection:`column`,gap:`10px`}},rates.length?rates.map((r,i)=>fmtH(`div`,{key:i,className:`fa-rate`,"data-testid":`fa-rate`},
    fmtH(`div`,{className:`fa-row`},fmtH(`input`,{className:`fa-in`,style:{flex:`1 1 200px`},value:r.label,"aria-label":`Season name`,onChange:e=>upd(i,{label:e.target.value})}),
     fmtH(FaSeg,{items:[[`month`,`Months`],[`dates`,`Dates`]],value:r.rate_type,onChange:v=>upd(i,{rate_type:v}),label:`Applies to`}),
     fmtH(`button`,{type:`button`,role:`switch`,className:`fa-sw`,"aria-checked":!!r.is_active,"aria-label":`Active`,onClick:()=>upd(i,{is_active:!r.is_active})}),
     fmtH(`button`,{type:`button`,className:`fa-btn sm dan`,onClick:()=>{setRates(x2=>x2.filter((_,j)=>j!==i));setDirty(!0)}},`Remove`)),
    r.rate_type===`month`?fmtH(`div`,{className:`fa-months`},FA_MON.map((mm,mi)=>fmtH(`button`,{key:mm,type:`button`,"aria-pressed":(r.months||[]).includes(mi+1),onClick:()=>upd(i,{months:(r.months||[]).includes(mi+1)?r.months.filter(v=>v!==mi+1):[...(r.months||[]),mi+1].sort((a,b)=>a-b)})},mm))):
     fmtH(`div`,{className:`fa-row`},fmtH(`input`,{type:`date`,className:`fa-in`,"aria-label":`From`,value:r.date_from||``,onChange:e=>upd(i,{date_from:e.target.value})}),fmtH(`span`,{className:`fa-muted`},`to`),fmtH(`input`,{type:`date`,className:`fa-in`,"aria-label":`To`,value:r.date_to||``,min:r.date_from||void 0,onChange:e=>upd(i,{date_to:e.target.value})})),
    fmtH(`div`,{className:`fa-row`},fmtH(FaSeg,{items:[[`percent`,`± %`],[`amount`,`± amount per person`],[`price`,`Set price`]],value:r.adjustment,onChange:v=>upd(i,{adjustment:v}),label:`Change`}),
     r.adjustment!==`price`&&fmtH(`input`,{className:`fa-in`,type:`number`,style:{width:`140px`},value:r.adjustment_value,"aria-label":r.adjustment===`percent`?`Percent`:`Amount`,onChange:e=>upd(i,{adjustment_value:e.target.value})}),
     r.adjustment!==`price`&&fmtH(`span`,{className:`fa-muted`},r.adjustment===`percent`?`% on the base price (use − for a discount)`:`${cur} per adult (children and infants pay their share; use − for a discount)`)),
    r.adjustment===`price`&&fmtH(`div`,{className:`fa-form`},FA_OCC.map(([k,l])=>fmtH(`label`,{key:k},l+(k===`adult_sharing`?` *`:` (optional)`),fmtH(`input`,{className:`fa-in`,type:`number`,min:0,placeholder:k===`adult_sharing`?`Required`:`From adult price`,value:(r.prices||{})[k]??``,onChange:e=>upd(i,{prices:{...(r.prices||{}),[k]:e.target.value}})}))),fmtH(`p`,{className:`fa-muted`,style:{gridColumn:`1/-1`,margin:0}},`Net (supplier) price per person. Your package margin is added on top, as for the base price.`)))):
    fmtH(`p`,{className:`fa-muted`},`No seasons yet. Add a month price (for example +20% in December) or a date range (for example Diwali week at a set price).`)),
   fmtH(`div`,{className:`fa-row`,style:{marginTop:`12px`}},fmtH(`button`,{type:`button`,className:`fa-btn pri`,disabled:busy||!dirty,onClick:save,"data-testid":`fa-rates-save`},busy?`Saving…`:`Save prices`),dirty&&fmtH(`span`,{className:`fa-muted`},`Unsaved changes`)),faMsg(m)))}

// ---- /automations: booking automations + AI risk ------------------------------------
function FaAutomations(){
 kY(`Automations`);
 let qy=zi({queryKey:[`fa-auto`],queryFn:async()=>(await K.get(`/automations`)).data.data});
 let[m,setM]=(0,x.useState)(null),[edit,setEdit]=(0,x.useState)(null),[prev,setPrev]=(0,x.useState)(null),[busy,setBusy]=(0,x.useState)(!1);
 let[lf,setLf]=(0,x.useState)({outcome:``,q:``}),[page,setPage]=(0,x.useState)(1),[per,setPer]=(0,x.useState)(25);
 let log=zi({queryKey:[`fa-auto-log`,lf,page,per],queryFn:async()=>(await K.get(`/automations/runs`,{params:{...faClean(lf),page,per_page:per}})).data,placeholderData:p=>p});
 let d=qy.data;
 let act=async(fn,ok)=>{setBusy(!0);setM(null);try{let r=await fn();await qy.refetch();await log.refetch();setM({ok:!0,text:typeof ok===`function`?ok(r):ok})}catch(e){setM({ok:!1,text:faErr(e)})}setBusy(!1)};
 if(!d)return fmtH(`div`,{className:`fa`},fmtH(`h1`,null,`Automations`),qy.error?faMsg({ok:!1,text:faErr(qy.error)}):fmtH(`div`,{className:`fa-skel`,style:{height:`200px`}}));
 let trig=Object.fromEntries(d.triggers.map(t=>[t.key,t])),actL=Object.fromEntries(d.actions.map(a=>[a.key,a.label]));
 let have=new Set(d.rules.map(r=>r.trigger+`|`+r.action));
 let condText=r=>Object.entries(r.conditions||{}).filter(([,v])=>v!==``&&v!=null&&!(Array.isArray(v)&&!v.length)).map(([k,v])=>`${faLabel(k)}: ${Array.isArray(v)?v.map(faModName).join(`, `):v}`).join(` · `);
 let st=d.stats;
 return fmtH(`div`,{className:`fa`,"data-testid":`fa-automations`},
  fmtH(`div`,{className:`fa-head`},fmtH(`div`,null,fmtH(`h1`,null,`Automations`),fmtH(`p`,null,`Rules that watch every booking and act for you: remind customers, alert your team, flag risky bookings with the AI risk score, and release unpaid holds. Everything runs on your own server every 5 minutes, with no AI subscription.`)),
   fmtH(`div`,{className:`fa-row`},fmtH(`button`,{type:`button`,className:`fa-btn`,disabled:busy,onClick:()=>act(()=>K.post(`/automations/run`),r=>`Ran ${r.data.data.rules} rule(s): ${r.data.data.actions} new action(s).`),"data-testid":`fa-auto-run`},`Run now`),fmtH(`button`,{type:`button`,className:`fa-btn pri`,onClick:()=>setEdit({name:``,trigger:`hold_expiring`,conditions:{minutes:30},action:`alert_staff`,action_params:{},is_active:!0})},`+ New rule`))),
  faMsg(m),
  fmtH(`div`,{className:`fa-kpis`},[[`Active rules`,st.active_rules],[`Actions (7 days)`,st.actions_7d],[`Alerts (7 days)`,st.alerts_7d],[`Done automatically`,st.done_7d],[`Failed`,st.failed_7d]].map(([l,v])=>fmtH(`div`,{key:l,className:`fa-kpi`},fmtH(`span`,null,l),fmtH(`b`,null,faNum(v))))),
  fmtH(`div`,{className:`fa-grid`},
   fmtH(`div`,{className:`fa-card fa-c8`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Your rules`),fmtH(`small`,null,`Each rule acts once per booking or request`)),
    fmtH(`div`,{style:{display:`flex`,flexDirection:`column`,gap:`8px`}},d.rules.length?d.rules.map(r=>fmtH(`div`,{key:r.id,className:`fa-rule`,"data-testid":`fa-rule`},
     fmtH(`div`,{style:{minWidth:0,flex:`1 1 260px`}},fmtH(`b`,null,r.name),fmtH(`p`,null,`When: ${trig[r.trigger]?trig[r.trigger].label:r.trigger}${condText(r)?` (${condText(r)})`:``} → ${actL[r.action]||r.action}`),fmtH(`p`,{className:`fa-muted`},`${faNum(r.actions_count)} action(s) so far${r.last_run_at?` · last run ${faDateTime(r.last_run_at)}`:``}`)),
     fmtH(`div`,{className:`fa-row`},fmtH(`button`,{type:`button`,role:`switch`,className:`fa-sw`,"aria-checked":!!r.is_active,"aria-label":`Rule on`,onClick:()=>act(()=>K.put(`/automations/${r.id}`,{is_active:!r.is_active}),r.is_active?`Rule paused.`:`Rule switched on.`)}),
      fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>act(async()=>{let x2=await K.post(`/automations/${r.id}/preview`);setPrev({rule:r,...x2.data.data});return x2},`Preview ready below.`)},`Preview`),
      fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>setEdit({...r,conditions:r.conditions||{},action_params:r.action_params||{}})},`Edit`),
      fmtH(`button`,{type:`button`,className:`fa-btn sm dan`,onClick:()=>confirm(`Delete “${r.name}”?`)&&act(()=>K.delete(`/automations/${r.id}`),`Rule deleted.`)},`Delete`)))):
     fmtH(`p`,{className:`fa-muted`},`No rules yet. Add one from the ready-made automations below.`)),
    prev&&fmtH(`div`,{className:`fa-card`,style:{marginTop:`12px`,background:`#fafaff`},"data-testid":`fa-auto-preview`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Preview: ${prev.rule.name}`),fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:()=>setPrev(null)},`Close`)),
     fmtH(`p`,{className:`fa-muted`},`${prev.count} item(s) match right now. Nothing was changed.`),fmtH(`ul`,{className:`fa-tl`,style:{marginTop:`8px`}},prev.matches.map((x2,i)=>fmtH(`li`,{key:i},fmtH(`b`,null,x2.label),` · `+x2.reason))))),
   fmtH(`div`,{className:`fa-card fa-c4`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Always running`),fmtH(`small`,null,`Built in`)),fmtH(`ul`,{className:`fa-tl`},d.system.map(s=>fmtH(`li`,{key:s.name},fmtH(`b`,null,s.name),` · ${s.schedule}`,fmtH(`div`,null,s.detail))))),
   fmtH(`div`,{className:`fa-card fa-c12`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Ready-made automations`),fmtH(`span`,{className:`fa-ai`},`✦ AI risk & anomaly`)),
    fmtH(`div`,{className:`fa-tpls`},d.templates.map((t,i)=>fmtH(`div`,{key:i,className:`fa-tpl`},fmtH(`b`,null,t.name),fmtH(`span`,{className:`fa-muted`},trig[t.trigger]&&trig[t.trigger].help),
     have.has(t.trigger+`|`+t.action)?fmtH(`span`,{className:`fa-muted`},`✓ Added`):fmtH(`button`,{type:`button`,className:`fa-btn sm`,disabled:busy,onClick:()=>act(()=>K.post(`/automations`,{...t,is_active:!0}),`“${t.name}” is on.`)},`Add`))))),
   fmtH(`div`,{className:`fa-card fa-c12`},fmtH(`div`,{className:`fa-card-h`},fmtH(`h2`,null,`Activity log`),fmtH(`div`,{className:`fa-row`},fmtH(FaSelect,{label:`Outcomes`,value:lf.outcome,onChange:v=>{setLf(o=>({...o,outcome:v}));setPage(1)},options:[[`alert`,`Alert`],[`done`,`Done`],[`skipped`,`Skipped`],[`failed`,`Failed`]]}),fmtH(`input`,{className:`fa-in`,type:`search`,placeholder:`Search log`,"aria-label":`Search log`,value:lf.q,onChange:e=>{setLf(o=>({...o,q:e.target.value}));setPage(1)}}))),
    fmtH(FaTable,{testid:`fa-auto-log`,loading:log.isLoading,rows:log.data&&log.data.data||[],empty:`Nothing yet. Actions appear here as the rules run.`,cols:[
     {key:`created_at`,label:`When`,render:r=>faDateTime(r.created_at)},{key:`rule`,label:`Rule`,render:r=>r.rule?r.rule.name:`—`},{key:`subject_label`,label:`Item`,render:r=>fmtH(`b`,null,r.subject_label)},
     {key:`outcome`,label:`Outcome`,render:r=>faStatus(r.outcome)},{key:`score`,label:`Risk`,num:1,render:r=>r.score!=null?r.score:`—`},{key:`message`,label:`Details`,render:r=>fmtH(`span`,{style:{whiteSpace:`normal`,display:`block`,minWidth:`240px`}},r.message)}]}),
    fmtH(`div`,{style:{marginTop:`10px`}},fmtH(FaPager,{meta:log.data&&{total:log.data.total,last_page:log.data.last_page,current_page:log.data.current_page},page,per,setPage,setPer})))),
  fmtH(FaRuleForm,{rule:edit,triggers:d.triggers,actions:d.actions,onClose:()=>setEdit(null),onSave:r=>act(()=>r.id?K.put(`/automations/${r.id}`,r):K.post(`/automations`,r),`Rule saved.`).then(()=>setEdit(null))}))}
function FaRuleForm({rule,triggers,actions,onClose,onSave}){let[v,setV]=(0,x.useState)(rule);(0,x.useEffect)(()=>setV(rule),[rule]);if(!rule||!v)return null;
 let t=triggers.find(z=>z.key===v.trigger)||triggers[0],keys=Object.keys(t.defaults||{}),c=v.conditions||{},sc=(k,val)=>setV(o=>({...o,conditions:{...(o.conditions||{}),[k]:val}}));
 let unit={minutes:`Minutes`,hours:`Hours`,days:`Days`,threshold:t.key===`high_risk`?`Risk score at least (0-100)`:`Failure % at least`,min_bookings:`Minimum bookings`,z:`Sensitivity (2 = unusual, 3 = very unusual)`};
 let isBooking=![`group_unanswered`,`group_quote_expiring`,`supplier_failure_spike`,`sales_anomaly`].includes(v.trigger);
 return fmtH(FaDrawer,{open:!0,onClose,title:rule.id?`Edit rule`:`New rule`,center:!0},fmtH(`div`,{className:`fa-form`},
  fmtH(`label`,{className:`wide`},`Name`,fmtH(`input`,{className:`fa-in`,value:v.name,onChange:e=>setV(o=>({...o,name:e.target.value})),placeholder:`For example: Remind customers to pay`})),
  fmtH(`label`,{className:`wide`},`When`,fmtH(`select`,{className:`fa-sel`,value:v.trigger,onChange:e=>{let nt=triggers.find(z=>z.key===e.target.value);setV(o=>({...o,trigger:e.target.value,conditions:{...(nt&&nt.defaults||{})},action:e.target.value!==`hold_expiring`&&o.action===`auto_cancel_hold`?`alert_staff`:o.action}))}},triggers.map(z=>(0,U.jsx)(`option`,{value:z.key,children:z.label},z.key)))),
  fmtH(`p`,{className:`fa-muted`,style:{gridColumn:`1/-1`,margin:0}},t.help),
  keys.map(k=>fmtH(`label`,{key:k},unit[k]||faLabel(k),fmtH(`input`,{className:`fa-in`,type:`number`,step:k===`z`?.5:1,value:c[k]??``,onChange:e=>sc(k,e.target.value===``?``:Number(e.target.value))}))),
  isBooking&&fmtH(`label`,null,`Only this service`,fmtH(`select`,{className:`fa-sel`,value:(c.module||[])[0]||``,onChange:e=>sc(`module`,e.target.value?[e.target.value]:[])},FA_MODS.map(o=>(0,U.jsx)(`option`,{value:o[0],children:o[1]},o[0]||`all`)))),
  isBooking&&fmtH(`label`,null,`Only this channel`,fmtH(`select`,{className:`fa-sel`,value:(c.channel||[])[0]||``,onChange:e=>sc(`channel`,e.target.value?[e.target.value]:[])},[[``,`Every channel`],...Object.entries(FA_CH)].map(o=>(0,U.jsx)(`option`,{value:o[0],children:o[1]},o[0]||`all`)))),
  isBooking&&fmtH(`label`,null,`Minimum amount (₹)`,fmtH(`input`,{className:`fa-in`,type:`number`,min:0,value:c.min_amount??``,onChange:e=>sc(`min_amount`,e.target.value===``?``:Number(e.target.value))})),
  fmtH(`label`,{className:`wide`},`Then`,fmtH(`select`,{className:`fa-sel`,value:v.action,onChange:e=>setV(o=>({...o,action:e.target.value}))},actions.filter(a=>a.key!==`auto_cancel_hold`||v.trigger===`hold_expiring`).filter(a=>isBooking||![`notify_customer`,`flag_review`].includes(a.key)).map(a=>(0,U.jsx)(`option`,{value:a.key,children:a.label},a.key)))),
  v.action===`notify_customer`&&fmtH(`label`,{className:`wide`},`Message to send`,fmtH(`select`,{className:`fa-sel`,value:(v.action_params||{}).event||`payment_pending`,onChange:e=>setV(o=>({...o,action_params:{event:e.target.value}}))},[[`payment_pending`,`Payment pending reminder`],[`trip_reminder`,`Trip reminder`],[`booking_confirmed`,`Booking confirmation (resend)`]].map(o=>(0,U.jsx)(`option`,{value:o[0],children:o[1]},o[0])))),
  v.action===`auto_cancel_hold`&&fmtH(`p`,{className:`fa-msg err`,style:{gridColumn:`1/-1`}},`Unpaid holds will be cancelled and their seats released. Bookings with a payment in progress are left alone.`),
  fmtH(`label`,{className:`fa-row`,style:{flexDirection:`row`}},fmtH(`input`,{type:`checkbox`,checked:!!v.is_active,onChange:e=>setV(o=>({...o,is_active:e.target.checked}))}),`Rule is on`)),
  fmtH(`div`,{className:`fa-row`},fmtH(`button`,{type:`button`,className:`fa-btn pri`,disabled:!String(v.name||``).trim(),onClick:()=>onSave({...v,conditions:faClean(v.conditions)})},`Save rule`),fmtH(`button`,{type:`button`,className:`fa-btn`,onClick:onClose},`Cancel`)))}

// ---- global search: Ctrl+K anywhere in the portal ---------------------------------
function FaGlobalSearch(){let u=Xs(e=>e.auth.user),nav=ht(),[open,setOpen]=(0,x.useState)(!1),[term,setTerm]=(0,x.useState)(``),[dq,setDq]=(0,x.useState)(``),[sel,setSel]=(0,x.useState)(0),inp=(0,x.useRef)(null);
 let allowed=u&&[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`].includes(u.role);
 (0,x.useEffect)(()=>{if(!allowed)return;let k=e=>{let t=e.target,typing=t&&(t.tagName===`INPUT`||t.tagName===`TEXTAREA`||t.isContentEditable);if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()===`k`||e.key===`/`&&!typing){e.preventDefault();setOpen(!0)}};window.addEventListener(`keydown`,k);return()=>window.removeEventListener(`keydown`,k)},[allowed]);
 (0,x.useEffect)(()=>{let t=setTimeout(()=>{setDq(term);setSel(0)},220);return()=>clearTimeout(t)},[term]);
 (0,x.useEffect)(()=>{open&&setTimeout(()=>inp.current&&inp.current.focus(),20)},[open]);
 faEsc(open,()=>setOpen(!1));
 let qy=zi({queryKey:[`fa-gs`,dq],queryFn:async()=>(await K.get(`/admin/search`,{params:{q:dq}})).data.data,enabled:open&&dq.trim().length>=2,placeholderData:p=>p,retry:!1});
 if(!allowed)return null;
 let quick=[[`/analytics`,`Analytics`,`Sales, profit and trends for every service`],[`/bookings-desk`,`Bookings desk`,`Every booking with filters and export`],[`/group-desk`,`Group desk`,`Group requests for every service`],[`/automations`,`Automations`,`Reminders, alerts and AI risk flags`],[`/holiday-pricing`,`Holiday pricing`,`Month-wise and date-range prices`],[`/theme-studio`,`Theme studio`,`Preview storefront templates full screen`]].filter(a=>![`agent`,`sub_agent`,`staff_user`].includes(u.role)||[`/bookings-desk`,`/group-desk`,`/analytics`].includes(a[0]));
 let groups=dq.trim().length>=2&&qy.data?qy.data.groups:[{type:`go`,label:`Go to`,items:quick.map(([l,t,s])=>({id:l,title:t,subtitle:s,link:l}))}];
 let flat=groups.flatMap(g=>g.items);
 let go=it=>{setOpen(!1);setTerm(``);it&&it.link&&nav(it.link)};
 let key=e=>{if(e.key===`ArrowDown`){e.preventDefault();setSel(s=>Math.min(flat.length-1,s+1))}else if(e.key===`ArrowUp`){e.preventDefault();setSel(s=>Math.max(0,s-1))}else if(e.key===`Enter`){e.preventDefault();go(flat[sel])}};
 let idx=-1;
 return fmtH(x.Fragment,null,
  fmtH(`button`,{type:`button`,className:`fa-gs-btn`,onClick:()=>setOpen(!0),"aria-label":`Search everything`,"data-testid":`fa-gs-open`},fmtH(`svg`,{width:16,height:16,viewBox:`0 0 24 24`,fill:`none`,stroke:`currentColor`,strokeWidth:2.2,"aria-hidden":`true`},fmtH(`circle`,{cx:11,cy:11,r:7}),fmtH(`path`,{d:`m20 20-3.5-3.5`})),fmtH(`span`,null,`Search`),fmtH(`kbd`,null,`Ctrl K`)),
  open&&fmtH(`div`,{className:`fa-ov center`,style:{zIndex:100},onClick:e=>{e.target===e.currentTarget&&setOpen(!1)}},fmtH(`div`,{className:`fa-gs`,role:`dialog`,"aria-modal":`true`,"aria-label":`Search everything`,"data-testid":`fa-gs`},
   fmtH(`input`,{ref:inp,type:`search`,placeholder:`Search bookings, PNR, travellers, people, accounts, packages, tickets…`,"aria-label":`Search everything`,value:term,onChange:e=>setTerm(e.target.value),onKeyDown:key,role:`combobox`,"aria-expanded":`true`,"aria-controls":`fa-gs-res`}),
   fmtH(`div`,{className:`fa-gs-res`,id:`fa-gs-res`,role:`listbox`},qy.isFetching&&dq.length>=2&&!qy.data?fmtH(`div`,{className:`fa-skel`,style:{margin:`10px`}}):
    groups.length?groups.map(g=>fmtH(`div`,{key:g.type},fmtH(`h3`,null,g.label),g.items.map(it=>{idx++;let me=idx;return fmtH(`a`,{key:g.type+it.id,href:it.link,role:`option`,"aria-selected":sel===me,onMouseEnter:()=>setSel(me),onClick:e=>{e.preventDefault();go(it)}},it.title,fmtH(`small`,null,it.subtitle))}))):fmtH(`div`,{className:`fa-empty`},`No matches for “${dq}”.`)),
   fmtH(`div`,{className:`fa-gs-foot`},fmtH(`span`,null,`↑ ↓ to move`),fmtH(`span`,null,`Enter to open`),fmtH(`span`,null,`Esc to close`)))))}
