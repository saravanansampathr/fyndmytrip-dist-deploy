/* Holiday package booking: full traveller details (type with ages, title,
   first and last name, gender) and whole-rupee prices. */
function fmtHolInr(v){let n=Number(v);return Number.isFinite(n)?n.toLocaleString(`en-IN`,{maximumFractionDigits:2}):String(v??``)}
const FMT_HOL_OCC={adult_sharing:`Adult (12+ yrs) · twin sharing`,adult_single:`Adult (12+ yrs) · single room`,child_with_bed:`Child (2-11 yrs) · with bed`,child_without_bed:`Child (2-11 yrs) · no bed`,infant:`Infant (under 2 yrs)`};
// Prefix only (owner's rule, 29 Dec 2026): gender comes from it, here and on the server.
const FMT_HOL_TITLES={adult:[`Mr`,`Mrs`,`Ms`],kid:[`Master`,`Miss`]};
const FMT_HOL_GENDER={Mr:`male`,Mrs:`female`,Ms:`female`,Miss:`female`,Master:`male`};
function fmtHolKid(o){return /^child|infant/.test(o||``)}
function fmtHolNew(o=`adult_sharing`){let t=fmtHolKid(o)?`Master`:`Mr`;return{name:``,title:t,first_name:``,last_name:``,gender:FMT_HOL_GENDER[t],occupancy_type:o}}
function fmtHolSet(t,patch){let n={...t,...patch};if(`occupancy_type`in patch&&fmtHolKid(patch.occupancy_type)!==fmtHolKid(t.occupancy_type)){n.title=fmtHolKid(n.occupancy_type)?`Master`:`Mr`;n.gender=FMT_HOL_GENDER[n.title]}if(`title`in patch&&FMT_HOL_GENDER[patch.title])n.gender=FMT_HOL_GENDER[patch.title];n.name=[n.first_name,n.last_name].map(x=>(x||``).trim()).filter(Boolean).join(` `);return n}
function fmtHolTravProblem(list){for(let i=0;i<list.length;i++){let t=list[i];if(!t.name.trim())continue;if(!(t.first_name||``).trim())return`Traveller ${i+1}: enter the first name.`;if(!(t.last_name||``).trim())return`Traveller ${i+1}: enter the last name (surname) as on the ID or passport.`;if(!t.title)return`Traveller ${i+1}: choose a title.`;}return null}
function FmtHolTraveller({t,i,set,remove,canRemove,date}){let kid=fmtHolKid(t.occupancy_type),titles=kid?FMT_HOL_TITLES.kid:FMT_HOL_TITLES.adult,up=p=>set(i,fmtHolSet(t,p)),sel=`w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-sm`,inp=`w-full rounded-md border border-slate-300 px-2 py-1.5 text-sm`;
return(0,U.jsxs)(`div`,{className:`space-y-2 rounded-lg border border-slate-200 p-2`,"data-testid":`hol-traveller`,children:[
(0,U.jsxs)(`div`,{className:`flex items-center justify-between`,children:[(0,U.jsxs)(`span`,{className:`text-xs font-semibold text-slate-600`,children:[`Traveller `,i+1,i===0?` (lead)`:``]}),canRemove&&(0,U.jsx)(`button`,{type:`button`,onClick:()=>remove(i),className:`text-xs text-red-600`,"aria-label":`Remove traveller ${i+1}`,children:`✕ Remove`})]}),
(0,U.jsx)(`select`,{value:t.occupancy_type,onChange:e=>up({occupancy_type:e.target.value}),className:sel,"aria-label":`Traveller ${i+1} type`,"data-testid":`hol-occ`,children:Object.entries(FMT_HOL_OCC).map(([v,l])=>(0,U.jsx)(`option`,{value:v,children:l},v))}),
(0,U.jsxs)(`div`,{className:`grid grid-cols-2 gap-2`,children:[
(0,U.jsx)(`select`,{value:titles.includes(t.title)?t.title:``,onChange:e=>up({title:e.target.value}),className:sel,"aria-label":`Traveller ${i+1} title`,"data-testid":`hol-title`,children:[(0,U.jsx)(`option`,{value:``,children:`Title`},`_`),...titles.map(x=>(0,U.jsx)(`option`,{value:x,children:x},x))]}),
(0,U.jsx)(`input`,{placeholder:`First name`,value:t.first_name||``,onChange:e=>up({first_name:e.target.value}),className:inp,"aria-label":`Traveller ${i+1} first name`,autoComplete:i===0?`given-name`:`off`}),
(0,U.jsx)(`input`,{placeholder:`Last name`,value:t.last_name||``,onChange:e=>up({last_name:e.target.value}),className:inp,"aria-label":`Traveller ${i+1} last name`,autoComplete:i===0?`family-name`:`off`})]}),
(0,U.jsx)(FmtHolDob,{t,i,set,date})]})}
function fmtHolTaxRates(p){let x=p&&p.taxes||{};return{g:Number(x.gst_rate)||0,t:Number(x.tcs_rate)||0}}
function fmtHolTaxLabel(p){let{g,t}=fmtHolTaxRates(p);return`per person`+(g?` + ${g}% GST`:``)+(t?` + ${t}% TCS`:``)}
function fmtHolWithTax(p,v){let{g,t}=fmtHolTaxRates(p),gst=Math.round(v*g)/100,tcs=Math.round((v+gst)*t)/100;return{price:v,gst,tcs,total:v+gst+tcs,g,t}}
function FmtHolTaxLines({pkg:p,q,est}){let r=q?{price:Number(q.price_amount??q.total_amount),gst:Number(q.gst_amount||0),tcs:Number(q.tcs_amount||0),total:Number(q.total_amount),g:Number(q.gst_rate||0),t:Number(q.tcs_rate||0)}:fmtHolWithTax(p,Number(est)||0),row=(l,v,id)=>(0,U.jsxs)(`div`,{className:`flex items-center justify-between text-sm text-slate-600`,"data-testid":id,children:[(0,U.jsx)(`span`,{children:l}),(0,U.jsxs)(`span`,{children:[`₹`,fmtHolInr(v)]})]});
return(0,U.jsxs)(`div`,{className:`space-y-1 border-t border-slate-100 pt-3`,"data-testid":`package-tax-lines`,children:[(r.gst>0||r.tcs>0)&&row(`Package price`,r.price,`package-subtotal`),r.gst>0&&row(`GST (${r.g}%)`,r.gst,`package-gst`),r.tcs>0&&row(`TCS (${r.t}%) on overseas tour package`,r.tcs,`package-tcs`),
(0,U.jsxs)(`div`,{className:`flex items-center justify-between pt-1`,children:[(0,U.jsx)(`span`,{className:`text-sm text-slate-500`,children:q?`Total payable`:`Estimated total`}),(0,U.jsxs)(`span`,{className:`text-lg font-bold text-brand-navy`,"data-testid":`package-total`,children:[`₹`,fmtHolInr(r.total)]})]}),
r.tcs>0&&(0,U.jsx)(`p`,{className:`text-xs text-slate-400`,children:`TCS is an income-tax advance: you can claim it back in your tax return against your PAN.`})]})}
