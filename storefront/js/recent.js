// Recent searches and the results date strip, shared by every template.
// Searches are kept only in this browser (localStorage), per site.
import { esc, icon } from './ui.js';
import { SERVICES } from './services.js';

const KEY = 'fmt.sf.recent.v1';
const MAX = 6;
const qs = (o) => new URLSearchParams(o).toString();
const all = () => { try { const v = JSON.parse(localStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v : []; } catch { return []; } };
const short = (d) => { const t = new Date(String(d).slice(0, 10) + 'T00:00:00'); return isNaN(t) ? '' : t.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }); };
const iso = (t) => `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}-${String(t.getDate()).padStart(2, '0')}`;
const dateField = (svc) => (svc.fields.find((f) => f.type === 'date') || {}).name;

function label(svc, q) {
  const places = svc.fields.filter((f) => f.kind === 'place').map((f) => q[f.name]).filter(Boolean);
  const df = dateField(svc);
  return { title: places.join(' → ') || svc.label, sub: df && q[df] ? short(q[df]) : '' };
}

export function remember(key, q) {
  try {
    const svc = SERVICES[key]; if (!svc) return;
    const l = label(svc, q);
    const list = all().filter((r) => !(r.svc === key && r.title === l.title));
    list.unshift({ svc: key, ...l, q, at: Date.now() });
    localStorage.setItem(KEY, JSON.stringify(list.slice(0, 30)));
  } catch { /* storage off */ }
}

// Past dates move forward to tomorrow so a re-run never searches yesterday.
function fresh(svc, q) {
  const out = { ...q }; const today = new Date(); today.setHours(0, 0, 0, 0);
  const dates = svc.fields.filter((f) => f.type === 'date').map((f) => f.name);
  const first = dates.map((d) => out[d]).find(Boolean); if (!first) return out;
  const f = new Date(first + 'T00:00:00'); if (f >= today) return out;
  const shift = Math.round((today - f) / 864e5) + 1;
  dates.forEach((d) => { if (out[d]) { const t = new Date(out[d] + 'T00:00:00'); t.setDate(t.getDate() + shift); out[d] = iso(t); } });
  return out;
}

export function recentHtml(key) {
  const svc = SERVICES[key]; if (!svc) return '';
  const mine = all().filter((r) => r.svc === key).slice(0, MAX);
  if (!mine.length) return '';
  return `<section class="sec ota-recent" data-testid="sf-recent"><div class="wrap"><div class="ota-recent-head"><h2>Recent searches</h2><button type="button" class="ota-link-btn" data-recent-clear="${esc(key)}">Clear</button></div><div class="ota-recent-row">${mine.map((r) => `<a class="ota-recent-chip" href="#/results/${key}?${qs(fresh(svc, r.q))}">${icon(svc.icon, 18)}<span><b>${esc(r.title)}</b>${r.sub ? `<small>${esc(r.sub)}</small>` : ''}</span></a>`).join('')}</div></div></section>`;
}

export function bindRecent(root) {
  root.querySelectorAll('[data-recent-clear]').forEach((b) => b.addEventListener('click', () => {
    try { localStorage.setItem(KEY, JSON.stringify(all().filter((r) => r.svc !== b.dataset.recentClear))); } catch { /* ignore */ }
    b.closest('.ota-recent')?.remove();
  }));
}

// Seven days around the searched date; each is a link to that day's results.
export function dateStrip(key, q, cheapest) {
  const svc = SERVICES[key]; const df = dateField(svc); if (!df || !q[df]) return '';
  const base = new Date(q[df] + 'T00:00:00'); if (isNaN(base)) return '';
  const today = new Date(); today.setHours(0, 0, 0, 0);
  const out = [];
  for (let i = -3; i <= 3; i++) {
    const d = new Date(base); d.setDate(d.getDate() + i); if (d < today) continue;
    const nq = { ...q, [df]: iso(d) };
    if (key === 'hotel' && q.check_out_date) { const n = Math.max(1, Math.round((new Date(q.check_out_date) - new Date(q.check_in_date)) / 864e5)); const co = new Date(d); co.setDate(co.getDate() + n); nq.check_out_date = iso(co); }
    const on = i === 0;
    out.push(`<a class="ota-date${on ? ' is-on' : ''}" ${on ? 'aria-current="date"' : ''} href="#/results/${key}?${qs(nq)}"><span>${d.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' })}</span><small>${on && cheapest ? esc(cheapest) : on ? '' : 'View fares'}</small></a>`);
  }
  return `<nav class="ota-dates" aria-label="Change travel date" data-testid="sf-date-strip">${out.join('')}</nav>`;
}
