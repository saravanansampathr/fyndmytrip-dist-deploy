// Theme studio: browse the 54 storefront templates and walk each one through
// the whole journey (home, results, details, travellers, payment,
// confirmation) in a desktop frame and a phone frame side by side, using the
// storefront's preview mode (index.html?preview=1). Opened on its own
// (/store/studio.html) or embedded in the portal's white-label settings
// (?embed=1), where "Use this template" tells the portal which one to save.
//   ?template=N  start on template N        ?selected=N  the partner's current one
//   ?page=home|results|details|travellers|payment|done   ?device=both|desktop|phone
//   ?brand=Name&logo=URL  show the partner's name and logo in the preview
//   ?focus=1  full-screen mode: no template list, the frames as large as the
//             window allows (desktop at real size on a wide screen), with
//             previous/next arrows and the ← → keys to step through templates
import { TEMPLATES } from './templates.js';
import { PAGES } from './preview.js';

const P = new URLSearchParams(location.search);
const EMBED = P.get('embed') === '1';
const SELECTED = +P.get('selected') || 0;
const BRAND = { brand: P.get('brand') || '', logo: P.get('logo') || '' };
const S = {
  id: +P.get('template') || SELECTED || 1,
  page: PAGES[P.get('page')] ? P.get('page') : 'home',
  device: ['both', 'desktop', 'phone'].includes(P.get('device')) ? P.get('device') : 'both',
  q: '', scheme: '',
  focus: P.get('focus') === '1',
};
// On a phone-sized screen the desktop frame is too small to read: start on the phone frame.
if (!P.get('device') && innerWidth < 700) S.device = 'phone';
const LABELS = { home: 'Home & search', results: 'Results', details: 'Fare details', travellers: 'Travellers', payment: 'Payment', done: 'Confirmation' };
const AXIS_NAMES = { header: 'Header', hero: 'Search', results: 'Results', details: 'Details', travellers: 'Travellers', payment: 'Payment', footer: 'Footer' };
const $ = (id) => document.getElementById(id);
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const cap = (s) => s[0].toUpperCase() + s.slice(1).replace(/-/g, ' ');

document.documentElement.classList.toggle('st-embed', EMBED);
if (EMBED) $('st-use').hidden = false;

function previewUrl(t, page) {
  const q = new URLSearchParams({ template: t.id, preview: '1' });
  if (BRAND.brand) q.set('brand', BRAND.brand);
  if (BRAND.logo) q.set('logo', BRAND.logo);
  return `index.html?${q}${PAGES[page]}`;
}

function visible() {
  const q = S.q.trim().toLowerCase();
  return TEMPLATES.filter((t) => (!S.scheme || (S.scheme === 'dark') === t.dark) && (!q || `${t.name} ${t.audience} ${t.id}`.toLowerCase().includes(q)));
}

function renderList() {
  const list = visible();
  $('st-count').textContent = `${list.length} of ${TEMPLATES.length} templates`;
  $('st-list').innerHTML = list.map((t) => `<li><button type="button" class="st-item ${t.id === S.id ? 'on' : ''}" data-id="${t.id}" aria-current="${t.id === S.id}">
    <span class="st-sw" style="--p:${t.colors.primary};--a:${t.colors.accent};--b:${t.colors.bg}"><i></i><i></i><i></i></span>
    <span class="st-item-txt"><b>${esc(t.name)}</b><small>${esc(t.audience)}</small></span>
    ${t.id === SELECTED ? '<em class="st-tag">Current</em>' : t.dark ? '<em class="st-tag st-tag-dark">Dark</em>' : ''}
  </button></li>`).join('') || '<li class="st-empty">No template matches. Try another word.</li>';
  $('st-list').querySelectorAll('[data-id]').forEach((b) => b.addEventListener('click', () => choose(+b.dataset.id)));
}

function renderMeta(t) {
  $('st-meta').innerHTML = `<div class="st-meta-name"><span class="st-sw st-sw-lg" style="--p:${t.colors.primary};--a:${t.colors.accent};--b:${t.colors.bg}"><i></i><i></i><i></i></span><div><h2>${esc(t.name)} <small>Template ${t.id}</small></h2><p>${esc(t.audience)}. Type set in ${esc(t.fonts.head)}${t.fonts.body !== t.fonts.head ? ` and ${esc(t.fonts.body)}` : ''}, ${t.radius ? `${t.radius} px corners` : 'square corners'}${t.dark ? ', dark background' : ''}.</p></div></div>
    <ul class="st-axes" aria-label="Page layouts in this template">${Object.entries(t.layout).map(([k, v]) => `<li><span>${AXIS_NAMES[k]}</span>${cap(v)}</li>`).join('')}</ul>`;
  const use = $('st-use');
  use.disabled = t.id === SELECTED;
  use.textContent = t.id === SELECTED ? 'Current template' : `Use ${t.name}`;
}

function renderPages() {
  $('st-pages').innerHTML = Object.keys(PAGES).map((k, i) => `<button type="button" data-page="${k}" class="${S.page === k ? 'on' : ''}" aria-pressed="${S.page === k}"><span>${i + 1}</span>${LABELS[k]}</button>`).join('');
  $('st-pages').querySelectorAll('[data-page]').forEach((b) => b.addEventListener('click', () => { S.page = b.dataset.page; update(); }));
}

function load(frame, url) {
  // Same template and page: nothing to reload. A hash-only change navigates
  // inside the running storefront instead of reloading the whole page.
  const want = new URL(url, location.href);
  let cur = null; try { cur = new URL(frame.contentWindow.location.href); } catch { /* not loaded */ }
  if (cur && cur.search === want.search && cur.pathname === want.pathname) { if (cur.hash !== want.hash) frame.contentWindow.location.hash = want.hash; return; }
  frame.closest('.st-viewport').classList.add('loading');
  frame.src = url;
}

function fit() {
  const stage = $('st-stage');
  const w = stage.clientWidth;
  // In full-screen mode the frames also fit the window height.
  const room = S.focus ? Math.max(320, innerHeight - stage.getBoundingClientRect().top - 70) : Infinity;
  const both = S.device === 'both' && w > 560;
  const phoneMax = S.focus ? Math.min(390, Math.round((room - 46) * 390 / 780)) : 330;
  let phoneW = S.device === 'desktop' ? 0 : S.device === 'phone' ? Math.min(phoneMax, w) : both ? Math.min(S.focus ? phoneMax : 300, Math.round(w * 0.3)) : Math.min(300, w);
  phoneW = Math.max(200, phoneW);
  const deskSpace = S.device === 'phone' ? 0 : both ? w - phoneW - 28 : w;
  const ds = Math.min(1, deskSpace / 1366, (room - 40) / 860);
  const dvp = $('st-desk-vp');
  dvp.style.setProperty('--s', ds); dvp.style.width = Math.round(1366 * ds) + 'px'; dvp.style.height = Math.round(860 * ds) + 'px';
  const ps = phoneW / 390;
  const pvp = $('st-phone-vp');
  pvp.style.setProperty('--s', ps); pvp.style.width = Math.round(390 * ps) + 'px'; pvp.style.height = Math.round(780 * ps) + 'px';
  stage.dataset.device = S.device; stage.classList.toggle('stacked', S.device === 'both' && !both);
}

function update() {
  const t = TEMPLATES.find((x) => x.id === S.id) || TEMPLATES[0];
  const url = previewUrl(t, S.page);
  if (S.device !== 'phone') load($('st-desk'), url);
  if (S.device !== 'desktop') load($('st-ph'), url);
  $('st-url').textContent = (BRAND.brand ? BRAND.brand.toLowerCase().replace(/[^a-z0-9]+/g, '') + '.com' : location.host) + ' · ' + LABELS[S.page];
  $('st-open').href = url;
  document.querySelectorAll('#st-device [data-device]').forEach((b) => b.setAttribute('aria-checked', String(b.dataset.device === S.device)));
  document.querySelectorAll('#st-scheme [data-scheme]').forEach((b) => b.setAttribute('aria-checked', String(b.dataset.scheme === S.scheme)));
  document.documentElement.classList.toggle('st-focus', S.focus);
  $('st-focus').setAttribute('aria-pressed', String(S.focus)); $('st-focus').textContent = S.focus ? 'Exit full screen' : 'Full screen';
  renderMeta(t); renderPages(); fit();
  const q = new URLSearchParams(location.search); q.set('template', t.id); q.set('page', S.page); q.set('device', S.device);
  if (S.focus) q.set('focus', '1'); else q.delete('focus');
  history.replaceState(null, '', '?' + q);
}

function choose(id) {
  S.id = id;
  $('st-list').querySelectorAll('[data-id]').forEach((b) => { const on = +b.dataset.id === id; b.classList.toggle('on', on); b.setAttribute('aria-current', String(on)); });
  update();
  if (EMBED) parent.postMessage({ type: 'fmt-studio-view', templateId: id }, '*');
}

['st-desk', 'st-ph'].forEach((id) => $(id).addEventListener('load', () => $(id).closest('.st-viewport').classList.remove('loading')));
document.querySelectorAll('#st-device [data-device]').forEach((b) => b.addEventListener('click', () => { S.device = b.dataset.device; update(); }));
document.querySelectorAll('#st-scheme [data-scheme]').forEach((b) => b.addEventListener('click', () => { S.scheme = b.dataset.scheme; renderList(); update(); }));
$('st-q').addEventListener('input', (e) => { S.q = e.target.value; renderList(); });
$('st-list').addEventListener('keydown', (e) => {
  if (!['ArrowDown', 'ArrowUp'].includes(e.key)) return;
  const items = [...$('st-list').querySelectorAll('[data-id]')]; const i = items.indexOf(document.activeElement);
  const n = items[Math.max(0, Math.min(items.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)))];
  if (n) { e.preventDefault(); n.focus(); choose(+n.dataset.id); }
});
$('st-use').addEventListener('click', () => {
  // The portal embedding this page checks the message comes from its own
  // storefront origin before it changes the setting.
  parent.postMessage({ type: 'fmt-studio-use', templateId: S.id }, '*');
  $('st-use').textContent = 'Chosen. Save your settings to publish it';
  $('st-use').disabled = true;
});
addEventListener('resize', fit);
// The portal's "Full screen" button switches this mode from outside.
addEventListener('message', (m) => { if (m.source === parent && m.data && m.data.type === 'fmt-studio-set-focus' && S.focus !== !!m.data.on) { S.focus = !!m.data.on; update(); } });
// The portal's template gallery asks to show one template (its "Preview" button).
addEventListener('message', (m) => { if (m.source === parent && m.data && m.data.type === 'fmt-studio-show' && TEMPLATES.some((t) => t.id === +m.data.templateId) && S.id !== +m.data.templateId) { choose(+m.data.templateId); document.querySelector('.st-item.on')?.scrollIntoView({ block: 'nearest' }); } });
// Step through templates without the list (works in full-screen mode too).
function step(d) { const list = visible().length ? visible() : TEMPLATES; const i = list.findIndex((t) => t.id === S.id); choose(list[(i + d + list.length) % list.length].id); document.querySelector('.st-item.on')?.scrollIntoView({ block: 'nearest' }); }
$('st-prev').addEventListener('click', () => step(-1));
$('st-next').addEventListener('click', () => step(1));
$('st-focus').addEventListener('click', () => { S.focus = !S.focus; update(); if (EMBED) parent.postMessage({ type: 'fmt-studio-focus', on: S.focus }, '*'); });
function onKey(e) {
  if (e.target.closest?.('input, textarea, select') || e.metaKey || e.ctrlKey || e.altKey) return;
  if (e.key === 'ArrowRight') step(1);
  else if (e.key === 'ArrowLeft') step(-1);
  else if (e.key === 'f' || e.key === 'F') $('st-focus').click();
  else if (e.key === 'Escape' && S.focus) $('st-focus').click();
}
addEventListener('keydown', onKey);
// A preview page can take keyboard focus (a click inside it, or its own
// autofocus); keep the studio's keys (Esc, arrows, F) working from there too.
['st-desk', 'st-ph'].forEach((id) => $(id).addEventListener('load', () => { try { $(id).contentWindow.addEventListener('keydown', onKey); } catch (_) { /* other origin */ } }));
renderList(); update();
document.querySelector('.st-item.on')?.scrollIntoView({ block: 'center' });
