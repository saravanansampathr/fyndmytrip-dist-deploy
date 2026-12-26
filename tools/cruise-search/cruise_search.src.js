/* fyndmytrip cruise search card (Dec 22, 2026): destination by city (type-ahead), sail month,
   nights and cruise line, as Saravanan asked. GET /cruises/options lists the choices; POST
   /cruises/search takes {destination, sail_month, nights, cruise_line, travellers}. Built from
   the same tiles as the other search cards, so the premium/approved UI layers style it alike. */
var FMT_CR_NIGHTS=[[``,`Any length`],[`1-3`,`1-3 nights`],[`4-6`,`4-6 nights`],[`7-9`,`7-9 nights`],[`10-13`,`10-13 nights`],[`14+`,`14+ nights`]];
var FMT_CR_MON=[`Jan`,`Feb`,`Mar`,`Apr`,`May`,`Jun`,`Jul`,`Aug`,`Sep`,`Oct`,`Nov`,`Dec`];
function fmtCrMonths(n){let d=new Date(),o=[];for(let i=0;i<(n||18);i++){let y=d.getFullYear()+Math.floor((d.getMonth()+i)/12),m=(d.getMonth()+i)%12;o.push({value:`${y}-${String(m+1).padStart(2,`0`)}`,label:`${FMT_CR_MON[m]} ${y}`})}return o}
// This month, or next month once fewer than 5 sailing days are left in this one.
function fmtCrDefMonth(){let d=new Date(),last=new Date(d.getFullYear(),d.getMonth()+1,0).getDate(),m=fmtCrMonths(2);return last-d.getDate()<5?m[1].value:m[0].value}
function fmtCrMonthLabel(v){if(!v)return``;let[y,m]=String(v).split(`-`).map(Number);return m?`${FMT_CR_MON[m-1]} ${y}`:v}
function fmtCrDay(v){if(!v)return``;let[y,m,d]=String(v).slice(0,10).split(`-`).map(Number);if(!d)return v;let w=new Date(y,m-1,d).toLocaleDateString(`en-GB`,{weekday:`short`});return`${w}, ${d} ${FMT_CR_MON[m-1]} ${y}`}
function fmtCrNightsLabel(v){return(FMT_CR_NIGHTS.find(([k])=>k===v)||[,``])[1]}
// "Chennai · Jan 2027 · 4-6 nights · Sundram Seas" (recent searches and the results line).
function fmtCruiseRecentLabel(q){if(!q)return``;if(!q.destination)return`${q.departure_port} → ${q.arrival_port} · ${q.sail_date}`;return[q.destination,fmtCrMonthLabel(q.sail_month),q.nights?fmtCrNightsLabel(q.nights):``,q.cruise_line||``].filter(Boolean).join(` · `)}
function fmtCruiseSummary(l){return l&&l.destination?`Calling at ${fmtCruiseRecentLabel(l)}`:`${l.departure_port} → ${l.arrival_port} · ${fmtPaxFmt(l.sail_date)}`}
// One sailing: "Sails Tue, 12 Jan 2027 · Kochi → Agatti, via Kavaratti".
function fmtCruiseRoute(e,l){let t=e.segments&&e.segments[0]||{},from=t.origin??l.departure_port,to=t.destination??l.arrival_port,via=(t.ports||[]).slice(1,-1).filter(p=>p!==from&&p!==to),day=e.sail_date||(t.departure_at||``).slice(0,10);return[day?`Sails ${fmtCrDay(day)}`:``,`${from} → ${to}${via.length?`, via ${via.join(`, `)}`:``}`].filter(Boolean).join(` · `)}
function fmtCrNorm(s){return String(s||``).trim().toLowerCase()}

// Destination type-ahead: type a few letters, pick from the list (keyboard or tap).
function FmtCruiseCity({value,onChange,options,invalid}){
 let[open,setOpen]=x.useState(!1),[hi,setHi]=x.useState(0),box=x.useRef(null);
 let q=fmtCrNorm(value),all=options||[];
 let list=x.useMemo(()=>{if(!q)return all.slice(0,60);let a=all.filter(o=>fmtCrNorm(o.city).startsWith(q)),b=all.filter(o=>!fmtCrNorm(o.city).startsWith(q)&&(fmtCrNorm(o.city).includes(q)||fmtCrNorm(o.country).startsWith(q)||fmtCrNorm(o.region).includes(q)));return a.concat(b).slice(0,12)},[q,all]);
 x.useEffect(()=>{setHi(0)},[q]);
 x.useEffect(()=>{if(!open)return;let off=ev=>{box.current&&!box.current.contains(ev.target)&&setOpen(!1)};document.addEventListener(`mousedown`,off);document.addEventListener(`touchstart`,off);return()=>{document.removeEventListener(`mousedown`,off);document.removeEventListener(`touchstart`,off)}},[open]);
 let pick=o=>{onChange(o.city);setOpen(!1)};
 let key=ev=>{if(ev.key===`ArrowDown`){ev.preventDefault();setOpen(!0);setHi(i=>Math.min(i+1,list.length-1))}else if(ev.key===`ArrowUp`){ev.preventDefault();setHi(i=>Math.max(i-1,0))}else if(ev.key===`Enter`&&open&&list[hi]){ev.preventDefault();pick(list[hi])}else if(ev.key===`Escape`)setOpen(!1)};
 return fmtH(`div`,{className:`fcs-city`,ref:box},
  fmtH(`input`,{id:`cruise-destination`,type:`text`,autoComplete:`off`,role:`combobox`,"aria-expanded":open&&list.length>0,"aria-controls":`cruise-destination-list`,"aria-autocomplete":`list`,"aria-invalid":invalid||void 0,"aria-activedescendant":open&&list[hi]?`cruise-dest-${hi}`:void 0,placeholder:`Enter city`,value,
   onChange:e=>{onChange(e.target.value);setOpen(!0)},onFocus:()=>setOpen(!0),onKeyDown:key,"data-testid":`cruise-destination`,
   className:`w-full rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`}),
  open&&list.length>0&&fmtH(`ul`,{id:`cruise-destination-list`,role:`listbox`,className:`fcs-list`,"aria-label":`Destinations`},
   list.map((o,i)=>fmtH(`li`,{key:o.city,id:`cruise-dest-${i}`,role:`option`,"aria-selected":i===hi,className:`fcs-opt${i===hi?` is-hi`:``}`,"data-testid":`cruise-dest-opt`,
    onMouseDown:ev=>{ev.preventDefault();pick(o)},onMouseEnter:()=>setHi(i)},
    fmtH(`span`,{className:`fcs-opt-c`},o.city),o.country||o.region?fmtH(`span`,{className:`fcs-opt-r`},o.country&&o.region&&!o.region.includes(o.country)?`${o.country} · ${o.region}`:o.country||o.region):null))))}

function FmtCruiseForm({busy,last,travellers,setTravellers,onSearch}){
 let opts=zi({queryKey:[`cruise-options`],queryFn:async()=>(await K.get(`/cruises/options`)).data.data,staleTime:36e5});
 let months=opts.data?.months?.length?opts.data.months:fmtCrMonths(18);
 let[dest,setDest]=x.useState(`Chennai`),[month,setMonth]=x.useState(fmtCrDefMonth),[nights,setNights]=x.useState(``),[line,setLine]=x.useState(``),[err,setErr]=x.useState(``);
 // A recent search picked below the card fills the card again.
 x.useEffect(()=>{if(!last||!last.destination)return;setDest(last.destination);last.sail_month&&setMonth(last.sail_month);setNights(last.nights||``);setLine(last.cruise_line||``)},[last]);
 let lines=opts.data?.cruise_lines||[];
 let submit=ev=>{ev.preventDefault();let d=String(dest||``).trim();if(!d){setErr(`Pick a destination, for example Chennai or Kochi.`);return}
  let known=(opts.data?.destinations||[]).find(o=>fmtCrNorm(o.city)===fmtCrNorm(d));setErr(``);
  onSearch({destination:known?known.city:d,sail_month:month,...(nights?{nights}:{}),...(line?{cruise_line:line}:{}),travellers})};
 let tile=(cls,head,id,label,ctl)=>fmtH(`div`,{className:`rounded-lg border border-slate-200 bg-slate-50 p-3 ${cls}`},
  fmtH(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`},head),
  fmtH(`div`,{className:`space-y-1`},fmtH(`label`,{htmlFor:id,className:`block text-sm font-medium text-slate-700`},label),ctl));
 let sel=(id,v,on,list,tid)=>fmtH(`select`,{id,value:v,onChange:e=>on(e.target.value),"data-testid":tid,className:`fcs-sel w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`},list.map(([k,l])=>fmtH(`option`,{key:k,value:k},l)));
 return fmtH(`form`,{onSubmit:submit,className:`space-y-4 fcs-form`,"data-testid":`cruise-search`,noValidate:!0},
  fmtH(`div`,{className:`flex flex-col gap-3 lg:flex-row lg:items-stretch`},
   tile(`flex-[2] fcs-dest`,`Destination / river`,`cruise-destination`,`Destination or river`,fmtH(FmtCruiseCity,{value:dest,onChange:v=>{setDest(v);err&&setErr(``)},options:opts.data?.destinations,invalid:!!err})),
   tile(`lg:w-44`,`Sail month`,`cruise-month`,`Sail month`,sel(`cruise-month`,month,setMonth,months.map(m=>[m.value,m.label]),`cruise-month`)),
   tile(`lg:w-44`,`Nights`,`cruise-nights`,`Nights`,sel(`cruise-nights`,nights,setNights,FMT_CR_NIGHTS,`cruise-nights`)),
   tile(`lg:w-52`,`Cruise line`,`cruise-line`,`Cruise line`,sel(`cruise-line`,line,setLine,[[``,`All cruise lines`],...lines.map(l=>[l,l])],`cruise-line`)),
   tile(`lg:w-32`,`Travellers`,`cruise-travellers`,`Travellers`,fmtH(`input`,{id:`cruise-travellers`,type:`number`,min:1,max:12,value:travellers,onChange:e=>setTravellers(Math.max(1,Math.min(12,Number(e.target.value)||1))),className:`w-full rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`}))),
  err?fmtH(`p`,{className:`text-sm text-red-600`,role:`alert`},err):null,
  fmtH(J,{type:`submit`,disabled:busy},busy?`Searching…`:`Search cruises`))}
