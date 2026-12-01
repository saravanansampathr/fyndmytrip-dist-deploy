/* ===== Holiday & group pricing (spliced into the portal bundle by patch_holiday_pricing.py) ===== */
var fmtHpModes=[[`fixed`,`Fixed price`,`One price all year (base price and occupancy prices on the package).`],[`monthly`,`Month-wise`,`A different price for each month, e.g. peak December, low June.`],[`seasonal`,`Seasonal / date range`,`Prices for date ranges: seasons, festivals, or a new tariff from a date.`],[`departures`,`Fixed departures`,`Sold only on listed departure dates, each with its own price and seats.`]];
var fmtHpOcc=[[`adult_sharing_net`,`Adult twin`],[`adult_single_net`,`Single`],[`child_with_bed_net`,`Child + bed`],[`child_without_bed_net`,`Child no bed`],[`infant_net`,`Infant`]];
var fmtHpMonths=[`Jan`,`Feb`,`Mar`,`Apr`,`May`,`Jun`,`Jul`,`Aug`,`Sep`,`Oct`,`Nov`,`Dec`];
var fmtHpTypes={month:`Month`,season:`Season / dates`,departure:`Departure`};
function fmtHpRs(v){return v==null||v===``?`–`:`₹`+Number(v).toLocaleString(`en-IN`,{maximumFractionDigits:0})}
function fmtHpSell(net,mk){let n=Number(net);return n>0?n*(1+Number(mk||0)/100):null}
function fmtHpDate(d){try{return new Date(d+`T00:00:00`).toLocaleDateString(`en-IN`,{day:`numeric`,month:`short`,year:`numeric`})}catch{return d}}
function fmtHpTomorrow(){return new Date(Date.now()+864e5).toISOString().slice(0,10)}
var fmtHpSm=`rounded-md border border-slate-300 px-2 py-1 text-sm`;
/* --- customer side: package page --- */
function FmtHolidayDatePricing({pkg:B,date:o,setDate:s,quote:Q}){
if(!B)return null;let cal=B.price_calendar||[],dep=B.departures||[],offers=B.group_offers||[],gp=Q&&Q.group_pricing;
let pickMonth=m=>{let t=fmtHpTomorrow();s(m<=t.slice(0,7)?t:m+`-01`)};
return fmtAsH(`div`,{className:`space-y-3`,"data-testid":`holiday-date-pricing`},
Q&&Q.available===!1&&fmtAsH(`p`,{className:`rounded-md bg-red-50 p-2 text-sm text-red-700`,"data-testid":`hp-unavailable`},Q.unavailable_reason),
Q&&Q.rate&&fmtAsH(`p`,{className:`rounded-md bg-sky-50 p-2 text-xs text-sky-800`,"data-testid":`hp-rate`},`Price for ${fmtHpDate(o)}: `,Q.rate.label),
gp&&fmtAsH(`p`,{className:`rounded-md bg-emerald-50 p-2 text-sm text-emerald-800`,"data-testid":`hp-group-saving`},`Group price applied (${gp.size_label}, ${gp.offer}): you save ${fmtHpRs(gp.saving)}`),
dep.length>0&&fmtAsH(`div`,{},fmtAsH(`p`,{className:`mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500`},`Departure dates`),
fmtAsH(`div`,{className:`flex flex-wrap gap-2`,"data-testid":`hp-departures`},...dep.slice(0,12).map(d=>fmtAsH(`button`,{key:d.date,type:`button`,disabled:!d.available,onClick:()=>s(d.date),className:`rounded-md border px-2 py-1 text-left text-xs ${o===d.date?`border-brand-teal bg-teal-50`:`border-slate-200 bg-white hover:bg-slate-50`} disabled:opacity-40`},fmtAsH(`span`,{className:`block font-semibold text-slate-800`},fmtHpDate(d.date)),fmtAsH(`span`,{className:`block text-slate-600`},d.available?fmtHpRs(d.price)+(d.seats_left!=null?` · ${d.seats_left} seats`:``):`Sold out`))))),
cal.some(c=>c.from_price)&&fmtAsH(`div`,{},fmtAsH(`p`,{className:`mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500`},`Price by month (per person from)`),
fmtAsH(`div`,{className:`grid grid-cols-3 gap-1`,"data-testid":`hp-calendar`},...cal.map(c=>{let low=Math.min(...cal.filter(x=>x.from_price).map(x=>Number(x.from_price)));return fmtAsH(`button`,{key:c.month,type:`button`,disabled:!c.from_price,onClick:()=>pickMonth(c.month),title:(c.notes||[]).join(`, `),className:`rounded border px-1 py-1 text-center text-xs ${o&&o.slice(0,7)===c.month?`border-brand-teal bg-teal-50`:`border-slate-200`} ${c.from_price&&Number(c.from_price)===low?`text-emerald-700`:`text-slate-700`} disabled:opacity-40`},fmtAsH(`span`,{className:`block text-slate-500`},c.label),fmtAsH(`span`,{className:`block font-semibold`},c.from_price?fmtHpRs(c.from_price):`–`))}))),
offers.length>0&&fmtAsH(`div`,{className:`rounded-md border border-amber-200 bg-amber-50 p-2 text-xs text-amber-900`,"data-testid":`hp-group-offers`},fmtAsH(`p`,{className:`font-semibold`},`Travelling as a group?`),...offers.map(g=>fmtAsH(`p`,{key:g.id},`${g.size_label}: ${g.offer}`))))}
/* --- admin: holiday rates --- */
function fmtHpBlankRate(type,pkg){let d=fmtHpTomorrow(),now=new Date();return{rate_type:type,label:``,month:type===`month`?now.getMonth()+1:``,year:``,start_date:type===`month`?``:d,end_date:type===`season`?d:``,adult_sharing_net:pkg?.net_price||``,adult_single_net:``,child_with_bed_net:``,child_without_bed_net:``,infant_net:``,markup_percent:``,seats:type===`departure`?20:``,stop_sale:!1,is_active:!0}}
function fmtHpRow(r){let o={...r};for(let k of [`adult_single_net`,`child_with_bed_net`,`child_without_bed_net`,`infant_net`,`markup_percent`,`seats`,`year`,`label`,`start_date`,`end_date`,`month`])if(o[k]===``||o[k]==null)o[k]=null;if(o.rate_type===`month`)o.month=Number(o.month);return o}
function FmtHolidayRatesTab(){
let[pid,setPid]=(0,x.useState)(``),[pkg,setPkg]=(0,x.useState)(null),[mode,setMode]=(0,x.useState)(`fixed`),[rates,setRates]=(0,x.useState)([]),[m,setM]=(0,x.useState)(null),[adj,setAdj]=(0,x.useState)({mode:`percent`,value:`5`,apply_to:`all`,from_date:``}),[am,setAm]=(0,x.useState)(null),[tick,setTick]=(0,x.useState)(0);
let lq=zi({queryKey:[`fmt-hp-packages`],queryFn:async()=>(await K.get(`/holiday-packages`,{params:{per_page:500}})).data.data});
let hq=zi({queryKey:[`fmt-hp-history`,pid,tick],queryFn:async()=>(await K.get(`/holiday-packages/${pid}/price-history`)).data.data,enabled:!!pid});
let pq=zi({queryKey:[`fmt-hp-public`,pkg?.slug,tick],queryFn:async()=>(await K.get(`/packages/${pkg.slug}`)).data.data,enabled:!!pkg&&pkg.status===`active`,retry:!1});
async function load(id){setPid(id);setM(null);if(!id){setPkg(null);return}let d=(await K.get(`/holiday-packages/${id}`)).data.data;setPkg(d);setMode(d.pricing_mode||`fixed`);setRates((d.rates||[]).map(r=>({...r,start_date:r.start_date?String(r.start_date).slice(0,10):``,end_date:r.end_date?String(r.end_date).slice(0,10):``,month:r.month??``,year:r.year??``,label:r.label??``,seats:r.seats??``,markup_percent:r.markup_percent??``,adult_single_net:r.adult_single_net??``,child_with_bed_net:r.child_with_bed_net??``,child_without_bed_net:r.child_without_bed_net??``,infant_net:r.infant_net??``})))}
let set=(i,k,v)=>setRates(rs=>rs.map((r,j)=>j===i?{...r,[k]:v}:r));
let add=t=>setRates(rs=>[...rs,fmtHpBlankRate(t,pkg)]);
let fill12=()=>setRates(rs=>{let have=new Set(rs.filter(r=>r.rate_type===`month`&&!r.year).map(r=>Number(r.month)));return[...rs,...fmtHpMonths.map((_,i)=>i+1).filter(n=>!have.has(n)).map(n=>({...fmtHpBlankRate(`month`,pkg),month:n}))]});
let save=fmtP2Save(async()=>{let p=pkg;await K.put(`/holiday-packages/${p.id}`,{name:p.name,package_type:p.package_type,booking_scope:p.booking_scope,duration_nights:p.duration_nights,duration_days:p.duration_days,net_price:p.net_price,markup_percent:p.markup_percent,pricing_mode:mode,rates:rates.map(fmtHpRow)});await load(p.id);setTick(t=>t+1)},setM,`Prices saved. Customers see them on the next search.`);
let adjust=fmtP2Save(async()=>{if(!confirm(`Change prices by ${adj.value}${adj.mode===`percent`?`%`:` (amount)`}? This is kept in the price history.`))throw Error(`Not changed.`);await K.post(`/holiday-packages/${pkg.id}/adjust-prices`,{...adj,value:Number(adj.value),from_date:adj.from_date||void 0});await load(pkg.id);setTick(t=>t+1)},setAm,`Prices adjusted.`);
let list=lq.data||[],mk=pkg?.markup_percent;
let cell=(i,k,w,type)=>fmtAsH(`input`,{className:fmtHpSm,style:{width:w||`6rem`},type:type||`number`,value:rates[i][k]??``,onChange:e=>set(i,k,e.target.value),"aria-label":k});
return fmtAsH(`div`,{className:`space-y-5`},
fmtP2Card(fmtP2Title(`Holiday package prices`),fmtP2Note(`Pick a package, choose how it is priced, and add month, season or departure prices. Enter the supplier's net price per person; your markup (package markup unless you set one on the row) gives the selling price. Children and infants left empty are priced from the adult price (child with bed 75%, without bed 50%, infant 10%).`),
fmtAsField(`Package`,fmtP2Sel(pid,v=>load(v),[[``,list.length?`Choose a package…`:`No packages yet: add one in Manage packages`],...list.map(p=>[String(p.id),`${p.name}${p.status!==`active`?` (${p.status})`:``}`])])),
pkg&&fmtAsH(`p`,{className:`text-sm text-slate-600`},`Base price: ${fmtHpRs(pkg.net_price)} net + ${pkg.markup_percent}% = ${fmtHpRs(pkg.sell_price)} per adult. Used on any date no rate below covers.`)),
pkg&&fmtP2Card(fmtP2Title(`How is this package priced?`),
fmtAsH(`div`,{className:`grid gap-2 sm:grid-cols-2 lg:grid-cols-4`,"data-testid":`hp-modes`},...fmtHpModes.map(([v,l,h])=>fmtAsH(`label`,{key:v,className:`flex cursor-pointer gap-2 rounded-lg border p-3 text-sm ${mode===v?`border-brand-teal bg-teal-50`:`border-slate-200`}`},fmtAsH(`input`,{type:`radio`,name:`hp-mode`,checked:mode===v,onChange:()=>setMode(v),className:`mt-1`,"data-testid":`hp-mode-${v}`}),fmtAsH(`span`,{},fmtAsH(`span`,{className:`block font-semibold`},l),fmtAsH(`span`,{className:`block text-xs text-slate-600`},h))))),
fmtP2Row(fmtAsH(J,{variant:`secondary`,onClick:()=>add(`month`),"data-testid":`hp-add-month`},`+ Month price`),fmtAsH(J,{variant:`secondary`,onClick:fill12},`Fill all 12 months`),fmtAsH(J,{variant:`secondary`,onClick:()=>add(`season`),"data-testid":`hp-add-season`},`+ Season / date range`),fmtAsH(J,{variant:`secondary`,onClick:()=>add(`departure`),"data-testid":`hp-add-departure`},`+ Departure date`)),
rates.length===0?fmtP2Note(mode===`fixed`?`No dated prices: the base price applies every day.`:`Add prices with the buttons above.`):
fmtAsH(`div`,{className:`overflow-x-auto`},fmtAsH(`table`,{className:`min-w-full text-sm`,"data-testid":`hp-rates`},
fmtAsH(`thead`,{},fmtAsH(`tr`,{className:`text-left text-xs text-slate-500`},...[`Type`,`Name`,`When`,...fmtHpOcc.map(o=>o[1]+` net`),`Markup %`,`Sells at (adult)`,`Seats`,`Stop sale`,`On`,``].map(h=>fmtAsH(`th`,{key:h,className:`py-1 pr-2 whitespace-nowrap`},h)))),
fmtAsH(`tbody`,{},...rates.map((r,i)=>fmtAsH(`tr`,{key:r.id||`n${i}`,className:`border-t border-slate-100 align-top`},
fmtAsH(`td`,{className:`py-1 pr-2 whitespace-nowrap`},fmtHpTypes[r.rate_type]),
fmtAsH(`td`,{className:`py-1 pr-2`},cell(i,`label`,`8rem`,`text`)),
fmtAsH(`td`,{className:`py-1 pr-2 whitespace-nowrap`},r.rate_type===`month`?fmtAsH(`span`,{className:`flex gap-1`},fmtAsH(`select`,{className:fmtHpSm,value:r.month,onChange:e=>set(i,`month`,e.target.value)},...fmtHpMonths.map((n,k)=>(0,U.jsx)(`option`,{value:k+1,children:n},k))),fmtAsH(`input`,{className:fmtHpSm,style:{width:`5.5rem`},type:`number`,placeholder:`Every year`,value:r.year,onChange:e=>set(i,`year`,e.target.value)})):r.rate_type===`season`?fmtAsH(`span`,{className:`flex gap-1`},cell(i,`start_date`,`9rem`,`date`),cell(i,`end_date`,`9rem`,`date`)):cell(i,`start_date`,`9rem`,`date`)),
...fmtHpOcc.map(([k])=>fmtAsH(`td`,{key:k,className:`py-1 pr-2`},cell(i,k))),
fmtAsH(`td`,{className:`py-1 pr-2`},fmtAsH(`input`,{className:fmtHpSm,style:{width:`4.5rem`},type:`number`,placeholder:String(mk??``),value:r.markup_percent,onChange:e=>set(i,`markup_percent`,e.target.value)})),
fmtAsH(`td`,{className:`py-1 pr-2 whitespace-nowrap font-medium text-brand-navy`},fmtHpRs(fmtHpSell(r.adult_sharing_net,r.markup_percent!==``?r.markup_percent:mk))),
fmtAsH(`td`,{className:`py-1 pr-2`},r.rate_type===`departure`?cell(i,`seats`,`4.5rem`):`–`),
fmtAsH(`td`,{className:`py-1 pr-2 text-center`},fmtAsH(`input`,{type:`checkbox`,checked:!!r.stop_sale,onChange:e=>set(i,`stop_sale`,e.target.checked),"aria-label":`Stop sale`})),
fmtAsH(`td`,{className:`py-1 pr-2 text-center`},fmtAsH(`input`,{type:`checkbox`,checked:r.is_active!==!1,onChange:e=>set(i,`is_active`,e.target.checked),"aria-label":`Active`})),
fmtAsH(`td`,{className:`py-1`},fmtAsH(`button`,{type:`button`,className:`text-red-600 hover:underline`,onClick:()=>setRates(rs=>rs.filter((_,j)=>j!==i)),"aria-label":`Remove`},`✕`))))))),
fmtP2Note(`When several prices cover a date: a departure beats a season, a shorter season beats a longer one, a season beats a month, and a month for one year beats every year.`),
fmtP2Row(fmtAsH(J,{onClick:save,"data-testid":`hp-save`},`Save prices`),fmtAsMsg(m))),
pkg&&fmtP2Card(fmtP2Title(`Change prices (from time to time)`),fmtP2Note(`Raise or lower prices in one go, e.g. +8% from 1 April when the hotel tariff changes. Every change is kept in the price history.`),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`},
fmtAsField(`By`,fmtP2Sel(adj.mode,v=>setAdj(a=>({...a,mode:v})),[[`percent`,`Percentage`],[`amount`,`Amount (₹ per person)`]])),
fmtAsField(`Value (negative to lower)`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:adj.value,onChange:e=>setAdj(a=>({...a,value:e.target.value})),"data-testid":`hp-adjust-value`})),
fmtAsField(`Apply to`,fmtP2Sel(adj.apply_to,v=>setAdj(a=>({...a,apply_to:v})),[[`all`,`Base price and all rates`],[`base`,`Base and occupancy prices`],[`rates`,`Dated rates only`]])),
fmtAsField(`Rates from date (optional)`,fmtAsH(`input`,{className:fmtAsIn,type:`date`,value:adj.from_date,onChange:e=>setAdj(a=>({...a,from_date:e.target.value}))}))),
fmtP2Row(fmtAsH(J,{variant:`secondary`,onClick:adjust,"data-testid":`hp-adjust`},`Apply price change`),fmtAsMsg(am))),
pkg&&pq.data&&fmtP2Card(fmtP2Title(`What customers see`),fmtP2Note(`Lowest adult price per month on the package page (after margin), and upcoming departures.`),(0,U.jsx)(FmtHolidayDatePricing,{pkg:pq.data,date:``,setDate:()=>{},quote:null})),
pkg&&pkg.status!==`active`&&fmtP2Card(fmtP2Note(`This package is ${pkg.status}: customers cannot see it until it is active.`)),
pkg&&fmtP2Card(fmtP2Title(`Price history`),fmtAsH(`div`,{"data-testid":`hp-history`},fmtP2Table((hq.data||[]).map(h=>({...h,who:h.user?.name||`System`,old:fmtHpVals(h.old_values),new:fmtHpVals(h.new_values)})),[[`created_at`,`When`],[`who`,`By`],[`label`,`Change`],[`old`,`Before`],[`new`,`After`]]))))}
function fmtHpVals(v){if(!v)return`–`;return Object.entries(v).filter(([k])=>k!==`when`).map(([k,x])=>`${k.replace(/_net$/,``).replace(/_/g,` `)}: ${x}`).join(`, `)}
/* --- admin: group pricing --- */
var fmtGpCatalog=[`holiday`,`visa`];
function fmtGpBlank(){return{name:``,module:`all`,product_id:``,min_pax:10,max_pax:``,price_type:`percent`,value:5,applies_to_role:`all`,booking_scope:`both`,travel_from:``,travel_until:``,valid_until:``,is_active:!0,tenant_id:``}}
function FmtGroupPricingTab(){
let[f,setF]=(0,x.useState)(fmtGpBlank),[edit,setEdit]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null),[pv,setPv]=(0,x.useState)({module:`flight`,group_size:12,price_per_person:5000,cost_per_person:4500}),[pr,setPr]=(0,x.useState)(null);
let lq=zi({queryKey:[`fmt-group-pricing`],queryFn:async()=>(await K.get(`/group-pricing`)).data});
let o=lq.data?.options||{},rows=lq.data?.data||[],set=(k,v)=>setF(p=>({...p,[k]:v}));
let cat=fmtGpCatalog.includes(f.module),types=(o.price_types||[]).filter(t=>cat||!t.value.startsWith(`fixed`));
let products=f.module===`holiday`?(o.packages||[]).map(p=>[String(p.id),p.name]):f.module===`visa`?(o.visa_products||[]).map(p=>[String(p.id),p.name]):[];
let save=fmtP2Save(async()=>{let b={...f};for(let k of [`product_id`,`max_pax`,`travel_from`,`travel_until`,`valid_until`,`tenant_id`])if(b[k]===``)b[k]=null;edit?await K.put(`/group-pricing/${edit}`,b):await K.post(`/group-pricing`,b);setF(fmtGpBlank());setEdit(null);await lq.refetch()},setM,`Group price saved.`);
async function remove(r){if(!confirm(`Delete "${r.name}"?`))return;try{await K.delete(`/group-pricing/${r.id}`);setM({ok:!0,text:`Deleted.`});lq.refetch()}catch(e){setM({ok:!1,text:q(e)})}}
function startEdit(r){setEdit(r.id);setF({...fmtGpBlank(),...r,product_id:r.product_id?String(r.product_id):``,max_pax:r.max_pax??``,travel_from:r.travel_from?String(r.travel_from).slice(0,10):``,travel_until:r.travel_until?String(r.travel_until).slice(0,10):``,valid_until:r.valid_until?String(r.valid_until).slice(0,10):``,tenant_id:String(r.tenant_id)});window.scrollTo&&window.scrollTo({top:0,behavior:`smooth`})}
async function preview(){setPr(null);try{setPr((await K.post(`/group-pricing/preview`,{...pv,group_size:Number(pv.group_size),price_per_person:Number(pv.price_per_person),cost_per_person:Number(pv.cost_per_person||0)})).data.data)}catch(e){setPr({error:q(e)})}}
let modLabel=v=>(o.modules||[]).find(x=>x.value===v)?.label||v;
return fmtAsH(`div`,{className:`space-y-5`},
o.can_manage!==!1&&fmtP2Card(fmtP2Title(edit?`Edit group price`:`New group price`),fmtP2Note(`Give groups a better price by size, e.g. 10–19 travellers 5% off, 20+ travellers 8% off. On flights, buses, hotels and other supplier services the saving comes out of your margin and never goes below the supplier's price. On holidays and visas you can also set a fixed group price per traveller or for the group.`),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-2 lg:grid-cols-4`,"data-testid":`gp-form`},
fmtAsField(`Name customers see`,fmtAsH(`input`,{className:fmtAsIn,value:f.name,placeholder:`e.g. Group of 10+`,onChange:e=>set(`name`,e.target.value),"data-testid":`gp-name`})),
fmtAsField(`Service`,fmtP2Sel(f.module,v=>setF(p=>({...p,module:v,product_id:``,price_type:fmtGpCatalog.includes(v)||!p.price_type.startsWith(`fixed`)?p.price_type:`percent`})),(o.modules||[]).map(x=>[x.value,x.label]))),
products.length>0&&fmtAsField(f.module===`holiday`?`Package (optional)`:`Visa (optional)`,fmtP2Sel(f.product_id,v=>set(`product_id`,v),[[``,`All`],...products])),
fmtAsField(`Group size from`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,min:2,value:f.min_pax,onChange:e=>set(`min_pax`,e.target.value),"data-testid":`gp-min`})),
fmtAsField(`to (empty = no limit)`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:f.max_pax,onChange:e=>set(`max_pax`,e.target.value)})),
fmtAsField(`Price`,fmtP2Sel(f.price_type,v=>set(`price_type`,v),types.map(t=>[t.value,t.label]))),
fmtAsField(f.price_type===`percent`?`Percent`:`Amount (₹)`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:f.value,onChange:e=>set(`value`,e.target.value),"data-testid":`gp-value`})),
fmtAsField(`For`,fmtP2Sel(f.applies_to_role,v=>set(`applies_to_role`,v),(o.audiences||[]).map(x=>[x.value,x.label]))),
fmtAsField(`Domestic / international`,fmtP2Sel(f.booking_scope,v=>set(`booking_scope`,v),[[`both`,`Both`],[`domestic`,`Domestic`],[`international`,`International`]])),
fmtAsField(`Travel from`,fmtAsH(`input`,{className:fmtAsIn,type:`date`,value:f.travel_from,onChange:e=>set(`travel_from`,e.target.value)})),
fmtAsField(`Travel until`,fmtAsH(`input`,{className:fmtAsIn,type:`date`,value:f.travel_until,onChange:e=>set(`travel_until`,e.target.value)})),
fmtAsField(`Offer ends (booking date)`,fmtAsH(`input`,{className:fmtAsIn,type:`date`,value:f.valid_until,onChange:e=>set(`valid_until`,e.target.value)})),
(o.owner_tenants||[]).length>1&&fmtAsField(`Account`,fmtP2Sel(f.tenant_id,v=>set(`tenant_id`,v),[[``,`Main account`],...(o.owner_tenants||[]).map(t=>[String(t.id),`${t.name} (${t.type})`])]))),
fmtAsH(`label`,{className:`flex items-center gap-2 text-sm`},fmtAsH(`input`,{type:`checkbox`,checked:!!f.is_active,onChange:e=>set(`is_active`,e.target.checked)}),`Active`),
fmtP2Row(fmtAsH(J,{onClick:save,"data-testid":`gp-save`},edit?`Save changes`:`Add group price`),edit&&fmtAsH(J,{variant:`secondary`,onClick:()=>{setEdit(null);setF(fmtGpBlank())}},`Cancel`),fmtAsMsg(m))),
fmtP2Card(fmtP2Title(`Group prices`),fmtP2Note(`The account nearest to the customer with a matching group price wins (a partner's own beats the main account's); within an account a package/visa price beats a service price, which beats an all-services price.`),
fmtAsH(`div`,{"data-testid":`gp-list`},fmtP2Table(rows.map(r=>({...r,svc:modLabel(r.module)+(r.product_name?` · ${r.product_name}`:``),owner_name:r.owner?.name,dates:[r.travel_from&&`from ${String(r.travel_from).slice(0,10)}`,r.travel_until&&`until ${String(r.travel_until).slice(0,10)}`].filter(Boolean).join(` `)||`Any date`,on:r.is_active?`Yes`:`No`})),[[`name`,`Name`],[`svc`,`Service`],[`size_label`,`Group size`],[`offer`,`Price`],[`applies_to_role`,`For`],[`dates`,`Travel`],[`owner_name`,`Account`],[`on`,`Active`]],r=>fmtP2Row(fmtAsH(`button`,{type:`button`,className:`text-brand-teal-dark hover:underline`,onClick:()=>startEdit(r)},`Edit`),fmtAsH(`button`,{type:`button`,className:`text-red-600 hover:underline`,onClick:()=>remove(r)},`Delete`))))),
fmtP2Card(fmtP2Title(`Try a group price`),fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-5`},
fmtAsField(`Service`,fmtP2Sel(pv.module,v=>setPv(p=>({...p,module:v})),(o.modules||[]).filter(x=>x.value!==`all`).map(x=>[x.value,x.label]))),
fmtAsField(`Group size`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:pv.group_size,onChange:e=>setPv(p=>({...p,group_size:e.target.value})),"data-testid":`gp-pv-size`})),
fmtAsField(`Price per person`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:pv.price_per_person,onChange:e=>setPv(p=>({...p,price_per_person:e.target.value}))})),
fmtAsField(`Supplier cost per person`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:pv.cost_per_person,onChange:e=>setPv(p=>({...p,cost_per_person:e.target.value}))})),
fmtAsH(`div`,{className:`flex items-end`},fmtAsH(J,{onClick:preview,"data-testid":`gp-preview`},`Calculate`))),
pr&&(pr.error?fmtAsMsg({ok:!1,text:pr.error}):fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-4`,"data-testid":`gp-preview-result`},fmtAcTile(`Group price`,pr.slab?pr.slab.name:`None`,pr.slab?`${pr.slab.size_label} · ${pr.slab.offer}`:`No group price for this size`),fmtAcTile(`Before`,fmtHpRs(pr.total_before),``),fmtAcTile(`Saving`,fmtHpRs(pr.saving),pr.capped_at_cost?`Capped: never below supplier cost`:``),fmtAcTile(`Group pays`,fmtHpRs(pr.total_after),`${fmtHpRs(pr.per_person_after)} per person`)))))}
function FmtHolidayPricingPage(){
kY(`Holiday & group pricing`);
let[tab,setTab]=(0,x.useState)(()=>{try{return localStorage.getItem(`fmt-hp-tab`)||`holiday`}catch{return`holiday`}});
let go=t=>{setTab(t);try{localStorage.setItem(`fmt-hp-tab`,t)}catch{}};
return fmtAsH(`div`,{className:`mx-auto max-w-7xl space-y-5`,"data-testid":`holiday-pricing-page`},
fmtAsH(`div`,{},fmtAsH(`h1`,{className:`text-2xl font-bold text-brand-navy`},`Holiday & group pricing`),fmtAsH(`p`,{className:`text-sm text-slate-600`},`Holiday packages priced fixed, month-wise, by season or by fixed departure, with full price history; and group prices by group size for flights, buses, hotels, holidays, visa and every other service.`)),
fmtAsH(`div`,{className:`flex flex-wrap gap-2`,role:`tablist`},...[[`holiday`,`Holiday package prices`],[`group`,`Group pricing (all services)`]].map(([k,l])=>fmtAsH(`button`,{key:k,type:`button`,role:`tab`,"aria-selected":tab===k,onClick:()=>go(k),"data-testid":`hp-tab-${k}`,className:`rounded-full border px-3 py-1.5 text-sm ${tab===k?`border-brand-navy bg-brand-navy text-white`:`border-slate-300 bg-white text-slate-700 hover:bg-slate-50`}`},l))),
tab===`holiday`?(0,U.jsx)(FmtHolidayRatesTab,{}):(0,U.jsx)(FmtGroupPricingTab,{}))}
/* --- group requests for every service --- */
var fmtGrMods=[[`flight`,`Flights`],[`bus`,`Bus`],[`holiday`,`Holiday package`],[`visa`,`Visa`],[`cab`,`Cabs`],[`cruise`,`Cruise`],[`activity`,`Activities`],[`insurance`,`Insurance`],[`other`,`Other`]];
function FmtGroupModulePicker({module:md,setModule:sm,product:pd,setProduct:sp}){
let pq=zi({queryKey:[`fmt-gr-products`,md],queryFn:async()=>md===`holiday`?(await K.get(`/packages`,{params:{per_page:100}})).data.data.map(p=>[p.slug,p.name]):(await K.get(`/visa`,{params:{per_page:100}})).data.data.map(v=>[String(v.id),`${v.destination_country_name} ${v.visa_type}`]),enabled:md===`holiday`||md===`visa`});
return fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-2`},fmtAsField(`Service`,fmtP2Sel(md,v=>{sm(v);sp(``)},fmtGrMods),`Hotels have their own group page (rooming list).`),(md===`holiday`||md===`visa`)&&fmtAsField(md===`holiday`?`Package`:`Visa`,fmtP2Sel(pd,sp,[[``,`Choose (optional)…`],...(pq.data||[])]),`We'll suggest a group price from the price list.`))}
function FmtGroupExtras({g}){
let s=g.suggested_quote,l=g.quote_lines||[];if(!s&&!l.length)return null;
return fmtAsH(`div`,{className:`space-y-2`},s&&fmtAsH(`div`,{className:`rounded-md border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900`,"data-testid":`gr-suggested`},fmtAsH(`p`,{className:`font-semibold`},`Suggested from the price list: ${fmtHpRs(s.per_person)} per person · ${fmtHpRs(s.total)} total`),fmtAsH(`p`,{className:`text-xs`},[s.rate,s.group&&`group price ${s.group}`,s.note].filter(Boolean).join(` · `))),
l.length>0&&fmtAsH(`table`,{className:`w-full text-sm`,"data-testid":`gr-lines`},fmtAsH(`tbody`,{},...l.map((x,i)=>fmtAsH(`tr`,{key:i,className:`border-t border-slate-100`},fmtAsH(`td`,{className:`py-1`},x.label),fmtAsH(`td`,{className:`py-1 text-right`},`${x.quantity} × ${fmtHpRs(x.unit_price)}`),fmtAsH(`td`,{className:`py-1 text-right font-medium`},fmtHpRs(x.quantity*x.unit_price)))))))}
function FmtGroupQuoteForm({g,onDone:t,onError:n}){
let s=g.suggested_quote,d7=new Date(Date.now()+7*864e5).toISOString().slice(0,10),d14=new Date(Date.now()+14*864e5).toISOString().slice(0,10);
let[byLines,setBy]=(0,x.useState)(!1),[f,setF]=(0,x.useState)({quoted_fare_per_pax:s?s.per_person:``,deposit_amount:``,fare_hold_expires_at:d7,name_list_deadline:d14,quote_remarks:``}),[lines,setLines]=(0,x.useState)([{label:`Adult`,quantity:g.passenger_count,unit_price:s?s.per_person:``}]),[busy,setBusy]=(0,x.useState)(!1);
let total=byLines?lines.reduce((a,l)=>a+Number(l.quantity||0)*Number(l.unit_price||0),0):Number(f.quoted_fare_per_pax||0)*g.passenger_count;
let setL=(i,k,v)=>setLines(ls=>ls.map((l,j)=>j===i?{...l,[k]:v}:l));
async function send(){setBusy(!0);try{let b={deposit_amount:Number(f.deposit_amount),fare_hold_expires_at:f.fare_hold_expires_at,name_list_deadline:f.name_list_deadline,quote_remarks:f.quote_remarks||void 0};byLines?b.quote_lines=lines.map(l=>({label:l.label,quantity:Number(l.quantity),unit_price:Number(l.unit_price)})):Object.assign(b,{quoted_fare_per_pax:Number(f.quoted_fare_per_pax),quoted_total_fare:Number(total.toFixed(2)),pricing_basis:`per_person`});await K.post(`/group-bookings/${g.id}/quote`,b);t()}catch(e){n(q(e))}finally{setBusy(!1)}}
return fmtAsH(`div`,{className:`space-y-3 rounded-md border border-slate-200 p-3`,"data-testid":`gr-quote-form`},fmtAsH(`div`,{className:`text-sm font-medium text-slate-700`},`Quote this request`),
fmtAsH(`div`,{className:`flex gap-2`},...[[!1,`One price per person`],[!0,`Price lines (adult, child, single…)`]].map(([v,l])=>fmtAsH(`button`,{key:l,type:`button`,onClick:()=>setBy(v),className:`rounded-md border px-3 py-1.5 text-sm ${byLines===v?`border-brand-teal bg-brand-teal/10 text-brand-teal-dark`:`border-slate-300 text-slate-600`}`},l))),
byLines?fmtAsH(`div`,{className:`space-y-2`},...lines.map((l,i)=>fmtAsH(`div`,{key:i,className:`flex flex-wrap gap-2`},fmtAsH(`input`,{className:fmtHpSm,placeholder:`Line`,value:l.label,onChange:e=>setL(i,`label`,e.target.value)}),fmtAsH(`input`,{className:fmtHpSm,style:{width:`5rem`},type:`number`,value:l.quantity,onChange:e=>setL(i,`quantity`,e.target.value),"aria-label":`Quantity`}),fmtAsH(`input`,{className:fmtHpSm,style:{width:`8rem`},type:`number`,placeholder:`Price each`,value:l.unit_price,onChange:e=>setL(i,`unit_price`,e.target.value),"aria-label":`Price each`}),fmtAsH(`button`,{type:`button`,className:`text-red-600`,onClick:()=>setLines(ls=>ls.filter((_,j)=>j!==i))},`✕`))),fmtAsH(`button`,{type:`button`,className:`text-sm text-brand-teal-dark hover:underline`,onClick:()=>setLines(ls=>[...ls,{label:``,quantity:1,unit_price:``}])},`+ Add line`)):
fmtAsField(`Price per person`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:f.quoted_fare_per_pax,onChange:e=>setF(p=>({...p,quoted_fare_per_pax:e.target.value})),"data-testid":`gr-per-person`})),
fmtAsH(`p`,{className:`text-sm font-semibold text-brand-navy`},`Total: ${fmtHpRs(total)} for ${g.passenger_count} travellers`),
fmtAsH(`div`,{className:`grid gap-3 sm:grid-cols-3`},fmtAsField(`Deposit now`,fmtAsH(`input`,{className:fmtAsIn,type:`number`,value:f.deposit_amount,onChange:e=>setF(p=>({...p,deposit_amount:e.target.value})),"data-testid":`gr-deposit`})),fmtAsField(`Price held until`,fmtAsH(`input`,{className:fmtAsIn,type:`date`,value:f.fare_hold_expires_at,onChange:e=>setF(p=>({...p,fare_hold_expires_at:e.target.value}))})),fmtAsField(`Names due by`,fmtAsH(`input`,{className:fmtAsIn,type:`date`,value:f.name_list_deadline,onChange:e=>setF(p=>({...p,name_list_deadline:e.target.value}))}))),
fmtAsField(`Note to the requester (optional)`,fmtAsH(`input`,{className:fmtAsIn,value:f.quote_remarks,onChange:e=>setF(p=>({...p,quote_remarks:e.target.value}))})),
fmtAsH(J,{onClick:send,disabled:busy,"data-testid":`gr-send-quote`},busy?`Sending…`:`Send quote`))}
