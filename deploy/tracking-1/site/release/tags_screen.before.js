/* ---------- Analytics and ads tags ---------- */
function FmtAsTags(){
let lq=zi({queryKey:[`fmt-tags`],queryFn:async()=>(await K.get(`/marketing-tags`)).data}),[t,setT]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
(0,x.useEffect)(()=>{lq.data&&setT({...lq.data.data})},[lq.data]);
let set=fmtP2Set(setT);
let save=fmtP2Save(async()=>{let b={};Object.entries(t).forEach(([k,v])=>b[k]=v||null);await K.put(`/marketing-tags`,b);lq.refetch()},setM,`Saved. Your website loads these tags from the next page visit.`);
if(!t)return fmtAsH(`p`,{className:`text-sm`},`Loading…`);
return fmtP2Card(fmtP2Title(`Analytics and ads tracking for ${lq.data.tenant.name}`),fmtP2Grid(
fmtP2Txt(t,set,`ga4_id`,`Google Analytics 4 ID`,`Looks like G-XXXXXXX`),fmtP2Txt(t,set,`gtm_id`,`Google Tag Manager ID`,`Looks like GTM-XXXXXX`),fmtP2Txt(t,set,`meta_pixel_id`,`Meta (Facebook) Pixel ID`,`15-16 digits`),
fmtP2Txt(t,set,`google_ads_id`,`Google Ads ID`,`Looks like AW-123456789`),fmtP2Txt(t,set,`google_ads_purchase_label`,`Google Ads purchase conversion label`)),
fmtP2Note(`Only the IDs are saved. The website adds the standard tag for each, and reports a purchase when a booking is paid.`),fmtP2Row(fmtAsH(J,{onClick:save},`Save tags`),fmtAsMsg(m)))}

