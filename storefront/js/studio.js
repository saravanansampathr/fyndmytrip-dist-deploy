// Theme studio: browse the 54 storefront templates and walk each one through
// the whole journey (home, results, details, travellers, payment,
// confirmation) in a desktop frame and a phone frame side by side, using the
// storefront's preview mode (index.html?preview=1). Opened on its own
// (/store/studio.html) or embedded in the portal's white-label settings
// (?embed=1), where "Use this template" tells the portal which one to save.
//   ?template=N  start on template N        ?selected=N  the partner's current one
//   ?page=home|results|details|travellers|payment|done   ?device=both|desktop|phone
//   ?brand=Name&logo=URL  show the partner's name and logo in the preview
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
};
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
  const both = S.device === 'both' && w > 560;
  const phoneW = S.device === 'desktop' ? 0 : S.device === 'phone' ? Math.min(330, w) : both ? Math.min(300, Math.round(w * 0.3)) : Math.min(300, w);
  const deskSpace = S.device === 'phone' ? 0 : both ? w - phoneW - 28 : w;
  const ds = Math.min(1, deskSpace / 1366);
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
  renderMeta(t); renderPages(); fit();
  const q = new URLSearchParams(location.search); q.set('template', t.id); q.set('page', S.page); q.set('device', S.device);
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
renderList(); update();
document.querySelector('.st-item.on')?.scrollIntoView({ block: 'center' });
