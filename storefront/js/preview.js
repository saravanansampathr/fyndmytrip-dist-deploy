// Theme preview mode (index.html?preview=1&template=N). Used by the Theme
// studio (studio.html) to show any template's whole journey (home, results,
// details, travellers, payment, confirmation) with sample flight data, so a
// partner can see a template before choosing it. Nothing is booked or
// charged: every write is refused, and sample data stays in its own
// sessionStorage keys ("fmtpv:") so the visitor's real session is untouched.
const params = new URLSearchParams(location.search);
export const PREVIEW = params.get('preview') === '1';

const day = (n) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);
const D = day(10);
const at = (d, hm) => `${d}T${hm}:00`;
const plus = (hm, mins) => { const [h, m] = hm.split(':').map(Number); const t = h * 60 + m + mins; const dd = Math.floor(t / 1440); const r = t % 1440; return [dd, `${String(Math.floor(r / 60)).padStart(2, '0')}:${String(r % 60).padStart(2, '0')}`]; };

// carrier, flight, aircraft, dep, minutes, stops, via, bag, refundable, meal, price
const ROWS = [
  ['Skyward Air', 'SW-211', 'Airbus A320neo', '06:10', 130, 0, null, 15, true, false, 4386],
  ['IndiGlide', 'IG-504', 'Airbus A321neo', '08:45', 135, 0, null, 15, false, false, 3912],
  ['Coastal Wings', 'CW-240', 'Boeing 737-800', '11:20', 255, 1, 'HYD', 15, false, false, 3540],
  ['Zephyr Airlines', 'ZE-739', 'Airbus A321neo', '13:05', 125, 0, null, 25, true, true, 5274],
  ['Prime Falcon', 'PF-390', 'Boeing 787-9', '17:40', 140, 0, null, 25, true, true, 6890],
  ['Skyward Air', 'SW-219', 'Airbus A320neo', '20:15', 130, 0, null, 15, true, false, 4615],
  ['BlueNest Air', 'BN-755', 'Airbus A320', '22:50', 290, 1, 'BLR', 15, false, false, 3299],
];
const OFFERS = ROWS.map(([c, fn, ac, dep, mins, stops, via, bag, refund, meal, price], i) => {
  const [dd, arr] = plus(dep, mins);
  return {
    supplier_code: 'PREVIEW', external_id: 'PV' + (i + 1), currency: 'INR', carrier_or_provider: c, fare_basis: refund ? 'FLEXI' : 'SAVER',
    flight_number: fn, aircraft_type: ac, duration_minutes: mins, stops, layover_city: via, baggage_allowance_kg: bag, is_refundable: refund, meal_included: meal, seats_available: 4 + i,
    segments: [{ origin: 'DEL', destination: 'BOM', departure_at: at(D, dep), arrival_at: at(day(10 + dd), arr), flight_number: fn, aircraft_type: ac }],
    cancellation_policy: refund ? { bands: [{ label: 'More than 7 days before departure', refund_percentage: 90 }, { label: '24 hours to 7 days before', refund_percentage: 60 }, { label: 'Within 24 hours', refund_percentage: 0 }] } : null,
    gross_amount: String(price),
  };
});
export const SAMPLE_QUERY = { origin: 'DEL', destination: 'BOM', departure_date: D, adults: '2', cabin_class: 'economy' };
const OFFER = OFFERS[1];
const TOTAL = Number(OFFER.gross_amount) * 2;
const booking = (status) => ({
  id: status === 'held' ? 'PV-HELD' : 'PV-DONE', booking_code: 'FMTFL' + D.replace(/-/g, '').slice(2) + '07', booking_reference: 'preview', module: 'flight', status,
  travel_date_start: D, passenger_count: 2, gross_amount: String(TOTAL - 412), extras_amount: '0.00', total_amount: String(TOTAL), currency: 'INR',
  contact_email: 'asha.verma@example.com', ticket_numbers: status === 'held' ? [] : ['098-2214450671', '098-2214450672'], is_international: false,
  metadata: { airline_taxes: { K3: '196.00', YQ: '140.00', OT: '76.00' } },
});
const USER = { id: 0, name: 'Asha Verma', email: 'asha.verma@example.com', phone: '+91 98450 12345', is_guest: false };

const SAMPLE_CONTENT = {
  testimonial: [
    { title: 'Asha V.', body: 'Booked our Kerala holiday and flights together. Every voucher reached us by email the same day, and the team called to check on our hotel.', data: { place: 'Chennai', rating: 5 } },
    { title: 'Rahul M.', body: 'The fare shown was the fare I paid. Changing my return date later took one phone call.', data: { place: 'Pune', rating: 5 } },
    { title: 'Fatima K.', body: 'Our Dubai visa came through in three days. They checked the documents before applying, which saved us a rejection.', data: { place: 'Hyderabad', rating: 4 } },
    { title: 'George T.', body: 'Good bus seat map and clear boarding points. The refund for a cancelled trip came back to the card in a week.', data: { place: 'Kochi', rating: 4 } },
  ],
  award: [
    { title: 'Sample award: Best travel agency', data: { year: '2025' } },
    { title: 'Sample award: Customer service excellence', data: { year: '2024' } },
    { title: 'Sample award: Top holiday partner', data: { year: '2024' } },
    { title: 'Sample award: Fastest growing agency', data: { year: '2023' } },
  ],
  blog: [
    { title: 'Five days in Bali on a budget', body: 'Where to stay in Ubud and Seminyak, which temples to see early, and how to get around without a car.', data: { date: day(-6) } },
    { title: 'When to book flights for Diwali', body: 'Fares for festival weeks rise steadily from six weeks out. Here is how far ahead to book on the busiest routes.', data: { date: day(-14) } },
    { title: 'Kashmir in winter: what to pack', body: 'Layers, snow boots and the documents you need at the airport. Plus the best days for Gulmarg.', data: { date: day(-25) } },
  ],
};

/** Answers the API call from sample data, or returns undefined to use the real API (GETs only). */
export function previewApi(method, path) {
  if (method === 'POST' && path === '/flights/search') return { data: { legs: [{ offers: OFFERS }] } };
  if (method === 'GET' && path === '/flights/bookings/PV-HELD') return { data: booking('held') };
  if (method === 'GET' && path === '/flights/bookings/PV-DONE') return { data: booking('ticketed') };
  if (method === 'GET' && path === '/wallet') return { data: { balance: '25000.00' } };
  // Sample home-page content so the studio shows every section; a live site shows the partner's own.
  if (method === 'GET' && path === '/content') return { data: SAMPLE_CONTENT };
  if (method === 'GET' && /^\/(flights|hotels|bus|cabs)\/bookings\//.test(path)) return { data: booking('ticketed') };
  if (method !== 'GET' && !/\/search$|\/seatmap$/.test(path)) {
    const e = new Error('This is a theme preview. Bookings and payments are switched off here.'); e.status = 0; throw e;
  }
  return undefined;
}

/** Seeds the sample journey so every page can be opened directly. */
export function seedPreview(store) {
  store.set('token', 'preview'); store.set('user', USER);
  store.set('offers:flight', OFFERS); store.set('query:flight', SAMPLE_QUERY);
  store.set('pick', { svc: 'flight', offer: OFFER, query: SAMPLE_QUERY, extra: {}, estimate: TOTAL });
  store.set('booking', { svc: 'flight', booking: booking('held'), offer: OFFER });
}

/** Brand shown in the preview: ?brand=Name&logo=URL override the site's own. */
export function previewBrand(brand) {
  const name = params.get('brand'); const logo = params.get('logo');
  // Show where the app and social links sit; a partner's own links replace these.
  const sample = {
    app_links: { play_store_url: 'https://play.google.com/store', app_store_url: 'https://www.apple.com/app-store/' },
    social_links: { facebook: 'https://www.facebook.com/', instagram: 'https://www.instagram.com/', youtube: 'https://www.youtube.com/' },
  };
  const has = (o) => o && Object.keys(o).length;
  return { ...brand, ...(has(brand.app_links) ? {} : { app_links: sample.app_links }), ...(has(brand.social_links) ? {} : { social_links: sample.social_links }), ...(name ? { name } : {}), ...(logo ? { logo_url: logo } : {}) };
}

export const PAGES = {
  home: '#/?s=flight',
  results: '#/results/flight?' + new URLSearchParams(SAMPLE_QUERY),
  details: '#/details/flight/PV2?' + new URLSearchParams(SAMPLE_QUERY),
  travellers: '#/travellers/flight',
  payment: '#/payment/flight/PV-HELD',
  done: '#/done/flight/PV-DONE',
};
