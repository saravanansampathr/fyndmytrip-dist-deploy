/*
 * FyndMyTrip: two-part mobile number fields (owner's rule, 29 Dec 2026).
 *
 * Every mobile / phone box on the portal (booking, sign-up, profiles, B2B,
 * admin, tenants) and on the white-label storefronts becomes:
 *   [ 🇮🇳 IN +91 ▾ ] [ number ]
 * India is the default. The page's own box stays in the page (hidden) and
 * always holds the full number in one format, E.164: +919840594820, so the
 * forms and the API need no change. The server reads a bare 10-digit number
 * as Indian too (App\Support\Phone), for old forms and old app builds.
 *
 * Checks: India 10 digits starting 6-9; other countries the mobile lengths
 * from libphonenumber (tools/phone/dial-table.json, built by
 * make_dial_table.py). A wrong number marks the box and blocks the form's
 * own submit check with a clear message.
 *
 * A box already using the portal's own country picker is left alone, as is
 * anything marked data-fmt-no-phone. Built into the site by patch_phone.py.
 */
(function () {
  'use strict';
  if (window.FMTPhone) return;

  var TABLE = [["AC",247,5,5],["AD",376,6,9],["AE",971,9,9],["AF",93,9,9],["AG",1,10,10],["AI",1,10,10],["AL",355,9,9],["AM",374,8,8],["AO",244,9,9],["AR",54,10,11],["AS",1,10,10],["AT",43,7,13],["AU",61,9,9],["AW",297,7,7],["AX",358,6,10],["AZ",994,9,9],["BA",387,8,9],["BB",1,10,10],["BD",880,10,10],["BE",32,9,9],["BF",226,8,8],["BG",359,8,9],["BH",973,8,8],["BI",257,8,8],["BJ",229,10,10],["BL",590,9,9],["BM",1,10,10],["BN",673,7,7],["BO",591,8,8],["BQ",599,7,7],["BR",55,10,11],["BS",1,10,10],["BT",975,8,8],["BW",267,8,8],["BY",375,9,9],["BZ",501,7,7],["CA",1,10,10],["CC",61,9,9],["CD",243,7,9],["CF",236,8,8],["CG",242,9,9],["CH",41,9,9],["CI",225,10,10],["CK",682,5,5],["CL",56,9,9],["CM",237,9,9],["CN",86,11,11],["CO",57,10,10],["CR",506,8,8],["CU",53,8,8],["CV",238,7,7],["CW",599,7,8],["CX",61,9,9],["CY",357,8,8],["CZ",420,9,9],["DE",49,10,11],["DJ",253,8,8],["DK",45,8,8],["DM",1,10,10],["DO",1,10,10],["DZ",213,9,9],["EC",593,9,9],["EE",372,7,8],["EG",20,10,10],["EH",212,9,9],["ER",291,7,7],["ES",34,9,9],["ET",251,9,9],["FI",358,6,10],["FJ",679,7,7],["FK",500,5,5],["FM",691,7,7],["FO",298,6,6],["FR",33,9,9],["GA",241,7,8],["GB",44,10,10],["GD",1,10,10],["GE",995,9,9],["GF",594,9,9],["GG",44,10,10],["GH",233,9,9],["GI",350,8,8],["GL",299,6,6],["GM",220,7,9],["GN",224,9,9],["GP",590,9,9],["GQ",240,9,9],["GR",30,10,10],["GT",502,8,8],["GU",1,10,10],["GW",245,9,9],["GY",592,7,7],["HK",852,8,8],["HN",504,8,8],["HR",385,8,9],["HT",509,8,8],["HU",36,9,9],["ID",62,9,12],["IE",353,9,9],["IL",972,9,9],["IM",44,10,10],["IN",91,10,10],["IO",246,7,7],["IQ",964,10,10],["IR",98,10,10],["IS",354,7,9],["IT",39,9,10],["JE",44,10,10],["JM",1,10,10],["JO",962,9,9],["JP",81,10,10],["KE",254,9,9],["KG",996,9,9],["KH",855,8,9],["KI",686,8,8],["KM",269,7,7],["KN",1,10,10],["KP",850,10,10],["KR",82,9,10],["KW",965,8,8],["KY",1,10,10],["KZ",7,10,10],["LA",856,9,10],["LB",961,7,8],["LC",1,10,10],["LI",423,7,9],["LK",94,9,9],["LR",231,7,9],["LS",266,8,8],["LT",370,8,8],["LU",352,9,9],["LV",371,8,8],["LY",218,9,9],["MA",212,9,9],["MC",377,8,9],["MD",373,8,8],["ME",382,8,8],["MF",590,9,9],["MG",261,9,9],["MH",692,7,7],["MK",389,8,8],["ML",223,8,8],["MM",95,7,10],["MN",976,8,8],["MO",853,8,8],["MP",1,10,10],["MQ",596,9,9],["MR",222,8,8],["MS",1,10,10],["MT",356,8,8],["MU",230,8,8],["MV",960,7,7],["MW",265,9,9],["MX",52,10,10],["MY",60,9,10],["MZ",258,9,9],["NA",264,9,9],["NC",687,6,6],["NE",227,8,8],["NF",672,6,6],["NG",234,10,10],["NI",505,8,8],["NL",31,9,11],["NO",47,8,8],["NP",977,10,10],["NR",674,7,7],["NU",683,4,7],["NZ",64,8,10],["OM",968,8,8],["PA",507,7,8],["PE",51,9,9],["PF",689,8,8],["PG",675,8,8],["PH",63,10,10],["PK",92,10,10],["PL",48,9,9],["PM",508,6,9],["PR",1,10,10],["PS",970,9,9],["PT",351,9,9],["PW",680,7,7],["PY",595,9,9],["QA",974,8,8],["RE",262,9,9],["RO",40,9,9],["RS",381,8,10],["RU",7,10,10],["RW",250,9,9],["SA",966,9,9],["SB",677,5,7],["SC",248,7,7],["SD",249,9,9],["SE",46,9,9],["SG",65,8,8],["SH",290,5,5],["SI",386,8,8],["SJ",47,8,8],["SK",421,9,9],["SL",232,8,8],["SM",378,8,8],["SN",221,9,9],["SO",252,7,9],["SR",597,7,7],["SS",211,9,9],["ST",239,7,7],["SV",503,8,8],["SX",1,10,10],["SY",963,9,9],["SZ",268,8,8],["TA",290,4,4],["TC",1,10,10],["TD",235,8,8],["TG",228,8,8],["TH",66,9,9],["TJ",992,9,9],["TK",690,4,7],["TL",670,8,8],["TM",993,8,8],["TN",216,8,8],["TO",676,7,7],["TR",90,10,10],["TT",1,10,10],["TV",688,6,7],["TW",886,9,9],["TZ",255,9,9],["UA",380,9,9],["UG",256,9,9],["US",1,10,10],["UY",598,8,8],["UZ",998,9,9],["VA",39,9,10],["VC",1,10,10],["VE",58,10,10],["VG",1,10,10],["VI",1,10,10],["VN",84,9,9],["VU",678,7,7],["WF",681,6,6],["WS",685,7,10],["XK",383,8,8],["YE",967,9,9],["YT",262,9,9],["ZA",27,5,9],["ZM",260,9,9],["ZW",263,9,9]];
  var BY_ISO = {}, CODES = [];
  TABLE.forEach(function (r) { BY_ISO[r[0]] = { iso: r[0], code: String(r[1]), min: r[2], max: r[3] }; });
  Object.keys(BY_ISO).forEach(function (k) { CODES.push(BY_ISO[k]); });
  var MAIN = { 1: 'US', 7: 'RU', 44: 'GB', 61: 'AU', 47: 'NO', 39: 'IT', 212: 'MA', 358: 'FI', 590: 'GP', 262: 'RE', 599: 'CW', 290: 'SH', 91: 'IN' };
  var names = null;
  function nameOf(iso) {
    try { names = names || new Intl.DisplayNames(['en'], { type: 'region' }); return names.of(iso) || iso; } catch (e) { return iso; }
  }
  function flag(iso) {
    return iso.length === 2 ? String.fromCodePoint(0x1f1e6 + iso.charCodeAt(0) - 65, 0x1f1e6 + iso.charCodeAt(1) - 65) : '';
  }
  // Countries people pick most come first; the rest by name.
  var TOP = ['IN', 'AE', 'US', 'GB', 'SG', 'SA', 'QA', 'OM', 'KW', 'BH', 'MY', 'AU', 'CA', 'NP', 'LK', 'BD'];
  var ORDER = null;
  function ordered() {
    if (ORDER) return ORDER;
    var rest = CODES.filter(function (c) { return TOP.indexOf(c.iso) < 0; })
      .sort(function (a, b) { return nameOf(a.iso).localeCompare(nameOf(b.iso)); });
    ORDER = TOP.filter(function (i) { return BY_ISO[i]; }).map(function (i) { return BY_ISO[i]; }).concat(rest);
    return ORDER;
  }

  /** "+919840594820", "9840594820", "09840594820", "91 98405 94820" -> {iso, number}. */
  function split(value) {
    var v = String(value || '').trim();
    var digits = v.replace(/\D+/g, '');
    if (!digits) return { iso: 'IN', number: '' };
    if (v.charAt(0) === '+' || v.indexOf('00') === 0) {
      if (v.indexOf('00') === 0) digits = digits.slice(2);
      // Longest matching code wins (+1 vs +1242 and so on). Where countries share
      // a code, the main one is shown (+1 US, +44 GB, +7 RU, +61 AU ...).
      var best = null;
      CODES.forEach(function (c) {
        if (digits.indexOf(c.code) !== 0) return;
        if (!best || c.code.length > best.code.length || (c.code === best.code && MAIN[c.code] === c.iso)) best = c;
      });
      if (best) return { iso: best.iso, number: digits.slice(best.code.length) };
      return { iso: 'IN', number: digits };
    }
    if (digits.length === 11 && digits.charAt(0) === '0') digits = digits.slice(1);
    if (digits.length === 12 && digits.indexOf('91') === 0) digits = digits.slice(2);
    return { iso: 'IN', number: digits };
  }
  function problem(iso, number) {
    if (!number) return '';
    var c = BY_ISO[iso] || BY_ISO.IN;
    if (iso === 'IN') return /^[6-9]\d{9}$/.test(number) ? '' : 'Enter a 10-digit Indian mobile number starting with 6, 7, 8 or 9.';
    if (number.length < c.min || number.length > c.max) {
      return c.min === c.max ? 'Enter a ' + c.min + '-digit number for ' + nameOf(iso) + '.' : 'Enter ' + c.min + ' to ' + c.max + ' digits for ' + nameOf(iso) + '.';
    }
    return '';
  }

  // React keeps its own copy of an input's value: set it the way a person typing would.
  var setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
  function write(input, value) {
    if (input.value === value) return;
    setter.call(input, value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }

  var PHONE_RE = /(phone|mobile|whatsapp|contact\s*no|cell)/i;
  // Company numbers (support line, grievance officer, office) may be landlines: left as typed.
  var NOT_RE = /(code|otp|pin\b|country|ext|fax|search|support|grievance|helpline|landline|office)/i;
  function labelText(el) {
    var t = [el.name, el.id, el.getAttribute('autocomplete'), el.getAttribute('aria-label'), el.placeholder].join(' ');
    if (el.id) { var l = document.querySelector('label[for="' + CSS.escape(el.id) + '"]'); if (l) t += ' ' + l.textContent; }
    var wrap = el.closest('label'); if (wrap) t += ' ' + wrap.textContent;
    return t;
  }
  function isPhone(el) {
    if (el.dataset.fmtPhone || el.closest('[data-fmt-no-phone],.fmt-ph')) return false;
    if (el.type === 'hidden' || el.type === 'password' || el.type === 'email' || el.readOnly || el.disabled) return false;
    if (!(el.type === 'tel' || el.type === 'text' || el.type === 'number' || el.type === '')) return false;
    // The portal's own picker: a dial-code button right before the box.
    // Its button can still be empty while the country list loads, so a button
    // right before the box is enough.
    var prev = el.previousElementSibling;
    if (prev && (/\+\d/.test(prev.textContent || '') || prev.tagName === 'BUTTON' || prev.querySelector('button'))) return false;
    if (el.parentElement && el.parentElement.querySelector('button') && /\+\d{1,4}/.test(el.parentElement.textContent || '')) return false;
    var t = labelText(el);
    // "Email or mobile" sign-in boxes take either: leave them as typed.
    if (/e-?mail|login|user\s*(name|id)/i.test(t)) return false;
    return (el.type === 'tel' || PHONE_RE.test(t)) && !NOT_RE.test(t.replace(PHONE_RE, ''));
  }

  function css() {
    if (document.getElementById('fmt-ph-css')) return;
    var s = document.createElement('style');
    s.id = 'fmt-ph-css';
    // Code and number read as one box: no gap, joined edges, and shape() gives the code the
    // number box's own border, corners and background, so it matches the page's other fields.
    s.textContent = '.fmt-ph{display:flex;gap:0;align-items:stretch;width:100%}'
      + '.fmt-ph select{flex:0 0 auto;max-width:42%;min-width:96px;margin:0;font:inherit;padding:0 8px 0 10px;border:1px solid #cbd5e1;border-right:0;border-radius:8px 0 0 8px;background:#f8fafc;color:#0f172a;box-shadow:none}'
      + '.fmt-ph input{flex:1 1 auto;min-width:0;margin:0!important;border-top-left-radius:0!important;border-bottom-left-radius:0!important}'
      + '.fmt-ph-err{color:#b91c1c;font-size:12px;margin-top:4px}'
      + '.fmt-ph input[aria-invalid=true]{border-color:#dc2626!important}';
    document.head.appendChild(s);
  }

  // Copy the number box's border and corners onto the code box once the page has styled it.
  function shape(sel, num) {
    var cs = getComputedStyle(num);
    if (!cs || cs.borderTopStyle === 'none' && !num.offsetHeight) return;
    var r = cs.borderTopRightRadius || '8px';
    sel.style.borderTop = sel.style.borderBottom = sel.style.borderLeft = cs.borderTopWidth + ' ' + cs.borderTopStyle + ' ' + cs.borderTopColor;
    sel.style.borderRadius = r + ' 0 0 ' + r;
    sel.style.fontSize = cs.fontSize;
  }

  function upgrade(orig) {
    orig.dataset.fmtPhone = '1';
    css();
    var start = split(orig.value);
    var box = document.createElement('div');
    box.className = 'fmt-ph';
    var sel = document.createElement('select');
    sel.setAttribute('aria-label', 'Country code');
    ordered().forEach(function (c) {
      var o = document.createElement('option');
      o.value = c.iso;
      o.textContent = flag(c.iso) + ' ' + c.iso + ' +' + c.code;
      o.title = nameOf(c.iso);
      sel.appendChild(o);
    });
    sel.value = start.iso;
    var num = document.createElement('input');
    num.type = 'tel';
    num.inputMode = 'numeric';
    num.autocomplete = 'tel-national';
    num.className = orig.className;
    num.placeholder = start.iso === 'IN' ? '10-digit mobile number' : 'Mobile number';
    num.setAttribute('aria-label', (orig.getAttribute('aria-label') || 'Mobile number').replace(/\s*\(.*\)$/, '') + ' without country code');
    if (orig.required) num.required = true;
    num.value = start.number;
    var err = document.createElement('div');
    err.className = 'fmt-ph-err';
    err.setAttribute('role', 'alert');
    err.hidden = true;
    var last = orig.value;

    function sync(show) {
      // A full number pasted or typed with its code (+971 50..., 0091...) picks the country.
      var typed = num.value.trim();
      if (typed.charAt(0) === '+' || (typed.indexOf('00') === 0 && typed.replace(/\D+/g, '').length > 10)) {
        var p = split(typed); sel.value = p.iso; num.value = p.number;
      }
      var digits = num.value.replace(/\D+/g, '').replace(/^0+/, '');
      if (num.value !== num.value.replace(/[^\d\s-]/g, '')) num.value = num.value.replace(/[^\d\s-]/g, '');
      var c = BY_ISO[sel.value] || BY_ISO.IN;
      var why = problem(c.iso, digits);
      num.setCustomValidity(why);
      num.setAttribute('aria-invalid', why ? 'true' : 'false');
      if (show) { err.textContent = why; err.hidden = !why; }
      last = digits ? '+' + c.code + digits : '';
      write(orig, last);
    }
    sel.addEventListener('change', function () { num.placeholder = sel.value === 'IN' ? '10-digit mobile number' : 'Mobile number'; sync(!!num.value); });
    num.addEventListener('input', function () { sync(false); });
    num.addEventListener('blur', function () { sync(true); });
    // The page may fill or clear its own box (saved traveller, reset): follow it.
    var timer = setInterval(function () {
      if (!document.contains(orig)) { clearInterval(timer); return; }
      if (orig.value !== last) { var p = split(orig.value); sel.value = p.iso; num.value = p.number; last = orig.value; sync(false); }
    }, 400);

    // The page's box stays where the page put it (React owns it), out of
    // sight but not display:none, so autofill and test scripts that type
    // into it still work: whatever lands in it is read back into the two
    // parts and written out again as +<code><number>.
    orig.style.cssText += ';position:absolute;width:1px;height:1px;opacity:0;pointer-events:none;overflow:hidden';
    orig.setAttribute('aria-hidden', 'true');
    orig.tabIndex = -1;
    orig.addEventListener('input', function () {
      if (orig.value === last) return;
      var p = split(orig.value); sel.value = p.iso; num.value = p.number; last = orig.value; sync(false);
    });
    box.appendChild(sel);
    box.appendChild(num);
    orig.parentNode.insertBefore(box, orig);
    orig.parentNode.insertBefore(err, orig.nextSibling);
    if (orig.id && !num.id) {
      // Keep the page's label pointing at a box people can type in.
      var lab = document.querySelector('label[for="' + CSS.escape(orig.id) + '"]');
      if (lab) { num.id = orig.id + '-fmt-number'; lab.htmlFor = num.id; }
    }
    shape(sel, num);
    requestAnimationFrame(function () { shape(sel, num); });
    num.addEventListener('focus', function () { shape(sel, num); });
    num.addEventListener('blur', function () { shape(sel, num); });
    // A bare Indian number already in the box becomes +91… straight away.
    if (start.number) sync(false);
  }

  function scan() {
    Array.prototype.forEach.call(document.querySelectorAll('input'), function (el) {
      try { if (isPhone(el)) upgrade(el); } catch (e) { /* never break the page */ }
    });
  }
  var pending = null;
  function later() { if (!pending) pending = setTimeout(function () { pending = null; scan(); }, 200); }

  window.FMTPhone = { split: split, problem: problem, scan: scan };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
  new MutationObserver(later).observe(document.documentElement, { childList: true, subtree: true });
})();
