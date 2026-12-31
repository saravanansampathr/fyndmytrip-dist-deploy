// Passports with only one name (Dec 31 2026), on the storefront's flight travellers.
// The traveller ticks "Passport has only one name", picks which name is missing and
// types the one name; the first / last name boxes are filled the way the airline of
// the chosen flight wants (Admin → Airline name rules, GET /flights/name-rules) and
// locked. Hidden name_case / passport_name go with the hold, and the API fills the
// names again for the flight (SingleNameService), so the airline always gets its
// format. Same steps as tools/pax-names/pax_names.src.js and mobile/src/singleName.ts.
import { api } from './api.js';
import { esc } from './ui.js';

const UAE = ['DXB', 'DWC', 'AUH', 'SHJ', 'RKT', 'FJR', 'AAN'];
const TITLE = { Mr: 'MR', Mrs: 'MRS', Ms: 'MS', Miss: 'MISS', Master: 'MSTR', Dr: 'DR' };
const FALLBACK = { code: '*', airline: 'this airline', no_surname: 'fnu_first', no_first_name: 'fnu_first', first_filler: 'FNU', last_filler: 'LNU', note: null };
let rulesWait = null;

export function loadRules() {
  if (!rulesWait) {
    rulesWait = api('GET', '/flights/name-rules').then((r) => {
      const m = {}; (r.data || []).forEach((x) => { m[x.code] = x; });
      m['*'] = m['*'] || r.default || FALLBACK; return m;
    }).catch(() => { rulesWait = null; return { '*': FALLBACK }; });
  }
  return rulesWait;
}

export const clean = (v) => String(v || '').replace(/\s+/g, ' ').trim();
export function airlineOf(segments) {
  const s = (segments || [])[0] || {};
  const c = String(s.airline_code || '').trim().toUpperCase();
  if (/^[A-Z0-9]{2,3}$/.test(c)) return c;
  const m = /^\s*([A-Z0-9]{2})\s*-?\s*\d/i.exec(String(s.flight_number || ''));
  return m ? m[1].toUpperCase() : null;
}
export const ruleFor = (rules, code) => (rules || {})[code || ''] || (rules || {})['*'] || FALLBACK;
const other = (typed, name, rule) => {
  typed = clean(typed);
  const fillers = [name, rule.first_filler || 'FNU', rule.last_filler || 'LNU', 'FNU', 'LNU', 'MR', 'MRS', 'MS'].map((x) => String(x).toUpperCase());
  return fillers.includes(typed.toUpperCase()) ? '' : typed;
};
/** [first, last] for one rule: the same steps as SingleNameService::fill(). */
export function fill(rule, kase, name, title, typedFirst, typedLast) {
  const how = rule[kase] || 'fnu_first';
  let r;
  if (how === 'repeat') r = [name, name];
  else if (how === 'lnu_last') r = [name, rule.last_filler || 'LNU'];
  else if (how === 'title_first') r = [TITLE[title] || 'MR', name];
  else if (how === 'other_name') r = kase === 'no_surname' ? [name, other(typedLast, name, rule)] : [other(typedFirst, name, rule), name];
  else r = [rule.first_filler || 'FNU', name];
  if (r[1].length === 1) r[1] += r[1];
  return r;
}
const how = (rule, kase) => ({
  repeat: 'your name in both boxes',
  fnu_first: `${rule.first_filler || 'FNU'} as the first name and your name as the last name`,
  lnu_last: `your name as the first name and ${rule.last_filler || 'LNU'} as the last name`,
  title_first: 'your title (MR, MRS, MS) as the first name and your name as the last name',
  other_name: `another name from your passport, such as your father's name, as the ${kase === 'no_surname' ? 'last' : 'first'} name`,
}[rule[kase] || 'fnu_first']);
const openBox = (rule, kase) => (rule[kase] === 'other_name' ? (kase === 'no_surname' ? 'last' : 'first') : null);

/** Problem with a traveller list before holding, or null. */
export function problem(list) {
  for (let i = 0; i < list.length; i++) if (list[i].name_case && !clean(list[i].passport_name)) return `Passenger ${i + 1}: type the name exactly as it is printed in the passport.`;
  return null;
}

/** Adds the one-name box to every traveller block of a flight form. */
export async function mountPaxNames(form, offer) {
  const segs = (offer && offer.segments) || [];
  const last = segs[segs.length - 1];
  const toUae = !!last && UAE.includes(String(last.destination || '').toUpperCase());
  const blocks = [...form.querySelectorAll('[data-pax]')];
  const rules = await loadRules();
  const rule = ruleFor(rules, airlineOf(segs));
  const airline = rule.code !== '*' ? rule.airline : (offer && offer.carrier_or_provider) || 'This airline';
  blocks.forEach((el) => {
    const i = el.dataset.pax;
    const first = el.querySelector('[name=first_name]'), lastBox = el.querySelector('[name=last_name]'), title = el.querySelector('[name=title]');
    if (!first || !lastBox || el.querySelector('[data-single]')) return;
    const box = document.createElement('div');
    box.className = 'single-name'; box.dataset.single = i; box.style.gridColumn = '1 / -1';
    box.innerHTML = `<label class="small" style="display:flex;gap:8px;align-items:center;text-transform:none;letter-spacing:0"><input type="checkbox" data-single-on> Passport has only one name (no surname or no first name)</label>
      <div data-single-more hidden style="border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;margin-top:6px">
        <div class="small" role="radiogroup" aria-label="Which name is missing" style="display:flex;flex-wrap:wrap;gap:14px">
          <label style="display:flex;gap:6px;align-items:center"><input type="radio" name="single-case-${i}" value="no_surname" checked> Only a given name, no surname</label>
          <label style="display:flex;gap:6px;align-items:center"><input type="radio" name="single-case-${i}" value="no_first_name"> Only a surname, no given name</label>
        </div>
        <label class="fld" for="single-name-${i}" style="margin-top:8px"><span>Name exactly as in the passport</span><input id="single-name-${i}" data-single-name data-optional autocomplete="off"></label>
        <p class="muted small" data-single-note></p>
        ${rule.note ? `<p class="muted small">${esc(rule.note)}</p>` : ''}
        ${toUae ? '<p class="small" role="alert" data-single-uae style="color:#92400e">The UAE refuses entry to visitors whose passport shows only one name, unless another name is printed elsewhere in the passport or on the UAE visa. Passengers only changing planes in the UAE are not affected. Please check before you book.</p>' : ''}
      </div>
      <input type="hidden" name="name_case" value=""><input type="hidden" name="passport_name" value="">`;
    el.appendChild(box);
    const on = box.querySelector('[data-single-on]'), more = box.querySelector('[data-single-more]'), nameIn = box.querySelector('[data-single-name]');
    const note = box.querySelector('[data-single-note]'), hCase = box.querySelector('[name=name_case]'), hName = box.querySelector('[name=passport_name]');
    const kase = () => box.querySelector(`[name="single-case-${i}"]:checked`).value;
    const update = () => {
      if (!on.checked) { hCase.value = ''; hName.value = ''; first.readOnly = lastBox.readOnly = false; return; }
      const k = kase(), name = clean(nameIn.value), open = openBox(rule, k);
      hCase.value = k; hName.value = name;
      first.readOnly = open !== 'first'; lastBox.readOnly = open !== 'last';
      if (!name) { note.textContent = ''; return; }
      const [f, l] = fill(rule, k, name, title ? title.value : '', first.value, lastBox.value);
      first.value = f; lastBox.value = l;
      note.innerHTML = `${esc(airline)} wants ${esc(how(rule, k))}. ${open ? `Type it in the ${open} name box above.` : `We fill it as First name <b>${esc(f)}</b>, Last name <b>${esc(l)}</b>.`}`;
    };
    on.addEventListener('change', () => {
      more.hidden = !on.checked;
      if (on.checked) { nameIn.value = clean(first.value || lastBox.value); }
      else { const n = clean(nameIn.value); first.value = kase() === 'no_first_name' ? '' : n; lastBox.value = kase() === 'no_first_name' ? n : ''; }
      update();
    });
    box.querySelectorAll(`[name="single-case-${i}"]`).forEach((r) => r.addEventListener('change', update));
    nameIn.addEventListener('input', update);
    title?.addEventListener('change', update);
    first.addEventListener('input', () => { if (on.checked && openBox(rule, kase()) === 'first') update(); });
    lastBox.addEventListener('input', () => { if (on.checked && openBox(rule, kase()) === 'last') update(); });
  });
}
