
// ---- global search: Ctrl+K anywhere in the portal ---------------------------------
function FaGlobalSearch(){let u=Xs(e=>e.auth.user),nav=ht(),[open,setOpen]=(0,x.useState)(!1),[term,setTerm]=(0,x.useState)(``),[dq,setDq]=(0,x.useState)(``),[sel,setSel]=(0,x.useState)(0),inp=(0,x.useRef)(null);
 let allowed=u&&[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`].includes(u.role);
 (0,x.useEffect)(()=>{if(!allowed)return;let k=e=>{let t=e.target,typing=t&&(t.tagName===`INPUT`||t.tagName===`TEXTAREA`||t.isContentEditable);if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()===`k`||e.key===`/`&&!typing){e.preventDefault();setOpen(!0)}};window.addEventListener(`keydown`,k);return()=>window.removeEventListener(`keydown`,k)},[allowed]);
 (0,x.useEffect)(()=>{let t=setTimeout(()=>{setDq(term);setSel(0)},220);return()=>clearTimeout(t)},[term]);
 (0,x.useEffect)(()=>{open&&setTimeout(()=>inp.current&&inp.current.focus(),20)},[open]);
 faEsc(open,()=>setOpen(!1));
 let qy=zi({queryKey:[`fa-gs`,dq],queryFn:async()=>(await K.get(`/admin/search`,{params:{q:dq}})).data.data,enabled:open&&dq.trim().length>=2,placeholderData:p=>p,retry:!1});
 if(!allowed)return null;
 let quick=[[`/analytics`,`Analytics`,`Sales, profit and trends for every service`],[`/bookings-desk`,`Bookings desk`,`Every booking with filters and export`],[`/group-desk`,`Group desk`,`Group requests for every service`],[`/ai-automation`,`AI & automation`,`Auto-ticketing, workflow rules, ask your data`],[`/holiday-pricing`,`Holiday & group pricing`,`Month-wise, seasonal and group prices`],[`/theme-studio`,`Theme studio`,`Preview storefront templates full screen`]].filter(a=>a[0]===`/ai-automation`?[`super_admin`,`staff`].includes(u.role):a[0]===`/holiday-pricing`?[`super_admin`,`staff`,`partner_admin`,`agent`].includes(u.role):![`agent`,`sub_agent`,`staff_user`].includes(u.role)||[`/bookings-desk`,`/group-desk`,`/analytics`].includes(a[0]));
 let groups=dq.trim().length>=2&&qy.data?qy.data.groups:[{type:`go`,label:`Go to`,items:quick.map(([l,t,s])=>({id:l,title:t,subtitle:s,link:l}))}];
 let flat=groups.flatMap(g=>g.items);
 let go=it=>{setOpen(!1);setTerm(``);it&&it.link&&nav(it.link)};
 let key=e=>{if(e.key===`ArrowDown`){e.preventDefault();setSel(s=>Math.min(flat.length-1,s+1))}else if(e.key===`ArrowUp`){e.preventDefault();setSel(s=>Math.max(0,s-1))}else if(e.key===`Enter`){e.preventDefault();go(flat[sel])}};
 let idx=-1;
 return fmtH(x.Fragment,null,
  fmtH(`button`,{type:`button`,className:`fa-gs-btn`,onClick:()=>setOpen(!0),"aria-label":`Search everything`,title:`Search everything (Ctrl K)`,"data-testid":`fa-gs-open`},fmtH(`svg`,{width:16,height:16,viewBox:`0 0 24 24`,fill:`none`,stroke:`currentColor`,strokeWidth:2.2,"aria-hidden":`true`},fmtH(`circle`,{cx:11,cy:11,r:7}),fmtH(`path`,{d:`m20 20-3.5-3.5`})),fmtH(`span`,null,`Search`),fmtH(`kbd`,null,`Ctrl K`)),
  open&&fmtH(`div`,{className:`fa-ov center`,style:{zIndex:100},onClick:e=>{e.target===e.currentTarget&&setOpen(!1)}},fmtH(`div`,{className:`fa-gs`,role:`dialog`,"aria-modal":`true`,"aria-label":`Search everything`,"data-testid":`fa-gs`},
   fmtH(`input`,{ref:inp,type:`search`,placeholder:`Search bookings, PNR, travellers, people, accounts, packages, tickets…`,"aria-label":`Search everything`,value:term,onChange:e=>setTerm(e.target.value),onKeyDown:key,role:`combobox`,"aria-expanded":`true`,"aria-controls":`fa-gs-res`}),
   fmtH(`div`,{className:`fa-gs-res`,id:`fa-gs-res`,role:`listbox`},qy.isFetching&&dq.length>=2&&!qy.data?fmtH(`div`,{className:`fa-skel`,style:{margin:`10px`}}):
    groups.length?groups.map(g=>fmtH(`div`,{key:g.type},fmtH(`h3`,null,g.label),g.items.map(it=>{idx++;let me=idx;return fmtH(`a`,{key:g.type+it.id,href:it.link,role:`option`,"aria-selected":sel===me,onMouseEnter:()=>setSel(me),onClick:e=>{e.preventDefault();go(it)}},it.title,fmtH(`small`,null,it.subtitle))}))):fmtH(`div`,{className:`fa-empty`},`No matches for “${dq}”.`)),
   fmtH(`div`,{className:`fa-gs-foot`},fmtH(`span`,null,`↑ ↓ to move`),fmtH(`span`,null,`Enter to open`),fmtH(`span`,null,`Esc to close`)))))}
