/* fyndmytrip premium UI layer: one look for every search box, date field,
   slider and header across the portal (see docs/design-system.md).
   Spliced into the compiled portal by patch_premium_ui.py (last UI layer, so
   fmtH and Mn exist). Bundle names: U = jsx-runtime, x = React, Mn = Link.
   The DOM part only adds classes and small overlays; it never moves or
   removes nodes React owns. */

// ---- header: quick links for visitors (My trips, Support) -------------------
function FmtUtilNav(){
 return fmtH(`nav`,{className:`fpu-unav`,"aria-label":`Bookings and help`},
  fmtH(Mn,{to:`/my-bookings`,className:`fpu-unav-a`},fmtH(`span`,{"aria-hidden":`true`,className:`fpu-ico`},`🧳`),`My trips`),
  fmtH(Mn,{to:`/contact-us`,className:`fpu-unav-a`},fmtH(`span`,{"aria-hidden":`true`,className:`fpu-ico`},`🎧`),`24/7 support`))}

// ---- DOM enhancer -----------------------------------------------------------------
var FPU_MON=[`Jan`,`Feb`,`Mar`,`Apr`,`May`,`Jun`,`Jul`,`Aug`,`Sep`,`Oct`,`Nov`,`Dec`];
var FPU_DAY=[`Sunday`,`Monday`,`Tuesday`,`Wednesday`,`Thursday`,`Friday`,`Saturday`];
function fpuDate(v,short){let m=/^(\d{4})-(\d{2})-(\d{2})$/.exec(v||``);if(!m)return null;let d=new Date(+m[1],+m[2]-1,+m[3]);return{main:`${+m[3]} ${FPU_MON[+m[2]-1]} `+(short?`’`+m[1].slice(2):m[1]),day:FPU_DAY[d.getDay()]}}
function fpuDateField(inp){
 let par=inp.parentElement;if(!par)return;
 if(!inp.dataset.fpu){inp.dataset.fpu=`1`;inp.classList.add(`fpu-date-in`);
  if(getComputedStyle(par).position===`static`)par.style.position=`relative`;
  let o=document.createElement(`span`);o.className=`fpu-date`;o.setAttribute(`aria-hidden`,`true`);par.appendChild(o);inp._fpuO=o;
  inp.addEventListener(`click`,()=>{if(inp.dataset.fsxCal)return;try{inp.showPicker&&inp.showPicker()}catch(_){}});
  inp.addEventListener(`input`,()=>fpuDateField(inp));inp.addEventListener(`change`,()=>fpuDateField(inp))}
 let o=inp._fpuO;if(!o||!o.isConnected)return;
 let big=!!inp.closest(`.fpu-search`),f=fpuDate(inp.value,big&&!!inp.closest(`.fpu-tileN,.fsx-dates`)),key=(inp.value||``)+big+inp.offsetTop+`/`+inp.offsetLeft+`/`+inp.offsetWidth+`/`+inp.offsetHeight+inp.disabled;
 if(o._k===key)return;o._k=key;
 o.className=`fpu-date`+(big?` fpu-date--big`:``)+(f?``:` is-empty`)+(inp.disabled?` is-off`:``);
 o.style.top=inp.offsetTop+`px`;o.style.left=inp.offsetLeft+`px`;o.style.width=inp.offsetWidth+`px`;o.style.height=inp.offsetHeight+`px`;
 o.textContent=``;let b=document.createElement(`b`);b.textContent=f?f.main:`Select date`;o.appendChild(b);
 if(big&&f){let s=document.createElement(`small`);s.textContent=f.day;o.appendChild(s)}}
function fpuSearchForms(){
 document.querySelectorAll(`#root form`).forEach(fm=>{
  let sub=[...fm.querySelectorAll(`button`)].find(b=>b.type===`submit`&&/^\s*(Search|Modify)/i.test(b.textContent||``));
  let is=!!sub&&!!fm.querySelector(`input`);
  fm.classList.toggle(`fpu-search`,is);if(!is)return;
  sub.classList.add(`fpu-cta`);if(sub.parentElement!==fm)sub.parentElement.classList.add(`fpu-cta-row`);
  fm.querySelectorAll(`div.uppercase`).forEach(head=>{
   let t=head.parentElement;if(!t||t===fm||!t.querySelector(`label`))return;
   t.classList.add(`fpu-tile`);let n=t.querySelectorAll(`label`).length;
   t.classList.toggle(`fpu-tile1`,n<=1);t.classList.toggle(`fpu-tileN`,n>1)})})}
function fpuRails(){
 document.querySelectorAll(`.fhp-rail`).forEach(r=>{
  let box=r.parentElement;if(!box)return;
  if(!r.dataset.fpu){r.dataset.fpu=`1`;r.classList.add(`fpu-rail`);
   if(getComputedStyle(box).position===`static`)box.style.position=`relative`;
   let mk=(dir,label)=>{let b=document.createElement(`button`);b.type=`button`;b.className=`fpu-arrow fpu-arrow--`+dir;b.setAttribute(`aria-label`,label);b.textContent=dir===`prev`?`‹`:`›`;
    b.addEventListener(`click`,()=>r.scrollBy({left:(dir===`prev`?-1:1)*r.clientWidth*.85,behavior:`smooth`}));box.appendChild(b);return b};
   r._fpuP=mk(`prev`,`Scroll back`);r._fpuN=mk(`next`,`Scroll forward`);
   r.addEventListener(`scroll`,()=>fpuRailState(r),{passive:!0})}
  fpuRailState(r)})}
function fpuRailState(r){if(!r._fpuP)return;let max=r.scrollWidth-r.clientWidth;let can=max>4;
 let top=r.offsetTop+r.offsetHeight/2;[r._fpuP,r._fpuN].forEach(b=>b.style.top=top+`px`);
 r._fpuP.hidden=!can||r.scrollLeft<4;r._fpuN.hidden=!can||r.scrollLeft>max-4}
function fpuScan(){
 try{
  let seg=location.pathname.split(`/`)[1]||`home`;document.documentElement.setAttribute(`data-fpu-route`,seg);
  document.documentElement.classList.toggle(`fpu-has-results`,!!document.querySelector(`[data-testid=ota-sort-tabs],[data-testid=fsp-hotel-card],[data-testid=fsp-bus-card]`));
  fpuSearchForms();
  document.querySelectorAll(`#root input[type=date]`).forEach(fpuDateField);
  fpuRails();
 }catch(e){}}
(function(){if(typeof window===`undefined`||window.__fpu)return;window.__fpu=1;
 let t=0,kick=()=>{if(t)return;t=requestAnimationFrame(()=>{t=0;fpuScan()})};
 let start=()=>{fpuScan();new MutationObserver(kick).observe(document.body,{childList:!0,subtree:!0});
  window.addEventListener(`resize`,kick);setInterval(fpuScan,700)};
 document.readyState===`loading`?document.addEventListener(`DOMContentLoaded`,start):start()})();
