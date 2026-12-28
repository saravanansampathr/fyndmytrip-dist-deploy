/* fyndmytrip search UX layer: one-way / round-trip toggle, "Add return" tile,
   an OTA calendar for every travel date (two months on desktop, a bottom sheet
   on phones, Today / Tomorrow chips, range shading between the two dates) and
   a sticky service bar under the header. Spliced into the compiled portal by
   patch_search_ux.py, after the premium UI layer (fmtH, Hp exist).
   The calendar only sets the input's value the way a person typing would (the
   native setter + an input event), so React's own onChange keeps the state. */

// ---- brand name without the admin label: "FyndMyTrip (Master)" -> "FyndMyTrip"
function fmtCleanBN(v){return v?String(v).replace(/\s*\((master|default)\)\s*$/i,``).trim():v}

// ---- trip type toggle (bus) -------------------------------------------------------
function FmtTripType({value:v,onChange:on,options:o}){
 return fmtH(`div`,{className:`fsx-trip`,role:`radiogroup`,"aria-label":`Trip type`},o.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,role:`radio`,"aria-checked":v===k,"data-testid":`trip-${k}`,className:`fsx-trip-b${v===k?` is-on`:``}`,onClick:()=>v!==k&&on(k)},fmtH(`span`,{className:`fsx-trip-dot`,"aria-hidden":`true`}),l)))}

// ---- "Add return" tile: switches the form to round trip, then opens the return calendar
function FmtAddReturn({onClick:onClick,label:label}){
 function go(ev){let el=ev.currentTarget,form=el.closest(`form`);
  if(onClick)onClick();else for(let n=el;n&&n!==document.body;n=n.parentElement){let b=[...n.querySelectorAll(`button`)].find(b=>/^\s*round\s*trip\s*$/i.test(b.textContent||``));if(b){b.click();break}}
  fsxAfterRoute(form)}
 return fmtH(`div`,{className:`fsx-addret-w`},fmtH(`span`,{className:`fsx-cap`},label||`Return`),
  fmtH(`button`,{type:`button`,className:`fsx-addret`,"data-testid":`add-return`,onClick:go},fmtH(`b`,{},`+ Add return`),fmtH(`small`,{},`Book both ways`)))}
// round trip: the From / To fields come first. With both filled, one calendar
// takes the departure date and then the return date; with one missing, that
// field gets the focus and the calendar opens once both are filled.
function fsxRoute(form){if(!form)return[];let d=form.querySelector(`input[type=date]`);
 return[...form.querySelectorAll(`input:not([type=date]):not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=number])`)].filter(i=>i.offsetParent&&!i.disabled&&(!d||i.compareDocumentPosition(d)&Node.DOCUMENT_POSITION_FOLLOWING)).slice(0,2)}
function fsxAfterRoute(form){setTimeout(()=>{if(!form||!form.isConnected)return;let gap=fsxRoute(form).find(i=>!String(i.value||``).trim());
 if(gap){form.dataset.fsxRtWait=`1`;gap.focus({preventScroll:!1});return}delete form.dataset.fsxRtWait;
 let t=0,wait=()=>{if(form.querySelectorAll(`input[type=date]`).length>1||++t>20)fsxOpenSoon(form,0);else setTimeout(wait,50)};wait()},40)}
// once From and To are both filled (and the person has left those fields), open the calendar
function fsxRouteDone(ev){let form=ev.target&&ev.target.closest&&ev.target.closest(`form[data-fsx-rt-wait]`);if(!form)return;
 setTimeout(()=>{if(!form.isConnected||!form.dataset.fsxRtWait)return;let r=fsxRoute(form);if(r.includes(document.activeElement)||r.some(i=>!String(i.value||``).trim()))return;
  if(document.querySelector(`[role=listbox]:not([hidden]),[role=option]`)&&form.contains(document.querySelector(`[role=listbox],[role=option]`)))return;
  delete form.dataset.fsxRtWait;fsxOpenSoon(form,0)},250)}
// open the calendar of the n-th date field of a form once React has drawn it
function fsxOpenSoon(form,n){let t=0,tick=()=>{let ins=form&&form.isConnected?[...form.querySelectorAll(`input[type=date]`)]:[],el=ins[n];if(el){fsxCalOpen(el);return}if(++t<20)setTimeout(tick,50)};setTimeout(tick,30)}

// ---- calendar ------------------------------------------------------------------------
var FSX_MON=[`January`,`February`,`March`,`April`,`May`,`June`,`July`,`August`,`September`,`October`,`November`,`December`];
var FSX_DOW=[`Mo`,`Tu`,`We`,`Th`,`Fr`,`Sa`,`Su`];
function fsxIso(d){return`${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,`0`)}-${String(d.getDate()).padStart(2,`0`)}`}
function fsxParse(v){let m=/^(\d{4})-(\d{2})-(\d{2})$/.exec(v||``);return m?new Date(+m[1],+m[2]-1,+m[3]):null}
function fsxAdd(d,n){let x=new Date(d);x.setDate(x.getDate()+n);return x}
function fsxEsc(v){return String(v).replace(/[&<>"']/g,c=>`&#${c.charCodeAt(0)};`)}
function fsxToday(){let d=new Date;d.setHours(0,0,0,0);return d}
function fsxLabel(inp){let l=inp.id&&document.querySelector(`label[for="${CSS.escape(inp.id)}"]`);return((l&&l.textContent)||(inp.closest(`label`)?.querySelector(`span:not(.fpu-date)`)?.textContent)||inp.getAttribute(`aria-label`)||inp.name||``).trim()}
// travel dates only: never birth dates, passport dates or report filters
function fsxWants(inp){
 if(inp.disabled||inp.closest(`[data-fsx-off]`))return!1;
 let p=location.pathname;if(/checkout|\/admin|\/partner|\/dashboard|\/reports?|\/settings/.test(p))return!1;
 let t=(inp.id+` `+inp.name+` `+fsxLabel(inp)).toLowerCase();if(/birth|dob|expir|issue|passport|valid/.test(t))return!1;
 if(inp.closest(`[data-testid=fsp-holiday-dates]`))return!0;
 return!!(inp.closest(`.fpu-search`)||inp.closest(`[data-fsx-cal]`))}
// the other end of a date range: the field whose min is this one's value, or this one's min field
function fsxPair(inp){let f=inp.closest(`form`)||inp.closest(`[data-fsx-cal]`);for(let n=inp.parentElement;!f&&n&&n!==document.body;n=n.parentElement)if(n.querySelectorAll(`input[type=date]`).length>1)f=n;if(!f)return{};let all=[...f.querySelectorAll(`input[type=date]`)],i=all.indexOf(inp);
 let start=inp.min&&i>0&&all[i-1].value===inp.min?all[i-1]:null,end=null;
 if(!start&&all[i+1]&&(all[i+1].min===inp.value||/return|check-?out|end|to$/i.test(all[i+1].id+fsxLabel(all[i+1]))))end=all[i+1];
 return{start,end}}
function fsxSet(inp,v){let set=Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,`value`).set;set.call(inp,v);inp.dispatchEvent(new Event(`input`,{bubbles:!0}));inp.dispatchEvent(new Event(`change`,{bubbles:!0}))}
var fsxCal=null;
function fsxClose(){if(!fsxCal)return;let c=fsxCal;fsxCal=null;c.el.remove();c.back&&c.back.remove();document.documentElement.classList.remove(`fsx-cal-open`);window.removeEventListener(`resize`,fsxPlace);window.removeEventListener(`scroll`,fsxPlace,!0);c.inp.setAttribute(`aria-expanded`,`false`);c.focusBack&&c.inp.focus({preventScroll:!0})}
function fsxPhone(){return window.matchMedia(`(max-width:767px)`).matches}
function fsxCalOpen(inp){
 if(fsxCal&&fsxCal.inp===inp)return;fsxClose();
 let today=fsxToday(),min=fsxParse(inp.min)||today;if(min<today)min=today;let max=fsxParse(inp.max);
 let{start,end}=fsxPair(inp),sel=fsxParse(inp.value),anchor=start&&fsxParse(start.value);
 let view=new Date((sel||anchor||min).getFullYear(),(sel||anchor||min).getMonth(),1);
 let phone=fsxPhone(),el=document.createElement(`div`);el.className=`fsx-cal`+(phone?` fsx-cal--sheet`:``);el.setAttribute(`role`,`dialog`);el.setAttribute(`aria-modal`,phone?`true`:`false`);el.setAttribute(`aria-label`,`Choose ${fsxLabel(inp)||`date`}`);el.dataset.testid=`fsx-cal`;
 let back=null;if(phone){back=document.createElement(`div`);back.className=`fsx-cal-back`;back.addEventListener(`click`,fsxClose);document.body.appendChild(back)}
 document.body.appendChild(el);fsxCal={inp,el,back,focusBack:!1};inp.setAttribute(`aria-expanded`,`true`);document.documentElement.classList.toggle(`fsx-cal-open`,phone);
 let focus=sel||anchor||min;
 function pick(d){if(d<min||max&&d>max)return;fsxSet(inp,fsxIso(d));
  // a new start after the current end clears the end; then go straight to the end date
  // one calendar for both dates: after the start date it stays open for the end date
  if(end){let night=/check-?out/i.test(end.id+fsxLabel(end)),emin=night?fsxAdd(d,1):d,e=fsxParse(end.value);if(e&&e<emin)fsxSet(end,fsxIso(emin));
   inp.setAttribute(`aria-expanded`,`false`);start=inp;anchor=d;inp=end;end=null;fsxCal.inp=inp;inp.setAttribute(`aria-expanded`,`true`);
   sel=fsxParse(inp.value);min=emin;max=fsxParse(inp.max);focus=sel&&sel>=min?sel:min;el.setAttribute(`aria-label`,`Choose ${fsxLabel(inp)||`date`}`);
   draw();setTimeout(()=>el.querySelector(`.fsx-d.is-focus:not([disabled])`)?.focus({preventScroll:!0}),0);return}
  fsxCal.focusBack=!0;fsxClose()}
 function chips(){let out=[];if(start&&anchor){let night=/check-?out/i.test(inp.id+fsxLabel(inp));
   (night?[[1,`1 night`],[2,`2 nights`],[3,`3 nights`],[7,`1 week`]]:[[0,`Same day`],[1,`Next day`],[2,`+2 days`],[7,`+1 week`]]).forEach(([n,l])=>out.push([fsxAdd(anchor,n),l]))}
  else{[[0,`Today`],[1,`Tomorrow`],[2,`Day after`]].forEach(([n,l])=>out.push([fsxAdd(today,n),l]));let sat=fsxAdd(today,(6-today.getDay()+7)%7||7);out.push([sat,`This weekend`])}
  return out.filter(([d])=>d>=min&&(!max||d<=max))}
 function month(base){let y=base.getFullYear(),m=base.getMonth(),first=new Date(y,m,1),pad=(first.getDay()+6)%7,days=new Date(y,m+1,0).getDate();
  let rs=anchor,re=sel;if(end){rs=sel;re=fsxParse(end.value)}
  let h=`<div class="fsx-m"><div class="fsx-m-h">${FSX_MON[m]} ${y}</div><div class="fsx-g" role="grid">`+FSX_DOW.map((d,i)=>`<span class="fsx-dow${i>4?` is-we`:``}" aria-hidden="true">${d}</span>`).join(``);
  for(let i=0;i<pad;i++)h+=`<span></span>`;
  for(let d=1;d<=days;d++){let dt=new Date(y,m,d),iso=fsxIso(dt),off=dt<min||max&&dt>max,cls=[`fsx-d`];
   if(+dt===+today)cls.push(`is-today`);if(sel&&+dt===+sel)cls.push(`is-sel`);if(rs&&re&&dt>rs&&dt<re)cls.push(`is-in`);if(rs&&+dt===+rs&&re&&re>rs)cls.push(`is-rs`);if(re&&+dt===+re&&rs&&re>rs)cls.push(`is-re`);
   if(+dt===+focus)cls.push(`is-focus`);let wd=dt.getDay();if(wd===0||wd===6)cls.push(`is-we`);
   h+=`<button type="button" class="${cls.join(` `)}" data-d="${iso}" ${off?`disabled`:``} tabindex="${+dt===+focus?0:-1}" aria-label="${dt.toDateString()}"${sel&&+dt===+sel?` aria-pressed="true"`:``}>${d}</button>`}
  return h+`</div></div>`}
 function draw(){let n=fsxPhone()?1:2,second=new Date(view.getFullYear(),view.getMonth()+1,1);
  let canPrev=new Date(view.getFullYear(),view.getMonth(),0)>=new Date(min.getFullYear(),min.getMonth(),1),canNext=!max||second<=max;
  let title=fsxLabel(inp)||`Select date`,sub=start&&anchor?`From ${fsxAdd(anchor,0).toDateString().slice(4)}`:``;
  el.innerHTML=`<div class="fsx-cal-top"><div><b>${fsxEsc(title)}</b>${sub?`<small>${fsxEsc(sub)}</small>`:``}</div><button type="button" class="fsx-x" aria-label="Close">×</button></div>`+
   `<div class="fsx-chips">`+chips().map(([d,l])=>`<button type="button" class="fsx-chip${sel&&+d===+sel?` is-on`:``}" data-d="${fsxIso(d)}"><b>${l}</b><small>${d.toDateString().slice(0,10)}</small></button>`).join(``)+`</div>`+
   `<div class="fsx-nav"><button type="button" class="fsx-pv" aria-label="Previous month" ${canPrev?``:`disabled`}>‹</button><button type="button" class="fsx-nx" aria-label="Next month" ${canNext?``:`disabled`}>›</button></div>`+
   `<div class="fsx-ms">`+month(view)+(n>1?month(second):``)+`</div>`;
  fsxPlace()}
 el.addEventListener(`click`,ev=>{let b=ev.target.closest(`button`);if(!b||b.disabled)return;ev.preventDefault();
  if(b.classList.contains(`fsx-x`)){fsxCal.focusBack=!0;fsxClose();return}
  if(b.classList.contains(`fsx-pv`)){view=new Date(view.getFullYear(),view.getMonth()-1,1);draw();return}
  if(b.classList.contains(`fsx-nx`)){view=new Date(view.getFullYear(),view.getMonth()+1,1);draw();return}
  if(b.dataset.d)pick(fsxParse(b.dataset.d))});
 el.addEventListener(`keydown`,ev=>{let k=ev.key;if(k===`Escape`){ev.preventDefault();fsxCal.focusBack=!0;fsxClose();return}
  let mv={ArrowLeft:-1,ArrowRight:1,ArrowUp:-7,ArrowDown:7}[k];if(mv==null)return;ev.preventDefault();let nf=fsxAdd(focus,mv);if(nf<min||max&&nf>max)return;focus=nf;
  let last=new Date(view.getFullYear(),view.getMonth()+(fsxPhone()?1:2),0);if(focus<view)view=new Date(focus.getFullYear(),focus.getMonth(),1);else if(focus>last)view=new Date(focus.getFullYear(),focus.getMonth()-(fsxPhone()?0:1),1);
  draw();el.querySelector(`.fsx-d.is-focus`)?.focus()});
 draw();setTimeout(()=>(el.querySelector(`.fsx-d.is-focus:not([disabled])`)||el.querySelector(`.fsx-d:not([disabled])`))?.focus({preventScroll:!0}),0);
 window.addEventListener(`resize`,fsxPlace);window.addEventListener(`scroll`,fsxPlace,!0)}
function fsxPlace(){if(!fsxCal)return;let{inp,el}=fsxCal;if(!inp.isConnected){fsxClose();return}if(el.classList.contains(`fsx-cal--sheet`))return;
 let tile=inp.closest(`.fpu-tile`)||inp,box=tile.getBoundingClientRect(),w=el.offsetWidth,h=el.offsetHeight,vw=document.documentElement.clientWidth;
 // room below the field: scroll the page once so the calendar opens under it
 if(!fsxCal.scrolled){fsxCal.scrolled=1;let need=Math.ceil(box.bottom+8+h-(window.innerHeight-24));if(need>0){let hh=parseInt(getComputedStyle(document.documentElement).getPropertyValue(`--fsx-hh`))||64;window.scrollBy(0,Math.min(need,box.top-hh-70));box=tile.getBoundingClientRect()}}
 let left=box.left+w>vw-8?box.right-w:box.left;left=Math.min(Math.max(8,left),vw-w-8);let top=box.bottom+8;if(top+h>window.innerHeight-2&&box.top-el.offsetHeight-8>8)top=box.top-el.offsetHeight-8;
 el.style.left=left+`px`;el.style.top=top+`px`}
function fsxBindDates(){
 document.querySelectorAll(`#root input[type=date]`).forEach(inp=>{
  let on=fsxWants(inp);
  if(on&&!inp.dataset.fsxCal){inp.dataset.fsxCal=`1`;inp.readOnly=!0;inp.setAttribute(`aria-haspopup`,`dialog`);inp.classList.add(`fsx-cal-in`)}
  else if(!on&&inp.dataset.fsxCal){delete inp.dataset.fsxCal;inp.readOnly=!1;inp.classList.remove(`fsx-cal-in`)}})}
// one listener for every managed date field (fields come and go with React)
function fsxDocEvents(){
 let hit=ev=>{let inp=ev.target&&ev.target.closest&&ev.target.closest(`input[data-fsx-cal]`);if(!inp){let t=ev.target&&ev.target.closest&&ev.target.closest(`.fpu-tile`);inp=t&&t.querySelector(`input[data-fsx-cal]`);if(inp&&ev.target.closest(`button,a,select,input:not([type=date])`))inp=null}return inp};
 document.addEventListener(`click`,ev=>{let inp=hit(ev);if(inp){ev.preventDefault();ev.stopPropagation();fsxCalOpen(inp);return}
  if(fsxCal&&!fsxCal.el.contains(ev.target))fsxClose()},!0);
 document.addEventListener(`focusout`,fsxRouteDone,!0);document.addEventListener(`change`,fsxRouteDone,!0);
 document.addEventListener(`keydown`,ev=>{let inp=ev.target&&ev.target.matches&&ev.target.matches(`input[data-fsx-cal]`)?ev.target:null;
  if(inp&&(ev.key===`Enter`||ev.key===` `||ev.key===`ArrowDown`)){ev.preventDefault();fsxCalOpen(inp)}},!0)}

// ---- the tile that holds the travel dates: two equal columns ---------------------------
function fsxDateTiles(){document.querySelectorAll(`.fpu-search .fpu-tile`).forEach(t=>{let n=t.querySelectorAll(`input[type=date]`).length,ar=!!t.querySelector(`.fsx-addret`);t.classList.toggle(`fsx-dates`,n>0&&(n>1||ar))})}

// ---- sticky service bar: the service icons stay under the header while scrolling ---------
function fsxSvcBar(){
 let src=document.querySelector(`[data-testid=ota-service-tabs]`),bar=document.getElementById(`fsx-svcbar`),hdr=document.querySelector(`#root header`);
 let hh=hdr?Math.round(hdr.getBoundingClientRect().height):0;document.documentElement.style.setProperty(`--fsx-hh`,hh+`px`);
 if(!src||!hdr||getComputedStyle(src).display===`none`){if(bar){bar.remove();document.documentElement.classList.remove(`fsx-bar-on`)}return}
 let sig=[...src.querySelectorAll(`a`)].map(a=>a.getAttribute(`href`)+(a.classList.contains(`is-on`)?`*`:``)).join(`|`);
 if(!bar){bar=document.createElement(`nav`);bar.id=`fsx-svcbar`;bar.className=`fsx-svcbar`;bar.setAttribute(`aria-label`,`Switch service`);bar.dataset.testid=`fsx-svcbar`;document.body.appendChild(bar);
  bar.addEventListener(`click`,ev=>{let a=ev.target.closest(`a[data-to]`);if(!a)return;ev.preventDefault();let s=document.querySelector(`[data-testid=ota-service-tabs]`),o=s&&[...s.querySelectorAll(`a`)].find(x=>x.getAttribute(`href`)===a.dataset.to);
   if(o&&!o.classList.contains(`is-on`))o.click();window.scrollTo({top:0,behavior:`smooth`})})}
 if(bar._sig!==sig){bar._sig=sig;bar.innerHTML=`<div class="fsx-svcbar-in">`+[...src.querySelectorAll(`a`)].map(a=>{let ic=a.querySelector(`.ota-svc-ic`),l=a.querySelector(`.ota-svc-l`);
   return`<a href="${fsxEsc(a.getAttribute(`href`))}" data-to="${fsxEsc(a.getAttribute(`href`))}" class="fsx-sb${a.classList.contains(`is-on`)?` is-on`:``}"${a.classList.contains(`is-on`)?` aria-current="page"`:``}><span class="fsx-sb-ic">${ic?ic.innerHTML:``}</span><span>${fsxEsc(l?l.textContent:``)}</span></a>`}).join(``)+`</div>`}
 let r=src.getBoundingClientRect(),show=r.bottom<hh+4;
 // Logged-in pages have a sidebar: the bar centres over the content beside it, never over the sidebar.
 let col=document.querySelector(`#root main`)||hdr,cr=col.getBoundingClientRect();
 bar.style.left=Math.max(0,Math.round(cr.left))+`px`;bar.style.right=Math.max(0,Math.round(document.documentElement.clientWidth-cr.right))+`px`;
 bar.style.top=hh+`px`;bar.classList.toggle(`is-on`,show);document.documentElement.classList.toggle(`fsx-bar-on`,show);
 bar.inert=!show}

// phones: the floating "Filters" button steps aside while it would sit on
// top of the search form (it covered the Search button)
function fsxFab(){let fb=document.querySelector(`.fmt-filter-fab`);if(!fb)return;let d=document.documentElement;
 if(d.classList.contains(`fmt-sheet-open`)){d.classList.remove(`fsx-fab-away`);return}
 let b=fb.getBoundingClientRect();if(!b.height){return}
 let hit=[...document.querySelectorAll(`form.fpu-search`)].some(f=>{let r=f.getBoundingClientRect();return r.height&&r.top<b.bottom+8&&r.bottom>b.top-8});
 d.classList.toggle(`fsx-fab-away`,hit)}

function fsxScan(){try{fsxBindDates();fsxDateTiles();fsxSvcBar();fsxFab();if(fsxCal&&!fsxCal.inp.isConnected)fsxClose()}catch(e){}}
(function(){if(typeof window===`undefined`||window.__fsx)return;window.__fsx=1;
 let t=0,kick=()=>{if(t)return;t=requestAnimationFrame(()=>{t=0;fsxScan()})};
 let start=()=>{fsxDocEvents();fsxScan();new MutationObserver(kick).observe(document.body,{childList:!0,subtree:!0,attributes:!0,attributeFilter:[`class`]});
  window.addEventListener(`scroll`,()=>{fsxSvcBar();fsxFab()},{passive:!0});window.addEventListener(`resize`,kick);setInterval(fsxScan,800)};
 document.readyState===`loading`?document.addEventListener(`DOMContentLoaded`,start):start()})();
