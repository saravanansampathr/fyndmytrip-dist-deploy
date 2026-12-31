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

  var TABLE = /*DIAL_TABLE*/[];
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
