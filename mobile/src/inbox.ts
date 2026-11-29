// In-app notifications: built from the traveller's own bookings (payment
// due, trip coming up, confirmed, refunds) and the live offers. Which ones
// were already seen is kept on the phone.
import { api, User } from './api';
import { prefs } from './storage';
import { fmtDate, money } from './money';

export type Note = { id: string; icon: string; tone: 'warn' | 'ok' | 'brand' | 'plain' | 'err'; title: string; text: string; at: string; trip?: any; offer?: string };
const SEEN = 'fmt_inbox_seen_v1';

const daysTo = (d?: string) => (d ? Math.round((new Date(d + 'T00:00:00').getTime() - new Date(new Date().toDateString()).getTime()) / 864e5) : 999);
const ago = (d?: string) => (d ? (Date.now() - new Date(d.length <= 10 ? d + 'T00:00:00' : d).getTime()) / 864e5 : 999);

export function offerTitle(o: any) {
  const v = Number(o.value) || 0;
  return o.discount_type === 'percentage' ? `${v}% off` : `${money(v)} off`;
}

export async function loadInbox(user: User | null): Promise<Note[]> {
  const notes: Note[] = [];
  if (user) {
    try {
      const rows: any[] = (await api('GET', '/my-bookings', { per_page: 50 })).data || [];
      for (const r of rows) {
        const ref = r.booking_code || r.booking_reference;
        const when = r.updated_at || r.created_at || r.booking_date || '';
        if (r.status === 'held' && r.pay_path) notes.push({ id: `held-${r.id}`, icon: 'time', tone: 'warn', title: 'Complete your payment', text: `${r.summary} (${ref}) is on hold. Pay ${money(r.total_amount, r.currency)} to confirm it.`, at: when, trip: r });
        else if (['ticketed', 'confirmed'].includes(r.status)) {
          const d = daysTo(r.travel_date_start);
          if (d >= 0 && d <= 7) notes.push({ id: `soon-${r.id}`, icon: 'airplane', tone: 'brand', title: d === 0 ? 'Your trip is today' : d === 1 ? 'Your trip is tomorrow' : `Your trip is in ${d} days`, text: `${r.summary} on ${fmtDate(r.travel_date_start)}. Keep your ticket and ID handy.`, at: when, trip: r });
          if (ago(r.booking_date) <= 3) notes.push({ id: `ok-${r.id}`, icon: 'checkmark-circle', tone: 'ok', title: 'Booking confirmed', text: `${r.summary} (${ref}). Your documents are ready to download.`, at: when, trip: r });
        } else if (['refund_processing', 'refunded', 'cancelled'].includes(r.status) && ago(r.updated_at || r.booking_date) <= 30) {
          notes.push({ id: `cx-${r.id}-${r.status}`, icon: 'return-down-back', tone: 'plain', title: r.status === 'refunded' ? 'Refund completed' : r.status === 'refund_processing' ? 'Refund in progress' : 'Booking cancelled', text: `${r.summary} (${ref}).`, at: when, trip: r });
        }
      }
    } catch { /* offline: offers only */ }
  }
  try {
    const offers: any[] = (await api('GET', '/coupons/active')).data || [];
    offers.slice(0, 4).forEach((o) => notes.push({ id: `offer-${o.code}`, icon: 'pricetag', tone: 'brand', title: `${offerTitle(o)} with ${o.code}`, text: `${Number(o.min_booking_amount) ? `On bookings over ${money(o.min_booking_amount)}. ` : ''}Valid till ${fmtDate(String(o.valid_to || '').slice(0, 10))}.`, at: '', offer: o.code }));
  } catch { /* no offers */ }
  return notes;
}

export async function seenIds(): Promise<string[]> { try { return JSON.parse((await prefs.get(SEEN)) || '[]'); } catch { return []; } }
export async function markSeen(ids: string[]) { const cur = await seenIds(); await prefs.set(SEEN, JSON.stringify(Array.from(new Set([...cur, ...ids])).slice(-300))); }
