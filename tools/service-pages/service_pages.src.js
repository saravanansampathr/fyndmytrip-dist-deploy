/* fyndmytrip service pages layer (one menu, phone stepper, a landing page
   per service, richer hotel/bus results and holiday detail). Spliced into the
   compiled portal bundle by patch_service_pages.py, LAST in build_portal.sh,
   so it can use fmtH (booking-ux), FmtServiceTabs/fmtRecentAll (ota-ui) and
   FMT_SEO. Bundle names used: U = jsx-runtime, x = React, ft = useLocation,
   Mn = Link, Hp = service icon ({module}).
   Patterns are taken from how the big OTAs lay out each service (see
   docs/service-pages.md); the design, copy and artwork are our own. Every
   colour comes from the brand CSS variables, so white-label sites keep theirs. */

// ---- which service a path belongs to -----------------------------------------
var FMT_SVC_BY_PATH=[[`/flights`,`flight`],[`/hotels`,`hotel`],[`/buses`,`bus`],[`/cabs`,`cab`],[`/packages`,`holiday`],[`/cruises`,`cruise`],[`/activities`,`activity`],[`/insurance`,`insurance`],[`/visa`,`visa`]];
function fmtSvcKey(p){p=p||location.pathname;for(let[a,k]of FMT_SVC_BY_PATH)if(p===a||p.startsWith(a+`/`))return k;return null}
var FMT_ART=`/img/art/`;
function fmtArtUrl(n){return FMT_ART+n+`.svg`}
// Artwork for a place or a package when it has no photo of its own.
function fmtArtFor(text,fallback){let t=String(text||``).toLowerCase(),m=[[/goa/,`goa`],[/kashmir|srinagar|gulmarg|ladakh/,`kashmir`],[/manali|shimla|munnar|ooty|darjeeling|hill|mountain/,`hills`],[/kerala|kochi|alleppey|backwater/,`kerala`],[/bali|ubud|indonesia/,`bali`],[/dubai|abu dhabi|\buae\b|emirates|desert|jaisalmer/,`dubai`],[/phuket|krabi|thailand|bangkok/,`phuket`],[/phu quoc|vietnam/,`phu-quoc`],[/singapore|sentosa/,`singapore`],[/maldives|andaman|beach|island|pondicherry/,`beach`],[/mumbai|delhi|bengaluru|chennai|hyderabad|kolkata|city|london|united kingdom|\buk\b|schengen|europe|jaipur|udaipur/,`city`]];
 for(let[r,n]of m)if(r.test(t))return fmtArtUrl(n);return fmtArtUrl(fallback||`beach`)}

// A photo that fails to load (a dead supplier or stock link) is replaced by
// our artwork for that place instead of an empty box. Registered on window in
// the capture phase so it runs before the older brand-tile fallback.
(function(){try{window.addEventListener(`error`,e=>{let t=e.target;if(!t||t.tagName!==`IMG`||t.dataset.fspArt)return;
 if(String(t.src).indexOf(FMT_ART)>=0)return;let k=fmtSvcKey()||`holiday`;t.dataset.fspArt=`1`;
 t.src=fmtArtFor((t.alt||``)+` `+(t.closest(`[data-place]`)?.getAttribute(`data-place`)||``),{hotel:`hotel`,bus:`bus`,cab:`cab`,cruise:`cruise`,activity:`activity`,insurance:`insurance`,visa:`visa`,flight:`flight`}[k]||`beach`);
 e.stopImmediatePropagation()},!0)}catch(_){}})();

// Search requests from any service tell the landing sections to step aside
// for the results.
(function(){try{if(window.__fmtSvcHooked)return;window.__fmtSvcHooked=!0;let S=XMLHttpRequest.prototype.send,O=XMLHttpRequest.prototype.open;
 XMLHttpRequest.prototype.open=function(m,u){this.__fmtS=[String(m).toUpperCase(),String(u)];return O.apply(this,arguments)};
 XMLHttpRequest.prototype.send=function(){try{let[m,u]=this.__fmtS||[];if(m===`POST`&&/\/(flights|hotels|bus|cabs|cruises|activities|insurance)\/search(\?|$)/.test(u)){window.__fmtSearchedAt=location.pathname;window.dispatchEvent(new CustomEvent(`fmt:searched`))}}catch(_){}return S.apply(this,arguments)}}catch(_){}})();

// ---- one menu ------------------------------------------------------------------
// While a page shows the big service tabs (home and every service page), the
// header's own row of service links is hidden: one menu, never two. Pages
// without the tabs (account, bookings, dashboards) keep the header menu.
function FmtOneMenu(){(0,x.useEffect)(()=>{let h=document.documentElement;h.classList.add(`fsp-one-menu`);return()=>h.classList.remove(`fsp-one-menu`)},[]);return null}

// ---- booking steps -------------------------------------------------------------
// Replaces the compiled stepper. Desktop: numbered steps with names. Phone:
// "Step 2 of 4", the step's name, what comes next and a segmented bar, so
// nothing overlaps on a narrow screen.
function FmtStepper({steps:steps,currentIndex:at}){let n=steps.length,cur=steps[Math.min(Math.max(at,0),n-1)]||{},next=steps[at+1];
 return fmtH(`div`,{className:`fsp-stp`,"data-testid":`fsp-stepper`},
  fmtH(`ol`,{className:`fsp-stp-list`,"aria-label":`Booking progress`},steps.map((s,i)=>{let st=i<at?`done`:i===at?`on`:`todo`;
   return fmtH(`li`,{key:s.key||i,className:`fsp-stp-i is-${st}`,"aria-current":st===`on`?`step`:void 0},
    fmtH(`span`,{className:`fsp-stp-n`,"aria-hidden":`true`},st===`done`?`✓`:i+1),fmtH(`span`,{className:`fsp-stp-l`},s.label),
    i<n-1&&fmtH(`span`,{className:`fsp-stp-bar`,"aria-hidden":`true`}))})),
  fmtH(`div`,{className:`fsp-stp-m`,"aria-hidden":`true`},
   fmtH(`div`,{className:`fsp-stp-mt`},fmtH(`span`,{className:`fsp-stp-mc`},`Step ${Math.min(at+1,n)} of ${n}`),next&&fmtH(`span`,{className:`fsp-stp-mn`},`Next: ${next.label}`)),
   fmtH(`strong`,{className:`fsp-stp-ml`},cur.label),
   fmtH(`div`,{className:`fsp-stp-seg`},steps.map((s,i)=>fmtH(`span`,{key:i,className:i<at?`is-done`:i===at?`is-on`:``})))))}

// ---- landing content per service ----------------------------------------------
var FMT_ROUTE=(f,t)=>`/flights/${f.toLowerCase()}-to-${t.toLowerCase()}-flights`;
var FMT_SVC_CFG={
 flight:{h1:`Book flights at the lowest fares`,lead:`Domestic and international flights from every major airline — compare live fares, pick seats and meals, and fly.`,
  usps:[`Fares include taxes`,`Seats & meals at checkout`,`Web check-in links`],
  sections:[
   {type:`tiles`,title:`Popular flight routes`,sub:`Tap a route to see today's fares.`,items:[[`Delhi`,`Mumbai`,`lm-mumbai`],[`Mumbai`,`Goa`,`lm-goa`],[`Chennai`,`Bengaluru`,`lm-bengaluru`],[`Delhi`,`Goa`,`lm-goa`],[`Delhi`,`Dubai`,`lm-dubai`],[`Chennai`,`Singapore`,`lm-singapore`],[`Delhi`,`Bangkok`,`lm-bangkok`],[`Mumbai`,`London`,`lm-london`]].map(([a,b,art])=>({title:`${a} → ${b}`,sub:`${a} to ${b} flights`,art,to:FMT_ROUTE(a,b)}))},
   {type:`features`,title:`Everything you need for a flight`,items:[[`🎓`,`Special fares`,`Student, senior citizen and armed forces fares with extra baggage or lower prices.`],[`🛫`,`Nearby airports`,`Include airports close by (BOM ⇄ PNQ, GOI ⇄ GOX) to find cheaper options.`],[`💺`,`Seats, meals & bags`,`Choose your seat, pre-book a meal and add baggage before you pay.`],[`📅`,`Fare calendar`,`Results show the cheapest fare for the days around your date.`],[`🧾`,`Manage your trip`,`Web check-in links, date-change requests and a live refund tracker in My Trips.`],[`👨‍👩‍👧`,`Saved travellers`,`Store family and frequent co-travellers once, fill every booking in one tap.`]]},
   {type:`steps`,title:`Book in four steps`,items:[[`Search`,`From, to, date and travellers.`],[`Pick a fare`,`Sort by cheapest, fastest or earliest.`],[`Add details`,`Travellers, seats, meals and baggage.`],[`Pay & fly`,`E-ticket on email and WhatsApp in seconds.`]]},
   {type:`faq`,title:`Flight booking questions`,items:[[`Do fares include taxes?`,`Yes. The price on the results page includes airline taxes and fees; you pay exactly what you see.`],[`Can I cancel or change my flight?`,`Open the booking in My Trips. Refundable fares can be cancelled there and the refund tracker shows each step. Date changes go to our team as a change request.`],[`When do I get my ticket?`,`Right after payment — on screen, by email and on WhatsApp if you opted in.`],[`How do I web check-in?`,`Every flight in My Trips has a direct link to the airline's web check-in page.`]]}]},
 hotel:{h1:`Hotels, resorts & homestays`,lead:`From budget rooms to beach resorts — compare room types and meal plans, filter free cancellation, and book instantly.`,
  usps:[`Free cancellation filter`,`Meal plans compared`,`Instant voucher`],
  sections:[
   {type:`tiles`,title:`Top destinations`,sub:`Handpicked stays in India's favourite cities and getaways.`,items:[[`Goa`,`lm-goa`],[`Jaipur`,`lm-jaipur`],[`Mumbai`,`lm-mumbai`],[`Delhi`,`lm-delhi`],[`Kochi`,`lm-kochi`],[`Bengaluru`,`lm-bengaluru`],[`Manali`,`hills`],[`Dubai`,`lm-dubai`]].map(([c,art])=>({title:c,sub:`Hotels in ${c}`,art,to:`/hotels/hotels-in-${c.toLowerCase()}`}))},
   {type:`live`},
   {type:`features`,title:`Why book hotels with us`,items:[[`🛏️`,`Every room type`,`Standard, deluxe and suites side by side, with the meal plan for each.`],[`🍳`,`Meal plans`,`Room only, breakfast, or breakfast & dinner — filter for what you want.`],[`↩️`,`Free cancellation`,`Show only rooms you can cancel without a charge.`],[`⭐`,`Star ratings`,`Filter 2 to 5 stars and sort by price.`],[`👥`,`Group stays`,`Booking 5+ rooms? Ask for a group rate from the hotel group desk.`],[`👛`,`Pay your way`,`UPI, cards, net banking, or your wallet balance.`]]},
   {type:`faq`,title:`Hotel booking questions`,items:[[`Is the price per night or for the whole stay?`,`Results show the total for your dates and the per-night price below it, taxes included.`],[`When do I get the hotel voucher?`,`Immediately after payment, on screen and by email. Show it at check-in with a photo ID.`],[`Can I cancel?`,`Rooms marked "Free cancellation" can be cancelled from My Trips for a full refund within the policy.`]]}]},
 bus:{h1:`Bus tickets, choose your seat`,lead:`AC sleepers, Volvo multi-axles and seaters from trusted operators — see the seat layout, boarding points and cancellation terms before you pay.`,
  usps:[`Live seat layout`,`Boarding points & times`,`Ladies seats marked`],
  sections:[
   {type:`tiles`,title:`Popular bus routes`,sub:`Overnight sleepers and day buses on India's busiest routes.`,items:[[`Chennai`,`Bengaluru`],[`Bengaluru`,`Hyderabad`],[`Mumbai`,`Pune`],[`Delhi`,`Manali`],[`Delhi`,`Jaipur`],[`Chennai`,`Madurai`],[`Coimbatore`,`Chennai`],[`Ahmedabad`,`Mumbai`]].map(([a,b])=>({title:`${a} → ${b}`,sub:`${a} to ${b} buses`,art:{Manali:`hills`}[b]||`lm-city`,to:`/buses/${a.toLowerCase()}-to-${b.toLowerCase()}-bus-tickets`}))},
   {type:`compare`,title:`Pick your bus type`,cols:[`Bus type`,`Best for`,`What to expect`],rows:[[`AC Sleeper`,`Overnight journeys`,`Lie-flat berths, blanket, reading light`],[`Volvo / multi-axle AC`,`Long day trips`,`Smooth ride, push-back seats, more legroom`],[`AC Seater`,`Short hops, budget`,`Reclining seats, air conditioning`],[`Non-AC Sleeper`,`Lowest fares overnight`,`Berths with windows that open`]]},
   {type:`features`,title:`Bus booking made simple`,items:[[`💺`,`Choose your seat`,`See the full layout, upper and lower deck, and pick window or aisle.`],[`📍`,`Boarding & dropping`,`Every pickup and drop point with its time, before you book.`],[`👩`,`Ladies seats`,`Seats reserved for women are marked on the layout.`],[`↩️`,`Clear cancellation`,`Each bus shows its cancellation charges up front.`],[`🎫`,`M-ticket`,`Show the ticket on your phone — no print-out needed.`],[`🔎`,`Smart filters`,`AC, sleeper, departure time, operator and boarding point.`]]},
   {type:`faq`,title:`Bus booking questions`,items:[[`Do I need a printed ticket?`,`No. The e-ticket on your phone or the SMS/WhatsApp message is enough for most operators.`],[`Can I change my boarding point?`,`Pick it while booking; to change it later, cancel and rebook, or contact support.`],[`How do refunds work?`,`Cancel from My Trips. The refund follows the operator's charges shown on the bus card.`]]}]},
 cab:{h1:`Cabs for every trip`,lead:`Airport transfers, outstation one-way and round trips, and hourly rentals with upfront prices and verified drivers.`,
  usps:[`Upfront pricing`,`Included kilometres shown`,`Sedan, SUV & more`],
  sections:[
   {type:`cards`,title:`Choose a trip type`,items:[[`✈️`,`Airport transfer`,`Fixed price to or from the airport; the driver waits for delayed flights.`],[`🛣️`,`Outstation one-way`,`Pay only for one side — no return fare for a drop.`],[`🔁`,`Outstation round trip`,`Keep the cab for the whole trip, driver allowance included.`],[`⏱️`,`Hourly rental`,`8 hrs / 80 km packages for city errands and meetings.`]]},
   {type:`compare`,title:`Which car is right?`,cols:[`Car`,`Seats`,`Good for`],rows:[[`Hatchback`,`4`,`City rides, light luggage`],[`Sedan`,`4`,`Airport runs, business travel`],[`SUV`,`6–7`,`Families, outstation trips`],[`Tempo Traveller`,`12+`,`Groups and pilgrimages`]]},
   {type:`features`,title:`Ride with confidence`,items:[[`💰`,`No surprises`,`Fare, included km and extra-km rate shown before you pay.`],[`🧑‍✈️`,`Verified drivers`,`Licensed, background-checked drivers from our partners.`],[`📲`,`Driver details`,`Name, car and number shared before pickup.`]]},
   {type:`faq`,title:`Cab questions`,items:[[`Are tolls and parking included?`,`The cab card says what is included; tolls, parking and state permits are usually paid on the trip.`],[`What if I travel more kilometres?`,`Extra kilometres are charged at the rate shown on the cab card.`]]}]},
 holiday:{h1:`Holiday packages`,lead:`Hand-crafted trips with hotels, transfers and sightseeing — honeymoons, family holidays, beaches and the hills, priced per person.`,
  usps:[`Stays, transfers & sightseeing`,`Day-wise itinerary`,`Download as PDF`],late:!0,
  sections:[
   {type:`dest`,title:`Explore by destination`,sub:`Our most-booked holidays in India and abroad.`,items:[[`Goa`,`goa`],[`Kashmir`,`kashmir`],[`Kerala`,`kerala`],[`Bali`,`bali`],[`Dubai`,`dubai`],[`Thailand`,`phuket`],[`Singapore`,`singapore`],[`Vietnam`,`phu-quoc`]].map(([c,art])=>({title:c,sub:`${c} packages`,art,search:c}))},
   {type:`chips`,title:`Holidays by theme`,items:[`Honeymoon`,`Family`,`Beach`,`Hill Station`,`Backwaters`,`City Break`],href:c=>`/packages?category=${encodeURIComponent(c)}`},
   {type:`steps`,title:`How booking a holiday works`,items:[[`Pick a package`,`Compare itineraries, hotels and inclusions.`],[`Choose a date`,`Seasonal and fixed-departure prices shown per person.`],[`Add travellers`,`Adults, children and infants priced separately.`],[`Confirm`,`Pay in full or the advance, and get your vouchers.`]]},
   {type:`features`,title:`Why book a holiday with us`,items:[[`🗓️`,`Day-by-day plans`,`Know exactly what each day holds before you book.`],[`🏨`,`Handpicked stays`,`Hotel category shown on every package.`],[`👨‍👩‍👧‍👦`,`Group prices`,`Travelling 10 or more? Group slabs lower the per-person price.`],[`🧾`,`Clear inclusions`,`What is included and what is not, side by side.`]]},
   {type:`faq`,title:`Holiday package questions`,items:[[`Are flights included?`,`Only where the package lists them under inclusions; otherwise add flights separately.`],[`Can the itinerary be customised?`,`Use "Email me this package" or contact support and our holiday desk will tailor it.`],[`How much do I pay to confirm?`,`The package terms show the advance needed to hold the booking; the rest is due before travel.`]]}]},
 cruise:{h1:`Cruise holidays`,lead:`Ocean and river cruises by destination, month and length — cabins, meals and on-board entertainment in one price.`,
  usps:[`Meals on board included`,`Cabin choices`,`Ports across Asia`],
  sections:[
   {type:`cards`,title:`Cabin guide`,items:[[`🛏️`,`Interior`,`Best value — cosy cabins inside the ship.`],[`🪟`,`Ocean view`,`A window on the sea, more daylight.`],[`🌅`,`Balcony`,`Your own outdoor deck to watch the sunset.`],[`👑`,`Suite`,`Extra space, priority boarding and lounge access.`]]},
   {type:`features`,title:`What a cruise includes`,items:[[`🍽️`,`All main meals`,`Buffet and main dining room are part of the fare.`],[`🎭`,`Entertainment`,`Shows, pools and kids' clubs on board.`],[`🧳`,`Unpack once`,`Visit several ports without changing hotels.`]]},
   {type:`faq`,title:`Cruise questions`,items:[[`Do I need a passport?`,`Yes for international sailings, valid six months beyond your return. Domestic cruises need a photo ID.`],[`Are port taxes included?`,`The fare shown includes port charges; gratuities and drinks are usually paid on board.`]]}]},
 activity:{h1:`Things to do`,lead:`Tours, attractions, adventure and local experiences at your destination — skip-the-line tickets and guided trips.`,
  usps:[`Instant e-tickets`,`Guided tours`,`Adventure & attractions`],
  sections:[
   {type:`cards`,title:`Popular categories`,items:[[`🎢`,`Theme parks`,`Tickets for parks and water parks.`],[`🏛️`,`City tours`,`Guided walks and heritage tours.`],[`🪂`,`Adventure`,`Paragliding, rafting, scuba and more.`],[`🚤`,`Water sports`,`Jet ski, parasailing and boat rides.`],[`🍲`,`Food trails`,`Local food walks and cooking classes.`],[`🎟️`,`Attractions`,`Observation decks, museums and shows.`]]},
   {type:`faq`,title:`Activity questions`,items:[[`How do I get my ticket?`,`A voucher is issued right after payment; show it on your phone at the venue.`],[`What if the activity is cancelled for weather?`,`The operator reschedules or refunds you in full.`]]}]},
 insurance:{h1:`Travel insurance`,lead:`Cover medical emergencies, trip cancellation, lost baggage and flight delays — domestic and international plans in minutes.`,
  usps:[`Policy issued instantly`,`Cashless hospitals abroad`,`24×7 claims help`],
  sections:[
   {type:`compare`,title:`What a plan can cover`,cols:[`Cover`,`Domestic`,`International`],rows:[[`Medical emergencies & hospitalisation`,`✓`,`✓`],[`Trip cancellation or cut short`,`✓`,`✓`],[`Lost or delayed checked baggage`,`✓`,`✓`],[`Flight delay compensation`,`✓`,`✓`],[`Loss of passport`,`—`,`✓`],[`Emergency evacuation`,`—`,`✓`]]},
   {type:`steps`,title:`How to claim`,items:[[`Call or email`,`Tell the insurer as soon as it happens.`],[`Share documents`,`Bills, reports and your policy number.`],[`Get approval`,`Cashless at network hospitals, or reimbursed.`],[`Paid`,`Money straight to your bank account.`]]},
   {type:`faq`,title:`Insurance questions`,items:[[`Is it mandatory for a visa?`,`Schengen and some other visas need travel medical cover — pick an international plan with the required sum insured.`],[`When does the cover start?`,`From the start date on your policy, which you choose when buying.`]]}]},
 visa:{h1:`Visa services`,lead:`Tourist and business visas for popular countries — clear document lists, transparent fees and status updates until it's approved.`,
  usps:[`Estimated dates up front`,`Document checklist`,`Status updates`],late:!0,
  sections:[
   {type:`visas`,title:`Popular visas`,sub:`Apply online for tourist and business visas. Pick a country to see its visa types, fees and documents.`},
   {type:`steps`,title:`How it works`,items:[[`Choose a visa`,`Pick the country and visa type.`],[`Fill the form`,`Traveller details and travel dates.`],[`Upload documents`,`Passport, photo and anything else on the checklist.`],[`Pay & track`,`We file it and keep you posted until it's issued.`]]},
   {type:`features`,title:`Common documents`,items:[[`🛂`,`Passport`,`Valid for at least 6 months from your travel date, with blank pages.`],[`📸`,`Photo`,`Recent passport-size photo on a white background.`],[`🏦`,`Bank statement`,`Last 3–6 months for many countries.`],[`🏨`,`Bookings`,`Return flight and hotel bookings for your stay.`]]},
   {type:`faq`,title:`Visa questions`,items:[[`How long does a visa take?`,`Each visa shows its processing time; e-visas are often ready in 3–5 working days.`],[`Is the visa fee refundable?`,`Embassy fees are not refundable once the application is filed, even if the visa is refused.`],[`Do you guarantee the visa?`,`No. FyndMyTrip is a travel agency, not an embassy or visa officer. Only the embassy or immigration authority decides, based on your profile and the documents you give. We check your documents before filing to avoid common mistakes, and the dates we show are estimates.`],[`Can I track my application?`,`Yes. You get status updates by email and WhatsApp, and the booking shows each step in My Trips.`]]},
   {type:`features`,title:`Common reasons visas get refused`,items:[[`🛂`,`Passport issues`,`Less than 6 months' validity, damaged pages or no blank pages.`],[`📸`,`Wrong photo`,`Old photo, wrong size or a coloured background.`],[`🏦`,`Low or unclear funds`,`Bank statements that don't cover the trip, or large unexplained deposits.`],[`✈️`,`Missing bookings`,`No return ticket or hotel booking for the dates of stay.`]]}]}};

// With the approved look on, each service page shows its own photo (made for FyndMyTrip, no credit)
// in the artwork slot on the right, faded into the header; phones get a 4:3 crop behind the text.
// Otherwise the drawn artwork stays.
function FmtHeroDeco(){let ap=typeof useFmtAp===`function`?useFmtAp():null,k=fmtSvcKey();if(!k)return null;let c=FMT_SVC_CFG[k];
 let ph=ap&&typeof fmtApPhoto===`function`?fmtApPhoto(k):null;
 return fmtH(x.Fragment,{},ph?fmtH(`picture`,{className:`fsp-hero-pic`},ph.mob&&fmtH(`source`,{media:`(max-width: 640px)`,srcSet:ph.mob}),fmtH(`img`,{className:`fsp-hero-photo`,src:ph.src,srcSet:ph.srcSet,sizes:`(max-width: 640px) 100vw, 46vw`,alt:``,"aria-hidden":`true`,"data-testid":`fsp-hero-photo`,"data-photo":ph.key||k,"data-place":ph.place,fetchpriority:`high`,style:ph.pos?{objectPosition:ph.pos}:void 0})):fmtH(`img`,{className:`fsp-hero-art`,src:fmtArtUrl({holiday:`bali`,activity:`activity`}[k]||k),alt:``,"aria-hidden":`true`,"data-fsp-art":`1`}),
  c&&c.usps&&fmtH(`ul`,{className:`fsp-hero-usps`},c.usps.map(u=>fmtH(`li`,{key:u},fmtH(`span`,{"aria-hidden":`true`},`✓`),u))))}

// Fill a list page's search box (holidays, visa) and run it.
function fmtFillSearch(q){let i=document.querySelector(`.ota-search-card input[type=text],.ota-search-card input[type=search],.ota-search-card input:not([type])`);
 if(!i)return;let set=Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,`value`).set;set.call(i,q);i.dispatchEvent(new Event(`input`,{bubbles:!0}));
 i.scrollIntoView({behavior:`smooth`,block:`center`});i.focus()}
function fmtToSearch(){let c=document.querySelector(`.ota-search-card`);c&&c.scrollIntoView({behavior:`smooth`,block:`start`});let i=c&&c.querySelector(`input,select`);i&&setTimeout(()=>i.focus({preventScroll:!0}),400)}

// "Explore by destination": the destinations that have packages, each with a
// sharp photo of the place (credited) from GET /packages/destinations; the
// static list with our artwork shows until it loads or if it can't.
function FmtDestTiles({s:s,head:head}){let[d,setD]=(0,x.useState)(null);
 (0,x.useEffect)(()=>{let live=!0;K.get(`/packages/destinations`).then(r=>{let rows=r.data?.data||[];live&&rows.length&&setD(rows)}).catch(()=>{});return()=>{live=!1}},[]);
 let items=d?d.slice(0,12).map(r=>({title:r.title,sub:`${r.packages} ${r.packages===1?`package`:`packages`}${r.scope===`international`?` · abroad`:``}`,img:r.image_url,credit:r.image_credit,art:null,search:r.title,key:r.key})):s.items;
 return fmtH(`section`,{className:`fsp-ls`,"data-testid":`fsp-dest`},head,fmtH(`div`,{className:`fsp-tiles fsp-dest`},items.map(t=>{
  let src=t.img||fmtArtFor(t.title,t.art||`beach`),props=t.img?{...fmtImgSet(t.img,`(max-width: 640px) 62vw, 300px`)}:{"data-fsp-art":`1`};
  return fmtH(`button`,{key:t.key||t.title,type:`button`,className:`fsp-tile${t.img?` is-photo`:``}`,"data-place":t.title,"data-testid":`fsp-dest-tile`,onClick:()=>fmtFillSearch(t.search)},
   fmtH(`img`,{src,alt:t.img?t.title:``,loading:`lazy`,...props}),
   fmtH(`span`,{className:`fsp-tile-t`},fmtH(`strong`,{},t.title),fmtH(`small`,{},t.sub)),
   null)})))}

function FmtLandSection({s:s,svc:svc}){
 let head=fmtH(`div`,{className:`fsp-ls-head`},fmtH(`h2`,{className:`fsp-ls-h`},s.title),s.sub&&fmtH(`p`,{className:`fsp-ls-sub`},s.sub));
 if(s.type===`tiles`)return fmtH(`section`,{className:`fsp-ls`},head,fmtH(`div`,{className:`fsp-tiles`},s.items.map(t=>{
  let body=[fmtH(`img`,{key:`i`,src:fmtArtUrl(t.art),alt:``,loading:`lazy`,"data-fsp-art":`1`}),fmtH(`span`,{key:`t`,className:`fsp-tile-t`},fmtH(`strong`,{},t.title),fmtH(`small`,{},t.sub))];
  return t.to?fmtH(Mn,{key:t.title,to:t.to,className:`fsp-tile`},...body):fmtH(`button`,{key:t.title,type:`button`,className:`fsp-tile`,onClick:()=>t.search?fmtFillSearch(t.search):fmtToSearch()},...body)})));
 if(s.type===`dest`)return fmtH(FmtDestTiles,{s,head});
 if(s.type===`visas`)return fmtH(FmtVisaTiles,{s,head});
 if(s.type===`chips`)return fmtH(`section`,{className:`fsp-ls`},head,fmtH(`div`,{className:`fsp-chips`},s.items.map(c=>s.href?fmtH(`a`,{key:c,href:s.href(c),className:`fsp-chip`},c):fmtH(`button`,{key:c,type:`button`,className:`fsp-chip`,onClick:()=>fmtToSearch()},c))));
 if(s.type===`features`||s.type===`cards`)return fmtH(`section`,{className:`fsp-ls`},head,fmtH(`ul`,{className:`fsp-feats${s.type===`cards`?` is-cards`:``}`},s.items.map(([ic,t,d])=>fmtH(`li`,{key:t,className:`fsp-feat`},fmtH(`span`,{className:`fsp-feat-ic`,"aria-hidden":`true`},ic),fmtH(`strong`,{},t),fmtH(`p`,{},d)))));
 if(s.type===`steps`)return fmtH(`section`,{className:`fsp-ls`},head,fmtH(`ol`,{className:`fsp-steps`},s.items.map(([t,d],i)=>fmtH(`li`,{key:t},fmtH(`span`,{className:`fsp-steps-n`,"aria-hidden":`true`},i+1),fmtH(`strong`,{},t),fmtH(`p`,{},d)))));
 if(s.type===`compare`)return fmtH(`section`,{className:`fsp-ls`},head,fmtH(`div`,{className:`fsp-cmp-wrap`},fmtH(`table`,{className:`fsp-cmp`},
  fmtH(`thead`,{},fmtH(`tr`,{},s.cols.map(c=>fmtH(`th`,{key:c,scope:`col`},c)))),fmtH(`tbody`,{},s.rows.map(r=>fmtH(`tr`,{key:r[0]},r.map((v,i)=>i?fmtH(`td`,{key:i},v):fmtH(`th`,{key:i,scope:`row`},v))))))));
 if(s.type===`live`)return fmtH(FmtHotelLive,{});
 if(s.type===`faq`)return fmtH(`section`,{className:`fsp-ls`},head,fmtH(`div`,{className:`fsp-faq`},s.items.map(([q,a])=>fmtH(`details`,{key:q},fmtH(`summary`,{},q),fmtH(`p`,{},a)))));
 return null}

// ---- offers on each service page (Dec 22): coupon codes and CRM offers for that service ----
// Only what the CRM holds: active coupons (Coupons) and live Offer / Banner items (Content), for this
// service or for every service. Anything ending within 3 days is shown first as a last-minute deal.
// With nothing live for a service the section is not drawn at all.
var FMT_PROMO_NOUN={flight:`flights`,hotel:`hotels`,bus:`bus tickets`,cab:`cabs`,holiday:`holidays`,cruise:`cruises`,activity:`activities`,insurance:`travel insurance`,visa:`visas`};
function fmtPrMoney(v){return`₹`+Math.round(+v||0).toLocaleString(`en-IN`)}
function fmtPrEnds(t){let d=t?new Date(t):null;if(!d||isNaN(d))return null;let h=(d-Date.now())/36e5;if(h<0)return null;
 return{soon:h<=72,label:h<1?`Ends within the hour`:h<24?`Ends in ${Math.ceil(h)} hours`:h<=72?`Ends in ${Math.ceil(h/24)} days`:`Valid till ${d.toLocaleDateString(`en-IN`,{day:`numeric`,month:`short`,year:`numeric`})}`}}
function FmtSvcPromos({svc}){
 let[list,setList]=(0,x.useState)(null),[copied,setCopied]=(0,x.useState)(``);
 (0,x.useEffect)(()=>{let live=!0;
  Promise.all([K.get(`/coupons/active`).then(r=>r.data?.data||[]).catch(()=>[]),K.get(`/content`,{params:{type:`offer,banner`,module:svc}}).then(r=>r.data?.data||{}).catch(()=>({}))]).then(([cps,ct])=>{if(!live)return;
   let out=cps.filter(c=>!c.applicable_modules||!c.applicable_modules.length||c.applicable_modules.includes(svc)).map(c=>({kind:`code`,key:`c-${c.code}`,code:c.code,
     title:c.discount_type===`percentage`?`${+c.value}% off`:`${fmtPrMoney(c.value)} off`,
     sub:`${(c.applicable_modules||[]).length?`On ${FMT_PROMO_NOUN[svc]||`bookings`}`:`On any booking`}${+c.min_booking_amount>0?` over ${fmtPrMoney(c.min_booking_amount)}`:``}`,ends:fmtPrEnds(c.valid_to),rank:+c.value||0}));
   // a published CRM coupon arrives as an offer with its banner; it replaces the plain coupon card
   [...(ct.offer||[]),...(ct.banner||[])].forEach(o=>{let code=o.data&&(o.data.coupon_code||o.data.code);if(code)out=out.filter(c=>c.code!==code);
    out.push({kind:`deal`,key:`o-${o.id}`,title:o.title,sub:o.body,img:o.image_url,link:o.link_url,code,ends:fmtPrEnds(o.ends_at),rank:code?1e6:0})});
   out.sort((a,b)=>(b.ends&&b.ends.soon?1:0)-(a.ends&&a.ends.soon?1:0)||b.rank-a.rank);setList(out)});
  return()=>{live=!1}},[svc]);
 if(!list||!list.length)return null;
 let copy=c=>{try{navigator.clipboard?.writeText(c)}catch(e){}setCopied(c);setTimeout(()=>setCopied(``),1800)};
 return fmtH(`section`,{className:`fsp-ls fsp-promos`,"aria-labelledby":`fsp-promos-h`,"data-testid":`fsp-promos`},
  fmtH(`div`,{className:`fsp-ls-head`},fmtH(`h2`,{id:`fsp-promos-h`,className:`fsp-ls-h`},`Offers on ${FMT_PROMO_NOUN[svc]||`this service`}`),fmtH(`p`,{className:`fsp-ls-sub`},`Coupon codes, deals and last-minute sales. Use the code at checkout.`)),
  fmtH(`ul`,{className:`fsp-promo-row`},list.slice(0,8).map(o=>{
   let body=fmtH(x.Fragment,{},o.img&&fmtH(`img`,{className:`fsp-promo-img`,src:o.img,alt:``,loading:`lazy`}),
    fmtH(`div`,{className:`fsp-promo-txt`},o.ends&&o.ends.soon&&fmtH(`span`,{className:`fsp-promo-flag`},`Last-minute deal`),fmtH(`strong`,{},o.title),o.sub&&fmtH(`p`,{},o.sub),
     o.ends&&fmtH(`small`,{className:o.ends.soon?`is-soon`:``},o.ends.label)),
    o.code&&fmtH(`button`,{type:`button`,className:`fsp-promo-code`,onClick:ev=>{ev.preventDefault();copy(o.code)},"aria-label":`Copy code ${o.code}`},fmtH(`code`,{},o.code),fmtH(`span`,{},copied===o.code?`Copied ✓`:`Copy`)));
   let inner=o.link?(/^\//.test(o.link)?fmtH(Mn,{to:o.link,className:`fsp-promo-in`},body):/^https:\/\//.test(o.link)?fmtH(`a`,{href:o.link,className:`fsp-promo-in`,rel:`noopener`},body):fmtH(`div`,{className:`fsp-promo-in`},body)):fmtH(`div`,{className:`fsp-promo-in`},body);
   return fmtH(`li`,{key:o.key,className:`fsp-promo${o.ends&&o.ends.soon?` is-soon`:``}${o.img?` has-img`:``}`,"data-kind":o.kind},inner)})))}

function FmtSvcLanding(){let loc=ft(),k=fmtSvcKey(loc.pathname),c=k&&FMT_SVC_CFG[k],[hid,setHid]=(0,x.useState)(()=>window.__fmtSearchedAt===loc.pathname);
 (0,x.useEffect)(()=>{setHid(window.__fmtSearchedAt===loc.pathname);let f=()=>setHid(!0);window.addEventListener(`fmt:searched`,f);return()=>window.removeEventListener(`fmt:searched`,f)},[loc.pathname]);
 let land=fmtLandNow&&fmtLandNow();
 return fmtH(x.Fragment,{},fmtH(FmtOneMenu,{}),c&&!land&&!(hid&&!c.late)&&fmtH(`div`,{className:`fsp-land fsp-land--${k}${c.late?` fsp-land--late`:``}`,"data-testid":`fsp-landing`,"data-svc":k},
  fmtH(FmtSvcPromos,{svc:k}),c.sections.map((s,i)=>fmtH(FmtLandSection,{key:i,s,svc:k}))))}

// ---- hotel results card --------------------------------------------------------
function fmtHotelPerks(o){let m=String(o.meal_plan||``).toLowerCase(),r=[];
 /breakfast/.test(m)&&r.push([`🍳`,`Breakfast included`]);/dinner|lunch|all meals|half board|full board/.test(m)&&r.push([`🍽️`,`Dinner included`]);
 o.is_refundable&&r.push([`↩️`,`Free cancellation`]);(+o.star_rating||0)>=4&&r.push([`🏊`,`Resort-style facilities`]);return r}
function FmtHotelCard({o:o,data:d,best:best,fmt:$,margin:margin,onSelect:sel}){
 let nights=+o.nights||+d.nights||1,img=o.image_url||o.images?.[0]?.url||o.images?.[0]||([...String(o.carrier_or_provider||``)].reduce((a,c)=>a+c.charCodeAt(0),0)%2?fmtArtUrl(`hotel`):fmtArtFor(d.city,`hotel`)),stars=+o.star_rating||0,left=+o.seats_available||0,perks=fmtHotelPerks(o);
 return fmtH(`article`,{className:`fsp-hc${best?` is-best`:``}`,"data-testid":`fsp-hotel-card`,"data-place":d.city||``},
  fmtH(`div`,{className:`fsp-hc-img`},fmtH(`img`,{src:img,alt:o.carrier_or_provider,loading:`lazy`}),best&&fmtH(`span`,{className:`fsp-badge is-gold`},`Best price`)),
  fmtH(`div`,{className:`fsp-hc-body`},
   fmtH(`div`,{className:`fsp-hc-top`},fmtH(`h3`,{className:`fsp-hc-name`},o.carrier_or_provider),stars>0&&fmtH(`span`,{className:`fsp-stars`,"aria-label":`${stars} star hotel`},`★`.repeat(stars)),o.supplier_code===`OWN_INVENTORY`&&fmtH(`span`,{className:`fsp-badge`},`Own inventory`)),
   fmtH(`p`,{className:`fsp-hc-loc`},`📍 `,d.city||``,stars?` · ${stars}-star ${stars>=4?`hotel`:`stay`}`:``),
   fmtH(`div`,{className:`fsp-hc-room`},fmtH(`strong`,{},o.fare_basis||`Room`),o.meal_plan&&fmtH(`span`,{className:`fsp-tag`},o.meal_plan)),
   fmtH(`ul`,{className:`fsp-hc-perks`},perks.map(([i,t])=>fmtH(`li`,{key:t,className:t===`Free cancellation`?`is-good`:``},fmtH(`span`,{"aria-hidden":`true`},i),t)),!o.is_refundable&&fmtH(`li`,{className:`is-muted`},`Non-refundable`)),
   left>0&&left<=5&&fmtH(`p`,{className:`fsp-urgent`},`Only ${left} room${left>1?`s`:``} left at this price`),
   margin&&o.net_amount&&fmtH(`p`,{className:`fsp-hc-net`},`Net ₹${$(o.net_amount)} + Markup ₹${$(o.markup_amount??`0`)}`)),
  fmtH(`div`,{className:`fsp-hc-price`},
   fmtH(`span`,{className:`fsp-hc-pn`},`₹`,$(+o.gross_amount/nights),fmtH(`small`,{},` / night`)),
   fmtH(`strong`,{className:`fsp-hc-total`},`₹`,$(o.gross_amount)),
   fmtH(`small`,{className:`fsp-hc-for`},`for ${nights} night${nights>1?`s`:``}${d.rooms>1?` · ${d.rooms} rooms`:``} · taxes included`),
   fmtH(`button`,{type:`button`,className:`fsp-btn`,onClick:sel},`Select room`)))}

// ---- bus results card (header part; seats and policy panels stay as built) -----
function FmtBusHead({o:o,data:d,best:best,fmt:$,margin:margin,open:open,onSeats:onSeats,seatLabel:seatLabel,tm:tm,dur:dur}){
 let sg=o.segments?.[0]||{},dep=sg.departure_at,arr=sg.arrival_at,next=dep&&arr&&String(arr).slice(0,10)>String(dep).slice(0,10),left=+o.seats_available||0,
 price=o.seat_type===`seater`?o.gross_amount:(o.fare_starts_at||o.gross_amount),type=[o.bus_brand,o.is_ac?`A/C`:`Non A/C`,seatLabel].filter(Boolean).join(` · `);
 return fmtH(`div`,{className:`fsp-bc${best?` is-best`:``}`,"data-testid":`fsp-bus-card`},
  fmtH(`div`,{className:`fsp-bc-op`},fmtH(`h3`,{},o.carrier_or_provider),fmtH(`p`,{},type),
   fmtH(`div`,{className:`fsp-bc-tags`},best&&fmtH(`span`,{className:`fsp-badge is-gold`},`Best price`),o.is_refundable?fmtH(`span`,{className:`fsp-tag is-good`},`Refundable`):fmtH(`span`,{className:`fsp-tag`},`Non-refundable`),o.supplier_code===`OWN_INVENTORY`&&fmtH(`span`,{className:`fsp-tag`},`Own inventory`))),
  fmtH(`div`,{className:`fsp-bc-time`},
   fmtH(`div`,{},fmtH(`strong`,{},tm(dep)),fmtH(`small`,{},o.boarding_point||sg.origin||d.origin)),
   fmtH(`div`,{className:`fsp-bc-dur`},fmtH(`small`,{},dur(o.duration_minutes)),fmtH(`span`,{"aria-hidden":`true`})),
   fmtH(`div`,{},fmtH(`strong`,{},tm(arr),next&&fmtH(`sup`,{title:`Next day`},`+1`)),fmtH(`small`,{},o.dropping_point||sg.destination||d.destination))),
  fmtH(`div`,{className:`fsp-bc-seats ${left<=5?`is-low`:``}`},fmtH(`strong`,{},left),fmtH(`small`,{},` seat${left===1?``:`s`} left`)),
  fmtH(`div`,{className:`fsp-bc-price`},o.seat_type!==`seater`&&fmtH(`small`,{},`Starts from`),fmtH(`strong`,{},`₹`,$(price)),
   margin&&o.net_amount&&fmtH(`small`,{className:`fsp-hc-net`},`Net ₹${$(o.net_amount)} + Markup ₹${$(o.markup_amount??`0`)}`),
   fmtH(`button`,{type:`button`,className:`fsp-btn`,onClick:onSeats,"aria-expanded":!!open},open?`Hide seats`:`View seats`)))}

// ---- holiday package detail hero -----------------------------------------------
var FMT_PKG_INC=[[/flight|airfare|air ticket/,`✈️`,`Flights`],[/hotel|stay|resort|houseboat|accommodation|night/,`🏨`,`Stay`],[/breakfast|meal|dinner|lunch/,`🍽️`,`Meals`],[/cab|car|transfer|pick-?up|drop|coach/,`🚐`,`Transfers`],[/tour|sightseeing|safari|ride|visit|cruise|show/,`📸`,`Sightseeing`],[/visa/,`🛂`,`Visa`]];
function fmtPkgIncluded(p){let inc=(p.inclusions||[]).join(` `).toLowerCase();return FMT_PKG_INC.filter(([r])=>r.test(inc))}
// Our holiday photos have an 800px card copy next to them ("x-w800.jpg"):
// cards and thumbnails load that, big photos the full 2048px one, and an
// image falls back to the full photo if the copy is missing.
function fmtCardSrc(u){return/\/storage\/holiday-media\/.+\.(jpe?g|png|webp)$/i.test(u||``)&&!/-w800\.\w+$/.test(u)?u.replace(/\.(jpe?g|png|webp)$/i,`-w800.$1`):null}
function fmtImgSet(u,sizes){let c=fmtCardSrc(u);return c?{srcSet:`${c} 800w, ${u} 2048w`,sizes:sizes||`(max-width: 640px) 100vw, 400px`,onError:e=>{let t=e.currentTarget;if(t.getAttribute(`srcset`)){t.removeAttribute(`srcset`);t.src=u}}}:{}}
function fmtThumbSrc(u){return fmtCardSrc(u)||u}
function fmtPhotoCredit(p,u){let m=(p.media||[]).find(m=>m&&m.url===u&&/^Photo: /.test(m.caption||``));return m?m.caption:null}
function fmtPkgFreePhotos(p){return [p.cover_image_url,...(p.media||[]).map(m=>m&&m.url)].filter((u,i,a)=>u&&a.indexOf(u)===i&&!fmtPhotoCredit(p,u))}
function FmtPkgHero({p:p,Gallery:G}){let img=fmtPkgFreePhotos(p)[0]||fmtArtFor(`${p.name} ${p.destination_city||``} ${p.category||``}`),inc=fmtPkgIncluded(p),
 stops=String(p.route_summary||``).split(/\s*[-–→,]\s*/).filter(Boolean),media=(p.media||[]).filter(m=>m&&m.url&&m.url!==img&&!fmtPhotoCredit(p,m.url));
 return fmtH(`div`,{className:`fsp-ph`,"data-testid":`fsp-package-hero`,"data-place":`${p.destination_city||``} ${p.name}`},
  fmtH(`div`,{className:`fsp-ph-media`},fmtH(`img`,{src:img,alt:p.name,...fmtImgSet(img,`(max-width: 1100px) 100vw, 1100px`)}),
   fmtH(`div`,{className:`fsp-ph-over`},
    fmtH(`div`,{className:`fsp-ph-badges`},fmtH(`span`,{className:`fsp-badge is-solid`},`${p.duration_nights}N / ${p.duration_days}D`),p.is_fixed_departure&&fmtH(`span`,{className:`fsp-badge is-gold`},`Fixed departure`),p.category&&fmtH(`span`,{className:`fsp-badge`},p.category),p.package_type&&fmtH(`span`,{className:`fsp-badge fsp-cap`},p.package_type)),
    fmtH(`h1`,{className:`fsp-ph-title`},p.name),stops.length>0&&fmtH(`p`,{className:`fsp-ph-route`},stops.map((s,i)=>fmtH(`span`,{key:i},s))))),
  fmtH(`ul`,{className:`fsp-ph-facts`},
   fmtH(`li`,{},fmtH(`small`,{},`Duration`),fmtH(`strong`,{},`${p.duration_nights} nights · ${p.duration_days} days`)),
   (p.destination_city||p.destination_country)&&fmtH(`li`,{},fmtH(`small`,{},`Destination`),fmtH(`strong`,{},[p.destination_city,p.destination_country].filter(Boolean).join(`, `))),
   p.hotel_category&&fmtH(`li`,{},fmtH(`small`,{},`Hotels`),fmtH(`strong`,{},p.hotel_category)),
   ...fmtHdFacts(p).map(([k,v])=>fmtH(`li`,{key:k},fmtH(`small`,{},k),fmtH(`strong`,{},v)))),
  inc.length>0&&fmtH(`div`,{className:`fsp-ph-inc`},fmtH(`span`,{className:`fsp-ph-inc-h`},`Included`),inc.map(([,i,t])=>fmtH(`span`,{key:t,className:`fsp-ph-inc-i`},fmtH(`span`,{"aria-hidden":`true`},i),t))),
  media.length>0&&G&&fmtH(G,{coverImageUrl:null,media}))}

// ---- Visa: country cards and a country page (facts, estimated timeline,
// documents checklist, what's included). Estimates only: approval is always
// the embassy's decision, so nothing here promises a visa or a refund.
function fmtWorkDays(label){let t=String(label||``).toLowerCase(),m=t.match(/(\d+)\s*(?:-|–|to)\s*(\d+)/),n=m?+m[2]:+(t.match(/\d+/)||[0])[0];
 if(!n)return 0;if(/hour/.test(t))return Math.max(1,Math.ceil(n/24));if(/week/.test(t))return n*5;return n}
function fmtAddWorkDays(n){let d=new Date();while(n>0){d.setDate(d.getDate()+1);let w=d.getDay();if(w!==0&&w!==6)n--}return d}
function fspDayLabel(d){return d.toLocaleDateString(`en-IN`,{weekday:`short`,day:`numeric`,month:`short`})}
var FMT_DOC_ICON=[[/passport/,`🛂`],[/photo/,`📸`],[/flight|ticket/,`✈️`],[/hotel|stay|accommodation/,`🏨`],[/bank|statement|salary|itr|income/,`🏦`],[/insurance/,`🩺`],[/letter|invitation|employ|leave|noc/,`📝`],[/form/,`🧾`]];
function fmtDocIcon(d){let t=String(d).toLowerCase();for(let[r,i]of FMT_DOC_ICON)if(r.test(t))return i;return `📄`}
// ---- Visa: country photos and flags ---------------------------------------------
// FMT_VISA_PLACES (from tools/service-pages/visa, injected by the patch): each
// popular visa country with its famous place, a sharp licensed photo
// (/img/visa/<cc>-800.jpg and <cc>-480.jpg) and its credit, and its flag
// (/img/flags/<cc>.svg, flag-icons, MIT).
var FMT_VISA_IMG=`/img/visa/`,FMT_FLAG=`/img/flags/`;
function fmtVisaPlace(cc,name){let c=String(cc||``).toUpperCase(),n=String(name||``).toLowerCase().trim();
 return FMT_VISA_PLACES.find(p=>p.cc===c)||(n?FMT_VISA_PLACES.find(p=>p.name.toLowerCase()===n||p.short.toLowerCase().replace(/ \(.*/,``)===n):null)||null}
// Country photos that ask for a credit are not shown (Dec 21): the tile keeps its flag and drawn artwork.
// FyndMyTrip's own photos (Dec 22, import_own_photos.py) have no credit and come in 480 and 800 px.
function fmtVisaImg(p,sizes){if(!p||!p.photo||p.credit)return null;let b=FMT_VISA_IMG+p.cc.toLowerCase();return{src:`${b}-800.jpg`,srcSet:`${b}-480.jpg 480w, ${b}-800.jpg 800w`,sizes:sizes||`(max-width: 640px) 92vw, 400px`}}
function FmtFlag({cc:cc,big:big}){if(!cc||!/^[A-Za-z]{2}$/.test(cc))return null;
 return fmtH(`img`,{className:`fsp-flag${big?` is-big`:``}`,src:`${FMT_FLAG}${cc.toLowerCase()}.svg`,alt:``,"aria-hidden":`true`,width:big?32:22,height:big?24:16,loading:`lazy`,onError:e=>{e.currentTarget.style.display=`none`},"data-fsp-art":`1`})}
function fmtVisaCc(c){try{return new Intl.DisplayNames([`en`],{type:`region`}).of(c)}catch(_){return c}}
function fmtVisaCredit(c){return String(c||``).replace(/^Photo: /,``).replace(/, via Wikimedia Commons$/,` · Wikimedia`)}

// Disclaimer on every visa view: we assist with the application; the embassy
// decides. Worded without "guaranteed"/"assured" so the no-promises check holds.
// Visa terms (owner's wording, 20 Dec 2026). Kept as small print behind a "Visa terms"
// link in the details and under the application form, not as a notice on the cards.
var FMT_VISA_TERMS=[
 `The visa application fee and FyndMyTrip's service charge are both non-refundable, for every visa, whatever the embassy decides.`,
 `GST is charged only on FyndMyTrip's service charge, not on the visa application fee.`,
 `FyndMyTrip files the visa application on the traveller's behalf, with the documents the traveller gives us.`,
 `FyndMyTrip is not an embassy, and neither FyndMyTrip nor anyone else can give an assurance of a visa: the embassy decides every application, based on the documents and the applicant's profile.`];
function FmtVisaTerms(){return fmtH(`details`,{className:`fsp-visa-terms`,"data-testid":`fsp-visa-terms`},
 fmtH(`summary`,{},`Visa terms`),
 fmtH(`ul`,{},FMT_VISA_TERMS.map((t,i)=>fmtH(`li`,{key:i},t))))}

// "Popular visas": one card per country, the same design for every country.
// Countries we sell a visa for (GET /visa) come first with the lowest price
// and fastest processing time. Every other country our suppliers process
// (FMT_VISA_PLACES, from tools/service-pages/visa/catalogue.json) shows its
// visa type and usual processing time, and opens a details panel
// (/visa-info/<cc>.json: visa types, documents, notes) with our visa desk.
var FMT_VISA_REGIONS=[`All`,`Asia`,`Middle East`,`Europe`,`Americas`,`Africa`,`Oceania`];
function fmtVisaNorm(t){return String(t||``).toLowerCase().normalize(`NFD`).replace(/[̀-ͯ]/g,``).replace(/[^a-z0-9]+/g,` `).trim()}
function FmtVisaTiles({s:s,head:head}){let[live,setLive]=(0,x.useState)({}),[reg,setReg]=(0,x.useState)(`All`),[all,setAll]=(0,x.useState)(!1),[q,setQ]=(0,x.useState)(``),[info,setInfo]=(0,x.useState)(null);
 (0,x.useEffect)(()=>{let ok=!0;K.get(`/visa`,{params:{per_page:100}}).then(r=>{let m={};(r.data?.data||[]).forEach(v=>{let p=fmtVisaPlace(v.destination_country,v.destination_country_name),cc=(p?p.cc:String(v.destination_country||``).toUpperCase());if(!cc)return;
  let e=m[cc]||(m[cc]={n:0,price:1/0,wd:1/0,types:[],name:v.destination_country_name});e.n++;e.price=Math.min(e.price,+v.sell_price||1/0);let w=fmtWorkDays(v.processing_time_label);w&&(e.wd=Math.min(e.wd,w));v.visa_type&&e.types.push(v.visa_type)});ok&&setLive(m)}).catch(()=>{});return()=>{ok=!1}},[]);
 let rows=FMT_VISA_PLACES.map(p=>({...p,live:live[p.cc]}));
 Object.keys(live).forEach(cc=>{if(!rows.some(r=>r.cc===cc))rows.push({cc,name:live[cc].name||fmtVisaCc(cc),short:live[cc].name||fmtVisaCc(cc),place:``,region:``,live:live[cc]})});
 rows.sort((a,b)=>(b.live?1:0)-(a.live?1:0));
 let nq=fmtVisaNorm(q),shown=rows.filter(r=>(reg===`All`||r.region===reg)&&(!nq||fmtVisaNorm(`${r.name} ${r.short} ${r.place} ${r.alias||``}`).includes(nq))),open=all||reg!==`All`||!!nq,cut=open?shown:shown.slice(0,16);
 return fmtH(`section`,{className:`fsp-ls`,"data-testid":`fsp-visa-tiles`},head,
  fmtH(`div`,{className:`fsp-vt-tools`},
   fmtH(`label`,{className:`fsp-vt-search`},fmtH(`span`,{"aria-hidden":`true`},`🔎`),fmtH(`input`,{type:`search`,value:q,placeholder:`Search ${rows.length} countries`,"aria-label":`Search a country`,onChange:e=>setQ(e.target.value)})),
   fmtH(`div`,{className:`fsp-vt-regions`,role:`group`,"aria-label":`Filter visas by region`},FMT_VISA_REGIONS.map(r=>fmtH(`button`,{key:r,type:`button`,className:`fsp-chip${reg===r?` is-on`:``}`,"aria-pressed":reg===r,onClick:()=>setReg(r)},r)))),
  cut.length?fmtH(`div`,{className:`fsp-vt-grid`},cut.map(r=>fmtH(FmtVisaTile,{key:r.cc,r,onInfo:()=>setInfo(r)})))
   :fmtH(`p`,{className:`fsp-vt-none`},`No country matches “${q}”. `,fmtH(Mn,{to:`/contact-us?topic=visa&country=${encodeURIComponent(q)}`},`Ask our visa desk`)),
  !open&&shown.length>cut.length&&fmtH(`div`,{className:`fsp-vt-more`},fmtH(`button`,{type:`button`,className:`fsp-visa-more`,onClick:()=>setAll(!0)},`Show all ${shown.length} countries`)),
  info&&fmtH(FmtVisaInfo,{r:info,onClose:()=>setInfo(null)}))}
// Our service charge rule (GET /visa-service-fees), fetched once: a country with no
// visa listed yet still shows what we charge, with the embassy fee on top.
var FMT_VISA_FEES=null,fmtVisaFeesP=null;
function useFmtVisaFees(){let[f,setF]=(0,x.useState)(FMT_VISA_FEES);
 (0,x.useEffect)(()=>{if(FMT_VISA_FEES)return;fmtVisaFeesP=fmtVisaFeesP||K.get(`/visa-service-fees`).then(r=>FMT_VISA_FEES=r.data?.data||null).catch(()=>null);let ok=!0;fmtVisaFeesP.then(v=>ok&&v&&setF(v));return()=>{ok=!1}},[]);return f}
function fmtVisaServiceFee(f,cc){if(!f)return 0;return (f.premium_countries||[]).includes(String(cc).toUpperCase())?+f.premium:+f.standard}
// The embassy fee for a country (CRM → Visa fees by country) with our charge and GST on top:
// {fee, free, svc, gst, total}, or null while the embassy fee is not confirmed (Saravanan, 2026-12-23).
function fmtVisaQuote(f,cc){let c=f&&f.country_fees&&f.country_fees[String(cc).toUpperCase()];if(!c)return null;let svc=fmtVisaServiceFee(f,cc),fee=+c.fee||0,gst=Math.round(svc*(+f.gst_percent||0))/100;return{fee,free:!!c.free,svc,gst,total:fee+svc+gst,gstp:+f.gst_percent||0}}
function fmtVInr(n){return`₹${Number(n||0).toLocaleString(`en-IN`,{maximumFractionDigits:2})}`}
function fmtVisaSplitLine(q){return`${q.free?`No visa fee`:`Visa fee ${fmtVInr(q.fee)}`} + FyndMyTrip charge ${fmtVInr(q.svc)} + GST ${fmtVInr(q.gst)}`}
function fmtVisaMeta(r){let k=r.kind||``,t=r.pt?`${r.pt}`:``;return[k,t].filter(Boolean).join(` · `)}
function FmtVisaTile({r:r,onInfo:onInfo}){let fees=useFmtVisaFees(),svc=fmtVisaServiceFee(fees,r.cc),vq=fmtVisaQuote(fees,r.cc),img=fmtVisaImg(r,`(max-width: 640px) 46vw, (max-width: 1023px) 31vw, 300px`),L=r.live,label=r.short.replace(/ \(.*/,``);
 let go=()=>{fmtFillSearch(r.live?.name||r.name)};
 return fmtH(`article`,{className:`fsp-vt${L?` is-live`:``}`,"data-testid":`fsp-visa-tile`,"data-place":r.name,"data-cc":r.cc},
  fmtH(`div`,{className:`fsp-vt-media${img?``:` is-art`}`},img?fmtH(`img`,{...img,alt:r.place?`${r.place}, ${r.name}`:r.name,loading:`lazy`,decoding:`async`}):fmtH(`img`,{src:fmtArtFor(r.name,`visa`),alt:``,loading:`lazy`,"data-fsp-art":`1`}),
   fmtH(`span`,{className:`fsp-vt-flag`},fmtH(FmtFlag,{cc:r.cc,big:!0})),
   img&&r.place&&fmtH(`span`,{className:`fsp-vt-place`},`📍 `,r.place),
   null),
  fmtH(`div`,{className:`fsp-vt-body`},
   fmtH(`h3`,{className:`fsp-vt-h`},fmtH(FmtFlag,{cc:r.cc}),`${label} visa`),
   L?fmtH(`p`,{className:`fsp-vt-meta`},L.types.slice(0,2).join(` · `)||`Tourist visa`,L.wd<1/0?fmtH(`span`,{},` · ${L.wd} working day${L.wd>1?`s`:``}`):null)
    :fmtH(`p`,{className:`fsp-vt-meta`},fmtVisaMeta(r)||`Documents checked and filed for you`),
   fmtH(`div`,{className:`fsp-vt-foot`},
    L&&L.price<1/0?fmtH(`span`,{className:`fsp-vt-price`},fmtH(`small`,{},`From`),`₹${Number(L.price).toLocaleString(`en-IN`)}`):vq?fmtH(`span`,{className:`fsp-vt-price is-split`,"data-testid":`fsp-vt-split`},fmtH(`small`,{},`Per traveller`),fmtVInr(vq.total),fmtH(`small`,{className:`fsp-vt-plus`},fmtVisaSplitLine(vq))):svc?fmtH(`span`,{className:`fsp-vt-price is-svc`,"data-testid":`fsp-vt-svc`},fmtH(`small`,{},`Service charge`),`₹${svc.toLocaleString(`en-IN`)} + GST`,fmtH(`small`,{className:`fsp-vt-plus`},`plus the embassy visa fee`)):fmtH(`span`,{className:`fsp-vt-price is-ask`},fmtH(`small`,{},`Fees`),`On request`),
    L?fmtH(`button`,{type:`button`,className:`fsp-vt-btn`,onClick:go},`View visa`):fmtH(`button`,{type:`button`,className:`fsp-vt-btn is-ghost`,onClick:onInfo,"aria-haspopup":`dialog`},`Visa details`))))}

// The visa popup, shared by every country tile and every listed visa card: photo
// header, a strip of key facts with the price and Apply, then the details.
// Opening it never moves the cards behind it (Saravanan, 2026-12-22).
function FmtVisaSheet({cc,name,place,img,facts,price,priceNote,apply,onClose,mode,children}){let ref=(0,x.useRef)(null);
 (0,x.useEffect)(()=>{let k=e=>{e.key===`Escape`&&onClose()};document.addEventListener(`keydown`,k);let bs=document.body.style,ov=bs.overflow,pr=bs.paddingRight,sw=window.innerWidth-document.documentElement.clientWidth;bs.overflow=`hidden`;sw>0&&(bs.paddingRight=`${sw}px`);ref.current&&ref.current.focus();
  return()=>{document.removeEventListener(`keydown`,k);bs.overflow=ov;bs.paddingRight=pr}},[]);
 return(0,S.createPortal)(fmtH(`div`,{className:`fsp-vi-back`,onClick:e=>{e.target===e.currentTarget&&onClose()}},
  fmtH(`div`,{className:`fsp-vi${mode===`apply`?` is-apply`:``}`,role:`dialog`,"aria-modal":`true`,"aria-label":`${name} visa ${mode===`apply`?`application`:`details`}`,tabIndex:-1,ref,"data-testid":`fsp-visa-info`,"data-mode":mode||`details`},
   fmtH(`div`,{className:`fsp-vi-media${img?``:` is-art`}`},img?fmtH(`img`,{...img,alt:place?`${place}, ${name}`:name}):fmtH(`img`,{src:fmtArtFor(name,`visa`),alt:``,"data-fsp-art":`1`}),
    fmtH(`button`,{type:`button`,className:`fsp-vi-x`,onClick:onClose,"aria-label":`Close`},`✕`),
    fmtH(`div`,{className:`fsp-vi-over`},fmtH(`h2`,{},fmtH(FmtFlag,{cc,big:!0}),`${name} visa`),fmtH(`span`,{},`For Indian passport holders`))),
   fmtH(`div`,{className:`fsp-vi-sum`,"data-testid":`fsp-vi-sum`},
    fmtH(`dl`,{className:`fsp-vi-facts`},facts.filter(f=>f[1]).map(([k,v,ic])=>fmtH(`div`,{key:k},fmtH(`dt`,{},fmtH(`span`,{"aria-hidden":`true`},ic),k),fmtH(`dd`,{},v)))),
    fmtH(`div`,{className:`fsp-vi-buy`},price&&fmtH(`div`,{className:`fsp-vi-price`},fmtH(`strong`,{},price),priceNote&&fmtH(`small`,{},priceNote)),apply)),
   fmtH(`div`,{className:`fsp-vi-body`},children))),document.body)}
function FmtVisaDocs({cc,name,productId,children}){return fmtH(`section`,{className:`fsp-vi-sec`},
 fmtH(`div`,{className:`fsp-vi-sec-h`},fmtH(`h3`,{},`Documents you will need`),fmtH(FmtVisaChecklistBtn,{cc,name,productId})),children)}
function FmtVisaDosDonts({notes}){return fmtH(`section`,{className:`fsp-vi-sec`},fmtH(`h3`,{},`Do's and don'ts`),fmtH(`div`,{className:`fsp-vi-dd`},
 fmtH(`ul`,{className:`fsp-visa-inc`},FMT_VISA_DOS.concat(notes||[]).map((t,i)=>fmtH(`li`,{key:i},t))),
 fmtH(`ul`,{className:`fsp-visa-exc`},FMT_VISA_DONTS.map((t,i)=>fmtH(`li`,{key:i},t)))))}

// Details for a country we process but do not list with a price yet: visa
// types, documents and notes from /visa-info/<cc>.json; Apply starts with our visa desk.
function FmtVisaInfo({r:r,onClose:onClose}){let[d,setD]=(0,x.useState)(null),[err,setErr]=(0,x.useState)(!1),[applying,setApplying]=(0,x.useState)(!1),user=Xs(e=>e.auth.user),fees=useFmtVisaFees(),svc=fmtVisaServiceFee(fees,r.cc),vq=fmtVisaQuote(fees,r.cc),label=r.short.replace(/ \(.*/,``),body=(0,x.useRef)(null);
 (0,x.useEffect)(()=>{let ok=!0;fetch(`/visa-info/${r.cc.toLowerCase()}.json`).then(rs=>rs.ok?rs.json():Promise.reject()).then(j=>{ok&&setD(j)}).catch(()=>{ok&&setErr(!0)});return()=>{ok=!1}},[r.cc]);
 let img=fmtVisaImg(r,`(max-width: 640px) 100vw, 860px`),types=d?.types||[],docs=d?.docs||[],notes=d?.notes||[],t0=types[0]||{},
  kinds=[...new Set(types.map(t=>t.kind).filter(Boolean))].join(` / `),
  facts=[[`Visa`,kinds||fmtVisaMeta(r)||null,`🛂`],[`Processing`,t0.processing||null,`⏱️`],[`Stay`,t0.stay||null,`🗓️`],[`Validity`,t0.validity||null,`📅`]],
  desk=`/contact-us?topic=visa&country=${encodeURIComponent(r.name)}`,
  apply=fmtH(`button`,{type:`button`,className:`fsp-btn`,"data-testid":`fsp-vi-apply`,onClick:()=>{setApplying(!0);setTimeout(()=>body.current&&body.current.closest(`.fsp-vi-back`)?.scrollTo({top:0}),30)}},`Apply now`);
 return fmtH(FmtVisaSheet,{cc:r.cc,name:label,place:r.place,img,facts,price:vq?fmtVInr(vq.total):svc?`₹${svc.toLocaleString(`en-IN`)} + GST`:null,priceNote:vq?`per traveller: ${fmtVisaSplitLine(vq)}`:svc?`our service charge, plus the embassy visa fee`:null,apply:applying?fmtH(`button`,{type:`button`,className:`fsp-visa-more`,onClick:()=>setApplying(!1)},`Details & documents`):apply,onClose,mode:applying?`apply`:null},
  fmtH(`div`,{ref:body,className:`fsp-vi-anchor`}),
  applying&&!user&&fmtH(`section`,{className:`fsp-vi-sec fsp-vi-apply`},fmtH(FmtQuickSignup,{cc:r.cc,country:r.name,note:`Our visa desk will contact you to start your ${label} visa. Your details create your account so you can follow the application.`})),
  applying&&user&&fmtH(`p`,{className:`fsp-vi-ok`,"data-testid":`fsp-vi-applied`},`✓ Thanks${user.name?`, ${user.name.split(` `)[0]}`:``}. Tell our visa desk your travel dates and they will start your ${label} visa. `,fmtH(Mn,{to:desk,onClick:onClose},`Send travel dates`)),
  !applying&&!d&&!err&&fmtH(`p`,{className:`fsp-vi-load`},`Loading visa details…`),
  !applying&&err&&fmtH(`p`,{},`Visa details for ${label} are being updated. Our visa desk will tell you the visa types, fees and documents.`),
  !applying&&types.length>0&&fmtH(`section`,{className:`fsp-vi-sec`},fmtH(`h3`,{},types.length>1?`Visa types (${types.length})`:`Visa type`),
   fmtH(`div`,{className:`fsp-vi-types`},types.map((t,i)=>fmtH(`div`,{key:i,className:`fsp-vi-type`},
    fmtH(`div`,{className:`fsp-vi-type-h`},fmtH(`strong`,{},t.name),t.kind&&fmtH(`span`,{className:`fsp-vi-tag`},t.kind)),
    fmtH(`dl`,{},[[`Entry`,t.entry],[`Stay`,t.stay],[`Validity`,t.validity],[`Processing`,t.processing]].filter(f=>f[1]).map(([k,v])=>fmtH(`div`,{key:k},fmtH(`dt`,{},k),fmtH(`dd`,{},v)))))))),
  !applying&&docs.length>0&&fmtH(FmtVisaDocs,{cc:r.cc,name:label},docs.map((g,i)=>fmtH(`div`,{key:i,className:`fsp-vi-docs`},g.title&&fmtH(`h4`,{},g.title),
   fmtH(`ul`,{className:`fsp-visa-docs`},g.items.map((it,j)=>fmtH(`li`,{key:j},fmtH(`span`,{"aria-hidden":`true`},fmtDocIcon(it.name)),fmtH(`div`,{},fmtH(`strong`,{},it.name,it.optional?fmtH(`em`,{},` (if applicable)`):null),it.note&&fmtH(`small`,{},it.note)))))))),
  !applying&&fmtH(FmtVisaDosDonts,{notes}),
  fmtH(FmtVisaTerms,{}),
  !applying&&fmtH(`p`,{className:`fsp-visa-note`},`Visa rules, fees and processing times are set by each country and can change without notice. Our visa desk confirms the latest rules, fees and documents before you pay.`))}
var FMT_VISA_DOS=[`Apply well before your travel date: at least 2–4 weeks for sticker visas and about a week for e-visas.`,`Keep your passport valid for at least 6 months after your return date, with 2 or more blank pages.`,`Give true, complete details that match your passport exactly, and clear colour scans of every document.`,`Book refundable flights and hotels until your visa is granted.`];
var FMT_VISA_DONTS=[`Don't book non-refundable tickets or travel before the visa is issued.`,`Don't submit fake, edited or borrowed documents (bank statements, letters, bookings): this leads to refusal and can lead to a ban.`,`Don't overstay or work on a tourist visa.`,`Don't rely on an estimated date: the embassy can take longer or ask for more documents.`];

function FmtVisaCard({p:p,open:open,onDetails:onDetails,applying:applying,onApply:onApply,Apply:Apply}){
 let wd=fmtWorkDays(p.processing_time_label),eta=wd?fmtAddWorkDays(wd):null,vp=fmtVisaPlace(p.destination_country,p.destination_country_name),vimg=fmtVisaImg(vp),art=fmtArtFor(`${p.destination_country_name} ${p.destination_country}`,`visa`),
  price=`₹${Number(p.sell_price||0).toLocaleString(`en-IN`)}`,docs=p.documents_required||[],inc=p.included_services||[],exc=p.excluded_services||[],
  facts=[[`Visa type`,p.visa_type],[`Entry`,p.entry_type&&`${p.entry_type[0].toUpperCase()}${p.entry_type.slice(1)} entry`],[`Length of stay`,p.stay_days&&`Up to ${p.stay_days} days`],[`Validity`,p.validity_days&&`${p.validity_days} days`],[`Processing time`,p.processing_time_label&&p.processing_time_label.replace(/^in\s+/i,``)]].filter(f=>f[1]),
  steps=[[`Apply and upload documents`,`Today`],[`Documents checked by our visa desk`,wd?fspDayLabel(fmtAddWorkDays(1)):`Within 1 working day`],[`Filed with the embassy or e-visa portal`,wd?fspDayLabel(fmtAddWorkDays(Math.min(2,wd))):`After the check`],[`Decision expected`,eta?`By ${fspDayLabel(eta)} (estimate)`:`As per the embassy`]];
 return fmtH(`article`,{className:`fsp-visa`,"data-testid":`fsp-visa-card`,"data-place":p.destination_country_name},
  fmtH(`div`,{className:`fsp-visa-media`},vimg?fmtH(`img`,{...vimg,alt:vp.place?`${vp.place}, ${p.destination_country_name}`:p.destination_country_name,loading:`lazy`,decoding:`async`}):fmtH(`img`,{src:art,alt:p.destination_country_name,loading:`lazy`}),

   fmtH(`div`,{className:`fsp-visa-over`},fmtH(`h3`,{},fmtH(FmtFlag,{cc:p.destination_country,big:!0}),p.destination_country_name),fmtH(`span`,{},p.visa_type,vimg&&vp&&vp.place?` · ${vp.place}`:``))),
  fmtH(`div`,{className:`fsp-visa-body`},
   eta&&fmtH(`p`,{className:`fsp-visa-eta`},fmtH(`span`,{"aria-hidden":`true`},`🗓️`),fmtH(`span`,{},`Estimated by `,fmtH(`strong`,{},fspDayLabel(eta)),` if you apply today`)),
   fmtH(`ul`,{className:`fsp-visa-facts`},facts.filter(f=>f[0]!==`Visa type`).map(([k,v])=>fmtH(`li`,{key:k},fmtH(`small`,{},k),fmtH(`strong`,{},v)))),
   fmtH(`div`,{className:`fsp-visa-foot`},
    fmtH(`div`,{},fmtH(`strong`,{className:`fsp-visa-price`},price),fmtH(`small`,{},`per traveller`),
     p.visa_fee!=null&&fmtH(`dl`,{className:`fsp-visa-split`,"data-testid":`fsp-visa-split`},
      fmtH(`div`,{},fmtH(`dt`,{},`Visa fee`),fmtH(`dd`,{},`₹${Number(p.visa_fee).toLocaleString(`en-IN`)}`)),
      fmtH(`div`,{},fmtH(`dt`,{},`FyndMyTrip charge`),fmtH(`dd`,{},`₹${Number(p.our_service_fee||0).toLocaleString(`en-IN`)}`)),
      Number(p.gst_amount)>0&&fmtH(`div`,{},fmtH(`dt`,{},`GST${p.gst_percent?` (${Number(p.gst_percent)}%)`:``} on our charge`),fmtH(`dd`,{},`₹${Number(p.gst_amount).toLocaleString(`en-IN`)}`)))),
    fmtH(`div`,{className:`fsp-visa-btns`},
     fmtH(`button`,{type:`button`,className:`fsp-visa-more`,onClick:onDetails,"aria-expanded":!!open},`Details & documents`),
     fmtH(`button`,{type:`button`,className:`fsp-btn`,onClick:onApply,"aria-haspopup":`dialog`},`Apply now`)))),
   // Apply opens the application in the same popup as the details, so the card and the grid never change size (Saravanan, 2026-12-23).
   applying&&Apply&&fmtH(FmtVisaSheet,{cc:p.destination_country,name:p.destination_country_name,place:vp&&vp.place,img:fmtVisaImg(vp,`(max-width: 640px) 100vw, 860px`),onClose:onApply,mode:`apply`,
    facts:[[`Visa`,p.visa_type,`🛂`],[`Processing`,p.processing_time_label&&p.processing_time_label.replace(/^in\s+/i,``),`⏱️`]],price,priceNote:p.visa_fee!=null?`per traveller: ${Number(p.visa_fee)>0?`visa fee ${fmtVInr(p.visa_fee)}`:`no visa fee`} + FyndMyTrip charge ${fmtVInr(p.our_service_fee)} + GST ${fmtVInr(p.gst_amount)}`:`per traveller`,
    apply:fmtH(`button`,{type:`button`,className:`fsp-visa-more`,onClick:()=>{onApply();open||onDetails()}},`Details & documents`)},
    fmtH(`section`,{className:`fsp-vi-sec fsp-vi-apply`},fmtH(`h3`,{},`Apply for your ${p.destination_country_name} visa`),fmtH(Apply,{product:p})),fmtH(FmtVisaTerms,{})),
   open&&fmtH(FmtVisaSheet,{cc:p.destination_country,name:p.destination_country_name,place:vp&&vp.place,img:fmtVisaImg(vp,`(max-width: 640px) 100vw, 860px`),onClose:onDetails,
    facts:[[`Visa`,p.visa_type,`🛂`],[`Processing`,p.processing_time_label&&p.processing_time_label.replace(/^in\s+/i,``),`⏱️`],[`Stay`,p.stay_days&&`Up to ${p.stay_days} days`,`🗓️`],[`Validity`,p.validity_days&&`${p.validity_days} days`,`📅`]],
    price,priceNote:`per traveller${p.visa_fee!=null?`: ${Number(p.visa_fee)>0?`visa fee ${fmtVInr(p.visa_fee)}`:`no visa fee`} + FyndMyTrip charge ${fmtVInr(p.our_service_fee)} + GST ${fmtVInr(p.gst_amount)}`:``}`,
    apply:fmtH(`button`,{type:`button`,className:`fsp-btn`,"data-testid":`fsp-vi-apply`,onClick:()=>{onDetails();applying||onApply()}},`Apply now`)},
    eta&&fmtH(`p`,{className:`fsp-visa-eta`},fmtH(`span`,{"aria-hidden":`true`},`🗓️`),fmtH(`span`,{},`Estimated by `,fmtH(`strong`,{},fspDayLabel(eta)),` if you apply today`)),
    fmtH(`section`,{className:`fsp-vi-sec`},fmtH(`h3`,{},`How your application moves`),
     fmtH(`ol`,{className:`fsp-visa-tl`},steps.map(([t,d],i)=>fmtH(`li`,{key:i},fmtH(`strong`,{},t),fmtH(`small`,{},d)))),
     fmtH(`p`,{className:`fsp-visa-note`},`Dates are estimates in working days. The embassy or immigration office decides every application and can ask for more documents or time.`)),
    docs.length>0&&fmtH(FmtVisaDocs,{cc:p.destination_country,name:p.destination_country_name,productId:p.id},fmtH(`ul`,{className:`fsp-visa-docs`},docs.map((d,i)=>fmtH(`li`,{key:i},fmtH(`span`,{"aria-hidden":`true`},fmtDocIcon(d)),d)))),
    (inc.length>0||exc.length>0)&&fmtH(`section`,{className:`fsp-vi-sec`},fmtH(`h3`,{},`What our service covers`),fmtH(`div`,{className:`fsp-vi-dd`},
     inc.length>0&&fmtH(`ul`,{className:`fsp-visa-inc`},inc.map((d,i)=>fmtH(`li`,{key:i},d))),
     exc.length>0&&fmtH(`ul`,{className:`fsp-visa-exc`},exc.map((d,i)=>fmtH(`li`,{key:i},d))))),
   fmtH(FmtVisaTerms,{})))}

// ---- Results as a card grid (default) or a list; the choice is remembered per service.
function fmtViewGet(k){try{return localStorage.getItem(`fsp-view-${k}`)||`grid`}catch(e){return `grid`}}
// Long lists load more as the traveller scrolls (no pages): a marker under the list asks for the
// next batch when it comes into view, and stops once every result is shown.
function FmtResultList({k:k,n:n,total:tot,more:more,busy:busy,children:c}){let[v,setV]=(0,x.useState)(()=>fmtViewGet(k)),end=(0,x.useRef)(null),
 left=more&&tot>n;
 (0,x.useEffect)(()=>{let el=end.current;if(!el||!left||busy||typeof IntersectionObserver===`undefined`)return;
  let io=new IntersectionObserver(es=>{es.some(e=>e.isIntersecting)&&more()},{rootMargin:`600px 0px`});io.observe(el);return()=>io.disconnect()},[left,busy,n]);
 let pick=w=>{setV(w);try{localStorage.setItem(`fsp-view-${k}`,w)}catch(e){}},label={hotel:[`hotel`,`hotels`],holiday:[`package`,`packages`],visa:[`visa`,`visas`]}[k]||[`result`,`results`];
 return fmtH(`div`,{className:`fsp-rl`,"data-testid":`fsp-results-${k}`},
  n>0&&fmtH(`div`,{className:`fsp-rl-bar`},fmtH(`span`,{"data-testid":`fsp-rl-count`},tot>n?`Showing ${n} of ${tot} ${label[1]}`:`${n} ${label[n===1?0:1]}`),
   fmtH(`div`,{className:`fsp-rl-tog`,role:`group`,"aria-label":`View as`},
    [[`grid`,`▦`,`Grid`],[`list`,`☰`,`List`]].map(([w,i,t])=>fmtH(`button`,{key:w,type:`button`,"aria-pressed":v===w,className:v===w?`is-on`:``,onClick:()=>pick(w)},fmtH(`span`,{"aria-hidden":`true`},i),t)))),
  fmtH(`div`,{className:`fsp-rl-items is-${v}`,"data-view":v},c),
  left&&fmtH(`div`,{ref:end,className:`fsp-rl-more`},fmtH(`button`,{type:`button`,"data-testid":`fsp-rl-more`,disabled:!!busy,onClick:more},busy?`Loading more ${label[1]}…`:`Show ${Math.min(12,tot-n)} more ${label[Math.min(12,tot-n)===1?0:1]}`)),
  more&&n>0&&tot<=n&&tot>12&&fmtH(`p`,{className:`fsp-rl-end`,"data-testid":`fsp-rl-end`},`All ${tot} ${label[1]} shown`))}
function FmtPkgCard({p:p,Link:L}){let img=(`card_photo` in p?p.card_photo:fmtPkgFreePhotos(p)[0])||fmtArtFor(`${p.name} ${p.destination_city||``} ${p.category||``}`),inc=fmtPkgIncluded(p),
 price=`₹${Number(p.sell_price||0).toLocaleString(`en-IN`)}`,stops=String(p.route_summary||``).split(/\s*[-–→,]\s*/).filter(Boolean);
 return fmtH(`article`,{className:`fsp-pc`,"data-testid":`fsp-package-card`,"data-place":`${p.destination_city||``} ${p.name}`},
  fmtH(`div`,{className:`fsp-pc-img`},fmtH(`img`,{src:img,alt:p.name,loading:`lazy`,...fmtImgSet(img)}),
   fmtH(`span`,{className:`fsp-badge is-solid`},`${p.duration_nights}N / ${p.duration_days}D`),p.is_fixed_departure&&fmtH(`span`,{className:`fsp-badge is-gold fsp-pc-fd`},`Fixed departure`)),
  fmtH(`div`,{className:`fsp-pc-body`},
   p.category&&fmtH(`span`,{className:`fsp-pc-cat`},p.category),
   fmtH(`h3`,{className:`fsp-pc-name`},p.name),
   stops.length>0&&fmtH(`p`,{className:`fsp-pc-route`},stops.join(` → `)),
   fmtH(FmtHdCardDeps,{p}),
   // The full inclusions list stays on the package page (View details), not on the card.
   inc.length>0&&fmtH(`ul`,{className:`fsp-pc-inc`},inc.map(([,i,t])=>fmtH(`li`,{key:t},fmtH(`span`,{"aria-hidden":`true`},i),t)))),
  fmtH(`div`,{className:`fsp-pc-price`},fmtH(`small`,{},`Starts from`),fmtH(`strong`,{},price),fmtH(`small`,{},`per person`),
   fmtH(L,{to:`/packages/${p.slug}`,className:`fsp-btn`},`View details`)))}

// ---- Fixed departures (DMC style): travel-date search, next departures on
// result cards, booking window / book-by / travel period on the package page.
function fmtHdD(d,y){if(!d)return ``;let t=new Date(`${String(d).slice(0,10)}T00:00:00`);return isNaN(t)?String(d):t.toLocaleDateString(`en-IN`,y?{day:`numeric`,month:`short`,year:`numeric`}:{day:`numeric`,month:`short`})}
function fmtHdRs(v){return `₹${Math.round(Number(v||0)).toLocaleString(`en-IN`)}`}
function fmtHdFacts(p){let w=p.booking_window||{},out=[],deps=(p.departures||[]).filter(d=>d.available);
 if(deps.length)out.push([`Next departure`,`${fmtHdD(deps[0].date,1)}${deps.length>1?` · ${deps.length} dates`:``}`]);
 else if(p.is_fixed_departure&&p.valid_from)out.push([`Departures`,`${fmtHdD(p.valid_from,1)} – ${fmtHdD(p.valid_to,1)}`]);
 if(!p.is_fixed_departure&&(w.travel_from||w.travel_until))out.push([`Travel between`,`${w.travel_from?fmtHdD(w.travel_from,1):`Now`} – ${w.travel_until?fmtHdD(w.travel_until,1):`any time`}`]);
 if(w.book_until)out.push([`Book by`,fmtHdD(w.book_until,1)]);else if(w.book_from)out.push([`Bookings open`,fmtHdD(w.book_from,1)]);
 if(w.cutoff_days)out.push([`Book ahead`,`At least ${w.cutoff_days} days before travel`]);
 return out}
function FmtHdCardDeps({p:p}){let deps=p.next_departures||[],w=p.booking_window||{};
 if(!deps.length&&!w.book_until)return null;
 return fmtH(`div`,{className:`fsp-hd`,"data-testid":`fsp-pc-departures`},
  deps.length>0&&fmtH(`div`,{className:`fsp-hd-row`},fmtH(`span`,{className:`fsp-hd-h`},`Departures`),
   deps.map(d=>fmtH(`span`,{key:d.date,className:`fsp-hd-chip is-${d.status||`available`}`,title:d.book_by?`Book by ${fmtHdD(d.book_by,1)}`:``},fmtH(`strong`,{},fmtHdD(d.date)),
    d.status===`filling_fast`&&d.seats_left!=null?fmtH(`small`,{},`${d.seats_left} left`):d.status===`sold_out`?fmtH(`small`,{},`Sold out`):d.status===`closed`?fmtH(`small`,{},`Closed`):null)),
   p.departure_count>deps.length&&fmtH(`span`,{className:`fsp-hd-more`},`+${p.departure_count-deps.length} more`)),
  w.book_until&&fmtH(`p`,{className:`fsp-hd-by`},`Book by ${fmtHdD(w.book_until,1)}`))}
function fmtHdMonths(){let out=[],d=new Date();d.setDate(1);for(let i=0;i<12;i++){out.push([`${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,`0`)}`,d.toLocaleDateString(`en-IN`,{month:`short`,year:`2-digit`})]);d.setMonth(d.getMonth()+1)}return out}
function FmtHdDates({w:w,set:set,fixed:fixed,setFixed:setFixed}){let today=new Date().toISOString().slice(0,10),months=fmtHdMonths(),
 pick=m=>set(w.month===m?{travel_from:``,travel_to:``,month:``}:{travel_from:``,travel_to:``,month:m}),
 date=(k,v)=>set({...w,month:``,[k]:v});
 return fmtH(`div`,{className:`fsp-hd-search`,"data-testid":`fsp-holiday-dates`},
  fmtH(`div`,{className:`fsp-hd-fields`},
   fmtH(`label`,{},fmtH(`span`,{},`Travel from`),fmtH(`input`,{type:`date`,min:today,value:w.travel_from||``,onChange:e=>date(`travel_from`,e.target.value),"data-testid":`hd-travel-from`})),
   fmtH(`label`,{},fmtH(`span`,{},`Travel to`),fmtH(`input`,{type:`date`,min:w.travel_from||today,value:w.travel_to||``,onChange:e=>date(`travel_to`,e.target.value),"data-testid":`hd-travel-to`})),
   (w.travel_from||w.travel_to||w.month)&&fmtH(`button`,{type:`button`,className:`fsp-hd-clear`,onClick:()=>set({travel_from:``,travel_to:``,month:``})},`Any dates`)),
  fmtH(`div`,{className:`fsp-hd-months`,role:`group`,"aria-label":`Travel month`},
   fmtH(`button`,{type:`button`,"aria-pressed":!!fixed,className:`fsp-hd-m is-fd${fixed?` is-on`:``}`,onClick:()=>setFixed(!fixed),"data-testid":`hd-fixed`},`Fixed departures`),
   months.map(([m,l])=>fmtH(`button`,{key:m,type:`button`,"aria-pressed":w.month===m,className:`fsp-hd-m${w.month===m?` is-on`:``}`,onClick:()=>pick(m)},l))))}
