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
// "Explore": up to 10 links in each column, every one to a page search engines
// can index: holiday destinations in India and abroad (GET /packages/destinations,
// linked to their /holidays/<place>-tour-packages page from the sitemap), visas
// (live visa pages first, then popular visa countries), and the flight, bus and
// hotel landing pages that the "Popular routes" block below does not list.
var FMT_FOOT_MAX=10;
function fmtFootSlug(t){return String(t||``).toLowerCase().normalize(`NFKD`).replace(/[̀-ͯ]/g,``).replace(/[^a-z0-9]+/g,`-`).replace(/^-|-$/g,``)}
function fmtCountry(code){try{return new Intl.DisplayNames([`en`],{type:`region`}).of(String(code).toUpperCase())}catch(_){return code}}
var FMT_COUNTRY_NAMES=null;
function fmtIsCountry(t){if(!FMT_COUNTRY_NAMES){FMT_COUNTRY_NAMES=new Set([`dubai`,`bali`,`phuket`,`bangkok`,`london`,`paris`,`europe`,`schengen`,`uae`,`usa`,`turkey`,`czech republic`,`holland`,`ivory coast`,`burma`,`swaziland`,`macedonia`,`korea`,`scotland`,`england`,`kyoto`,`istanbul`,`cappadocia`,`krabi`,`pattaya`,`langkawi`,`kuala lumpur`,`abu dhabi`,`baku`,`almaty`,`tashkent`,`bishkek`,`nadi`,`fiji`,`mauritius`,`seychelles`,`zanzibar`,`cairo`,`hong kong`,`macau`,`tokyo`,`seoul`,`sydney`,`melbourne`,`new york`,`las vegas`,`zurich`,`venice`,`rome`,`amsterdam`,`prague`,`vienna`,`budapest`]);try{let dn=new Intl.DisplayNames([`en`],{type:`region`}),A=`ABCDEFGHIJKLMNOPQRSTUVWXYZ`;for(let a of A)for(let b of A){let n=dn.of(a+b);n&&n!==a+b&&FMT_COUNTRY_NAMES.add(n.toLowerCase())}}catch(_){}FMT_COUNTRY_NAMES.delete(`india`)}
 return FMT_COUNTRY_NAMES.has(String(t).toLowerCase())}
function FmtFooterLive(){let[d,setD]=(0,x.useState)({dest:[],visa:[],paths:null});
 (0,x.useEffect)(()=>{let live=!0;
  K.get(`/packages/destinations`).then(r=>{live&&setD(v=>({...v,dest:r.data?.data||[]}))}).catch(()=>{});
  K.get(`/seo/sitemap`).then(r=>{let set=new Set((r.data?.data?.urls||[]).map(u=>u.path));live&&setD(v=>({...v,paths:set}))}).catch(()=>{});
  K.get(`/visa`,{params:{per_page:100}}).then(r=>{let seen={},out=[];(r.data?.data||[]).forEach(v=>{let c=String(v.destination_country||``).toUpperCase();if(c&&!seen[c]){seen[c]=1;out.push([c,v.destination_country_name||fmtCountry(c)])}});live&&setD(x2=>({...x2,visa:out}))}).catch(()=>{});
  return()=>{live=!1}},[]);
 let has=p=>d.paths&&d.paths.has(p);
 let holLink=t=>{let p=`/holidays/${fmtFootSlug(t)}-tour-packages`;return has(p)?p:`/packages?q=${encodeURIComponent(t)}`};
 let seoHol=d.paths?[...d.paths].filter(p=>/^\/holidays\/[a-z0-9-]+-tour-packages$/.test(p)).map(p=>{let slug=p.slice(10,-14);return[slug,p,slug.split(`-`).map(w=>w[0].toUpperCase()+w.slice(1)).join(` `)]}):[];
 let dest=k=>{let rows=d.dest.filter(r=>k===`intl`?r.scope===`international`:r.scope!==`international`).sort((a,b)=>(b.packages||0)-(a.packages||0)).map(r=>[r.key||r.title,holLink(r.title),`${r.title} tour packages`]);
  seoHol.forEach(([slug,p,t])=>{if(rows.length<FMT_FOOT_MAX&&fmtIsCountry(t)===(k===`intl`)&&!rows.some(r=>r[1]===p||fmtFootSlug(r[2]).startsWith(slug+`-tour`)))rows.push([slug,p,`${t} tour packages`])});return rows.slice(0,FMT_FOOT_MAX)};
 let visa=d.visa.map(([c,n])=>{let p=`/visa/${fmtFootSlug(n)}-visa`;return[c,has(p)?p:`/visa?q=${encodeURIComponent(n)}`,`${n} visa`]});
 (typeof FMT_VISA_PLACES!==`undefined`?FMT_VISA_PLACES:[]).forEach(v=>{if(visa.length<FMT_FOOT_MAX&&!visa.some(r=>r[0]===v.cc))visa.push([v.cc,`/visa?q=${encodeURIComponent(v.name)}`,`${v.short.replace(/ \(.*/,``)} visa`])});
 // Landing pages compiled into the bundle (tools/seo/seo_data.py); the first
 // 10 flights, 6 buses and 6 hotels are already in "Popular routes".
 let pages=Object.entries(FMT_SEO.pages||{}).filter(([,v])=>v.kind),kind=k=>pages.filter(([,v])=>v.kind===k);
 let fl=kind(`flight`),intl=/ to (Dubai|Singapore|London|Bangkok|Abu Dhabi|Kuala Lumpur|Doha|Muscat|Colombo|Kathmandu|Male|Hong Kong|Tokyo|Paris|Frankfurt|New York|Toronto|Sydney) /;
 let flIntl=fl.filter(([,v])=>intl.test(v.h1+` `)),flDom=fl.filter(([,v],i)=>!intl.test(v.h1+` `)&&i>=10);
 let rows=a=>a.slice(0,FMT_FOOT_MAX).map(([p,v])=>[p,p,v.h1]);
 let cols=[[`Holidays in India`,dest(`india`)],[`International holidays`,dest(`intl`)],[`Visa for`,visa.slice(0,FMT_FOOT_MAX)],
  [`International flights`,rows(flIntl)],[`Domestic flights`,rows(flDom)],[`Bus routes`,rows(kind(`bus`).slice(6))],[`Hotels by city`,rows(kind(`hotel`).slice(6))]].filter(c=>c[1].length);
 // Short labels keep each column on one line; the link title carries the full name.
 let short=t=>String(t).replace(/United Arab Emirates/g,`UAE`).replace(/ bus tickets$/,` buses`);
 let li=([k,to,label])=>fmtH(`li`,{key:k},fmtH(Mn,{to,title:label},short(label)));
 return fmtH(`nav`,{className:`fhp-flive`,"aria-label":`Explore destinations`,"data-testid":`fhp-explore`},
  fmtH(`h2`,{},`Explore`),
  fmtH(`div`,{className:`fhp-fgrid`,style:{"--fhp-cols":cols.length}},cols.map(([title,items])=>fmtH(`details`,{key:title,className:`fhp-fcol`,open:!0},fmtH(`summary`,{},title),fmtH(`ul`,{},items.map(li))))))}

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
