// Search-results filters and sorting for every service, the way the big
// OTAs do it: a price range, time-of-day slots, stops, airlines / hotels /
// operators with their lowest fare, and each service's own facts (star
// rating, meal plan, bus type, seat type, car type, cover, visa entry...).
// Options are built from the offers the search returned, with a count and
// the lowest price on each, so nothing is ever offered that matches no
// result. Pure functions: results.tsx keeps the state and draws the sheets.
import { SERVICES, Service } from './services';

export type Pick = { v: string; label: string; count: number; min: number };
type Base = { id: string; title: string };
/** Multi-select chips (few values) or a checkbox list (many). */
export type ChoiceGroup = Base & { kind: 'chips' | 'list'; get: (o: any) => string | string[] | null | undefined; label?: (v: string) => string; icon?: (v: string) => string; order?: (a: Pick, b: Pick) => number };
/** Four time-of-day slots on a clock time "HH:MM". */
export type SlotGroup = Base & { kind: 'slots'; get: (o: any) => string };
/** On/off switches ("Non-stop", "Refundable"). */
export type ToggleGroup = Base & { kind: 'toggles'; items: { id: string; label: string; icon: string; test: (o: any) => boolean }[] };
/** A "no longer than" slider (minutes, nights...). */
export type MaxGroup = Base & { kind: 'max'; get: (o: any) => number; fmt: (n: number) => string; step: number };
export type Group = ChoiceGroup | SlotGroup | ToggleGroup | MaxGroup;

export type FilterState = { price: [number, number] | null; max: Record<string, number>; sel: Record<string, string[]>; on: Record<string, boolean> };
export const emptyState = (): FilterState => ({ price: null, max: {}, sel: {}, on: {} });

export const SLOTS: { v: string; label: string; hint: string; icon: string; from: number; to: number }[] = [
  { v: 'early', label: 'Early morning', hint: 'Before 6 AM', icon: 'weather-night', from: 0, to: 6 },
  { v: 'morning', label: 'Morning', hint: '6 AM – 12 PM', icon: 'weather-sunset-up', from: 6, to: 12 },
  { v: 'afternoon', label: 'Afternoon', hint: '12 PM – 6 PM', icon: 'weather-sunny', from: 12, to: 18 },
  { v: 'night', label: 'Evening', hint: 'After 6 PM', icon: 'weather-sunset-down', from: 18, to: 24 },
];
export const slotOf = (hhmm: string) => { const h = parseInt(String(hhmm).slice(0, 2), 10); return Number.isFinite(h) ? SLOTS.find((s) => h >= s.from && h < s.to)?.v : undefined; };

const hm = (iso?: string) => String(iso || '').slice(11, 16);
const dep = (o: any) => hm(o.segments?.[0]?.departure_at);
const arr = (o: any) => hm(o.segments?.[o.segments.length - 1]?.arrival_at);
const cap = (s: any) => String(s || '').replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()).trim();
export const hrs = (m: number) => (m >= 60 ? `${Math.floor(m / 60)}h${m % 60 ? ` ${m % 60}m` : ''}` : `${m}m`);
const byCountDesc = (a: Pick, b: Pick) => b.count - a.count || a.label.localeCompare(b.label);
const byNum = (a: Pick, b: Pick) => parseFloat(a.v) - parseFloat(b.v);

/** "seater" / "sleeper" / "seat_cum_sleeper" from the API, else read from the bus type name. */
export function busSeat(o: any): string {
  const s = String(o.seat_type || '').toLowerCase();
  if (s) return s;
  const t = String(o.bus_type || '').toLowerCase();
  return /seat(er)?\s*(cum|\+|\/|&)\s*sleeper|semi.?sleeper/.test(t) ? 'seat_cum_sleeper' : /sleeper/.test(t) ? 'sleeper' : 'seater';
}
const SEAT_LABEL: Record<string, string> = { seater: 'Seater', sleeper: 'Sleeper', seat_cum_sleeper: 'Seater + sleeper' };
const isAc = (o: any) => (o.is_ac != null ? !!o.is_ac : /\bac\b|a\/c/i.test(String(o.bus_type || '')) && !/non.?ac/i.test(String(o.bus_type || '')));
const meal = (o: any) => {
  const m = String(o.meal_plan || '').toLowerCase();
  if (!m) return 'Room only';
  if (/all.?incl/.test(m)) return 'All inclusive';
  if (/full|ap\b|all meals/.test(m)) return 'All meals';
  if (/half|map\b|dinner/.test(m)) return 'Breakfast + dinner';
  if (/break|cp\b|bb\b/.test(m)) return 'Breakfast included';
  if (/room only|ep\b|no meal/.test(m)) return 'Room only';
  return cap(o.meal_plan);
};
const bag = (o: any) => (Number(o.baggage_allowance_kg) ? `${Number(o.baggage_allowance_kg)}` : null);
const stopsOf = (o: any) => { const n = Number(o.stops) || 0; return n === 0 ? '0' : n === 1 ? '1' : '2'; };
const cover = (o: any) => { const n = Number(o.coverage_amount) || 0; return n >= 2500000 ? '25L' : n >= 1000000 ? '10L' : n >= 500000 ? '5L' : n ? 'lt5L' : null; };
const COVER: Record<string, string> = { '25L': '₹25 lakh +', '10L': '₹10 – 25 lakh', '5L': '₹5 – 10 lakh', lt5L: 'Under ₹5 lakh' };
const nightsBucket = (o: any) => { const n = Number(o.duration_nights ?? o.nights) || 0; return n <= 3 ? '1-3' : n <= 5 ? '4-5' : n <= 7 ? '6-7' : '8+'; };
const NIGHTS: Record<string, string> = { '1-3': 'Up to 3 nights', '4-5': '4 – 5 nights', '6-7': '6 – 7 nights', '8+': '8 nights +' };

const layoverOf = (o: any) => (o.segments || []).reduce((a: number, s: any) => a + (Number(s.layover_minutes) || 0), 0);
const refundToggle = (label = 'Refundable') => ({ id: 'refundable', label, icon: 'shield-check-outline', test: (o: any) => !!o.is_refundable });
const durMax = (title = 'Journey time'): MaxGroup => ({ id: 'duration', title, kind: 'max', get: (o) => Number(o.duration_minutes) || 0, fmt: hrs, step: 15 });

/** The filter groups each service offers, most useful first. */
export const GROUPS: Record<string, Group[]> = {
  flight: [
    { id: 'popular', title: 'Popular filters', kind: 'toggles', items: [
      { id: 'nonstop', label: 'Non-stop', icon: 'airplane', test: (o) => !Number(o.stops) },
      refundToggle('Refundable fares'),
      { id: 'meal', label: 'Meal included', icon: 'silverware-fork-knife', test: (o) => !!o.meal_included },
      { id: 'bag15', label: 'Check-in bag 15 kg+', icon: 'bag-suitcase-outline', test: (o) => Number(o.baggage_allowance_kg) >= 15 },
    ] },
    { id: 'stops', title: 'Stops', kind: 'chips', get: stopsOf, label: (v) => (v === '0' ? 'Non-stop' : v === '1' ? '1 stop' : '2+ stops'), order: byNum },
    { id: 'dep', title: 'Departure', kind: 'slots', get: dep },
    { id: 'arr', title: 'Arrival', kind: 'slots', get: arr },
    { id: 'carrier', title: 'Airlines', kind: 'list', get: (o) => o.carrier_or_provider },
    durMax('Flight duration'),
    { id: 'bag', title: 'Check-in baggage', kind: 'chips', get: bag, label: (v) => `${v} kg`, order: byNum },
    { id: 'fare', title: 'Fare type', kind: 'chips', get: (o) => o.fare_basis ? cap(o.fare_basis) : null },
    { id: 'via', title: 'Layover city', kind: 'list', get: (o) => (Number(o.stops) ? o.layover_city : null) },
    { id: 'layover', title: 'Layover time', kind: 'max', get: layoverOf, fmt: hrs, step: 15 },
    // Shown only when the search included nearby airports (more than one airport at an end).
    { id: 'from', title: 'Departing airport', kind: 'list', get: (o) => o.segments?.[0]?.origin || null },
    { id: 'to', title: 'Arriving airport', kind: 'list', get: (o) => { const s = o.segments || []; return s[s.length - 1]?.destination || null; } },
  ],
  hotel: [
    { id: 'popular', title: 'Popular filters', kind: 'toggles', items: [
      refundToggle('Free cancellation'),
      { id: 'breakfast', label: 'Breakfast included', icon: 'coffee-outline', test: (o) => meal(o) !== 'Room only' },
      { id: 'star4', label: '4★ and above', icon: 'star-outline', test: (o) => Number(o.star_rating) >= 4 },
    ] },
    { id: 'star', title: 'Star rating', kind: 'chips', get: (o) => (Number(o.star_rating) ? String(o.star_rating) : null), label: (v) => `${v} star`, icon: () => 'star', order: (a, b) => parseFloat(b.v) - parseFloat(a.v) },
    { id: 'meal', title: 'Meals', kind: 'chips', get: meal, icon: (v) => (v === 'Room only' ? 'bed-outline' : 'silverware-fork-knife') },
    { id: 'room', title: 'Room type', kind: 'chips', get: (o) => o.fare_basis ? cap(o.fare_basis) : null },
    { id: 'carrier', title: 'Hotels', kind: 'list', get: (o) => o.carrier_or_provider },
  ],
  bus: [
    { id: 'popular', title: 'Popular filters', kind: 'toggles', items: [
      { id: 'ac', label: 'AC', icon: 'snowflake', test: isAc },
      { id: 'sleeper', label: 'Sleeper', icon: 'bed-outline', test: (o) => busSeat(o) !== 'seater' },
      refundToggle('Free cancellation'),
    ] },
    { id: 'ac', title: 'Bus type', kind: 'chips', get: (o) => (isAc(o) ? 'AC' : 'Non-AC'), icon: (v) => (v === 'AC' ? 'snowflake' : 'weather-windy') },
    { id: 'seat', title: 'Seat type', kind: 'chips', get: busSeat, label: (v) => SEAT_LABEL[v] || cap(v), icon: (v) => (v === 'seater' ? 'seat-passenger' : 'bed-outline') },
    { id: 'dep', title: 'Departure', kind: 'slots', get: dep },
    { id: 'arr', title: 'Arrival', kind: 'slots', get: arr },
    { id: 'carrier', title: 'Bus operators', kind: 'list', get: (o) => o.carrier_or_provider },
    { id: 'board', title: 'Boarding points', kind: 'list', get: (o) => (o.boarding_points?.length ? o.boarding_points.map((p: any) => p.point || p.name).filter(Boolean) : o.boarding_point) },
    { id: 'drop', title: 'Dropping points', kind: 'list', get: (o) => (o.dropping_points?.length ? o.dropping_points.map((p: any) => p.point || p.name).filter(Boolean) : o.dropping_point) },
    durMax(),
  ],
  cab: [
    { id: 'popular', title: 'Popular filters', kind: 'toggles', items: [refundToggle('Free cancellation')] },
    { id: 'car', title: 'Car type', kind: 'chips', get: (o) => o.car_type, icon: () => 'car-side' },
    { id: 'km', title: 'Kilometres included', kind: 'chips', get: (o) => (Number(o.included_km) ? String(o.included_km) : null), label: (v) => `${v} km`, order: byNum },
    { id: 'carrier', title: 'Cab providers', kind: 'list', get: (o) => o.carrier_or_provider },
  ],
  holiday: [
    { id: 'popular', title: 'Popular filters', kind: 'toggles', items: [{ id: 'avail', label: 'Available on my date', icon: 'calendar-check-outline', test: (o) => o.date_available !== false }] },
    { id: 'nights', title: 'Trip length', kind: 'chips', get: nightsBucket, label: (v) => NIGHTS[v] || v, order: (a, b) => parseInt(a.v, 10) - parseInt(b.v, 10) },
    { id: 'type', title: 'Package type', kind: 'chips', get: (o) => (o.package_type ? cap(o.package_type) : null) },
    { id: 'cat', title: 'Theme', kind: 'chips', get: (o) => (o.category ? cap(o.category) : null) },
    { id: 'hotel', title: 'Hotel category', kind: 'chips', get: (o) => (o.hotel_category ? cap(o.hotel_category) : null) },
    { id: 'city', title: 'Destination', kind: 'list', get: (o) => o.destination_city },
  ],
  cruise: [
    { id: 'popular', title: 'Popular filters', kind: 'toggles', items: [refundToggle()] },
    { id: 'cabin', title: 'Cabin', kind: 'chips', get: (o) => (o.fare_basis ? cap(o.fare_basis) : null) },
    { id: 'nights', title: 'Nights', kind: 'chips', get: (o) => (Number(o.nights) ? String(o.nights) : null), label: (v) => `${v} nights`, order: byNum },
    { id: 'carrier', title: 'Cruise lines', kind: 'list', get: (o) => o.carrier_or_provider },
    { id: 'ship', title: 'Ships', kind: 'list', get: (o) => o.ship_name },
  ],
  activity: [
    { id: 'popular', title: 'Popular filters', kind: 'toggles', items: [refundToggle('Free cancellation')] },
    { id: 'type', title: 'Activity', kind: 'chips', get: (o) => (o.fare_basis ? cap(o.fare_basis) : null) },
    durMax('Duration'),
    { id: 'carrier', title: 'Providers', kind: 'list', get: (o) => o.carrier_or_provider },
  ],
  insurance: [
    { id: 'cover', title: 'Cover amount', kind: 'chips', get: cover, label: (v) => COVER[v] || v, order: (a, b) => Object.keys(COVER).indexOf(a.v) - Object.keys(COVER).indexOf(b.v) },
    { id: 'plan', title: 'Plan', kind: 'chips', get: (o) => (o.fare_basis ? cap(o.fare_basis) : null) },
    { id: 'carrier', title: 'Insurers', kind: 'list', get: (o) => o.carrier_or_provider },
  ],
  visa: [
    { id: 'type', title: 'Visa type', kind: 'chips', get: (o) => (o.visa_type ? cap(o.visa_type) : null) },
    { id: 'entry', title: 'Entry', kind: 'chips', get: (o) => (o.entry_type ? cap(o.entry_type) : null) },
    { id: 'country', title: 'Country', kind: 'list', get: (o) => o.destination_country_name },
  ],
};

/** Quick filters shown as a row of chips over the results (each one a toggle or a group value). */
export type Quick = { label: string; icon: string; toggle?: string; group?: string; value?: string };
export const QUICK: Record<string, Quick[]> = {
  flight: [{ label: 'Non-stop', icon: 'airplane', toggle: 'nonstop' }, { label: 'Morning', icon: 'weather-sunset-up', group: 'dep', value: 'morning' }, { label: 'Refundable', icon: 'shield-check-outline', toggle: 'refundable' }, { label: 'Evening', icon: 'weather-sunset-down', group: 'dep', value: 'night' }, { label: 'Meal', icon: 'silverware-fork-knife', toggle: 'meal' }],
  hotel: [{ label: 'Free cancellation', icon: 'shield-check-outline', toggle: 'refundable' }, { label: '4★ & above', icon: 'star-outline', toggle: 'star4' }, { label: 'Breakfast', icon: 'coffee-outline', toggle: 'breakfast' }],
  bus: [{ label: 'AC', icon: 'snowflake', toggle: 'ac' }, { label: 'Sleeper', icon: 'bed-outline', toggle: 'sleeper' }, { label: 'Evening', icon: 'weather-sunset-down', group: 'dep', value: 'night' }, { label: 'Free cancellation', icon: 'shield-check-outline', toggle: 'refundable' }],
  cab: [{ label: 'Free cancellation', icon: 'shield-check-outline', toggle: 'refundable' }],
  holiday: [{ label: 'Available on my date', icon: 'calendar-check-outline', toggle: 'avail' }],
  cruise: [{ label: 'Refundable', icon: 'shield-check-outline', toggle: 'refundable' }],
  activity: [{ label: 'Free cancellation', icon: 'shield-check-outline', toggle: 'refundable' }],
  insurance: [],
  visa: [],
};

const values = (g: ChoiceGroup, o: any): string[] => { const v = g.get(o); return (Array.isArray(v) ? v : v == null || v === '' ? [] : [v]).map(String); };

/** Does this offer pass every filter, leaving out the group `skip` (so a group's own counts don't shrink as you tick it). */
export function passes(svc: Service, groups: Group[], st: FilterState, o: any, skip?: string): boolean {
  if (st.price && skip !== 'price') { const p = svc.price(o); if (p < st.price[0] || p > st.price[1]) return false; }
  for (const g of groups) {
    if (g.id === skip) continue;
    if (g.kind === 'toggles') { for (const t of g.items) if (st.on[t.id] && !t.test(o)) return false; continue; }
    if (g.kind === 'max') { const m = st.max[g.id]; if (m != null && g.get(o) > m) return false; continue; }
    const sel = st.sel[g.id];
    if (!sel || !sel.length) continue;
    if (g.kind === 'slots') { if (!sel.includes(slotOf(g.get(o)) || '')) return false; continue; }
    if (!values(g, o).some((v) => sel.includes(v))) return false;
  }
  return true;
}

/** Options for a choice/slot group, from the offers that pass the other filters (count + lowest price). */
export function options(svc: Service, groups: Group[], g: ChoiceGroup | SlotGroup, offers: any[], st: FilterState): Pick[] {
  const map = new Map<string, Pick>();
  const label = (v: string) => (g.kind === 'slots' ? SLOTS.find((s) => s.v === v)!.label : g.label ? g.label(v) : v);
  // Every value seen in the whole result set, so a choice never vanishes when another filter is on.
  for (const o of offers) {
    const vs = g.kind === 'slots' ? [slotOf(g.get(o))].filter(Boolean) as string[] : values(g, o);
    for (const v of vs) if (!map.has(v)) map.set(v, { v, label: label(v), count: 0, min: Infinity });
  }
  for (const o of offers) {
    if (!passes(svc, groups, st, o, g.id)) continue;
    const vs = g.kind === 'slots' ? [slotOf(g.get(o))].filter(Boolean) as string[] : values(g, o);
    const p = svc.price(o);
    for (const v of vs) { const x = map.get(v)!; x.count++; x.min = Math.min(x.min, p); }
  }
  const list = [...map.values()];
  if (g.kind === 'slots') return SLOTS.map((s) => map.get(s.v)).filter(Boolean) as Pick[];
  return list.sort(g.order || byCountDesc);
}

/** How many filters are on. */
export const activeCount = (st: FilterState) => (st.price ? 1 : 0) + Object.values(st.max).filter((v) => v != null).length
  + Object.values(st.sel).reduce((n, a) => n + (a?.length || 0), 0) + Object.values(st.on).filter(Boolean).length;

// ---- Sorting --------------------------------------------------------------

export type SortKey = 'best' | 'price' | 'price-desc' | 'fast' | 'early' | 'late' | 'arrive' | 'stars' | 'short' | 'long' | 'cover' | 'seats';
export const SORT_META: Record<SortKey, { label: string; hint: string; icon: string }> = {
  best: { label: 'Best', hint: 'Price, time and comfort together', icon: 'thumb-up-outline' },
  price: { label: 'Cheapest', hint: 'Lowest price first', icon: 'sort-numeric-ascending' },
  fast: { label: 'Fastest', hint: 'Shortest journey first', icon: 'lightning-bolt-outline' },
  early: { label: 'Earliest departure', hint: 'Leaves first', icon: 'weather-sunset-up' },
  late: { label: 'Latest departure', hint: 'Leaves last', icon: 'weather-night' },
  arrive: { label: 'Earliest arrival', hint: 'Reaches first', icon: 'map-marker-check-outline' },
  stars: { label: 'Star rating', hint: 'Highest rated first', icon: 'star-outline' },
  short: { label: 'Shortest trip', hint: 'Fewest nights first', icon: 'calendar-minus' },
  long: { label: 'Longest trip', hint: 'Most nights first', icon: 'calendar-plus' },
  cover: { label: 'Highest cover', hint: 'Biggest sum insured first', icon: 'shield-star-outline' },
  seats: { label: 'Most seats left', hint: 'Best availability first', icon: 'seat-outline' },
  'price-desc': { label: 'Highest price', hint: 'Most premium first', icon: 'sort-numeric-descending' },
};
export const SORTS: Record<string, SortKey[]> = {
  flight: ['best', 'price', 'fast', 'early', 'late', 'arrive', 'price-desc'],
  bus: ['best', 'price', 'fast', 'early', 'late', 'arrive', 'seats', 'price-desc'],
  hotel: ['best', 'price', 'stars', 'price-desc'],
  cab: ['best', 'price', 'price-desc'],
  holiday: ['best', 'price', 'short', 'long', 'price-desc'],
  cruise: ['best', 'price', 'short', 'long', 'price-desc'],
  activity: ['best', 'price', 'fast', 'price-desc'],
  insurance: ['best', 'price', 'cover', 'price-desc'],
  visa: ['best', 'price', 'price-desc'],
};
/** Quick sort tabs over the results (the "Cheapest / Fastest / Best" row). */
export const SORT_TABS: Record<string, SortKey[]> = {
  flight: ['best', 'price', 'fast', 'early'], bus: ['best', 'price', 'fast', 'early'], hotel: ['best', 'price', 'stars'],
  holiday: ['best', 'price', 'short'], insurance: ['best', 'price', 'cover'],
};

const norm = (v: number, lo: number, hi: number) => (hi > lo ? (v - lo) / (hi - lo) : 0);

/** A 0-100 "best" score: the API's smart_score for flights, else price, time and comfort together. */
export function bestScores(svc: Service, offers: any[]): Map<any, number> {
  const out = new Map<any, number>();
  if (!offers.length) return out;
  const prices = offers.map((o) => svc.price(o));
  const durs = offers.map((o) => Number(o.duration_minutes) || 0).filter(Boolean);
  const [pl, ph] = [Math.min(...prices), Math.max(...prices)];
  const [dl, dh] = durs.length ? [Math.min(...durs), Math.max(...durs)] : [0, 0];
  for (const o of offers) {
    if (svc.key === 'flight' && Number.isFinite(Number(o.smart_score)) && o.smart_score != null) { out.set(o, Number(o.smart_score)); continue; }
    const p = 1 - norm(svc.price(o), pl, ph);
    const d = durs.length && Number(o.duration_minutes) ? 1 - norm(Number(o.duration_minutes), dl, dh) : 0.5;
    const comfort = (o.is_refundable ? 0.5 : 0) + (svc.key === 'hotel' ? Math.min(1, (Number(o.star_rating) || 3) / 5) * 0.5 : svc.key === 'bus' ? (isAc(o) ? 0.3 : 0) + (busSeat(o) !== 'seater' ? 0.2 : 0) : 0.25);
    const stops = svc.key === 'flight' ? (Number(o.stops) ? (Number(o.stops) === 1 ? 0.45 : 0.1) : 1) : 1;
    const w = svc.key === 'hotel' ? [0.55, 0, 0.45, 0] : durs.length ? [0.5, 0.25, 0.1, 0.15] : [0.7, 0, 0.3, 0];
    out.set(o, Math.round(100 * (w[0] * p + w[1] * d + w[2] * comfort + w[3] * stops)));
  }
  return out;
}

export function sortOffers(svc: Service, list: any[], key: SortKey, scores: Map<any, number>): any[] {
  const t = (o: any) => (svc.times ? svc.times(o) : null);
  const nights = (o: any) => Number(o.duration_nights ?? o.nights) || 0;
  const cmp: Record<SortKey, (a: any, b: any) => number> = {
    best: (a, b) => (scores.get(b) || 0) - (scores.get(a) || 0) || svc.price(a) - svc.price(b),
    price: (a, b) => svc.price(a) - svc.price(b),
    'price-desc': (a, b) => svc.price(b) - svc.price(a),
    fast: (a, b) => (Number(a.duration_minutes) || 1e9) - (Number(b.duration_minutes) || 1e9) || svc.price(a) - svc.price(b),
    early: (a, b) => String(t(a)?.dep || '').localeCompare(String(t(b)?.dep || '')) || svc.price(a) - svc.price(b),
    late: (a, b) => String(t(b)?.dep || '').localeCompare(String(t(a)?.dep || '')) || svc.price(a) - svc.price(b),
    arrive: (a, b) => String(a.segments?.[a.segments.length - 1]?.arrival_at || '').localeCompare(String(b.segments?.[b.segments.length - 1]?.arrival_at || '')) || svc.price(a) - svc.price(b),
    stars: (a, b) => (Number(b.star_rating) || 0) - (Number(a.star_rating) || 0) || svc.price(a) - svc.price(b),
    short: (a, b) => nights(a) - nights(b) || svc.price(a) - svc.price(b),
    long: (a, b) => nights(b) - nights(a) || svc.price(a) - svc.price(b),
    cover: (a, b) => (Number(b.coverage_amount) || 0) - (Number(a.coverage_amount) || 0) || svc.price(a) - svc.price(b),
    seats: (a, b) => (Number(b.seats_available) || 0) - (Number(a.seats_available) || 0) || svc.price(a) - svc.price(b),
  };
  return [...list].sort(cmp[key] || cmp.price);
}

export const groupsFor = (key: string) => GROUPS[key] || [];
export const sortsFor = (key: string) => SORTS[key] || ['best', 'price', 'price-desc'];
export { SERVICES };
