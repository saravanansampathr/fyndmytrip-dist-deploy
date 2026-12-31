// Passports with only one name (Dec 31 2026). Each airline wants the empty first or
// last name box filled its own way; the rules come from Admin → Airline name rules
// (GET /flights/name-rules). The API fills the names again for every flight
// (backend SingleNameService), so the airline always gets its format. Same steps as
// tools/pax-names/pax_names.src.js and storefront/js/pax-names.js.
import { api } from './api';

export type NameCase = 'no_surname' | 'no_first_name';
export type NameRule = { code: string; airline: string; no_surname: string; no_first_name: string; first_filler: string; last_filler: string; note?: string | null };
export type NameRules = Record<string, NameRule>;

export const UAE_AIRPORTS = ['DXB', 'DWC', 'AUH', 'SHJ', 'RKT', 'FJR', 'AAN'];
const TITLE: Record<string, string> = { Mr: 'MR', Mrs: 'MRS', Ms: 'MS', Miss: 'MISS', Master: 'MSTR', Dr: 'DR' };
export const FALLBACK: NameRule = { code: '*', airline: 'this airline', no_surname: 'fnu_first', no_first_name: 'fnu_first', first_filler: 'FNU', last_filler: 'LNU', note: null };

let cache: NameRules | null = null;
let wait: Promise<NameRules> | null = null;
export function loadRules(): Promise<NameRules> {
  if (cache) return Promise.resolve(cache);
  if (!wait) {
    wait = api<any>('GET', '/flights/name-rules').then((r) => {
      const m: NameRules = {};
      (r.data || []).forEach((x: NameRule) => { m[x.code] = x; });
      m['*'] = m['*'] || r.default || FALLBACK;
      return (cache = m);
    }).catch(() => { wait = null; return { '*': FALLBACK }; });
  }
  return wait;
}

/** The rules once loaded (null before). */
export const cachedRules = () => cache;

export const clean = (v: unknown) => String(v ?? '').replace(/\s+/g, ' ').trim();

/** The airline that sells a flight: its airline code, or the letters of its flight number. */
export function airlineOf(segments: any[] | undefined): string | null {
  const s = (segments || [])[0] || {};
  const c = String(s.airline_code || '').trim().toUpperCase();
  if (/^[A-Z0-9]{2,3}$/.test(c)) return c;
  const m = /^\s*([A-Z0-9]{2})\s*-?\s*\d/i.exec(String(s.flight_number || ''));
  return m ? m[1].toUpperCase() : null;
}
export const ruleFor = (rules: NameRules | null, code: string | null): NameRule => (rules || {})[code || ''] || (rules || {})['*'] || FALLBACK;

const other = (typed: string, name: string, rule: NameRule) => {
  const t = clean(typed);
  const fillers = [name, rule.first_filler || 'FNU', rule.last_filler || 'LNU', 'FNU', 'LNU', 'MR', 'MRS', 'MS'].map((x) => String(x).toUpperCase());
  return fillers.includes(t.toUpperCase()) ? '' : t;
};

/** [first, last] for one rule: the same steps as SingleNameService::fill(). */
export function fill(rule: NameRule, kase: NameCase, name: string, title = '', typedFirst = '', typedLast = ''): [string, string] {
  const how = (rule as any)[kase] || 'fnu_first';
  let r: [string, string];
  if (how === 'repeat') r = [name, name];
  else if (how === 'lnu_last') r = [name, rule.last_filler || 'LNU'];
  else if (how === 'title_first') r = [TITLE[title] || 'MR', name];
  else if (how === 'other_name') r = kase === 'no_surname' ? [name, other(typedLast, name, rule)] : [other(typedFirst, name, rule), name];
  else r = [rule.first_filler || 'FNU', name];
  if (r[1].length === 1) r[1] += r[1];
  return r;
}

export function describe(rule: NameRule, kase: NameCase): string {
  return ({
    repeat: 'your name in both boxes',
    fnu_first: `${rule.first_filler || 'FNU'} as the first name and your name as the last name`,
    lnu_last: `your name as the first name and ${rule.last_filler || 'LNU'} as the last name`,
    title_first: 'your title (MR, MRS, MS) as the first name and your name as the last name',
    other_name: `another name from your passport, such as your father's name, as the ${kase === 'no_surname' ? 'last' : 'first'} name`,
  } as Record<string, string>)[(rule as any)[kase] || 'fnu_first'];
}

/** The box the traveller still types (other_name rule), or null when both are filled for them. */
export const openBox = (rule: NameRule, kase: NameCase): 'first' | 'last' | null => ((rule as any)[kase] === 'other_name' ? (kase === 'no_surname' ? 'last' : 'first') : null);

/** Every flight of a trip: onward, return, later multi-city legs. */
export const legsOf = (o: any): any[] => [o, o?.ret, ...(o?.more || [])].filter(Boolean);

/** A trip that ends a flight in the UAE (changing planes there is fine). */
export const toUae = (o: any) => legsOf(o).some((l) => { const s = l.segments || []; const e = s[s.length - 1]; return !!e && UAE_AIRPORTS.includes(String(e.destination || '').toUpperCase()); });

/** Problem with the traveller list before holding, or null. */
export function problem(list: Record<string, string>[]): string | null {
  for (let i = 0; i < list.length; i++) if (list[i].name_case && !clean(list[i].passport_name)) return `Passenger ${i + 1}: type the name exactly as it is printed in the passport.`;
  return null;
}
