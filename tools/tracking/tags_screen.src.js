/* ---------- Analytics and ads tags ---------- */
/* Per website (tenant): super admin and staff pick the site, a partner admin edits its own.
   The website loads these through frontend/fmt-tracking.js (tools/tracking). */
function FmtAsTags(){
let me=(()=>{try{return window.FMTStore.getState().auth.user||{}}catch(e){return{}}})(),staff=[`super_admin`,`staff`].includes(me.role);
let[site,setSite]=(0,x.useState)(``);
let sq=zi({queryKey:[`fmt-tag-sites`],enabled:staff,queryFn:async()=>(await K.get(`/tenants`,{params:{per_page:100}})).data});
let lq=zi({queryKey:[`fmt-tags`,site],queryFn:async()=>(await K.get(`/marketing-tags`,{params:site?{tenant_id:site}:{}})).data}),[t,setT]=(0,x.useState)(null),[m,setM]=(0,x.useState)(null);
(0,x.useEffect)(()=>{lq.data&&setT({...lq.data.data})},[lq.data]);
let set=fmtP2Set(setT);
let save=fmtP2Save(async()=>{let b={};Object.entries(t).forEach(([k,v])=>b[k]=k===`ask_consent`?!!v:(v||null));site&&(b.tenant_id=Number(site));await K.put(`/marketing-tags`,b);lq.refetch()},setM,`Saved. The website loads these tags from the next page visit.`);
if(!t)return fmtAsH(`p`,{className:`text-sm`},`Loading…`);
let live=lq.data.live||{},names={ga4_id:`Google Analytics`,gtm_id:`Tag Manager`,google_ads_id:`Google Ads`,meta_pixel_id:`Meta Pixel`},on=Object.keys(names).filter(k=>live[k]).map(k=>names[k]);
let sites=(sq.data?.data||[]).map(s=>[String(s.id),s.name]);
return fmtP2Card(fmtP2Title(`Analytics and ads tracking for ${lq.data.tenant.name}`),
staff&&fmtP2Row(fmtAsH(`span`,{className:`text-sm`},`Website`),fmtP2Sel(site,v=>{setT(null);setSite(v)},[[``,`${me.tenant?.name||`Main site`} (your own)`],...sites],fmtAsIn+` max-w-xs`)),
fmtAsH(`p`,{className:`text-sm`,"data-testid":`tags-live`},on.length?`Live on this website now: ${on.join(`, `)}.`:`No tags are live on this website yet.`),
fmtP2Grid(
fmtP2Txt(t,set,`ga4_id`,`Google Analytics 4 ID`,`Looks like G-XXXXXXX`),fmtP2Txt(t,set,`gtm_id`,`Google Tag Manager ID`,`Looks like GTM-XXXXXX`),fmtP2Txt(t,set,`meta_pixel_id`,`Meta (Facebook) Pixel ID`,`15-16 digits`),
fmtP2Txt(t,set,`google_ads_id`,`Google Ads ID`,`Looks like AW-123456789`),fmtP2Txt(t,set,`google_ads_purchase_label`,`Google Ads purchase conversion label`),fmtP2Txt(t,set,`google_ads_lead_label`,`Google Ads enquiry conversion label`)),
fmtP2Chk(t,set,`ask_consent`,`Ask visitors first: tags load only after they press Accept in the cookie banner (recommended, and what the Cookie Policy says)`),
fmtP2Note(`Only the IDs are saved. The website adds the standard tag for each and reports page views, searches, holiday views, checkout, enquiries and paid bookings (with the booking ID and amount, never names, emails or phone numbers). Staff and partner admins are not tracked.`),
fmtP2Row(fmtAsH(J,{onClick:save},`Save tags`),fmtAsMsg(m)))}

