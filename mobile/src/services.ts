import { overseas, PaxRules } from './paxRules';
import { api } from './api';
import { WEBSITE_URL } from './config';
import VISA_COUNTRIES from './data/visa_countries.json';
// Every bookable service: its search form, how to read the API's offers and
// how to build the hold request. A port of storefront/js/services.js so the
// app books exactly the way the website does.
export type Field = {
  name: string; label: string; type?: 'text' | 'date' | 'number' | 'select' | 'hidden' | 'time' | 'rooms' | 'dobs' | 'stops'; placeholder?: string;
  /** Shown only when this answers true (a cab's return date only on a round trip). */
  show?: (q: any) => boolean;
  /** A select shown as its own tile on the card instead of inside the travellers sheet. */
  tile?: boolean;
  /** A date that can be left empty (a flight's return date). */
  optional?: boolean; hint?: string;
  value: any; kind?: 'place' | 'airport'; min?: number; max?: number; options?: [string, string][];
  /** Options read from the API when the search card opens (kept: options, shown until then). */
  load?: () => Promise<[string, string][]>;
};
export type TravellerField = [name: string, label: string, type?: 'select' | 'number' | 'date' | 'text', options?: string[] | null, optional?: boolean];
export type Service = {
  key: string; label: string; noun: string; icon: string; method?: 'GET' | 'POST';
  search: string; base?: string | null; guest?: string | boolean | null; payBase?: string; seats?: boolean;
  fields: Field[];
  body: (q: any) => Record<string, any>;
  offers: (r: any, q?: any) => any[];
  pax: (q: any) => number;
  /** How many fares the per-person price is paid for (a lap infant pays a share). */
  fareUnits?: (q: any) => number;
  /** Passenger type of traveller i: adult / child / infant (flights). */
  paxType?: (q: any, i: number) => 'adult' | 'child' | 'infant';
  /** Round trips: the offers of every leg (onward, return). */
  legOffers?: (r: any) => any[][];
  id: (o: any) => string;
  price: (o: any) => number;
  refundable: (o: any) => boolean;
  image?: (o: any) => string | null;
  title: (o: any) => string;
  subtitle: (o: any) => string;
  times?: (o: any) => { from: string; to: string; dep: string; arr: string; dur: string };
  facts: (o: any) => string[];
  traveller: TravellerField[] | ((o: any, q: any) => TravellerField[]);
  paxRules?: (o: any, q: any) => PaxRules;
  seatmapBody?: (o: any, q: any) => Record<string, any>;
  bookPath?: (o: any, guest: boolean) => string;
  hold: (o: any, q: any, pax: any[], extra: any) => Record<string, any>;
  perTraveller?: boolean;
  /** Traveller i's fields the search card already answered (child ages, dates of birth, room sharing). */
  prefill?: (q: any, i: number) => Record<string, string | undefined>;
  /** Optional passport upload (international flights, insurance abroad, visas). */
  passport?: PassportSpec;
};
export type PassportSpec = {
  when: (o: any, q: any) => boolean;
  date: (q: any) => string | undefined;
  optional?: boolean;
  fields: TravellerField[];
  hidden: string[];
  fill: (f: Record<string, string>, scan: any) => Record<string, string>;
};

/** Is this destination outside India? (insurance and other free-text destinations) */
export const abroad = (dest?: string) => !!dest && !/^\s*(india|domestic|within india)\b/i.test(String(dest));
// Drops empty values so optional traveller fields are simply left out.
const clean = (p: Record<string, any>) => Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v != null).map(([k, v]) => [k, ['passport_number', 'document_number'].includes(k) ? String(v).toUpperCase() : v]));
const nm = (f: Record<string, string>) => [f.first_name, f.last_name].filter(Boolean).join(' ');

/** A flight search that asks for both directions. */
export const isRound = (q: any) => q?.trip_type === 'round_trip' && !!q?.return_date;
/** Multi-city: 2 to 6 legs, each with from, to and date. */
export const isMulti = (q: any) => q?.trip_type === 'multi_city' && Array.isArray(q?.legs) && q.legs.length >= 2 && q.legs.every((l: any) => l?.origin && l?.destination && l?.departure_date);
/** Hotel rooms (Dec 25): each room's adults, children and every child's age. */
export type Room = { adults: number; children: number; ages: number[] };
export const ROOM_DEFAULT: Room = { adults: 2, children: 0, ages: [] };
/** The rooms on a hotel search; older saved searches (rooms + guests) are spread over the rooms. */
export function roomsOf(q: any): Room[] {
  if (Array.isArray(q?.room_list) && q.room_list.length) return q.room_list.map((r: any) => ({ adults: Math.max(1, +r.adults || 1), children: +r.children || 0, ages: (r.ages || []).map((a: any) => +a || 0) }));
  const n = Math.max(1, +q?.rooms || 1), g = Math.max(n, +q?.guests || 2);
  return Array.from({ length: n }, (_, i) => ({ adults: Math.floor(g / n) + (i < g % n ? 1 : 0), children: 0, ages: [] }));
}
export const roomGuests = (list: Room[]) => list.reduce((t, r) => t + r.adults + r.children, 0);
/** "1 Room · 2 Adults · 1 Child" */
export function roomsLabel(list: Room[]) {
  const a = list.reduce((t, r) => t + r.adults, 0), c = list.reduce((t, r) => t + r.children, 0);
  return [`${list.length} Room${list.length > 1 ? 's' : ''}`, `${a} Adult${a > 1 ? 's' : ''}`, c ? `${c} Child${c > 1 ? 'ren' : ''}` : ''].filter(Boolean).join(' · ');
}
/** Adults, children and infants (holidays, cruises). */
export const mixTotal = (q: any) => (+q?.adults || 1) + (+q?.children || 0) + (+q?.infants || 0);
export function mixLabel(q: any) {
  const a = +q?.adults || 1, c = +q?.children || 0, i = +q?.infants || 0;
  return [`${a} Adult${a > 1 ? 's' : ''}`, c ? `${c} Child${c > 1 ? 'ren' : ''}` : '', i ? `${i} Infant${i > 1 ? 's' : ''}` : ''].filter(Boolean).join(' · ');
}
const MIX_FIELDS = (max: number): Field[] => [
  { name: 'adults', label: 'Adults', type: 'number', value: 2, min: 1, max, hint: '12 years and above' },
  { name: 'children', label: 'Children', type: 'number', value: 0, min: 0, max, hint: '2 to 11 years' },
  { name: 'infants', label: 'Infants', type: 'number', value: 0, min: 0, max: 4, hint: 'Under 2 years' },
];
/** A bus round trip (Dec 25): the onward bus is booked first, then the return bus. */
export const isBusRound = (q: any) => q?.trip_type === 'round_trip' && !!q?.return_date;
/** The return bus search for a round trip: the route reversed, on the return date. */
export const busReturnQuery = (q: any) => ({ ...q, origin: q.destination, destination: q.origin, departure_date: q.return_date, return_date: '', trip_type: 'one_way' });
/** Cab trips (Dec 25): one way, round trip, multi-stop (drop-over) or airport transfer, with times. */
export const CAB_TRIPS: [string, string][] = [['one_way', 'One way'], ['round_trip', 'Round trip'], ['multi_stop', 'Multi-stop'], ['airport_transfer', 'Airport']];
const cabTrip = (q: any) => (CAB_TRIPS.some(([k]) => k === q?.trip_type) ? q.trip_type : 'one_way');
export const cabBody = (q: any) => {
  const t = cabTrip(q);
  return {
    trip_type: t, pickup_time: q.pickup_time || undefined,
    ...(t === 'round_trip' ? { return_date: q.return_date || undefined, return_time: q.return_time || undefined } : {}),
    ...(t === 'multi_stop' ? { stops: (q.stops || []).map((x: string) => String(x || '').trim()).filter(Boolean) } : {}),
    ...(t === 'airport_transfer' ? { airport_direction: q.airport_direction || 'to_airport' } : {}),
  };
};
/** "07:30" -> "7:30 AM" */
export const time12 = (hm?: string) => { if (!hm) return ''; const [h, m] = hm.split(':').map(Number); return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`; };
/** Each traveller's date of birth (insurance): the premium depends on age. */
export const dobsOf = (q: any, n: number): string[] => Array.from({ length: n }, (_, i) => String((q?.dobs || [])[i] || ''));

/** The flights of a picked offer in order: onward, return, or every multi-city leg. */
const chain = (o: any): any[] => [o, o?.ret, ...(o?.more || [])].filter(Boolean);
const legList = (r: any, i: number) => { const l = r?.data?.legs?.[i]; return l ? (l.offers || []).map((o: any) => ({ ...o, is_international: !!l.is_international })) : []; };
export const day = (n: number) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);
const hm = (iso?: string) => (iso || '').slice(11, 16);
export const dur = (m?: number) => (m ? `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m` : '');
const inrN = (n: any) => '₹' + Number(n || 0).toLocaleString('en-IN');

export const INS_PLANS: [string, string][] = [['individual', 'Individual'], ['annual_multi_trip', 'Annual multi-trip'], ['family', 'Family'], ['friends', 'Friends'], ['student', 'Student']];
// Annual multi-trip covers one year from the start date; family and friends cover 2 or more.
const insEnd = (q: any) => { if (q?.plan_type !== 'annual_multi_trip' || !q.trip_start_date) return q?.trip_end_date; const d = new Date(`${q.trip_start_date}T00:00:00`); d.setFullYear(d.getFullYear() + 1); d.setDate(d.getDate() - 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
const insPax = (q: any) => { const n = +q?.travellers || 1; return ['family', 'friends'].includes(q?.plan_type) ? Math.max(2, n) : n; };
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
/**
 * This month and the next 17, as [YYYY-MM, "Jan 2027"]. On a month's last day that month has
 * no sailings left, so the list starts on the next month (as on the website and the portal).
 */
export function sailMonths(n = 18): [string, string][] {
  const d = new Date();
  if (d.getDate() === new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate()) d.setDate(d.getDate() + 1);
  return Array.from({ length: n }, (_, i) => {
    const y = d.getFullYear() + Math.floor((d.getMonth() + i) / 12), m = (d.getMonth() + i) % 12;
    return [`${y}-${String(m + 1).padStart(2, '0')}`, `${MONTHS[m]} ${y}`];
  });
}
/** The month a cruise search starts on: the next one when fewer than 5 days of this month are left. */
export function defaultSailMonth(): string {
  const d = new Date(), left = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate() - d.getDate(), m = sailMonths(2);
  return left < 5 && left > 0 ? m[1][0] : m[0][0];
}
export const CRUISE_NIGHTS: [string, string][] = [['', 'Any length'], ['1-3', '1-3 nights'], ['4-6', '4-6 nights'], ['7-9', '7-9 nights'], ['10-13', '10-13 nights'], ['14+', '14+ nights']];
const fmtDay = (d: string) => { const [y, m, dd] = d.split('-').map(Number); return `${dd} ${MONTHS[m - 1]} ${y}`; };
/** "Chennai → Colombo, via Kochi" from a sailing's first segment. */
export function cruiseRoute(o: any) {
  const s = o?.segments?.[0] || {};
  const via = (s.ports || []).slice(1, -1).filter((p: string) => p !== s.origin && p !== s.destination);
  return `${s.origin} → ${s.destination}${via.length ? `, via ${via.join(', ')}` : ''}`;
}

const common = {
  offers: (r: any) => r.data.offers || [],
  price: (o: any) => Number(o.gross_amount),
  id: (o: any) => String(o.external_id),
  refundable: (o: any) => !!o.is_refundable,
};

export const SERVICES: Record<string, Service> = {
  flight: {
    ...common, key: 'flight', label: 'Flights', noun: 'flight', icon: 'airplane', base: '/flights/bookings', guest: '/flights/guest-bookings',
    search: '/flights/search', perTraveller: true,
    fields: [
      { name: 'origin', label: 'From', placeholder: 'City or airport', value: 'DEL', kind: 'airport' },
      { name: 'destination', label: 'To', placeholder: 'City or airport', value: 'BOM', kind: 'airport' },
      { name: 'departure_date', label: 'Departure', type: 'date', value: () => day(10) },
      { name: 'return_date', label: 'Return', type: 'date', value: '', optional: true },
      { name: 'trip_type', label: 'Trip', type: 'hidden', value: 'one_way' },
      { name: 'adults', label: 'Adults', type: 'number', value: 1, min: 1, max: 9, hint: '12 years and above' },
      { name: 'children', label: 'Children', type: 'number', value: 0, min: 0, max: 8, hint: '2 to 11 years' },
      { name: 'infants', label: 'Infants', type: 'number', value: 0, min: 0, max: 4, hint: 'Under 2 years, on an adult\'s lap' },
      { name: 'cabin_class', label: 'Class', type: 'select', value: 'economy', options: [['economy', 'Economy'], ['premium_economy', 'Premium economy'], ['business', 'Business'], ['first', 'First']] },
      { name: 'nearby', label: 'Airports', type: 'select', value: 'no', options: [['no', 'Only these airports'], ['yes', 'Include nearby airports']] },
    ],
    body: (q) => ({
      ...(isMulti(q)
        ? { trip_type: 'multi_city', legs: q.legs.map((l: any) => ({ origin: String(l.origin).toUpperCase(), destination: String(l.destination).toUpperCase(), departure_date: l.departure_date })) }
        : { origin: String(q.origin).toUpperCase(), destination: String(q.destination).toUpperCase(), departure_date: q.departure_date,
            ...(isRound(q) ? { trip_type: 'round_trip', return_date: q.return_date } : { trip_type: 'one_way' }) }),
      adults: +q.adults || 1, children: +q.children || 0, infants: +q.infants || 0, cabin_class: q.cabin_class,
      include_nearby_airports: q.nearby === 'yes',
    }),
    offers: (r) => legList(r, 0),
    legOffers: (r) => (r.data.legs || []).map((_: any, i: number) => legList(r, i)),
    pax: (q) => (+q.adults || 1) + (+q.children || 0) + (+q.infants || 0),
    // Results quote the fare per adult; a child pays it too, a lap infant 10%
    // (FlightBookingController::INFANT_FARE_FACTOR).
    fareUnits: (q) => (+q.adults || 1) + (+q.children || 0) + 0.1 * (+q.infants || 0),
    paxType: (q, i) => { const a = +q.adults || 1, c = +q.children || 0; return i < a ? 'adult' : i < a + c ? 'child' : 'infant'; },
    // A round trip is the onward offer with the chosen return offer as `ret`.
    // A multi-city trip is the first leg's offer with the later legs as `more`.
    id: (o) => chain(o).map((l) => String(l.external_id)).join('|'),
    price: (o) => chain(o).reduce((t, l) => t + Number(l.gross_amount), 0),
    refundable: (o) => chain(o).every((l) => !!l.is_refundable),
    title: (o) => [...new Set(chain(o).map((l) => l.carrier_or_provider))].join(' + '),
    subtitle: (o) => (o.more ? `Multi-city · ${chain(o).map((l) => l.flight_number).filter(Boolean).join(' / ')}` : o.ret ? `Round trip · ${[o.flight_number, o.ret.flight_number].filter(Boolean).join(' / ')}` : [o.flight_number, o.aircraft_type].filter(Boolean).join(' · ')),
    times: (o) => { const s = o.segments[0], e = o.segments[o.segments.length - 1]; return { from: s.origin, to: e.destination, dep: hm(s.departure_at), arr: hm(e.arrival_at), dur: dur(o.duration_minutes) }; },
    facts: (o) => [o.stops ? `${o.stops} stop${o.stops > 1 ? 's' : ''}${o.layover_city ? ' via ' + o.layover_city : ''}` : 'Non-stop', o.baggage_allowance_kg ? `${o.baggage_allowance_kg} kg bag` : '', o.meal_included ? 'Meal included' : '', o.fare_basis ? `${o.fare_basis} fare` : ''].filter(Boolean),
    // International flights ask for date of birth and passport up front; the
    // optional passport upload fills those same fields.
    traveller: (o) => [['title', 'Title', 'select', ['Mr', 'Mrs', 'Ms', 'Miss', 'Master', 'Dr']], ['first_name', 'First name'], ['last_name', 'Last name'], ['gender', 'Gender', 'select', ['male', 'female', 'other']],
      ...(o && o.is_international ? [['dob', 'Date of birth', 'date'], ['document_number', 'Passport number'], ['passport_expiry_date', 'Passport expiry', 'date']] as TravellerField[] : [['dob', 'Date of birth (optional)', 'date', null, true]] as TravellerField[])],
    paxRules: (o, q) => { const intl = chain(o).some((l) => l.is_international); return { passport: intl, dobRequired: intl, last: (o && o.ret && q.return_date) || (o && o.more && isMulti(q) ? q.legs[q.legs.length - 1].departure_date : q.departure_date), who: 'Passenger' }; },
    passport: {
      when: (o) => !!o.is_international, date: (q) => q.departure_date,
      fields: [],
      hidden: ['document_type', 'passport_issue_date', 'passport_country', 'nationality', 'passport_scan_id'],
      fill: (f, s) => ({ first_name: f.first_name, last_name: f.last_name, gender: f.gender, dob: f.dob, document_type: 'passport', document_number: f.passport_number, passport_issue_date: f.passport_issue_date, passport_expiry_date: f.passport_expiry_date, passport_country: f.issuing_country, nationality: f.nationality, passport_scan_id: s?.id }),
    },
    hold: (o, q, pax) => ({
      legs: chain(o).map((l: any) => ({ supplier_code: l.supplier_code, external_id: l.external_id, segments: l.segments })),
      ...(o.more && isMulti(q)
        ? { travel_date: q.legs[0].departure_date, travel_date_end: q.legs[q.legs.length - 1].departure_date }
        : { travel_date: q.departure_date, ...(o.ret && q.return_date ? { travel_date_end: q.return_date } : {}) }),
      passengers: pax.map((p, i) => { const x: Record<string, any> = { ...clean(p), passenger_type: SERVICES.flight.paxType!(q, i) }; if (x.document_number) x.document_type = 'passport'; return x; }),
    }),
  },
  hotel: {
    ...common, key: 'hotel', label: 'Hotels', noun: 'stay', icon: 'bed', base: '/hotels/bookings', guest: '/hotels/guest-bookings',
    search: '/hotels/search',
    fields: [
      { name: 'city', label: 'City', placeholder: 'Where are you going?', value: 'Goa', kind: 'place' },
      { name: 'check_in_date', label: 'Check-in', type: 'date', value: () => day(10) },
      { name: 'check_out_date', label: 'Check-out', type: 'date', value: () => day(12) },
      // Room by room: adults, children and each child's age, add room 2+ (Dec 25, like MakeMyTrip).
      { name: 'room_list', label: 'Rooms & guests', type: 'rooms', value: () => [{ ...ROOM_DEFAULT }] },
    ],
    body: (q) => {
      const list = roomsOf(q);
      return { city: q.city, check_in_date: q.check_in_date, check_out_date: q.check_out_date, rooms: list.length, guests: roomGuests(list),
        room_occupancy: list.map((r) => ({ adults: r.adults, children: r.children, child_ages: r.ages.slice(0, r.children) })) };
    },
    pax: (q) => roomGuests(roomsOf(q)),
    title: (o) => o.carrier_or_provider,
    // Results group the room rates per hotel (see results.tsx groupHotels):
    // the card shows the area and how many room types there are.
    subtitle: (o) => (o.property?.locality ? [o.property.locality, o.property.property_type].filter(Boolean).join(' · ') : [o.fare_basis, o.meal_plan].filter(Boolean).join(' · ')),
    image: (o) => { const im = (o.property?.images || []).find((x: any) => x && (x.card_url || x.url)); return im ? im.card_url || im.url : null; },
    facts: (o) => [`${o.star_rating || '-'}★ hotel`, o.rates && o.rates.length > 1 ? `${o.rates.length} room types` : o.fare_basis, o.meal_plan, `${o.nights} night${o.nights > 1 ? 's' : ''}`, o.seats_available ? `${o.seats_available} rooms left` : ''].filter(Boolean),
    traveller: [['name', 'Full name'], ['age', 'Age', 'number']],
    // Guests come room by room, adults then children; a child's age is the one picked on the card.
    prefill: (q, i) => {
      const order = roomsOf(q).flatMap((r) => [...Array(r.adults).fill(''), ...r.ages.slice(0, r.children).map(String)]);
      return order[i] ? { age: order[i] } : {};
    },
    hold: (o, q, pax) => {
      const list = roomsOf(q);
      return { supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], check_in_date: q.check_in_date, check_out_date: q.check_out_date, rooms: list.length,
        room_occupancy: list.map((r) => ({ adults: r.adults, children: r.children, child_ages: r.ages.slice(0, r.children) })),
        guests: pax.map((p) => ({ name: p.name, age: p.age === '' || p.age == null ? 30 : +p.age })) };
    },
  },
  bus: {
    ...common, key: 'bus', label: 'Buses', noun: 'bus', icon: 'bus', base: '/bus/bookings', guest: '/bus/guest-bookings',
    search: '/bus/search', seats: true,
    fields: [
      { name: 'origin', label: 'From', value: 'Chennai', kind: 'place' },
      { name: 'destination', label: 'To', value: 'Bengaluru', kind: 'place' },
      { name: 'departure_date', label: 'Travel date', type: 'date', value: () => day(5) },
      // Round trip (Dec 25): the onward bus is booked first, then the return bus (as on the website).
      { name: 'return_date', label: 'Return', type: 'date', value: '', optional: true },
      { name: 'trip_type', label: 'Trip', type: 'hidden', value: 'one_way' },
      { name: 'passengers', label: 'Seats', type: 'number', value: 1, min: 1, max: 6 },
    ],
    body: (q) => ({ origin: q.origin, destination: q.destination, departure_date: q.departure_date, passengers: +q.passengers || 1 }),
    pax: (q) => +q.passengers || 1,
    title: (o) => o.carrier_or_provider,
    subtitle: (o) => o.bus_type || '',
    times: (o) => { const s = o.segments[0]; return { from: s.origin, to: s.destination, dep: hm(s.departure_at), arr: hm(s.arrival_at), dur: dur(o.duration_minutes) }; },
    facts: (o) => [`${o.seats_available} seats left`, o.is_ac ? 'AC' : 'Non-AC', o.boarding_point ? `Boards at ${o.boarding_point}` : ''].filter(Boolean),
    traveller: [['title', 'Title', 'select', ['Mr', 'Mrs', 'Ms']], ['name', 'Full name'], ['age', 'Age', 'number'], ['gender', 'Gender', 'select', ['male', 'female']]],
    seatmapBody: (o, q) => ({ supplier_code: o.supplier_code, external_id: o.external_id, travel_date: q.departure_date, bus_type: o.bus_type, seats_available: o.seats_available }),
    hold: (o, q, pax, extra) => ({
      supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], travel_date: q.departure_date, bus_type: o.bus_type, seats_available: o.seats_available,
      boarding_point: extra.boarding || (o.boarding_points || [{}])[0].point || o.boarding_point, dropping_point: extra.dropping || (o.dropping_points || [{}])[0].point || o.dropping_point,
      passengers: pax.map((p, i) => ({ ...p, age: +p.age || 30, seat_number: extra.seats[i] })),
    }),
  },
  cab: {
    ...common, key: 'cab', label: 'Cabs', noun: 'cab', icon: 'car', base: '/cabs/bookings', guest: null,
    search: '/cabs/search',
    fields: [
      // Dec 25: one way, round trip, multi-stop (drop-over) or airport transfer; pickup time;
      // return date and time on a round trip; stops on the way on a multi-stop trip.
      { name: 'trip_type', label: 'Trip', type: 'hidden', value: 'one_way', options: CAB_TRIPS },
      { name: 'origin', label: 'Pickup', value: 'Chennai', kind: 'place' },
      { name: 'stops', label: 'Stops on the way', type: 'stops', value: () => [], show: (q) => q.trip_type === 'multi_stop' },
      { name: 'destination', label: 'Drop', value: 'Pondicherry', kind: 'place' },
      { name: 'travel_date', label: 'Pickup date', type: 'date', value: () => day(6) },
      { name: 'return_date', label: 'Return date', type: 'date', value: '', optional: true, show: (q) => q.trip_type === 'round_trip' },
      { name: 'pickup_time', label: 'Pickup time', type: 'time', value: '09:00' },
      { name: 'return_time', label: 'Return time', type: 'time', value: '18:00', show: (q) => q.trip_type === 'round_trip' },
      { name: 'airport_direction', label: 'Transfer', type: 'select', tile: true, value: 'to_airport', options: [['to_airport', 'Drop at the airport'], ['from_airport', 'Pickup from the airport']], show: (q) => q.trip_type === 'airport_transfer' },
      { name: 'passengers', label: 'Passengers', type: 'number', value: 1, min: 1, max: 7 },
    ],
    body: (q) => ({ origin: q.origin, destination: q.destination, travel_date: q.travel_date, passengers: +q.passengers || 1, ...cabBody(q) }),
    pax: () => 1,
    title: (o) => o.car_type,
    subtitle: (o) => o.carrier_or_provider,
    facts: (o) => [o.trip_label && o.trip_type !== 'one_way' ? o.trip_label : '', `${o.included_km} km included`, `₹${o.extra_km_fare}/extra km`, dur(o.duration_minutes), o.is_refundable ? 'Free cancellation' : ''].filter(Boolean),
    traveller: [['name', 'Lead passenger'], ['age', 'Age', 'number']],
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], travel_date: q.travel_date, ...cabBody(q), passengers: pax.map((p) => ({ name: p.name, age: +p.age || 30 })) }),
  },
  holiday: {
    key: 'holiday', label: 'Holidays', noun: 'package', icon: 'umbrella', method: 'GET', search: '/packages', perTraveller: true,
    fields: [
      { name: 'q', label: 'Destination or package', placeholder: 'Kashmir, Kerala, Bali…', value: '', kind: 'place' },
      { name: 'travel_date', label: 'Travel date', type: 'date', value: () => day(30) },
      // Dec 25: adults, children, infants; trip length, hotel stars and holiday type as their own tiles.
      ...MIX_FIELDS(30),
      { name: 'nights', label: 'Duration', type: 'select', tile: true, value: '', options: [['', 'Any length'], ['1-3', '1-3 nights'], ['4-6', '4-6 nights'], ['7-9', '7-9 nights'], ['10+', '10+ nights']] },
      { name: 'hotel_category', label: 'Hotel', type: 'select', tile: true, value: '', options: [['', 'Any hotel'], ['3', '3 star'], ['4', '4 star'], ['5', '5 star']] },
      { name: 'category', label: 'Holiday type', type: 'select', tile: true, value: '', options: [['', 'All types'], ['Honeymoon', 'Honeymoon'], ['Family', 'Family'], ['Beach', 'Beach'], ['Hill Station', 'Hill station'], ['Adventure', 'Adventure'], ['Pilgrimage', 'Pilgrimage'], ['Tour', 'Group tour']] },
    ],
    // Priced for the travel date (month / season / departure rates).
    body: (q) => ({ q: q.q, per_page: 24, travel_date: q.travel_date || undefined, nights: q.nights || undefined, hotel_category: q.hotel_category || undefined, category: q.category || undefined }),
    offers: (r) => r.data || [],
    pax: (q) => ('adults' in (q || {}) ? mixTotal(q) : +q.travellers || 1),
    id: (o) => String(o.slug),
    price: (o) => Number(o.sell_price),
    refundable: () => false,
    // card_photo: the cover or first gallery photo that needs no credit (null: no photo yet).
    image: (o) => ('card_photo' in o ? o.card_photo : o.cover_image_url) || undefined,
    title: (o) => o.name,
    subtitle: (o) => o.route_summary || o.destination_city || '',
    facts: (o) => [`${o.duration_nights}N / ${o.duration_days}D`, o.date_available === false ? 'Not available on this date' : o.rate_label, (o.group_offers || [])[0] ? `Groups ${o.group_offers[0].size_label}: ${o.group_offers[0].offer}` : '', o.category, o.hotel_category, o.package_type].filter(Boolean),
    traveller: [['name', 'Full name'], ['occupancy_type', 'Room sharing', 'select', ['adult_sharing', 'adult_single', 'child_with_bed', 'child_without_bed', 'infant']]],
    prefill: (q, i) => {
      if (!('adults' in (q || {}))) return {};
      const a = +q.adults || 1, c = +q.children || 0;
      return { occupancy_type: i < a ? 'adult_sharing' : i < a + c ? 'child_with_bed' : 'infant' };
    },
    bookPath: (o, guest) => `/packages/${o.slug}/${guest ? 'guest-bookings' : 'bookings'}`,
    payBase: '/holiday-bookings',
    guest: true,
    hold: (o, q, pax) => ({ travel_date: q.travel_date, travelers: pax.map((p) => ({ name: p.name, occupancy_type: p.occupancy_type || 'adult_sharing' })) }),
  },
  cruise: {
    // Search card (Dec 22): destination by city, sail month, nights, cruise
    // line; GET /cruises/options lists the cruise lines.
    ...common, key: 'cruise', label: 'Cruises', noun: 'cruise', icon: 'boat', base: '/cruises/bookings', guest: null,
    search: '/cruises/search',
    fields: [
      { name: 'destination', label: 'Destination or river', value: 'Chennai', kind: 'place', placeholder: 'Enter city' },
      // Dec 25: month, nights and cruise line each on their own tile; adults, children and infants.
      { name: 'sail_month', label: 'Sail month', type: 'select', tile: true, value: () => defaultSailMonth(), options: sailMonths() },
      { name: 'nights', label: 'Nights', type: 'select', tile: true, value: '', options: CRUISE_NIGHTS },
      ...MIX_FIELDS(12),
      {
        name: 'cruise_line', label: 'Cruise line', type: 'select', tile: true, value: '', options: [['', 'All cruise lines']],
        load: () => api('GET', '/cruises/options').then((r: any) => [['', 'All cruise lines'], ...(r?.data?.cruise_lines || []).map((l: string) => [l, l] as [string, string])]),
      },
    ],
    body: (q) => ({ destination: q.destination, sail_month: q.sail_month, nights: q.nights || undefined, cruise_line: q.cruise_line || undefined,
      ...('adults' in (q || {}) ? { adults: +q.adults || 1, children: +q.children || 0, infants: +q.infants || 0 } : { travellers: +q.travellers || 1 }) }),
    pax: (q) => ('adults' in (q || {}) ? mixTotal(q) : +q.travellers || 1),
    title: (o) => o.ship_name || o.carrier_or_provider,
    subtitle: (o) => `${o.carrier_or_provider} · ${cruiseRoute(o)}`,
    facts: (o) => [o.sail_date ? `Sails ${fmtDay(o.sail_date)}` : '', `${o.nights} nights`, `${o.fare_basis} cabin`, `${o.seats_available} cabins left`, o.is_refundable ? 'Refundable' : 'Non-refundable'].filter(Boolean),
    traveller: [['name', 'Full name']],
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], sail_date: o.sail_date || q.sail_date, passengers: pax.map((p) => ({ name: p.name })) }),
  },
  activity: {
    ...common, key: 'activity', label: 'Activities', noun: 'activity', icon: 'ticket', base: '/activities/bookings', guest: null,
    search: '/activities/search',
    fields: [
      { name: 'city', label: 'City', value: 'Goa', kind: 'place' },
      { name: 'activity_date', label: 'Date', type: 'date', value: () => day(8) },
      { name: 'travellers', label: 'Travellers', type: 'number', value: 2, min: 1, max: 20 },
    ],
    body: (q) => ({ city: q.city, activity_date: q.activity_date, travellers: +q.travellers || 1 }),
    pax: (q) => +q.travellers || 1,
    title: (o) => `${o.fare_basis} with ${o.carrier_or_provider}`,
    subtitle: (o) => o.boarding_point || '',
    facts: (o) => [dur(o.duration_minutes), `${o.seats_available} spots left`, o.is_refundable ? 'Refundable' : 'Non-refundable'].filter(Boolean),
    traveller: [['name', 'Full name']],
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], activity_date: q.activity_date, passengers: pax.map((p) => ({ name: p.name })) }),
  },
  insurance: {
    ...common, key: 'insurance', label: 'Insurance', noun: 'policy', icon: 'shield-checkmark', base: '/insurance/bookings', guest: null,
    search: '/insurance/search',
    // Dec 22: insurance type and the country the trip starts from (India unless changed).
    fields: [
      { name: 'origin_country', label: 'From', value: 'India', kind: 'place' },
      { name: 'destination', label: 'Travelling to', value: 'Thailand', kind: 'place' },
      { name: 'trip_start_date', label: 'Trip starts', type: 'date', value: () => day(15) },
      { name: 'trip_end_date', label: 'Trip ends', type: 'date', value: () => day(20) },
      { name: 'plan_type', label: 'Insurance type', type: 'select', tile: true, value: 'individual', options: INS_PLANS },
      // Dec 25: the premium depends on each traveller's age, so the card asks every date of birth.
      { name: 'travellers', label: 'Travellers', type: 'number', value: 1, min: 1, max: 9 },
      { name: 'dobs', label: 'Dates of birth', type: 'dobs', value: () => [] },
    ],
    body: (q) => {
      const dobs = dobsOf(q, insPax(q)).filter(Boolean);
      return { origin_country: q.origin_country || 'India', destination: q.destination, plan_type: q.plan_type || 'individual', trip_start_date: q.trip_start_date, trip_end_date: insEnd(q), travellers: insPax(q),
        ...(dobs.length === insPax(q) ? { traveller_dobs: dobs } : {}) };
    },
    pax: (q) => insPax(q),
    title: (o) => `${o.carrier_or_provider} ${o.fare_basis}`,
    subtitle: (o) => `Cover up to ${inrN(o.coverage_amount)}`,
    facts: (o) => [`${inrN(o.coverage_amount)} cover`, `${o.policy_term_days} day policy`, `${o.fare_basis} plan`],
    // Overseas cover: date of birth + passport valid 6 months after the trip;
    // the optional passport upload fills those same fields.
    traveller: (o, q) => (q && overseas(q.destination) ? [['name', 'Insured person (as on passport)'], ['dob', 'Date of birth', 'date'], ['passport_number', 'Passport number'], ['passport_expiry_date', 'Passport expiry', 'date']] : [['name', 'Insured person'], ['dob', 'Date of birth (optional)', 'date', null, true]]),
    paxRules: (o, q) => ({ passport: overseas(q.destination), dobRequired: overseas(q.destination), last: q.trip_end_date }),
    prefill: (q, i) => { const d = dobsOf(q, insPax(q))[i]; return d ? { dob: d } : {}; },
    passport: {
      when: (o, q) => overseas(q.destination), date: (q) => q.trip_end_date,
      fields: [],
      hidden: ['passport_issue_date', 'passport_country', 'nationality', 'passport_scan_id'],
      fill: (f, s) => ({ name: nm(f), dob: f.dob, passport_number: f.passport_number, passport_issue_date: f.passport_issue_date, passport_expiry_date: f.passport_expiry_date, passport_country: f.issuing_country, nationality: f.nationality, passport_scan_id: s?.id }),
    },
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], destination: q.destination, origin_country: q.origin_country || 'India', plan_type: q.plan_type || 'individual', trip_start_date: q.trip_start_date, trip_end_date: insEnd(q), passengers: pax.map(clean) }),
  },
  visa: {
    key: 'visa', label: 'Visa', noun: 'visa', icon: 'document-text', method: 'GET', search: '/visa', guest: null, payBase: '/visa-bookings', perTraveller: true,
    fields: [
      { name: 'q', label: 'Country you are visiting', placeholder: 'Dubai, Singapore, Thailand…', value: '', kind: 'place' },
      { name: 'travel_date', label: 'Travel date', type: 'date', value: () => day(30) },
      { name: 'travellers', label: 'Applicants', type: 'number', value: 1, min: 1, max: 10 },
    ],
    body: (q) => ({ q: q.q, per_page: 100 }),
    // Dec 22: every country we help with, priced visas first, then each other country with
    // fees on request (VisaAskSheet: documents checklist by email, our visa desk).
    offers: (r, q) => {
      const priced = r.data || [];
      const got = new Set(priced.map((v: any) => String(v.destination_country || '').toUpperCase()));
      const t = String(q?.q || '').trim().toLowerCase();
      const more = (VISA_COUNTRIES as any[]).filter((c) => !got.has(c.cc) && (!t || `${c.name} ${c.short}`.toLowerCase().includes(t)))
        .map((c) => ({ id: `c-${c.cc}`, ask: true, cc: c.cc, short: c.short, region: c.region, destination_country: c.cc, destination_country_name: c.name, visa_type: c.kind || 'Visa', processing_time_label: c.pt || '' }));
      return [...priced, ...more];
    },
    image: (o) => `${WEBSITE_URL}/img/visa/${String(o.destination_country || '').toLowerCase()}-480.jpg`,
    pax: (q) => +q.travellers || 1,
    id: (o) => String(o.id),
    price: (o) => (o.ask ? NaN : Number(o.sell_price)),
    refundable: () => false,
    title: (o) => `${o.destination_country_name} ${o.visa_type}`,
    subtitle: (o) => (o.processing_time_label ? `Processed ${o.processing_time_label}` : ''),
    facts: (o) => (o.ask ? [o.region, 'Fees on request', 'Checklist by email'] : [`${o.entry_type} entry`, `Valid ${o.validity_days} days`, `Stay up to ${o.stay_days} days`]).filter(Boolean),
    traveller: [['name', 'Name as on passport'], ['passport_number', 'Passport number'], ['date_of_birth', 'Date of birth', 'date', null, true], ['nationality', 'Nationality', 'text', null, true], ['passport_issue_date', 'Passport issued (optional)', 'date', null, true], ['passport_expiry_date', 'Passport expiry', 'date']],
    paxRules: (o, q) => ({ passport: true, last: q.travel_date, who: 'Applicant' }),
    bookPath: (o) => `/visa/${o.id}/applications`,
    passport: {
      when: () => true, date: (q) => q.travel_date,
      fields: [],
      hidden: ['passport_country', 'passport_scan_id'],
      fill: (f, s) => ({ name: nm(f), passport_number: f.passport_number, date_of_birth: f.dob, nationality: f.nationality, passport_issue_date: f.passport_issue_date, passport_expiry_date: f.passport_expiry_date, passport_country: f.issuing_country, passport_scan_id: s?.id }),
    },
    hold: (o, q, pax) => ({ travel_date: q.travel_date, applicants: pax.map(clean) }),
  },
};

export const ORDER = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'cruise', 'activity', 'insurance', 'visa'];

/** Which module a My Trips row belongs to, as the app's service key. */
export const MODULE_TO_SVC: Record<string, string> = { flight: 'flight', hotel: 'hotel', bus: 'bus', cab: 'cab', holiday: 'holiday', cruise: 'cruise', activity: 'activity', insurance: 'insurance', visa: 'visa' };

export function defaults(svc: Service) {
  const q: Record<string, any> = {};
  for (const f of svc.fields) q[f.name] = typeof f.value === 'function' ? f.value() : f.value;
  return q;
}

export const POPULAR: Record<string, string[][]> = {
  flight: [['DEL', 'BOM'], ['BLR', 'DEL'], ['BOM', 'GOI'], ['MAA', 'BLR']],
  hotel: [['Goa'], ['Jaipur'], ['Manali'], ['Udaipur']],
  bus: [['Chennai', 'Bengaluru'], ['Mumbai', 'Pune'], ['Delhi', 'Jaipur'], ['Hyderabad', 'Vijayawada']],
  cab: [['Chennai', 'Pondicherry'], ['Bengaluru', 'Mysuru'], ['Delhi', 'Agra'], ['Mumbai', 'Lonavala']],
  holiday: [['Kashmir'], ['Kerala'], ['Goa'], ['Bali']],
  cruise: [['Chennai'], ['Kochi'], ['Goa'], ['Singapore']],
  activity: [['Goa'], ['Dubai'], ['Singapore'], ['Rishikesh']],
  insurance: [['Thailand'], ['Dubai'], ['Europe'], ['USA']],
  visa: [['Singapore'], ['Indonesia'], ['Thailand'], ['United Arab Emirates']],
};

/** The PDF each service issues once confirmed (…/bookings/{id}/<file>). */
export const DOCS: Record<string, string> = { flight: 'ticket.pdf', hotel: 'voucher.pdf', bus: 'ticket.pdf', cab: 'voucher.pdf', cruise: 'ticket.pdf', activity: 'voucher.pdf', insurance: 'policy.pdf' };

/** The service for a key from a link or screen param; unknown keys (or "constructor") fall back to flights. */
export function serviceFor(key: unknown): Service {
  return typeof key === 'string' && Object.prototype.hasOwnProperty.call(SERVICES, key) ? SERVICES[key] : SERVICES.flight;
}
