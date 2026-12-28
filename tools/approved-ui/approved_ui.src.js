/* fyndmytrip approved UI layer (Dec 2026): the 12 approved FyndMyTrip designs (D01-D12) as a
 * template family. FMT_AP_T (templates.json, injected by patch_approved_ui.py) lists 24
 * templates: 4 for FyndMyTrip's own site and 20 for white-label partners. The active template
 * comes from /whitelabel/current (template_id); <html data-ap=...> attributes then switch the
 * header, home layout, search card, results density, footer and B2B shell (approved_ui.css),
 * and the palette rules per template id colour every button, link and accent. A partner's own
 * theme colours (White-label settings > Theme) still win over the template's palette.
 * ?ap=<id> previews a template in this browser only (?ap=0 ends the preview). */
var FMT_AP_T=__FMT_AP_TEMPLATES__,FMT_AP_BY={},FMT_AP_DEFAULT=103;FMT_AP_T.forEach(t=>FMT_AP_BY[t.id]=t);
var FMT_AP_PHOTO={tropic:{cc:`MV`,place:`Maldives`},lake:{cc:`ID`,place:`Bali`},sunset:{cc:`GR`,place:`Santorini`},
 flight:{cc:`AU`,place:`Sydney`},hotel:{cc:`MV`,place:`Maldives`},bus:{cc:`CH`,place:`Switzerland`},cab:{cc:`SG`,place:`Singapore`},
 holiday:{cc:`ID`,place:`Bali`},cruise:{cc:`VN`,place:`Ha Long Bay`},activity:{cc:`IS`,place:`Iceland`},insurance:{cc:`JP`,place:`Mount Fuji`},visa:{cc:`FR`,place:`Paris`}};
// Each service page opens on its own photo; the home page keeps the template's photo.
var FMT_AP_PAGE_PHOTO=[[/^\/flights?\b/,`flight`],[/^\/hotels?\b/,`hotel`],[/^\/bus(es)?\b/,`bus`],[/^\/cabs?\b/,`cab`],[/^\/(holidays?|packages?)\b/,`holiday`],
 [/^\/cruises?\b/,`cruise`],[/^\/activit(y|ies)\b/,`activity`],[/^\/insurance\b/,`insurance`],[/^\/visas?\b/,`visa`]];
function fmtApPagePhoto(){let p=location.pathname,m=FMT_AP_PAGE_PHOTO.find(([re])=>re.test(p));return m?m[1]:null}
var FMT_AP_IC={plane:`M22 2 9 15M22 2l-6 20-7-7-7-3 20-10Z`,shield:`M12 3 3 7v6c0 5 9 9 9 9s9-4 9-9V7zM8 12l3 3 5-6`,ticket:`M3 6h18v4a2 2 0 0 0 0 4v4H3v-4a2 2 0 0 0 0-4zM15 6v12`,coins:`M4 7c0-2 4-4 8-4s8 2 8 4-4 4-8 4-8-2-8-4Zm0 0v5c0 2 4 4 8 4s8-2 8-4V7M4 12v5c0 2 4 4 8 4s8-2 8-4v-5`,search:`M21 21l-5-5M18 11a7 7 0 1 1-14 0 7 7 0 0 1 14 0Z`,arrow:`M4 12h16m-6-6 6 6-6 6`,user:`M20 21v-2a8 8 0 0 0-16 0v2M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z`,home:`M3 10 12 3l9 7v11h-6v-7H9v7H3z`,wallet:`M3 5h18v15H3zM21 10h-6v5h6`,check:`m5 12 4 4L19 6`,headset:`M3 14v-3a9 9 0 0 1 18 0v3M3 12h4v7H3zM17 12h4v7h-4z`,calendar:`M4 5h16v16H4zM4 10h16M8 3v4m8-4v4`,heart:`M12 21 4 13a5 5 0 0 1 8-6 5 5 0 0 1 8 6z`,map:`M12 22s8-7 8-13a8 8 0 0 0-16 0c0 6 8 13 8 13Zm2-13a2 2 0 1 1-4 0 2 2 0 0 1 4 0Z`,lock:`M5 11h14v10H5zM8 11V7a4 4 0 0 1 8 0v4`,bolt:`M13 2 4 14h7l-1 8 9-12h-7z`,phone:`M7 2h10v20H7zM11 18h2`,percent:`M19 5 5 19M7 9a2 2 0 1 0 0-4 2 2 0 0 0 0 4Zm10 10a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z`,gift:`M3 8h18v4H3zM5 12v9h14v-9M12 8v13M12 8S10 3 7.5 4 9 8 12 8Zm0 0s2-5 4.5-4S15 8 12 8Z`,refresh:`M20 11a8 8 0 0 0-14-5L4 8m0-4v4h4m-4 5a8 8 0 0 0 14 5l2-2m0 4v-4h-4`,x:`M6 6l12 12M18 6 6 18`,download:`M12 3v12m-5-5 5 5 5-5M4 21h16`,users:`M16 21v-2a4 4 0 0 0-8 0v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8 10v-2a4 4 0 0 0-3-3.9M17 3.1a4 4 0 0 1 0 7.8`,layers:`m12 3 9 5-9 5-9-5zM3 13l9 5 9-5`,grid:`M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z`};
function FmtApIc({n:n,s:s}){return fmtH(`svg`,{viewBox:`0 0 24 24`,width:s||20,height:s||20,fill:`none`,stroke:`currentColor`,strokeWidth:1.8,strokeLinecap:`round`,strokeLinejoin:`round`,"aria-hidden":`true`,className:`ap-ic`},fmtH(`path`,{d:FMT_AP_IC[n]||FMT_AP_IC.arrow}))}

// ---- which template is live ---------------------------------------------------------------
function fmtApPreviewId(){try{let q=new URLSearchParams(location.search);if(q.has(`ap`)){let v=+q.get(`ap`)||0;v&&FMT_AP_BY[v]?sessionStorage.setItem(`fmt.ap.preview`,String(v)):sessionStorage.removeItem(`fmt.ap.preview`)}
 if(location.pathname===`/theme-preview`){let v=+q.get(`template`)||0;if(FMT_AP_BY[v])return v}
 let s=+sessionStorage.getItem(`fmt.ap.preview`)||0;return FMT_AP_BY[s]?s:0}catch(_){return 0}}
function fmtApResolve(w){let pv=fmtApPreviewId();if(pv)return FMT_AP_BY[pv];
 if(!w){try{let l=+localStorage.getItem(`fmt.ap.last`)||0;if(l===-1)return null;if(FMT_AP_BY[l])return FMT_AP_BY[l]}catch(_){}return FMT_AP_BY[FMT_AP_DEFAULT]}
 let id=+w.template_id||0;if(FMT_AP_BY[id])return FMT_AP_BY[id];
 // An API from before this layer sends no template_family and gives the master's default
 // (template 1) to FyndMyTrip and its own agents: they get FyndMyTrip's approved default.
 if(!w.template_family&&!w.logo_url&&(id===1||!id))return FMT_AP_BY[FMT_AP_DEFAULT];
 return null}
function useFmtAp(){let q=Pf(),[,force]=(0,x.useState)(0);
 (0,x.useEffect)(()=>{let f=()=>force(n=>n+1);window.addEventListener(`fmt-ap`,f);return()=>window.removeEventListener(`fmt-ap`,f)},[]);
 return fmtApResolve(q.data||null)}
var FMT_AP_FONTS={poppins:`Poppins:wght@400;500;600;700;800`,manrope:`Manrope:wght@400;500;600;700;800`,quicksand:`Quicksand:wght@400;500;600;700`,lexend:`Lexend:wght@400;500;600;700;800`,playfair:`Playfair+Display:wght@600;700;800`},fmtApFontDone={};
function fmtApFont(f){let g=FMT_AP_FONTS[f];if(!g||fmtApFontDone[f])return;fmtApFontDone[f]=1;let l=document.createElement(`link`);l.rel=`stylesheet`;l.href=`https://fonts.googleapis.com/css2?family=${g}&display=swap`;document.head.appendChild(l)}
function fmtApApply(t){let h=document.documentElement,d=h.dataset;
 if(!t){[`ap`,`apHome`,`apSearch`,`apResults`,`apHeader`,`apFooter`,`apB2b`].forEach(k=>delete d[k]);h.classList.remove(`ap`);return}
 d.ap=String(t.id);fmtApFont(t.font);d.apHome=t.home;d.apSearch=t.search;d.apResults=t.results;d.apHeader=t.header;d.apFooter=t.footer;d.apB2b=t.b2b;h.classList.add(`ap`)}
// Before React draws anything: the last template this browser saw (no flash of the old look).
(function(){try{fmtApApply(fmtApResolve(null))}catch(_){}})();
function FmtApRoot(){let q=Pf(),w=q.data||null,t=fmtApResolve(w),loc=ft();
 let own=fmtApOwn();(0,x.useEffect)(()=>{document.documentElement.classList.toggle(`ap-own`,own)},[own]);
 (0,x.useEffect)(()=>{fmtApApply(t);try{w&&!fmtApPreviewId()&&localStorage.setItem(`fmt.ap.last`,String(t?t.id:-1))}catch(_){};window.dispatchEvent(new Event(`fmt-ap`))},[t&&t.id,!!w,loc.search]);
 // Every page opens at its top: a new path scrolls to 0 (not on back/forward, not to a #anchor).
 (0,x.useEffect)(()=>{if(fmtApPop){fmtApPop=!1;return}if(loc.hash)return;window.scrollTo(0,0)},[loc.pathname]);
 return t?fmtH(FmtApTabBar,{}):null}
var fmtApPop=!1;
// Booking steps change on the same page: when a Continue/Proceed/Next/Back step button shows a new
// step (its headings change), bring the new step's top into view. A validation error keeps the page as it is.
(function(){try{window.addEventListener(`popstate`,()=>{fmtApPop=!0});
 let sig=()=>[...document.querySelectorAll(`main h1,main h2,main h3,main [aria-current=step]`)].filter(e=>e.offsetParent).slice(0,6).map(e=>e.textContent.trim()).join(`|`);
 document.addEventListener(`click`,e=>{let b=e.target.closest&&e.target.closest(`button,a`);if(!b||b.closest(`[role=dialog],.fhd-ins-pop,.fmt-filters`))return;
  if(!/^(Continue|Proceed|Next|Back)\b/i.test((b.textContent||``).trim()))return;let before=sig(),y=window.scrollY,p=location.pathname;
  setTimeout(()=>{if(location.pathname!==p)return;let after=sig();after&&after!==before&&window.scrollY>80&&Math.abs(window.scrollY-y)<400&&window.scrollTo({top:0,behavior:`smooth`})},350)},!0)}catch(_){}})();

// ---- small pieces ---------------------------------------------------------------------------
function fmtApMoney(v){let n=Math.round(+v||0);return`₹`+n.toLocaleString(`en-IN`)}
// Photos made for FyndMyTrip's own pages (no credit needed); a page without one keeps its landmark photo.
var FMT_AP_SVC=__FMT_AP_SVC_PHOTOS__;
// No photo that asks for a credit is shown anywhere (Dec 21): a page without its own photo gets the
// plain brand band (service pages: the drawn artwork). Offer banners and the partner header reuse
// the home / holiday photos once they exist.
// Where each photo's subject sits, so the header crop keeps it in view (from the photo pack).
var FMT_AP_SVC_POS={home:`50% 10%`,flight:`50% 28%`,hotel:`50% 30%`,bus:`50% 24%`,cab:`50% 36%`,holiday:`50% 31%`,cruise:`50% 15%`,activity:`50% 20%`,insurance:`50% 10%`,visa:`50% 6%`};
var FMT_AP_ALIAS={sunset:`home`,lake:`holiday`,tropic:`hotel`};
function fmtApPhoto(key){let k=FMT_AP_SVC.includes(key)?key:FMT_AP_SVC.includes(FMT_AP_ALIAS[key])?FMT_AP_ALIAS[key]:null;
 if(k){let b=`/img/svc/`+k;return{src:`${b}-1280.jpg`,srcSet:`${b}-800.jpg 800w, ${b}-1280.jpg 1280w, ${b}.jpg 2400w`,mob:`${b}-m.jpg`,pos:FMT_AP_SVC_POS[k]||`50% 30%`,key:k,place:``,credit:``}}
 return null}
function fmtApLandmarkPhoto(key){let p=FMT_AP_PHOTO[key]||FMT_AP_PHOTO.tropic,v=typeof fmtVisaPlace===`function`?fmtVisaPlace(p.cc):null,b=`/img/visa/`+p.cc.toLowerCase();
 return{src:`${b}-800.jpg`,srcSet:`${b}-800.jpg 800w, ${b}.jpg 1280w`,place:v&&v.place||p.place,credit:v&&v.credit?fmtVisaCredit(v.credit):``}}
function fmtApServices(){return($f||[]).filter(s=>s&&s.module)}
function fmtApSvcWords(){let l=fmtApServices().map(s=>s.label);return l.length>2?l.slice(0,-1).join(`, `)+` and more`:l.join(` and `)}
var FMT_AP_MOD={flight:`Flight`,hotel:`Hotel`,bus:`Bus`,cab:`Cab`,holiday:`Holiday`,package:`Holiday`,cruise:`Cruise`,activity:`Activity`,insurance:`Insurance`,visa:`Visa`};
var FMT_AP_MOD_IC={flight:`plane`,hotel:`home`,bus:`ticket`,cab:`map`,holiday:`heart`,insurance:`shield`,visa:`ticket`};

// ---- home hero ------------------------------------------------------------------------------
// The template can arrive after the first render (a browser that last saw no template), so the
// approved hero is its own component: switching between the two never changes a component's hooks.
function FmtApHero(P){let t=useFmtAp();return t?(0,U.jsx)(FmtApHeroIn,{...P,t}):(0,U.jsx)(P.Base,P)}
function FmtApHeroIn(P){let t=P.t,Base=P.Base;
 let br=fmtBrandInfo().name,land=fmtLandNow(),ph=fmtApPhoto(fmtApPagePhoto()||((location.pathname===`/`||location.pathname===`/theme-preview`)&&FMT_AP_SVC.includes(`home`)?`home`:t.img)),home=location.pathname===`/`||location.pathname===`/theme-preview`;
 let H={
  d01:[null,`Book Flights, Hotels and More`,`Best travel options · Great prices · Easy booking on ${br}`],
  d04:[null,fmtH(x.Fragment,null,`Plan · Book · Travel with `,fmtH(`span`,{className:`ap-brandword`},br)),`${fmtApSvcWords()}`],
  d11:[`Explore · Book · Travel`,fmtH(x.Fragment,null,`Discover the World with `,fmtH(`span`,{className:`ap-brandword`},br)),`${fmtApSvcWords()}, all in one place`],
  d02:[null,`Plan · Book · Travel`,`${fmtApSvcWords()} on ${br}`]}[t.home]||[null,P.title,P.subtitle];
 let eyebrow=H[0],title=H[1],sub=H[2];
 if(land){eyebrow=null;title=land.h1;sub=land.lead}else if(!home){title=P.title;sub=P.subtitle}
 let inBand=t.home===`d01`||t.home===`d04`,search=fmtH(`div`,{className:`ap-search`},P.children,(t.home===`d04`||t.blend===`d04`)&&fmtH(FmtApTrending,{}));
 let slot=!!(ph&&ph.key)&&(t.home===`d11`||t.home===`d02`);
 // Our own photos sit in a right-hand slot faded into the brand colour (as in the owner's mockups), so the
 // heading stays clear; phones get the 4:3 crop behind the text.
 let img=ph&&fmtH(`img`,{className:`ap-hero-img`,src:ph.src,srcSet:ph.srcSet,sizes:t.home===`d01`?`(max-width: 1024px) 100vw, 40vw`:slot?`(max-width: 640px) 100vw, 48vw`:`100vw`,alt:``,"aria-hidden":`true`,loading:`eager`,fetchpriority:`high`,"data-photo":ph.key||void 0,style:ph.pos?{objectPosition:ph.pos}:void 0});
 let photo=ph&&ph.mob?fmtH(`picture`,{className:`ap-hero-pic`},fmtH(`source`,{media:`(max-width: 640px)`,srcSet:ph.mob}),img):img;
 let credit=null;
 return fmtH(`div`,{className:`ap-hero ap-hero--${t.home}${t.blend?` ap-hero--blend-${t.blend}`:``}${slot?` ap-hero--slot`:``}`,"data-testid":`ap-hero`},
  fmtH(`div`,{className:`ap-hero-band`},
   t.home!==`d01`&&photo,
   fmtH(`div`,{className:`ap-hero-copy`},eyebrow&&fmtH(`p`,{className:`ap-eyebrow`},eyebrow),fmtH(`h1`,null,title),sub&&fmtH(`p`,{className:`ap-sub`},sub),inBand&&search),
   t.home===`d01`&&fmtH(`div`,{className:`ap-hero-promo`},photo,fmtH(`div`,{className:`ap-hero-promo-t`},fmtH(`b`,null,`Plan your next getaway`),fmtH(`span`,null,`Flights · Hotels · Holidays at great prices`),fmtH(Mn,{to:`/packages`,className:`ap-btn ap-btn-cta`},`Explore Holidays`,fmtH(FmtApIc,{n:`arrow`,s:16})))),
   credit),
  !inBand&&search)}

function FmtApTrending(){let r=(typeof sm!==`undefined`?sm:[]).slice(0,5);if(!r.length)return null;
 return fmtH(`div`,{className:`ap-trending`},fmtH(`span`,null,`Trending:`),r.map(x1=>fmtH(Mn,{key:x1.from+x1.to,to:fmtFlightPath(x1)},`${x1.fromLabel} ↔ ${x1.toLabel}`)))}

// ---- home sections under the hero ----------------------------------------------------------
function FmtApHomeSections({coupons:coupons,packages:packages,routes:routes}){let t=useFmtAp();if(!t)return null;
 let offers=fmtH(FmtApOffers,{coupons:coupons||[],t:t}),dest=fmtH(FmtApDest,{packages:packages||[],routes:routes||[],t:t}),recent=fmtH(FmtApRecent,{routes:routes||[],t:t}),trust=fmtH(FmtApTrust,{}),app=fmtH(FmtApAppBand,{});
 let body={
  d01:[offers,fmtH(`div`,{className:`ap-row ap-row--dr`,key:`r`},dest,recent),trust],
  d04:[offers,fmtH(`div`,{className:`ap-row ap-row--rd`,key:`r`},recent,dest),trust],
  d11:t.blend===`d04`?[trust,offers,fmtH(`div`,{className:`ap-row ap-row--rd`,key:`r`},recent,dest),app]:[trust,dest,offers,app],
  d02:[trust,offers,dest,recent]}[t.home]||[offers,dest,recent,trust];
 return fmtH(`div`,{className:`ap-home ap-home--${t.home}`,"data-testid":`ap-home`},body.map((b,i)=>b&&fmtH(x.Fragment,{key:i},b)))}

function fmtApOfferLine(c){let mods=(c.applicable_modules||[]).map(m=>FMT_AP_MOD[m]).filter(Boolean),on=mods.length===1?`on ${mods[0]} bookings`:mods.length?`on ${mods.join(` & `)}`:`on any booking`;
 return{big:c.discount_type===`percentage`?`Flat ${+c.value}% OFF`:`Flat ${fmtApMoney(c.value)} OFF`,on,min:+c.min_booking_amount>0?`Bookings over ${fmtApMoney(c.min_booking_amount)}`:``,mod:(c.applicable_modules||[])[0]||``}}
function FmtApOffers({coupons:coupons,t:t}){let[copied,setCopied]=(0,x.useState)(``),list=coupons.slice(0,t.home===`d11`?3:4);if(!list.length)return null;
 let copy=c=>{try{navigator.clipboard?.writeText(c)}catch(_){}setCopied(c);setTimeout(()=>setCopied(``),1800)};
 let banner=t.home===`d11`;
 return fmtH(`section`,{className:`ap-sec ap-offers${banner?` is-banner`:``}`,"aria-labelledby":`ap-offers-h`,"data-testid":`ap-offers`},
  fmtH(`div`,{className:`ap-sec-head`},fmtH(`h2`,{id:`ap-offers-h`},banner?`Exclusive Deals & Offers`:fmtH(x.Fragment,null,`Offers for `,fmtH(`span`,null,`Your Next Trip`))),fmtH(Mn,{to:`/offers`,className:`ap-more`},`View All Offers`,fmtH(FmtApIc,{n:`arrow`,s:16}))),
  fmtH(`div`,{className:`ap-offer-row`},list.map((c,i)=>{let o=fmtApOfferLine(c),ph=banner?fmtApPhoto([`sunset`,`lake`,`tropic`][i%3]):null;
   return fmtH(`button`,{key:c.code,type:`button`,className:`ap-offer`,onClick:()=>copy(c.code),title:`Copy code ${c.code}`},
    ph&&fmtH(`img`,{className:`ap-offer-img`,src:ph.src,alt:``,"aria-hidden":`true`,loading:`lazy`,style:ph.pos?{objectPosition:ph.pos}:void 0}),
    !banner&&fmtH(`span`,{className:`ap-offer-ic`},fmtH(FmtApIc,{n:FMT_AP_MOD_IC[o.mod]||`percent`,s:26})),
    fmtH(`span`,{className:`ap-offer-t`},fmtH(`b`,null,o.big),fmtH(`small`,null,o.on),o.min&&fmtH(`small`,{className:`ap-offer-min`},o.min),fmtH(`span`,{className:`ap-code`},`Use code: `,fmtH(`code`,null,copied===c.code?`Copied ✓`:c.code))))})))}

var FMT_AP_DOM=/^(DEL|BOM|BLR|MAA|CCU|HYD|GOI|GOX|COK|AMD|PNQ|JAI|LKO|IXC|SXR|TRV|IXB|PAT|BBI|GAU|VNS|ATQ|IDR|NAG|IXZ|IXE|IXM|CJB|TRZ|VTZ|RPR|IXR|DED|IXJ|UDR|JDH|STV|BDQ|HBX|KUU)$/;
function FmtApDest({packages:packages,routes:routes,t:t}){
 let tabs=[[`popular`,`Popular`],[`domestic`,`Domestic`],[`international`,`International`]];packages.length&&tabs.push([`holidays`,`Holidays`]);
 let[tab,setTab]=(0,x.useState)(`popular`),cards;
 if(tab===`holidays`)cards=packages.slice(0,6).map(p=>({k:`p`+p.id,to:`/packages/${p.slug||p.id}`,img:(`card_photo` in p?p.card_photo:p.cover_image_url)||fmtLandmark(null,p.destination_city),title:p.destination_city||p.name,sub:p.name||``,price:+p.sell_price||0,word:`Holidays from`}));
 else{let r=routes.filter(x1=>tab===`popular`||(tab===`domestic`)===(FMT_AP_DOM.test(x1.from)&&FMT_AP_DOM.test(x1.to)));
  let seen={};r=r.filter(x1=>!seen[x1.to]&&(seen[x1.to]=1));
  cards=r.slice(0,t.home===`d11`?6:5).map(x1=>({k:x1.from+x1.to,to:fmtFlightPath(x1),img:fmtLandmark(x1.to,x1.toLabel),title:x1.toLabel,sub:`From ${x1.fromLabel} (${x1.from})`,word:`View fares`}))}
 return fmtH(`section`,{className:`ap-sec ap-dest`,"aria-labelledby":`ap-dest-h`,"data-testid":`ap-dest`},
  fmtH(`div`,{className:`ap-sec-head`},fmtH(`h2`,{id:`ap-dest-h`},{d04:`Get Inspired for Your Next Trip`,d11:`Plan Your Next Getaway`,d02:`Inspiration for Your Next Trip`}[t.home]||`Explore Top Destinations`),
   fmtH(`div`,{className:`ap-tabs`,role:`tablist`,"aria-label":`Destinations`},tabs.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,role:`tab`,"aria-selected":tab===k,className:tab===k?`is-on`:``,onClick:()=>setTab(k)},l)))),
  cards.length?fmtH(`div`,{className:`ap-dest-row`,style:{"--n":Math.max(4,cards.length)}},cards.map(c=>fmtH(Mn,{key:c.k,to:c.to,className:`ap-dest-card`},
   fmtH(`img`,{src:c.img,alt:``,loading:`lazy`}),
   fmtH(`span`,{className:`ap-dest-t`},fmtH(`b`,null,c.title),c.sub&&fmtH(`small`,null,c.sub),fmtH(`em`,null,c.price?`${c.word} ${fmtApMoney(c.price)}`:c.word)),
   fmtH(`span`,{className:`ap-go`,"aria-hidden":`true`},fmtH(FmtApIc,{n:`arrow`,s:16}))))):fmtH(`p`,{className:`ap-empty`},`No routes here yet.`))}

function FmtApRecent({routes:routes,t:t}){let nav=ht(),[list,setList]=(0,x.useState)(()=>fmtRecentAll().slice(0,3));
 let clear=()=>{try{localStorage.setItem(FMT_RECENT_KEY,`[]`)}catch(_){}setList([])};
 let rows=list.length?list.map(r=>{let l=fmtRecentLabel(r.svc,r.payload||{});return{k:r.title+r.at,svc:r.svc,title:l.title,sub:l.sub,go:()=>fmtRunSearch(r.svc,r.payload,nav)}})
  :routes.slice(0,3).map(x1=>({k:x1.from+x1.to,svc:`flight`,title:`${x1.from} → ${x1.to}`,sub:`${x1.fromLabel} to ${x1.toLabel}`,to:fmtFlightPath(x1)}));
 return fmtH(`section`,{className:`ap-sec ap-recent`,"aria-labelledby":`ap-recent-h`,"data-testid":`ap-recent`},
  fmtH(`div`,{className:`ap-sec-head`},fmtH(`h2`,{id:`ap-recent-h`},list.length?`Recent Searches`:`Popular Searches`),list.length?fmtH(`button`,{type:`button`,className:`ap-more`,onClick:clear},`Clear All`):null),
  fmtH(`ul`,{className:`ap-recent-list`},rows.map(r=>fmtH(`li`,{key:r.k},
   fmtH(`span`,{className:`ap-recent-ic`},fmtH(Hp,{module:r.svc,className:`h-5 w-5`})),
   fmtH(`span`,{className:`ap-recent-t`},fmtH(`b`,null,r.title),r.sub&&fmtH(`small`,null,r.sub)),
   r.to?fmtH(Mn,{to:r.to,className:`ap-btn ap-btn-ghost`},`Search`):fmtH(`button`,{type:`button`,className:`ap-btn ap-btn-ghost`,onClick:r.go},`Search Again`)))))}

function FmtApTrust(){let items=[[`coins`,`Best fares`,`Taxes included, no surprises`],[`lock`,`Easy & secure booking`,`UPI, cards and netbanking`],[`bolt`,`Instant confirmation`,`E-tickets in seconds`],[`headset`,`24x7 support`,`Call, chat and email`],[`phone`,`Manage bookings`,`Change or cancel online`]];
 return fmtH(`section`,{className:`ap-trust`,"aria-label":`Why book with us`,"data-testid":`ap-trust`},items.map(([i,a,b])=>fmtH(`div`,{key:a},fmtH(`span`,{className:`ap-trust-ic`},fmtH(FmtApIc,{n:i,s:24})),fmtH(`span`,null,fmtH(`b`,null,a),fmtH(`small`,null,b)))))}

// "Get the app" only with real store links (Admin settings or the partner's live app).
function FmtApAppBand(){let q=Pf(),[ps,setPs]=(0,x.useState)(null);
 (0,x.useEffect)(()=>{let live=!0;K.get(`/platform-settings/public`).then(r=>live&&setPs(r.data?.data||null)).catch(()=>{});return()=>{live=!1}},[]);
 let w=q.data||{},app=w.mobile_app||{},al=(ps&&ps.app_links)||{},play=app.play_store_url||al.play_store_url,ios=app.app_store_url||al.app_store_url;
 if(!play&&!ios)return null;let br=fmtBrandInfo().name;
 return fmtH(`section`,{className:`ap-appband`,"data-testid":`ap-appband`},fmtH(`div`,null,fmtH(`h2`,null,`Take ${br} wherever you go`),fmtH(`p`,null,`Book flights, hotels, holidays and more on the app. Manage and track your trips on the go.`)),
  fmtH(`div`,{className:`ap-stores`},play&&fmtH(`a`,{href:play,target:`_blank`,rel:`noreferrer`,className:`ap-store`},`Get it on Google Play`),ios&&fmtH(`a`,{href:ios,target:`_blank`,rel:`noreferrer`,className:`ap-store`},`Download on the App Store`)))}

// ---- phones: bottom bar on public pages (D07) ----------------------------------------------
var FMT_AP_TAB_PAGES=/^\/(?:|offers|packages|flights|hotels|buses|cabs|visa|insurance|activities|cruises|contact-us|my-bookings|login|register|theme-preview)$/;
function FmtApTabBar(){let loc=ft(),u=Xs(e=>e.auth.user);let p=loc.pathname.replace(/\/+$/,``)||`/`;
 let on=FMT_AP_TAB_PAGES.test(p)&&!(u&&![`customer`].includes(u.role));
 (0,x.useEffect)(()=>{document.documentElement.classList.toggle(`ap-tabbar-on`,on)},[on]);
 if(!on)return null;
 let tabs=[[`/`,`home`,`Home`],[`/my-bookings`,`ticket`,`My Trips`],[`/offers`,`percent`,`Offers`],[`/contact-us`,`headset`,`Support`],[u?`/my-account`:`/login`,`user`,`Account`]];
 return fmtH(`nav`,{className:`ap-tabbar`,"aria-label":`Main`,"data-testid":`ap-tabbar`},tabs.map(([to,i,l])=>fmtH(Mn,{key:l,to:to,className:`ap-tab${p===to?` is-on`:``}`},fmtH(FmtApIc,{n:i,s:22}),fmtH(`span`,null,l))))}

// ---- B2B: agent and partner dashboard top (D10) ---------------------------------------------
var FMT_AP_B2B=[`agent`,`sub_agent`,`partner_admin`,`staff_user`];
function FmtApAgentTop(){let t=useFmtAp(),u=Xs(e=>e.auth.user),nav=ht(),[w,setW]=(0,x.useState)(null),[bk,setBk]=(0,x.useState)(null),[mk,setMk]=(0,x.useState)(null),[cm,setCm]=(0,x.useState)(null);
 let b2b=u&&FMT_AP_B2B.includes(u.role);
 (0,x.useEffect)(()=>{if(!t||!b2b)return;let live=!0;
  K.get(`/wallet`).then(r=>live&&setW(r.data?.data||{})).catch(()=>live&&setW({}));
  K.get(`/my-bookings`,{params:{per_page:5}}).then(r=>live&&setBk((r.data?.data)||[])).catch(()=>live&&setBk([]));
  K.get(`/markup-rules`,{params:{per_page:50}}).then(r=>live&&setMk(r.data?.data||[])).catch(()=>live&&setMk([]));
  K.get(`/commission-rules`,{params:{per_page:50}}).then(r=>live&&setCm(r.data?.data||[])).catch(()=>live&&setCm([]));
  return()=>{live=!1}},[t&&t.id,b2b]);
 if(!t||!b2b)return null;
 let first=String(u.name||``).split(` `)[0],lim=+(w&&w.credit_limit)||0,used=+(w&&w.credit_used)||0,pct=lim?Math.min(100,Math.round((lim-used)/lim*100)):0;
 let rate=l=>{let p=(l||[]).map(r=>+(r.value??r.percentage??r.amount??0)).filter(n=>n>0);return p.length?`Up to ${Math.max(...p)}${(l[0].type||l[0].value_type||``).includes(`flat`)?``:`%`}`:null};
 let qa=[[`/flights`,`plane`,`New Booking`],[`/my-bookings`,`ticket`,`Reprint Ticket`],[`/my-bookings`,`x`,`Cancel Booking`],[`/my-bookings`,`refresh`,`Refund Status`],[`/my-bookings`,`download`,`Download Invoice`],[`/tenants`,`users`,`Sub-Agents`]];
 return fmtH(`section`,{className:`ap-b2b`,"data-testid":`ap-agent-top`},
  fmtH(`div`,{className:`ap-b2b-hero`},fmtApPhoto(`lake`)&&fmtH(`img`,{className:`ap-hero-img`,src:fmtApPhoto(`lake`).src,alt:``,"aria-hidden":`true`}),
   fmtH(`div`,{className:`ap-b2b-hero-t`},fmtH(`p`,{className:`ap-eyebrow`},`Welcome, ${first}`),fmtH(`h2`,{className:`ap-b2b-h`},`Book & Manage Travel for Your Customers`),fmtH(`p`,null,`${fmtApSvcWords()} at your agent fares`)),
   fmtH(`nav`,{className:`ap-b2b-svc`,"aria-label":`New booking`},fmtApServices().map(s=>fmtH(Mn,{key:s.to,to:s.to,className:`ap-b2b-svc-a`},fmtH(Hp,{module:s.module,className:`h-5 w-5`}),fmtH(`span`,null,s.label))))),
  fmtH(`div`,{className:`ap-kpis`},
   fmtH(`div`,{className:`ap-kpi`},fmtH(`span`,{className:`ap-kpi-ic is-blue`},fmtH(FmtApIc,{n:`wallet`,s:22})),fmtH(`span`,null,fmtH(`small`,null,`Wallet Balance`),fmtH(`b`,null,w?fmtApMoney(w.balance):`…`),fmtH(Mn,{to:`/wallet`,className:`ap-pill-ok`},`+ Add Money`))),
   fmtH(`div`,{className:`ap-kpi`},fmtH(`span`,{className:`ap-kpi-ic is-violet`},fmtH(FmtApIc,{n:`layers`,s:22})),fmtH(`span`,null,fmtH(`small`,null,`Credit Limit`),fmtH(`b`,null,w?(lim?fmtApMoney(lim):`Not set`):`…`),fmtH(`small`,null,lim?`Available: ${fmtApMoney(w.credit_available)}`:`Ask your account manager`)),lim?fmtH(`span`,{className:`ap-ring`,style:{"--p":pct},"aria-label":`${pct}% available`},`${pct}%`):null),
   fmtH(`div`,{className:`ap-kpi`},fmtH(`span`,{className:`ap-kpi-ic is-pink`},fmtH(FmtApIc,{n:`percent`,s:22})),fmtH(`span`,null,fmtH(`small`,null,`Your Markup`),fmtH(`b`,null,mk?rate(mk)||`Not set`:`…`),fmtH(Mn,{to:`/markup-rules`,className:`ap-link`},`Manage Markup →`))),
   fmtH(`div`,{className:`ap-kpi`},fmtH(`span`,{className:`ap-kpi-ic is-gold`},fmtH(FmtApIc,{n:`coins`,s:22})),fmtH(`span`,null,fmtH(`small`,null,`Your Commission`),fmtH(`b`,null,cm?rate(cm)||`Not set`:`…`),fmtH(Mn,{to:`/commission-rules`,className:`ap-link`},`View Slab →`)))),
  fmtH(`div`,{className:`ap-b2b-row`},
   fmtH(`div`,{className:`ap-card ap-bk`},fmtH(`div`,{className:`ap-sec-head`},fmtH(`h2`,null,`Recent Bookings`),fmtH(Mn,{to:`/my-bookings`,className:`ap-more`},`View All`,fmtH(FmtApIc,{n:`arrow`,s:16}))),
    bk&&bk.length?fmtH(`div`,{className:`ap-table-w`},fmtH(`table`,{className:`ap-table`},fmtH(`thead`,null,fmtH(`tr`,null,[`Booking ID`,`Service`,`Trip`,`Amount`,`Status`].map(h=>fmtH(`th`,{key:h},h)))),
     fmtH(`tbody`,null,bk.slice(0,5).map(b=>fmtH(`tr`,{key:b.id||b.uuid},fmtH(`td`,null,fmtH(Mn,{to:`/my-bookings`},b.booking_reference||b.reference||`#${b.id}`)),fmtH(`td`,null,FMT_AP_MOD[b.module]||b.module||``),fmtH(`td`,null,b.summary||b.title||b.description||``),fmtH(`td`,null,fmtApMoney(b.total_amount??b.amount)),fmtH(`td`,null,fmtH(`span`,{className:`ap-status is-${String(b.status||``).toLowerCase()}`},String(b.status||``).replace(/_/g,` `))))))))
    :fmtH(`p`,{className:`ap-empty`},bk?`No bookings yet. Start one from New Booking.`:`Loading…`)),
   fmtH(`div`,{className:`ap-card ap-qa`},fmtH(`h2`,null,`Quick Actions`),fmtH(`div`,{className:`ap-qa-grid`},qa.filter(a=>a[0]!==`/tenants`||[`agent`,`partner_admin`].includes(u.role)).map(([to,i,l])=>fmtH(Mn,{key:l,to:to,className:`ap-qa-a`},fmtH(`span`,null,fmtH(FmtApIc,{n:i,s:22})),l))))))}


// ---- footer brand ---------------------------------------------------------------------------
// The wordmark in its own colours: the white-and-pink logo (logo-light.png, transparent) on a
// dark footer, the navy-and-pink one on a light footer. FyndMyTrip's own site also names the
// company behind it; partner sites under their own brand do not.
var FMT_AP_OWNER={name:`Afynd`,url:`https://www.afynd.com`},FMT_AP_MAKER={name:`FyndTech`,url:`https://fyndtech.com`};
function fmtApOwn(){return fmtBrandInfo().name===`FyndMyTrip`}
// The TM is part of the logo files themselves (brand/add_trademark.py), so it keeps one size relative to the logo.
function FmtApFootLogo(){let t=useFmtAp(),dark=t&&(t.footer===`dark`||t.footer===`navy`);
 return fmtH(`span`,{className:`ap-foot-mark`},fmtH(`img`,{src:dark?`/logo-light.png`:`/logo.png`,alt:`FyndMyTrip`,className:`h-7 w-auto ap-foot-logo`}))}
// Bottom row: copyright, then the company line (FyndMyTrip's own site only).
function FmtApCopyright(){let own=fmtApOwn(),a=o=>fmtH(`a`,{href:o.url,target:`_blank`,rel:`noopener`},o.name);
 return fmtH(`div`,{className:`ap-copy`},fmtH(`span`,{},`© `,new Date().getFullYear(),` ${fmtBN()}`,own?`™`:``,`. All rights reserved.`),
  own&&fmtH(`span`,{className:`ap-madeby`,"data-testid":`ap-madeby`},fmtH(`span`,{},`A brand of `,a(FMT_AP_OWNER)),fmtH(`span`,{},`A product of `,a(FMT_AP_MAKER))))}


// ---- join: one card for travellers, one for travel agents ---------------------------------
function FmtApJoin(){let br=fmtBN(),li=x1=>fmtH(`li`,{key:x1},fmtH(FmtApIc,{n:`check`,s:16}),x1);
 return fmtH(`section`,{className:`ap-join`,"data-testid":`ap-join`},
  fmtH(`div`,{className:`ap-join-card`},
   fmtH(`span`,{className:`ap-join-tag`},`For travellers`),
   fmtH(`h2`,null,`New to ${br}? Create a free account`),
   fmtH(`ul`,null,[`Book flights, hotels, buses, holidays and more in one place`,`Track, change or cancel your bookings online`,`Pay by card, UPI, netbanking or wallet`].map(li)),
   fmtH(`div`,{className:`ap-join-cta`},fmtH(Mn,{to:`/register`,className:`ap-btn ap-btn-cta`},`Create free account`),fmtH(Mn,{to:`/login`,className:`ap-btn ap-btn-ghost`},`Log in`))),
  fmtH(`div`,{className:`ap-join-card is-partner`},
   fmtH(`span`,{className:`ap-join-tag`},`For travel agents`),
   fmtH(`h2`,null,`Grow your travel business with ${br}`),
   fmtH(`ul`,null,[`Agent fares on flights, hotels, buses and holidays`,`Wallet-based bookings, statements and credit limits`,`Sub-agents and your own branded booking site`].map(li)),
   fmtH(`div`,{className:`ap-join-cta`},fmtH(Mn,{to:`/register?type=agent`,"data-testid":`home-agent-signup`,className:`ap-btn ap-btn-cta`},`Create partner account`),fmtH(Mn,{to:`/login`,className:`ap-btn ap-btn-ghost`},`Partner log in`))))}

// ---- type-ahead search box: suggestions from what is in the system, after 2 letters ---------
// The page's own as-you-type filtering stays; this adds a pick list under the box. The list is
// always rendered (hidden when empty): fmtH drops empty children, and a changing child count
// would remount the input and lose the caret.
function FmtApTypeahead({value:value,onChange:onChange,items:items,placeholder:placeholder,testid:testid,min:min,label:label}){
 let[open,setOpen]=(0,x.useState)(!1),[hi,setHi]=(0,x.useState)(0),q=String(value||``).trim().toLowerCase(),n=min||2;
 let list=q.length<n?[]:items.filter(i=>i.label.toLowerCase().includes(q)&&i.label.toLowerCase()!==q)
  .sort((a,b)=>(b.label.toLowerCase().startsWith(q)?1:0)-(a.label.toLowerCase().startsWith(q)?1:0)||a.label.localeCompare(b.label)).slice(0,8);
 let pick=i=>{onChange(i.label);setOpen(!1)};
 let key=e=>{if(!list.length)return;if(e.key===`ArrowDown`){e.preventDefault();setHi(h=>(h+1)%list.length);setOpen(!0)}
  else if(e.key===`ArrowUp`){e.preventDefault();setHi(h=>(h-1+list.length)%list.length)}
  else if(e.key===`Enter`&&open){e.preventDefault();pick(list[hi]||list[0])}else if(e.key===`Escape`)setOpen(!1)};
 return fmtH(`div`,{className:`ap-ta`,"data-testid":testid},
  fmtH(`input`,{type:`search`,placeholder,value,autoComplete:`off`,role:`combobox`,"aria-label":label||placeholder,"aria-expanded":open&&list.length>0,"aria-autocomplete":`list`,
   onChange:e=>{onChange(e.target.value);setOpen(!0);setHi(0)},onFocus:()=>setOpen(!0),onBlur:()=>setTimeout(()=>setOpen(!1),150),onKeyDown:key,className:`ap-ta-in`}),
  fmtH(`ul`,{className:`ap-ta-list`,role:`listbox`,hidden:!(open&&list.length>0)},list.map((i,k)=>fmtH(`li`,{key:i.label,role:`option`,"aria-selected":k===hi,className:k===hi?`is-hi`:``,
   onMouseDown:e=>{e.preventDefault();pick(i)},onMouseEnter:()=>setHi(k)},
   i.cc?fmtH(FmtFlag,{cc:i.cc}):null,fmtH(`span`,{className:`ap-ta-l`},i.label),i.sub&&fmtH(`small`,null,i.sub)))))}
function fmtApVisaItems(){let seen={};return(typeof FMT_VISA_PLACES!==`undefined`?FMT_VISA_PLACES:[]).map(p=>({label:p.short.replace(/ \(.*/,``),cc:p.cc,sub:p.region||``})).filter(i=>!seen[i.label]&&(seen[i.label]=1))}
// Countries that match the search but have no visa listed yet: same tile, our service charge shown.
function FmtApVisaMore({q:q,have:have}){let t=String(q||``).trim().toLowerCase();if(t.length<2||typeof FMT_VISA_PLACES===`undefined`)return null;
 let got=new Set((have||[]).map(v=>String(v.destination_country||``).toUpperCase()));
 let rows=FMT_VISA_PLACES.filter(p=>!got.has(p.cc)&&(p.name.toLowerCase().includes(t)||p.short.toLowerCase().includes(t)));
 if(!rows.length)return null;
 return fmtH(`section`,{className:`ap-visa-more`,"data-testid":`ap-visa-more`},fmtH(`h2`,null,(have||[]).length?`More countries we help with`:`Countries we help with`),
  fmtH(`div`,{className:`fsp-vt-grid`},rows.slice(0,12).map(r=>fmtH(FmtVisaTile,{key:r.cc,r}))))}
// Holiday search: destinations and packages in the system, suggested as you type.
var FMT_AP_HOL_ITEMS=null,fmtApHolP=null;
function useFmtApHolItems(){let[v,setV]=(0,x.useState)(FMT_AP_HOL_ITEMS||[]);
 (0,x.useEffect)(()=>{if(FMT_AP_HOL_ITEMS)return;fmtApHolP=fmtApHolP||K.get(`/packages/destinations`).then(r=>{let seen={},out=[];
  (r.data?.data||[]).forEach(d=>{let t=String(d.title||d.key||``).trim();if(t&&!seen[t.toLowerCase()]){seen[t.toLowerCase()]=1;out.push({label:t,sub:d.packages?`${d.packages} package${d.packages>1?`s`:``}`:(d.scope===`international`?`International`:`India`)})}});
  return FMT_AP_HOL_ITEMS=out}).catch(()=>[]);let ok=!0;fmtApHolP.then(o=>ok&&setV(o));return()=>{ok=!1}},[]);return v}
function FmtApHolSearch({value:value,onChange:onChange}){let items=useFmtApHolItems();
 return fmtH(FmtApTypeahead,{placeholder:`Search destination, city or package`,value,onChange,items,testid:`holiday-typeahead`,label:`Search holidays`})}

// ---- footer: "Follow us" with clear brand icons, under the logo ------------------------------
// Links come from Platform settings > Social links (public settings); a network with no link is left out.
var FMT_AP_SOCIAL=[[`facebook`,`Facebook`,`M14 8h3V4h-3c-2.8 0-4 1.8-4 4.2V10H7v4h3v8h4v-8h3l1-4h-4V8.6c0-.4.3-.6.6-.6Z`],
 [`instagram`,`Instagram`,`M7.5 2h9A5.5 5.5 0 0 1 22 7.5v9a5.5 5.5 0 0 1-5.5 5.5h-9A5.5 5.5 0 0 1 2 16.5v-9A5.5 5.5 0 0 1 7.5 2Zm0 2A3.5 3.5 0 0 0 4 7.5v9A3.5 3.5 0 0 0 7.5 20h9a3.5 3.5 0 0 0 3.5-3.5v-9A3.5 3.5 0 0 0 16.5 4h-9ZM12 7a5 5 0 1 1 0 10 5 5 0 0 1 0-10Zm0 2a3 3 0 1 0 0 6 3 3 0 0 0 0-6Zm5.25-3.5a1.25 1.25 0 1 1 0 2.5 1.25 1.25 0 0 1 0-2.5Z`],
 [`twitter`,`X (Twitter)`,`M17.75 3h3.07l-6.7 7.66L22 21h-6.18l-4.84-6.33L5.44 21H2.37l7.17-8.2L2 3h6.34l4.37 5.78L17.75 3Zm-1.08 16.2h1.7L7.4 4.73H5.58l11.09 14.47Z`],
 [`linkedin`,`LinkedIn`,`M4.98 3.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5ZM3 9h4v12H3V9Zm6 0h3.8v1.7h.1c.5-1 1.8-2 3.8-2 4 0 4.8 2.6 4.8 6V21h-4v-5.6c0-1.3 0-3-1.9-3s-2.2 1.5-2.2 2.9V21H9V9Z`],
 [`youtube`,`YouTube`,`M23 7.2a3 3 0 0 0-2.1-2.1C19 4.6 12 4.6 12 4.6s-7 0-8.9.5A3 3 0 0 0 1 7.2 31 31 0 0 0 .5 12 31 31 0 0 0 1 16.8a3 3 0 0 0 2.1 2.1c1.9.5 8.9.5 8.9.5s7 0 8.9-.5a3 3 0 0 0 2.1-2.1 31 31 0 0 0 .5-4.8 31 31 0 0 0-.5-4.8ZM9.8 15.1V8.9l5.8 3.1-5.8 3.1Z`]];
function FmtApSocial({links:links}){let l=links||{},on=FMT_AP_SOCIAL.filter(s=>l[s[0]]);if(!on.length)return null;
 return fmtH(`div`,{className:`ap-social`,"data-testid":`ap-social`},fmtH(`span`,{className:`ap-social-h`},`Follow us`),
  fmtH(`div`,{className:`ap-social-row`},on.map(([k,label,d])=>fmtH(`a`,{key:k,href:l[k],target:`_blank`,rel:`noopener noreferrer`,title:label,"aria-label":`${label} (opens in a new tab)`,className:`ap-social-a is-${k}`},
   fmtH(`svg`,{viewBox:`0 0 24 24`,width:18,height:18,fill:`currentColor`,"aria-hidden":`true`,fillRule:`evenodd`},fmtH(`path`,{d}))))))}

// ---- portal menu icons: one set of line icons (like the service tabs) instead of mixed emoji ----
// Each shape is a list of SVG path strings on a 24x24 grid, drawn with the text colour.
var FMT_AP_ICO={
 grid:[`M4 4h7v7H4z`,`M13 4h7v7h-7z`,`M4 13h7v7H4z`,`M13 13h7v7h-7z`],
 wallet:[`M4 7h15a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a2 2 0 0 1 2-2h11v3`,`M16 13.5h.01`],
 building:[`M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16`,`M15 9h4a1 1 0 0 1 1 1v11`,`M3 21h18`,`M8 8h3M8 12h3M8 16h3`],
 sparkle:[`M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z`,`M19 16l.7 1.8 1.8.7-1.8.7-.7 1.8-.7-1.8-1.8-.7 1.8-.7z`],
 layers:[`M12 3l9 5-9 5-9-5z`,`M3 13l9 5 9-5`],
 chart:[`M4 20V10`,`M10 20V4`,`M16 20v-7`,`M3 20h18`],
 inbox:[`M3 13l3-8h12l3 8v6a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z`,`M3 13h5l1 2h6l1-2h5`],
 users:[`M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z`,`M2.5 20a6.5 6.5 0 0 1 13 0`,`M16 4.5a3.5 3.5 0 0 1 0 6.5`,`M18 14.5a6.5 6.5 0 0 1 3.5 5.5`],
 palette:[`M12 3a9 9 0 1 0 0 18c1 0 1.5-.7 1.5-1.5 0-.9-.7-1.2-.7-2s.6-1.5 1.5-1.5H17a4 4 0 0 0 4-4c0-4.4-4-8-9-8z`,`M7.5 11.5h.01M10 7.5h.01M15 7.5h.01`],
 phone:[`M7 3h10a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z`,`M11 18h2`],
 doc:[`M14 3H7a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V7z`,`M14 3v4h4`,`M9 12h6M9 16h6`],
 idcard:[`M3 6h18v12H3z`,`M8.5 12.5a2 2 0 1 0 0-4 2 2 0 0 0 0 4z`,`M5.5 16a3 3 0 0 1 6 0`,`M14 10h4M14 14h3`],
 star:[`M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.3-4.1 5.9-.9z`],
 mail:[`M3 6h18v12H3z`,`M3 7l9 6 9-6`],
 gift:[`M3 9h18v4H3z`,`M5 13v8h14v-8`,`M12 9v12`,`M12 9S11 4 8.5 4a2 2 0 0 0 0 4H12`,`M12 9s1-5 3.5-5a2 2 0 0 1 0 4H12`],
 passport:[`M6 3h11a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H6z`,`M12 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6z`,`M9 17h6`],
 calc:[`M6 3h12a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z`,`M8 7h8v3H8z`,`M8 14h.01M12 14h.01M16 14h.01M8 17.5h.01M12 17.5h.01M16 17.5h.01`],
 bank:[`M3 10l9-6 9 6`,`M5 10v8M10 10v8M14 10v8M19 10v8`,`M3 21h18`],
 card:[`M3 6h18v12H3z`,`M3 10h18`,`M7 15h4`],
 hotel:[`M3 21V8l6-4v17`,`M9 21V10h12v11`,`M3 21h18`,`M13 14h4M13 17h4`],
 ticket:[`M4 7h16v3a2 2 0 0 0 0 4v3H4v-3a2 2 0 0 0 0-4z`,`M14 7v10`],
 gear:[`M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z`,`M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z`],
 rocket:[`M5 15c-1.5 1.3-2 5-2 5s3.7-.5 5-2c.7-.8.7-2.1-.1-2.9a2.1 2.1 0 0 0-2.9-.1z`,`M12 15l-3-3a22 22 0 0 1 2-4A12.9 12.9 0 0 1 22 2c0 2.7-.8 7.5-6 11a22.4 22.4 0 0 1-4 2z`,`M9 12H4s.6-3 2-4c1.6-1.1 5 0 5 0M12 15v5s3-.6 4-2c1.1-1.6 0-5 0-5`],
 shuffle:[`M16 3h5v5`,`M4 20L21 3`,`M21 16v5h-5`,`M15 15l6 6`,`M4 4l5 5`],
 rupee:[`M6 3h12M6 8h12M6 13l8.5 8M6 13h3a5 5 0 0 0 0-10`],
 lock:[`M5 11h14v10H5z`,`M8 11V7a4 4 0 1 1 8 0v4`],
 briefcase:[`M3 7h18v13H3z`,`M8 7V5a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2`,`M3 13h18`],
 link:[`M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7`,`M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7`],
 percent:[`M19 5L5 19`,`M6.5 9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z`,`M17.5 20a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z`],
 up:[`M3 17l6-6 4 4 8-8`,`M14 7h7v7`],
 down:[`M3 7l6 6 4-4 8 8`,`M14 17h7v-7`],
 globe:[`M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z`,`M3 12h18`,`M12 3a14 14 0 0 1 0 18 14 14 0 0 1 0-18z`],
 undo:[`M3 7v6h6`,`M3.5 13A9 9 0 1 0 6 6.3L3 9`],
 plug:[`M9 2v6M15 2v6`,`M6 8h12v3a6 6 0 0 1-12 0z`,`M12 17v5`],
 bell:[`M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9`,`M10.3 21a1.9 1.9 0 0 0 3.4 0`],
 map:[`M9 4L3 6v14l6-2 6 2 6-2V4l-6 2z`,`M9 4v14M15 6v14`],
 tag:[`M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z`,`M7.5 7.5h.01`],
 box:[`M21 8l-9-5-9 5v8l9 5 9-5z`,`M3 8l9 5 9-5`,`M12 13v8`],
 suitcase:[`M5 7h14a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1z`,`M9 7V4h6v3`,`M9 11v6M15 11v6`],
 heart:[`M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l1 1.1L12 21l7.8-7.5 1-1.1a5.5 5.5 0 0 0 0-7.8z`],
 receipt:[`M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2z`,`M9 8h6M9 12h6M9 16h4`],
 headset:[`M3 14v-2a9 9 0 0 1 18 0v2`,`M3 14h3v6H4a1 1 0 0 1-1-1zM21 14h-3v6h2a1 1 0 0 0 1-1z`],
 user:[`M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8z`,`M4 21a8 8 0 0 1 16 0`]};
var FMT_AP_NAV={'/dashboard':`grid`,'/wallet':`wallet`,'/tenants':`building`,'/ai-automation':`sparkle`,'/accounts':`layers`,'/analytics':`chart`,
 '/bookings-desk':`inbox`,'/group-desk':`users`,'/theme-studio':`palette`,'/mobile-app':`phone`,'/reports':`chart`,'/quotes':`doc`,'/id-cards':`idcard`,
 '/reviews-moderation':`star`,'/customer-journeys':`mail`,'/business-verification':`idcard`,'/loyalty-programme':`gift`,'/passport-uploads':`passport`,
 '/accounting':`calc`,'/offline-payments':`bank`,'/credit-management':`card`,'/group-bookings':`users`,'/hotel-group-bookings':`hotel`,'/support-tickets':`ticket`,
 '/platform-settings':`gear`,'/launch-readiness':`rocket`,'/admin-settings':`gear`,'/partner-gateways':`shuffle`,'/partner-finance':`rupee`,'/account-security':`lock`,
 '/offline-bookings':`doc`,'/corporate':`briefcase`,'/webhooks':`link`,'/my-account':`gift`,'/cashback-rules':`percent`,'/markup-rules':`up`,'/card-fees':`globe`,
 '/commission-rules':`down`,'/cancellation-policies':`undo`,'/payment-method-routes':`shuffle`,'/supplier-connections':`plug`,'/supplier-routing':`shuffle`,
 '/gateway-settings':`bell`,'/admin/holiday-packages':`map`,'/admin/holiday-enquiries':`mail`,'/holiday-pricing':`tag`,'/admin/visa-products':`doc`,
 '/admin/inventory':`box`,'/my-bookings':`suitcase`,'/my-travellers':`users`,'/wishlist':`heart`,'/my-reviews':`star`,'/my-payments':`receipt`,'/profile':`user`};
// Used with every template (classic included): the menu reads the same everywhere.
function FmtApNavIcon({to:to,icon:icon}){let k=FMT_AP_NAV[to],d=k&&FMT_AP_ICO[k];
 if(!d)return fmtH(`span`,{"aria-hidden":`true`},icon);
 return fmtH(`svg`,{className:`ap-nav-ico`,viewBox:`0 0 24 24`,width:18,height:18,fill:`none`,stroke:`currentColor`,strokeWidth:1.8,strokeLinecap:`round`,strokeLinejoin:`round`,"aria-hidden":`true`,"data-ico":k},d.map((p,i)=>fmtH(`path`,{key:i,d:p})))}
