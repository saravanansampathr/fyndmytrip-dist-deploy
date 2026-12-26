import { overseas } from './pax.js';
// Every bookable service: its search form, how to read the API's offers, and
// how to build the hold request. The API returns one common offer shape for
// flights/hotels/buses/cabs/cruises/activities/insurance, so the page layouts
// render any service through title()/subtitle()/facts().
import { abroad } from './passport.js';

const day = (n) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);
const hm = (iso) => (iso || '').slice(11, 16);
const dur = (m) => (m ? `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m` : '');

// Drops empty values so optional traveller fields are simply left out.
const clean = (p) => Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== undefined && v !== null).map(([k, v]) => [k, ['passport_number', 'document_number'].includes(k) ? String(v).toUpperCase() : v]));

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
// This month and the next 17, as [YYYY-MM, "Jan 2027"] (cruise sail month).
const sailMonths = (n = 18) => { const d = new Date(); return Array.from({ length: n }, (_, i) => { const y = d.getFullYear() + Math.floor((d.getMonth() + i) / 12), m = (d.getMonth() + i) % 12; return [`${y}-${String(m + 1).padStart(2, '0')}`, `${MONTHS[m]} ${y}`]; }); };

const common = {
  offers: (r) => r.data.offers || [],
  price: (o) => Number(o.gross_amount),
  id: (o) => o.external_id,
  refundable: (o) => o.is_refundable,
};

export const SERVICES = {
  flight: {
    ...common, key: 'flight', label: 'Flights', noun: 'flight', icon: 'plane', base: '/flights/bookings', guest: '/flights/guest-bookings',
    search: '/flights/search',
    fields: [
      { name: 'origin', label: 'From', placeholder: 'City or airport code', value: 'DEL', kind: 'place' },
      { name: 'destination', label: 'To', placeholder: 'City or airport code', value: 'BOM', kind: 'place' },
      { name: 'departure_date', label: 'Departure', type: 'date', value: () => day(10) },
      { name: 'adults', label: 'Travellers', type: 'number', value: 1, min: 1, max: 9 },
      { name: 'cabin_class', label: 'Class', type: 'select', value: 'economy', options: [['economy', 'Economy'], ['premium_economy', 'Premium economy'], ['business', 'Business'], ['first', 'First']] },
    ],
    body: (q) => ({ origin: q.origin.toUpperCase(), destination: q.destination.toUpperCase(), departure_date: q.departure_date, adults: +q.adults || 1, cabin_class: q.cabin_class }),
    offers: (r) => (r.data.legs && r.data.legs[0] ? r.data.legs[0].offers.map((o) => ({ ...o, is_international: !!r.data.legs[0].is_international })) : []),
    pax: (q) => +q.adults || 1,
    title: (o) => o.carrier_or_provider,
    subtitle: (o) => `${o.flight_number || ''} · ${o.aircraft_type || ''}`,
    times: (o) => { const s = o.segments[0], e = o.segments[o.segments.length - 1]; return { from: s.origin, to: e.destination, dep: hm(s.departure_at), arr: hm(e.arrival_at), dur: dur(o.duration_minutes) }; },
    facts: (o) => [o.stops ? `${o.stops} stop${o.stops > 1 ? 's' : ''}${o.layover_city ? ' via ' + o.layover_city : ''}` : 'Non-stop', dur(o.duration_minutes), o.baggage_allowance_kg ? `${o.baggage_allowance_kg} kg bag` : '', o.meal_included ? 'Meal included' : '', `${o.fare_basis} fare`].filter(Boolean),
    // International flights ask for date of birth and passport up front; the
    // optional passport upload fills those same fields.
    traveller: (o) => [['title', 'Title', 'select', ['Mr', 'Mrs', 'Ms', 'Miss', 'Master', 'Dr']], ['first_name', 'First name'], ['last_name', 'Last name'], ['gender', 'Gender', 'select', ['male', 'female', 'other']],
      ...(o && o.is_international ? [['dob', 'Date of birth', 'date'], ['document_number', 'Passport number'], ['passport_expiry_date', 'Passport expiry', 'date']] : [['dob', 'Date of birth (optional)', 'date', null, true]])],
    paxRules: (o, q) => ({ passport: !!(o && o.is_international), dobRequired: !!(o && o.is_international), last: q.departure_date, who: 'Passenger' }),
    passport: {
      when: (o) => !!o.is_international, date: (q) => q.departure_date,
      fields: [],
      hidden: ['document_type', 'passport_issue_date', 'passport_country', 'nationality', 'passport_scan_id'],
      fill: (f, s) => ({ first_name: f.first_name, last_name: f.last_name, gender: f.gender, dob: f.dob, document_type: 'passport', document_number: f.passport_number, passport_issue_date: f.passport_issue_date, passport_expiry_date: f.passport_expiry_date, passport_country: f.issuing_country, nationality: f.nationality, passport_scan_id: s && s.id }),
    },
    hold: (o, q, pax) => ({ legs: [{ supplier_code: o.supplier_code, external_id: o.external_id, segments: o.segments }], travel_date: q.departure_date, passengers: pax.map((p) => { const x = { ...clean(p), passenger_type: 'adult' }; if (x.document_number) x.document_type = 'passport'; return x; }) }),
  },
  hotel: {
    ...common, key: 'hotel', label: 'Hotels', noun: 'stay', icon: 'bed', base: '/hotels/bookings', guest: '/hotels/guest-bookings',
    search: '/hotels/search',
    fields: [
      { name: 'city', label: 'City', placeholder: 'Where are you going?', value: 'Goa', kind: 'place' },
      { name: 'check_in_date', label: 'Check-in', type: 'date', value: () => day(10) },
      { name: 'check_out_date', label: 'Check-out', type: 'date', value: () => day(12) },
      { name: 'rooms', label: 'Rooms', type: 'number', value: 1, min: 1, max: 9 },
      { name: 'guests', label: 'Guests', type: 'number', value: 2, min: 1, max: 20 },
    ],
    body: (q) => ({ city: q.city, check_in_date: q.check_in_date, check_out_date: q.check_out_date, rooms: +q.rooms || 1, guests: +q.guests || 1 }),
    pax: (q) => +q.guests || 1,
    title: (o) => o.carrier_or_provider,
    subtitle: (o) => `${o.fare_basis} · ${o.meal_plan || ''}`,
    stars: (o) => o.star_rating,
    facts: (o) => [`${o.star_rating || '-'}★ hotel`, o.meal_plan, `${o.nights} night${o.nights > 1 ? 's' : ''}`, `${o.seats_available} rooms left`].filter(Boolean),
    traveller: [['name', 'Full name'], ['age', 'Age', 'number']],
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], check_in_date: q.check_in_date, check_out_date: q.check_out_date, rooms: +q.rooms || 1, guests: pax.map((p) => ({ name: p.name, age: +p.age || 30 })) }),
  },
  bus: {
    ...common, key: 'bus', label: 'Buses', noun: 'bus', icon: 'bus', base: '/bus/bookings', guest: '/bus/guest-bookings',
    search: '/bus/search', seats: true,
    fields: [
      { name: 'origin', label: 'From', value: 'Chennai', kind: 'place' },
      { name: 'destination', label: 'To', value: 'Bengaluru', kind: 'place' },
      { name: 'departure_date', label: 'Travel date', type: 'date', value: () => day(5) },
      { name: 'passengers', label: 'Seats', type: 'number', value: 1, min: 1, max: 6 },
    ],
    body: (q) => ({ origin: q.origin, destination: q.destination, departure_date: q.departure_date, passengers: +q.passengers || 1 }),
    pax: (q) => +q.passengers || 1,
    title: (o) => o.carrier_or_provider,
    subtitle: (o) => o.bus_type,
    times: (o) => { const s = o.segments[0]; return { from: s.origin, to: s.destination, dep: hm(s.departure_at), arr: hm(s.arrival_at), dur: dur(o.duration_minutes) }; },
    facts: (o) => [o.bus_type, dur(o.duration_minutes), `${o.seats_available} seats left`, o.is_ac ? 'AC' : 'Non-AC', o.boarding_point ? `Boards at ${o.boarding_point}` : ''].filter(Boolean),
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
      { name: 'origin', label: 'Pickup', value: 'Chennai', kind: 'place' },
      { name: 'destination', label: 'Drop', value: 'Pondicherry', kind: 'place' },
      { name: 'travel_date', label: 'Pickup date', type: 'date', value: () => day(6) },
      { name: 'passengers', label: 'Passengers', type: 'number', value: 1, min: 1, max: 7 },
    ],
    body: (q) => ({ origin: q.origin, destination: q.destination, travel_date: q.travel_date, passengers: +q.passengers || 1 }),
    pax: () => 1,
    title: (o) => o.car_type,
    subtitle: (o) => o.carrier_or_provider,
    facts: (o) => [`${o.included_km} km included`, `₹${o.extra_km_fare}/extra km`, dur(o.duration_minutes), o.is_refundable ? 'Free cancellation' : ''].filter(Boolean),
    traveller: [['name', 'Lead passenger'], ['age', 'Age', 'number']],
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], travel_date: q.travel_date, passengers: pax.map((p) => ({ name: p.name, age: +p.age || 30 })) }),
  },
  cruise: {
    ...common, key: 'cruise', label: 'Cruises', noun: 'cruise', icon: 'ship', base: '/cruises/bookings', guest: null,
    search: '/cruises/search',
    // Search card (Dec 22): destination by city, sail month and nights.
    fields: [
      { name: 'destination', label: 'Destination or river', value: 'Chennai', kind: 'place', placeholder: 'Enter city' },
      { name: 'sail_month', label: 'Sail month', type: 'select', value: () => sailMonths()[0][0], options: sailMonths() },
      { name: 'nights', label: 'Nights', type: 'select', value: '', options: [['', 'Any length'], ['1-3', '1-3 nights'], ['4-6', '4-6 nights'], ['7-9', '7-9 nights'], ['10-13', '10-13 nights'], ['14+', '14+ nights']] },
      { name: 'travellers', label: 'Travellers', type: 'number', value: 2, min: 1, max: 9 },
    ],
    body: (q) => ({ destination: q.destination, sail_month: q.sail_month, nights: q.nights || undefined, travellers: +q.travellers || 1 }),
    pax: (q) => +q.travellers || 1,
    title: (o) => o.ship_name || o.carrier_or_provider,
    subtitle: (o) => `${o.carrier_or_provider} · ${o.segments?.[0]?.origin} → ${o.segments?.[0]?.destination}`,
    facts: (o) => [o.sail_date ? `Sails ${o.sail_date}` : '', `${o.nights} nights`, `${o.fare_basis} cabin`, `${o.seats_available} cabins left`, o.is_refundable ? 'Refundable' : 'Non-refundable'].filter(Boolean),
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
    facts: (o) => [o.fare_basis, dur(o.duration_minutes), `${o.seats_available} spots left`, o.is_refundable ? 'Refundable' : 'Non-refundable'].filter(Boolean),
    traveller: [['name', 'Full name']],
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], activity_date: q.activity_date, passengers: pax.map((p) => ({ name: p.name })) }),
  },
  insurance: {
    ...common, key: 'insurance', label: 'Insurance', noun: 'policy', icon: 'shield', base: '/insurance/bookings', guest: null,
    search: '/insurance/search',
    fields: [
      { name: 'destination', label: 'Destination', value: 'Thailand', kind: 'place' },
      { name: 'trip_start_date', label: 'Trip starts', type: 'date', value: () => day(15) },
      { name: 'trip_end_date', label: 'Trip ends', type: 'date', value: () => day(20) },
      { name: 'travellers', label: 'Travellers', type: 'number', value: 1, min: 1, max: 9 },
    ],
    body: (q) => ({ destination: q.destination, trip_start_date: q.trip_start_date, trip_end_date: q.trip_end_date, travellers: +q.travellers || 1 }),
    pax: (q) => +q.travellers || 1,
    title: (o) => `${o.carrier_or_provider} ${o.fare_basis}`,
    subtitle: (o) => `Cover up to ₹${Number(o.coverage_amount).toLocaleString('en-IN')}`,
    facts: (o) => [`₹${Number(o.coverage_amount).toLocaleString('en-IN')} cover`, `${o.policy_term_days} day policy`, `${o.fare_basis} plan`],
    // Overseas cover: date of birth + passport valid 6 months after the trip;
    // the optional passport upload fills those same fields.
    traveller: (o, q) => (q && overseas(q.destination) ? [['name', 'Insured person (as on passport)'], ['dob', 'Date of birth', 'date'], ['passport_number', 'Passport number'], ['passport_expiry_date', 'Passport expiry', 'date']] : [['name', 'Insured person'], ['dob', 'Date of birth (optional)', 'date', null, true]]),
    paxRules: (o, q) => ({ passport: overseas(q.destination), dobRequired: overseas(q.destination), last: q.trip_end_date }),
    passport: {
      when: (o, q) => overseas(q.destination), date: (q) => q.trip_end_date,
      fields: [],
      hidden: ['passport_issue_date', 'passport_country', 'nationality', 'passport_scan_id'],
      fill: (f, s) => ({ name: [f.first_name, f.last_name].filter(Boolean).join(' '), dob: f.dob, passport_number: f.passport_number, passport_issue_date: f.passport_issue_date, passport_expiry_date: f.passport_expiry_date, passport_country: f.issuing_country, nationality: f.nationality, passport_scan_id: s && s.id }),
    },
    hold: (o, q, pax) => ({ supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], destination: q.destination, trip_start_date: q.trip_start_date, trip_end_date: q.trip_end_date, passengers: pax.map(clean) }),
  },
  holiday: {
    key: 'holiday', label: 'Holidays', noun: 'package', icon: 'palm', method: 'GET', search: '/packages',
    fields: [
      { name: 'q', label: 'Destination or package', placeholder: 'Kashmir, Kerala, Bali…', value: '', kind: 'place' },
      { name: 'travel_date', label: 'Travel date', type: 'date', value: () => day(30) },
      { name: 'travellers', label: 'Travellers', type: 'number', value: 2, min: 1, max: 60 },
    ],
    // The travel date prices each package for that day (month / season /
    // departure rates), so results match checkout.
    body: (q) => ({ q: q.q, per_page: 24, travel_date: q.travel_date || undefined }),
    offers: (r) => r.data || [],
    pax: (q) => +q.travellers || 1,
    id: (o) => o.slug,
    price: (o) => Number(o.sell_price),
    refundable: () => false,
    image: (o) => o.cover_image_url,
    title: (o) => o.name,
    subtitle: (o) => o.route_summary || o.destination_city,
    facts: (o) => [`${o.duration_nights}N / ${o.duration_days}D`, o.date_available === false ? 'Not available on this date' : o.rate_label, (o.group_offers || [])[0] ? `Groups ${o.group_offers[0].size_label}: ${o.group_offers[0].offer}` : null, o.category, o.hotel_category, o.package_type].filter(Boolean),
    traveller: [['name', 'Full name'], ['occupancy_type', 'Room sharing', 'select', ['adult_sharing', 'adult_single', 'child_with_bed', 'child_without_bed', 'infant']]],
    bookPath: (o, guest) => `/packages/${o.slug}/${guest ? 'guest-bookings' : 'bookings'}`,
    payBase: '/holiday-bookings',
    guest: true,
    hold: (o, q, pax) => ({ travel_date: q.travel_date, travelers: pax.map((p) => ({ name: p.name, occupancy_type: p.occupancy_type || 'adult_sharing' })) }),
  },
  visa: {
    key: 'visa', label: 'Visa', noun: 'visa', icon: 'passport', method: 'GET', search: '/visa', guest: null, payBase: '/visa-bookings',
    fields: [
      { name: 'q', label: 'Country you are visiting', placeholder: 'Dubai, Singapore, Thailand…', value: '', kind: 'place' },
      { name: 'travel_date', label: 'Travel date', type: 'date', value: () => day(30) },
      { name: 'travellers', label: 'Applicants', type: 'number', value: 1, min: 1, max: 60 },
    ],
    body: (q) => ({ q: q.q, per_page: 50 }),
    offers: (r) => r.data || [],
    pax: (q) => +q.travellers || 1,
    id: (o) => o.id,
    price: (o) => Number(o.sell_price),
    refundable: () => false,
    title: (o) => `${o.destination_country_name} ${o.visa_type}`,
    subtitle: (o) => `Processed ${o.processing_time_label}`,
    facts: (o) => [`${o.entry_type} entry`, `Valid ${o.validity_days} days`, `Stay up to ${o.stay_days} days`, o.processing_time_label, (o.group_offers || [])[0] ? `Groups ${o.group_offers[0].size_label}: ${o.group_offers[0].offer}` : null].filter(Boolean),
    traveller: [['name', 'Name as on passport'], ['passport_number', 'Passport number'], ['date_of_birth', 'Date of birth', 'date'], ['nationality', 'Nationality'], ['passport_issue_date', 'Passport issued (optional)', 'date', null, true], ['passport_expiry_date', 'Passport expiry', 'date']],
    paxRules: (o, q) => ({ passport: true, last: q.travel_date, who: 'Applicant' }),
    bookPath: (o) => `/visa/${o.id}/applications`,
    passport: {
      when: () => true, date: (q) => q.travel_date,
      fields: [],
      hidden: ['passport_country', 'passport_scan_id'],
      fill: (f, s) => ({ name: [f.first_name, f.last_name].filter(Boolean).join(' '), passport_number: f.passport_number, date_of_birth: f.dob, nationality: f.nationality, passport_issue_date: f.passport_issue_date, passport_expiry_date: f.passport_expiry_date, passport_country: f.issuing_country, passport_scan_id: s && s.id }),
    },
    hold: (o, q, pax) => ({ travel_date: q.travel_date, applicants: pax.map(clean) }),
  },
};

export const ORDER = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'cruise', 'activity', 'insurance', 'visa'];

export function defaults(svc) {
  const q = {};
  for (const f of svc.fields) q[f.name] = typeof f.value === 'function' ? f.value() : f.value;
  return q;
}
