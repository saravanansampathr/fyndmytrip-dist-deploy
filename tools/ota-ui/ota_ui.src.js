/* fyndmytrip OTA UI layer (design system + home/search/results upgrades +
   mobile app shell). Spliced into the compiled portal bundle by
   patch_ota_ui.py AFTER tools/booking-ux, so it can use that layer's fmtH()
   helper. Written against the bundle's own names:
   U = react/jsx-runtime, x = React, ft = useLocation, ht = useNavigate,
   Nn = NavLink, Mn = Link, Zf = currency formatter hook ({format}),
   Hp = service icon ({module}), $f = the service list used by the header.
   Every colour comes from the brand CSS variables (see ota_ui.css), so a
   white-label partner's theme carries through unchanged. */

// ---- brand name for white-label tenants -------------------------------------
// The compiled portal had "FyndMyTrip" typed into ~100 visible strings. The
// patch rewrites those to ${fmtBN()}, which is the tenant's own name once
// /whitelabel/current has answered (cached per host for the next visit).
var fmtBrandCache=(function(){try{return localStorage.getItem(`fmt.brand.`+location.host)}catch(_){return null}})();
function fmtBN(){return fmtBrandCache||`FyndMyTrip`}
function fmtBrandRemember(n){if(n&&n!==fmtBrandCache){fmtBrandCache=n;try{localStorage.setItem(`fmt.brand.`+location.host,n)}catch(_){}}}
function FmtBrandSync(){let b=fmtBrandInfo(),q=Pf();(0,x.useEffect)(()=>{q.data&&q.data.name&&fmtBrandRemember(b.name)},[q.data&&q.data.name]);return null}

// ---- recent searches -------------------------------------------------------
// Recorded from the search requests themselves (any form, any page), kept
// only in this browser, never sent anywhere. Re-running one uses the same
// sessionStorage hand-off the home page already uses (fmt.homeSearch.<svc>).
var FMT_RECENT_KEY=`fmt.recent.v1`,FMT_RECENT_MAX=6;
var FMT_SVC_PATH={flight:`/flights`,hotel:`/hotels`,bus:`/buses`};
function fmtRecentAll(){try{let v=JSON.parse(localStorage.getItem(FMT_RECENT_KEY)||`[]`);return Array.isArray(v)?v:[]}catch(_){return[]}}
function fmtRecentLabel(svc,p){
 if(svc===`hotel`)return{title:String(p.city||``),sub:[fmtShortDate(p.check_in_date),fmtShortDate(p.check_out_date)].filter(Boolean).join(` – `)+(p.guests?` · ${p.guests} guest${p.guests>1?`s`:``}`:``)};
 let o=p.origin||p.legs?.[0]?.origin||``,d=p.destination||p.legs?.[p.legs.length-1]?.destination||``,n=(+p.adults||0)+(+p.children||0)+(+p.infants||0);
 return{title:`${o} → ${d}`,sub:[fmtShortDate(p.departure_date||p.legs?.[0]?.departure_date),p.return_date?`Return ${fmtShortDate(p.return_date)}`:null,svc===`flight`&&n?`${n} traveller${n>1?`s`:``}`:null].filter(Boolean).join(` · `)}}
function fmtShortDate(d){if(!d)return``;let t=new Date(String(d).slice(0,10)+`T00:00:00`);return isNaN(t)?``:t.toLocaleDateString(`en-GB`,{day:`numeric`,month:`short`})}
function fmtIso(t){return t.getFullYear()+`-`+String(t.getMonth()+1).padStart(2,`0`)+`-`+String(t.getDate()).padStart(2,`0`)}
function fmtRecentSave(svc,p){try{if(!p||typeof p!==`object`)return;let l=fmtRecentLabel(svc,p);if(!l.title||l.title===` → `)return;
 let list=fmtRecentAll().filter(r=>!(r.svc===svc&&r.title===l.title));list.unshift({svc,title:l.title,sub:l.sub,payload:p,at:Date.now()});
 localStorage.setItem(FMT_RECENT_KEY,JSON.stringify(list.slice(0,FMT_RECENT_MAX*3)))}catch(_){}}
// Moves dates that are now in the past forward, keeping trip length.
function fmtFreshen(svc,p){let q={...p},today=new Date();today.setHours(0,0,0,0);let shift=0,first=q.departure_date||q.check_in_date;
 if(first){let f=new Date(String(first).slice(0,10)+`T00:00:00`);if(f<today)shift=Math.round((today-f)/864e5)+1}
 if(!shift)return q;let mv=d=>{if(!d)return d;let t=new Date(String(d).slice(0,10)+`T00:00:00`);t.setDate(t.getDate()+shift);return fmtIso(t)};
 [`departure_date`,`return_date`,`check_in_date`,`check_out_date`].forEach(k=>{q[k]&&(q[k]=mv(q[k]))});Array.isArray(q.legs)&&(q.legs=q.legs.map(l=>({...l,departure_date:mv(l.departure_date)})));return q}
function fmtRunSearch(svc,payload,nav){try{sessionStorage.setItem(`fmt.homeSearch.`+svc,JSON.stringify(fmtFreshen(svc,payload)))}catch(_){}
 let path=FMT_SVC_PATH[svc];location.pathname===path||!nav?location.assign(path):nav(path)}
(function(){try{if(window.__fmtXhrHooked)return;window.__fmtXhrHooked=!0;let O=XMLHttpRequest.prototype.open,S=XMLHttpRequest.prototype.send;
 XMLHttpRequest.prototype.open=function(m,u){this.__fmt=[String(m).toUpperCase(),String(u)];return O.apply(this,arguments)};
 XMLHttpRequest.prototype.send=function(b){try{let[m,u]=this.__fmt||[];if(m===`POST`&&typeof b===`string`){let r=u.match(/\/(flights|hotels|bus)\/search(?:\?|$)/);if(r){let svc={flights:`flight`,hotels:`hotel`,bus:`bus`}[r[1]];fmtRecentSave(svc,JSON.parse(b))}}}catch(_){}return S.apply(this,arguments)}}catch(_){}})();
function fmtSvcFromPath(p){return p===`/`||p.startsWith(`/flights`)?`flight`:p.startsWith(`/hotels`)?`hotel`:p.startsWith(`/buses`)?`bus`:null}
function FmtRecent(){let loc=ft(),nav=ht(),svc=fmtSvcFromPath(loc.pathname),[list,setList]=(0,x.useState)(()=>fmtRecentAll());
 if(!svc)return null;let mine=list.filter(r=>r.svc===svc).slice(0,FMT_RECENT_MAX);if(!mine.length)return null;
 function clear(){try{localStorage.setItem(FMT_RECENT_KEY,JSON.stringify(list.filter(r=>r.svc!==svc)))}catch(_){}setList(fmtRecentAll())}
 return fmtH(`div`,{className:`ota-recent`,"data-testid":`ota-recent`},
  fmtH(`div`,{className:`ota-recent-head`},fmtH(`span`,{className:`ota-eyebrow`},`Recent searches`),fmtH(`button`,{type:`button`,className:`ota-link-btn`,onClick:clear},`Clear`)),
  fmtH(`div`,{className:`ota-recent-row`,role:`list`},mine.map(r=>fmtH(`button`,{key:r.title+r.at,type:`button`,role:`listitem`,className:`ota-recent-chip`,onClick:()=>fmtRunSearch(svc,r.payload,nav),"aria-label":`Search again: ${r.title} ${r.sub}`},
   fmtH(Hp,{module:svc,className:`ota-recent-ic`}),fmtH(`span`,{className:`ota-recent-t`},fmtH(`strong`,{},r.title),r.sub&&fmtH(`small`,{},r.sub))))))}

// ---- service tabs (big icon row on top of the search card) -----------------
function FmtServiceTabs({home:home}){
 return fmtH(`nav`,{className:`ota-svc`,"aria-label":`What would you like to book?`,"data-testid":`ota-service-tabs`},$f.map(e=>fmtH(Nn,{key:e.to,to:e.to,className:({isActive:a})=>`ota-svc-tab${a||home&&e.module===`flight`?` is-on`:``}`},
  fmtH(`span`,{className:`ota-svc-ic`},fmtH(Hp,{module:e.module,className:`h-6 w-6`})),fmtH(`span`,{className:`ota-svc-l`},e.label))))}

// ---- phones: once results are showing, the search form folds into a summary
function FmtSearchSummary(){let loc=ft(),svc=fmtSvcFromPath(loc.pathname),[open,setOpen]=(0,x.useState)(!1);
 (0,x.useEffect)(()=>{document.documentElement.classList.toggle(`ota-modify-open`,open)},[open]);
 if(svc!==`flight`)return null;let last=fmtRecentAll().find(r=>r.svc===svc);if(!last)return null;
 return fmtH(`div`,{className:`ota-summary`,"data-testid":`ota-search-summary`},fmtH(Hp,{module:svc,className:`ota-recent-ic`}),
  fmtH(`span`,{className:`ota-recent-t`},fmtH(`strong`,{},last.title),last.sub&&fmtH(`small`,{},last.sub)),
  fmtH(`button`,{type:`button`,className:`ota-summary-btn`,onClick:()=>setOpen(!open),"aria-expanded":open},open?`Done`:`Modify`))}

// ---- flight results: date strip + quick sort tabs ---------------------------
function FmtDateStrip({date:date,offers:offers}){let{format:f}=Zf(),box=(0,x.useRef)(null),[edge,setEdge]=(0,x.useState)({l:!1,r:!0});
 (0,x.useEffect)(()=>{let h=document.documentElement;h.classList.add(`ota-has-results`);return()=>{h.classList.remove(`ota-has-results`,`ota-modify-open`)}},[]);
 function seen(){let b=box.current;b&&setEdge({l:b.scrollLeft>4,r:b.scrollLeft+b.clientWidth<b.scrollWidth-4})}
 (0,x.useEffect)(()=>{let c=()=>{let b=box.current,on=b&&b.querySelector(`.is-on`);on&&(b.scrollLeft=on.offsetLeft-(b.clientWidth-on.clientWidth)/2);seen()};c();let t=setTimeout(c,120);return()=>clearTimeout(t)},[date]);
 if(!date)return null;
 let base=new Date(String(date).slice(0,10)+`T00:00:00`),today=new Date();today.setHours(0,0,0,0);if(isNaN(base))return null;
 let cheapest=offers&&offers.length?Math.min(...offers.map(o=>+o.gross_amount)):null,days=[];
 for(let i=-30;i<=60;i++){let d=new Date(base);d.setDate(d.getDate()+i);d>=today&&days.push(d)}
 function go(d){let last=fmtRecentAll().find(r=>r.svc===`flight`);if(!last)return;let p={...last.payload,departure_date:fmtIso(d)};
  if(p.return_date&&p.return_date<p.departure_date){let r=new Date(d);r.setDate(r.getDate()+((new Date(last.payload.return_date)-new Date(last.payload.departure_date))/864e5||1));p.return_date=fmtIso(r)}
  Array.isArray(p.legs)&&p.legs.length&&(p.legs=[{...p.legs[0],departure_date:fmtIso(d)},...p.legs.slice(1)]);fmtRunSearch(`flight`,p,null)}
 function move(n){let b=box.current;b&&b.scrollBy({left:n*Math.max(110,b.clientWidth-110),behavior:`smooth`})}
 return fmtH(`div`,{className:`ota-dates-w`},
  fmtH(`button`,{type:`button`,className:`ota-dates-nav is-prev`,"aria-label":`Earlier dates`,disabled:!edge.l,onClick:()=>move(-1),"data-testid":`ota-date-prev`},fmtH(`svg`,{viewBox:`0 0 24 24`,width:20,height:20,fill:`none`,stroke:`currentColor`,strokeWidth:2.5,strokeLinecap:`round`,strokeLinejoin:`round`,"aria-hidden":!0},fmtH(`path`,{d:`M15 18l-6-6 6-6`}))),
  fmtH(`div`,{ref:box,onScroll:seen,className:`ota-dates`,role:`tablist`,"aria-label":`Change travel date`,"data-testid":`ota-date-strip`},days.map(d=>{let on=fmtIso(d)===String(date).slice(0,10);
  return fmtH(`button`,{key:fmtIso(d),type:`button`,role:`tab`,"aria-selected":on,className:`ota-date${on?` is-on`:``}`,onClick:()=>on||go(d)},
   fmtH(`span`,{className:`ota-date-d`},d.toLocaleDateString(`en-GB`,{weekday:`short`,day:`numeric`,month:`short`})),
   fmtH(`span`,{className:`ota-date-p`},on&&cheapest!=null?f(cheapest):on?``:`View fares`))})),
  fmtH(`button`,{type:`button`,className:`ota-dates-nav is-next`,"aria-label":`Later dates`,disabled:!edge.r,onClick:()=>move(1),"data-testid":`ota-date-next`},fmtH(`svg`,{viewBox:`0 0 24 24`,width:20,height:20,fill:`none`,stroke:`currentColor`,strokeWidth:2.5,strokeLinecap:`round`,strokeLinejoin:`round`,"aria-hidden":!0},fmtH(`path`,{d:`M9 18l6-6-6-6`}))))}
function fmtDur(m){m=+m||0;return`${Math.floor(m/60)}h ${String(m%60).padStart(2,`0`)}m`}
function FmtSortTabs({value:v,onChange:set,offers:offers}){let{format:f}=Zf();if(!offers||offers.length<2)return null;
 let cheap=offers.reduce((a,b)=>+b.gross_amount<+a.gross_amount?b:a),fast=offers.reduce((a,b)=>(+b.duration_minutes||1e9)<(+a.duration_minutes||1e9)?b:a),
 early=offers.reduce((a,b)=>new Date(b.segments?.[0]?.departure_at)<new Date(a.segments?.[0]?.departure_at)?b:a);
 let tabs=[[`relevance`,`Best`,`Recommended`],[`price_asc`,`Cheapest`,f(cheap.gross_amount)],[`duration_asc`,`Fastest`,fmtDur(fast.duration_minutes)],[`departure_asc`,`Earliest`,String(early.segments?.[0]?.departure_at||``).slice(11,16)]];
 return fmtH(`div`,{className:`ota-sort`,role:`tablist`,"aria-label":`Sort flights`,"data-testid":`ota-sort-tabs`},tabs.map(([k,l,s])=>fmtH(`button`,{key:k,type:`button`,role:`tab`,"aria-selected":v===k,className:`ota-sort-tab${v===k?` is-on`:``}`,onClick:()=>set(k)},fmtH(`strong`,{},l),fmtH(`small`,{},s))))}

// ---- home: why-book strip + app/partner promo -------------------------------
function FmtWhyBook(){let br=fmtBrandInfo();
 let items=[[`🏷️`,`Best fares, no surprises`,`The price you see includes taxes and fees. Your fare is held while you pay.`],[`🔒`,`Safe, secure payments`,`UPI, cards, netbanking and wallets through PCI-DSS certified gateways.`],[`⚡`,`Instant confirmation`,`E-tickets and vouchers by email, SMS and WhatsApp in seconds.`],[`🎧`,`Help when you need it`,`Real people on call, chat and email, before, during and after your trip.`]];
 return fmtH(`section`,{className:`ota-why`,"aria-label":`Book with confidence`,"data-testid":`ota-why`},fmtH(`h2`,{className:`ota-h2`},`Book with confidence on ${br.name}`),
  fmtH(`ul`,{className:`ota-why-grid`},items.map(([ic,t,d])=>fmtH(`li`,{key:t,className:`ota-why-card`},fmtH(`span`,{className:`ota-why-ic`,"aria-hidden":`true`},ic),fmtH(`strong`,{},t),fmtH(`p`,{},d)))))}

function FmtBrandName(){return fmtBrandInfo().name}

// ---- portal app shell on phones: the sidebar becomes a drawer ---------------
function FmtAppBar(){let br=fmtBrandInfo(),loc=ft(),[open,setOpen]=(0,x.useState)(!1);
 (0,x.useEffect)(()=>{setOpen(!1)},[loc.pathname]);
 (0,x.useEffect)(()=>{document.documentElement.classList.toggle(`fmt-side-open`,open);let k=e=>{e.key===`Escape`&&setOpen(!1)};document.addEventListener(`keydown`,k);return()=>document.removeEventListener(`keydown`,k)},[open]);
 return fmtH(x.Fragment,{},
  fmtH(`div`,{className:`fmt-appbar`,"data-testid":`fmt-appbar`},
   fmtH(`button`,{type:`button`,className:`fmt-appbar-btn`,onClick:()=>setOpen(!open),"aria-label":open?`Close menu`:`Open menu`,"aria-expanded":open,"aria-controls":`fmt-side`},open?`✕`:`☰`),
   fmtH(Mn,{to:`/dashboard`,className:`fmt-appbar-brand`},br.name)),
  fmtH(`div`,{className:`fmt-side-scrim`,onClick:()=>setOpen(!1),"aria-hidden":`true`}))}

// Broken images (a supplier photo that 404s) become a brand-coloured tile
// instead of showing their alt text over an empty box.
(function(){try{document.addEventListener(`error`,e=>{let t=e.target;t&&t.tagName===`IMG`&&!t.classList.contains(`ota-img-fallback`)&&(t.classList.add(`ota-img-fallback`),t.setAttribute(`data-alt`,t.alt||``),t.alt=``)},!0)}catch(_){}})();

// Accessible names for the compiled pages' unlabelled controls (sort and
// title selects, filter sliders): taken from the nearest visible text.
(function(){try{let name=el=>{if(el.getAttribute(`aria-label`)||el.labels&&el.labels.length||el.getAttribute(`aria-labelledby`))return;
 if(el.tagName===`SELECT`){let o=[...el.options].map(o=>o.text);if(o.includes(`Relevance`))return el.setAttribute(`aria-label`,`Sort by`);if(o.includes(`Mr`)||o.includes(`Mrs`))return el.setAttribute(`aria-label`,`Title`)}
 let p=el.parentElement,t=``;for(let i=0;i<3&&p&&!t;i++,p=p.parentElement){let c=[...p.childNodes].find(n=>n!==el&&!n.contains?.(el)&&(n.textContent||``).trim());t=c?c.textContent.trim():``}
 el.setAttribute(`aria-label`,(t||el.placeholder||el.name||el.type||`Field`).replace(/\s+/g,` `).slice(0,60))};
 let run=()=>document.querySelectorAll(`#root select, #root input:not([type=hidden])`).forEach(name);
 new MutationObserver(()=>{clearTimeout(run.t);run.t=setTimeout(run,150)}).observe(document.documentElement,{childList:!0,subtree:!0})}catch(_){}})();
