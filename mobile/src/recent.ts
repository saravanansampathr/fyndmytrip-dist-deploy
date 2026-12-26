// Recent searches kept on the phone (also for guests), newest first, and
// the popular places offered in the place pickers.
import { prefs } from './storage';
import { SERVICES, isMulti, isRound } from './services';
import { fmtDate } from './money';
import VISA_COUNTRIES from './data/visa_countries.json';

export type Recent = { svc: string; q: Record<string, any>; at: number };
const KEY = 'fmt_recent_searches_v1';
const MAX = 8;

export async function loadRecent(): Promise<Recent[]> {
  try { const v = JSON.parse((await prefs.get(KEY)) || '[]'); return Array.isArray(v) ? v.filter((r) => r && SERVICES[r.svc]) : []; } catch { return []; }
}

export async function saveRecent(svc: string, q: Record<string, any>) {
  const list = await loadRecent();
  const sig = (r: Recent) => r.svc + JSON.stringify(SERVICES[r.svc].fields.filter((f) => f.kind).map((f) => String(r.q[f.name] || '').toLowerCase()));
  const item = { svc, q, at: Date.now() };
  const next = [item, ...list.filter((r) => sig(r) !== sig(item))].slice(0, MAX);
  await prefs.set(KEY, JSON.stringify(next));
  return next;
}

export async function clearRecent() { await prefs.set(KEY, '[]'); }

/** "DEL → BOM" and "22 Nov 2026 · 1 traveller" for a recent search card. */
export function describe(r: Recent) {
  const svc = SERVICES[r.svc];
  const places = svc.fields.filter((f) => f.kind).map((f) => String(r.q[f.name] || '')).filter(Boolean);
  const date = svc.fields.find((f) => f.type === 'date');
  const month = r.svc === 'cruise' ? (svc.fields.find((f) => f.name === 'sail_month')?.options || []).find(([v]) => v === r.q.sail_month)?.[1] : '';
  const pax = svc.pax(r.q);
  const round = r.svc === 'flight' && isRound(r.q);
  if (r.svc === 'flight' && isMulti(r.q)) {
    const L = r.q.legs;
    return { title: [L[0].origin, ...L.map((l: any) => l.destination)].join(' → '), sub: [`${fmtDate(L[0].departure_date)} – ${fmtDate(L[L.length - 1].departure_date)}`, `${pax} traveller${pax > 1 ? 's' : ''}`].join(' · ') };
  }
  return {
    title: places.join(round ? ' ⇄ ' : ' → ') || svc.label,
    sub: [date ? fmtDate(r.q[date.name]) + (round ? ` – ${fmtDate(r.q.return_date)}` : '') : month || '', `${pax} ${r.svc === 'hotel' ? 'guest' : 'traveller'}${pax > 1 ? 's' : ''}`].filter(Boolean).join(' · '),
  };
}

export const PLACES: Record<string, string[]> = {
  city: ['Goa', 'Jaipur', 'Manali', 'Udaipur', 'Mumbai', 'New Delhi', 'Bengaluru', 'Chennai', 'Hyderabad', 'Kolkata', 'Kochi', 'Ooty', 'Shimla', 'Rishikesh', 'Dubai', 'Singapore', 'Bangkok', 'Bali'],
  road: ['Chennai', 'Bengaluru', 'Mumbai', 'Pune', 'Delhi', 'Jaipur', 'Hyderabad', 'Vijayawada', 'Pondicherry', 'Mysuru', 'Agra', 'Lonavala', 'Coimbatore', 'Madurai', 'Goa', 'Ahmedabad'],
  port: ['Chennai', 'Kochi', 'Mumbai', 'Goa', 'Colombo', 'Hambantota', 'Jaffna', 'Kavaratti', 'Agatti', 'Port Blair', 'Singapore', 'Kuala Lumpur', 'Penang', 'Phuket', 'Bali', 'Dubai', 'Darwin', 'Cairns', 'Brisbane'],
  country: ['Thailand', 'Dubai', 'United Arab Emirates', 'Singapore', 'Indonesia', 'Malaysia', 'Europe', 'USA', 'United Kingdom', 'Australia', 'Japan', 'Vietnam'],
  holiday: ['Kashmir', 'Kerala', 'Goa', 'Bali', 'Andaman', 'Himachal', 'Rajasthan', 'Dubai', 'Thailand', 'Maldives'],
};

const VISA_LIST: string[] = [...new Set((VISA_COUNTRIES as any[]).map((c) => String(c.name)))].sort((a, b) => a.localeCompare(b));

export function placesFor(svc: string, field: string): string[] {
  if (svc === 'holiday') return PLACES.holiday;
  if (svc === 'cruise') return PLACES.port;
  // Visas: every country our visa desk files for (201), not a short list (Dec 25).
  if (svc === 'visa') return VISA_LIST;
  if (svc === 'insurance') return PLACES.country;
  if (svc === 'hotel' || svc === 'activity') return PLACES.city;
  return field ? PLACES.road : PLACES.city;
}
