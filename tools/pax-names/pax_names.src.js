/* fyndmytrip single-name passengers layer (Dec 31 2026).
   A passport with only one name: the traveller ticks the box, types that one name,
   and the first / last name boxes are filled the way the airline of the flight wants
   (FNU, LNU, the same name twice, the title...). Rules come from Admin → Airline name
   rules (GET /flights/name-rules). The server fills the names again for each flight
   (backend/app/Domains/Travellers/Services/SingleNameService.php), so what the airline
   gets always follows the rule. Same steps as storefront/js/pax-names.js and
   mobile/src/singleName.ts. */
const FMT_NAME_UAE=[`DXB`,`DWC`,`AUH`,`SHJ`,`RKT`,`FJR`,`AAN`];
const FMT_NAME_TITLE={Mr:`MR`,Mrs:`MRS`,Ms:`MS`,Miss:`MISS`,Master:`MSTR`,Dr:`DR`};
const FMT_NAME_FALLBACK={code:`*`,airline:`this airline`,no_surname:`fnu_first`,no_first_name:`fnu_first`,first_filler:`FNU`,last_filler:`LNU`,note:null};
let fmtNameRulesCache=null,fmtNameRulesWait=null;
function fmtNameRulesLoad(){if(fmtNameRulesCache)return Promise.resolve(fmtNameRulesCache);if(!fmtNameRulesWait)fmtNameRulesWait=K.get(`/flights/name-rules`).then(({data:r})=>{let m={};(r.data||[]).forEach(x=>{m[x.code]=x});m[`*`]=m[`*`]||r.default||FMT_NAME_FALLBACK;return fmtNameRulesCache=m}).catch(()=>{fmtNameRulesWait=null;return{"*":FMT_NAME_FALLBACK}});return fmtNameRulesWait}
function fmtNameAirline(segs){let s=(segs||[])[0]||{},c=String(s.airline_code||``).trim().toUpperCase();if(/^[A-Z0-9]{2,3}$/.test(c))return c;let m=/^\s*([A-Z0-9]{2})\s*-?\s*\d/i.exec(String(s.flight_number||``));return m?m[1].toUpperCase():null}
function fmtNameRule(rules,code){rules=rules||{};return rules[code||``]||rules[`*`]||FMT_NAME_FALLBACK}
function fmtNameClean(v){return String(v||``).replace(/\s+/g,` `).trim()}
function fmtNameOther(typed,name,rule){typed=fmtNameClean(typed);let f=[name,rule.first_filler||`FNU`,rule.last_filler||`LNU`,`FNU`,`LNU`,`MR`,`MRS`,`MS`].map(x=>String(x).toUpperCase());return f.includes(typed.toUpperCase())?``:typed}
/* [first, last] for one rule; the same steps as SingleNameService::fill(). */
function fmtNameFill(rule,kase,name,title,typedFirst,typedLast){let how=rule[kase]||`fnu_first`,t=FMT_NAME_TITLE[title]||`MR`,r;
if(how===`repeat`)r=[name,name];else if(how===`lnu_last`)r=[name,rule.last_filler||`LNU`];else if(how===`title_first`)r=[t,name];
else if(how===`other_name`)r=kase===`no_surname`?[name,fmtNameOther(typedLast,name,rule)]:[fmtNameOther(typedFirst,name,rule),name];else r=[rule.first_filler||`FNU`,name];
if(r[1].length===1)r[1]=r[1]+r[1];return r}
function fmtNameHow(rule,kase){let how=rule[kase]||`fnu_first`;return{repeat:`your name in both boxes`,fnu_first:`${rule.first_filler||`FNU`} as the first name and your name as the last name`,lnu_last:`your name as the first name and ${rule.last_filler||`LNU`} as the last name`,title_first:`your title (MR, MRS, MS) as the first name and your name as the last name`,other_name:kase===`no_surname`?`another name from your passport, such as your father's name, as the last name`:`another name from your passport, such as your father's name, as the first name`}[how]}
/* Which box the traveller still types for this rule (other_name), or null when both are filled for them. */
function fmtNameOpenBox(rule,kase){return(rule[kase]||``)!==`other_name`?null:kase===`no_surname`?`last`:`first`}
function fmtNameLocked(p,legs,box){if(!p||!p.name_case)return!1;let rule=fmtNameRule(fmtNameRulesCache,fmtNameAirline(legs&&legs[0]&&legs[0].offer&&legs[0].offer.segments));return fmtNameOpenBox(rule,p.name_case)!==box}
function fmtNameToUae(legs){return(legs||[]).some(l=>{let s=(l&&l.offer&&l.offer.segments)||[],e=s[s.length-1];return e&&FMT_NAME_UAE.includes(String(e.destination||``).toUpperCase())})}
/* Checked before the fare is held. */
function fmtNameCheck(list){for(let i=0;i<list.length;i++){let p=list[i];if(p.name_case&&!fmtNameClean(p.passport_name))return`Passenger ${i+1}: type the name exactly as it is printed in the passport.`}return null}
function FmtPaxNameCase({p,i,set,legs}){let[rules,setRules]=(0,x.useState)(fmtNameRulesCache);
(0,x.useEffect)(()=>{let on=!0;fmtNameRulesLoad().then(r=>{on&&setRules(r)});return()=>{on=!1}},[]);
let legInfo=(legs||[]).map((l,k)=>{let code=fmtNameAirline(l&&l.offer&&l.offer.segments),rule=fmtNameRule(rules,code),seg=((l&&l.offer&&l.offer.segments)||[])[0]||{};return{k,code,rule,name:rule.code!==`*`?rule.airline:(seg.carrier_or_provider||code||`this airline`)}});
let lead=legInfo[0]||{rule:FMT_NAME_FALLBACK,name:`this airline`},kase=p.name_case||``,name=fmtNameClean(p.passport_name);
/* Fill the boxes for the first flight whenever the name, title, case or rules change. */
(0,x.useEffect)(()=>{if(!kase||!name)return;let[f,l]=fmtNameFill(lead.rule,kase,name,p.title,p.first_name,p.last_name),ch={};if(f!==p.first_name)ch.first_name=f;if(l!==p.last_name)ch.last_name=l;Object.keys(ch).length&&set(i,ch)},[kase,name,p.title,rules,lead.code]);
let toggle=on=>set(i,on?{name_case:`no_surname`,passport_name:fmtNameClean(p.first_name||p.last_name)}:kase===`no_first_name`?{name_case:void 0,passport_name:void 0,first_name:``,last_name:name}:{name_case:void 0,passport_name:void 0,first_name:name,last_name:``});
let pick=k=>set(i,{name_case:k,passport_name:name||fmtNameClean(k===`no_surname`?p.first_name:p.last_name)});
let open=kase?fmtNameOpenBox(lead.rule,kase):null,uae=kase&&fmtNameToUae(legs);
let others=kase&&name?legInfo.slice(1).filter(o=>{let a=fmtNameFill(o.rule,kase,name,p.title,p.first_name,p.last_name),b=fmtNameFill(lead.rule,kase,name,p.title,p.first_name,p.last_name);return a.join(`/`)!==b.join(`/`)}):[];
let box={border:`1px solid #e2e8f0`,borderRadius:8,padding:`10px 12px`,background:`#f8fafc`};
return(0,U.jsxs)(`div`,{className:`space-y-2 text-sm`,"data-testid":`pax-single-${i}`,children:[
(0,U.jsxs)(`label`,{className:`inline-flex items-center gap-2 text-slate-700`,children:[(0,U.jsx)(`input`,{type:`checkbox`,checked:!!kase,onChange:e=>toggle(e.target.checked),"data-testid":`pax-single-toggle-${i}`,className:`h-4 w-4 rounded border-slate-300`}),`Passport has only one name (no surname or no first name)`]}),
kase&&(0,U.jsxs)(`div`,{style:box,className:`space-y-2`,children:[
(0,U.jsxs)(`div`,{className:`flex flex-wrap gap-4`,role:`radiogroup`,"aria-label":`Which name is missing`,children:[[`no_surname`,`Only a given name, no surname`],[`no_first_name`,`Only a surname, no given name`]].map(([k,l])=>(0,U.jsxs)(`label`,{className:`inline-flex items-center gap-2`,children:[(0,U.jsx)(`input`,{type:`radio`,name:`pax-single-case-${i}`,checked:kase===k,onChange:()=>pick(k),"data-testid":`pax-single-${k}-${i}`}),l]},k))}),
(0,U.jsx)(Y,{id:`single-name-${i}`,label:`Name exactly as in the passport`,value:p.passport_name||``,onChange:e=>set(i,{passport_name:e.target.value}),autoComplete:`off`}),
name&&(0,U.jsxs)(`p`,{className:`text-xs text-slate-600`,"data-testid":`pax-single-note-${i}`,children:[lead.name,` wants `,fmtNameHow(lead.rule,kase),`. `,open?`Type it in the ${open} name box above.`:(0,U.jsxs)(U.Fragment,{children:[`We fill it as First name `,(0,U.jsx)(`b`,{children:p.first_name||`…`}),`, Last name `,(0,U.jsx)(`b`,{children:p.last_name||`…`}),`.`]})]}),
others.map(o=>{let[f,l]=fmtNameFill(o.rule,kase,name,p.title,p.first_name,p.last_name);return(0,U.jsxs)(`p`,{className:`text-xs text-slate-600`,children:[o.k===legInfo.length-1&&legInfo.length===2?`Return flight`:`Flight ${o.k+1}`,` (`,o.name,`) gets `,(0,U.jsx)(`b`,{children:`${f} / ${l}`}),`. We send each airline its own format.`]},o.k)}),
lead.rule.note&&(0,U.jsx)(`p`,{className:`text-xs text-slate-500`,children:lead.rule.note}),
uae&&(0,U.jsx)(`p`,{className:`text-xs`,style:{color:`#92400e`},role:`alert`,"data-testid":`pax-single-uae-${i}`,children:`The UAE refuses entry to visitors whose passport shows only one name, unless another name is printed elsewhere in the passport or on the UAE visa. Passengers only changing planes in the UAE are not affected. Please check before you book.`})]})]})}
