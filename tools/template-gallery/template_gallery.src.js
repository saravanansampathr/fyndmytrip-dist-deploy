/* fyndmytrip template gallery layer (tools/template-gallery).
   Spliced into the compiled portal bundle by patch_template_gallery.py, after tools/approved-ui.
   - Template gallery: the 24 approved templates as cards. A partner sees the 20 it may use
     (FyndMyTrip's own 4 are never offered to partners); FyndMyTrip's own settings see all 24.
   - Preview: one click opens the real site, full screen, on a laptop or a phone, with the
     partner's name and logo. Customise changes colours, font, button shape and the search
     button text, live, before anything is saved.
   - fmtTgUse(): applies the saved font, button shape and search button text on every page.
   Bundle names used: x = React, Xs = auth store selector, Pf = /whitelabel/current query,
   fmtH = element helper, FMT_AP_T / FMT_AP_BY / fmtApPhoto = approved-ui layer. */

var FMT_TG_HOME = {d01: `Banner`, d04: `Scenic photo`, d11: `Floating search`, d02: `Board`};
var FMT_TG_PAGES = [[`/`, `Home`], [`/flights`, `Flights`], [`/hotels`, `Hotels`], [`/packages`, `Holidays`], [`/visa`, `Visa`]];
var FMT_TG_DESK = 1440;
// The address shown above the laptop preview: the partner's own domain, or this site's.
function fmtTgHost(d) { return d && /\./.test(d) ? d : location.host; }
var FMT_TG_SHAPES = [[`rounded`, `Rounded`], [`pill`, `Pill`], [`square`, `Square`]];
var FMT_TG_FONT_NAME = {inter: `Inter`, poppins: `Poppins`, manrope: `Manrope`, quicksand: `Quicksand`, lexend: `Lexend`, playfair: `Playfair Display`};

// ---- saved look on every page ---------------------------------------------------------------
function fmtTgShade(hex) {
  let n = parseInt(String(hex).slice(1), 16);
  if (!/^#[0-9a-f]{6}$/i.test(hex) || isNaN(n)) return hex;
  let c = s => Math.max(0, Math.round(((n >> s) & 255) * .86));
  return `#` + [16, 8, 0].map(s => c(s).toString(16).padStart(2, `0`)).join(``);
}
var fmtTgFontsDone = {};
function fmtTgFont(param) {
  if (!param || fmtTgFontsDone[param]) return;
  fmtTgFontsDone[param] = 1;
  let l = document.createElement(`link`);
  l.rel = `stylesheet`;
  l.href = `https://fonts.googleapis.com/css2?family=${param}&display=swap`;
  document.head.appendChild(l);
}
function fmtTgCleanLabel(v) {
  return typeof v === `string` ? v.replace(/[\u0000-\u001f"\\<>]/g, ``).trim().slice(0, 24) : ``;
}
function fmtTgApply(th) {
  let h = document.documentElement, st = h.style, c = h.classList, pv = window.FMT_PV;
  th = th || {};
  if (pv) {
    // The preview frame: the gallery changes the look live, so set what ThemeProvider sets.
    th.primary_color ? st.setProperty(`--color-brand-navy`, th.primary_color) : st.removeProperty(`--color-brand-navy`);
    if (th.accent_color) {
      st.setProperty(`--color-brand-teal`, th.accent_color);
      st.setProperty(`--color-brand-teal-dark`, fmtTgShade(th.accent_color));
    } else {
      st.removeProperty(`--color-brand-teal`);
      st.removeProperty(`--color-brand-teal-dark`);
    }
    if (th.font_family && pv.fs) { fmtTgFont(pv.fp); st.setProperty(`--brand-font-family`, pv.fs); }
  }
  c.toggle(`ap-tf`, !!th.font_family);
  FMT_TG_SHAPES.forEach(([k]) => c.toggle(`ap-bs-` + k, th.button_style === k));
  let label = fmtTgCleanLabel(th.cta_label);
  c.toggle(`ap-cl`, !!label);
  label ? st.setProperty(`--fmt-cta-label`, `"${label}"`) : st.removeProperty(`--fmt-cta-label`);
  fmtTgLabel = label;
  fmtTgAria();
}
// The search button keeps its own text in the page (other layers find it by that text);
// the chosen words are drawn over it and given to screen readers.
var fmtTgLabel = ``, fmtTgObs = null;
function fmtTgAria() {
  document.querySelectorAll(`.fpu-cta`).forEach(b => {
    if (fmtTgLabel) b.setAttribute(`aria-label`, fmtTgLabel);
    else if (b.dataset.fmtCl) b.removeAttribute(`aria-label`);
    fmtTgLabel ? b.dataset.fmtCl = `1` : delete b.dataset.fmtCl;
  });
  if (fmtTgLabel && !fmtTgObs && window.MutationObserver) {
    let t = 0;
    fmtTgObs = new MutationObserver(() => { if (t) return; t = requestAnimationFrame(() => { t = 0; fmtTgAria(); }); });
    fmtTgObs.observe(document.body, {childList: true, subtree: true});
  }
}
// Called at the top of FmtApRoot (always mounted).
function fmtTgUse() {
  let q = Pf(), u = Xs(e => e.auth.user), [, force] = (0, x.useState)(0);
  (0, x.useEffect)(() => {
    let f = () => force(n => n + 1);
    window.addEventListener(`fmt-pv`, f);
    return () => window.removeEventListener(`fmt-pv`, f);
  }, []);
  let th = window.FMT_PV ? window.FMT_PV.th : (u && u.tenant_theme) || (q.data && q.data.theme) || null;
  let key = JSON.stringify(th || {});
  // In the preview frame ThemeProvider (an ancestor, so its effect runs after this one) also
  // sets the colours from the first answer: apply after it, and again when that answer arrives.
  (0, x.useEffect)(() => {
    let run = () => fmtTgApply(th ? {...th} : null);
    if (!window.FMT_PV) { run(); return; }
    let id = requestAnimationFrame(run);
    return () => cancelAnimationFrame(id);
  }, [key, window.FMT_PV ? q.dataUpdatedAt || 0 : 0]);
}

// ---- gallery data ---------------------------------------------------------------------------
function fmtTgB64(o) {
  return btoa(unescape(encodeURIComponent(JSON.stringify(o)))).replace(/\+/g, `-`).replace(/\//g, `_`).replace(/=+$/, ``);
}
// The layer's own list has the layout; the API's approved_layout adds the palette (cta, ink, accent, bg, radius).
function fmtTgLook(t) { let a = FMT_AP_BY[t && t.id]; return a ? {...a, ...((t && t.approved_layout) || {})} : null; }
// Which templates this screen offers: FyndMyTrip's own site may use all 24; a partner the other 20.
function fmtTgList(all, master) {
  return (all || []).filter(t => t && t.family === `approved` && FMT_AP_BY[t.id] && (master || t.audience !== `admin`));
}
function fmtTgCleanTheme(th) {
  let o = {};
  [`primary_color`, `accent_color`].forEach(k => { if (/^#[0-9a-f]{6}$/i.test((th || {})[k] || ``)) o[k] = th[k]; });
  if (th && th.font_family) o.font_family = th.font_family;
  if (th && FMT_TG_SHAPES.some(([k]) => k === th.button_style)) o.button_style = th.button_style;
  let l = fmtTgCleanLabel(th && th.cta_label);
  if (l) o.cta_label = l;
  return o;
}
function fmtTgPreviewUrl(tpl, brand, theme, fonts, page) {
  let f = theme.font_family && fonts && fonts[theme.font_family];
  return (page || `/`) + `?fmtpv=` + fmtTgB64({t: tpl.id, n: brand.name || ``, l: brand.logo || ``, th: theme, fp: f ? f.google_param : ``, fs: f ? f.stack : ``});
}

// ---- one card -------------------------------------------------------------------------------
function FmtTgThumb({t}) {
  let a = fmtTgLook(t) || {}, ph = typeof fmtApPhoto === `function` ? fmtApPhoto(a.img) : null;
  let img = ph ? `/img/svc/${ph.key}-800.jpg` : ``;
  let dark = a.header === `brand`;
  return fmtH(`div`, {className: `fmt-tg-thumb home-${a.home} s-${a.search}`, style: {'--c': a.cta, '--i': a.ink, '--a': a.accent, '--b': a.bg, '--r': (a.radius || 12) / 2 + `px`}, "aria-hidden": `true`},
    fmtH(`div`, {className: `fmt-tg-th-bar` + (dark ? ` dark` : ``)}, fmtH(`i`, null), fmtH(`span`, null), fmtH(`span`, null), fmtH(`span`, null), fmtH(`b`, null)),
    fmtH(`div`, {className: `fmt-tg-th-hero`, style: img && a.home !== `d01` ? {backgroundImage: `url(${img})`} : null},
      a.home === `d01` && img && fmtH(`em`, {style: {backgroundImage: `url(${img})`}}),
      fmtH(`div`, {className: `fmt-tg-th-card`}, fmtH(`div`, {className: `fmt-tg-th-tabs`}, fmtH(`u`, null), fmtH(`u`, null), fmtH(`u`, null), fmtH(`u`, null)),
        fmtH(`div`, {className: `fmt-tg-th-fields`}, fmtH(`s`, null), fmtH(`s`, null), fmtH(`s`, null), fmtH(`b`, null)))),
    fmtH(`div`, {className: `fmt-tg-th-rows`}, fmtH(`i`, null), fmtH(`i`, null), fmtH(`i`, null)));
}
function FmtTgCard({t, current, chosen, canPick, onPreview, onPick}) {
  let a = fmtTgLook(t) || {};
  return fmtH(`article`, {className: `fmt-tg-card` + (current ? ` is-current` : ``) + (chosen ? ` is-chosen` : ``), "data-testid": `fmt-tg-card-${t.id}`},
    fmtH(`button`, {type: `button`, className: `fmt-tg-shot`, onClick: onPreview, "aria-label": `Preview ${t.name}`}, fmtH(FmtTgThumb, {t}), fmtH(`span`, {className: `fmt-tg-shot-hint`}, `Preview`)),
    fmtH(`div`, {className: `fmt-tg-meta`},
      fmtH(`div`, {className: `fmt-tg-name`}, fmtH(`b`, null, t.name),
        current ? fmtH(`em`, {className: `on`}, `Live now`) : chosen ? fmtH(`em`, null, `Chosen`) : null),
      fmtH(`p`, null, FMT_TG_HOME[a.home] || ``, ` · `, FMT_TG_FONT_NAME[a.font] || `Inter`, ` · `, a.results === `compact` ? `Compact results` : a.results === `roomy` ? `Roomy results` : `List results`),
      fmtH(`div`, {className: `fmt-tg-dots`}, [a.cta, a.ink, a.accent].map((c, i) => fmtH(`i`, {key: i, style: {background: c}, title: c})))),
    fmtH(`div`, {className: `fmt-tg-acts`},
      fmtH(`button`, {type: `button`, className: `fmt-btn fmt-btn-ghost`, onClick: onPreview, "data-testid": `fmt-tg-preview-${t.id}`}, `Preview`),
      canPick && !chosen && fmtH(`button`, {type: `button`, className: `fmt-btn fmt-btn-primary`, onClick: onPick, "data-testid": `fmt-tg-pick-${t.id}`}, `Use this`)));
}

// ---- full-screen preview with Customise -------------------------------------------------------
function FmtTgPreview({list, startId, brand, fonts, baseTheme, savedId, canPick, onPick, onClose}) {
  let [id, setId] = (0, x.useState)(startId), [device, setDevice] = (0, x.useState)(`desktop`), [page, setPage] = (0, x.useState)(`/`);
  let [panel, setPanel] = (0, x.useState)(canPick), ref = (0, x.useRef)(null), stage = (0, x.useRef)(null), [box, setBox] = (0, x.useState)({w: 0, h: 0});
  // Laptop view draws the site at a real laptop width (1440 px) and scales it to fit, so the
  // preview shows the desktop layout and not the tablet one.
  (0, x.useEffect)(() => {
    let el = stage.current; if (!el || !window.ResizeObserver) return;
    let ro = new ResizeObserver(() => { let r = el.getBoundingClientRect(); setBox({w: r.width, h: r.height}); });
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  // Customise starts from the saved colours only on the template already live; any other
  // template starts from its own palette.
  let startTheme = tid => tid === savedId ? fmtTgCleanTheme(baseTheme) : fmtTgCleanTheme({font_family: baseTheme && baseTheme.font_family, button_style: baseTheme && baseTheme.button_style, cta_label: baseTheme && baseTheme.cta_label});
  let [theme, setTheme] = (0, x.useState)(() => startTheme(startId));
  let tpl = list.find(t => t.id === id) || list[0], a = fmtTgLook(tpl) || {};
  let idx = list.indexOf(tpl), go = d => { let n = list[(idx + d + list.length) % list.length]; setId(n.id); setTheme(startTheme(n.id)); };
  // The frame loads once per template and page; colour changes go to it live.
  let src = (0, x.useMemo)(() => fmtTgPreviewUrl(tpl, brand, theme, fonts, page), [tpl.id, page]);
  // Send the look being tried to the frame: on every change, and again each time the frame
  // loads (switching laptop / phone or page loads it afresh).
  let themeNow = (0, x.useRef)(theme); themeNow.current = theme;
  let push = () => {
    let th = themeNow.current, f = fonts && th.font_family && fonts[th.font_family];
    try { ref.current && ref.current.contentWindow && ref.current.contentWindow.postMessage({type: `fmt-pv-update`, theme: th, fp: f ? f.google_param : ``, fs: f ? f.stack : ``}, location.origin); } catch (_) {}
  };
  (0, x.useEffect)(push, [JSON.stringify(theme)]);
  (0, x.useEffect)(() => {
    let k = e => {
      if (e.target && /^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName)) return;
      if (e.key === `Escape`) onClose();
      else if (e.key === `ArrowRight`) go(1);
      else if (e.key === `ArrowLeft`) go(-1);
    };
    window.addEventListener(`keydown`, k);
    document.body.style.overflow = `hidden`;
    return () => { window.removeEventListener(`keydown`, k); document.body.style.overflow = ``; };
  }, [idx]);
  let availW = Math.max(320, box.w - 36), availH = Math.max(320, box.h - 36);
  let dsk = device === `desktop` && box.w > 0, sc = Math.min(1, availW / FMT_TG_DESK);
  let set = (k, v) => setTheme(o => { let n = {...o}; v === `` || v == null ? delete n[k] : n[k] = v; return n; });
  let fontList = Object.entries(fonts || {});
  let colour = (k, label, hint, dflt) => fmtH(`label`, {className: `fmt-tg-field`},
    fmtH(`span`, null, label, fmtH(`small`, null, hint)),
    fmtH(`div`, {className: `fmt-tg-colour`},
      fmtH(`input`, {type: `color`, value: theme[k] || dflt, onChange: e => set(k, e.target.value), "data-testid": `fmt-tg-${k}`}),
      fmtH(`code`, null, theme[k] || dflt),
      theme[k] && fmtH(`button`, {type: `button`, onClick: () => set(k, null)}, `Template's`)));
  return fmtH(`div`, {className: `fmt-tg-pv`, role: `dialog`, "aria-modal": `true`, "aria-label": `Preview ${tpl.name}`, "data-testid": `fmt-tg-preview`},
    fmtH(`div`, {className: `fmt-tg-pv-top`},
      fmtH(`div`, {className: `fmt-tg-pv-title`},
        fmtH(`button`, {type: `button`, className: `fmt-tg-nav`, onClick: () => go(-1), "aria-label": `Previous template`}, `‹`),
        fmtH(`div`, null, fmtH(`b`, null, tpl.name), fmtH(`small`, null, `${idx + 1} of ${list.length} · ${FMT_TG_HOME[a.home] || ``}`)),
        fmtH(`button`, {type: `button`, className: `fmt-tg-nav`, onClick: () => go(1), "aria-label": `Next template`}, `›`)),
      fmtH(`div`, {className: `fmt-tg-seg`, role: `group`, "aria-label": `Page`}, FMT_TG_PAGES.map(([p, l]) => fmtH(`button`, {key: p, type: `button`, className: p === page ? `on` : ``, onClick: () => setPage(p)}, l))),
      fmtH(`div`, {className: `fmt-tg-seg`, role: `group`, "aria-label": `Device`},
        fmtH(`button`, {type: `button`, className: device === `desktop` ? `on` : ``, onClick: () => setDevice(`desktop`), "data-testid": `fmt-tg-desktop`}, `Laptop`),
        fmtH(`button`, {type: `button`, className: device === `phone` ? `on` : ``, onClick: () => setDevice(`phone`), "data-testid": `fmt-tg-phone`}, `Phone`)),
      fmtH(`div`, {className: `fmt-tg-pv-acts`},
        fmtH(`button`, {type: `button`, className: `fmt-btn fmt-btn-ghost` + (panel ? ` on` : ``), onClick: () => setPanel(!panel), "data-testid": `fmt-tg-customise`}, `Customise`),
        canPick && fmtH(`button`, {type: `button`, className: `fmt-btn fmt-btn-primary`, onClick: () => onPick(tpl, theme), "data-testid": `fmt-tg-use`}, `Use this template`),
        fmtH(`button`, {type: `button`, className: `fmt-tg-x`, onClick: onClose, "aria-label": `Close preview`}, `✕`))),
    fmtH(`div`, {className: `fmt-tg-pv-body`},
      fmtH(`div`, {className: `fmt-tg-stage ` + device, ref: stage},
        fmtH(`div`, {className: `fmt-tg-device`, style: dsk ? {width: Math.round(FMT_TG_DESK * sc), height: Math.round(availH), flex: `none`} : null},
          device === `desktop` && fmtH(`div`, {className: `fmt-tg-chrome`}, fmtH(`i`, null), fmtH(`i`, null), fmtH(`i`, null), fmtH(`span`, null, fmtTgHost(brand.domain) + page)),
          fmtH(`div`, {className: `fmt-tg-view`},
            fmtH(`iframe`, {ref, key: tpl.id + page, src, onLoad: () => setTimeout(push, 300), title: `${tpl.name} preview`, "data-testid": `fmt-tg-frame`,
              style: dsk ? {width: FMT_TG_DESK, height: Math.round((availH - 34) / sc), transform: `scale(${sc})`, transformOrigin: `0 0`} : null})))),
      panel && fmtH(`aside`, {className: `fmt-tg-side`, "aria-label": `Customise`},
        fmtH(`h3`, null, `Customise`),
        fmtH(`p`, null, canPick ? `Changes show here at once. They go live only when you choose the template and press Save.` : `Try colours and fonts here. Choose a template for a partner under Tenants › White-label settings.`),
        colour(`accent_color`, `Buttons and search`, `Search button, tabs, links`, a.cta || `#ff234f`),
        colour(`primary_color`, `Headings and dark areas`, `Titles, footer, agent bar`, a.ink || `#1e1c66`),
        fmtH(`label`, {className: `fmt-tg-field`}, fmtH(`span`, null, `Font`),
          fmtH(`select`, {value: theme.font_family || ``, onChange: e => set(`font_family`, e.target.value), "data-testid": `fmt-tg-font`},
            fmtH(`option`, {value: ``}, `Template's (${FMT_TG_FONT_NAME[a.font] || `Inter`})`),
            fontList.map(([k, f]) => fmtH(`option`, {key: k, value: k}, f.label || k)))),
        fmtH(`div`, {className: `fmt-tg-field`}, fmtH(`span`, null, `Button shape`),
          fmtH(`div`, {className: `fmt-tg-seg small`},
            fmtH(`button`, {type: `button`, className: !theme.button_style ? `on` : ``, onClick: () => set(`button_style`, null)}, `Template's`),
            FMT_TG_SHAPES.map(([k, l]) => fmtH(`button`, {key: k, type: `button`, className: theme.button_style === k ? `on` : ``, onClick: () => set(`button_style`, k), "data-testid": `fmt-tg-shape-${k}`}, l)))),
        fmtH(`label`, {className: `fmt-tg-field`}, fmtH(`span`, null, `Search button text`, fmtH(`small`, null, `Up to 24 letters, for example "Find trips"`)),
          fmtH(`input`, {type: `text`, maxLength: 24, value: theme.cta_label || ``, placeholder: `Search`, onChange: e => set(`cta_label`, e.target.value), "data-testid": `fmt-tg-cta-label`})),
        fmtH(`button`, {type: `button`, className: `fmt-tg-reset`, onClick: () => setTheme({})}, `Back to the template's own look`))));
}

// ---- the gallery ----------------------------------------------------------------------------
// Props from the settings forms: templates, selectedId, onSelect (picks the template);
// fmtBrand {name, logo_url}; fmtTheme + fmtSetTheme (the form's theme); fmtFonts (catalog);
// fmtMaster (FyndMyTrip's own site). With no onSelect it only previews (Theme studio page).
function FmtTemplateGallery(p) {
  let master = !!p.fmtMaster, all = p.templates || [], list = fmtTgList(all, master);
  let saved = (0, x.useRef)(p.selectedId), [pv, setPv] = (0, x.useState)(null), [q, setQ] = (0, x.useState)(``), [home, setHome] = (0, x.useState)(``);
  let canPick = typeof p.onSelect === `function`, cur = all.find(t => t.id === p.selectedId);
  let brand = {name: p.fmtBrand && p.fmtBrand.name ? String(p.fmtBrand.name).replace(/\s*\((master|default)\)\s*$/i, ``) : `FyndMyTrip`, logo: p.fmtBrand && p.fmtBrand.logo_url || ``, domain: p.fmtBrand && p.fmtBrand.domain || ``};
  let pick = (tpl, theme) => {
    p.onSelect(tpl);
    if (typeof p.fmtSetTheme === `function`) {
      let base = {...(p.fmtTheme || {})};
      [`primary_color`, `accent_color`, `font_family`, `button_style`, `cta_label`].forEach(k => { base[k] = theme && theme[k] != null ? theme[k] : null; });
      p.fmtSetTheme(base);
    }
    setPv(null);
  };
  let shown = list.filter(t => (!home || (fmtTgLook(t) || {}).home === home) && (!q || String(t.name).toLowerCase().includes(q.toLowerCase())));
  let own = shown.filter(t => t.audience === `admin`), partner = shown.filter(t => t.audience !== `admin`);
  let grid = items => fmtH(`div`, {className: `fmt-tg-grid`}, items.map(t => fmtH(FmtTgCard, {key: t.id, t, current: t.id === saved.current, chosen: t.id === p.selectedId, canPick,
    onPreview: () => setPv(t.id), onPick: () => pick(t, t.id === saved.current ? fmtTgCleanTheme(p.fmtTheme) : {})})));
  return fmtH(`div`, {className: `fmt-tg`, "data-testid": `fmt-template-gallery`},
    fmtH(`div`, {className: `fmt-tg-head`},
      fmtH(`div`, null,
        fmtH(`b`, null, cur ? `Live now: ${cur.name}` : canPick ? `Live now: Classic Navy (older design)` : `${list.length} ready-made templates`,
          canPick && saved.current !== p.selectedId && fmtH(`em`, {className: `fmt-unsaved`}, `Chosen, press Save to put it live`)),
        fmtH(`span`, null, master ? `FyndMyTrip's own site can use all ${list.length}. The ${list.filter(t => t.audience === `admin`).length} marked FyndMyTrip are never offered to partners.` : `Pick any of these ${list.length} ready-made designs, then make it yours with your colours, font, button shape and search button text. Press Preview to see your whole site, on a laptop and a phone.`),
        cur && cur.family !== `approved` && fmtH(`span`, {className: `fmt-tg-old`}, `This site uses an older design. Choose one below to switch to the new look.`)),
      fmtH(`div`, {className: `fmt-tg-filter`},
        fmtH(`div`, {className: `fmt-tg-seg small`, role: `group`, "aria-label": `Home page style`},
          fmtH(`button`, {type: `button`, className: !home ? `on` : ``, onClick: () => setHome(``)}, `All`),
          Object.entries(FMT_TG_HOME).map(([k, l]) => fmtH(`button`, {key: k, type: `button`, className: home === k ? `on` : ``, onClick: () => setHome(k)}, l))),
        fmtH(`input`, {type: `search`, value: q, placeholder: `Find a template`, "aria-label": `Find a template`, onChange: e => setQ(e.target.value)}))),
    master && own.length > 0 && fmtH(`h4`, {className: `fmt-tg-sec`}, `FyndMyTrip's own site`),
    master && own.length > 0 && grid(own),
    master && partner.length > 0 && fmtH(`h4`, {className: `fmt-tg-sec`}, `Partner templates`),
    grid(master ? partner : shown),
    shown.length === 0 && fmtH(`p`, {className: `fmt-muted`}, `No template matches.`),
    pv && fmtH(FmtTgPreview, {list: shown.length ? shown : list, startId: pv, brand, fonts: p.fmtFonts, baseTheme: p.fmtTheme || {}, savedId: saved.current, canPick, onPick: pick, onClose: () => setPv(null)}));
}

// ---- Theme studio page: the gallery, preview only -------------------------------------------
function FmtTgStudioPage() {
  let u = Xs(e => e.auth.user), platform = u && [`super_admin`, `staff`].includes(u.role);
  let [data, setData] = (0, x.useState)(null), [err, setErr] = (0, x.useState)(``);
  (0, x.useEffect)(() => { K.get(`/whitelabel/templates`).then(r => setData(r.data)).catch(e => setErr(q(e))); }, []);
  return fmtH(`div`, {className: `fmt-studio-page`},
    fmtH(`div`, {className: `fmt-page-head`}, fmtH(`div`, null, fmtH(`h1`, null, `Template gallery`),
      fmtH(`p`, null, platform ? `Every ready-made template, previewed on the real site. A partner chooses one, and makes it its own, under Tenants › White-label settings.` : `Your storefront template is chosen in White-label settings.`))),
    err && fmtH(`p`, {className: `fmt-tg-err`}, err),
    !data && !err && fmtH(`p`, {className: `fmt-muted`}, `Loading templates…`),
    data && fmtH(FmtTemplateGallery, {templates: data.data || [], fmtFonts: data.fonts, fmtMaster: platform}));
}
