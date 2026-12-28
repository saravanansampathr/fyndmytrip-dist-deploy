/* fyndmytrip search forms layer (Dec 25, 2026). Saravanan's list, laid out like MakeMyTrip:
   - Hotels: rooms with adults, children and each child's age; add room 2+ (room_occupancy).
   - Cabs: one way, round trip (return date and time), multi-stop (stops on the way), airport
     transfer; pickup time. The API prices the trip (App\Support\Search\CabTrip).
   - Cruises and holidays: adults, children and infants; holidays also trip length and hotel stars.
   Spliced into the compiled portal by patch_search_forms.py (after cruise-search, which this
   layer's FmtPaxMix also serves). The same code runs on desktop, phone browsers and every
   white-label site. The app has the same cards (mobile/src/components/SearchForm.tsx). */

// ---- shared: a tile that opens a small panel, closed by a click outside or Escape -------------
function useFsfPop(){let[open,setOpen]=x.useState(!1),ref=x.useRef(null);
 x.useEffect(()=>{if(!open)return;let out=e=>{ref.current&&!ref.current.contains(e.target)&&setOpen(!1)},esc=e=>{e.key===`Escape`&&setOpen(!1)};document.addEventListener(`mousedown`,out);document.addEventListener(`touchstart`,out);document.addEventListener(`keydown`,esc);return()=>{document.removeEventListener(`mousedown`,out);document.removeEventListener(`touchstart`,out);document.removeEventListener(`keydown`,esc)}},[open]);
 return[open,setOpen,ref]}
function FsfStep({label,sub,value,min,max,onChange,tid}){
 return fmtH(`div`,{className:`fsf-row`},fmtH(`span`,{},fmtH(`b`,{},label),sub?fmtH(`small`,{},sub):null),
  fmtH(`span`,{className:`fsf-step`},
   fmtH(`button`,{type:`button`,"aria-label":`Fewer ${label.toLowerCase()}`,disabled:value<=min,onClick:()=>onChange(value-1),"data-testid":tid?tid+`-minus`:void 0},`−`),
   fmtH(`output`,{"aria-live":`polite`,"data-testid":tid},value),
   fmtH(`button`,{type:`button`,"aria-label":`More ${label.toLowerCase()}`,disabled:value>=max,onClick:()=>onChange(value+1),"data-testid":tid?tid+`-plus`:void 0},`+`)))}
var FSF_AGES=Array.from({length:18},(_,i)=>i);
function fsfAgeLabel(a){return a===0?`Under 1`:`${a} yr${a>1?`s`:``}`}

// ---- hotels: rooms, adults, children, child ages ----------------------------------------------
function fmtRoomGuests(rs){return rs.reduce((t,r)=>t+r.adults+r.children,0)}
function fmtRoomsLabel(rs){let a=rs.reduce((t,r)=>t+r.adults,0),c=rs.reduce((t,r)=>t+r.children,0);return[`${rs.length} Room${rs.length>1?`s`:``}`,`${a} Adult${a>1?`s`:``}`,c?`${c} Child${c>1?`ren`:``}`:``].filter(Boolean).join(` · `)}
// A saved / linked search: its room_occupancy, or rooms + guests spread over the rooms.
function fmtRoomsFrom(t){let o=t&&t.room_occupancy;if(Array.isArray(o)&&o.length)return o.map(r=>({adults:Math.max(1,+r.adults||1),children:+r.children||0,ages:(r.child_ages||[]).map(a=>+a)}));
 let n=Math.max(1,+(t&&t.rooms)||1),g=Math.max(n,+(t&&t.guests)||2);return Array.from({length:n},(_,i)=>({adults:Math.floor(g/n)+(i<g%n?1:0),children:0,ages:[]}))}
function fmtRoomsBody(rs){return{rooms:rs.length,guests:fmtRoomGuests(rs),room_occupancy:rs.map(r=>({adults:r.adults,children:r.children,child_ages:r.ages.slice(0,r.children)}))}}
function fmtRoomsMissingAge(rs){let i=rs.findIndex(r=>r.ages.slice(0,r.children).some(a=>a<0));return i<0?``:`Please choose the age of every child in room ${i+1}.`}
function FmtRoomsPicker({rooms,onChange,maxRooms,maxGuests}){let[open,setOpen,ref]=useFsfPop(),miss=fmtRoomsMissingAge(rooms);
 let setRoom=(i,p)=>onChange(rooms.map((r,j)=>{if(j!==i)return r;let n={...r,...p};n.ages=Array.from({length:n.children},(_,k)=>r.ages[k]??-1);return n}));
 let total=fmtRoomGuests(rooms),ages=rooms.flatMap(r=>r.ages.slice(0,r.children)).filter(a=>a>=0);
 return fmtH(`div`,{className:`fsf-pick`+(open?` is-open`:``),ref,"data-testid":`hotel-rooms-picker`},
  fmtH(`button`,{type:`button`,className:`fsf-trig`,"aria-haspopup":`dialog`,"aria-expanded":open,onClick:()=>setOpen(o=>!o),"data-testid":`hotel-rooms-open`},
   fmtH(`b`,{},fmtRoomsLabel(rooms)),fmtH(`small`,{className:miss?`is-due`:``},miss?`Add child ages`:ages.length?`Child ages ${ages.map(a=>a===0?`<1`:a).join(`, `)}`:`Adults 12+, children 0-17`)),
  fmtH(`div`,{className:`fsf-pop fsf-pop-rooms`,role:`dialog`,"aria-label":`Rooms and guests`,hidden:!open},
   fmtH(`div`,{className:`fsf-rooms`},rooms.map((r,i)=>fmtH(`div`,{key:i,className:`fsf-room`,"data-testid":`hotel-room`},
    fmtH(`div`,{className:`fsf-room-h`},fmtH(`b`,{},`Room ${i+1}`),rooms.length>1?fmtH(`button`,{type:`button`,className:`fsf-link`,onClick:()=>onChange(rooms.filter((_,j)=>j!==i)),"data-testid":`hotel-room-remove`},`Remove`):null),
    fmtH(FsfStep,{label:`Adults`,sub:`12 years and above`,value:r.adults,min:1,max:8,onChange:n=>setRoom(i,{adults:n}),tid:`hotel-room-${i}-adults`}),
    fmtH(FsfStep,{label:`Children`,sub:`0 to 17 years`,value:r.children,min:0,max:4,onChange:n=>setRoom(i,{children:n}),tid:`hotel-room-${i}-children`}),
    r.children?fmtH(`div`,{className:`fsf-ages`},r.ages.slice(0,r.children).map((a,k)=>fmtH(`label`,{key:k},fmtH(`span`,{},`Child ${k+1} age`),
     fmtH(`select`,{value:a<0?``:String(a),required:!0,"data-testid":`hotel-room-${i}-age-${k}`,className:a<0?`is-due`:``,onChange:e=>onChange(rooms.map((x2,j)=>j===i?{...x2,ages:x2.ages.map((y,z)=>z===k?+e.target.value:y)}:x2))},
      fmtH(`option`,{value:``,disabled:!0},`Age`),FSF_AGES.map(n=>fmtH(`option`,{key:n,value:String(n)},fsfAgeLabel(n))))))):null))),
   rooms.length<maxRooms?fmtH(`button`,{type:`button`,className:`fsf-add`,onClick:()=>onChange([...rooms,{adults:2,children:0,ages:[]}]),"data-testid":`hotel-room-add`},`+ Add another room`):fmtH(`small`,{className:`fsf-muted`},`For more than ${maxRooms} rooms, send a group request.`),
   total>maxGuests?fmtH(`small`,{className:`fsf-err`},`Up to ${maxGuests} guests in one search.`):null,
   miss?fmtH(`small`,{className:`fsf-err`,role:`alert`},miss):null,
   fmtH(`button`,{type:`button`,className:`fsf-done`,disabled:!!miss||total>maxGuests,onClick:()=>setOpen(!1),"data-testid":`hotel-rooms-done`},`Done`)))}

// ---- adults, children, infants (cruises, holidays) -------------------------------------------
function fmtMixTotal(v){return(+v.adults||1)+(+v.children||0)+(+v.infants||0)}
function fmtMixLabel(v){let a=+v.adults||1,c=+v.children||0,i=+v.infants||0;return[`${a} Adult${a>1?`s`:``}`,c?`${c} Child${c>1?`ren`:``}`:``,i?`${i} Infant${i>1?`s`:``}`:``].filter(Boolean).join(` · `)}
function FmtPaxMix({value,onChange,max,tid}){let[open,setOpen,ref]=useFsfPop(),v={adults:+value.adults||1,children:+value.children||0,infants:+value.infants||0},left=max-fmtMixTotal(v);
 let set=p=>{let n={...v,...p};n.infants>n.adults&&(n.infants=n.adults);onChange(n)};
 return fmtH(`div`,{className:`fsf-pick`+(open?` is-open`:``),ref,"data-testid":tid||`pax-mix`},
  fmtH(`button`,{type:`button`,className:`fsf-trig`,"aria-haspopup":`dialog`,"aria-expanded":open,onClick:()=>setOpen(o=>!o),"data-testid":(tid||`pax-mix`)+`-open`},fmtH(`b`,{},fmtMixLabel(v)),fmtH(`small`,{},`${fmtMixTotal(v)} traveller${fmtMixTotal(v)>1?`s`:``}`)),
  fmtH(`div`,{className:`fsf-pop`,role:`dialog`,"aria-label":`Travellers`,hidden:!open},
   fmtH(FsfStep,{label:`Adults`,sub:`12 years and above`,value:v.adults,min:1,max:v.adults+left,onChange:n=>set({adults:n}),tid:(tid||`pax-mix`)+`-adults`}),
   fmtH(FsfStep,{label:`Children`,sub:`2 to 11 years`,value:v.children,min:0,max:v.children+left,onChange:n=>set({children:n}),tid:(tid||`pax-mix`)+`-children`}),
   fmtH(FsfStep,{label:`Infants`,sub:`Under 2, one per adult`,value:v.infants,min:0,max:Math.min(v.adults,v.infants+left),onChange:n=>set({infants:n}),tid:(tid||`pax-mix`)+`-infants`}),
   fmtH(`small`,{className:`fsf-muted`},`Up to ${max} travellers in one search.`),
   fmtH(`button`,{type:`button`,className:`fsf-done`,onClick:()=>setOpen(!1)},`Done`)))}

// ---- holidays: trip length, hotel stars, travellers --------------------------------------------
var FMT_HOL_NIGHTS=[[``,`Any length`],[`1-3`,`1-3 nights`],[`4-6`,`4-6 nights`],[`7-9`,`7-9 nights`],[`10+`,`10+ nights`]];
var FMT_HOL_STARS=[[``,`Any hotel`],[`3`,`3 star`],[`4`,`4 star`],[`5`,`5 star`]];
// The travellers picked on the list go with the package page (sessionStorage, this tab only).
function fmtHolPaxLoad(){try{let v=JSON.parse(sessionStorage.getItem(`fmt.holiday.pax`)||`null`);if(v&&v.adults)return v}catch{}return{adults:2,children:0,infants:0}}
function fmtHolPaxSave(v){try{sessionStorage.setItem(`fmt.holiday.pax`,JSON.stringify(v))}catch{}}
// The package page starts with one traveller row per adult, child and infant picked on the list.
function fmtHolFromPax(){let v=null;try{v=JSON.parse(sessionStorage.getItem(`fmt.holiday.pax`)||`null`)}catch{}if(!v||!v.adults)return[fmtHolNew()];let out=[];for(let i=0;i<(+v.adults||1);i++)out.push(fmtHolNew(`adult_sharing`));for(let i=0;i<(+v.children||0);i++)out.push(fmtHolNew(`child_with_bed`));for(let i=0;i<(+v.infants||0);i++)out.push(fmtHolNew(`infant`));return out}
function FmtHolExtra({nights,setNights,stars,setStars,pax,setPax}){
 let sel=(v,on,list,tid,label)=>fmtH(`select`,{value:v,onChange:e=>on(e.target.value),"data-testid":tid,"aria-label":label,className:`rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`},list.map(([k,l])=>fmtH(`option`,{key:k,value:k},l)));
 return[sel(nights,setNights,FMT_HOL_NIGHTS,`holiday-nights`,`Trip length`),sel(stars,setStars,FMT_HOL_STARS,`holiday-stars`,`Hotel`),
  fmtH(`div`,{key:`pax`,className:`fsf-hol-pax rounded-md border border-slate-300 bg-white px-3 py-1.5`},fmtH(FmtPaxMix,{value:pax,onChange:setPax,max:30,tid:`holiday-pax`}))]}

// ---- cabs: trip type, times, return, stops, airport --------------------------------------------
var FMT_CAB_TRIPS=[[`one_way`,`One way`],[`round_trip`,`Round trip`],[`multi_stop`,`Multi-stop`],[`airport_transfer`,`Airport`]];
function fmtCabDefault(){return{trip_type:`one_way`,pickup_time:`09:00`,return_date:``,return_time:`18:00`,stops:[],airport_direction:`to_airport`}}
function fmtCabFrom(t){let d=fmtCabDefault();if(!t)return d;return{...d,trip_type:FMT_CAB_TRIPS.some(([k])=>k===t.trip_type)?t.trip_type:`one_way`,pickup_time:t.pickup_time||d.pickup_time,return_date:t.return_date||``,return_time:t.return_time||d.return_time,stops:Array.isArray(t.stops)?t.stops:[],airport_direction:t.airport_direction||d.airport_direction}}
function fmtCabBody(c){let o={trip_type:c.trip_type,pickup_time:c.pickup_time||void 0};
 c.trip_type===`round_trip`&&(o.return_date=c.return_date||void 0,o.return_time=c.return_time||void 0);
 c.trip_type===`multi_stop`&&(o.stops=(c.stops||[]).map(s=>String(s||``).trim()).filter(Boolean));
 c.trip_type===`airport_transfer`&&(o.airport_direction=c.airport_direction||`to_airport`);return o}
function fmtCabCheck(c,date){if(c.trip_type===`round_trip`){if(!c.return_date)return`Please choose the return date for your round trip.`;if(`${c.return_date} ${c.return_time||`23:59`}`<=`${date} ${c.pickup_time||`00:00`}`)return`The return must be after the pickup.`}
 if(c.trip_type===`multi_stop`&&!(c.stops||[]).some(s=>String(s||``).trim()))return`Add at least one stop on the way, or choose One way.`;return``}
function fmtCabLabel(t){let h=v=>{if(!v)return``;let[a,b]=String(v).split(`:`).map(Number);return`${(a+11)%12+1}:${String(b).padStart(2,`0`)} ${a<12?`AM`:`PM`}`};
 return t.trip_type===`round_trip`?`Round trip, back ${fmtPaxFmt(t.return_date)}${t.return_time?` ${h(t.return_time)}`:``}`:t.trip_type===`multi_stop`?`Via ${(t.stops||[]).join(`, `)}`:t.trip_type===`airport_transfer`?(t.airport_direction===`from_airport`?`Airport pickup`:`Airport drop`):`One way`}
function FmtCabTrip({trip,set,date}){let c=trip,up=p=>set({...c,...p}),today=new Date().toISOString().slice(0,10);
 let inp=`w-full rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`;
 let field=(id,label,ctl)=>fmtH(`label`,{className:`fsf-cab-f`,htmlFor:id},fmtH(`span`,{},label),ctl);
 return fmtH(`div`,{className:`fsf-cab`,"data-testid":`cab-trip`},
  fmtH(FmtTripType,{value:c.trip_type,options:FMT_CAB_TRIPS,onChange:k=>up({trip_type:k})}),
  fmtH(`div`,{className:`fsf-cab-row`,"data-fsx-cal":`1`},
   field(`cab-pickup-time`,`Pickup time`,fmtH(`input`,{id:`cab-pickup-time`,type:`time`,step:900,value:c.pickup_time,onChange:e=>up({pickup_time:e.target.value}),className:inp,"data-testid":`cab-pickup-time`})),
   c.trip_type===`round_trip`?field(`cab-return-date`,`Return date`,fmtH(`input`,{id:`cab-return-date`,type:`date`,min:date||today,value:c.return_date,onChange:e=>up({return_date:e.target.value}),className:inp,"data-testid":`cab-return-date`})):null,
   c.trip_type===`round_trip`?field(`cab-return-time`,`Return time`,fmtH(`input`,{id:`cab-return-time`,type:`time`,step:900,value:c.return_time,onChange:e=>up({return_time:e.target.value}),className:inp,"data-testid":`cab-return-time`})):null,
   c.trip_type===`airport_transfer`?field(`cab-airport`,`Transfer`,fmtH(`select`,{id:`cab-airport`,value:c.airport_direction,onChange:e=>up({airport_direction:e.target.value}),className:inp,"data-testid":`cab-airport`},fmtH(`option`,{value:`to_airport`},`Drop at the airport`),fmtH(`option`,{value:`from_airport`},`Pickup from the airport`))):null),
  c.trip_type===`multi_stop`?fmtH(`div`,{className:`fsf-stops`,"data-testid":`cab-stops`},
   fmtH(`span`,{className:`fsf-stops-h`},`Stops on the way, in order`),
   (c.stops.length?c.stops:[``]).map((s,i)=>fmtH(`div`,{key:i,className:`fsf-stop`},fmtH(`input`,{type:`text`,value:s,placeholder:`Stop ${i+1}: town or place`,"aria-label":`Stop ${i+1}`,className:inp,"data-testid":`cab-stop`,onChange:e=>{let L=c.stops.length?[...c.stops]:[``];L[i]=e.target.value;up({stops:L})}}),
    c.stops.length>1?fmtH(`button`,{type:`button`,className:`fsf-link`,"aria-label":`Remove stop ${i+1}`,onClick:()=>up({stops:c.stops.filter((_,k)=>k!==i)})},`Remove`):null)),
   c.stops.length<5?fmtH(`button`,{type:`button`,className:`fsf-add`,onClick:()=>up({stops:[...(c.stops.length?c.stops:[``]),``]}),"data-testid":`cab-stop-add`},`+ Add a stop`):null):null)}
