/* fyndmytrip traveller rules layer: DOB limits per adult/child/infant,
   passport validity 6 months past the last travel date. Same numbers as
   backend/app/Support/TravellerRules.php. */
const FMT_PAX={adultMin:12,childMin:2,infantMax:2,passportMonths:6};
function fmtPaxIso(d){let z=new Date(d.getTime()-d.getTimezoneOffset()*6e4);return z.toISOString().slice(0,10)}
function fmtPaxToday(){return fmtPaxIso(new Date())}
function fmtPaxShift(iso,y,m,d){let t=new Date((iso||fmtPaxToday())+`T00:00:00`);let day=t.getDate();t.setDate(1);t.setFullYear(t.getFullYear()+(y||0));t.setMonth(t.getMonth()+(m||0));let last=new Date(t.getFullYear(),t.getMonth()+1,0).getDate();t.setDate(Math.min(day,last));t.setDate(t.getDate()+(d||0));return fmtPaxIso(t)}
function fmtPaxAge(dob,on){let b=new Date(dob+`T00:00:00`),d=new Date(on+`T00:00:00`),a=d.getFullYear()-b.getFullYear();if(d.getMonth()<b.getMonth()||(d.getMonth()===b.getMonth()&&d.getDate()<b.getDate()))a--;return a}
function fmtPaxFmt(iso){if(!iso)return``;let t=new Date(iso+`T00:00:00`);return t.toLocaleDateString(`en-GB`,{day:`numeric`,month:`short`,year:`numeric`})}
/* Allowed DOB window for a flight passenger type. Ages on the first travel
   date; an infant must still be under 2 on the last travel date. */
function fmtPaxDob(type,first,last){let today=fmtPaxToday(),yesterday=fmtPaxShift(today,0,0,-1);first=first||today;last=last||first;
if(type===`infant`){let max=yesterday;return{min:fmtPaxShift(last,-FMT_PAX.infantMax,0,1),max,hint:`Under 2 years on ${fmtPaxFmt(last)}`}}
if(type===`child`){let max=fmtPaxShift(first,-FMT_PAX.childMin);if(max>yesterday)max=yesterday;return{min:fmtPaxShift(first,-FMT_PAX.adultMin,0,1),max,hint:`2 to 11 years on ${fmtPaxFmt(first)}`}}
let max=fmtPaxShift(first,-FMT_PAX.adultMin);if(max>yesterday)max=yesterday;return{min:`1900-01-02`,max,hint:`12 years or older`}}
function fmtPaxMinExpiry(last){return fmtPaxShift(last||fmtPaxToday(),0,FMT_PAX.passportMonths)}
function fmtPaxDobProblem(type,dob,first,last){if(!dob)return type===`child`||type===`infant`?`date of birth is required for a ${type}`:null;let w=fmtPaxDob(type,first,last);
if(dob>=fmtPaxToday())return`date of birth can't be today or in the future`;
if(dob<w.min||dob>w.max)return type===`infant`?`an infant must be under 2 on every travel date (up to ${fmtPaxFmt(last||first)}). Book as a child instead`:type===`child`?`a child must be 2 to 11 years old on ${fmtPaxFmt(first)}`:`an adult must be 12 or older on ${fmtPaxFmt(first)}`;return null}
function fmtPaxPassportProblem(p,last){let num=p.document_number??p.passport_number??``,exp=p.passport_expiry_date,iss=p.passport_issue_date,dob=p.dob??p.date_of_birth;
if(!String(num).trim()||String(num).trim().length<5)return`needs a passport number`;
if(!exp)return`needs a passport expiry date`;
if(iss&&iss>fmtPaxToday())return`passport issue date can't be in the future`;
if(iss&&dob&&iss<dob)return`passport issue date can't be before the date of birth`;
let min=fmtPaxMinExpiry(last);if(exp<min)return`passport must be valid until at least ${fmtPaxFmt(min)} (6 months after ${fmtPaxFmt(last)})`;return null}
/* Flight checkout: every passenger, before we hold the fare. */
function fmtPaxCheck(list,first,last,intl){for(let i=0;i<list.length;i++){let p=list[i],e=fmtPaxDobProblem(p.passenger_type||`adult`,p.dob,first,last);if(e)return`Passenger ${i+1}: ${e}.`;if(intl){if(!p.dob)return`Passenger ${i+1}: date of birth is required for international travel.`;e=fmtPaxPassportProblem(p,last);if(e)return`Passenger ${i+1}: ${e}.`}}return null}
/* Props for a flight DOB input. */
function fmtPaxDobProps(type,first,last,intl){let w=fmtPaxDob(type,first,last),req=intl||type!==`adult`;return{min:w.min,max:w.max,label:`Date of birth${req?` *`:` (optional)`}`,"data-pax-hint":w.hint}}
/* Any date input in the portal: shows why a typed date is out of range. */
function fmtPaxRangeMsg(label,id,v,min,max){if(!v)return null;let birth=/birth|dob/i.test(`${label} ${id}`);if(birth&&v>=fmtPaxToday())return`Date of birth can't be today or a future date.`;if(max&&v>max)return birth?`Too young for this traveller type. Latest allowed: ${fmtPaxFmt(max)}.`:`Choose ${fmtPaxFmt(max)} or earlier.`;if(min&&v<min)return /expiry/i.test(`${label} ${id}`)?`Passport must be valid until at least ${fmtPaxFmt(min)}.`:birth?`Too old for this traveller type. Earliest allowed: ${fmtPaxFmt(min)}.`:`Choose ${fmtPaxFmt(min)} or later.`;return null}
function FmtPaxInput({label:e,id:t,...n}){let birth=n.type===`date`&&/birth|dob/i.test(`${e} ${t}`),issue=n.type===`date`&&/issue/i.test(`${e} ${t}`)&&/passport/i.test(`${e} ${t}`);
if(birth&&!n.max)n={...n,max:fmtPaxShift(fmtPaxToday(),0,0,-1)};if(birth&&!n.min)n={...n,min:`1900-01-02`};if(issue&&!n.max)n={...n,max:fmtPaxToday()};
let hint=n[`data-pax-hint`],msg=n.type===`date`?fmtPaxRangeMsg(e,t,n.value,n.min,n.max):null;
return(0,U.jsxs)(`div`,{className:`space-y-1`,children:[(0,U.jsx)(`label`,{htmlFor:t,className:`block text-sm font-medium text-slate-700`,children:e}),(0,U.jsx)(`input`,{id:t,...n,"aria-invalid":msg?`true`:void 0,"aria-describedby":msg||hint?`${t}-pax`:void 0,className:`w-full rounded-md border ${msg?`border-red-400`:`border-slate-300`} px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`}),msg?(0,U.jsx)(`p`,{id:`${t}-pax`,className:`text-xs`,style:{color:`#b91c1c`},role:`alert`,children:msg}):hint?(0,U.jsx)(`p`,{id:`${t}-pax`,className:`text-xs text-slate-500`,children:hint}):null]})}
/* Passport rule note under international passengers. */
function FmtPaxPassportNote({last,what}){return(0,U.jsxs)(`p`,{className:`text-xs`,style:{color:`#92400e`},"data-testid":`pax-passport-note`,children:[`Passport must be valid until at least `,(0,U.jsx)(`b`,{children:fmtPaxFmt(fmtPaxMinExpiry(last))}),` (6 months after the `,what||`last travel date`,`, ${fmtPaxFmt(last)}).`]})}
/* Insurance: overseas cover needs DOB + passport per traveller. */
function fmtPaxOverseas(dest){let d=String(dest||``).trim().toLowerCase();return d!==``&&![`india`,`in`,`ind`,`domestic`,`within india`,`all india`].includes(d)}
function FmtInsTraveller({p,i,set,overseas,end}){return(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-3 border-t border-slate-100 pt-4 first:border-none first:pt-0 sm:grid-cols-2`,"data-testid":`ins-traveller`,children:[
(0,U.jsx)(Y,{id:`passenger-name-${i}`,label:`Traveller ${i+1} · Name${overseas?` (as on passport)`:``}`,value:p.name,onChange:e=>set(i,{name:e.target.value})}),
(0,U.jsx)(Y,{id:`ins-dob-${i}`,label:`Date of birth${overseas?` *`:` (optional)`}`,type:`date`,value:p.dob||``,onChange:e=>set(i,{dob:e.target.value})}),
overseas&&(0,U.jsx)(Y,{id:`ins-passport-${i}`,label:`Passport number *`,value:p.passport_number||``,onChange:e=>set(i,{passport_number:e.target.value.toUpperCase()})}),
overseas&&(0,U.jsx)(Y,{id:`ins-passport-issue-${i}`,label:`Passport issue date`,type:`date`,value:p.passport_issue_date||``,onChange:e=>set(i,{passport_issue_date:e.target.value})}),
overseas&&(0,U.jsx)(Y,{id:`ins-passport-expiry-${i}`,label:`Passport expiry date *`,type:`date`,min:fmtPaxMinExpiry(end),value:p.passport_expiry_date||``,onChange:e=>set(i,{passport_expiry_date:e.target.value})}),
overseas&&i===0&&(0,U.jsx)(`div`,{className:`sm:col-span-2`,children:(0,U.jsx)(FmtPaxPassportNote,{last:end,what:`trip end date`})})]})}
function fmtInsCheck(list,overseas,end){for(let i=0;i<list.length;i++){let p=list[i];if(p.dob&&p.dob>=fmtPaxToday())return`Traveller ${i+1}: date of birth can't be today or a future date.`;if(overseas){if(!p.dob)return`Traveller ${i+1}: date of birth is required for overseas cover.`;let e=fmtPaxPassportProblem(p,end);if(e)return`Traveller ${i+1}: ${e}.`}}return null}
function fmtInsPayload(p,overseas){let o={name:p.name.trim()};if(p.dob)o.dob=p.dob;if(overseas){o.passport_number=(p.passport_number||``).trim();o.passport_expiry_date=p.passport_expiry_date;if(p.passport_issue_date)o.passport_issue_date=p.passport_issue_date}return o}
/* Holidays: date of birth for children and infants, checked on the travel date. */
function fmtHolPaxProblem(list,date){for(let i=0;i<list.length;i++){let t=list[i];if(!t.name.trim())continue;let kid=/^child|infant/.test(t.occupancy_type);if(!kid)continue;if(!t.dob)return`Traveller ${i+1}: add the date of birth for a ${t.occupancy_type===`infant`?`infant`:`child`}.`;if(t.dob>=fmtPaxToday())return`Traveller ${i+1}: date of birth can't be today or a future date.`;if(!date)continue;let a=fmtPaxAge(t.dob,date);if(t.occupancy_type===`infant`&&a>=2)return`Traveller ${i+1}: an infant must be under 2 on the travel date. Choose child instead.`;if(t.occupancy_type!==`infant`&&(a<2||a>=12))return`Traveller ${i+1}: a child must be 2 to 11 years old on the travel date.`}return null}
function FmtHolDob({t,i,set,date}){if(!/^child|infant/.test(t.occupancy_type))return null;let inf=t.occupancy_type===`infant`,on=date||fmtPaxToday(),max=inf?fmtPaxShift(fmtPaxToday(),0,0,-1):fmtPaxShift(on,-2),min=inf?fmtPaxShift(on,-2,0,1):fmtPaxShift(on,-12,0,1);if(max>fmtPaxShift(fmtPaxToday(),0,0,-1))max=fmtPaxShift(fmtPaxToday(),0,0,-1);
return(0,U.jsxs)(`label`,{className:`flex items-center gap-2 text-xs text-slate-600`,style:{paddingLeft:4},"data-testid":`hol-dob`,children:[inf?`Infant date of birth`:`Child date of birth`,(0,U.jsx)(`input`,{type:`date`,value:t.dob||``,min,max,onChange:e=>set(i,{dob:e.target.value}),"aria-label":`Traveller ${i+1} date of birth`,className:`rounded-md border border-slate-300 px-2 py-1 text-xs`}),(0,U.jsx)(`span`,{className:`text-slate-400`,children:inf?`under 2`:`2-11 yrs`})]})}
