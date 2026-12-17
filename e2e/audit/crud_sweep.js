// CRUD sweep: for every module with add/view/edit/delete routes, copy an
// existing record and check add -> view -> appears in list -> edit -> delete -> gone.
// Usage: node e2e/audit/crud_sweep.js   (local API on 8010, e2e DB)
const API = (process.env.API_URL || 'http://127.0.0.1:8010') + '/api';
const MODULES = process.argv.slice(2).length ? process.argv.slice(2) : [
  'admin/ai/rules', 'admin/card-fee-rules', 'admin/content', 'cancellation-policies', 'cashback-rules', 'commission-rules',
  'group-pricing', 'holiday-packages', 'inventory/activities', 'inventory/buses', 'inventory/cabs', 'inventory/cruises',
  'inventory/flights', 'inventory/hotels', 'inventory/insurance', 'markup-rules', 'notification-gateway-configs',
  'own-markup-rules', 'payment-gateway-configs', 'payment-method-routes', 'quotes', 'report-schedules',
  'supplier-connections', 'visa-products', 'webhooks',
];
const SETTINGS = new Set(['notification-gateway-configs', 'payment-gateway-configs', 'supplier-connections']);
const AS = { 'own-markup-rules': 'admin@acmetravel.fyndmytrip.com' };
const DROP = new Set(['id', 'uuid', 'created_at', 'updated_at', 'deleted_at', 'tenant', 'creator', 'created_by', 'updated_by', 'media', 'history', 'usage_count', 'last_sent_at', 'last_run_at', 'secret_preview']);

const D = new Date(Date.now() + 20 * 864e5).toISOString().slice(0, 10);
// Known-good payloads, used when there is no record to copy or the copy is refused.
const SEED = {
  'admin/ai/rules': { name: 'Crud rule', trigger: 'booking_paid', actions: [{ type: 'alert_staff', subject: 'Paid', body: 'A booking was paid' }] },
  'admin/content': { type: 'faq', title: 'Crud FAQ', body: 'Answer' },
  'cancellation-policies': { name: 'Crud policy', module: 'flight', bands: [{ hours_before_min: 24, refund_percentage: 80, flat_fee: 300, label: 'More than a day before' }] },
  'commission-rules': { name: 'Crud commission', module: 'flight', rule_type: 'percentage', percentage: 1.5, applies_to_type: 'agent' },
  'markup-rules': { name: 'Crud markup', module: 'flight', rule_type: 'percentage', percentage: 2, applies_to_role: 'all' },
  'cashback-rules': null,
  'group-pricing': { name: 'Crud group', module: 'hotel', min_pax: 10, price_type: 'percent', value: 5 },
  'inventory/activities': { title: 'Crud activity', net_price: 1500, city: 'Goa' },
  'inventory/buses': { title: 'Crud bus', net_price: 900, origin: 'Chennai', destination: 'Bengaluru' },
  'inventory/cabs': { title: 'Crud cab', net_price: 2500, origin: 'Chennai' },
  'inventory/cruises': { title: 'Crud cruise', net_price: 25000 },
  'inventory/flights': { title: 'Crud flight', net_price: 4500, origin: 'MAA', destination: 'BOM' },
  'inventory/hotels': { title: 'Crud hotel', net_price: 3500, city: 'Goa' },
  'inventory/insurance': { title: 'Crud insurance', net_price: 499, plan_name: 'Basic' },
  quotes: { title: 'Crud quote', items: [{ module: 'flight', title: 'MAA to BOM', net_amount: 5000, travel_date: D }] },
  'notification-gateway-configs': { channel: 'sms', provider: 'msg91', credentials: { auth_key: 'test-key', sender_id: 'FYNDMT' } },
  'payment-gateway-configs': { gateway: 'razorpay', credentials: { key_id: 'rzp_test_crud', key_secret: 'crudsecret' } },
  'report-schedules': { report_type: 'bookings', frequency: 'weekly', format: 'xlsx', recipients: ['ops@example.com'] },
  'supplier-connections': { supplier_id: 1, credentials: { api_key: 'crud-key', api_secret: 'crud-secret', base_url: 'https://supplier.example.test' } },
  'own-markup-rules': { module: 'flight', rule_type: 'percentage', value: 3 },
  webhooks: { url: 'https://example.com/hook', events: ['booking.confirmed'] },
};
let token;
async function call(method, path, body) {
  const r = await fetch(API + '/' + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + token }, body: body ? JSON.stringify(body) : undefined });
  let j = null; try { j = await r.json(); } catch {}
  return { s: r.status, j };
}
const rows = (j) => (Array.isArray(j) ? j : Array.isArray(j?.data) ? j.data : Array.isArray(j?.data?.data) ? j.data.data : []);
const rec = (j) => (j?.data && !Array.isArray(j.data) ? j.data : j);
function payload(src, tag) {
  const b = {};
  for (const [k, v] of Object.entries(src)) {
    if (DROP.has(k) || k.endsWith('_count') || (v && typeof v === 'object' && !Array.isArray(v) && 'id' in v)) continue;
    b[k] = v;
  }
  if (src.config && typeof src.config === 'object') for (const k of ['percentage', 'amount']) if (src.config[k] != null && b[k] == null) b[k] = src.config[k];
  for (const k of ['name', 'title', 'label', 'code', 'slug', 'coupon_code', 'url', 'event', 'key']) {
    if (typeof b[k] === 'string') b[k] = k === 'url' ? b[k].replace(/(\?.*)?$/, '?crud=' + tag) : k === 'slug' || k === 'code' || k === 'key' ? (b[k] + '-' + tag).slice(0, 60) : b[k] + ' ' + tag;
  }
  return b;
}
(async () => {
  const tokens = {};
  const login = async (email) => tokens[email] ??= await (async () => { const l = await (await fetch(API + '/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email, password: 'password' }) })).json(); return l.token || l.access_token; })();
  let pass = 0, fail = 0, skip = 0;
  for (const m of MODULES) {
    token = await login(AS[m] || 'admin@fyndmytrip.com');
    const tag = 'crud' + Date.now().toString(36);
    const steps = [];
    const lst = await call('GET', m + '?per_page=100');
    const list = rows(lst.j);
    if (lst.s !== 200) { fail++; console.log(`FAIL ${m}: list ${lst.s} ${JSON.stringify(lst.j).slice(0, 160)}`); continue; }
    let src = null, add = { s: 0 };
    if (list.length) {
      const shown = await call('GET', `${m}/${list[0].id}`);
      src = shown.s === 200 ? rec(shown.j) : list[0];
      add = await call('POST', m, payload(src, tag));
    }
    if (![200, 201].includes(add.s) && SEED[m]) { src = SEED[m]; add = await call('POST', m, payload(src, tag)); steps.push('seed'); }
    if (!src) { skip++; console.log(`SKIP ${m}: no record to copy and no seed`); continue; }
    if (add.s !== 201 && add.s !== 200) { fail++; console.log(`FAIL ${m}: add ${add.s} ${JSON.stringify(add.j?.errors || add.j?.message).slice(0, 220)}`); continue; }
    const id = rec(add.j)?.id ?? rec(add.j)?.config_id;
    steps.push('add');
    const v = await call('GET', `${m}/${id}`); steps.push(v.s === 200 ? 'view' : v.s === 405 ? 'view(list row)' : `VIEW ${v.s}`);
    const l2 = rows((await call('GET', m + '?per_page=500')).j);
    if (!SETTINGS.has(m)) {
      steps.push(l2.some((r) => r.id === id) ? 'listed' : 'NOT LISTED');
      const pj = (await call('GET', m + '?per_page=25')).j; steps.push(typeof (pj?.meta?.total ?? pj?.total) === 'number' ? 'total' : 'NO total');
    } else steps.push('settings screen');
    const upd = payload(v.s === 200 ? rec(v.j) : (l2.find((r) => r.id === id) || src), tag + 'e');
    let e = await call('PUT', `${m}/${id}`, upd);
    if (e.s === 405) e = await call('PATCH', `${m}/${id}`, upd);
    steps.push(e.s === 200 ? 'edit' : `EDIT ${e.s} ${JSON.stringify(e.j?.errors || e.j?.message).slice(0, 160)}`);
    const d = await call('DELETE', `${m}/${id}`); steps.push([200, 204].includes(d.s) ? 'delete' : `DELETE ${d.s}`);
    const g = await call('GET', `${m}/${id}`); steps.push(g.s === 404 || (g.s === 200 && /inactive|deleted|archived/i.test(JSON.stringify(rec(g.j)?.status ?? rec(g.j)?.is_active ?? ''))) || g.s === 405 ? 'gone' : `STILL THERE ${g.s}`);
    const bad = steps.filter((s) => /[A-Z]{3}/.test(s));
    bad.length ? fail++ : pass++;
    console.log(`${bad.length ? 'FAIL' : 'PASS'} ${m}: ${steps.join(' > ')}`);
  }
  console.log(`crud sweep: ${pass} passed, ${fail} failed, ${skip} skipped of ${MODULES.length}`);
})();
