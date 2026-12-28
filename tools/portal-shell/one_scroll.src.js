/* fyndmytrip one page scroll (tools/portal-shell/one_scroll.src.js), Dec 23 2026.
   From Saravanan: "wherever 2 scroll comes within page its getting stuck or not moving properly".
   The page is the only thing that scrolls up and down:
   - Side panels (filters, booking summary) stay sticky; one taller than the window sticks by its
     bottom edge instead of getting a scrollbar of its own, so the page scroll reaches all of it.
   - Tables scroll with the page and keep their header row under the top bar; only a table wider
     than its card scrolls sideways (class is-wide).
   - While a popup or a phone sheet is open the page behind it does not scroll (html.fmt-lock).
   - The results summary bar (Delhi → Mumbai · Modify search) is white only across the content
     area, so it never covers the sidebar (Saravanan, Dec 23: "its getting merged in sidebar"). */
(function () {
  if (typeof document === `undefined`) return;
  var STICKY = `#root [class*="lg:sticky"],#root .sticky.top-4,.fhx-side,.fx-filters`;
  var POPUP = `[role=dialog][aria-modal=true],.fa-modal,.fsx-cal--sheet,.flc-sheet,.fsp-vi`;
  var html = document.documentElement, raf = 0;
  function queue() { raf || (raf = requestAnimationFrame(run)); }
  function headBottom() {
    var b = 0, h = document.querySelector(`#root header`), bar = document.querySelector(`.fsx-svcbar.is-on`);
    if (h && getComputedStyle(h).position !== `static`) b = Math.max(0, h.getBoundingClientRect().bottom);
    if (bar) b = Math.max(b, bar.getBoundingClientRect().bottom);
    return Math.round(b);
  }
  function run() {
    raf = 0;
    var vh = window.innerHeight, desk = window.innerWidth >= 1024, head = headBottom();
    html.style.setProperty(`--fmt-head`, head + `px`);
    document.querySelectorAll(STICKY).forEach(function (el) {
      if (el.tagName === `ASIDE` || el.tagName === `HEADER` || getComputedStyle(el).position !== `sticky`) return;
      if (el.dataset.fmtTop == null) { el.style.removeProperty(`top`); el.dataset.fmtTop = String(parseFloat(getComputedStyle(el).top) || 0); }
      var base = +el.dataset.fmtTop, h = el.offsetHeight;
      var top = desk && h > vh - base - 16 ? Math.round(vh - h - 16) : base;
      if (el.style.getPropertyValue(`top`) !== top + `px`) el.style.setProperty(`top`, top + `px`, `important`);
    });
    document.querySelectorAll(`#root main div:has(> table)`).forEach(function (w) {
      var t = w.querySelector(`:scope > table`);
      t && w.classList.toggle(`is-wide`, t.offsetWidth > w.clientWidth + 1);
    });
    // The results summary bar paints white to the edges of the content area only, never over the sidebar.
    document.querySelectorAll(`.frx-bar`).forEach(function (bar) {
      var m = bar.closest(`main`); if (!m) return;
      var r = bar.getBoundingClientRect(), mr = m.getBoundingClientRect();
      bar.style.setProperty(`--frx-bl`, Math.max(0, Math.round(r.left - mr.left)) + `px`);
      bar.style.setProperty(`--frx-br`, Math.max(0, Math.round(mr.right - r.right)) + `px`);
    });
    var open = html.classList.contains(`fmt-sheet-open`) || Array.prototype.some.call(document.querySelectorAll(POPUP), function (m) { return m.getClientRects().length > 0; });
    html.classList.toggle(`fmt-lock`, open);
  }
  window.addEventListener(`resize`, queue);
  window.addEventListener(`load`, queue);
  window.addEventListener(`scroll`, queue, {passive: true});
  new MutationObserver(queue).observe(html, {childList: true, subtree: true, attributes: true, attributeFilter: [`class`, `open`]});
  queue();
})();
