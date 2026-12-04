/* fyndmytrip home polish layer: landmark route cards, live hotel rows,
   a live SEO footer and a chat button that never covers the search form.
   Spliced into the compiled portal by patch_home_polish.py (after
   service-pages, so fmtH, fmtArtUrl, FMT_SEO and fmtFlightPath exist).
   Bundle names: U = jsx-runtime, x = React, K = API client, Mn = Link.
   Artwork is our own (tools/home-polish/make_landmarks.py). */

// ---- landmark artwork ------------------------------------------------------
var FMT_LM={DEL:`delhi`,BOM:`mumbai`,BLR:`bengaluru`,MAA:`chennai`,HYD:`hyderabad`,CCU:`kolkata`,GOI:`goa`,GOX:`goa`,DXB:`dubai`,SIN:`singapore`,LHR:`london`,JAI:`jaipur`,COK:`kochi`,BKK:`bangkok`,PNQ:`pune`,AMD:`ahmedabad`};
var FMT_LM_CITY={delhi:`delhi`,'new delhi':`delhi`,mumbai:`mumbai`,bengaluru:`bengaluru`,bangalore:`bengaluru`,chennai:`chennai`,hyderabad:`hyderabad`,kolkata:`kolkata`,goa:`goa`,dubai:`dubai`,singapore:`singapore`,london:`london`,jaipur:`jaipur`,kochi:`kochi`,cochin:`kochi`,bangkok:`bangkok`,pune:`pune`,ahmedabad:`ahmedabad`};
function fmtLandmark(code,city){let k=FMT_LM[String(code||``).toUpperCase()]||FMT_LM_CITY[String(city||``).toLowerCase().trim()];return k?fmtArtUrl(`lm-`+k):fmtArtFor(city,`city`)}

// ---- popular flight routes: picture cards ------------------------------------
function FmtRouteCards({routes:routes}){let list=(routes||[]).slice(0,8);if(!list.length)return null;
 return fmtH(`section`,{className:`fhp-routes`,"aria-labelledby":`fhp-routes-h`},
  fmtH(`div`,{className:`fhp-head`},fmtH(`h2`,{id:`fhp-routes-h`},`Popular flight routes`),fmtH(`p`,{},`Tap a route to see today's fares.`)),
  fmtH(`div`,{className:`fhp-rail`},list.map(r=>fmtH(Mn,{key:r.from+`-`+r.to,to:fmtFlightPath(r),className:`fhp-route`,"data-place":r.toLabel},
   fmtH(`img`,{src:fmtLandmark(r.to,r.toLabel),alt:`${r.toLabel} landmark illustration`,loading:`lazy`,width:400,height:260}),
   fmtH(`span`,{className:`fhp-route-b`},
    fmtH(`span`,{className:`fhp-route-r`},fmtH(`span`,{},fmtH(`b`,{},r.from),fmtH(`small`,{},r.fromLabel)),fmtH(`i`,{"aria-hidden":`true`},`✈`),fmtH(`span`,{},fmtH(`b`,{},r.to),fmtH(`small`,{},r.toLabel))),
    fmtH(`span`,{className:`fhp-go`},`View fares →`))))))}

// ---- hotel landing: live rows (deals, top rated, newly added) ----------------
function fmtStars(n){n=+n||0;return n?`★`.repeat(n):``}
function fmtHotelLink(h){let q=new URLSearchParams({city:h.city||``,check_in_date:h.check_in_date||``,check_out_date:h.check_out_date||``});return `/hotels?`+q}
function FmtHotelCardMini({h:h,tag:tag}){
 return fmtH(Mn,{to:fmtHotelLink(h),className:`fhp-hotel`,"data-place":h.city},
  fmtH(`span`,{className:`fhp-hotel-img`},fmtH(`img`,{src:fmtLandmark(null,h.city),alt:`${h.city} illustration`,loading:`lazy`}),tag&&fmtH(`em`,{},tag)),
  fmtH(`span`,{className:`fhp-hotel-b`},
   fmtH(`strong`,{},h.hotel_name),
   fmtH(`small`,{},`📍 `,h.city,h.star_rating?fmtH(`span`,{className:`fhp-stars`,"aria-label":`${h.star_rating} star`},` `,fmtStars(h.star_rating)):null),
   fmtH(`span`,{className:`fhp-hotel-tags`},h.room_type&&fmtH(`span`,{},h.room_type),h.meal_plan&&fmtH(`span`,{},h.meal_plan),h.is_refundable&&fmtH(`span`,{className:`is-ok`},`Free cancellation`)),
   fmtH(`span`,{className:`fhp-go`},`Check prices →`)))}
function fmtCouponText(c){let v=+c.value||0;return c.discount_type===`percentage`?`${v}% off`:`₹${v.toLocaleString(`en-IN`)} off`}
function FmtHotelLive(){let[d,setD]=(0,x.useState)({top:[],newest:[],deals:[]});
 (0,x.useEffect)(()=>{let live=!0;
  K.get(`/hotels/featured`).then(r=>live&&setD(p=>({...p,top:r.data?.data?.top||[],newest:r.data?.data?.newest||[]}))).catch(()=>{});
  K.get(`/coupons/active`).then(r=>live&&setD(p=>({...p,deals:(r.data?.data||[]).filter(c=>!c.applicable_modules||!c.applicable_modules.length||c.applicable_modules.includes(`hotel`))}))).catch(()=>{});
  return()=>{live=!1}},[]);
 let sec=(id,title,sub,body)=>fmtH(`section`,{className:`fsp-ls fhp-live`,"data-testid":id},fmtH(`div`,{className:`fsp-ls-head`},fmtH(`h2`,{className:`fsp-ls-h`},title),sub&&fmtH(`p`,{className:`fsp-ls-sub`},sub)),body);
 return fmtH(x.Fragment,{},
  d.deals.length>0&&sec(`fhp-deals`,`Hotel deals & offers`,`Apply the code at payment.`,fmtH(`div`,{className:`fhp-rail fhp-deals`},d.deals.map(c=>fmtH(`div`,{key:c.code,className:`fhp-deal`},
   fmtH(`strong`,{},fmtCouponText(c)),fmtH(`small`,{},+c.min_booking_amount?`On stays over ₹${(+c.min_booking_amount).toLocaleString(`en-IN`)}`:`On any hotel booking`),fmtH(`code`,{},c.code))))),
  d.top.length>0&&sec(`fhp-top-hotels`,`Top-rated hotels`,`Our best-rated stays with rooms available.`,fmtH(`div`,{className:`fhp-rail`},d.top.map(h=>fmtH(FmtHotelCardMini,{key:`t`+h.id,h})))),
  d.newest.length>0&&sec(`fhp-new-hotels`,`Newly added`,`Fresh stays on FyndMyTrip.`,fmtH(`div`,{className:`fhp-rail`},d.newest.map(h=>fmtH(FmtHotelCardMini,{key:`n`+h.id,h,tag:`New`})))))}

// ---- footer: live destinations for search engines and people ------------------
var FMT_INTL_ROUTES=[[`DEL`,`DXB`,`Delhi`,`Dubai`],[`BOM`,`DXB`,`Mumbai`,`Dubai`],[`MAA`,`SIN`,`Chennai`,`Singapore`],[`DEL`,`SIN`,`Delhi`,`Singapore`],[`DEL`,`BKK`,`Delhi`,`Bangkok`],[`BOM`,`LHR`,`Mumbai`,`London`],[`HYD`,`DXB`,`Hyderabad`,`Dubai`],[`BLR`,`DXB`,`Bengaluru`,`Dubai`]];
function fmtCountry(code){try{return new Intl.DisplayNames([`en`],{type:`region`}).of(String(code).toUpperCase())}catch(_){return code}}
function FmtFooterLive(){let[d,setD]=(0,x.useState)({hol:[],visa:[]});
 (0,x.useEffect)(()=>{let live=!0;
  K.get(`/packages`,{params:{per_page:100}}).then(r=>{let n={};(r.data?.data||[]).forEach(p=>{let c=p.destination_country;if(c)n[c]=(n[c]||0)+1});live&&setD(v=>({...v,hol:Object.entries(n).sort((a,b)=>b[1]-a[1]).slice(0,12)}))}).catch(()=>{});
  K.get(`/visa`,{params:{per_page:100}}).then(r=>{let seen={},out=[];(r.data?.data||[]).forEach(v=>{if(v.destination_country&&!seen[v.destination_country]){seen[v.destination_country]=1;out.push([v.destination_country,v.destination_country_name||fmtCountry(v.destination_country)])}});live&&setD(x2=>({...x2,visa:out.slice(0,12)}))}).catch(()=>{});
  return()=>{live=!1}},[]);
 let col=(title,items)=>items.length?fmtH(`details`,{className:`fhp-fcol`,open:!0},fmtH(`summary`,{},title),fmtH(`ul`,{},items)):null;
 let li=(k,to,label)=>fmtH(`li`,{key:k},fmtH(Mn,{to},label));
 return fmtH(`nav`,{className:`fhp-flive`,"aria-label":`Explore destinations`},
  fmtH(`h2`,{},`Explore`),
  fmtH(`div`,{className:`fhp-fgrid`},
   col(`Holiday packages`,d.hol.map(([c,n])=>li(c,`/packages?destination_country=${c}`,`${fmtCountry(c)} holidays (${n})`))),
   col(`Visa for`,d.visa.map(([c,name])=>li(c,`/visa?q=${encodeURIComponent(name)}`,`${name} visa`))),
   col(`International flights`,FMT_INTL_ROUTES.map(([f,t,a,b])=>li(f+t,fmtFlightPath({from:f,to:t,fromLabel:a,toLabel:b}),`${a} to ${b} flights`))),
   col(`Book online`,[[`/flights`,`Cheap flight tickets`],[`/hotels`,`Hotel booking`],[`/buses`,`Bus tickets`],[`/cabs`,`Outstation cabs`],[`/packages`,`Holiday packages`],[`/cruises`,`Cruise holidays`],[`/activities`,`Things to do`],[`/insurance`,`Travel insurance`],[`/visa`,`Visa services`]].map(([to,l])=>li(to,to,l)))))}

// On a phone the footer columns fold; on wider screens they stay open.
(function(){try{let q=0,f=()=>{q=0;let w=window.innerWidth<640;document.querySelectorAll(`.fhp-fcol`).forEach(d=>{if(!d.dataset.fhpTouched)d.open=!w})},soon=()=>{q||(q=requestAnimationFrame(f))};
 document.addEventListener(`click`,e=>{let d=e.target.closest?.(`.fhp-fcol`);if(d&&e.target.closest(`summary`))d.dataset.fhpTouched=`1`},!0);
 window.addEventListener(`resize`,soon);new MutationObserver(soon).observe(document.documentElement,{childList:!0,subtree:!0})}catch(_){}})();

// ---- chat button: out of the way of the search form ------------------------------
// While a booking search form (or any field) is on screen and the viewport is
// narrower than a wide desktop, the floating chat button steps aside.
(function(){try{let io=null,seen=new Set(),visible=new Set();
 let sync=()=>document.documentElement.classList.toggle(`fhp-fab-away`,visible.size>0||document.activeElement?.matches?.(`input,select,textarea`));
 let scan=()=>{if(!(`IntersectionObserver`in window))return;io=io||new IntersectionObserver(es=>{es.forEach(e=>e.isIntersecting?visible.add(e.target):visible.delete(e.target));sync()},{rootMargin:`0px 0px -60px 0px`});
  document.querySelectorAll(`form,.fsp-hero,[data-testid=fsp-stepper]`).forEach(el=>{if(!seen.has(el)){seen.add(el);io.observe(el)}});
  seen.forEach(el=>{if(!el.isConnected){io.unobserve(el);seen.delete(el);visible.delete(el)}});sync()};
 let qq=0;new MutationObserver(()=>{qq||(qq=requestAnimationFrame(()=>{qq=0;scan()}))}).observe(document.documentElement,{childList:!0,subtree:!0});document.addEventListener(`focusin`,sync);document.addEventListener(`focusout`,()=>setTimeout(sync,0));scan()}catch(_){}})();
