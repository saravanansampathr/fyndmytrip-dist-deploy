// Traveller rules for the mobile app (copy of storefront/js/pax.js). Same numbers as
// backend/app/Support/TravellerRules.php and the portal's tools/pax-rules:
// date of birth never today or later; adult 12+, child 2-11, infant under 2
// for the whole trip; passport valid 6 months after the last travel date.
const iso = (d: Date) => new Date(d.getTime() - d.getTimezoneOffset() * 6e4).toISOString().slice(0, 10);
export const today = () => iso(new Date());
export function shift(date?: string, y = 0, m = 0, d = 0) {
  const t = new Date(`${date || today()}T00:00:00`); const day = t.getDate();
  t.setDate(1); t.setFullYear(t.getFullYear() + y); t.setMonth(t.getMonth() + m);
  t.setDate(Math.min(day, new Date(t.getFullYear(), t.getMonth() + 1, 0).getDate())); t.setDate(t.getDate() + d);
  return iso(t);
}
export const yesterday = () => shift(today(), 0, 0, -1);
export const minExpiry = (last?: string) => shift(last, 0, 6);
const nice = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
export const overseas = (dest?: string) => { const d = String(dest || '').trim().toLowerCase(); return d !== '' && !['india', 'in', 'ind', 'domestic', 'within india', 'all india'].includes(d); };

/** Date limits for a traveller input, by field name. */
export function limits(name: string, last?: string): { min?: string; max?: string } {
  if (/dob|date_of_birth/.test(name)) return { min: '1900-01-02', max: yesterday() };
  if (name === 'passport_issue_date') return { max: today() };
  if (name === 'passport_expiry_date') return { min: minExpiry(last) };
  return {};
}

/** First problem with the travellers, or null. `last` = last travel date. */
export type PaxRules = { passport?: boolean; dobRequired?: boolean; last?: string; who?: string };
export function problem(list: Record<string, any>[], { passport = false, dobRequired = false, last, who = 'Traveller' }: PaxRules = {}): string | null {
  for (let i = 0; i < list.length; i++) {
    const p = list[i]; const dob = p.dob || p.date_of_birth; const n = `${who} ${i + 1}`;
    if (dob && dob >= today()) return `${n}: date of birth can't be today or a future date.`;
    if (dobRequired && !dob) return `${n}: date of birth is required.`;
    if (!passport) continue;
    const num = (p.document_number || p.passport_number || '').trim();
    if (num.length < 5) return `${n}: enter the passport number.`;
    if (!p.passport_expiry_date) return `${n}: enter the passport expiry date.`;
    if (p.passport_issue_date && p.passport_issue_date > today()) return `${n}: passport issue date can't be in the future.`;
    if (p.passport_expiry_date < minExpiry(last)) return `${n}: passport must be valid until at least ${nice(minExpiry(last))} (6 months after ${nice(last || today())}).`;
  }
  return null;
}
export const passportNote = (last?: string) => `Passport must be valid until at least ${nice(minExpiry(last))} (6 months after your last travel date, ${nice(last || today())}).`;
