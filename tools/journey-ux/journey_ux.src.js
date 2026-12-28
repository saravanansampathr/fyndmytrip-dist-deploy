/* fyndmytrip journey UX layer (Dec 2026): flight results filters and quick filters like the
   leading Indian OTAs (stops, time-of-day tiles, airlines, nearby airports, layover airports,
   layover length, check-in baggage, meals, fare type, flight number, lowest price per option),
   offers strip on results, a full flight itinerary in checkout (timeline, layovers, baggage,
   cancellation), and a coupon picker at review. Spliced in by patch_journey_ux.py. */
var FX_SLOTS=[[`e`,`Before 6 AM`,`🌙`,h=>h<6],[`m`,`6 AM – 12 PM`,`🌅`,h=>h>=6&&h<12],[`a`,`12 PM – 6 PM`,`☀️`,h=>h>=12&&h<18],[`n`,`After 6 PM`,`🌆`,h=>h>=18]];
var FX_EXTRA={depSlots:[],arrSlots:[],bagOnly:!1,mealOnly:!1,fares:[],fromAirports:[],toAirports:[],maxLayover:null,sameDay:!1,q:``};
var fxAirports=null,fxAirportsP=null;
function fxLoadAirports(){return fxAirportsP||=fetch(`/data/airports.json`).then(r=>r.ok?r.json():[]).then(a=>{let m={};for(let x of a||[])m[x.code]=x;fxAirports=m;return m}).catch(()=>{fxAirportsP=null;return{}})}
function fxCity(c){let a=fxAirports&&fxAirports[c];return a?a.city:``}
function fxAirportName(c){let a=fxAirports&&fxAirports[c];return a?`${a.city} · ${a.name}`:c}
function fxSeg0(o){return(o.segments||[])[0]||{}}
function fxSegN(o){let s=o.segments||[];return s[s.length-1]||{}}
function fxHour(t){let d=new Date(t);return isNaN(d)?0:d.getHours()}
function fxSlotOf(t){let h=fxHour(t);return(FX_SLOTS.find(s=>s[3](h))||FX_SLOTS[0])[0]}
function fxFrom(o){return fxSeg0(o).origin||``}
function fxTo(o){return fxSegN(o).destination||``}
function fxLayover(o){return(o.segments||[]).reduce((a,s)=>a+(+s.layover_minutes||0),0)}
function fxNextDay(o){let a=new Date(fxSeg0(o).departure_at),b=new Date(fxSegN(o).arrival_at);return!isNaN(a)&&!isNaN(b)&&b.toDateString()!==a.toDateString()}
function fxMoney(v){return Math.round(Number(v)||0).toLocaleString(`en-IN`)}
function fxDur(m){m=+m||0;let h=Math.floor(m/60),n=m%60;return h?`${h}h${n?` ${n}m`:``}`:`${n}m`}
// The extra filters (the original ones keep working in the bundle's own matcher).
function fxExtra(o,f){if(!f)return!0;
 if(f.depSlots?.length&&!f.depSlots.includes(fxSlotOf(fxSeg0(o).departure_at)))return!1;
 if(f.arrSlots?.length&&!f.arrSlots.includes(fxSlotOf(fxSegN(o).arrival_at)))return!1;
 if(f.bagOnly&&!(+o.baggage_allowance_kg>0))return!1;
 if(f.mealOnly&&!o.meal_included)return!1;
 if(f.fares?.length&&!f.fares.includes(o.fare_basis||`Standard`))return!1;
 if(f.fromAirports?.length&&!f.fromAirports.includes(fxFrom(o)))return!1;
 if(f.toAirports?.length&&!f.toAirports.includes(fxTo(o)))return!1;
 if(f.maxLayover!=null&&o.stops>0&&fxLayover(o)>f.maxLayover)return!1;
 if(f.sameDay&&fxNextDay(o))return!1;
 if(f.q){let q=f.q.toLowerCase().replace(/[\s-]/g,``),hay=[o.flight_number,o.carrier_or_provider,...(o.segments||[]).map(s=>s.flight_number)].join(` `).toLowerCase().replace(/[\s-]/g,``);if(!hay.includes(q))return!1}
 return!0}
function fxCount(f){if(!f)return 0;return(f.airlines?.length||0)+(f.stopBuckets?.length||0)+(f.refundableOnly?1:0)+(f.maxPrice!=null?1:0)+(f.maxDurationMinutes!=null?1:0)+(f.connectingAirports?.length||0)+(f.departureWindows?.length||0)+(f.arrivalWindows?.length||0)
 +(f.depSlots?.length||0)+(f.arrSlots?.length||0)+(f.bagOnly?1:0)+(f.mealOnly?1:0)+(f.fares?.length||0)+(f.fromAirports?.length||0)+(f.toAirports?.length||0)+(f.maxLayover!=null?1:0)+(f.sameDay?1:0)+(f.q?1:0)}
function fxMin(list){let m=null;for(let o of list){let p=+o.gross_amount;if(m===null||p<m)m=p}return m}
function fxGroupMin(offers,key){let by=new Map;for(let o of offers){let k=key(o);if(k==null||k===``)continue;let p=+o.gross_amount,c=by.get(k);by.set(k,c?{n:c.n+1,min:Math.min(c.min,p)}:{n:1,min:p})}return by}
function fxNarrow(all,fn,on){if(on)return!0;let k=all.filter(fn).length;return k>0&&k<all.length}
function fxToggle(arr,v){let s=new Set(arr||[]);s.has(v)?s.delete(v):s.add(v);return[...s]}
function fxMono(name){return String(name||`?`).split(/\s+/).filter(Boolean).slice(0,2).map(w=>w[0]).join(``).toUpperCase()}

function FxSection({title,children,aside,open:o0=!0}){let[open,setOpen]=(0,x.useState)(o0);
 return fmtH(`section`,{className:`fx-sec${open?``:` is-closed`}`},
  fmtH(`button`,{type:`button`,className:`fx-sec-h`,"aria-expanded":open,onClick:()=>setOpen(!open)},fmtH(`span`,{},title),aside&&fmtH(`small`,{},aside),fmtH(`i`,{"aria-hidden":`true`},open?`−`:`+`)),
  open&&fmtH(`div`,{className:`fx-sec-b`},children))}
function FxCheck({on,label,sub,price,onClick,testid}){return fmtH(`label`,{className:`fx-chk${on?` is-on`:``}`,"data-testid":testid},
 fmtH(`input`,{type:`checkbox`,checked:!!on,onChange:onClick}),fmtH(`span`,{className:`fx-chk-l`},label,sub&&fmtH(`small`,{},sub)),price!=null&&price>0&&fmtH(`em`,{},`₹`+fxMoney(price)))}

// ---- flight filters (Dec 19: back to the live site's panel, which Saravanan prefers: plain
// checkbox lists under small headings, every section always shown, time of day as the live
// Morning/Afternoon/Evening/Night bands; the extra filters sit under "More filters", closed) ----
var FX_WIN=[[`morning`,`Morning`,`4 AM – 12 PM`],[`afternoon`,`Afternoon`,`12 PM – 4 PM`],[`evening`,`Evening`,`4 PM – 8 PM`],[`night`,`Night`,`8 PM – 4 AM`]];
function FxLive({title,children,testid}){return fmtH(`section`,{className:`fx-lsec`,"data-testid":testid},fmtH(`h4`,{className:`fx-lh`},title),children)}
function FxBox({on,label,onClick,testid,dim,count}){return fmtH(`label`,{className:`fx-lbox${on?` is-on`:``}${dim?` is-dim`:``}`,"data-testid":testid},
 fmtH(`input`,{type:`checkbox`,checked:!!on,onChange:onClick}),fmtH(`span`,{title:typeof label===`string`?label:void 0},label),count!=null&&fmtH(`small`,{},`(${count})`))}
function fxWinOf(t){let h=fxHour(t);return h>=4&&h<12?`morning`:h>=12&&h<16?`afternoon`:h>=16&&h<20?`evening`:`night`}
function FmtFxFilters({offers:all,filters:f,onChange:set}){
 let[,force]=(0,x.useState)(0);
 (0,x.useEffect)(()=>{fxAirports||fxLoadAirports().then(()=>force(n=>n+1))},[]);
 all=all||[];f={...FX_EXTRA,...f};f.departureWindows=f.departureWindows||[];f.arrivalWindows=f.arrivalWindows||[];
 let up=p=>set({...f,...p}),n=fxCount(f),
 cnt=fn=>all.filter(fn).length,
 air=[...fxGroupMin(all,o=>o.carrier_or_provider).entries()].sort((a,b)=>a[0].localeCompare(b[0])),
 vias=[...fxGroupMin(all,o=>o.layover_city).entries()].sort((a,b)=>a[0].localeCompare(b[0])),
 froms=[...fxGroupMin(all,fxFrom).entries()],tos=[...fxGroupMin(all,fxTo).entries()],
 fares=[...fxGroupMin(all,o=>o.fare_basis||`Standard`).entries()],
 prices=all.map(o=>+o.gross_amount),pMin=prices.length?Math.floor(Math.min(...prices)):0,pMax=prices.length?Math.ceil(Math.max(...prices)):0,pVal=Math.min(pMax,Math.max(pMin,f.maxPrice??pMax)),
 durs=all.map(o=>+o.duration_minutes||0),dMin=durs.length?Math.min(...durs):0,dMax=durs.length?Math.max(...durs):0,dVal=Math.min(dMax,Math.max(dMin,f.maxDurationMinutes??dMax)),
 extraOn=(f.mealOnly?1:0)+(f.bagOnly?1:0)+(f.sameDay?1:0)+(f.q?1:0)+f.fromAirports.length+f.toAirports.length+f.fares.length,
 [more,setMore]=(0,x.useState)(extraOn>0),
 win=(key,pick)=>FX_WIN.map(([k,l,t])=>fmtH(FxBox,{key:k,on:f[key].includes(k),label:fmtH(x.Fragment,{},l,fmtH(`em`,{className:`fx-t`},` · ${t}`)),count:cnt(o=>fxWinOf(pick(o))===k),dim:!cnt(o=>fxWinOf(pick(o))===k),testid:`fx-${key===`departureWindows`?`dep`:`arr`}-${k}`,onClick:()=>up({[key]:fxToggle(f[key],k)})}));
 return fmtH(`div`,{className:`fx-filters fx-live fmt-filters`,"data-testid":`fx-filters`},
  fmtH(`div`,{className:`fx-head`},fmtH(`h3`,{},`Filters`,n?fmtH(`span`,{className:`fx-badge`},n):null),fmtH(`button`,{type:`button`,className:`fx-link`,onClick:()=>set({...v5,...FX_EXTRA}),disabled:!n},`Clear all`)),
  fmtH(FxLive,{title:`Stops`,testid:`fx-sec-stops`},[[0,`Non-stop`],[1,`1 Stop`],[2,`2+ Stops`]].map(([k,l])=>fmtH(FxBox,{key:k,on:f.stopBuckets.includes(k),label:l,count:cnt(o=>Math.min(+o.stops||0,2)===k),dim:!cnt(o=>Math.min(+o.stops||0,2)===k),testid:`fx-stop-${k}`,onClick:()=>up({stopBuckets:fxToggle(f.stopBuckets,k)})}))),
  fmtH(FxLive,{title:`Max price: ₹${fxMoney(pVal)}`,testid:`fx-sec-price`},
   pMax>pMin?fmtH(x.Fragment,{},fmtH(`input`,{type:`range`,className:`fx-range`,min:pMin,max:pMax,step:50,value:pVal,"aria-label":`Maximum price`,onChange:e=>up({maxPrice:+e.target.value>=pMax?null:+e.target.value})}),
    fmtH(`div`,{className:`fx-range-l`},fmtH(`span`,{},`₹${fxMoney(pMin)}`),fmtH(`span`,{},`₹${fxMoney(pMax)}`))):fmtH(`p`,{className:`fx-sub`},all.length?`All fares are ₹${fxMoney(pMax)}.`:`No fares yet.`)),
  all.length>0&&fmtH(FxLive,{title:`Total travel time: up to ${fxDur(dVal)}`,testid:`fx-sec-duration`},
   dMax>dMin?fmtH(x.Fragment,{},fmtH(`input`,{type:`range`,className:`fx-range`,min:dMin,max:dMax,step:5,value:dVal,"aria-label":`Maximum travel time`,onChange:e=>up({maxDurationMinutes:+e.target.value>=dMax?null:+e.target.value})}),
    fmtH(`div`,{className:`fx-range-l`},fmtH(`span`,{},fxDur(dMin)),fmtH(`span`,{},fxDur(dMax)))):fmtH(`p`,{className:`fx-sub`},`All flights take about ${fxDur(dMax)}.`)),
  fmtH(FxLive,{title:`Connecting airports`,testid:`fx-sec-via`},vias.length?vias.map(([k,g])=>fmtH(FxBox,{key:k,on:f.connectingAirports.includes(k),label:`Via ${fxCity(k)?`${fxCity(k)} (${k})`:k}`,count:g.n,onClick:()=>up({connectingAirports:fxToggle(f.connectingAirports,k)})})):fmtH(`p`,{className:`fx-sub`},`All flights on this route are non-stop.`)),
  fmtH(FxLive,{title:`Departure time`,testid:`fx-sec-dep`},win(`departureWindows`,o=>fxSeg0(o).departure_at)),
  fmtH(FxLive,{title:`Arrival time`,testid:`fx-sec-arr`},win(`arrivalWindows`,o=>fxSegN(o).arrival_at)),
  fmtH(FxLive,{title:`Airlines`,testid:`fx-sec-air`},air.length?air.map(([k,g])=>fmtH(FxBox,{key:k,on:f.airlines.includes(k),label:k,count:g.n,onClick:()=>up({airlines:fxToggle(f.airlines,k)})})):fmtH(`p`,{className:`fx-sub`},`No airlines yet.`)),
  fmtH(FxLive,{title:`Fare`,testid:`fx-sec-ref`},fmtH(FxBox,{on:f.refundableOnly,label:`Refundable fares only`,count:cnt(o=>o.is_refundable),testid:`fx-pop-ref`,onClick:()=>up({refundableOnly:!f.refundableOnly})})),
  fmtH(`button`,{type:`button`,className:`fx-more`,"aria-expanded":more,onClick:()=>{setMore(!more);!more&&setTimeout(()=>{let m=document.querySelector(`.fx-more-b`);m&&m.scrollIntoView({block:`nearest`,behavior:`smooth`})},60)},"data-testid":`fx-more`},more?`Fewer filters`:`More filters`,extraOn?` (${extraOn})`:``),
  more&&fmtH(`div`,{className:`fx-more-b`},
   fmtH(FxLive,{title:`Flight number`},fmtH(`div`,{className:`fx-search`},fmtH(`input`,{type:`search`,value:f.q,placeholder:`e.g. 6E 2131 or airline`,"aria-label":`Search by flight number or airline`,onChange:e=>up({q:e.target.value.trim()?e.target.value:``})}))),
   fmtH(FxLive,{title:`Inclusions`},
    fmtH(FxBox,{on:f.bagOnly,label:`Check-in bag included`,count:cnt(o=>+o.baggage_allowance_kg>0),onClick:()=>up({bagOnly:!f.bagOnly})}),
    fmtH(FxBox,{on:f.mealOnly,label:`Free meal`,count:cnt(o=>o.meal_included),onClick:()=>up({mealOnly:!f.mealOnly})}),
    fmtH(FxBox,{on:f.sameDay,label:`Arrives the same day`,count:cnt(o=>!fxNextDay(o)),onClick:()=>up({sameDay:!f.sameDay})})),
   (froms.length>1||tos.length>1)&&fmtH(FxLive,{title:`Nearby airports`},
    froms.length>1&&froms.map(([k,g])=>fmtH(FxBox,{key:`f`+k,on:f.fromAirports.includes(k),label:`From ${fxAirportName(k)} (${k})`,count:g.n,onClick:()=>up({fromAirports:fxToggle(f.fromAirports,k)})})),
    tos.length>1&&tos.map(([k,g])=>fmtH(FxBox,{key:`t`+k,on:f.toAirports.includes(k),label:`To ${fxAirportName(k)} (${k})`,count:g.n,onClick:()=>up({toAirports:fxToggle(f.toAirports,k)})}))),
   fares.length>1&&fmtH(FxLive,{title:`Fare type`},fares.map(([k,g])=>fmtH(FxBox,{key:k,on:f.fares.includes(k),label:k.charAt(0)+k.slice(1).toLowerCase(),count:g.n,onClick:()=>up({fares:fxToggle(f.fares,k)})})))))}

// ---- quick filters + applied filters above the list ------------------------------------
function FmtFxQuick({offers:all,filters:f,onChange:set,shown}){all=all||[];f={...FX_EXTRA,...f};let up=p=>set({...f,...p}),n=fxCount(f);
 if(!n)return null;let dw=f.departureWindows||[],aw=f.arrivalWindows||[],wl=k=>{let w=FX_WIN.find(x=>x[0]===k);return w?w[1]:k},
 applied=[...(f.stopBuckets.length?[[f.stopBuckets.slice().sort().map(s=>[`Non-stop`,`1 Stop`,`2+ Stops`][s]).join(`, `),()=>up({stopBuckets:[]})]]:[]),
  ...f.airlines.map(a=>[a,()=>up({airlines:f.airlines.filter(x=>x!==a)})]),...f.connectingAirports.map(a=>[`Via ${a}`,()=>up({connectingAirports:f.connectingAirports.filter(x=>x!==a)})]),
  ...dw.map(a=>[`Departs ${wl(a)}`,()=>up({departureWindows:dw.filter(x=>x!==a)})]),...aw.map(a=>[`Arrives ${wl(a)}`,()=>up({arrivalWindows:aw.filter(x=>x!==a)})]),
  ...f.fromAirports.map(a=>[`From ${a}`,()=>up({fromAirports:f.fromAirports.filter(x=>x!==a)})]),...f.toAirports.map(a=>[`To ${a}`,()=>up({toAirports:f.toAirports.filter(x=>x!==a)})]),
  ...f.fares.map(a=>[a,()=>up({fares:f.fares.filter(x=>x!==a)})]),
  f.refundableOnly&&[`Refundable only`,()=>up({refundableOnly:!1})],f.bagOnly&&[`Check-in bag`,()=>up({bagOnly:!1})],f.mealOnly&&[`Free meal`,()=>up({mealOnly:!1})],
  f.maxPrice!=null&&[`Up to ₹${fxMoney(f.maxPrice)}`,()=>up({maxPrice:null})],f.maxDurationMinutes!=null&&[`Under ${fxDur(f.maxDurationMinutes)}`,()=>up({maxDurationMinutes:null})],
  f.maxLayover!=null&&[`Layover under ${fxDur(f.maxLayover)}`,()=>up({maxLayover:null})],f.sameDay&&[`Same-day arrival`,()=>up({sameDay:!1})],f.q&&[`"${f.q}"`,()=>up({q:``})]].filter(Boolean);
 return fmtH(`div`,{className:`fx-quick`,"data-testid":`fx-quick`},
  fmtH(`div`,{className:`fx-applied`},fmtH(`span`,{},`${shown??``}${shown!=null?` of ${all.length} flights · `:``}Filters:`),applied.map(([l,fn])=>fmtH(`button`,{key:l,type:`button`,className:`fx-tag`,onClick:fn,"aria-label":`Remove filter ${l}`},l,fmtH(`i`,{"aria-hidden":`true`},`✕`))),fmtH(`button`,{type:`button`,className:`fx-link`,onClick:()=>set({...v5,...FX_EXTRA})},`Clear all`)))}

// ---- offers strip (coupons from the storefront's active offers) -------------------------
function FmtOfferStrip({module:m}){let[list,setList]=(0,x.useState)([]),[copied,setCopied]=(0,x.useState)(``);
 (0,x.useEffect)(()=>{let live=!0;K.get(`/coupons/active`).then(r=>live&&setList((r.data?.data||[]).filter(c=>!c.applicable_modules||!c.applicable_modules.length||c.applicable_modules.includes(m)).slice(0,6))).catch(()=>{});return()=>{live=!1}},[m]);
 if(!list.length)return null;
 let copy=c=>{try{navigator.clipboard?.writeText(c)}catch(e){}setCopied(c);setTimeout(()=>setCopied(``),1800)};
 return fmtH(`div`,{className:`fx-offers`,"data-testid":`fx-offers`,"aria-label":`Offers`},list.map(c=>fmtH(`button`,{key:c.code,type:`button`,className:`fx-offer`,onClick:()=>copy(c.code),title:`Copy code ${c.code}`},
  fmtH(`span`,{className:`fx-offer-ic`,"aria-hidden":`true`},`%`),fmtH(`span`,{},fmtH(`b`,{},c.discount_type===`percentage`?`${+c.value}% off`:`₹${fxMoney(c.value)} off`),fmtH(`small`,{},+c.min_booking_amount>0?`On bookings over ₹${fxMoney(c.min_booking_amount)}`:`On any booking`),fmtH(`code`,{},copied===c.code?`Copied ✓`:c.code)))))}

// ---- checkout: full itinerary ------------------------------------------------------------
function fxDT(t){let d=new Date(t);return isNaN(d)?``:d.toLocaleDateString(`en-IN`,{weekday:`short`,day:`numeric`,month:`short`})}
function fxHM(t){let d=new Date(t);return isNaN(d)?``:d.toLocaleTimeString(`en-IN`,{hour:`2-digit`,minute:`2-digit`,hour12:!1})}
function FmtFxItin({legs,step}){let[open,setOpen]=(0,x.useState)(()=>{try{return step===`passengers`&&window.matchMedia(`(min-width:768px)`).matches}catch(e){return!1}}),[,force]=(0,x.useState)(0);
 (0,x.useEffect)(()=>{fxAirports||fxLoadAirports().then(()=>force(n=>n+1))},[]);
 return fmtH(`div`,{className:`fx-itin`,"data-testid":`fx-itin`},(legs||[]).map((l,i)=>{let o=l.offer||{},segs=o.segments||[],a=segs[0]||{},z=segs[segs.length-1]||{};
  return fmtH(`div`,{key:i,className:`fx-leg`},
   fmtH(`div`,{className:`fx-leg-h`},
    fmtH(`div`,{},legs.length>1&&fmtH(`small`,{className:`fx-leg-lbl`},l.label),fmtH(`b`,{},`${fxCity(a.origin)||a.origin} → ${fxCity(z.destination)||z.destination}`),fmtH(`span`,{},`${fxDT(a.departure_at)} · ${o.stops?`${o.stops} stop${o.stops>1?`s`:``}`:`Non-stop`} · ${fxDur(o.duration_minutes)}`)),
    fmtH(`div`,{className:`fx-leg-tags`},o.fare_basis&&fmtH(`span`,{className:`fx-pill is-fare`},o.fare_basis),fmtH(`span`,{className:`fx-pill ${o.is_refundable?`is-ok`:`is-warn`}`},o.is_refundable?`Refundable`:`Non-refundable`))),
   open&&fmtH(`div`,{className:`fx-leg-b`},segs.map((s,j)=>fmtH(x.Fragment,{key:j},
     fmtH(`div`,{className:`fx-seg`},
      fmtH(`div`,{className:`fx-seg-air`},fmtH(`i`,{className:`fx-mono`,"aria-hidden":`true`},fxMono(s.carrier_or_provider||o.carrier_or_provider)),fmtH(`span`,{},fmtH(`b`,{},s.carrier_or_provider||o.carrier_or_provider),fmtH(`small`,{},[s.flight_number||o.flight_number,s.aircraft_type||o.aircraft_type].filter(Boolean).join(` · `)))),
      fmtH(`div`,{className:`fx-seg-t`},
       fmtH(`div`,{},fmtH(`b`,{},fxHM(s.departure_at)),fmtH(`span`,{},fxDT(s.departure_at)),fmtH(`small`,{},`${s.origin}${fxCity(s.origin)?` · ${fxAirportName(s.origin)}`:``}`)),
       fmtH(`div`,{className:`fx-seg-line`},fmtH(`small`,{},fxDur(s.duration_minutes||o.duration_minutes)),fmtH(`i`,{}),fmtH(`small`,{},s.stops>0&&s.layover_city?`via ${s.layover_city}`:`Non-stop`)),
       fmtH(`div`,{},fmtH(`b`,{},fxHM(s.arrival_at)),fmtH(`span`,{},fxDT(s.arrival_at)),fmtH(`small`,{},`${s.destination}${fxCity(s.destination)?` · ${fxAirportName(s.destination)}`:``}`)))),
     s.stops>0&&s.layover_city&&fmtH(`div`,{className:`fx-lay`},`Layover in ${fxCity(s.layover_city)||s.layover_city}${+s.layover_minutes?` · ${fxDur(s.layover_minutes)}`:``}. Check with the airline whether you need a transit visa.`))),
    fmtH(`ul`,{className:`fx-facts`},
     fmtH(`li`,{},fmtH(`span`,{"aria-hidden":`true`},`🧳`),+o.baggage_allowance_kg>0?`Check-in baggage: ${+o.baggage_allowance_kg} kg per adult`:`No check-in baggage in this fare (cabin bag only)`),
     fmtH(`li`,{},fmtH(`span`,{"aria-hidden":`true`},`🍽️`),o.meal_included?`Meal included`:`Meals can be added in the next step`),
     fmtH(`li`,{},fmtH(`span`,{"aria-hidden":`true`},`↩️`),o.is_refundable?`Refundable: the airline's cancellation fee is deducted from the refund`:`Non-refundable: on cancellation only airport taxes come back`))));}),
  fmtH(`button`,{type:`button`,className:`fx-link fx-itin-t`,"aria-expanded":open,onClick:()=>setOpen(!open)},open?`Hide flight details`:`Show flight details, baggage and cancellation`))}

function FmtFxInfo(){return fmtH(`div`,{className:`fx-info`,"data-testid":`fx-info`},fmtH(`b`,{},`Good to know`),fmtH(`ul`,{},
 fmtH(`li`,{},`Enter names exactly as on the ID or passport you will carry. Name changes are not allowed after booking.`),
 fmtH(`li`,{},`Carry a government photo ID (passport for international flights). Reach the airport 2 hours before domestic and 3 hours before international departures.`),
 fmtH(`li`,{},`Web check-in links and your e-ticket are sent to your email and mobile.`)))}

// ---- review: coupon picker ---------------------------------------------------------------
function FmtCouponPicker({booking:b,module:m,onPick,busy,children}){let[list,setList]=(0,x.useState)(null);
 (0,x.useEffect)(()=>{let live=!0;K.get(`/coupons/active`).then(r=>live&&setList((r.data?.data||[]).filter(c=>!c.applicable_modules||!c.applicable_modules.length||c.applicable_modules.includes(m)))).catch(()=>live&&setList([]));return()=>{live=!1}},[m]);
 let amt=+(b?.gross_amount||b?.total_amount||0);
 return fmtH(`div`,{className:`fx-cp`,"data-testid":`fx-coupons`},children,
  list&&list.length>0&&fmtH(`div`,{className:`fx-cp-list`,role:`list`},list.map(c=>{let ok=!(+c.min_booking_amount>amt),save=c.discount_type===`percentage`?Math.round(amt*(+c.value)/100):+c.value;
   return fmtH(`div`,{key:c.code,role:`listitem`,className:`fx-cp-i${ok?``:` is-off`}`},
    fmtH(`div`,{},fmtH(`code`,{},c.code),fmtH(`b`,{},c.discount_type===`percentage`?`${+c.value}% off`:`₹${fxMoney(c.value)} off`),
     fmtH(`small`,{},ok?(c.discount_type===`percentage`?`Saves about ₹${fxMoney(save)} on this booking`:`Saves ₹${fxMoney(save)} on this booking`):`Book for ₹${fxMoney(c.min_booking_amount)} or more to use this`)),
    fmtH(`button`,{type:`button`,className:`fx-cp-btn`,disabled:!ok||busy,onClick:()=>onPick(c.code)},`Apply`))})))}
function fxFareLabel(b,legs,n){if(b)return`Base fare + taxes`;let per=(legs||[]).reduce((a,l)=>a+Number(l.offer?.gross_amount||0),0);return`Fare incl. taxes (${n} × ₹${fxMoney(per)})`}

// ---- bus results: quick filters (the sidebar is the bundle's own) -----------------------
function FmtBxQuick({offers:all,filters:f,onChange:set}){all=all||[];if(all.length<2)return null;
 let has=(fn)=>{let k=all.filter(fn).length;return k>0&&k<all.length},tog=(key,v)=>set({...f,[key]:fxToggle(f[key],v)}),
 win=(k,t)=>all.some(o=>{let h=fxHour(o.segments?.[0]?.departure_at);return t(h)}),
 chips=[
  (f.acOnly||has(o=>o.is_ac))&&[`AC`,f.acOnly,()=>set({...f,acOnly:!f.acOnly,nonAcOnly:!1})],
  (f.seatTypes.includes(`sleeper`)||has(o=>o.seat_type===`sleeper`))&&[`Sleeper`,f.seatTypes.includes(`sleeper`),()=>tog(`seatTypes`,`sleeper`)],
  (f.seatTypes.includes(`seater`)||has(o=>o.seat_type===`seater`))&&[`Seater`,f.seatTypes.includes(`seater`),()=>tog(`seatTypes`,`seater`)],
  (f.departureWindows.includes(`evening`)||win(`evening`,h=>h>=16&&h<20))&&[`Evening 4–8 PM`,f.departureWindows.includes(`evening`),()=>tog(`departureWindows`,`evening`)],
  (f.departureWindows.includes(`night`)||win(`night`,h=>h>=20||h<4))&&[`Night 8 PM–4 AM`,f.departureWindows.includes(`night`),()=>tog(`departureWindows`,`night`)],
  (f.refundableOnly||has(o=>o.is_refundable))&&[`Refundable`,f.refundableOnly,()=>set({...f,refundableOnly:!f.refundableOnly})]].filter(Boolean);
 if(!chips.length)return null;
 return fmtH(`div`,{className:`fx-quick`,"data-testid":`bx-quick`},fmtH(`div`,{className:`fx-chips`,role:`group`,"aria-label":`Quick filters`},chips.map(([l,on,fn])=>fmtH(`button`,{key:l,type:`button`,className:`fx-chip${on?` is-on`:``}`,"aria-pressed":on,onClick:fn},on?`✓ `:``,l))))}

// ---- deals: best code per price, sidebar teaser, "complete your trip" ---------------------
var fxCpP=null,fxCpList=null;
function fxCoupons(){return fxCpP||=K.get(`/coupons/active`).then(r=>fxCpList=r.data?.data||[]).catch(()=>{fxCpP=null;return[]})}
function fxBestDeal(list,m,amt){let best=null;for(let c of list||[]){if(c.applicable_modules?.length&&!c.applicable_modules.includes(m))continue;if(+c.min_booking_amount>amt)continue;let v=c.discount_type===`percentage`?Math.round(amt*(+c.value)/100):Math.min(+c.value,amt);if(v>0&&(!best||v>best.v))best={c,v}}return best}
function useFxCoupons(){let[l,setL]=(0,x.useState)(fxCpList);(0,x.useEffect)(()=>{let live=!0;fxCpList||fxCoupons().then(v=>live&&setL(v));return()=>{live=!1}},[]);return l}
function FxDealHint({amount,module:m}){let l=useFxCoupons(),d=fxBestDeal(l,m,+amount||0);return d?fmtH(`div`,{className:`fx-deal`,"data-testid":`fx-deal`},`₹${fxMoney(d.v)} off with `,fmtH(`b`,{},d.c.code)):null}
function FxBestOffer({amount,module:m}){let l=useFxCoupons(),d=fxBestDeal(l,m,+amount||0);return d?fmtH(`div`,{className:`fx-best`,"data-testid":`fx-best-offer`},fmtH(`span`,{"aria-hidden":`true`},`🎁`),fmtH(`div`,{},fmtH(`b`,{},`Save ₹${fxMoney(d.v)} with ${d.c.code}`),fmtH(`small`,{},`Apply it on the review step.`))):null}
function fxAddDays(d,n){let t=new Date(String(d).slice(0,10)+`T00:00:00`);if(isNaN(t))return``;t.setDate(t.getDate()+n);return`${t.getFullYear()}-${String(t.getMonth()+1).padStart(2,`0`)}-${String(t.getDate()).padStart(2,`0`)}`}
function FmtFxCross({legs,service:svc}){let[,force]=(0,x.useState)(0);(0,x.useEffect)(()=>{fxAirports||fxLoadAirports().then(()=>force(n=>n+1))},[]);
 let last=(legs||[])[0]?.offer,segs=last?.segments||[],z=segs[segs.length-1]||{},code=z.destination,city=(fxCity(code)||``).replace(/\s*\(.*\)\s*$/,``),day=String(z.arrival_at||``).slice(0,10),intl=!!last?.is_international,
 ret=(legs||[]).length>1?String((legs[legs.length-1].offer?.segments||[])[0]?.departure_at||``).slice(0,10):``,out=ret&&ret>day?ret:fxAddDays(day,2),
 items=[city&&day&&[`🏨`,`Hotels in ${city}`,`Stays near the airport and city centre for your dates.`,`/hotels?`+new URLSearchParams({city,check_in:day,check_out:out,rooms:`1`,guests:`2`})],
  [`🚕`,`Airport cab`,`Book a ride from the airport so it is waiting when you land.`,`/cabs`],
  [`🛡️`,`Travel insurance`,`Cover for delays, lost baggage and medical needs.`,`/insurance`],
  intl&&[`🛂`,`Visa`,`Check the visa you need and apply online.`,`/visa`]].filter(Boolean);
 return fmtH(`div`,{className:`fx-cross`,"data-testid":`fx-cross`},fmtH(`h3`,{},`Complete your trip`),fmtH(`div`,{className:`fx-cross-g`},items.map(([ic,t,d,to])=>fmtH(Mn,{key:t,to,className:`fx-cross-i`},fmtH(`span`,{"aria-hidden":`true`},ic),fmtH(`div`,{},fmtH(`b`,{},t),fmtH(`small`,{},d)),fmtH(`i`,{"aria-hidden":`true`},`→`)))))}
