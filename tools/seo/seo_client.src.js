/* ---------- SEO in the app (tools/seo) ----------
   The server (seo.php) writes each page's tags on the first load and leaves
   window.FMT_SEO_PAGE. On every later page change the app keeps the title,
   description and share tags right: fixed pages from FMT_SEO (with the
   partner's own brand name), database pages (packages, destinations, visa
   countries, policy pages) from GET /seo/page, which also carries any title
   an admin set. Bundle names: K = API client, x = React, U = jsx runtime,
   ft = useLocation, fmtBN = site brand name. */
var fmtSeoDyn={};
(function(){try{let p=window.FMT_SEO_PAGE;p&&p.public&&p.path&&(fmtSeoDyn[p.path]=p)}catch(_){}})();
function fmtSeoPath(){return location.pathname.replace(/\/+$/,``)||`/`}
function fmtSeoB(s){let b=fmtBN();return s&&b&&b!==`FyndMyTrip`?String(s).replace(/FyndMyTrip/g,b):s}
function fmtSeoNoIdx(){try{return window.FMT_SEO_PAGE&&window.FMT_SEO_PAGE.indexable===!1}catch(_){return!1}}
function fmtSeoOrigin(){try{return window.FMT_SEO_PAGE&&window.FMT_SEO_PAGE.origin||location.origin}catch(_){return location.origin}}
function fmtSeoIsDyn(p){return/^\/(packages|holidays|visa)\/[a-z0-9-]+$/.test(p)||/^\/(packages|visa|about-us|contact-us|privacy-policy|terms-and-conditions|refund-policy|cancellation-policy|disclaimer)$/.test(p)}
function fmtSeoMeta(attr,name,val){let m=document.head.querySelector(`meta[${attr}="${name}"]`);if(val==null||val===``){return}m||(m=document.createElement(`meta`),m.setAttribute(attr,name),document.head.appendChild(m));m.setAttribute(`content`,val)}
function fmtSeoSet(t,d){if(t){fmtSeoMeta(`property`,`og:title`,t);fmtSeoMeta(`name`,`twitter:title`,t)}if(d){fmtSeoMeta(`property`,`og:description`,d);fmtSeoMeta(`name`,`twitter:description`,d)}}
function fmtSeoLoad(p){if(fmtSeoDyn[p])return Promise.resolve(fmtSeoDyn[p]);return K.get(`/seo/page`,{params:{path:p}}).then(r=>{let d=r.data&&r.data.data||{},pg=d.page||{},ov=d.override||{},v={path:p,public:!0,title:ov.title||pg.title||null,description:ov.description||pg.description||null,params:pg.params||null,status:pg.status||200};return fmtSeoDyn[p]=v}).catch(()=>null)}
function fmtSeoOnPath(p){if(!fmtSeoIsDyn(p))return;fmtSeoLoad(p).then(v=>{if(!v||fmtSeoPath()!==p)return;if(v.title){document.title=v.title;let m=document.head.querySelector(`meta[name="description"]`);v.description&&m&&m.setAttribute(`content`,v.description);fmtSeoSet(v.title,v.description)}if(v.status===404){let r=document.head.querySelector(`meta[name="robots"]`);r||(r=document.createElement(`meta`),r.setAttribute(`name`,`robots`),document.head.appendChild(r));r.setAttribute(`content`,`noindex, follow`)}})}
function fmtSeoSP(r){let v=fmtSeoDyn[fmtSeoPath()];if(!v||!v.params)return r;let sp=new URLSearchParams(r[0]);for(let[k,val]of Object.entries(v.params))sp.has(k)||sp.set(k,String(val));return[sp,r[1]]}
function fmtSeoQ(){let v=fmtSeoDyn[fmtSeoPath()];return v&&v.params&&v.params.q||``}
/* /holidays/<place>-tour-packages and /visa/<country>-visa: the package or
   visa list with that destination chosen (filters from the server). */
function FmtSeoLanding({C,back}){let p=ft().pathname.replace(/\/+$/,``),[v,setV]=(0,x.useState)(()=>fmtSeoDyn[p]||null);
(0,x.useEffect)(()=>{let live=!0;fmtSeoLoad(p).then(r=>{live&&setV(r||{status:404})});return()=>{live=!1}},[p]);
if(!v)return(0,U.jsx)(`p`,{className:`py-10 text-center text-sm text-slate-500`,children:`Loading…`});
if(v.status!==200||!v.params)return(0,U.jsxs)(`div`,{className:`mx-auto max-w-xl py-16 text-center`,"data-testid":`seo-landing-missing`,children:[(0,U.jsx)(`h1`,{className:`text-2xl font-bold text-brand-navy`,children:`Page not found`}),(0,U.jsx)(`p`,{className:`mt-2 text-sm text-slate-600`,children:`Nothing is on sale for this destination right now.`}),(0,U.jsx)(`a`,{href:back,className:`mt-4 inline-block font-semibold text-brand-teal-dark underline`,children:`See all`})]});
return(0,U.jsx)(C,{},p)}
