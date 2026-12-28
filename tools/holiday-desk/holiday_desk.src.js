/* fyndmytrip holiday desk layer: day-wise itinerary, inclusions/exclusions, customise a package,
   CRM holiday enquiries, visa fee split in the CRM, insurance traveller dates of birth. */
var FHD_INC_ICONS=[[/flight|air ?fare|airfare|ticket/i,`✈️`],[/hotel|stay|accommodation|room|resort|houseboat|night/i,`🏨`],[/breakfast|lunch|dinner|meal|food/i,`🍽️`],[/transfer|cab|car|drive|pick|drop|coach|bus|train/i,`🚗`],[/sightseeing|tour|visit|guide|entry|ticket|safari|cruise|show/i,`📸`],[/visa/i,`🛂`],[/insurance/i,`🛡️`],[/tax|gst|tcs|fee|charge|tip/i,`🧾`]];
function fhdIcon(t){for(let[re,i]of FHD_INC_ICONS)if(re.test(t))return i;return null}
function fhdSentences(t){return String(t||``).split(/\n+|(?<=[.!?])\s+(?=[A-Z0-9])/).map(x=>x.trim()).filter(Boolean)}
function FmtPkgDays({p}){let days=p.itinerary_days||[],[open,setOpen]=(0,x.useState)(()=>new Set(days.slice(0,3).map(d=>d.id))),all=open.size>=days.length;
 if(!days.length)return null;
 let tog=id=>setOpen(o=>{let n=new Set(o);n.has(id)?n.delete(id):n.add(id);return n});
 return fmtH(`section`,{className:`fhd-days`,"data-testid":`fhd-days`},
  fmtH(`div`,{className:`fhd-days-h`},fmtH(`h2`,{},`Day-wise itinerary`),fmtH(`span`,{},`${p.duration_nights}N / ${p.duration_days}D`),
   fmtH(`button`,{type:`button`,onClick:()=>setOpen(all?new Set():new Set(days.map(d=>d.id)))},all?`Collapse all`:`Expand all`)),
  fmtH(`ol`,{},days.map((d,i)=>{let on=open.has(d.id),lines=fhdSentences(d.description);
   return fmtH(`li`,{key:d.id||i,className:on?`is-open`:``,"data-testid":`fhd-day`},
    fmtH(`button`,{type:`button`,className:`fhd-day-h`,"aria-expanded":on,onClick:()=>tog(d.id)},
     fmtH(`span`,{className:`fhd-day-n`},`Day ${d.day_number}`),fmtH(`strong`,{},d.title||`Day ${d.day_number}`),fmtH(`i`,{"aria-hidden":`true`},on?`−`:`+`)),
    on&&fmtH(`div`,{className:`fhd-day-b`},lines.length?lines.map((l,k)=>fmtH(`p`,{key:k},l)):fmtH(`p`,{className:`is-muted`},`Details for this day are shared with your confirmation.`)))})))}
function FmtPkgIncExc({p}){let inc=p.inclusions||[],exc=p.exclusions||[];if(!inc.length&&!exc.length)return null;
 let list=(items,kind)=>fmtH(`ul`,{},items.map((t,i)=>{let ic=fhdIcon(t);return fmtH(`li`,{key:i},fmtH(`span`,{className:`fhd-ie-mark`,"aria-hidden":`true`},kind===`inc`?`✓`:`✕`),fmtH(`span`,{className:`fhd-ie-t`},ic&&fmtH(`span`,{className:`fhd-ie-ic`,"aria-hidden":`true`},ic),t))}));
 return fmtH(`section`,{className:`fhd-ie`,"data-testid":`fhd-incexc`},
  inc.length>0&&fmtH(`div`,{className:`fhd-ie-col is-inc`},fmtH(`h3`,{},`What's included`,fmtH(`small`,{},`${inc.length} item${inc.length>1?`s`:``}`)),list(inc,`inc`)),
  exc.length>0&&fmtH(`div`,{className:`fhd-ie-col is-exc`},fmtH(`h3`,{},`Not included`,fmtH(`small`,{},`${exc.length} item${exc.length>1?`s`:``}`)),list(exc,`exc`)))}
function fhdPlaces(p){let raw=String(p.route_summary||p.destination_city||``).split(/\s*(?:[-–→,|]|\bto\b)\s*/i).map(s=>s.replace(/\(.*?\)/g,``).trim()).filter(Boolean),seen=new Set();
 return raw.filter(s=>{let k=s.toLowerCase();if(seen.has(k))return!1;seen.add(k);return!0}).slice(0,12).map(n=>({name:n,change:`keep`,nights:null}))}
function FmtPkgCustomiseLink(){return fmtH(`a`,{href:`#customise`,className:`fhd-cust-link`,"data-testid":`fhd-cust-link`,onClick:e=>{e.preventDefault();let el=document.getElementById(`customise`);el&&el.scrollIntoView({behavior:`smooth`,block:`start`})}},fmtH(`span`,{"aria-hidden":`true`},`✏️`),fmtH(`span`,{},fmtH(`strong`,{},`Customise this trip`),fmtH(`small`,{},`Add or remove places, change days, get a revised quote`)))}
function FmtPkgCustomise({p}){let[open,setOpen]=(0,x.useState)(!1),[places,setPlaces]=(0,x.useState)(()=>fhdPlaces(p)),[nights,setNights]=(0,x.useState)(+p.duration_nights||1),
 [add,setAdd]=(0,x.useState)(``),[f,setF]=(0,x.useState)({name:``,email:``,phone:``,travel_date:``,adults:2,children:0,message:``}),[busy,setBusy]=(0,x.useState)(!1),[err,setErr]=(0,x.useState)(null),[done,setDone]=(0,x.useState)(null);
 (0,x.useEffect)(()=>{let h=()=>{location.hash===`#customise`&&setOpen(!0)};h();window.addEventListener(`hashchange`,h);return()=>window.removeEventListener(`hashchange`,h)},[]);
 let base=+p.duration_nights||1,set=(i,v)=>setPlaces(ps=>ps.map((q,k)=>k===i?{...q,...v}:q)),
  addPlace=()=>{let n=add.trim();if(!n)return;setPlaces(ps=>[...ps,{name:n,change:`add`,nights:1}]);setAdd(``)},
  changes=places.filter(q=>q.change!==`keep`||q.nights!=null).length+(nights!==base?1:0),
  submit=async e=>{e.preventDefault();setErr(null);if(!changes&&!f.message.trim()){setErr(`Change a place or the number of nights, or add a note, so we know what to quote.`);return}
   setBusy(!0);try{let{data}=await K.post(`/packages/${p.slug}/customise`,{...f,travel_date:f.travel_date||null,adults:+f.adults,children:+f.children,nights,places});setDone(data)}catch(x2){setErr(q(x2))}finally{setBusy(!1)}},
  inp=(k,l,o={})=>fmtH(`label`,{className:`fhd-f`},fmtH(`span`,{},l),fmtH(`input`,{value:f[k],onChange:e=>setF({...f,[k]:e.target.value}),...o})),
  step=(v,on,min,max,lbl)=>fmtH(`span`,{className:`fhd-step`,role:`group`,"aria-label":lbl},fmtH(`button`,{type:`button`,"aria-label":`Fewer`,disabled:v<=min,onClick:()=>on(v-1)},`−`),fmtH(`output`,{},v),fmtH(`button`,{type:`button`,"aria-label":`More`,disabled:v>=max,onClick:()=>on(v+1)},`+`));
 return fmtH(`section`,{id:`customise`,className:`fhd-cust${open?` is-open`:``}`,"data-testid":`fhd-customise`},
  fmtH(`div`,{className:`fhd-cust-h`},fmtH(`div`,{},fmtH(`h2`,{},`Customise this package`),fmtH(`p`,{},`Add or remove places, make the trip longer or shorter, and our holiday desk sends you a revised quote to confirm.`)),
   !open&&!done&&fmtH(`button`,{type:`button`,className:`fhd-btn`,"data-testid":`fhd-cust-open`,onClick:()=>setOpen(!0)},`Customise & get a quote`)),
  done?fmtH(`div`,{className:`fhd-cust-done`,role:`status`},fmtH(`strong`,{},`Request ${done.reference} sent`),fmtH(`p`,{},done.message),done.changes?.length>0&&fmtH(`ul`,{},done.changes.map((c,i)=>fmtH(`li`,{key:i},c)))):
  open&&fmtH(`form`,{onSubmit:submit,className:`fhd-cust-f`},
   fmtH(`fieldset`,{},fmtH(`legend`,{},`Places`),
    fmtH(`ul`,{className:`fhd-places`},places.map((q,i)=>fmtH(`li`,{key:i,className:`is-${q.change}`,"data-testid":`fhd-place`},
     fmtH(`span`,{className:`fhd-pl-n`},q.name,q.change===`add`&&fmtH(`em`,{},`New`),q.change===`remove`&&fmtH(`em`,{},`Removed`)),
     q.change!==`remove`&&fmtH(`span`,{className:`fhd-pl-nt`},q.nights==null?fmtH(`button`,{type:`button`,className:`fhd-link`,onClick:()=>set(i,{nights:1})},`Set nights`):step(q.nights,v=>set(i,{nights:v}),0,30,`Nights in ${q.name}`),q.nights!=null&&fmtH(`small`,{},`night${q.nights===1?``:`s`}`)),
     fmtH(`button`,{type:`button`,className:`fhd-link`,onClick:()=>q.change===`add`?setPlaces(ps=>ps.filter((_,k)=>k!==i)):set(i,{change:q.change===`remove`?`keep`:`remove`})},q.change===`remove`?`Keep`:`Remove`)))),
    fmtH(`div`,{className:`fhd-add`},fmtH(`input`,{value:add,placeholder:`Add a place, e.g. Munnar`,"aria-label":`Add a place`,onChange:e=>setAdd(e.target.value),onKeyDown:e=>{e.key===`Enter`&&(e.preventDefault(),addPlace())}}),fmtH(`button`,{type:`button`,className:`fhd-btn is-ghost`,onClick:addPlace},`+ Add place`))),
   fmtH(`fieldset`,{},fmtH(`legend`,{},`Trip length`),fmtH(`div`,{className:`fhd-len`},step(nights,setNights,1,60,`Total nights`),fmtH(`span`,{},`${nights} night${nights===1?``:`s`} / ${nights+1} days`),nights!==base&&fmtH(`small`,{},`was ${base}N / ${base+1}D`))),
   fmtH(`fieldset`,{},fmtH(`legend`,{},`Travellers & contact`),fmtH(`div`,{className:`fhd-grid`},
    inp(`name`,`Full name`,{required:!0,autoComplete:`name`}),inp(`phone`,`Mobile number`,{required:!0,type:`tel`,autoComplete:`tel`}),inp(`email`,`Email`,{required:!0,type:`email`,autoComplete:`email`}),
    inp(`travel_date`,`Travel date (optional)`,{type:`date`,min:new Date().toISOString().slice(0,10)}),inp(`adults`,`Adults`,{type:`number`,min:1,max:50}),inp(`children`,`Children`,{type:`number`,min:0,max:20}))),
   fmtH(`label`,{className:`fhd-f is-wide`},fmtH(`span`,{},`Anything else? (hotel type, flights, budget)`),fmtH(`textarea`,{rows:3,maxLength:1e3,value:f.message,onChange:e=>setF({...f,message:e.target.value})})),
   err&&fmtH(`p`,{className:`fhd-err`,role:`alert`},err),
   fmtH(`div`,{className:`fhd-cust-act`},fmtH(`button`,{type:`submit`,className:`fhd-btn`,disabled:busy,"data-testid":`fhd-cust-send`},busy?`Sending…`:`Request revised quote`),fmtH(`small`,{},`${changes} change${changes===1?``:`s`} · no payment now`))))}
function FmtDayDescBox({value,onChange}){let n=String(value||``).trim().length,short=n>0&&n<120;
 return fmtH(`div`,{className:`col-span-6 fhd-dd`},fmtH(`textarea`,{rows:3,className:`w-full rounded-md border border-slate-300 px-2 py-1 text-sm`,placeholder:`Describe the day in 2 to 3 lines: sightseeing, transfers, meals and where travellers stay that night.`,value:value||``,onChange:e=>onChange(e.target.value)}),
  fmtH(`small`,{className:short||!n?`is-warn`:``},!n?`Add 2 to 3 lines for this day`:short?`${n} characters: add a little more (2 to 3 lines)`:`${n} characters`))}
var FHD_ST={new:[`New`,`is-new`],quoted:[`Quoted`,`is-quoted`],confirmed:[`Confirmed`,`is-ok`],closed:[`Closed`,`is-closed`]};
function FmtHolidayEnquiriesPage(){let[st,setSt]=(0,x.useState)(`all`),[kind,setKind]=(0,x.useState)(`all`),[qq,setQ]=(0,x.useState)(``),[pg,setPg]=(0,x.useState)(1),[d,setD]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(null),[sel,setSel]=(0,x.useState)(null),[tick,setTick]=(0,x.useState)(0);
 (0,x.useEffect)(()=>{let ok=!0;K.get(`/holiday-enquiries`,{params:{status:st,kind,q:qq||void 0,page:pg,per_page:25}}).then(r=>{ok&&(setD(r.data),setErr(null))}).catch(e=>ok&&setErr(q(e)));return()=>{ok=!1}},[st,kind,qq,pg,tick]);
 let rows=d?.data||[],c=d?.counts||{},total=Object.values(c).reduce((a,b)=>a+ +b,0),when=t=>t?new Date(t).toLocaleString(`en-IN`,{day:`numeric`,month:`short`,hour:`numeric`,minute:`2-digit`}):`—`;
 return fmtH(`div`,{className:`fhd-crm`,"data-testid":`fhd-crm`},
  fmtH(`div`,{className:`fhd-crm-h`},fmtH(`div`,{},fmtH(`h1`,{},`Holiday enquiries`),fmtH(`p`,{},`Package details requests and customisation requests from travellers. Send a revised quote, then confirm the booking.`))),
  fmtH(`div`,{className:`fhd-crm-tabs`,role:`tablist`},[[`all`,`All`,total],[`new`,`New`,c.new||0],[`quoted`,`Quoted`,c.quoted||0],[`confirmed`,`Confirmed`,c.confirmed||0],[`closed`,`Closed`,c.closed||0]].map(([k,l,n])=>fmtH(`button`,{key:k,type:`button`,role:`tab`,"aria-selected":st===k,className:st===k?`is-on`:``,onClick:()=>{setSt(k);setPg(1)}},l,fmtH(`small`,{},n)))),
  fmtH(`div`,{className:`fhd-crm-f`},fmtH(`input`,{type:`search`,placeholder:`Search name, email, phone, package or reference`,"aria-label":`Search enquiries`,value:qq,onChange:e=>{setQ(e.target.value);setPg(1)}}),
   fmtH(`select`,{value:kind,"aria-label":`Kind`,onChange:e=>{setKind(e.target.value);setPg(1)}},fmtH(`option`,{value:`all`},`All kinds`),fmtH(`option`,{value:`customise`},`Customisation requests`),fmtH(`option`,{value:`details`},`Package details`))),
  err&&fmtH(`p`,{className:`fhd-err`},err),
  !d&&!err&&fmtH(`p`,{className:`fhd-muted`},`Loading enquiries…`),
  d&&rows.length===0&&fmtH(`p`,{className:`fhd-muted`},`No enquiries match these filters yet.`),
  rows.length>0&&fmtH(`div`,{className:`fhd-crm-list`},rows.map(r=>{let s=FHD_ST[r.status]||[r.status,``];
   return fmtH(`article`,{key:r.id,className:`fhd-crm-row${sel===r.id?` is-open`:``}`,"data-testid":`fhd-enquiry`},
    fmtH(`button`,{type:`button`,className:`fhd-crm-rh`,"aria-expanded":sel===r.id,onClick:()=>setSel(sel===r.id?null:r.id)},
     fmtH(`span`,{className:`fhd-badge ${s[1]}`},s[0]),fmtH(`span`,{className:`fhd-kind`},r.kind===`customise`?`Customise`:`Details`),
     fmtH(`strong`,{},r.name),fmtH(`span`,{className:`fhd-crm-pkg`},r.package_name||`Package`),fmtH(`span`,{className:`fhd-crm-ref`},r.reference),fmtH(`time`,{},when(r.created_at))),
    sel===r.id&&fmtH(FmtHdEnquiry,{r,onSaved:()=>setTick(t=>t+1)}))})),
  d&&d.last_page>1&&fmtH(`div`,{className:`fhd-pager`},fmtH(`button`,{type:`button`,disabled:pg<=1,onClick:()=>setPg(pg-1)},`Previous`),fmtH(`span`,{},`Page ${pg} of ${d.last_page}`),fmtH(`button`,{type:`button`,disabled:pg>=d.last_page,onClick:()=>setPg(pg+1)},`Next`)))}
function FmtHdEnquiry({r,onSaved}){let[st,setSt]=(0,x.useState)(r.status),[amt,setAmt]=(0,x.useState)(r.quoted_amount||``),[note,setNote]=(0,x.useState)(r.staff_note||``),[busy,setBusy]=(0,x.useState)(!1),[msg,setMsg]=(0,x.useState)(null);
 let save=async()=>{setBusy(!0);setMsg(null);try{await K.patch(`/holiday-enquiries/${r.id}`,{status:st,quoted_amount:amt===``?null:+amt,staff_note:note||null});setMsg(`Saved`);onSaved()}catch(e){setMsg(q(e))}finally{setBusy(!1)}},
  pax=`${r.adults||0} adult${r.adults===1?``:`s`}${r.children?`, ${r.children} child${r.children===1?``:`ren`}`:``}`;
 return fmtH(`div`,{className:`fhd-crm-d`},
  fmtH(`dl`,{className:`fhd-crm-facts`},[[`Phone`,r.phone],[`Email`,r.email],[`Travellers`,r.adults!=null?pax:null],[`Travel date`,r.travel_date],[`Nights`,r.requested_nights&&r.original_nights!==r.requested_nights?`${r.original_nights} → ${r.requested_nights}`:r.original_nights]].filter(f=>f[1]!=null&&f[1]!==``).map(([k,v])=>fmtH(`div`,{key:k},fmtH(`dt`,{},k),fmtH(`dd`,{},String(v))))),
  r.change_lines?.length>0&&fmtH(`div`,{className:`fhd-crm-ch`},fmtH(`h4`,{},`Changes asked for`),fmtH(`ul`,{},r.change_lines.map((c,i)=>fmtH(`li`,{key:i},c)))),
  r.message&&fmtH(`blockquote`,{className:`fhd-crm-msg`},r.message),
  r.package?.slug&&fmtH(`p`,{className:`fhd-muted`},`Package: `,fmtH(`a`,{href:`/packages/${r.package.slug}`,target:`_blank`,rel:`noopener`},r.package.name),r.package.sell_price?` · from ₹${Number(r.package.sell_price).toLocaleString(`en-IN`)} per person`:``),
  fmtH(`div`,{className:`fhd-crm-edit`},
   fmtH(`label`,{},fmtH(`span`,{},`Status`),fmtH(`select`,{value:st,onChange:e=>setSt(e.target.value)},Object.entries(FHD_ST).map(([k,[l]])=>fmtH(`option`,{key:k,value:k},l)))),
   fmtH(`label`,{},fmtH(`span`,{},`Quoted total (₹)`),fmtH(`input`,{type:`number`,min:0,step:1,value:amt,onChange:e=>setAmt(e.target.value)})),
   fmtH(`label`,{className:`is-wide`},fmtH(`span`,{},`Desk note`),fmtH(`textarea`,{rows:2,value:note,onChange:e=>setNote(e.target.value)})),
   fmtH(`div`,{className:`fhd-crm-act`},fmtH(`button`,{type:`button`,className:`fhd-btn`,disabled:busy,onClick:save},busy?`Saving…`:`Save`),
    fmtH(`a`,{className:`fhd-btn is-ghost`,href:`/quotes/new`},`Build revised quote`),msg&&fmtH(`small`,{},msg))))}
// CRM visa form: the embassy's visa fee and our service charge. The service charge
// defaults by country (Rs 10,000 for UK, USA, Canada, Australia, New Zealand, Ireland
// and Europe, Rs 5,000 elsewhere; GET /visa-products/service-fee) and can be changed.
function FmtVisaFeeFields({v,set}){let[def,setDef]=(0,x.useState)(null),cc=String(v.destination_country||``).toUpperCase();
 (0,x.useEffect)(()=>{if(cc.length!==2){setDef(null);return}let live=!0;K.get(`/visa-products/service-fee`,{params:{country:cc}}).then(r=>{live&&setDef(r.data.data)}).catch(()=>{live&&setDef(null)});return()=>{live=!1}},[cc]);
 let g=v.government_fee??``,s=v.service_fee??``,sv=s!==``?Number(s):def?Number(def.service_fee):null,pct=def?Number(def.gst_percent):18,
 gst=sv!=null?Math.round(sv*pct)/100:null,tot=g!==``&&sv!=null?Number(g)+sv+gst:null,inr=n=>`₹${n.toLocaleString(`en-IN`,{maximumFractionDigits:2})}`;
 return fmtH(`div`,{className:`fhd-vfee`,"data-testid":`fhd-visa-fees`},
  fmtH(`p`,{},fmtH(`strong`,{},`Price shown to travellers`),` Visa fee (paid to the embassy or e-visa portal) + our service fee + GST on the service fee. When the visa fee is filled, the net price and markup below are not used.`),
  fmtH(`div`,{className:`grid grid-cols-1 gap-3 sm:grid-cols-4`},
   fmtH(`label`,{className:`fhd-f`},fmtH(`span`,{},`Visa fee (₹)`),fmtH(`input`,{type:`number`,min:0,step:`0.01`,value:g,onChange:e=>set(t=>({...t,government_fee:e.target.value}))})),
   fmtH(`label`,{className:`fhd-f`},fmtH(`span`,{},`Our service fee (₹)`),fmtH(`input`,{type:`number`,min:0,step:`0.01`,value:s,placeholder:def?`${Number(def.service_fee)} (default)`:``,onChange:e=>set(t=>({...t,service_fee:e.target.value}))})),
   fmtH(`div`,{className:`fhd-f`},fmtH(`span`,{},`GST on service fee (${pct}%)`),fmtH(`output`,{},gst!=null?inr(gst):`—`)),
   fmtH(`div`,{className:`fhd-f`},fmtH(`span`,{},`Total per traveller`),fmtH(`output`,{"data-testid":`fhd-visa-total`},tot!=null?inr(tot):`—`))))}
function FmtInsTravellers({dobs,set}){let today=new Date().toISOString().slice(0,10),n=dobs.length,age=d=>{if(!d)return null;let b=new Date(d),t=new Date(),a=t.getFullYear()-b.getFullYear();(t.getMonth()<b.getMonth()||t.getMonth()===b.getMonth()&&t.getDate()<b.getDate())&&a--;return a};
 // A compact tile that opens a small panel: count stepper plus one date of birth per traveller.
 // The search row keeps its height; a missing date of birth on submit opens the panel.
 let[open,setOpen]=(0,x.useState)(!1),ref=(0,x.useRef)(null),ages=dobs.map(age),known=ages.filter(a=>a!=null&&a>=0),missing=dobs.filter(d=>!d).length;
 (0,x.useEffect)(()=>{if(!open)return;let out=e=>{ref.current&&!ref.current.contains(e.target)&&setOpen(!1)},esc=e=>{e.key===`Escape`&&setOpen(!1)};document.addEventListener(`mousedown`,out);document.addEventListener(`touchstart`,out);document.addEventListener(`keydown`,esc);return()=>{document.removeEventListener(`mousedown`,out);document.removeEventListener(`touchstart`,out);document.removeEventListener(`keydown`,esc)}},[open]);
 let sub=missing?(missing===n?`Add date of birth`+(n>1?`s`:``):`${missing} date${missing>1?`s`:``} of birth to add`):`Age${known.length>1?`s`:``} ${known.join(`, `)}`;
 return fmtH(`div`,{className:`fhd-ins`+(open?` is-open`:``),"data-testid":`fhd-ins-travellers`,ref},
  fmtH(`button`,{type:`button`,className:`fhd-ins-trig`,"aria-haspopup":`dialog`,"aria-expanded":open,"data-testid":`fhd-ins-open`,onClick:()=>setOpen(o=>!o)},
   fmtH(`b`,{},`${n} traveller${n>1?`s`:``}`),fmtH(`small`,{className:missing?`is-due`:``},sub)),
  fmtH(`div`,{className:`fhd-ins-pop`,role:`dialog`,"aria-label":`Travellers and dates of birth`,hidden:!open},
   fmtH(`div`,{className:`fhd-ins-n`},fmtH(`span`,{},fmtH(`b`,{},`Travellers`),fmtH(`small`,{},`Up to 20 on one policy`)),
    fmtH(`span`,{className:`fhd-step`},
     fmtH(`button`,{type:`button`,"aria-label":`Remove a traveller`,disabled:n<=1,onClick:()=>set(dobs.slice(0,-1))},`−`),
     fmtH(`output`,{"aria-live":`polite`,"data-testid":`fhd-ins-count`},n),
     fmtH(`button`,{type:`button`,"aria-label":`Add a traveller`,disabled:n>=20,onClick:()=>set([...dobs,``])},`+`))),
   fmtH(`div`,{className:`fhd-ins-list`},dobs.map((d,i)=>{let a=ages[i];return fmtH(`div`,{key:i,className:`fhd-ins-dob`},
    fmtH(`span`,{},`Traveller ${i+1}`,a!=null&&a>=0&&fmtH(`em`,{},` · age ${a}`)),
    fmtH(`input`,{type:`date`,max:today,min:`1920-01-01`,required:!0,value:d,"data-testid":`fhd-ins-dob`,"data-fpu":`1`,"aria-label":`Traveller ${i+1} date of birth`,onInvalid:()=>setOpen(!0),onChange:e=>set(dobs.map((x2,k)=>k===i?e.target.value:x2))}))})),
   fmtH(`small`,{className:`fhd-muted`},`Premium is worked out from the destination, trip length and each traveller's age.`),
   fmtH(`button`,{type:`button`,className:`fhd-ins-done`,onClick:()=>setOpen(!1)},`Done`)))}

// ---- Travel insurance: kind of cover and where the trip starts (Saravanan, 2026-12-22:
// individual, annual multi-trip, family, friends, student; from India by default).
// Sent with the search as plan_type and origin_country, and kept on the booking.
var FMT_INS_PLANS=[[`individual`,`Individual`],[`annual_multi_trip`,`Annual multi-trip`],[`family`,`Family`],[`friends`,`Friends`],[`student`,`Student`]];
var FMT_INS_NOTE={individual:`One trip. Add every traveller on the same policy.`,annual_multi_trip:`Every trip you take in the year from the start date.`,family:`Your family on one policy: add each member's date of birth.`,friends:`Friends travelling together on one policy.`,student:`For students going abroad to study.`};
function fmtInsPlanLabel(k){let p=FMT_INS_PLANS.find(p=>p[0]===k);return p?p[1]:``}
function fmtInsYearEnd(start){let d=new Date(`${start}T00:00:00`);if(isNaN(d))return start;d.setFullYear(d.getFullYear()+1);d.setDate(d.getDate()-1);let z=n=>String(n).padStart(2,`0`);return `${d.getFullYear()}-${z(d.getMonth()+1)}-${z(d.getDate())}`}
function FmtInsPlan({v,on}){
 return fmtH(`div`,{className:`fhd-ins-plan`,"data-testid":`fhd-ins-plan`},
  fmtH(`div`,{className:`fsx-trip`,role:`radiogroup`,"aria-label":`Insurance type`},FMT_INS_PLANS.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,role:`radio`,"aria-checked":v===k,"data-testid":`ins-plan-${k}`,className:`fsx-trip-b${v===k?` is-on`:``}`,onClick:()=>v!==k&&on(k)},fmtH(`span`,{className:`fsx-trip-dot`,"aria-hidden":`true`}),l))),
  fmtH(`small`,{className:`fhd-ins-plan-note`},FMT_INS_NOTE[v]||``))}
