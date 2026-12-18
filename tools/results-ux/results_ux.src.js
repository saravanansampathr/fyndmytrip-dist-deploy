/* fyndmytrip results UX layer (Dec 2026, after Saravanan said the results page "look like AI
   work", that the search card and the results "are merging" with a scrolling issue, and asked
   for buttons in the logo pink only). Once results show:
   - the big hero and search card fold away; a slim sticky bar shows the route, date and
     travellers with a "Modify search" button, so nothing overlaps while scrolling;
   - flight cards become one dense row (airline logo, times, duration and stops, fare, Book)
     with a quiet line of fare facts under it and a "Flight details" panel;
   - the filter rail scrolls on its own, and on phones the Filters button sits in a bottom bar. */
var FMT_AL_CODES={"indigo":`6E`,"air india express":`IX`,"air india":`AI`,"spicejet":`SG`,"akasa air":`QP`,"akasa":`QP`,"vistara":`UK`,"alliance air":`9I`,"star air":`S5`,"fly91":`IC`,"flybig":`S9`,"emirates":`EK`,"qatar airways":`QR`,"etihad airways":`EY`,"etihad":`EY`,"singapore airlines":`SQ`,"lufthansa":`LH`,"british airways":`BA`,"flydubai":`FZ`,"air arabia":`G9`,"thai airways":`TG`,"airasia":`AK`,"malaysia airlines":`MH`,"srilankan airlines":`UL`,"oman air":`WY`,"saudia":`SV`,"gulf air":`GF`,"kuwait airways":`KU`,"cathay pacific":`CX`,"air france":`AF`,"klm":`KL`,"turkish airlines":`TK`,"united airlines":`UA`,"american airlines":`AA`,"virgin atlantic":`VS`,"scoot":`TR`,"vietjet air":`VJ`,"jazeera airways":`J9`,"salam air":`OV`,"air canada":`AC`,"qantas":`QF`,"swiss":`LX`,"finnair":`AY`,"ethiopian airlines":`ET`,"kenya airways":`KQ`,"biman bangladesh airlines":`BG`,"us-bangla airlines":`BS`,"nepal airlines":`RA`,"druk air":`KB`};
var FMT_AL_REAL=new Set(Object.values(FMT_AL_CODES));
function fmtAlCode(name,fno){let n=String(name||``).toLowerCase().trim();if(FMT_AL_CODES[n])return FMT_AL_CODES[n];
 let m=String(fno||``).toUpperCase().match(/^([A-Z0-9]{2})[\s-]?\d/);return m&&FMT_AL_REAL.has(m[1])?m[1]:null}
function FmtAlLogo({name:name,fno:fno}){let code=fmtAlCode(name,fno),[bad,setBad]=(0,x.useState)(!1),
 ini=String(name||`?`).replace(/[^A-Za-z0-9 ]/g,` `).split(/\s+/).filter(Boolean).slice(0,2).map(w=>w[0]).join(``).toUpperCase()||`?`,
 tone=[...String(name||``)].reduce((a,c)=>a+c.charCodeAt(0),0)%4;
 return fmtH(`span`,{className:`frx-al frx-al--${tone}${code&&!bad?` has-img`:``}`,"aria-hidden":`true`},code&&!bad?fmtH(`img`,{src:`https://pics.avs.io/64/64/${code}.png`,alt:``,loading:`lazy`,width:32,height:32,onError:()=>setBad(!0)}):ini)}

function frxDate(d){let t=new Date(String(d||``).slice(0,10)+`T00:00:00`);return isNaN(t)?``:t.toLocaleDateString(`en-IN`,{weekday:`short`,day:`numeric`,month:`short`})}
function frxDayDiff(a,b){let x1=String(a||``).slice(0,10),x2=String(b||``).slice(0,10);if(!x1||!x2)return 0;return Math.round((new Date(x2+`T00:00:00`)-new Date(x1+`T00:00:00`))/864e5)||0}

// ---- slim sticky search bar once results show ---------------------------------
function FmtResBar({svc:svc,from:from,to:to,date:date,pax:pax,extra:extra,offers:offers}){
 let[names,setNames]=(0,x.useState)({}),[edit,setEdit]=(0,x.useState)(!1),key=`${svc}|${from}|${to}|${date}`;
 (0,x.useEffect)(()=>{let h=document.documentElement;h.classList.add(`fmt-res-mode`);return()=>{h.classList.remove(`fmt-res-mode`,`fmt-res-edit`)}},[]);
 // a new search starts at the top of the results, not halfway down the old list
 (0,x.useEffect)(()=>{setEdit(!1);window.scrollY>0&&window.scrollTo({top:0})},[key,offers]);
 (0,x.useEffect)(()=>{let h=document.documentElement;h.classList.toggle(`fmt-res-edit`,edit);h.classList.toggle(`ota-modify-open`,edit)},[edit]);
 (0,x.useEffect)(()=>{let f=()=>setEdit(!1);window.addEventListener(`fmt:searched`,f);return()=>window.removeEventListener(`fmt:searched`,f)},[]);
 (0,x.useEffect)(()=>{if(svc!==`flight`)return;let live=!0;Promise.all([from,to].map(c=>c?UY(String(c)).catch(()=>null):null)).then(([a,b])=>{live&&setNames({from:a?.city,to:b?.city})});return()=>{live=!1}},[svc,from,to]);
 let cityOf=(c,n)=>n?fmtH(x.Fragment,{},n,fmtH(`small`,{},c)):c;
 return fmtH(`div`,{className:`frx-bar`,"data-testid":`frx-bar`,role:`region`,"aria-label":`Your search`},
  fmtH(`div`,{className:`frx-bar-in`},
   fmtH(`div`,{className:`frx-bar-route`},fmtH(`strong`,{},cityOf(from,names.from)),fmtH(`span`,{className:`frx-bar-arrow`,"aria-hidden":`true`},`→`),fmtH(`strong`,{},cityOf(to,names.to))),
   fmtH(`div`,{className:`frx-bar-meta`},date&&fmtH(`span`,{},frxDate(date)),pax>0&&fmtH(`span`,{},`${pax} traveller${pax===1?``:`s`}`),extra&&fmtH(`span`,{},extra)),
   fmtH(`button`,{type:`button`,className:`frx-bar-btn`,"data-testid":`frx-modify`,"aria-expanded":edit,onClick:()=>{let n=!edit;setEdit(n);n&&window.scrollTo({top:0,behavior:`smooth`})}},edit?`Close`:`Modify search`)))}

// ---- flight result card ---------------------------------------------------------
function FmtFlightCard({offer:e,onBook:t,isBestPrice:n=!1,requestedOrigin:r,requestedDestination:i,showMarkup:a=!1}){
 let[o,s]=(0,x.useState)(!1),c=e.segments?.[0]||{},last=e.segments?.[e.segments.length-1]||c,{format:l}=Zf(),u=+e.seats_available<=3,
 d=!!r&&c.origin!==r,f=!!i&&last.destination!==i,plus=frxDayDiff(c.departure_at,last.arrival_at),agent=a&&e.net_amount!==void 0&&e.markup_amount!==void 0,
 cabin=e.cabin_class&&typeof pf<`u`&&pf[e.cabin_class];
 let facts=[e.is_refundable?fmtH(`span`,{key:`r`,className:`frx-ok`},`Refundable`):fmtH(`span`,{key:`r`},`Non-refundable`),
  +e.baggage_allowance_kg>0&&fmtH(`span`,{key:`b`},`${e.baggage_allowance_kg} kg check-in`),
  e.meal_included&&fmtH(`span`,{key:`m`},`Free meal`),
  cabin&&fmtH(`span`,{key:`c`},cabin),
  (d||f)&&fmtH(`span`,{key:`n`,className:`frx-warn`},`Nearby airport: ${[d&&c.origin,f&&last.destination].filter(Boolean).join(` / `)}`),
  u?fmtH(`span`,{key:`s`,className:`frx-hot`},`Only ${e.seats_available} seat${+e.seats_available===1?``:`s`} left`):+e.seats_available>0&&fmtH(`span`,{key:`s`},`${e.seats_available} seats left`)].filter(Boolean);
 return fmtH(`article`,{className:`frx-fc${n?` is-best`:``}`,"data-testid":`frx-flight-card`},
  fmtH(`div`,{className:`frx-fc-main`},
   fmtH(`div`,{className:`frx-fc-air`},fmtH(FmtAlLogo,{name:e.carrier_or_provider,fno:e.flight_number}),
    fmtH(`div`,{},fmtH(`b`,{},e.carrier_or_provider),fmtH(`small`,{},e.flight_number))),
   fmtH(`div`,{className:`frx-fc-trip`},
    fmtH(`div`,{className:`frx-fc-pt`},fmtH(`b`,{},tY(c.departure_at)),fmtH(`small`,{},c.origin)),
    fmtH(`div`,{className:`frx-fc-dur`},fmtH(`small`,{},eY(e.duration_minutes)),fmtH(`span`,{className:`frx-fc-line${+e.stops>0?` has-stop`:``}`,"aria-hidden":`true`}),
     fmtH(`small`,{className:+e.stops>0?`frx-stop`:`frx-ok`},nY(+e.stops||0),e.layover_city?` via ${e.layover_city}`:``)),
    fmtH(`div`,{className:`frx-fc-pt is-arr`},fmtH(`b`,{},tY(last.arrival_at),plus>0&&fmtH(`sup`,{title:`Arrives ${plus} day${plus===1?``:`s`} later`},`+${plus}`)),fmtH(`small`,{},last.destination))),
   fmtH(`div`,{className:`frx-fc-fare`},
    n&&fmtH(`span`,{className:`frx-low`},`Lowest fare`),
    agent&&fmtH(`small`,{className:`frx-net`},`Net `,l(e.net_amount),` + markup `,l(e.markup_amount)),
    fmtH(`b`,{className:`frx-price`},l(e.gross_amount)),
    fmtH(`small`,{},agent?`offer fare, per adult`:`per adult`),
    !agent&&fmtH(FxDealHint,{amount:e.gross_amount,module:`flight`})),
   fmtH(`div`,{className:`frx-fc-cta`},fmtH(J,{onClick:()=>t(e)},`Book`))),
  fmtH(`div`,{className:`frx-fc-foot`},
   fmtH(`div`,{className:`frx-fc-facts`},facts),
   fmtH(`button`,{type:`button`,className:`frx-link`,"aria-expanded":o,onClick:()=>s(v=>!v)},o?`Hide details`:`Flight details`)),
  o&&fmtH(`div`,{className:`frx-fc-more`},
   fmtH(`dl`,{},
    fmtH(`div`,{},fmtH(`dt`,{},`Flight`),fmtH(`dd`,{},e.flight_number||`—`)),
    fmtH(`div`,{},fmtH(`dt`,{},`Aircraft`),fmtH(`dd`,{},e.aircraft_type||`—`)),
    fmtH(`div`,{},fmtH(`dt`,{},`Fare type`),fmtH(`dd`,{},e.fare_basis||`—`)),
    fmtH(`div`,{},fmtH(`dt`,{},`Check-in bag`),fmtH(`dd`,{},+e.baggage_allowance_kg>0?`${e.baggage_allowance_kg} kg`:`Not included`)),
    fmtH(`div`,{},fmtH(`dt`,{},`Meal`),fmtH(`dd`,{},e.meal_included?`Included`:`Buy on board`)),
    fmtH(`div`,{},fmtH(`dt`,{},`Cancellation`),fmtH(`dd`,{},e.is_refundable?`Refundable (airline fee applies)`:`Non-refundable`)),
    e.layover_city&&fmtH(`div`,{},fmtH(`dt`,{},`Layover`),fmtH(`dd`,{},e.layover_city,+e.layover_minutes>0?` · ${eY(+e.layover_minutes)}`:``)),
    a&&fmtH(`div`,{},fmtH(`dt`,{},`Supplier`),fmtH(`dd`,{},e.supplier_code)),
    a&&e.net_amount!==void 0&&e.markup_amount!==void 0&&fmtH(x.Fragment,{},
     fmtH(`div`,{},fmtH(`dt`,{},`Net fare`),fmtH(`dd`,{},l(e.net_amount))),
     fmtH(`div`,{},fmtH(`dt`,{},`Markup`),fmtH(`dd`,{},l(e.markup_amount)))))))}
