/* fyndmytrip visa list: every country (Dec 22, 2026). The /visa results said "6 visas": the list only
   showed the visas with a price in the CRM. Now it lists all 201 countries we help with: priced
   visas first (Apply, details popup), then every other country with our service charge or "fees on
   request" and its details popup (FmtVisaInfo). Region chips and the search box narrow it. */
function fmtVlCc(v){let p=fmtVisaPlace(v.destination_country,v.destination_country_name);return p?p.cc:String(v.destination_country||``).toUpperCase()}
function FmtVisaAll({q,have,loading,renderCard}){
 let[reg,setReg]=(0,x.useState)(`All`),[lim,setLim]=(0,x.useState)(24),[info,setInfo]=(0,x.useState)(null);
 let nq=fmtVisaNorm(q),list=have||[],got=new Set(list.map(fmtVlCc));
 let regionOf=cc=>(FMT_VISA_PLACES.find(p=>p.cc===cc)||{}).region||``;
 let priced=list.filter(v=>reg===`All`||regionOf(fmtVlCc(v))===reg);
 let rows=FMT_VISA_PLACES.filter(p=>!got.has(p.cc)&&(reg===`All`||p.region===reg)&&(!nq||fmtVisaNorm(`${p.name} ${p.short} ${p.place} ${p.alias||``}`).includes(nq)));
 (0,x.useEffect)(()=>{setLim(24)},[nq,reg]);
 let cut=rows.slice(0,lim),tot=priced.length+rows.length,n=priced.length+cut.length;
 return fmtH(`div`,{className:`fvl`,"data-testid":`visa-all`},
  fmtH(`div`,{className:`fsp-vt-regions fvl-regions`,role:`group`,"aria-label":`Filter visas by region`},FMT_VISA_REGIONS.map(r=>fmtH(`button`,{key:r,type:`button`,className:`fsp-chip${reg===r?` is-on`:``}`,"aria-pressed":reg===r,onClick:()=>setReg(r)},r))),
  tot>0?fmtH(FmtResultList,{k:`visa`,n,total:tot,more:rows.length>lim?()=>setLim(l=>l+24):null},
    priced.map(renderCard),
    cut.map(r=>fmtH(FmtVisaTile,{key:`c-${r.cc}`,r,onInfo:()=>setInfo(r)})))
   :!loading&&fmtH(`p`,{className:`py-8 text-center text-sm text-slate-500`,"data-testid":`visa-none`},`No country matches “${q}”. `,fmtH(Mn,{to:`/contact-us?topic=visa&country=${encodeURIComponent(q||``)}`},`Ask our visa desk`)),
  info&&fmtH(FmtVisaInfo,{r:info,onClose:()=>setInfo(null)}))}
