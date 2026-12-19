/* fyndmytrip hotel OTA layer: one card per hotel (list, 3 or 4 columns), OTA filters,
   a full property page (gallery, rooms and rates, amenities, policies, do's and don'ts,
   location, reviews) and a richer checkout summary. Spliced in by patch_hotel_ux.py. */
var FHX_AM_ICON={wifi:`📶`,ac:`❄️`,pool:`🏊`,parking:`🅿️`,restaurant:`🍽️`,bar:`🍸`,room_service:`🛎️`,breakfast:`🍳`,cafe:`☕`,spa:`💆`,gym:`🏋️`,yoga:`🧘`,front_desk:`🕐`,housekeeping:`🧹`,laundry:`🧺`,concierge:`🤵`,luggage:`🧳`,elevator:`🛗`,power_backup:`🔌`,doctor:`🩺`,airport_transfer:`🚐`,valet:`🚗`,ev_charging:`⚡`,business_centre:`💼`,meeting_rooms:`👥`,banquet:`🎉`,kids_club:`🧸`,kids_pool:`👶`,garden:`🌳`,beach_access:`🏖️`,cctv:`📹`,fire_safety:`🧯`,security:`🛡️`,wheelchair:`♿`};
var FHX_FILTER_AM=[`wifi`,`pool`,`parking`,`restaurant`,`bar`,`spa`,`gym`,`room_service`,`airport_transfer`,`beach_access`,`kids_club`,`business_centre`,`wheelchair`,`ev_charging`];
var FHX_GROUP_ORDER=[`Popular`,`Food & drink`,`Wellness`,`Services`,`Transport`,`Business`,`Family`,`Outdoors`,`Safety`,`Accessibility`,`Other`];
var FHX_CAT_LABEL={exterior:`Outside`,lobby:`Lobby`,pool:`Pool`,"room-standard":`Room`,"room-deluxe":`Room`,"room-suite":`Suite`,restaurant:`Dining`,bathroom:`Bathroom`,gym:`Fitness`,spa:`Spa`,garden:`Garden`,property:`Property`};
function fhxImg(im,card){if(!im)return `/img/art/hx-exterior.svg`;if(im.url)return card&&im.card_url||im.url;return `/img/art/hx-${FHX_CAT_LABEL[im.category]?im.category:`property`}.svg`}
function fhxTint(im,key){if(im&&im.url)return void 0;let h=[...String(key||``)].reduce((a,c)=>(a*31+c.charCodeAt(0))%997,7);return{filter:`hue-rotate(${(h%7)*45-135}deg) saturate(${.85+(h%3)*.15})`}}
function fhxMoney(v){return Math.round(Number(v)||0).toLocaleString(`en-IN`)}
function fhxMeal(m){m=String(m||``).toLowerCase();return /dinner|lunch|all meals|half board|full board/.test(m)?`bd`:/breakfast/.test(m)?`bb`:`ro`}
var FHX_MEALS=[[`ro`,`Room only`],[`bb`,`Breakfast included`],[`bd`,`Breakfast + lunch/dinner`]];
function fhxTime(t){if(!t)return``;let[h,m]=String(t).split(`:`).map(Number);return `${(h%12)||12}:${String(m||0).padStart(2,`0`)} ${h<12?`AM`:`PM`}`}
function fhxDate(d,opt){try{return new Date(d+`T00:00:00`).toLocaleDateString(`en-IN`,opt||{weekday:`short`,day:`numeric`,month:`short`,year:`numeric`})}catch(e){return d}}
function fhxStars(n){n=+n||0;return n>0?fmtH(`span`,{className:`fhx-stars`,"aria-label":`${n} star`},`★`.repeat(n)):null}
// Group rates by hotel: [{key,p,offers,min}]
function fhxGroup(d){let by=new Map;for(let o of d?.offers||[]){let k=o.property_key||String(o.carrier_or_provider||``).toLowerCase();if(!by.has(k))by.set(k,[]);by.get(k).push(o)}
 return[...by.entries()].map(([k,offers],i)=>{offers.sort((a,b)=>+a.gross_amount-+b.gross_amount);let o=offers[0],p=d.properties?.[k]||{key:k,name:o.carrier_or_provider,city:d.city,star_rating:o.star_rating,property_type:`Hotel`,images:[],amenities:[],tags:[]};
  return{key:k,p,offers,min:o,rank:i,rooms:new Set(offers.map(x=>x.fare_basis)).size,free:offers.some(x=>x.is_refundable),meals:new Set(offers.map(x=>fhxMeal(x.meal_plan)))}})}
var FHX_EMPTY={q:``,price:null,stars:[],types:[],am:[],meals:[],free:!1,couple:!1,loc:[]};
function fhxMatch(h,f){let price=+h.min.gross_amount;
 if(f.q&&!fhxNameMatch(h,f.q))return!1;
 if(f.price&&(price<f.price[0]||price>f.price[1]))return!1;
 if(f.stars.length&&!f.stars.includes(+h.p.star_rating||0))return!1;
 if(f.types.length&&!f.types.includes(h.p.property_type))return!1;
 if(f.loc.length&&!f.loc.includes(h.p.locality))return!1;
 if(f.am.length){let c=new Set((h.p.amenities||[]).map(a=>a.code));if(!f.am.every(a=>c.has(a)))return!1}
 if(f.meals.length&&!f.meals.some(m=>h.meals.has(m)))return!1;
 if(f.free&&!h.free)return!1;if(f.couple&&!h.p.couple_friendly)return!1;return!0}
// The cheapest rate that still fits the meal / cancellation filters.
function fhxBest(h,f){return h.offers.find(o=>(!f.free||o.is_refundable)&&(!f.meals.length||f.meals.includes(fhxMeal(o.meal_plan))))||h.min}
function fhxSort(list,s){let a=[...list],pr=h=>+h.best.gross_amount;
 if(s===`price_asc`)a.sort((x,y)=>pr(x)-pr(y));else if(s===`price_desc`)a.sort((x,y)=>pr(y)-pr(x));else if(s===`stars`)a.sort((x,y)=>(+y.p.star_rating||0)-(+x.p.star_rating||0)||pr(x)-pr(y));
 else a.sort((x,y)=>((+y.p.star_rating||0)*2+(y.free?1:0)+(y.p.amenities?.length||0)/10-pr(y)/20000)-((+x.p.star_rating||0)*2+(x.free?1:0)+(x.p.amenities?.length||0)/10-pr(x)/20000));return a}
function fhxBuckets(min,max){let steps=[0,2000,4000,7000,10000,15000,25000,1e9],out=[];for(let i=0;i<steps.length-1;i++){let a=steps[i],b=steps[i+1];if(b<min||a>max)continue;out.push([a,b])}return out}
function fhxView(){try{let v=localStorage.getItem(`fhx-view`);return[`list`,`g3`,`g4`].includes(v)?v:`list`}catch(e){return `list`}}
function fhxUrl(d,key){let q=new URLSearchParams({city:d.city,check_in:d.check_in_date,check_out:d.check_out_date,rooms:String(d.rooms||1),guests:String(d.guests||1)});key&&q.set(`hotel`,key);return `/hotels?`+q}

// ---- search results -------------------------------------------------------------
function FmtHxResults({data:d,fmt:$,onSelect:sel}){
 let nav=ht(),loc=ft(),key=new URLSearchParams(loc.search).get(`hotel`),[f,setF]=(0,x.useState)(FHX_EMPTY),[sort,setSort]=(0,x.useState)(`popular`),[view,setView]=(0,x.useState)(fhxView),[sheet,setSheet]=(0,x.useState)(!1),[margin,setMargin]=(0,x.useState)(!1),
 all=(0,x.useMemo)(()=>fhxGroup(d),[d]);
 (0,x.useEffect)(()=>{setF(FHX_EMPTY);let want=fhxUrl(d,key&&d.properties?.[key]?key:null);if(loc.pathname+loc.search!==want)nav(want,{replace:!0})},[d]);
 let open=key&&all.find(h=>h.key===key);
 (0,x.useEffect)(()=>{document.documentElement.classList.toggle(`fhx-on`,!!open);open&&window.scrollTo(0,0);return()=>document.documentElement.classList.remove(`fhx-on`)},[!!open,key]);
 let book=o=>{let p=d.properties?.[o.property_key]||null,n={offer:o,city:d.city,checkInDate:d.check_in_date,checkOutDate:d.check_out_date,nights:d.nights,rooms:d.rooms,guests:d.guests,property:p};
  try{sessionStorage.setItem(`fmt.hotel.checkout.offer`,JSON.stringify(n))}catch(e){}nav(`/hotels/checkout`,{state:n})};
 if(open)return fmtH(FmtHxDetail,{d,h:open,all,book,fmt:$,margin:margin&&d.can_view_margin,back:()=>nav(fhxUrl(d)),goto:k=>nav(fhxUrl(d,k))});
 let shown=fhxSort(all.filter(h=>fhxMatch(h,f)).map(h=>({...h,best:fhxBest(h,f)})),sort),setV=v=>{setView(v);try{localStorage.setItem(`fhx-view`,v)}catch(e){}},
 nf=f.stars.length+f.types.length+f.am.length+f.meals.length+f.loc.length+(f.free?1:0)+(f.couple?1:0)+(f.price?1:0)+(f.q?1:0),
 cheapest=shown.length>1?shown.reduce((a,b)=>+b.best.gross_amount<+a.best.gross_amount?b:a).key:null;
 return fmtH(`div`,{className:`fhx-res`,"data-testid":`fhx-results`},
  fmtH(`aside`,{className:`fhx-side${sheet?` is-open`:``}`,"aria-label":`Filters`},
   fmtH(`div`,{className:`fhx-sheet-head`},fmtH(`strong`,{},`Filters`),fmtH(`button`,{type:`button`,onClick:()=>setSheet(!1),"aria-label":`Close filters`},`✕`)),
   fmtH(FmtHxFilters,{all,f,setF,d}),
   fmtH(`div`,{className:`fhx-sheet-foot`},fmtH(`button`,{type:`button`,className:`fhx-btn is-ghost`,onClick:()=>setF(FHX_EMPTY)},`Clear all`),fmtH(`button`,{type:`button`,className:`fhx-btn`,onClick:()=>setSheet(!1)},`Show ${shown.length} hotel${shown.length===1?``:`s`}`))),
  fmtH(`div`,{className:`fhx-main`},
   fmtH(`div`,{className:`fhx-head`},
    fmtH(`div`,{},fmtH(`h2`,{},`${shown.length} ${shown.length===1?`property`:`properties`} in ${d.city}`),
     fmtH(`p`,{},`${fhxDate(d.check_in_date,{day:`numeric`,month:`short`})} – ${fhxDate(d.check_out_date,{day:`numeric`,month:`short`})} · ${d.nights} night${d.nights>1?`s`:``} · ${d.rooms} room${d.rooms>1?`s`:``} · ${d.guests} guest${d.guests>1?`s`:``}`)),
    fmtH(`div`,{className:`fhx-tools`},
     d.can_view_margin&&fmtH(`button`,{type:`button`,className:`fhx-chip${margin?` is-on`:``}`,onClick:()=>setMargin(m=>!m)},margin?`Hide markup`:`Show markup`),
     fmtH(`div`,{className:`fhx-viewtog`,role:`group`,"aria-label":`View as`},[[`list`,`☰`,`List`],[`g3`,`▦`,`3 columns`],[`g4`,`▩`,`4 columns`]].map(([v,i,t])=>fmtH(`button`,{key:v,type:`button`,title:t,"aria-label":t,"aria-pressed":view===v,className:view===v?`is-on`:``,onClick:()=>setV(v)},fmtH(`span`,{"aria-hidden":`true`},i),fmtH(`em`,{},t)))))),
   fmtH(`div`,{className:`fhx-sortbar`,role:`tablist`,"aria-label":`Sort by`},
    fmtH(`button`,{type:`button`,className:`fhx-filterbtn`,onClick:()=>setSheet(!0)},`⚙ Filters`,nf>0&&fmtH(`b`,{},nf)),
    [[`popular`,`Popular`],[`price_asc`,`Price: low to high`],[`price_desc`,`Price: high to low`],[`stars`,`Star rating`]].map(([v,t])=>fmtH(`button`,{key:v,type:`button`,role:`tab`,"aria-selected":sort===v,className:sort===v?`is-on`:``,onClick:()=>setSort(v)},t))),
   fmtH(FmtHxQuick,{f,setF,all}),
   shown.length===0&&fmtH(`div`,{className:`fhx-empty`},all.length===0?`No hotels found for this city and dates. Try different dates or a nearby city.`:`No hotels match your filters.`,all.length>0&&fmtH(`button`,{type:`button`,className:`fhx-btn is-ghost`,onClick:()=>setF(FHX_EMPTY)},`Clear filters`)),
   fmtH(`div`,{className:`fhx-cards is-${view}`,"data-view":view},shown.map(h=>fmtH(FmtHxCard,{key:h.key,h,d,view,cheapest:h.key===cheapest,margin:margin&&d.can_view_margin,$,href:fhxUrl(d,h.key),open:e=>{if(e&&(e.metaKey||e.ctrlKey||e.shiftKey||e.button===1))return;e&&e.preventDefault();nav(fhxUrl(d,h.key))}})))))}

function FmtHxQuick({f,setF,all}){let tog=(k,v)=>setF({...f,[k]:f[k].includes(v)?f[k].filter(z=>z!==v):[...f[k],v]}),
 min=Math.min(...all.map(h=>+h.min.gross_amount)),chips=[
 [`Free cancellation`,f.free,()=>setF({...f,free:!f.free}),all.some(h=>h.free)],
 [`Breakfast included`,f.meals.includes(`bb`),()=>tog(`meals`,`bb`),all.some(h=>h.meals.has(`bb`))],
 [`4★ & above`,f.stars.includes(4)&&f.stars.includes(5),()=>{let on=f.stars.includes(4)&&f.stars.includes(5);setF({...f,stars:on?f.stars.filter(s=>s<4):[...new Set([...f.stars,4,5])]})},all.some(h=>(+h.p.star_rating||0)>=4)],
 [`Swimming pool`,f.am.includes(`pool`),()=>tog(`am`,`pool`),all.some(h=>h.p.amenities?.some(a=>a.code===`pool`))],
 [`Couple friendly`,f.couple,()=>setF({...f,couple:!f.couple}),all.some(h=>h.p.couple_friendly)],
 [`Free parking`,f.am.includes(`parking`),()=>tog(`am`,`parking`),all.some(h=>h.p.amenities?.some(a=>a.code===`parking`))]].filter(c=>c[3]);
 return chips.length>0&&fmtH(`div`,{className:`fhx-quick`,"aria-label":`Popular filters`},chips.map(([t,on,fn])=>fmtH(`button`,{key:t,type:`button`,className:`fhx-chip${on?` is-on`:``}`,"aria-pressed":!!on,onClick:fn},on?`✓ `:``,t)))}

function fhxNameMatch(h,q){let t=String(q||``).toLowerCase().trim();return!t||String(h.p.name+` `+(h.p.locality||``)+` `+(h.p.address||``)).toLowerCase().includes(t)}
function FmtHxFilters({all,f,setF,d}){
 let count=(fn)=>all.filter(fn).length,tog=(k,v)=>setF({...f,[k]:f[k].includes(v)?f[k].filter(z=>z!==v):[...f[k],v]}),
 prices=all.map(h=>+h.min.gross_amount),min=prices.length?Math.min(...prices):0,max=prices.length?Math.max(...prices):0,
 types=[...new Set(all.map(h=>h.p.property_type).filter(Boolean))],locs=[...new Set(all.map(h=>h.p.locality).filter(Boolean))],
 ams=FHX_FILTER_AM.filter(c=>all.some(h=>h.p.amenities?.some(a=>a.code===c))),label=c=>{for(let h of all)for(let a of h.p.amenities||[])if(a.code===c)return a.label;return c},
 box=(on,fn,txt,n,k)=>fmtH(`label`,{key:k||txt,className:`fhx-check`},fmtH(`input`,{type:`checkbox`,checked:!!on,onChange:fn}),fmtH(`span`,{},txt),n!=null&&fmtH(`small`,{},`(${n})`)),
 grp=(t,...c)=>fmtH(`fieldset`,{className:`fhx-fg`},fmtH(`legend`,{},t),c),cap=f.price?f.price[1]:max;
 return fmtH(`div`,{className:`fhx-filters`},
  fmtH(`div`,{className:`fhx-fhead`},fmtH(`strong`,{},`Filter by`),fmtH(`button`,{type:`button`,onClick:()=>setF(FHX_EMPTY)},`Clear all`)),
  fmtH(`fieldset`,{className:`fhx-fg fhx-fg-name`,"data-testid":`fhx-name-search`},fmtH(`legend`,{},`Hotel name`),fmtH(`input`,{type:`search`,className:`fhx-q`,placeholder:`e.g. Taj, Novotel or Calangute`,"aria-label":`Search by hotel name or area`,value:f.q,onChange:e=>setF({...f,q:e.target.value})}),
   f.q&&fmtH(`small`,{className:`fhx-q-n`},`${count(h=>fhxNameMatch(h,f.q))} of ${all.length} hotels match`)),
  grp(`Price for your stay`,
   fhxBuckets(min,max).map(([a,b])=>box(f.price&&f.price[0]===a&&f.price[1]===b,()=>setF({...f,price:f.price&&f.price[0]===a&&f.price[1]===b?null:[a,b]}),b>=1e9?`₹${fhxMoney(a)}+`:a===0?`Up to ₹${fhxMoney(b)}`:`₹${fhxMoney(a)} – ₹${fhxMoney(b)}`,count(h=>+h.min.gross_amount>=a&&+h.min.gross_amount<=b),`p${a}`)),
   max>min&&fmtH(`div`,{className:`fhx-range`},fmtH(`label`,{htmlFor:`fhx-max`},`Max ₹${fhxMoney(cap)}`),fmtH(`input`,{id:`fhx-max`,type:`range`,min:Math.floor(min),max:Math.ceil(max),step:100,value:Math.ceil(cap),onChange:e=>setF({...f,price:[0,+e.target.value]})}))),
  grp(`Star rating`,[5,4,3,2,1].filter(s=>all.some(h=>(+h.p.star_rating||0)===s)).map(s=>box(f.stars.includes(s),()=>tog(`stars`,s),`${s} star${s>1?`s`:``} ${`★`.repeat(s)}`,count(h=>(+h.p.star_rating||0)===s),`s${s}`))),
  types.length>1&&grp(`Property type`,types.map(t=>box(f.types.includes(t),()=>tog(`types`,t),t,count(h=>h.p.property_type===t)))),
  grp(`Meal plan`,FHX_MEALS.filter(([m])=>all.some(h=>h.meals.has(m))).map(([m,t])=>box(f.meals.includes(m),()=>tog(`meals`,m),t,count(h=>h.meals.has(m)),m))),
  grp(`Booking`,box(f.free,()=>setF({...f,free:!f.free}),`Free cancellation`,count(h=>h.free)),all.some(h=>h.p.couple_friendly)&&box(f.couple,()=>setF({...f,couple:!f.couple}),`Couple friendly`,count(h=>h.p.couple_friendly))),
  ams.length>0&&grp(`Amenities`,ams.map(c=>box(f.am.includes(c),()=>tog(`am`,c),`${FHX_AM_ICON[c]||``} ${label(c)}`,count(h=>h.p.amenities?.some(a=>a.code===c)),c))),
  locs.length>1&&grp(`Locality`,locs.map(l=>box(f.loc.includes(l),()=>tog(`loc`,l),l,count(h=>h.p.locality===l)))))}

function FmtHxCard({h,d,view,cheapest,margin,$,href,open}){
 let p=h.p,o=h.best,n=+d.nights||1,imgs=(p.images||[]).slice(0,4),[ix,setIx]=(0,x.useState)(0),am=(p.amenities||[]).filter(a=>FHX_AM_ICON[a.code]).slice(0,view===`list`?6:3),
 left=+o.seats_available||0,grid=view!==`list`;
 return fmtH(`article`,{className:`fhx-card${cheapest?` is-best`:``}`,"data-testid":`fhx-card`,"data-key":h.key},
  fmtH(`a`,{href,onClick:open,className:`fhx-card-img`,"aria-label":`${p.name} photos`},
   fmtH(`img`,{src:fhxImg(imgs[ix],!0),alt:`${p.name} – ${FHX_CAT_LABEL[imgs[ix]?.category]||`photo`}`,loading:`lazy`,style:fhxTint(imgs[ix],h.key)}),
   cheapest&&fmtH(`span`,{className:`fhx-badge is-gold`},`Lowest price`),p.property_type&&fmtH(`span`,{className:`fhx-badge is-type`},p.property_type),
   imgs.length>1&&fmtH(`span`,{className:`fhx-dots`},imgs.map((_,i)=>fmtH(`i`,{key:i,className:i===ix?`is-on`:``})))),
  !grid&&imgs.length>1&&fmtH(`div`,{className:`fhx-thumbs`},imgs.map((im,i)=>fmtH(`button`,{key:i,type:`button`,"aria-label":`Photo ${i+1}`,className:i===ix?`is-on`:``,onMouseEnter:()=>setIx(i),onFocus:()=>setIx(i),onClick:()=>setIx(i)},fmtH(`img`,{src:fhxImg(im,!0),alt:``,loading:`lazy`,style:fhxTint(im,h.key)})))),
  fmtH(`div`,{className:`fhx-card-body`},
   fmtH(`div`,{className:`fhx-card-title`},fmtH(`h3`,{},fmtH(`a`,{href,onClick:open},p.name)),fhxStars(p.star_rating)),
   fmtH(`p`,{className:`fhx-loc`},`📍 `,[p.locality,p.city].filter(Boolean).join(`, `),!grid&&p.nearby?.[0]&&fmtH(`span`,{},` · ${p.nearby[0][1]} from ${p.nearby[0][0].toLowerCase()}`)),
   (p.tags||[]).length>0&&fmtH(`div`,{className:`fhx-tags`},p.tags.slice(0,grid?2:4).map(t=>fmtH(`span`,{key:t},t))),
   am.length>0&&fmtH(`ul`,{className:`fhx-am`},am.map(a=>fmtH(`li`,{key:a.code,title:a.label},fmtH(`span`,{"aria-hidden":`true`},FHX_AM_ICON[a.code]),fmtH(`em`,{},a.label))),(p.amenities||[]).length>am.length&&fmtH(`li`,{className:`is-more`},`+${p.amenities.length-am.length}`)),
   fmtH(`div`,{className:`fhx-rate`},fmtH(`strong`,{},o.fare_basis),fmtH(`span`,{},o.meal_plan),
    o.is_refundable?fmtH(`span`,{className:`is-good`},`✓ Free cancellation`):fmtH(`span`,{className:`is-muted`},`Non-refundable`)),
   left>0&&left<=5&&fmtH(`p`,{className:`fhx-urgent`},`Only ${left} room${left>1?`s`:``} left at this price`)),
  fmtH(`div`,{className:`fhx-card-price`},
   h.rooms>1&&fmtH(`small`,{className:`fhx-roomsn`},`${h.rooms} room types`),
   fmtH(`div`,{className:`fhx-pn`},fmtH(`strong`,{},`₹`,$(+o.gross_amount/n)),fmtH(`small`,{},` / night`)),
   fmtH(`small`,{className:`fhx-total`},`₹${$(o.gross_amount)} for ${n} night${n>1?`s`:``}${d.rooms>1?`, ${d.rooms} rooms`:``} · taxes incl.`),
   margin&&o.net_amount&&fmtH(`small`,{className:`fhx-net`},`Net ₹${$(o.net_amount)} + markup ₹${$(o.markup_amount??0)}`),
   fmtH(`a`,{href,onClick:open,className:`fhx-btn`,"data-testid":`fhx-view`},`View rooms`)))}

// ---- property page ---------------------------------------------------------------
function FmtHxDetail({d,h,all,book,fmt:$,margin,back,goto}){
 let p=h.p,n=+d.nights||1,[sel,setSel]=(0,x.useState)(h.offers[0].external_id),[lb,setLb]=(0,x.useState)(-1),[tab,setTab]=(0,x.useState)(`overview`),
 o=h.offers.find(z=>z.external_id===sel)||h.offers[0],_r=(0,x.useEffect)(()=>{setSel(h.offers[0].external_id);setTab(`overview`)},[h.key]),imgs=p.images?.length?p.images:[{category:`exterior`}],
 rooms=(0,x.useMemo)(()=>{let m=new Map;for(let z of h.offers){let k=z.fare_basis;m.has(k)||m.set(k,[]);m.get(k).push(z)}return[...m.entries()]},[h]),
 groups=(0,x.useMemo)(()=>{let g={};for(let a of p.amenities||[])(g[a.group]=g[a.group]||[]).push(a);return FHX_GROUP_ORDER.filter(k=>g[k]).map(k=>[k,g[k]])},[p]),
 similar=all.filter(z=>z.key!==h.key).sort((a,b)=>Math.abs((+a.p.star_rating||0)-(+p.star_rating||0))-Math.abs((+b.p.star_rating||0)-(+p.star_rating||0))).slice(0,4),
 go=id=>{setTab(id);let el=document.getElementById(`fhx-${id}`);el&&window.scrollTo({top:el.getBoundingClientRect().top+window.scrollY-130,behavior:`smooth`})},
 tabs=[[`overview`,`Overview`],[`rooms`,`Rooms`],[`amenities`,`Amenities`],[`policies`,`Policies`],[`location`,`Location`],[`reviews`,`Reviews`]],
 maps=`https://www.google.com/maps/search/?api=1&query=`+encodeURIComponent([p.name,p.address||p.city].join(`, `));
 (0,x.useEffect)(()=>{try{document.title=`${p.name}, ${p.city} – rooms, photos & prices`}catch(e){}},[p.key]);
 return fmtH(`div`,{className:`fhx-detail`,"data-testid":`fhx-detail`},
  fmtH(`nav`,{className:`fhx-crumbs`,"aria-label":`Breadcrumb`},fmtH(`a`,{href:fhxUrl(d),onClick:e=>{e.preventDefault();back()}},`← All hotels in ${d.city}`),fmtH(`span`,{},`Hotels › ${d.city} › ${p.name}`)),
  fmtH(`header`,{className:`fhx-dh`},
   fmtH(`div`,{},
    fmtH(`div`,{className:`fhx-dh-badges`},p.property_type&&fmtH(`span`,{className:`fhx-pill`},p.property_type),p.couple_friendly&&fmtH(`span`,{className:`fhx-pill is-good`},`Couple friendly`)),
    fmtH(`h1`,{},p.name,` `,fhxStars(p.star_rating)),
    fmtH(`p`,{className:`fhx-loc`},`📍 `,p.address||p.city,` · `,fmtH(`a`,{href:`#fhx-location`,onClick:e=>{e.preventDefault();go(`location`)}},`See on map`))),
   fmtH(`div`,{className:`fhx-dh-price`},fmtH(`small`,{},`Starts from`),fmtH(`strong`,{},`₹`,$(+h.offers[0].gross_amount/n)),fmtH(`small`,{},`per night · taxes incl.`),fmtH(`button`,{type:`button`,className:`fhx-btn`,onClick:()=>go(`rooms`)},`Select room`))),
  fmtH(`div`,{className:`fhx-gal${imgs.length<5?` is-few`:``}`,"data-testid":`fhx-gallery`},imgs.slice(0,5).map((im,i)=>fmtH(`button`,{key:i,type:`button`,className:`fhx-gi${i===0?` is-main`:``}`,onClick:()=>setLb(i),"aria-label":`Open photo ${i+1} of ${imgs.length}`},
    fmtH(`img`,{src:fhxImg(im,i>0),alt:`${p.name} – ${im.caption||FHX_CAT_LABEL[im.category]||`photo`}`,loading:i?`lazy`:`eager`,style:fhxTint(im,p.key)}),!(i===4&&imgs.length>5)&&fmtH(`span`,{className:`fhx-gcap`},FHX_CAT_LABEL[im.category]||``),
    i===4&&imgs.length>5&&fmtH(`span`,{className:`fhx-gmore`},`+${imgs.length-5} photos`))),
   fmtH(`button`,{type:`button`,className:`fhx-gall`,onClick:()=>setLb(0)},`🖼 View all ${imgs.length} photos`)),
  lb>=0&&fmtH(FmtHxLightbox,{imgs,i:lb,set:setLb,name:p.name,tk:p.key}),
  fmtH(`div`,{className:`fhx-tabs`,role:`tablist`},tabs.map(([id,t])=>fmtH(`button`,{key:id,type:`button`,role:`tab`,"aria-selected":tab===id,className:tab===id?`is-on`:``,onClick:()=>go(id)},t))),
  fmtH(`div`,{className:`fhx-dgrid`},
   fmtH(`div`,{className:`fhx-dmain`},
    fmtH(`section`,{id:`fhx-overview`,className:`fhx-sec`},fmtH(`h2`,{},`About ${p.name}`),fmtH(`p`,{className:`fhx-desc`},p.description),
     (p.highlights||[]).length>0&&fmtH(`ul`,{className:`fhx-hl`},p.highlights.map(t=>fmtH(`li`,{key:t},`✦ `,t))),
     fmtH(`dl`,{className:`fhx-facts`},
      fmtH(`div`,{},fmtH(`dt`,{},`Check-in`),fmtH(`dd`,{},`From ${fhxTime(p.check_in_time)}`)),
      fmtH(`div`,{},fmtH(`dt`,{},`Check-out`),fmtH(`dd`,{},`Until ${fhxTime(p.check_out_time)}`)),
      fmtH(`div`,{},fmtH(`dt`,{},`Property`),fmtH(`dd`,{},[p.star_rating?`${p.star_rating}-star`:``,p.property_type].filter(Boolean).join(` `))),
      fmtH(`div`,{},fmtH(`dt`,{},`Room types`),fmtH(`dd`,{},String(rooms.length))))),
    fmtH(`section`,{id:`fhx-rooms`,className:`fhx-sec`},fmtH(`h2`,{},`Choose your room`),fmtH(`p`,{className:`fhx-sub`},`${fhxDate(d.check_in_date)} – ${fhxDate(d.check_out_date)} · ${n} night${n>1?`s`:``} · ${d.rooms} room${d.rooms>1?`s`:``}, ${d.guests} guest${d.guests>1?`s`:``}. Prices are for the whole stay, taxes included.`),
     rooms.map(([name,rates])=>fmtH(FmtHxRoom,{key:name,name,rates,d,n,$,sel,setSel,book,margin,tk:p.key}))),
    fmtH(`section`,{id:`fhx-amenities`,className:`fhx-sec`},fmtH(`h2`,{},`Amenities`),
     fmtH(`div`,{className:`fhx-amg`},groups.map(([g,list])=>fmtH(`div`,{key:g},fmtH(`h3`,{},g),fmtH(`ul`,{},list.map(a=>fmtH(`li`,{key:a.code},fmtH(`span`,{"aria-hidden":`true`},FHX_AM_ICON[a.code]||`✓`),a.label))))))),
    fmtH(`section`,{className:`fhx-sec fhx-ie`},fmtH(`h2`,{},`What's included with ${o.fare_basis}, ${o.meal_plan}`),
     fmtH(`div`,{},fmtH(`h3`,{className:`is-good`},`Included`),fmtH(`ul`,{className:`fhx-inc`},(o.room?.inclusions||[]).map(t=>fmtH(`li`,{key:t},t)))),
     fmtH(`div`,{},fmtH(`h3`,{className:`is-bad`},`Not included`),fmtH(`ul`,{className:`fhx-exc`},(o.room?.exclusions||[]).map(t=>fmtH(`li`,{key:t},t))))),
    fmtH(`section`,{id:`fhx-policies`,className:`fhx-sec`},fmtH(`h2`,{},`Check-in, check-out & house rules`),
     fmtH(`div`,{className:`fhx-times`},
      fmtH(`div`,{},fmtH(`span`,{"aria-hidden":`true`},`🛎️`),fmtH(`small`,{},`Check-in`),fmtH(`strong`,{},fhxTime(p.check_in_time)),fmtH(`em`,{},fhxDate(d.check_in_date))),
      fmtH(`div`,{},fmtH(`span`,{"aria-hidden":`true`},`🧳`),fmtH(`small`,{},`Check-out`),fmtH(`strong`,{},fhxTime(p.check_out_time)),fmtH(`em`,{},fhxDate(d.check_out_date)))),
     fmtH(`h3`,{},`Cancellation`),fmtH(`p`,{className:o.is_refundable?`fhx-cxl is-good`:`fhx-cxl`},o.room?.cancellation||(o.is_refundable?`Free cancellation as per hotel policy.`:`Non-refundable.`)),
     fmtH(`h3`,{},`House rules`),fmtH(`ul`,{className:`fhx-rules`},(p.house_rules||[]).map(t=>fmtH(`li`,{key:t},t))),
     fmtH(`div`,{className:`fhx-dd`},
      fmtH(`div`,{className:`is-do`},fmtH(`h3`,{},`✅ Do's`),fmtH(`ul`,{},(p.dos||[]).map(t=>fmtH(`li`,{key:t},t)))),
      fmtH(`div`,{className:`is-dont`},fmtH(`h3`,{},`⛔ Don'ts`),fmtH(`ul`,{},(p.donts||[]).map(t=>fmtH(`li`,{key:t},t)))))),
    fmtH(`section`,{id:`fhx-location`,className:`fhx-sec`},fmtH(`h2`,{},`Location`),fmtH(`p`,{},`📍 `,p.address||p.city),
     (p.nearby||[]).length>0&&fmtH(`ul`,{className:`fhx-near`},p.nearby.map(([a,b])=>fmtH(`li`,{key:a},fmtH(`span`,{},a),fmtH(`strong`,{},b)))),
     fmtH(`a`,{className:`fhx-btn is-ghost`,href:maps,target:`_blank`,rel:`noopener noreferrer`},`Open in Google Maps ↗`)),
    fmtH(`section`,{id:`fhx-reviews`,className:`fhx-sec is-bare`},typeof FmtReviewsBlock===`function`?fmtH(FmtReviewsBlock,{subject:`hotel:${p.key}`,title:`Guest reviews`}):fmtH(`p`,{},`No reviews yet.`)),
    similar.length>0&&fmtH(`section`,{className:`fhx-sec`},fmtH(`h2`,{},`Similar stays in ${d.city}`),
     fmtH(`div`,{className:`fhx-cards is-g4 fhx-sim`},similar.map(z=>fmtH(FmtHxCard,{key:z.key,h:{...z,best:z.min},d,view:`g4`,$,href:fhxUrl(d,z.key),open:e=>{if(e&&(e.metaKey||e.ctrlKey))return;e&&e.preventDefault();goto(z.key)}}))))),
   fmtH(`aside`,{className:`fhx-dside`},fmtH(FmtHxBookBox,{d,o,n,$,book,p}))),
  fmtH(`div`,{className:`fhx-mbar`},fmtH(`div`,{},fmtH(`strong`,{},`₹`,$(o.gross_amount)),fmtH(`small`,{},`${o.fare_basis} · ${n} night${n>1?`s`:``}`)),fmtH(`button`,{type:`button`,className:`fhx-btn`,onClick:()=>book(o),"data-testid":`fhx-mbook`},`Book now`)))}

function FmtHxRoom({name,rates,d,n,$,sel,setSel,book,margin,tk}){
 let r=rates[0].room||{},[more,setMore]=(0,x.useState)(!1),[ix,setIx]=(0,x.useState)(0),imgs=r.images?.length?r.images:[{category:`room-${r.grade||`standard`}`}],am=r.amenities||[];
 return fmtH(`article`,{className:`fhx-room`,"data-testid":`fhx-room`},
  fmtH(`div`,{className:`fhx-room-info`},
   fmtH(`div`,{className:`fhx-room-img`},fmtH(`img`,{src:fhxImg(imgs[ix],!0),alt:`${name}`,loading:`lazy`,style:fhxTint(imgs[ix],tk)}),imgs.length>1&&fmtH(`div`,{className:`fhx-room-th`},imgs.map((im,i)=>fmtH(`button`,{key:i,type:`button`,"aria-label":`Room photo ${i+1}`,className:i===ix?`is-on`:``,onClick:()=>setIx(i)},fmtH(`img`,{src:fhxImg(im,!0),alt:``,style:fhxTint(im,tk)}))))),
   fmtH(`h3`,{},name),
   fmtH(`ul`,{className:`fhx-room-facts`},r.size_sqft&&fmtH(`li`,{},`📐 ${r.size_sqft} sq ft`),r.bed&&fmtH(`li`,{},`🛏️ ${r.bed}`),r.view&&fmtH(`li`,{},`🪟 ${r.view}`),r.max_adults&&fmtH(`li`,{},`👥 Up to ${r.max_adults} adults`)),
   fmtH(`ul`,{className:`fhx-room-am`},(more?am:am.slice(0,6)).map(a=>fmtH(`li`,{key:a},`✓ `,a))),
   am.length>6&&fmtH(`button`,{type:`button`,className:`fhx-link`,onClick:()=>setMore(m=>!m)},more?`Show less`:`+${am.length-6} more room amenities`)),
  fmtH(`div`,{className:`fhx-rates`},rates.map(o=>{let on=o.external_id===sel,left=+o.seats_available||0;return fmtH(`div`,{key:o.external_id,className:`fhx-rateopt${on?` is-on`:``}`,"data-testid":`fhx-rate`},
   fmtH(`label`,{className:`fhx-rate-l`},fmtH(`input`,{type:`radio`,name:`fhx-rate`,checked:on,onChange:()=>setSel(o.external_id)}),
    fmtH(`div`,{},fmtH(`strong`,{},o.meal_plan||`Room only`),
     fmtH(`ul`,{},(o.room?.inclusions||[]).filter(t=>!/^Stay in the room|^Taxes on/.test(t)).map(t=>fmtH(`li`,{key:t},`✓ `,t)),
      fmtH(`li`,{className:o.is_refundable?`is-good`:`is-muted`},o.is_refundable?`✓ Free cancellation (24 h before check-in)`:`✕ Non-refundable`)),
     left>0&&left<=5&&fmtH(`p`,{className:`fhx-urgent`},`Only ${left} left`))),
   fmtH(`div`,{className:`fhx-rate-p`},fmtH(`strong`,{},`₹`,$(+o.gross_amount/n)),fmtH(`small`,{},`/ night`),fmtH(`small`,{},`₹${$(o.gross_amount)} total`),
    margin&&o.net_amount&&fmtH(`small`,{className:`fhx-net`},`Net ₹${$(o.net_amount)}`),
    fmtH(`button`,{type:`button`,className:`fhx-btn`,"data-testid":`fhx-book`,onClick:()=>{setSel(o.external_id);book(o)}},`Book now`)))})))}

function FmtHxBookBox({d,o,n,$,book,p}){
 return fmtH(`div`,{className:`fhx-bbox`,"data-testid":`fhx-bookbox`},
  fmtH(`div`,{className:`fhx-bb-dates`},fmtH(`div`,{},fmtH(`small`,{},`Check-in`),fmtH(`strong`,{},fhxDate(d.check_in_date,{day:`numeric`,month:`short`,weekday:`short`})),fmtH(`em`,{},fhxTime(p.check_in_time))),
   fmtH(`span`,{className:`fhx-bb-n`},`${n}N`),fmtH(`div`,{},fmtH(`small`,{},`Check-out`),fmtH(`strong`,{},fhxDate(d.check_out_date,{day:`numeric`,month:`short`,weekday:`short`})),fmtH(`em`,{},fhxTime(p.check_out_time)))),
  fmtH(`p`,{className:`fhx-bb-g`},`${d.rooms} room${d.rooms>1?`s`:``} · ${d.guests} guest${d.guests>1?`s`:``}`),
  fmtH(`div`,{className:`fhx-bb-room`},fmtH(`strong`,{},o.fare_basis),fmtH(`span`,{},o.meal_plan),fmtH(`span`,{className:o.is_refundable?`is-good`:`is-muted`},o.is_refundable?`Free cancellation`:`Non-refundable`)),
  fmtH(`dl`,{className:`fhx-bb-sum`},
   fmtH(`div`,{},fmtH(`dt`,{},`₹${$(+o.gross_amount/n)} × ${n} night${n>1?`s`:``}`),fmtH(`dd`,{},`₹${$(o.gross_amount)}`)),
   fmtH(`div`,{className:`is-total`},fmtH(`dt`,{},`Total (taxes incl.)`),fmtH(`dd`,{},`₹${$(o.gross_amount)}`))),
  fmtH(`button`,{type:`button`,className:`fhx-btn is-big`,onClick:()=>book(o),"data-testid":`fhx-sidebook`},`Book now`),
  fmtH(`ul`,{className:`fhx-bb-trust`},fmtH(`li`,{},`🔒 Secure payment`),fmtH(`li`,{},`⚡ Instant voucher by email`),fmtH(`li`,{},`🎧 24/7 support`)))}

function FmtHxLightbox({imgs,i,set,name,tk}){let im=imgs[i],nx=d=>set((i+d+imgs.length)%imgs.length);
 (0,x.useEffect)(()=>{let k=e=>{e.key===`Escape`&&set(-1);e.key===`ArrowRight`&&nx(1);e.key===`ArrowLeft`&&nx(-1)};window.addEventListener(`keydown`,k);document.body.style.overflow=`hidden`;return()=>{window.removeEventListener(`keydown`,k);document.body.style.overflow=``}},[i]);
 return fmtH(`div`,{className:`fhx-lb`,role:`dialog`,"aria-modal":`true`,"aria-label":`${name} photos`,"data-testid":`fhx-lightbox`,onClick:e=>{e.target===e.currentTarget&&set(-1)}},
  fmtH(`button`,{type:`button`,className:`fhx-lb-x`,onClick:()=>set(-1),"aria-label":`Close`},`✕`),
  fmtH(`button`,{type:`button`,className:`fhx-lb-nav is-prev`,onClick:()=>nx(-1),"aria-label":`Previous photo`},`‹`),
  fmtH(`figure`,{},fmtH(`img`,{style:fhxTint(im,tk),src:fhxImg(im),alt:`${name} – ${im.caption||FHX_CAT_LABEL[im.category]||`photo`}`}),
   fmtH(`figcaption`,{},`${i+1} / ${imgs.length} · ${im.caption||FHX_CAT_LABEL[im.category]||``}`,im.credit&&fmtH(`small`,{},`Photo: ${im.credit}`))),
  fmtH(`button`,{type:`button`,className:`fhx-lb-nav is-next`,onClick:()=>nx(1),"aria-label":`Next photo`},`›`),
  fmtH(`div`,{className:`fhx-lb-strip`},imgs.map((m,k)=>fmtH(`button`,{key:k,type:`button`,className:k===i?`is-on`:``,onClick:()=>set(k),"aria-label":`Photo ${k+1}`},fmtH(`img`,{src:fhxImg(m,!0),alt:``,style:fhxTint(m,tk)})))))}

// ---- checkout: what you are booking ------------------------------------------------
function FmtHxSummary({i:i,step:step}){
 let o=i.offer||{},p=i.property||{},r=o.room||{},n=+i.nights||1,im0=(p.images||[])[0]||{category:`exterior`},img=fhxImg(im0,!0),$v=v=>fhxMoney(v);
 return fmtH(`div`,{className:`fhx-sum`,"data-testid":`fhx-summary`},
  fmtH(`div`,{className:`fhx-sum-top`},fmtH(`img`,{src:img,alt:o.carrier_or_provider||`Hotel`,style:fhxTint(im0,p.key)}),
   fmtH(`div`,{},fmtH(`h2`,{},o.carrier_or_provider,` `,fhxStars(o.star_rating||p.star_rating)),
    fmtH(`p`,{className:`fhx-loc`},`📍 `,p.address||i.city),
    fmtH(`div`,{className:`fhx-tags`},p.property_type&&fmtH(`span`,{},p.property_type),o.is_refundable?fmtH(`span`,{className:`is-good`},`Free cancellation`):fmtH(`span`,{className:`is-muted`},`Non-refundable`)))),
  fmtH(`div`,{className:`fhx-sum-dates`},
   fmtH(`div`,{},fmtH(`small`,{},`Check-in`),fmtH(`strong`,{},fhxDate(i.checkInDate)),fmtH(`em`,{},p.check_in_time?`From ${fhxTime(p.check_in_time)}`:``)),
   fmtH(`span`,{className:`fhx-bb-n`},`${n} night${n>1?`s`:``}`),
   fmtH(`div`,{},fmtH(`small`,{},`Check-out`),fmtH(`strong`,{},fhxDate(i.checkOutDate)),fmtH(`em`,{},p.check_out_time?`Until ${fhxTime(p.check_out_time)}`:``)),
   fmtH(`div`,{},fmtH(`small`,{},`Rooms & guests`),fmtH(`strong`,{},`${i.rooms} room${i.rooms>1?`s`:``} · ${i.guests} guest${i.guests>1?`s`:``}`))),
  fmtH(`div`,{className:`fhx-sum-room`},fmtH(`strong`,{},o.fare_basis),fmtH(`span`,{},o.meal_plan),r.size_sqft&&fmtH(`span`,{},`${r.size_sqft} sq ft`),r.bed&&fmtH(`span`,{},r.bed)),
  step===`guests`&&(r.inclusions||[]).length>0&&fmtH(`details`,{className:`fhx-sum-more`},fmtH(`summary`,{},`What's included, cancellation & rules`),
   fmtH(`div`,{className:`fhx-ie`},fmtH(`div`,{},fmtH(`h3`,{className:`is-good`},`Included`),fmtH(`ul`,{className:`fhx-inc`},r.inclusions.map(t=>fmtH(`li`,{key:t},t)))),
    fmtH(`div`,{},fmtH(`h3`,{className:`is-bad`},`Not included`),fmtH(`ul`,{className:`fhx-exc`},(r.exclusions||[]).map(t=>fmtH(`li`,{key:t},t))))),
   r.cancellation&&fmtH(`p`,{className:`fhx-cxl${o.is_refundable?` is-good`:``}`},r.cancellation),
   (p.house_rules||[]).length>0&&fmtH(`ul`,{className:`fhx-rules`},p.house_rules.slice(0,4).map(t=>fmtH(`li`,{key:t},t)))),
  fmtH(`div`,{className:`fhx-sum-price`},fmtH(`span`,{},`₹${$v(+o.gross_amount/n)} × ${n} night${n>1?`s`:``}`),fmtH(`strong`,{},`₹${$v(o.gross_amount)}`),fmtH(`small`,{},`Total, taxes included`)))}
