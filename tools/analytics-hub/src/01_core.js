/* fyndmytrip analytics & operations hub layer: Analytics, Bookings desk,
   Group desk, Holiday pricing, Automations and global search (Ctrl+K).
   Spliced into the compiled portal bundle by patch_analytics_hub.py, after
   tools/admin-studio. Bundle names used: U = react/jsx-runtime, x = React,
   zi = useQuery, K = API client (axios), Xs = auth store selector,
   Mn = Link, ht = useNavigate, kY = page title, q = API error text,
   fmtH = element helper (booking-ux), fmtInr / FMT_MODS (admin-studio).
   Charts are hand-made SVG: no chart library, nothing to license. */

// ---- shared helpers ----------------------------------------------------------
var FA_MODS=[[``,`All services`],[`flight`,`Flights`],[`hotel`,`Hotels`],[`bus`,`Buses`],[`cab`,`Cabs`],[`holiday`,`Holidays`],[`visa`,`Visa`],[`cruise`,`Cruises`],[`activity`,`Activities`],[`insurance`,`Insurance`]];
var FA_MOD_COLOR={flight:`#2563eb`,hotel:`#0d9488`,bus:`#d97706`,cab:`#7c3aed`,holiday:`#db2777`,cruise:`#0891b2`,activity:`#65a30d`,insurance:`#475569`,visa:`#9333ea`,train:`#b45309`,other:`#64748b`};
var FA_ST_COLOR={cart:`#94a3b8`,held:`#f59e0b`,confirmed:`#3b82f6`,ticketed:`#16a34a`,refund_processing:`#a855f7`,refunded:`#7c3aed`,cancelled:`#64748b`,failed:`#dc2626`,new:`#3b82f6`,quoted:`#f59e0b`,accepted:`#8b5cf6`,closed:`#64748b`,pending_quote:`#3b82f6`,deposit_paid:`#8b5cf6`,finalized:`#16a34a`,rejected:`#dc2626`,expired:`#94a3b8`,done:`#16a34a`,alert:`#6366f1`,skipped:`#94a3b8`};
var FA_PRESETS=[[`today`,`Today`],[`yesterday`,`Yesterday`],[`week`,`This week`],[`month`,`This month`],[`last_7`,`7 days`],[`last_30`,`30 days`],[`last_90`,`90 days`],[`last_180`,`180 days`],[`last_365`,`1 year`],[`custom`,`Custom`]];
var FA_CH={direct:`Direct (B2C)`,agent:`Agents (B2B)`,sub_agent:`Sub-agents`,white_label:`White-label`,api_partner:`API partners`};
function faLabel(s){return String(s??``).replace(/_/g,` `).replace(/^./,c=>c.toUpperCase())}
function faModName(m){let r=FA_MODS.find(x=>x[0]===m);return r?r[1]:faLabel(m)}
function faNum(v){return Math.round(Number(v)||0).toLocaleString(`en-IN`)}
function faMoney(v,compact){let n=Number(v)||0,a=Math.abs(n),s=n<0?`-`:``;if(compact&&a>=1e7)return s+`₹`+(a/1e7).toFixed(2)+` Cr`;if(compact&&a>=1e5)return s+`₹`+(a/1e5).toFixed(2)+` L`;if(compact&&a>=1e3)return s+`₹`+(a/1e3).toFixed(1)+`K`;return s+`₹`+Math.round(a).toLocaleString(`en-IN`)}
function faFmt(v,f){return f===`money`?faMoney(v,!0):f===`pct`?(Number(v)||0).toFixed(1)+`%`:Number(v)%1?Number(v).toFixed(1):faNum(v)}
function faDate(d){if(!d)return`—`;let t=new Date(String(d).length<=10?d+`T00:00:00`:d);return isNaN(t)?String(d):t.toLocaleDateString(`en-IN`,{day:`numeric`,month:`short`,year:`numeric`})}
function faDateTime(d){if(!d)return`—`;let t=new Date(d);return isNaN(t)?String(d):t.toLocaleString(`en-IN`,{day:`numeric`,month:`short`,hour:`2-digit`,minute:`2-digit`})}
function faClean(o){return Object.fromEntries(Object.entries(o||{}).filter(([,v])=>v!==``&&v!=null&&v!==!1))}
function faQS(){try{return Object.fromEntries(new URLSearchParams(location.search))}catch(_){return{}}}
function faSyncUrl(o){try{let q=new URLSearchParams(faClean(o)).toString();history.replaceState(history.state,``,location.pathname+(q?`?`+q:``))}catch(_){}}
function faErr(e){try{return q(e)}catch(_){return`Something went wrong. Please try again.`}}
function faUseWidth(){let ref=(0,x.useRef)(null),[w,setW]=(0,x.useState)(600);(0,x.useEffect)(()=>{if(!ref.current)return;let el=ref.current,f=()=>setW(Math.max(220,el.clientWidth||600));f();if(typeof ResizeObserver>`u`){window.addEventListener(`resize`,f);return()=>window.removeEventListener(`resize`,f)}let o=new ResizeObserver(f);o.observe(el);return()=>o.disconnect()},[]);return[ref,w]}
function faNice(max){if(!(max>0))return[0,1];let p=Math.pow(10,Math.floor(Math.log10(max))),m=max/p,s=m<=1?1:m<=2?2:m<=5?5:10;return[0,s*p]}
function faDownload(rows,name){if(!rows||!rows.length)return;let cols=Object.keys(rows[0]),esc=v=>{let s=v==null?``:typeof v===`object`?JSON.stringify(v):String(v);return/[",\n]/.test(s)?`"`+s.replace(/"/g,`""`)+`"`:s};
 let csv=[cols.join(`,`),...rows.map(r=>cols.map(c=>esc(r[c])).join(`,`))].join(`\n`),a=document.createElement(`a`);a.href=URL.createObjectURL(new Blob([`﻿`+csv],{type:`text/csv`}));a.download=name;document.body.appendChild(a);a.click();setTimeout(()=>{URL.revokeObjectURL(a.href);a.remove()},500)}
async function faServerExport(url,params,name){let r=await K.get(url,{params,responseType:`blob`}),a=document.createElement(`a`);a.href=URL.createObjectURL(r.data);a.download=name;document.body.appendChild(a);a.click();setTimeout(()=>{URL.revokeObjectURL(a.href);a.remove()},500)}
function faRole(){let u=Xs(e=>e.auth.user);return u||{}}
function faStatus(s,label){return fmtH(`span`,{className:`fa-st`,style:{"--c":FA_ST_COLOR[s]||`#64748b`}},label||faLabel(s))}
function faMsg(m){return m?fmtH(`div`,{className:`fa-msg `+(m.ok?`ok`:`err`),role:m.ok?`status`:`alert`},m.text):null}
function faEsc(on,fn){(0,x.useEffect)(()=>{if(!on)return;let k=e=>{e.key===`Escape`&&fn()};window.addEventListener(`keydown`,k);return()=>window.removeEventListener(`keydown`,k)},[on])}

// ---- shared controls -----------------------------------------------------------
function FaTabs({items,value,onChange,counts,label}){return fmtH(`div`,{className:`fa-tabs`,role:`tablist`,"aria-label":label||`Service`},items.map(([k,l])=>fmtH(`button`,{key:k||`all`,type:`button`,role:`tab`,className:`fa-tab`,"aria-selected":value===k,onClick:()=>onChange(k)},l,counts&&counts[k||`all`]!=null&&fmtH(`i`,null,faNum(counts[k||`all`])))))}
function FaSeg({items,value,onChange,label}){return fmtH(`div`,{className:`fa-seg`,role:`radiogroup`,"aria-label":label},items.map(([k,l])=>fmtH(`button`,{key:k,type:`button`,role:`radio`,"aria-checked":value===k,onClick:()=>onChange(k)},l)))}
function FaSelect({value,onChange,options,label,all}){return fmtH(`select`,{className:`fa-sel`,value:value??``,"aria-label":label,onChange:e=>onChange(e.target.value)},all!==!1&&(0,U.jsx)(`option`,{value:``,children:all||`All `+label.toLowerCase()}),...options.map(o=>(0,U.jsx)(`option`,{value:o[0],children:o[1]},o[0])))}
function FaRange({f,set,presets}){return fmtH(`div`,{className:`fa-row`},
 fmtH(FaSeg,{items:presets||FA_PRESETS,value:f.range||`last_30`,onChange:v=>set({range:v}),label:`Date range`}),
 f.range===`custom`&&fmtH(`div`,{className:`fa-row`},fmtH(`input`,{type:`date`,className:`fa-in`,"aria-label":`From`,value:f.from||``,max:f.to||void 0,onChange:e=>set({from:e.target.value})}),fmtH(`span`,{className:`fa-muted`},`to`),fmtH(`input`,{type:`date`,className:`fa-in`,"aria-label":`To`,value:f.to||``,min:f.from||void 0,onChange:e=>set({to:e.target.value})})))}
function FaPager({meta,page,per,setPage,setPer,sizes}){if(!meta)return null;let t=meta.total||0,last=meta.last_page||1,p=meta.current_page||page||1,a=t?(p-1)*per+1:0,b=Math.min(t,p*per);
 let nums=[],lo=Math.max(1,p-2),hi=Math.min(last,lo+4);lo=Math.max(1,hi-4);for(let i=lo;i<=hi;i++)nums.push(i);
 return fmtH(`nav`,{className:`fa-pager`,"aria-label":`Pages`},
  fmtH(`div`,{className:`fa-row`},fmtH(`span`,null,`Showing ${faNum(a)}–${faNum(b)} of ${faNum(t)}`),fmtH(`span`,{className:`fa-muted`},`· Page ${p} of ${last}`),
   fmtH(`label`,{className:`fa-row`},fmtH(`span`,{className:`fa-muted`},`Rows`),fmtH(`select`,{className:`fa-sel`,value:per,"aria-label":`Rows per page`,onChange:e=>{setPer(Number(e.target.value));setPage(1)}},(sizes||[25,50,100]).map(s=>(0,U.jsx)(`option`,{value:s,children:s},s))))),
  fmtH(`div`,{className:`fa-row`},
   fmtH(`button`,{type:`button`,className:`fa-btn sm`,disabled:p<=1,onClick:()=>setPage(1),"aria-label":`First page`},`«`),
   fmtH(`button`,{type:`button`,className:`fa-btn sm`,disabled:p<=1,onClick:()=>setPage(p-1),"aria-label":`Previous page`},`‹`),
   nums.map(n=>fmtH(`button`,{key:n,type:`button`,className:`fa-btn sm`,"aria-current":n===p?`page`:void 0,onClick:()=>setPage(n)},n)),
   fmtH(`button`,{type:`button`,className:`fa-btn sm`,disabled:p>=last,onClick:()=>setPage(p+1),"aria-label":`Next page`},`›`),
   fmtH(`button`,{type:`button`,className:`fa-btn sm`,disabled:p>=last,onClick:()=>setPage(last),"aria-label":`Last page`},`»`)))}
function FaTable({cols,rows,onRow,sort,setSort,empty,loading,testid}){
 return fmtH(`div`,{className:`fa-tw`},fmtH(`table`,{className:`fa-t`,"data-testid":testid},
  fmtH(`thead`,null,fmtH(`tr`,null,cols.map(c=>fmtH(`th`,{key:c.key,className:c.num?`num`:``,scope:`col`,"aria-sort":sort&&sort.key===c.sort?(sort.dir===`asc`?`ascending`:`descending`):void 0},
   c.sort&&setSort?fmtH(`button`,{type:`button`,onClick:()=>setSort({key:c.sort,dir:sort&&sort.key===c.sort&&sort.dir===`desc`?`asc`:`desc`})},c.label,sort&&sort.key===c.sort?(sort.dir===`asc`?`↑`:`↓`):`↕`):c.label)))),
  fmtH(`tbody`,null,loading&&!rows?.length?[0,1,2,3,4].map(i=>fmtH(`tr`,{key:i},cols.map(c=>fmtH(`td`,{key:c.key},fmtH(`div`,{className:`fa-skel`}))))):
   rows&&rows.length?rows.map((r,i)=>fmtH(`tr`,{key:r.id??i,className:onRow?`click`:``,tabIndex:onRow?0:void 0,onClick:onRow?()=>onRow(r):void 0,onKeyDown:onRow?e=>{e.key===`Enter`&&onRow(r)}:void 0},cols.map(c=>fmtH(`td`,{key:c.key,className:c.num?`num`:``},c.render?c.render(r):r[c.key]??`—`)))):
   fmtH(`tr`,null,fmtH(`td`,{colSpan:cols.length},fmtH(`div`,{className:`fa-empty`},empty||`Nothing matches these filters.`))))))}
function FaDrawer({open,onClose,title,children,center}){faEsc(open,onClose);if(!open)return null;
 return fmtH(`div`,{className:`fa-ov`+(center?` center`:``),onClick:e=>{e.target===e.currentTarget&&onClose()}},fmtH(`div`,{className:center?`fa-modal`:`fa-drawer`,role:`dialog`,"aria-modal":`true`,"aria-label":title},
  fmtH(`div`,{className:`fa-head`},fmtH(`h2`,{style:{fontSize:`18px`}},title),fmtH(`button`,{type:`button`,className:`fa-btn sm`,onClick:onClose},`Close`)),children))}

// ---- charts (SVG) ---------------------------------------------------------------
function FaSpark({values,color}){let v=(values||[]).map(Number),w=150,h=30;if(v.length<2)return null;let mx=Math.max(...v,1),mn=Math.min(...v,0),sx=w/(v.length-1),y=n=>h-2-(n-mn)/((mx-mn)||1)*(h-4);
 let d=v.map((n,i)=>(i?`L`:`M`)+(i*sx).toFixed(1)+` `+y(n).toFixed(1)).join(``);
 return fmtH(`svg`,{viewBox:`0 0 ${w} ${h}`,height:h,preserveAspectRatio:`none`,"aria-hidden":`true`},fmtH(`path`,{d:d+`L${w} ${h}L0 ${h}Z`,fill:color||`#6366f1`,opacity:.12}),fmtH(`path`,{d,fill:`none`,stroke:color||`#6366f1`,strokeWidth:1.6,vectorEffect:`non-scaling-stroke`}))}
function FaLine({labels,series,height,fmt,testid}){let[ref,w]=faUseWidth(),[hov,setHov]=(0,x.useState)(null),h=height||240,P={l:52,r:12,t:12,b:26},iw=w-P.l-P.r,ih=h-P.t-P.b;
 let n=labels.length,all=series.flatMap(s=>s.values.filter(v=>v!=null).map(Number)),[,mx]=faNice(Math.max(...all,0)),X=i=>P.l+(n<2?iw/2:i*iw/(n-1)),Y=v=>P.t+ih-(v/mx)*ih;
 let step=Math.max(1,Math.ceil(n/Math.max(2,Math.floor(iw/70))));
 let move=e=>{let r=e.currentTarget.getBoundingClientRect(),px=(e.clientX-r.left)/r.width*w,i=Math.round((px-P.l)/(iw/Math.max(1,n-1)));setHov(i<0||i>=n?null:i)};
 return fmtH(`div`,{className:`fa-chart`,ref,"data-testid":testid},
  fmtH(`svg`,{viewBox:`0 0 ${w} ${h}`,height:h,role:`img`,"aria-label":series.map(s=>s.name).join(`, `)+` over time`,onMouseMove:move,onMouseLeave:()=>setHov(null)},
   [0,.25,.5,.75,1].map(t=>fmtH(`g`,{key:t},fmtH(`line`,{x1:P.l,x2:w-P.r,y1:Y(mx*t),y2:Y(mx*t),stroke:`#eef2f7`}),fmtH(`text`,{x:P.l-8,y:Y(mx*t)+4,textAnchor:`end`},faFmt(mx*t,fmt)))),
   labels.map((l,i)=>i%step===0&&fmtH(`text`,{key:i,x:X(i),y:h-6,textAnchor:`middle`},l)),
   series.map((s,si)=>{let pts=s.values.map((v,i)=>v==null?null:[X(i),Y(Number(v))]),seg=[],cur=[];pts.forEach(p=>{p?cur.push(p):(cur.length&&seg.push(cur),cur=[])});cur.length&&seg.push(cur);
    return fmtH(`g`,{key:si},seg.map((sg,k)=>{let d=sg.map((p,i)=>(i?`L`:`M`)+p[0].toFixed(1)+` `+p[1].toFixed(1)).join(``);return fmtH(`g`,{key:k},s.area&&fmtH(`path`,{d:d+`L${sg[sg.length-1][0]} ${P.t+ih}L${sg[0][0]} ${P.t+ih}Z`,fill:s.color,opacity:.1}),fmtH(`path`,{d,fill:`none`,stroke:s.color,strokeWidth:2.2,strokeDasharray:s.dashed?`6 5`:void 0,strokeLinejoin:`round`}))}))}),
   hov!=null&&fmtH(`g`,null,fmtH(`line`,{x1:X(hov),x2:X(hov),y1:P.t,y2:P.t+ih,stroke:`#94a3b8`,strokeDasharray:`3 3`}),series.map((s,si)=>s.values[hov]!=null&&fmtH(`circle`,{key:si,cx:X(hov),cy:Y(Number(s.values[hov])),r:4,fill:`#fff`,stroke:s.color,strokeWidth:2})))),
  hov!=null&&fmtH(`div`,{className:`fa-tip`,style:{left:X(hov)/w*100+`%`,top:Math.min(...series.map(s=>s.values[hov]!=null?Y(Number(s.values[hov])):h))-8}},fmtH(`b`,null,labels[hov]),series.filter(s=>s.values[hov]!=null).map(s=>fmtH(`div`,{key:s.name},s.name+`: `+faFmt(s.values[hov],fmt)))),
  fmtH(`ul`,{className:`fa-legend`},series.map(s=>fmtH(`li`,{key:s.name},fmtH(`i`,{style:{background:s.color,opacity:s.dashed?.55:1}}),s.name))))}
function FaStack({labels,stacks,height,fmt}){let[ref,w]=faUseWidth(),[hov,setHov]=(0,x.useState)(null),h=height||240,P={l:52,r:8,t:10,b:26},iw=w-P.l-P.r,ih=h-P.t-P.b,n=labels.length;
 let tot=labels.map((_,i)=>stacks.reduce((a,s)=>a+(Number(s.values[i])||0),0)),[,mx]=faNice(Math.max(...tot,0)),bw=Math.max(2,iw/n*.7),X=i=>P.l+i*iw/n+(iw/n-bw)/2,Y=v=>P.t+ih-(v/mx)*ih,step=Math.max(1,Math.ceil(n/Math.max(2,Math.floor(iw/70))));
 return fmtH(`div`,{className:`fa-chart`,ref},fmtH(`svg`,{viewBox:`0 0 ${w} ${h}`,height:h,role:`img`,"aria-label":`Sales by service per period`,onMouseLeave:()=>setHov(null)},
  [0,.5,1].map(t=>fmtH(`g`,{key:t},fmtH(`line`,{x1:P.l,x2:w-P.r,y1:Y(mx*t),y2:Y(mx*t),stroke:`#eef2f7`}),fmtH(`text`,{x:P.l-8,y:Y(mx*t)+4,textAnchor:`end`},faFmt(mx*t,fmt)))),
  labels.map((l,i)=>{let acc=0;return fmtH(`g`,{key:i,onMouseEnter:()=>setHov(i)},fmtH(`rect`,{x:P.l+i*iw/n,y:P.t,width:iw/n,height:ih,fill:hov===i?`#f1f5f9`:`transparent`}),stacks.map(s=>{let v=Number(s.values[i])||0;if(!v)return null;let y0=Y(acc+v),hh=Y(acc)-y0;acc+=v;return fmtH(`rect`,{key:s.key,x:X(i),y:y0,width:bw,height:Math.max(.5,hh),fill:s.color,rx:bw>6?2:0})}),i%step===0&&fmtH(`text`,{x:X(i)+bw/2,y:h-6,textAnchor:`middle`},l))})),
  hov!=null&&fmtH(`div`,{className:`fa-tip`,style:{left:(X(hov)+bw/2)/w*100+`%`,top:Y(tot[hov])-8}},fmtH(`b`,null,labels[hov]+` · `+faFmt(tot[hov],fmt)),stacks.filter(s=>Number(s.values[hov])>0).map(s=>fmtH(`div`,{key:s.key},s.name+`: `+faFmt(s.values[hov],fmt)))),
  fmtH(`ul`,{className:`fa-legend`},stacks.map(s=>fmtH(`li`,{key:s.key},fmtH(`i`,{style:{background:s.color}}),s.name))))}
function FaDonut({items,center,sub,fmt,testid}){let tot=items.reduce((a,i)=>a+(Number(i.value)||0),0),R=60,r=40,c=75,acc=0,[hov,setHov]=(0,x.useState)(null);
 let arc=(a0,a1)=>{let p=(a,rr)=>[c+rr*Math.sin(a),c-rr*Math.cos(a)],l=a1-a0>Math.PI?1:0,[x0,y0]=p(a0,R),[x1,y1]=p(a1,R),[x2,y2]=p(a1,r),[x3,y3]=p(a0,r);return`M${x0} ${y0}A${R} ${R} 0 ${l} 1 ${x1} ${y1}L${x2} ${y2}A${r} ${r} 0 ${l} 0 ${x3} ${y3}Z`};
 let h=hov!=null?items[hov]:null;
 return fmtH(`div`,{className:`fa-donut`,"data-testid":testid},fmtH(`svg`,{viewBox:`0 0 150 150`,role:`img`,"aria-label":items.map(i=>`${i.label} ${faFmt(i.value,fmt)}`).join(`, `)},
  tot?items.map((it,i)=>{let v=Number(it.value)||0;if(!v)return null;let a0=acc/tot*Math.PI*2;acc+=v;let a1=Math.min(acc/tot*Math.PI*2,Math.PI*2-1e-4);return fmtH(`path`,{key:i,d:arc(a0,a1),fill:it.color,opacity:hov==null||hov===i?1:.35,onMouseEnter:()=>setHov(i),onMouseLeave:()=>setHov(null),stroke:`#fff`,strokeWidth:1.5})}):fmtH(`circle`,{cx:c,cy:c,r:(R+r)/2,fill:`none`,stroke:`#e2e8f0`,strokeWidth:R-r}),
  fmtH(`text`,{x:c,y:c-2,textAnchor:`middle`,style:{fontSize:`16px`,fontWeight:750,fill:`#0f172a`}},h?faFmt(h.value,fmt):center??faFmt(tot,fmt)),fmtH(`text`,{x:c,y:c+15,textAnchor:`middle`,style:{fontSize:`10px`}},h?(tot?Math.round(h.value/tot*100)+`%`:``):sub||`total`)),
  fmtH(`ul`,{className:`fa-legend`},items.map((it,i)=>fmtH(`li`,{key:i,onMouseEnter:()=>setHov(i),onMouseLeave:()=>setHov(null)},fmtH(`i`,{style:{background:it.color}}),fmtH(`span`,null,it.label),fmtH(`b`,{style:{marginLeft:`auto`}},faFmt(it.value,fmt)),fmtH(`small`,{className:`fa-muted`},tot?Math.round((Number(it.value)||0)/tot*100)+`%`:``)))))}
function FaHBars({items,fmt,color}){let mx=Math.max(...items.map(i=>Number(i.value)||0),1);return fmtH(`div`,{className:`fa-hbar`},items.map((it,i)=>[fmtH(`span`,{key:`l`+i,title:it.label},it.label),fmtH(`div`,{key:`b`+i},fmtH(`i`,{style:{width:Math.max(.5,(Number(it.value)||0)/mx*100)+`%`,background:it.color||color}})),fmtH(`b`,{key:`v`+i},faFmt(it.value,fmt),it.sub&&fmtH(`small`,{className:`fa-muted`},` `+it.sub))]))}
function FaFunnel({steps}){let top=Math.max(...steps.map(s=>s.count),1);return fmtH(`div`,{className:`fa-funnel`,"data-testid":`fa-funnel`},steps.map((s,i)=>{let prev=i?steps[i-1].count:null,conv=prev?Math.round(s.count/prev*1000)/10:null;
 return fmtH(`div`,{key:s.step,className:`fa-fstep`,title:s.note||``},fmtH(`span`,null,s.step),fmtH(`div`,{className:`bar`},fmtH(`i`,{style:{width:Math.max(2,s.count/top*100)+`%`,opacity:1-i*.12}}),fmtH(`em`,null,faNum(s.count))),fmtH(`small`,null,conv!=null&&isFinite(conv)?conv+`% of previous`:``))}))}
function FaSankey({flow,testid}){let[ref,w]=faUseWidth(),h=300,[hov,setHov]=(0,x.useState)(null);if(!flow||!flow.length)return fmtH(`div`,{className:`fa-empty`},`No bookings in this period.`);
 let cols=[[`channel`,k=>FA_CH[k]||faLabel(k)],[`module`,faModName],[`outcome`,k=>k]],tot=flow.reduce((a,f)=>a+f.count,0),gap=8,nodeW=12,X=[8,w/2-nodeW/2,w-nodeW-110];
 let OC={Paid:`#16a34a`,"Not paid":`#f59e0b`,Failed:`#dc2626`,Cancelled:`#64748b`},CH=[`#4f46e5`,`#0ea5e9`,`#14b8a6`,`#f97316`,`#e11d48`];
 let nodes=cols.map(([k],ci)=>{let m={};flow.forEach(f=>{m[f[k]]=(m[f[k]]||0)+f.count});let keys=Object.keys(m).sort((a,b)=>m[b]-m[a]),avail=h-gap*(keys.length-1),y=0,out={};keys.forEach((kk,i)=>{let hh=Math.max(3,m[kk]/tot*avail);out[kk]={y,h:hh,v:m[kk],o1:0,o2:0,color:ci===0?CH[i%5]:ci===1?FA_MOD_COLOR[kk]||`#64748b`:OC[kk]||`#64748b`};y+=hh+gap});return out});
 let links=[];[[0,1],[1,2]].forEach(([a,b])=>{let agg={};flow.forEach(f=>{let k=f[cols[a][0]]+`|`+f[cols[b][0]];agg[k]=(agg[k]||0)+f.count});Object.entries(agg).sort((p,q2)=>q2[1]-p[1]).forEach(([k,v])=>{let[s,t]=k.split(`|`),S=nodes[a][s],T=nodes[b][t],sh=v/S.v*S.h,th=v/T.v*T.h,y0=S.y+S.o1,y1=T.y+T.o2;S.o1+=sh;T.o2+=th;
  let x0=X[a]+nodeW,x1=X[b],mx=(x0+x1)/2;links.push({k:a+k,v,color:S.color,d:`M${x0} ${y0}C${mx} ${y0} ${mx} ${y1} ${x1} ${y1}L${x1} ${y1+th}C${mx} ${y1+th} ${mx} ${y0+sh} ${x0} ${y0+sh}Z`,label:cols[a][1](s)+` → `+cols[b][1](t)})})});
 return fmtH(`div`,{className:`fa-chart`,ref,"data-testid":testid},fmtH(`svg`,{viewBox:`0 0 ${w} ${h+4}`,height:h+4,role:`img`,"aria-label":`Bookings flowing from channel to service to outcome`},
  links.map(l=>fmtH(`path`,{key:l.k,d:l.d,fill:l.color,opacity:hov==null?.28:hov===l.k?.6:.08,onMouseEnter:()=>setHov(l.k),onMouseLeave:()=>setHov(null)},fmtH(`title`,null,l.label+`: `+faNum(l.v)))),
  nodes.map((col,ci)=>Object.entries(col).map(([k,n])=>fmtH(`g`,{key:ci+k},fmtH(`rect`,{x:X[ci],y:n.y,width:nodeW,height:n.h,rx:3,fill:n.color}),fmtH(`text`,{x:ci===0?X[ci]+nodeW+6:X[ci]+nodeW+6,y:n.y+n.h/2+4,style:{fill:`#0f172a`,fontWeight:600}},cols[ci][1](k)+` · `+faNum(n.v)))))))}
function FaHeat({grid}){let mx=Math.max(1,...grid.flat()),days=[`Mon`,`Tue`,`Wed`,`Thu`,`Fri`,`Sat`,`Sun`];return fmtH(`div`,null,fmtH(`div`,{className:`fa-heat`,role:`img`,"aria-label":`Bookings by weekday and hour`},
 fmtH(`span`),Array.from({length:24},(_,hh)=>fmtH(`span`,{key:`h`+hh,style:{justifyContent:`center`}},hh%3===0?hh:``)),
 grid.map((row,d)=>[fmtH(`span`,{key:`d`+d},days[d]),...row.map((v,hh)=>fmtH(`i`,{key:d+`-`+hh,title:`${days[d]} ${String(hh).padStart(2,`0`)}:00 · ${v} booking${v==1?``:`s`}`,style:{background:v?`rgba(79,70,229,${.12+.88*v/mx})`:`#f1f5f9`}}))])),
 fmtH(`p`,{className:`fa-muted`,style:{margin:`8px 0 0`}},`Darker = more bookings. Hover a square for the count.`))}
var faWorldCache=null;
function FaMap({countries}){let[geo,setGeo]=(0,x.useState)(faWorldCache),[hov,setHov]=(0,x.useState)(null);
 (0,x.useEffect)(()=>{if(geo)return;fetch(FA_WORLD_URL).then(r=>r.json()).then(j=>{faWorldCache=j;setGeo(j)}).catch(()=>{})},[]);
 let by={};(countries||[]).forEach(c=>{by[c.code]=c});let mx=Math.max(1,...(countries||[]).map(c=>c.count));
 if(!geo)return fmtH(`div`,{className:`fa-skel`,style:{height:`220px`}});
 return fmtH(`div`,{className:`fa-map fa-chart`},fmtH(`svg`,{viewBox:`0 0 960 500`,role:`img`,"aria-label":`Bookings by destination country`},
  Object.entries(geo).map(([k,c])=>fmtH(`path`,{key:k,d:c.d,className:by[k]?`on`:``},fmtH(`title`,null,c.n+(by[k]?` · ${by[k].count} booking${by[k].count==1?``:`s`}`:``)))),
  Object.values(by).map(c=>{let g=geo[c.code];if(!g)return null;return fmtH(`circle`,{key:c.code,cx:g.c[0],cy:g.c[1],r:5+Math.sqrt(c.count/mx)*22,onMouseEnter:()=>setHov(c),onMouseLeave:()=>setHov(null)},fmtH(`title`,null,`${c.name}: ${c.count}`))})),
  hov&&geo[hov.code]&&fmtH(`div`,{className:`fa-tip`,style:{left:geo[hov.code].c[0]/9.6+`%`,top:geo[hov.code].c[1]/500*100+`%`}},fmtH(`b`,null,hov.name),fmtH(`div`,null,faNum(hov.count)+` bookings`)))}
