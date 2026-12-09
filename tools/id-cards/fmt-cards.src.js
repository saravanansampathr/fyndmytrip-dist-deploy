/*
 * FyndMyTrip portal: ID cards and business cards (page /id-cards) and the
 * public QR check page (/verify-card/:token).
 * Built into frontend/fmt-cards.js by tools/id-cards/patch_id_cards.py
 * (vendor/qrcode.js, MIT, Kazuhiko Arase, is put in front of this file).
 *
 * Cards are drawn as SVG (sizes in tenths of a millimetre: ID card 54 x 85.6 mm,
 * business card 90 x 55 mm), so the preview, the PNG (300 dpi) and the
 * printed sheet / PDF are the same drawing. Only data: images are ever drawn
 * (photo and logo come from the API as data URLs), so canvas export always works.
 *
 *   FMTCards.mountPage(el)          the designer (needs window.FMTApi)
 *   FMTCards.mountVerify(el, token) what the QR code on an ID card opens
 *   FMTCards.render(kind, tpl, data, side) -> SVG string (tests)
 */
(function () {
  'use strict';
  if (window.FMTCards) return;
  var QR = window.FMTQr;
  if (QR && QR.stringToBytesFuncs && QR.stringToBytesFuncs['UTF-8']) QR.stringToBytes = QR.stringToBytesFuncs['UTF-8'];

  var FONT = 'Arial, Helvetica, sans-serif';
  var DEF = { primary: '#1e1c66', accent: '#ff234f' };
  var SIZES = { id: { w: 540, h: 856 }, idl: { w: 856, h: 540 }, bc: { w: 900, h: 550 } };

  // ------------------------------------------------------------ helpers
  function esc(s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function okImg(u) { return typeof u === 'string' && /^data:image\/(png|jpe?g|webp|gif|svg\+xml);base64,[A-Za-z0-9+\/=]+$/.test(u); }
  function hex(c, d) { return /^#[0-9a-fA-F]{6}$/.test(c || '') ? c : d; }
  function mix(c, w, t) { // blend colour c toward w by t (0..1)
    var a = parseInt(c.slice(1), 16), b = parseInt(w.slice(1), 16);
    var r = Math.round(((a >> 16) & 255) * (1 - t) + ((b >> 16) & 255) * t), g = Math.round(((a >> 8) & 255) * (1 - t) + ((b >> 8) & 255) * t), bl = Math.round((a & 255) * (1 - t) + (b & 255) * t);
    return '#' + ((1 << 24) + (r << 16) + (g << 8) + bl).toString(16).slice(1);
  }
  var ctx = null;
  function measure(text, size, weight) {
    if (!ctx) { try { ctx = document.createElement('canvas').getContext('2d'); } catch (e) { ctx = null; } }
    if (!ctx) return String(text).length * size * 0.55;
    ctx.font = (weight || 'normal') + ' ' + size + 'px ' + FONT;
    return ctx.measureText(String(text)).width;
  }
  function fit(text, maxW, size, weight, min) { var w = measure(text, size, weight); return w > maxW ? Math.max(min || 12, Math.floor(size * maxW / w)) : size; }
  function wrap(text, maxW, size, weight, lines) {
    var words = String(text || '').split(/\s+/).filter(Boolean), out = [], cur = '';
    words.forEach(function (w) { var t = cur ? cur + ' ' + w : w; if (measure(t, size, weight) <= maxW || !cur) cur = t; else { out.push(cur); cur = w; } });
    if (cur) out.push(cur);
    if (out.length > lines) { out = out.slice(0, lines); out[lines - 1] = out[lines - 1].replace(/\s*\S*$/, '') + '…'; }
    return out;
  }
  function T(x, y, text, o) {
    o = o || {}; if (text === '' || text === null || text === undefined) return '';
    var size = o.size || 24, weight = o.weight || 'normal';
    if (o.max) size = fit(text, o.max, size, weight, o.min);
    return '<text x="' + x + '" y="' + y + '" font-family="' + FONT + '" font-size="' + size + '" font-weight="' + weight + '" fill="' + (o.fill || '#0f172a') + '"' +
      (o.anchor ? ' text-anchor="' + o.anchor + '"' : '') + (o.ls ? ' letter-spacing="' + o.ls + '"' : '') + (o.opacity ? ' opacity="' + o.opacity + '"' : '') + '>' + esc(o.upper ? String(text).toUpperCase() : text) + '</text>';
  }
  function lines(x, y, arr, size, gap, o) { return arr.map(function (l, i) { return T(x, y + i * gap, l, Object.assign({ size: size }, o)); }).join(''); }
  var uid = 0;
  function photo(d, x, y, w, h, shape, ring) {
    var id = 'p' + (++uid), clip = shape === 'circle' ? '<circle cx="' + (x + w / 2) + '" cy="' + (y + h / 2) + '" r="' + (w / 2) + '"/>' : '<rect x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" rx="' + (shape || 14) + '"/>';
    var s = '<clipPath id="' + id + '">' + clip + '</clipPath>';
    if (ring) s += shape === 'circle' ? '<circle cx="' + (x + w / 2) + '" cy="' + (y + h / 2) + '" r="' + (w / 2 + ring.w) + '" fill="' + ring.c + '"/>' : '<rect x="' + (x - ring.w) + '" y="' + (y - ring.w) + '" width="' + (w + 2 * ring.w) + '" height="' + (h + 2 * ring.w) + '" rx="' + ((shape || 14) + ring.w) + '" fill="' + ring.c + '"/>';
    if (d.opt.photo && okImg(d.photo)) return s + '<image href="' + d.photo + '" x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" preserveAspectRatio="xMidYMid slice" clip-path="url(#' + id + ')"/>';
    var ini = String(d.name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(function (p) { return p.charAt(0).toUpperCase(); }).join('');
    return s + '<g clip-path="url(#' + id + ')"><rect x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" fill="' + d.tint + '"/></g>' + T(x + w / 2, y + h / 2 + Math.min(w, h) * 0.13, ini, { size: Math.round(Math.min(w, h) * 0.36), weight: 'bold', fill: d.P, anchor: 'middle' });
  }
  function logo(d, x, y, w, h, o) {
    o = o || {};
    var chip = o.chip ? '<rect x="' + (x - o.chip) + '" y="' + (y - o.chip) + '" width="' + (w + 2 * o.chip) + '" height="' + (h + 2 * o.chip) + '" rx="' + (o.rx || 12) + '" fill="#ffffff"/>' : '';
    if (okImg(d.logo)) return chip + '<image href="' + d.logo + '" x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" preserveAspectRatio="' + (o.align || 'xMidYMid') + ' meet"/>';
    var ax = o.align === 'xMinYMid' ? x : x + w / 2;
    return chip + T(ax, y + h * 0.66, d.company, { size: Math.round(h * 0.55), weight: 'bold', fill: o.chip ? d.P : (o.fill || d.P), anchor: o.align === 'xMinYMid' ? null : 'middle', max: w });
  }
  function qr(text, x, y, size, color, bg) {
    if (!QR || !text) return '';
    var q;
    try { q = QR(0, 'M'); q.addData(String(text)); q.make(); } catch (e) { try { q = QR(0, 'L'); q.addData(String(text)); q.make(); } catch (e2) { return ''; } }
    var n = q.getModuleCount(), quiet = 2, cell = size / (n + quiet * 2), p = '';
    for (var r = 0; r < n; r++) for (var c = 0; c < n; c++) if (q.isDark(r, c)) p += 'M' + (x + (c + quiet) * cell).toFixed(2) + ' ' + (y + (r + quiet) * cell).toFixed(2) + 'h' + cell.toFixed(2) + 'v' + cell.toFixed(2) + 'h-' + cell.toFixed(2) + 'z';
    return '<rect x="' + x + '" y="' + y + '" width="' + size + '" height="' + size + '" rx="6" fill="' + (bg || '#ffffff') + '"/><path d="' + p + '" fill="' + (color || '#000000') + '" shape-rendering="crispEdges"/>';
  }
  function vcard(d) {
    var e = function (s) { return String(s || '').replace(/([,;\\])/g, '\\$1').replace(/\n/g, ' '); };
    var parts = String(d.name || '').trim().split(/\s+/), last = parts.length > 1 ? parts.pop() : '', first = parts.join(' ');
    return ['BEGIN:VCARD', 'VERSION:3.0', 'N:' + e(last) + ';' + e(first) + ';;;', 'FN:' + e(d.name), d.company ? 'ORG:' + e(d.company) : '', d.designation ? 'TITLE:' + e(d.designation) : '',
      d.phone ? 'TEL;TYPE=WORK,VOICE:' + e(d.phone) : '', d.whatsapp && d.whatsapp !== d.phone ? 'TEL;TYPE=CELL:' + e(d.whatsapp) : '', d.email ? 'EMAIL;TYPE=WORK:' + e(d.email) : '',
      d.website ? 'URL:' + e(d.website) : '', d.address ? 'ADR;TYPE=WORK:;;' + e(d.address) + ';;;;' : '', 'END:VCARD'].filter(Boolean).join('\r\n');
  }
  function bcQr(d) { return d.opt.bcqr === 'none' ? '' : d.opt.bcqr === 'website' ? (d.website || '') : vcard(d); }
  function details(d) {
    return [['ID No', d.employee_code], ['Dept', d.department], ['Phone', d.phone], ['Blood', d.opt.blood ? d.blood_group : ''], ['Valid till', d.valid_until_label]].filter(function (r) { return r[1]; });
  }
  function rows(list, x1, x2, y, gap, o) {
    return list.map(function (r, i) { return T(x1, y + i * gap, r[0], { size: o.ls || 19, fill: o.lc || '#64748b' }) + T(x2, y + i * gap, r[1], { size: o.vs || 21, weight: 'bold', fill: o.vc || '#0f172a', max: o.max || 260 }); }).join('');
  }
  function contacts(d) { return [['P', d.phone], ['E', d.email], ['W', (d.website || '').replace(/^https?:\/\//, '').replace(/\/$/, '')], ['A', d.address]].filter(function (r) { return r[1]; }); }
  function contactRows(list, x, y, gap, o) {
    return list.map(function (r, i) {
      var yy = y + i * gap, txt = r[0] === 'A' ? wrap(r[1], o.max || 330, o.size || 20, 'normal', 1)[0] : r[1];
      return '<circle cx="' + (x + 13) + '" cy="' + (yy - 7) + '" r="13" fill="' + o.dot + '"/>' + T(x + 13, yy - 1, r[0], { size: 15, weight: 'bold', fill: o.dotText || '#ffffff', anchor: 'middle' }) +
        T(x + 36, yy, txt, { size: o.size || 20, fill: o.fill || '#0f172a', max: o.max || 330 });
    }).join('');
  }
  function backInfo(d, x, y, w, o) { // company block on ID backs
    var s = T(x, y, d.company, { size: 26, weight: 'bold', fill: o.title || d.P, anchor: o.anchor, max: w });
    var addr = wrap(d.company_address, w, 19, 'normal', 3);
    s += lines(x, y + 32, addr, 19, 25, { fill: o.fill || '#334155', anchor: o.anchor });
    var yy = y + 32 + addr.length * 25 + 6;
    [d.company_phone, d.company_email, (d.company_website || '').replace(/^https?:\/\//, '')].filter(Boolean).forEach(function (l) { s += T(x, yy, l, { size: 19, fill: o.fill || '#334155', anchor: o.anchor, max: w }); yy += 25; });
    return s;
  }
  function idBack(d, theme) {
    var W = 540, H = 856, s = '';
    s += '<rect width="' + W + '" height="' + H + '" fill="#ffffff"/>';
    s += theme === 'dark' ? '<rect width="' + W + '" height="96" fill="' + d.P + '"/>' : '<rect width="' + W + '" height="96" fill="' + d.tint + '"/>';
    s += T(W / 2, 58, 'If found, please return to', { size: 22, fill: theme === 'dark' ? '#ffffff' : d.P, anchor: 'middle', weight: 'bold' });
    s += backInfo(d, W / 2, 150, 460, { anchor: 'middle' });
    if (d.opt.qr && d.verify_url) { s += qr(d.verify_url, 160, 395, 220, d.P, '#ffffff') + T(W / 2, 640, 'Scan to check this card', { size: 18, fill: '#64748b', anchor: 'middle' }); }
    var em = [d.emergency_phone ? 'Emergency: ' + d.emergency_phone : '', d.opt.blood && d.blood_group ? 'Blood group: ' + d.blood_group : ''].filter(Boolean).join('   ·   ');
    s += T(W / 2, 682, em, { size: 19, weight: 'bold', fill: '#0f172a', anchor: 'middle', max: 480 });
    s += '<line x1="300" y1="770" x2="490" y2="770" stroke="#94a3b8" stroke-width="2"/>' + T(395, 795, 'Authorised signatory', { size: 16, fill: '#64748b', anchor: 'middle' });
    s += T(50, 795, 'This card is the property of', { size: 14, fill: '#94a3b8' }) + T(50, 815, d.company_legal || d.company, { size: 14, fill: '#94a3b8', max: 230 });
    s += '<rect y="' + (H - 18) + '" width="' + W + '" height="18" fill="' + d.A + '"/>';
    return s;
  }

  // ------------------------------------------------------------ ID templates
  var ID = {
    classic: { label: 'Classic', size: 'id', front: function (d) {
      var W = 540, s = '<rect width="540" height="856" fill="#ffffff"/><rect width="540" height="210" fill="' + d.P + '"/><rect y="210" width="540" height="12" fill="' + d.A + '"/>';
      s += logo(d, 170, 34, 200, 76, { chip: 14 }) + T(W / 2, 170, d.company, { size: 26, weight: 'bold', fill: '#ffffff', anchor: 'middle', max: 470 });
      s += photo(d, 170, 250, 200, 240, 16, { w: 6, c: d.P });
      s += T(W / 2, 548, d.name, { size: 42, weight: 'bold', fill: d.P, anchor: 'middle', max: 480 });
      s += T(W / 2, 588, d.designation, { size: 24, weight: 'bold', fill: d.A, anchor: 'middle', max: 470, upper: true, ls: 1 });
      s += rows(details(d), 80, 230, 640, 34, {});
      s += '<rect y="800" width="540" height="56" fill="' + d.P + '"/>' + T(W / 2, 836, d.employee_code ? 'ID  ' + d.employee_code : d.role_label, { size: 22, weight: 'bold', fill: '#ffffff', anchor: 'middle', ls: 2 });
      return s;
    }, back: function (d) { return idBack(d, 'dark'); } },

    aurora: { label: 'Aurora', size: 'id', front: function (d) {
      var W = 540, g = 'ga' + (++uid), s = '<defs><linearGradient id="' + g + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="' + d.P + '"/><stop offset="1" stop-color="' + d.A + '"/></linearGradient></defs>';
      s += '<rect width="540" height="856" fill="#ffffff"/><path d="M0 0H540V290Q270 400 0 290Z" fill="url(#' + g + ')"/>';
      s += logo(d, 36, 34, 150, 56, { chip: 10, align: 'xMinYMid' }) + T(504, 72, d.company, { size: 22, weight: 'bold', fill: '#ffffff', anchor: 'end', max: 280 });
      s += photo(d, 160, 200, 220, 220, 'circle', { w: 10, c: '#ffffff' });
      s += T(W / 2, 486, d.name, { size: 42, weight: 'bold', fill: '#0f172a', anchor: 'middle', max: 480 });
      s += T(W / 2, 526, d.designation, { size: 24, weight: 'bold', fill: d.A, anchor: 'middle', max: 470 });
      s += '<rect x="70" y="552" width="400" height="3" rx="1.5" fill="' + d.tint + '"/>';
      s += rows(details(d), 80, 230, 598, 34, {});
      if (d.opt.qr && d.verify_url) s += qr(d.verify_url, 400, 730, 110, d.P, '#ffffff');
      s += '<rect y="836" width="540" height="20" fill="url(#' + g + ')"/>';
      return s;
    }, back: function (d) { return idBack(d, 'light'); } },

    minimal: { label: 'Minimal', size: 'id', front: function (d) {
      var s = '<rect width="540" height="856" fill="#ffffff"/><rect width="22" height="856" fill="' + d.A + '"/>';
      s += logo(d, 60, 44, 220, 72, { align: 'xMinYMid' });
      s += photo(d, 60, 160, 210, 250, 10);
      s += T(60, 470, d.name, { size: 40, weight: 'bold', fill: '#0f172a', max: 440 });
      s += T(60, 508, d.designation, { size: 23, fill: d.P, max: 440, weight: 'bold' });
      s += T(60, 538, d.department, { size: 20, fill: '#64748b', max: 440 });
      s += rows(details(d).filter(function (r) { return r[0] !== 'Dept'; }), 60, 200, 600, 34, {});
      if (d.opt.qr && d.verify_url) s += qr(d.verify_url, 380, 690, 130, '#0f172a', '#ffffff');
      s += T(60, 810, d.company, { size: 18, fill: '#94a3b8', max: 300 });
      return s;
    }, back: function (d) { return idBack(d, 'light'); } },

    corporate: { label: 'Corporate (landscape)', size: 'idl', front: function (d) {
      var s = '<rect width="856" height="540" fill="#ffffff"/><rect width="300" height="540" fill="' + d.P + '"/><rect x="300" width="10" height="540" fill="' + d.A + '"/>';
      s += photo(d, 50, 70, 200, 240, 14, { w: 6, c: '#ffffff' });
      s += T(150, 375, d.employee_code ? 'ID ' + d.employee_code : d.role_label, { size: 22, weight: 'bold', fill: '#ffffff', anchor: 'middle', max: 260, ls: 1 });
      if (d.opt.blood && d.blood_group) s += '<rect x="95" y="400" width="110" height="44" rx="22" fill="' + d.A + '"/>' + T(150, 430, d.blood_group, { size: 22, weight: 'bold', fill: '#ffffff', anchor: 'middle' });
      s += logo(d, 345, 36, 230, 72, { align: 'xMinYMid' });
      s += T(345, 200, d.name, { size: 42, weight: 'bold', fill: d.P, max: 480 });
      s += T(345, 240, d.designation, { size: 24, weight: 'bold', fill: d.A, max: 480, upper: true, ls: 1 });
      s += rows(details(d).filter(function (r) { return r[0] !== 'ID No' && r[0] !== 'Blood'; }), 345, 480, 300, 36, { max: 220 });
      if (d.opt.qr && d.verify_url) s += qr(d.verify_url, 700, 380, 126, d.P, '#ffffff');
      s += T(345, 505, d.company, { size: 18, fill: '#94a3b8', max: 330 });
      return s;
    }, back: function (d) {
      var s = '<rect width="856" height="540" fill="#ffffff"/><rect width="856" height="80" fill="' + d.P + '"/>' + T(428, 52, 'If found, please return to', { size: 24, weight: 'bold', fill: '#ffffff', anchor: 'middle' });
      s += backInfo(d, 50, 140, 470, {});
      var em = [d.emergency_phone ? 'Emergency: ' + d.emergency_phone : '', d.opt.blood && d.blood_group ? 'Blood group: ' + d.blood_group : ''].filter(Boolean);
      s += lines(50, 380, em, 20, 28, { weight: 'bold' });
      if (d.opt.qr && d.verify_url) s += qr(d.verify_url, 600, 130, 210, d.P, '#ffffff') + T(705, 370, 'Scan to check', { size: 18, fill: '#64748b', anchor: 'middle' });
      s += '<line x1="560" y1="470" x2="820" y2="470" stroke="#94a3b8" stroke-width="2"/>' + T(690, 495, 'Authorised signatory', { size: 16, fill: '#64748b', anchor: 'middle' });
      s += '<rect y="522" width="856" height="18" fill="' + d.A + '"/>';
      return s;
    } },

    bold: { label: 'Bold dark', size: 'id', front: function (d) {
      var W = 540, s = '<rect width="540" height="856" fill="' + d.P + '"/><path d="M0 610L540 520V700L0 790Z" fill="' + d.A + '" opacity="0.92"/>';
      s += logo(d, 170, 36, 200, 70, { chip: 14 });
      s += photo(d, 165, 160, 210, 250, 18, { w: 8, c: d.A });
      s += T(W / 2, 470, d.name, { size: 42, weight: 'bold', fill: '#ffffff', anchor: 'middle', max: 480 });
      s += T(W / 2, 508, d.designation, { size: 23, fill: mix(d.A, '#ffffff', 0.35), anchor: 'middle', max: 470, weight: 'bold', upper: true, ls: 1 });
      var det = details(d).filter(function (r) { return r[0] !== 'Valid till'; }).slice(0, 3);
      s += det.map(function (r, i) { return T(W / 2, 600 + i * 40, r[0] + ':  ' + r[1], { size: 22, weight: 'bold', fill: '#ffffff', anchor: 'middle', max: 470 }); }).join('');
      s += T(40, 828, d.valid_until_label ? 'Valid till ' + d.valid_until_label : d.company, { size: 18, fill: '#ffffff', opacity: 0.85, max: 300 });
      if (d.opt.qr && d.verify_url) s += qr(d.verify_url, 400, 716, 110, d.P, '#ffffff');
      return s;
    }, back: function (d) { return idBack(d, 'dark'); } },

    wave: { label: 'Wave', size: 'id', front: function (d) {
      var W = 540, s = '<rect width="540" height="856" fill="#ffffff"/><path d="M0 0H540V170C420 240 300 120 160 190C100 220 40 210 0 190Z" fill="' + d.P + '"/><path d="M0 190C40 210 100 220 160 190C300 120 420 240 540 170V200C420 270 300 150 160 220C100 250 40 240 0 220Z" fill="' + d.A + '" opacity="0.85"/>';
      s += logo(d, 36, 34, 170, 62, { chip: 10, align: 'xMinYMid' }) + T(504, 74, d.company, { size: 21, weight: 'bold', fill: '#ffffff', anchor: 'end', max: 270 });
      s += photo(d, 170, 220, 200, 200, 'circle', { w: 8, c: d.A });
      s += T(W / 2, 480, d.name, { size: 40, weight: 'bold', fill: d.P, anchor: 'middle', max: 480 });
      s += T(W / 2, 518, d.designation, { size: 23, fill: '#475569', anchor: 'middle', max: 470, weight: 'bold' });
      s += rows(details(d), 80, 230, 574, 34, {});
      s += '<path d="M0 790C140 740 260 820 400 770C460 750 510 760 540 770V856H0Z" fill="' + d.P + '"/>';
      if (d.opt.qr && d.verify_url) s += qr(d.verify_url, 412, 690, 100, d.P, '#ffffff');
      return s;
    }, back: function (d) { return idBack(d, 'light'); } }
  };

  // ------------------------------------------------------------ business cards
  function bcBackLogo(d, dark) {
    var s = '<rect width="900" height="550" fill="' + (dark ? d.P : '#ffffff') + '"/>';
    var q = bcQr(d);
    if (q) {
      s += logo(d, 70, 170, 360, 130, { chip: dark ? 20 : 0, align: 'xMidYMid' });
      s += T(250, 380, d.company, { size: 28, weight: 'bold', fill: dark ? '#ffffff' : d.P, anchor: 'middle', max: 380 });
      s += qr(q, 560, 120, 270, dark ? d.P : '#0f172a', '#ffffff') + T(695, 425, d.opt.bcqr === 'website' ? 'Scan to visit our website' : 'Scan to save my contact', { size: 18, fill: dark ? '#ffffff' : '#64748b', anchor: 'middle', opacity: dark ? 0.85 : null });
    } else {
      s += logo(d, 250, 150, 400, 160, { chip: dark ? 22 : 0 });
      s += T(450, 390, d.company, { size: 30, weight: 'bold', fill: dark ? '#ffffff' : d.P, anchor: 'middle', max: 700 });
      s += T(450, 430, (d.company_website || d.website || '').replace(/^https?:\/\//, ''), { size: 22, fill: dark ? mix(d.A, '#ffffff', 0.3) : d.A, anchor: 'middle', max: 700 });
    }
    s += '<rect y="530" width="900" height="20" fill="' + d.A + '"/>';
    return s;
  }
  var BC = {
    clean: { label: 'Clean', size: 'bc', front: function (d) {
      var s = '<rect width="900" height="550" fill="#ffffff"/>' + logo(d, 60, 50, 260, 86, { align: 'xMinYMid' });
      s += T(60, 260, d.name, { size: 44, weight: 'bold', fill: d.P, max: 460 }) + T(60, 300, d.designation, { size: 24, fill: d.A, weight: 'bold', max: 460 });
      s += T(60, 334, d.department, { size: 20, fill: '#64748b', max: 460 });
      s += '<rect x="560" y="60" width="3" height="400" fill="' + d.tint + '"/>';
      s += contactRows(contacts(d), 590, 230, 58, { dot: d.P, max: 270, size: 19 });
      s += '<rect y="520" width="900" height="30" fill="' + d.P + '"/><rect y="520" width="260" height="30" fill="' + d.A + '"/>';
      return s;
    }, back: function (d) { return bcBackLogo(d, true); } },

    split: { label: 'Split', size: 'bc', front: function (d) {
      var s = '<rect width="900" height="550" fill="#ffffff"/><rect width="340" height="550" fill="' + d.P + '"/><path d="M340 0L380 0L340 550Z" fill="' + d.A + '"/>';
      s += logo(d, 50, 150, 240, 100, { chip: 18 }) + T(170, 340, d.company, { size: 24, weight: 'bold', fill: '#ffffff', anchor: 'middle', max: 280 });
      s += T(170, 372, (d.company_website || '').replace(/^https?:\/\//, ''), { size: 17, fill: '#ffffff', anchor: 'middle', max: 280, opacity: 0.8 });
      s += T(420, 140, d.name, { size: 42, weight: 'bold', fill: '#0f172a', max: 440 }) + T(420, 180, d.designation, { size: 23, weight: 'bold', fill: d.A, max: 440 });
      s += contactRows(contacts(d), 420, 270, 60, { dot: d.P, max: 400 });
      return s;
    }, back: function (d) { return bcBackLogo(d, false); } },

    gradient: { label: 'Gradient', size: 'bc', front: function (d) {
      var g = 'gb' + (++uid), s = '<defs><linearGradient id="' + g + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="' + d.P + '"/><stop offset="1" stop-color="' + d.A + '"/></linearGradient></defs><rect width="900" height="550" fill="url(#' + g + ')"/>';
      s += '<circle cx="820" cy="60" r="190" fill="#ffffff" opacity="0.07"/><circle cx="60" cy="520" r="140" fill="#ffffff" opacity="0.07"/>';
      s += logo(d, 60, 50, 200, 70, { chip: 14, align: 'xMinYMid' });
      s += T(60, 250, d.name, { size: 46, weight: 'bold', fill: '#ffffff', max: 480 }) + T(60, 292, d.designation, { size: 24, fill: '#ffffff', opacity: 0.9, max: 480 });
      s += contactRows(contacts(d), 520, 250, 58, { dot: '#ffffff', dotText: d.P, fill: '#ffffff', max: 320, size: 19 });
      return s;
    }, back: function (d) { return bcBackLogo(d, false); } },

    mono: { label: 'Monochrome', size: 'bc', front: function (d) {
      var s = '<rect width="900" height="550" fill="#ffffff"/>';
      s += T(450, 200, d.name, { size: 46, weight: 'bold', fill: '#0f172a', anchor: 'middle', max: 760, ls: 1 });
      s += T(450, 244, d.designation, { size: 22, fill: '#475569', anchor: 'middle', max: 760, upper: true, ls: 3 });
      s += '<rect x="400" y="272" width="100" height="3" fill="' + d.P + '"/>';
      var c = contacts(d).filter(function (r) { return r[0] !== 'A'; }).map(function (r) { return r[1]; });
      s += T(450, 330, c.join('   |   '), { size: 19, fill: '#334155', anchor: 'middle', max: 800 });
      s += T(450, 366, d.address, { size: 18, fill: '#64748b', anchor: 'middle', max: 800 });
      s += logo(d, 360, 420, 180, 70, {});
      return s;
    }, back: function (d) {
      var s = '<rect width="900" height="550" fill="#0f172a"/>' + logo(d, 300, 160, 300, 120, { chip: 20 });
      s += T(450, 360, d.company, { size: 28, weight: 'bold', fill: '#ffffff', anchor: 'middle', max: 760, ls: 2, upper: true });
      var q = bcQr(d); if (q) s += qr(q, 760, 410, 110, '#0f172a', '#ffffff');
      return s;
    } },

    ribbon: { label: 'Ribbon', size: 'bc', front: function (d) {
      var s = '<rect width="900" height="550" fill="#ffffff"/><rect width="900" height="34" fill="' + d.A + '"/><rect y="34" width="900" height="8" fill="' + d.P + '"/>';
      s += logo(d, 600, 80, 240, 90, { align: 'xMaxYMid' });
      s += T(60, 150, d.name, { size: 44, weight: 'bold', fill: '#0f172a', max: 500 }) + T(60, 192, d.designation, { size: 24, fill: d.P, weight: 'bold', max: 500 });
      var c = contacts(d);
      s += contactRows(c.slice(0, 2), 60, 330, 56, { dot: d.A, max: 360 }) + contactRows(c.slice(2), 470, 330, 56, { dot: d.A, max: 380 });
      s += '<rect y="506" width="900" height="44" fill="' + d.P + '"/>' + T(450, 536, d.company, { size: 20, weight: 'bold', fill: '#ffffff', anchor: 'middle', max: 800, ls: 1 });
      return s;
    }, back: function (d) { return bcBackLogo(d, true); } },

    portrait: { label: 'With photo', size: 'bc', front: function (d) {
      var s = '<rect width="900" height="550" fill="#ffffff"/><rect width="900" height="550" fill="' + d.tint + '" opacity="0.5"/><rect x="0" y="0" width="12" height="550" fill="' + d.A + '"/>';
      s += photo(d, 70, 150, 230, 230, 'circle', { w: 8, c: d.P });
      s += logo(d, 360, 50, 220, 74, { align: 'xMinYMid' });
      s += T(360, 210, d.name, { size: 42, weight: 'bold', fill: '#0f172a', max: 500 }) + T(360, 250, d.designation, { size: 23, weight: 'bold', fill: d.A, max: 500 });
      s += contactRows(contacts(d), 360, 320, 52, { dot: d.P, max: 470, size: 19 });
      return s;
    }, back: function (d) { return bcBackLogo(d, true); } }
  };
  var TEMPLATES = { id: ID, bc: BC };

  function prep(info, design, opt) {
    var u = info.user || {}, c = info.card || {}, co = info.company || {};
    var P = hex(design.primary, DEF.primary), A = hex(design.accent, DEF.accent);
    var vu = c.valid_until ? new Date(c.valid_until + 'T00:00:00') : null;
    return {
      P: P, A: A, tint: mix(P, '#ffffff', 0.88), opt: opt,
      name: u.name || '', designation: c.designation || u.role_label || '', department: c.department || '', employee_code: c.employee_code || '',
      blood_group: c.blood_group || '', emergency_phone: c.emergency_phone || '', role_label: u.role_label || '',
      phone: c.card_phone || u.phone || co.phone || '', email: c.card_email || u.email || '', whatsapp: c.whatsapp || '',
      website: c.website || co.website || '', address: c.office_address || co.address || '',
      valid_until_label: vu && !isNaN(vu) ? vu.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) : '',
      company: co.name || 'FyndMyTrip', company_legal: co.legal_name || '', company_address: co.address || '', company_phone: co.phone || '', company_email: co.email || '', company_website: co.website || '',
      logo: info._logo || co.logo || null, photo: info.photo || null, verify_url: info.verify_url || ''
    };
  }
  function render(kind, tpl, info, side, design, opt) {
    var T0 = TEMPLATES[kind][tpl] || TEMPLATES[kind][Object.keys(TEMPLATES[kind])[0]];
    var d = prep(info, design || {}, Object.assign({ qr: true, photo: true, blood: true, bcqr: 'vcard' }, opt || {}));
    var sz = side === 'back' && T0.size === 'idl' ? SIZES.idl : SIZES[T0.size];
    var inner = side === 'back' ? (T0.back ? T0.back(d) : '') : T0.front(d);
    var cid = 'cc' + (++uid);
    return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 ' + sz.w + ' ' + sz.h + '" width="' + sz.w + '" height="' + sz.h + '" data-mm="' + (sz.w / 10) + 'x' + (sz.h / 10) + '">' +
      '<clipPath id="' + cid + '"><rect width="' + sz.w + '" height="' + sz.h + '" rx="' + (kind === 'id' ? 32 : 18) + '"/></clipPath><g clip-path="url(#' + cid + ')">' + inner + '</g></svg>';
  }
  function svgSize(svg) { var m = svg.match(/viewBox="0 0 (\d+) (\d+)"/); return { w: +m[1], h: +m[2] }; }
  function toPng(svg) { // 300 dpi
    return new Promise(function (resolve, reject) {
      var sz = svgSize(svg), scale = 300 / 254, img = new Image();
      img.onload = function () {
        var c = document.createElement('canvas'); c.width = Math.round(sz.w * scale); c.height = Math.round(sz.h * scale);
        var g = c.getContext('2d'); g.drawImage(img, 0, 0, c.width, c.height);
        c.toBlob(function (b) { b ? resolve(b) : reject(new Error('Could not make the picture')); }, 'image/png');
      };
      img.onerror = function () { reject(new Error('Could not draw the card')); };
      img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    });
  }
  function save(name, blob) { var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1500); }
  function slug(s) { return String(s || 'card').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'card'; }

  // Print sheet on A4: fronts, then backs mirrored for two-sided printing; crop marks; Save as PDF from the print window.
  function printSheet(kind, cards, title) {
    if (!cards.length) return;
    var w = window.open('', '_blank');
    if (!w) { alert('Please allow pop-ups for this site to print or save a PDF.'); return; }
    var sz = svgSize(cards[0].front), mmW = sz.w / 10, mmH = sz.h / 10, gap = 6;
    var cols = Math.max(1, Math.floor((210 - 16 + gap) / (mmW + gap))), rowsN = Math.max(1, Math.floor((297 - 16 + gap) / (mmH + gap))), per = cols * rowsN;
    var pages = [];
    for (var i = 0; i < cards.length; i += per) {
      var chunk = cards.slice(i, i + per);
      pages.push(grid(chunk.map(function (c) { return c.front; }), false));
      if (chunk.some(function (c) { return c.back; })) pages.push(grid(chunk.map(function (c) { return c.back || ''; }), true));
    }
    function grid(svgs, mirror) {
      var cells = [];
      for (var k = 0; k < per; k++) cells.push('');
      svgs.forEach(function (s, k) { var r = Math.floor(k / cols), c = k % cols; if (mirror) c = cols - 1 - c; cells[r * cols + c] = s; });
      return '<section class="pg"><div class="grid" style="grid-template-columns:repeat(' + cols + ',' + mmW + 'mm);grid-auto-rows:' + mmH + 'mm">' +
        cells.map(function (s) { return '<div class="cell">' + (s ? s.replace(/width="\d+" height="\d+"/, 'width="' + mmW + 'mm" height="' + mmH + 'mm"') + '<i class="m tl"></i><i class="m tr"></i><i class="m bl"></i><i class="m br"></i>' : '') + '</div>'; }).join('') + '</div></section>';
    }
    var html = '<!doctype html><html><head><meta charset="utf-8"><title>' + esc(title) + '</title><style>@page{size:A4;margin:0}html,body{margin:0}body{font-family:Arial,sans-serif}' +
      '.pg{width:210mm;height:297mm;display:flex;align-items:center;justify-content:center;page-break-after:always;overflow:hidden}.grid{display:grid;gap:' + gap + 'mm}' +
      '.cell{position:relative}.cell svg{display:block}.m{position:absolute;width:3mm;height:3mm;border-color:#999;border-style:solid;border-width:0}' +
      '.tl{left:-3.5mm;top:-3.5mm;border-right-width:.2mm;border-bottom-width:.2mm}.tr{right:-3.5mm;top:-3.5mm;border-left-width:.2mm;border-bottom-width:.2mm}.bl{left:-3.5mm;bottom:-3.5mm;border-right-width:.2mm;border-top-width:.2mm}.br{right:-3.5mm;bottom:-3.5mm;border-left-width:.2mm;border-top-width:.2mm}' +
      '.tip{font-size:12px;color:#475569;padding:8px 12px;background:#f1f5f9}@media print{.tip{display:none}}</style></head><body>' +
      '<div class="tip">Print on A4 at 100% (no "fit to page"). For two-sided cards choose "flip on long edge". To save a PDF choose "Save as PDF" as the printer.</div>' +
      pages.join('') + '<script>window.onload=function(){setTimeout(function(){window.print()},400)}<\/script></body></html>';
    w.document.open(); w.document.write(html); w.document.close();
  }

  // ------------------------------------------------------------ the page
  function el(tag, attrs, kids) {
    var e = document.createElement(tag);
    if (attrs) for (var k in attrs) {
      if (k === 'class') e.className = attrs[k]; else if (k === 'text') e.textContent = attrs[k];
      else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), attrs[k]);
      else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) e.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    }
    (kids || []).forEach(function (c) { if (c !== null && c !== undefined && c !== false) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return e;
  }
  function svgNode(svg) { var t = document.createElement('div'); t.className = 'fc-svg'; t.innerHTML = svg; return t; } // svg is built only from escaped text and data: images
  function apiErr(e) { var d = e && e.response && e.response.data; if (d && d.errors) { var k = Object.keys(d.errors)[0]; return d.errors[k][0]; } return (d && d.message) || (e && e.message) || 'Something went wrong'; }
  function css() {
    if (document.getElementById('fmt-cards-css')) return;
    var s = el('style', { id: 'fmt-cards-css' });
    s.textContent = [
      '.fc{font:14px/1.45 Inter,system-ui,sans-serif;color:#0f172a;display:grid;gap:16px}',
      '.fc h1{font-size:24px;font-weight:700;color:#1e1c66;margin:0}.fc .sub{color:#64748b;font-size:13.5px;margin:2px 0 0}',
      '.fc-tabs{display:flex;gap:6px;border-bottom:1px solid #e2e8f0}.fc-tab{border:0;background:none;padding:10px 14px;font-weight:600;color:#475569;cursor:pointer;border-bottom:3px solid transparent}.fc-tab.on{color:#1e1c66;border-bottom-color:#ff234f}',
      '.fc-grid{display:grid;grid-template-columns:minmax(280px,360px) 1fr;gap:16px;align-items:start}@media(max-width:1000px){.fc-grid{grid-template-columns:1fr}}',
      '.fc-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px;display:grid;gap:10px;box-shadow:0 1px 2px rgba(15,23,42,.04)}.fc-card>h3{margin:0;font-size:15px;color:#1e1c66}',
      '.fc-in{border:1px solid #cbd5e1;border-radius:7px;padding:7px 9px;font:13.5px Inter,system-ui,sans-serif;width:100%;box-sizing:border-box;background:#fff}',
      '.fc-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.fc-row>*{flex:1 1 120px}',
      '.fc-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;border:1px solid #cbd5e1;background:#fff;color:#1e1c66;border-radius:8px;padding:7px 12px;font:600 13px Inter,system-ui,sans-serif;cursor:pointer}',
      '.fc-btn:hover{border-color:#1e1c66}.fc-btn.pri{background:#1e1c66;color:#fff;border-color:#1e1c66}.fc-btn.warn{color:#b91c1c;border-color:#fecaca}.fc-btn[disabled]{opacity:.5;cursor:not-allowed}',
      '.fc-people{display:grid;gap:4px;max-height:520px;overflow:auto}.fc-p{display:grid;grid-template-columns:22px 26px 1fr auto;gap:8px;align-items:center;padding:7px 8px;border-radius:8px;cursor:pointer;border:1px solid transparent}',
      '.fc-p:hover{background:#f8fafc}.fc-p.on{border-color:#1e1c66;background:#eef2ff}.fc-p .n{font-weight:600;font-size:13.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.fc-p .r{font-size:12px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.fc-p .s{font-size:12px;color:#94a3b8}',
      '.fc-pill{font-size:11px;font-weight:700;border-radius:99px;padding:2px 8px}.fc-pill.valid{background:#d1fae5;color:#065f46}.fc-pill.expired{background:#fef3c7;color:#92400e}.fc-pill.revoked{background:#fee2e2;color:#991b1b}.fc-pill.none{background:#f1f5f9;color:#475569}',
      '.fc-pager{display:flex;justify-content:space-between;align-items:center;font-size:12.5px;color:#64748b}',
      '.fc-tpls{display:grid;grid-template-columns:repeat(auto-fill,minmax(112px,1fr));gap:10px}.fc-tpl{border:2px solid #e2e8f0;border-radius:10px;padding:6px;cursor:pointer;background:#f8fafc;text-align:center;font-size:12px;font-weight:600;color:#334155}',
      '.fc-tpl.on{border-color:#ff234f;background:#fff1f3}.fc-tpl .fc-svg svg{width:100%;height:auto;max-height:150px;border-radius:6px;box-shadow:0 1px 4px rgba(15,23,42,.15)}',
      '.fc-prev{display:flex;gap:18px;flex-wrap:wrap;justify-content:center;background:repeating-conic-gradient(#f1f5f9 0 25%,#f8fafc 0 50%) 0 0/24px 24px;border-radius:12px;padding:18px}',
      '.fc-prev figure{margin:0;display:grid;gap:6px;justify-items:center;font-size:12px;color:#64748b}.fc-prev .fc-svg svg{height:auto;box-shadow:0 8px 24px rgba(15,23,42,.18);border-radius:14px}',
      '.fc-prev.id .fc-svg svg{width:250px}.fc-prev.idl .fc-svg svg{width:380px}.fc-prev.bc .fc-svg svg{width:400px}',
      '.fc-form{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:8px 10px}.fc-form label{display:grid;gap:3px;font-size:12px;color:#475569;font-weight:600}',
      '.fc-msg{font-size:13px;padding:8px 10px;border-radius:8px}.fc-msg.ok{background:#ecfdf5;color:#065f46}.fc-msg.bad{background:#fef2f2;color:#991b1b}.fc-msg.info{background:#eff6ff;color:#1e3a8a}',
      '.fc-checks{display:flex;gap:14px;flex-wrap:wrap;font-size:13px}.fc-checks label{display:flex;gap:6px;align-items:center}',
      '.fc-sw{display:flex;gap:8px;align-items:center;font-size:13px}.fc-sw input[type=color]{width:40px;height:32px;border:1px solid #cbd5e1;border-radius:6px;padding:2px;background:#fff}',
      '.fc-verify{max-width:440px;margin:40px auto;background:#fff;border-radius:16px;box-shadow:0 10px 30px rgba(15,23,42,.12);padding:28px;text-align:center;font:15px/1.5 Inter,system-ui,sans-serif}',
      '.fc-verify .big{font-size:52px;line-height:1}.fc-verify h2{margin:10px 0 4px;color:#1e1c66}.fc-verify dl{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;text-align:left;margin:18px 0 0}.fc-verify dt{color:#64748b}.fc-verify dd{margin:0;font-weight:600}'
    ].join('');
    document.head.appendChild(s);
  }
  function loadLogo(url) { // same-origin / CORS logos only; anything else falls back to the company name
    return new Promise(function (resolve) {
      if (!url) return resolve(null);
      fetch(url, { credentials: 'omit' }).then(function (r) { if (!r.ok) throw 0; return r.blob(); }).then(function (b) {
        if (!/^image\//.test(b.type) || b.size > 2e6) return resolve(null);
        var fr = new FileReader(); fr.onload = function () { resolve(okImg(fr.result) ? fr.result : null); }; fr.onerror = function () { resolve(null); }; fr.readAsDataURL(b);
      }).catch(function () { resolve(null); });
    });
  }
  function resizePhoto(file) { // centre-crop to 3:4, at most 600 x 800, JPEG
    return new Promise(function (resolve, reject) {
      var img = new Image(), url = URL.createObjectURL(file);
      img.onload = function () {
        var tw = 600, th = 800, sr = img.width / img.height, tr = tw / th, sx = 0, sy = 0, sw = img.width, sh = img.height;
        if (sr > tr) { sw = img.height * tr; sx = (img.width - sw) / 2; } else { sh = img.width / tr; sy = Math.max(0, (img.height - sh) / 3); }
        var c = document.createElement('canvas'); c.width = Math.min(tw, Math.round(sw)); c.height = Math.round(c.width / tr);
        c.getContext('2d').drawImage(img, sx, sy, sw, sh, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        c.toBlob(function (b) { b ? resolve(b) : reject(new Error('Could not read the photo')); }, 'image/jpeg', 0.9);
      };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('This file is not a photo we can read.')); };
      img.src = url;
    });
  }

  function mountPage(root) {
    css();
    var api = window.FMTApi, me = null;
    try { me = window.FMTStore.getState().auth.user; } catch (e) { /* ignore */ }
    var manager = me && ['super_admin', 'staff', 'partner_admin', 'agent'].indexOf(me.role) >= 0;
    var mem = {}; try { mem = JSON.parse(localStorage.getItem('fmt-cards:design') || '{}') || {}; } catch (e) { mem = {}; }
    var st = {
      kind: 'id', q: '', role: '', card: '', per: 25, page: 1, list: null, sel: {}, cur: null, info: null, logo: null,
      tpl: { id: mem.id || 'classic', bc: mem.bc || 'clean' }, design: { primary: mem.primary || '', accent: mem.accent || '' },
      opt: Object.assign({ qr: true, photo: true, blood: true, bcqr: 'vcard' }, mem.opt || {})
    };
    root.innerHTML = '';
    var wrap = el('div', { class: 'fc', 'data-testid': 'fmt-cards' });
    root.appendChild(wrap);
    var tabs = el('div', { class: 'fc-tabs', role: 'tablist' });
    ['id', 'bc'].forEach(function (k) { tabs.appendChild(el('button', { class: 'fc-tab' + (st.kind === k ? ' on' : ''), role: 'tab', type: 'button', 'data-kind': k, 'aria-selected': String(st.kind === k), onclick: function () { st.kind = k; Array.prototype.forEach.call(tabs.children, function (b) { b.classList.toggle('on', b.dataset.kind === k); b.setAttribute('aria-selected', String(b.dataset.kind === k)); }); drawAll(); } }, [k === 'id' ? '🪪 ID cards' : '💼 Business cards'])); });
    wrap.appendChild(el('div', {}, [el('h1', { text: 'ID & business cards' }), el('p', { class: 'sub', text: manager ? 'Pick a person (or several), choose a design and colours, then download a picture or print a sheet / save a PDF. The QR code on an ID card shows anyone who scans it whether the card is still valid.' : 'Fill in your details, choose a design, then download or print your card.' })]));
    wrap.appendChild(tabs);
    var grid = el('div', { class: 'fc-grid' }); wrap.appendChild(grid);
    var left = el('div', { class: 'fc-card' }), right = el('div', { style: 'display:grid;gap:16px' });
    grid.appendChild(left); grid.appendChild(right);

    // People list
    var search = el('input', { class: 'fc-in', type: 'search', placeholder: 'Search name, email or phone', 'aria-label': 'Search people', 'data-testid': 'fc-search' });
    var tm = null; search.addEventListener('input', function () { clearTimeout(tm); tm = setTimeout(function () { st.q = search.value.trim(); st.page = 1; loadList(); }, 350); });
    var roleSel = el('select', { class: 'fc-in', 'aria-label': 'Role', onchange: function (e) { st.role = e.target.value; st.page = 1; loadList(); } },
      [['', 'All roles'], ['staff', 'Staff'], ['partner_admin', 'Partner admin'], ['agent', 'Agent'], ['sub_agent', 'Sub-agent'], ['staff_user', 'Team member'], ['super_admin', 'Super admin']].map(function (o) { return el('option', { value: o[0] }, [o[1]]); }));
    var cardSel = el('select', { class: 'fc-in', 'aria-label': 'Card status', 'data-testid': 'fc-card-filter', onchange: function (e) { st.card = e.target.value; st.page = 1; loadList(); } },
      [['', 'All cards'], ['valid', 'Valid'], ['expired', 'Expired'], ['revoked', 'Revoked'], ['none', 'No details yet']].map(function (o) { return el('option', { value: o[0] }, [o[1]]); }));
    var perSel = el('select', { class: 'fc-in', 'aria-label': 'Per page', onchange: function (e) { st.per = +e.target.value; st.page = 1; loadList(); } }, [25, 50, 100].map(function (n) { return el('option', { value: n }, [n + ' per page']); }));
    var people = el('div', { class: 'fc-people', 'data-testid': 'fc-people' }), pager = el('div', { class: 'fc-pager' }), selInfo = el('div', { class: 'fc-row' });
    left.appendChild(el('h3', { text: manager ? 'People' : 'Your card' }));
    if (manager) { left.appendChild(search); left.appendChild(el('div', { class: 'fc-row' }, [roleSel, cardSel])); }
    left.appendChild(people);
    if (manager) { left.appendChild(pager); left.appendChild(el('div', { class: 'fc-row' }, [perSel])); left.appendChild(selInfo); }

    // Right side
    var tplCard = el('div', { class: 'fc-card' }), prevCard = el('div', { class: 'fc-card' }), formCard = el('div', { class: 'fc-card' }), mbox = el('div');
    right.appendChild(tplCard); right.appendChild(prevCard); right.appendChild(formCard);

    function pill(state) { return el('span', { class: 'fc-pill ' + (state || 'none'), text: state ? state.charAt(0).toUpperCase() + state.slice(1) : 'No details' }); }
    function msg(tone, text) { mbox.innerHTML = ''; if (text) mbox.appendChild(el('div', { class: 'fc-msg ' + tone, role: tone === 'bad' ? 'alert' : 'status', text: text })); }

    function loadList() {
      people.innerHTML = ''; people.appendChild(el('div', { class: 'fc-msg info', text: 'Loading…' }));
      return api.get('/staff-cards', { params: { q: st.q || undefined, role: st.role || undefined, card: st.card || undefined, per_page: st.per, page: st.page } }).then(function (r) {
        st.list = r.data; drawPeople();
        if (!st.cur && st.list.data.length) pick(st.list.data.filter(function (p) { return me && p.id === me.id; })[0] || st.list.data[0]);
      }).catch(function (e) { people.innerHTML = ''; people.appendChild(el('div', { class: 'fc-msg bad', text: apiErr(e) })); });
    }
    function drawPeople() {
      people.innerHTML = '';
      var L = st.list, from = (L.current_page - 1) * L.per_page;
      if (!L.data.length) people.appendChild(el('div', { class: 'fc-msg info', text: 'Nobody matches.' }));
      L.data.forEach(function (p, i) {
        var cb = el('input', { type: 'checkbox', 'aria-label': 'Select ' + p.name, checked: !!st.sel[p.id], onclick: function (e) { e.stopPropagation(); }, onchange: function (e) { if (e.target.checked) st.sel[p.id] = p; else delete st.sel[p.id]; drawSel(); } });
        people.appendChild(el('div', { class: 'fc-p' + (st.cur && st.cur.id === p.id ? ' on' : ''), 'data-id': p.id, tabindex: '0', role: 'button', onclick: function () { pick(p); }, onkeydown: function (e) { if (e.key === 'Enter') pick(p); } }, [
          manager ? cb : el('span'), el('span', { class: 's', text: String(from + i + 1) }),
          el('div', { style: 'min-width:0' }, [el('div', { class: 'n', text: p.name }), el('div', { class: 'r', text: [(p.card && p.card.designation) || roleName(p.role), p.tenant && p.tenant.name].filter(Boolean).join(' · ') })]),
          pill(p.card && p.card.state)]));
      });
      pager.innerHTML = '';
      pager.appendChild(el('span', { text: L.total ? (from + 1) + '–' + (from + L.data.length) + ' of ' + L.total : '0 people' }));
      pager.appendChild(el('span', { style: 'display:flex;gap:6px' }, [
        el('button', { class: 'fc-btn', type: 'button', disabled: L.current_page <= 1, onclick: function () { st.page--; loadList(); } }, ['‹ Prev']),
        el('button', { class: 'fc-btn', type: 'button', disabled: L.current_page >= L.last_page, onclick: function () { st.page++; loadList(); } }, ['Next ›'])]));
      drawSel();
    }
    function drawSel() {
      if (!manager) return;
      var n = Object.keys(st.sel).length;
      selInfo.innerHTML = '';
      selInfo.appendChild(el('button', { class: 'fc-btn', type: 'button', onclick: function () { st.list.data.forEach(function (p) { st.sel[p.id] = p; }); drawPeople(); } }, ['Select page']));
      if (n) selInfo.appendChild(el('button', { class: 'fc-btn', type: 'button', onclick: function () { st.sel = {}; drawPeople(); } }, ['Clear (' + n + ')']));
      selInfo.appendChild(el('button', { class: 'fc-btn pri', type: 'button', 'data-testid': 'fc-print-selected', disabled: !n, onclick: printSelected }, ['🖨 Print / PDF ' + (n ? n + ' selected' : 'selected')]));
    }
    function roleName(r) { return { super_admin: 'Administrator', staff: 'Staff', partner_admin: 'Partner', agent: 'Travel Agent', sub_agent: 'Sub Agent', staff_user: 'Team Member' }[r] || r; }

    function pick(p) {
      st.cur = p; msg('', '');
      Array.prototype.forEach.call(people.querySelectorAll('.fc-p'), function (x) { x.classList.toggle('on', +x.dataset.id === p.id); });
      api.get('/staff-cards/render', { params: { ids: String(p.id) } }).then(function (r) {
        st.info = r.data.data[0];
        var dz = st.info.card.design || {};
        if (dz.id_template && TEMPLATES.id[dz.id_template]) st.tpl.id = dz.id_template;
        if (dz.bc_template && TEMPLATES.bc[dz.bc_template]) st.tpl.bc = dz.bc_template;
        if (dz.primary) st.design.primary = dz.primary; if (dz.accent) st.design.accent = dz.accent;
        var co = st.info.company || {};
        return (co.logo ? Promise.resolve(co.logo) : loadLogo(co.logo_url || '/logo.png').then(function (l) { return l || loadLogo('/logo.png'); })).then(function (l) { st.info._logo = l; drawAll(); });
      }).catch(function (e) { msg('bad', apiErr(e)); });
    }
    function design() { return { primary: st.design.primary || DEF.primary, accent: st.design.accent || DEF.accent }; }
    function remember() { try { localStorage.setItem('fmt-cards:design', JSON.stringify({ id: st.tpl.id, bc: st.tpl.bc, primary: st.design.primary, accent: st.design.accent, opt: st.opt })); } catch (e) { /* ignore */ } }

    function drawAll() { drawTemplates(); drawPreview(); drawForm(); }
    function drawTemplates() {
      tplCard.innerHTML = '';
      if (!st.info) return;
      var gallery = el('div', { class: 'fc-tpls', 'data-testid': 'fc-templates' });
      Object.keys(TEMPLATES[st.kind]).forEach(function (k) {
        gallery.appendChild(el('div', { class: 'fc-tpl' + (st.tpl[st.kind] === k ? ' on' : ''), role: 'button', tabindex: '0', 'data-tpl': k, 'aria-pressed': String(st.tpl[st.kind] === k), onclick: function () { st.tpl[st.kind] = k; remember(); drawTemplates(); drawPreview(); }, onkeydown: function (e) { if (e.key === 'Enter') this.click(); } },
          [svgNode(render(st.kind, k, st.info, 'front', design(), st.opt)), el('div', { text: TEMPLATES[st.kind][k].label })]));
      });
      var color = function (key, label) {
        return el('label', { class: 'fc-sw' }, [el('input', { type: 'color', value: design()[key], 'aria-label': label, oninput: function (e) { st.design[key] = e.target.value; remember(); drawPreview(); clearTimeout(color.t); color.t = setTimeout(drawTemplates, 300); } }), label]);
      };
      var chk = function (key, label) { return el('label', {}, [el('input', { type: 'checkbox', checked: !!st.opt[key], onchange: function (e) { st.opt[key] = e.target.checked; remember(); drawAll(); } }), label]); };
      tplCard.appendChild(el('h3', { text: 'Choose a design (' + Object.keys(TEMPLATES[st.kind]).length + ')' }));
      tplCard.appendChild(gallery);
      tplCard.appendChild(el('div', { class: 'fc-row', style: 'flex-wrap:wrap' }, [color('primary', 'Main colour'), color('accent', 'Second colour'),
        el('button', { class: 'fc-btn', type: 'button', style: 'flex:0 0 auto', onclick: function () { st.design = { primary: '', accent: '' }; remember(); drawAll(); } }, ['Brand colours'])]));
      tplCard.appendChild(el('div', { class: 'fc-checks' }, st.kind === 'id' ? [chk('photo', 'Photo'), chk('qr', 'QR check code'), chk('blood', 'Blood group')] : [chk('photo', 'Photo (design "With photo")'),
        el('label', {}, ['QR on back ', el('select', { class: 'fc-in', style: 'width:auto', onchange: function (e) { st.opt.bcqr = e.target.value; remember(); drawAll(); } }, [['vcard', 'Save my contact'], ['website', 'Website'], ['none', 'None']].map(function (o) { return el('option', { value: o[0], selected: st.opt.bcqr === o[0] }, [o[1]]); }))])]));
    }
    function sides() { var t = st.tpl[st.kind]; return { front: render(st.kind, t, st.info, 'front', design(), st.opt), back: render(st.kind, t, st.info, 'back', design(), st.opt) }; }
    function drawPreview() {
      prevCard.innerHTML = '';
      if (!st.info) { prevCard.appendChild(el('div', { class: 'fc-msg info', text: 'Pick a person to see their card.' })); return; }
      var s = sides(), sizeCls = TEMPLATES[st.kind][st.tpl[st.kind]].size;
      var state = st.info.card.state;
      prevCard.appendChild(el('div', { class: 'fc-row', style: 'justify-content:space-between' }, [el('h3', { style: 'flex:1 1 auto;margin:0;font-size:15px;color:#1e1c66', text: 'Preview · ' + st.info.user.name }), state !== 'valid' ? pill(state) : null]));
      if (state === 'revoked') prevCard.appendChild(el('div', { class: 'fc-msg bad', text: 'This card is revoked: scanning its QR code says it is no longer valid.' }));
      if (state === 'expired') prevCard.appendChild(el('div', { class: 'fc-msg bad', text: 'This card has expired. Change "Valid until" below to renew it.' }));
      prevCard.appendChild(el('div', { class: 'fc-prev ' + sizeCls, 'data-testid': 'fc-preview' }, [el('figure', {}, [svgNode(s.front), el('figcaption', { text: 'Front' })]), el('figure', {}, [svgNode(s.back), el('figcaption', { text: 'Back' })])]));
      var fname = slug(st.info.user.name) + '-' + (st.kind === 'id' ? 'id-card' : 'business-card');
      var actions = el('div', { class: 'fc-row' }, [
        el('button', { class: 'fc-btn', type: 'button', 'data-testid': 'fc-png-front', onclick: function () { toPng(s.front).then(function (b) { save(fname + '-front.png', b); }).catch(function (e) { msg('bad', e.message); }); } }, ['⬇ Front (PNG)']),
        el('button', { class: 'fc-btn', type: 'button', onclick: function () { toPng(s.back).then(function (b) { save(fname + '-back.png', b); }).catch(function (e) { msg('bad', e.message); }); } }, ['⬇ Back (PNG)']),
        el('button', { class: 'fc-btn', type: 'button', onclick: function () { save(fname + '.svg', new Blob([s.front], { type: 'image/svg+xml' })); } }, ['⬇ Front (SVG, for printers)']),
        el('button', { class: 'fc-btn pri', type: 'button', 'data-testid': 'fc-print', onclick: function () { printSheet(st.kind, [s], fname); } }, ['🖨 Print / Save PDF'])]);
      if (st.kind === 'bc') actions.appendChild(el('button', { class: 'fc-btn', type: 'button', onclick: function () { save(slug(st.info.user.name) + '.vcf', new Blob([vcard(prep(st.info, design(), st.opt))], { type: 'text/vcard' })); } }, ['⬇ Contact (.vcf)']));
      prevCard.appendChild(actions);
      prevCard.appendChild(mbox);
    }
    function drawForm() {
      formCard.innerHTML = '';
      if (!st.info) return;
      var c = st.info.card, u = st.info.user, f = {};
      var field = function (key, label, o) {
        o = o || {};
        var inp = o.options ? el('select', { class: 'fc-in' }, [el('option', { value: '' }, ['—'])].concat(o.options.map(function (x) { return el('option', { value: x, selected: c[key] === x }, [x]); })))
          : el('input', { class: 'fc-in', type: o.type || 'text', value: c[key] || '', placeholder: o.ph || '', maxlength: o.max || 191 });
        f[key] = inp; return el('label', {}, [label, inp]);
      };
      formCard.appendChild(el('h3', { text: 'Details on the card' }));
      formCard.appendChild(el('div', { class: 'fc-note', style: 'font-size:12.5px;color:#64748b', text: 'Name: ' + u.name + ' · Email: ' + (u.email || '-') + '. Name and login email are changed in the user\'s profile; the card can show a different phone or email below.' }));
      formCard.appendChild(el('div', { class: 'fc-form', 'data-testid': 'fc-form' }, [
        field('designation', 'Designation', { ph: u.role_label, max: 100 }), field('department', 'Department', { max: 100 }), field('employee_code', 'Employee / agent ID', { max: 40 }),
        field('blood_group', 'Blood group', { options: ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] }), field('emergency_phone', 'Emergency phone', { type: 'tel', max: 30 }),
        field('card_phone', 'Phone on card', { type: 'tel', ph: u.phone || '', max: 30 }), field('card_email', 'Email on card', { type: 'email', ph: u.email || '' }), field('whatsapp', 'WhatsApp', { type: 'tel', max: 30 }),
        field('website', 'Website', { ph: (st.info.company && st.info.company.website) || 'https://' }), field('linkedin', 'LinkedIn'),
        field('office_address', 'Office address', { ph: (st.info.company && st.info.company.address) || '', max: 300 }),
        field('joined_on', 'Joined on', { type: 'date' }), field('valid_until', 'Valid until', { type: 'date' })]));
      var photoIn = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp', hidden: true, 'data-testid': 'fc-photo-input', onchange: function (e) {
        var file = e.target.files[0]; e.target.value = ''; if (!file) return;
        msg('info', 'Uploading the photo…');
        resizePhoto(file).then(function (b) { var fd = new FormData(); fd.append('photo', b, 'photo.jpg'); return api.post('/staff-cards/' + u.id + '/photo', fd); })
          .then(function (r) { r.data.data._logo = st.info._logo; st.info = r.data.data; drawAll(); msg('ok', 'Photo saved.'); refreshRow(); }).catch(function (er) { msg('bad', apiErr(er)); });
      } });
      var buttons = el('div', { class: 'fc-row' }, [
        el('button', { class: 'fc-btn pri', type: 'button', 'data-testid': 'fc-save', onclick: function () {
          var body = { design: { id_template: st.tpl.id, bc_template: st.tpl.bc } };
          if (st.design.primary) body.design.primary = st.design.primary; if (st.design.accent) body.design.accent = st.design.accent;
          Object.keys(f).forEach(function (k) { body[k] = f[k].value.trim() || null; });
          api.put('/staff-cards/' + u.id, body).then(function (r) { r.data.data._logo = st.info._logo; st.info = r.data.data; drawAll(); msg('ok', 'Saved.'); refreshRow(); }).catch(function (e) { msg('bad', apiErr(e)); });
        } }, ['Save details']),
        el('button', { class: 'fc-btn', type: 'button', onclick: function () { photoIn.click(); } }, [c.has_photo ? '📷 Change photo' : '📷 Add photo']), photoIn,
        c.has_photo ? el('button', { class: 'fc-btn', type: 'button', onclick: function () { api.delete('/staff-cards/' + u.id + '/photo').then(function (r) { r.data.data._logo = st.info._logo; st.info = r.data.data; drawAll(); refreshRow(); }).catch(function (e) { msg('bad', apiErr(e)); }); } }, ['Remove photo']) : null]);
      formCard.appendChild(buttons);
      if (manager && me && u.id !== me.id) {
        var act = function (a, label, confirmText, cls) { return el('button', { class: 'fc-btn ' + (cls || ''), type: 'button', onclick: function () { if (confirmText && !window.confirm(confirmText)) return; api.post('/staff-cards/' + u.id + '/' + a).then(function (r) { r.data.data._logo = st.info._logo; st.info = r.data.data; drawAll(); msg('ok', 'Done.'); refreshRow(); }).catch(function (e) { msg('bad', apiErr(e)); }); } }, [label]); };
        formCard.appendChild(el('div', { class: 'fc-row' }, [
          c.is_revoked ? act('reinstate', 'Reinstate card') : act('revoke', 'Revoke card', 'Revoke this card? Scanning its QR code will say it is no longer valid.', 'warn'),
          act('new-qr', 'New QR code', 'Make a new QR code? Cards already printed will stop checking as valid.')]));
      }
    }
    function refreshRow() { if (manager) loadList(); }
    function printSelected() {
      var ids = Object.keys(st.sel);
      if (!ids.length) return;
      if (ids.length > 100) return msg('bad', 'Print at most 100 cards at a time.');
      msg('info', 'Preparing ' + ids.length + ' cards…');
      api.get('/staff-cards/render', { params: { ids: ids.join(',') } }).then(function (r) {
        var logos = {};
        return Promise.all(r.data.data.map(function (info) {
          var co = info.company || {}, key = co.logo_url || '/logo.png';
          if (co.logo) { info._logo = co.logo; return null; }
          logos[key] = logos[key] || loadLogo(key).then(function (l) { return l || loadLogo('/logo.png'); });
          return logos[key].then(function (l) { info._logo = l; });
        })).then(function () {
          var t = st.tpl[st.kind], cards = r.data.data.map(function (info) { return { front: render(st.kind, t, info, 'front', design(), st.opt), back: render(st.kind, t, info, 'back', design(), st.opt) }; });
          printSheet(st.kind, cards, (st.kind === 'id' ? 'ID cards' : 'Business cards') + ' (' + cards.length + ')');
          msg('ok', cards.length + ' cards sent to the print window (design "' + TEMPLATES[st.kind][t].label + '").');
        });
      }).catch(function (e) { msg('bad', apiErr(e)); });
    }
    drawAll();
    loadList();
  }

  function mountVerify(root, token) {
    css();
    root.innerHTML = '';
    var box = el('div', { class: 'fc-verify', 'data-testid': 'fc-verify' }, [el('div', { text: 'Checking the card…' })]);
    root.appendChild(box);
    var api = window.FMTApi;
    if (!api || !/^[A-Za-z0-9]{20,64}$/.test(token || '')) { show(null); return; }
    api.get('/staff-cards/verify/' + token).then(function (r) { show(r.data.data); }).catch(function () { show(null); });
    function show(d) {
      box.innerHTML = '';
      if (!d) { box.appendChild(el('div', { class: 'big', text: '⚠️' })); box.appendChild(el('h2', { text: 'Card not recognised' })); box.appendChild(el('p', { text: 'We could not find this card. It may be fake, or a new QR code was issued. Please contact the company.' })); return; }
      var ok = d.state === 'valid';
      box.appendChild(el('div', { class: 'big', text: ok ? '✅' : '⛔' }));
      box.appendChild(el('h2', { text: ok ? 'Valid card' : d.state === 'expired' ? 'This card has expired' : 'This card is no longer valid' }));
      box.appendChild(el('dl', {}, [el('dt', { text: 'Name' }), el('dd', { text: d.name }), el('dt', { text: 'Role' }), el('dd', { text: d.designation || '-' }),
        d.employee_code ? el('dt', { text: 'ID No' }) : null, d.employee_code ? el('dd', { text: d.employee_code }) : null,
        el('dt', { text: 'Company' }), el('dd', { text: d.company || '-' }), d.valid_until ? el('dt', { text: 'Valid until' }) : null, d.valid_until ? el('dd', { text: d.valid_until }) : null,
        el('dt', { text: 'Checked' }), el('dd', { text: new Date(d.checked_at).toLocaleString('en-IN') })]));
    }
  }

  window.FMTCards = { mountPage: mountPage, mountVerify: mountVerify, render: render, vcard: function (info, opt) { return vcard(prep(info, {}, Object.assign({ qr: true, photo: true, blood: true }, opt || {}))); }, templates: { id: Object.keys(ID), bc: Object.keys(BC) }, toPng: toPng, printSheet: printSheet };
})();
