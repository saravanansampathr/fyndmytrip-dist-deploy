/*
 * FyndMyTrip content notice (tools/security-hardening/patch_anticopy.py adds it to every page).
 * Light deterrents only: pictures can't be dragged off or saved with a right-click,
 * and the browser console shows a copyright and "don't paste code here" notice.
 * Text stays selectable, so travellers can still copy a PNR, a booking number or an address.
 */
(function () {
  'use strict';
  if (window.__fmtGuard) return;
  window.__fmtGuard = true;

  function isPicture(t) {
    return t && t.nodeType === 1 && (t.tagName === 'IMG' || t.tagName === 'PICTURE' || (t.tagName === 'svg' && t.closest && t.closest('[data-fmt-protect]')));
  }
  document.addEventListener('contextmenu', function (e) { if (isPicture(e.target)) e.preventDefault(); }, true);
  document.addEventListener('dragstart', function (e) { if (isPicture(e.target)) e.preventDefault(); }, true);

  var css = document.createElement('style');
  css.textContent = 'img{-webkit-user-drag:none;user-drag:none;-webkit-touch-callout:none}';
  (document.head || document.documentElement).appendChild(css);

  try {
    var site = location.hostname.replace(/^www\./, '');
    console.log('%cStop', 'color:#e11d48;font-size:32px;font-weight:700');
    console.log('%cThis is a browser feature for developers. If someone told you to paste something here, it is a scam and can give them your account.', 'font-size:14px');
    console.log('%c\u00a9 ' + new Date().getFullYear() + ' ' + site + '. The content, design, prices and code of this site are protected. Copying, scraping or using them to train AI or build a copy is not allowed.', 'font-size:12px;color:#64748b');
  } catch (e) { /* no console */ }
})();
