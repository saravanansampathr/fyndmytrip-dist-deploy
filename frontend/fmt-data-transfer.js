/*
 * FyndMyTrip portal: Import / Export on every list page.
 * Copied to frontend/fmt-data-transfer.js by tools/data-transfer/patch_data_transfer.py.
 *
 * How it finds the data: the portal bundle exposes its API client as
 * window.FMTApi and records every list the page loads (window.FMTDtLists, a
 * GET whose answer has a data array). Export asks the same endpoint again
 * with the page's own filters, page after page, so it reaches every record
 * the signed-in user may see, and nothing more: the server's own access rules
 * decide, exactly as on screen.
 *
 * Export: CSV, Excel (.xlsx) or PDF (print), the visible table or all records,
 * columns to pick, optional date range and status, S.No and totals.
 * Import: only on pages listed in IMPORTS. Template (Excel or CSV), upload
 * CSV or .xlsx, check every row before anything is saved, then each row is
 * sent to the page's normal "add" (or "edit" when the row has an id) call, so
 * the server checks it exactly like the form. Results can be downloaded.
 */
(function () {
  'use strict';
  if (window.FMTDataTransfer) return;

  // ---------------------------------------------------------------- helpers
  var MODULES = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'insurance', 'visa', 'cruise', 'activity'];
  var PUBLIC = /^\/(|login|register|agent-signup|forgot-password|reset-password|flights|hotels|buses|cabs|cruises|activities|insurance|visa|packages|holidays|partners|about-us|contact-us|privacy-policy|terms-and-conditions|terms-of-use|refund-policy|cancellation-policy|cookie-policy|grievance-redressal|disclaimer|store|quote|verify-card|theme-preview|manage-trip)(\/.*)?$/;
  var SECRET = /(^|[._])(password|password_hash|token|secret|api_key|remember_token|two_factor|otp|verify_token|cvv|card_number)([._]|$)/i;
  var MONEY = /(amount|total|price|fare|fee|commission|markup|balance|tax|gst|tds|tcs|paid|refund|net|gross|cost|value|payable|credit|debit|cashback|discount|earning|revenue|profit|margin)/i;

  function el(tag, attrs, kids) {
    var e = document.createElement(tag);
    if (attrs) for (var k in attrs) {
      if (k === 'class') e.className = attrs[k];
      else if (k === 'text') e.textContent = attrs[k];
      else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), attrs[k]);
      else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) e.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    }
    (kids || []).forEach(function (c) { if (c !== null && c !== undefined && c !== false) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return e;
  }
  function human(k) {
    var s = String(k).replace(/\./g, ' ').replace(/_/g, ' ').replace(/\s+/g, ' ').trim();
    s = s.replace(/\bid\b/gi, 'ID').replace(/\bgst\b/gi, 'GST').replace(/\bpnr\b/gi, 'PNR').replace(/\burl\b/gi, 'URL').replace(/\btds\b/gi, 'TDS');
    return s.charAt(0).toUpperCase() + s.slice(1);
  }
  function apiErr(e) {
    var d = e && e.response && e.response.data;
    if (d && d.errors) { var k = Object.keys(d.errors)[0]; if (k) return (d.errors[k] || [])[0] || d.message; }
    if (d && d.message) return d.message;
    if (e && e.response && e.response.status) return 'Error ' + e.response.status;
    return (e && e.message) || 'Something went wrong';
  }
  function user() { try { return window.FMTStore.getState().auth.user || null; } catch (e) { return null; } }
  function today() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function slug(s) { return String(s || 'export').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'export'; }
  function download(name, blob) {
    var a = el('a', { href: URL.createObjectURL(blob), download: name });
    document.body.appendChild(a); a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1500);
  }
  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
  function pageTitle() {
    var h = mainH1();
    return (h && h.textContent.trim()) || document.title.split('|')[0].trim() || 'Export';
  }
  function mainH1() {
    var hs = document.querySelectorAll('main h1, h1');
    for (var i = 0; i < hs.length; i++) if (!hs[i].closest('header,nav,.fmt-dt-modal') && hs[i].offsetParent !== null) return hs[i];
    return null;
  }

  // ------------------------------------------------------------- flatten
  function flatten(row, prefix, out, depth) {
    out = out || {}; prefix = prefix || ''; depth = depth || 0;
    Object.keys(row || {}).forEach(function (k) {
      var key = prefix ? prefix + '.' + k : k, v = row[k];
      if (SECRET.test(key)) return;
      if (v === null || v === undefined) { out[key] = ''; return; }
      if (Array.isArray(v)) {
        if (v.every(function (x) { return x === null || typeof x !== 'object'; })) out[key] = v.join('; ');
        else out[key] = v.map(function (x) { return x && (x.name || x.title || x.label || x.code || x.full_name || ((x.first_name || '') + ' ' + (x.last_name || '')).trim() || x.id); }).filter(Boolean).join('; ') || String(v.length);
        return;
      }
      if (typeof v === 'object') {
        if (depth >= 2) { out[key] = JSON.stringify(v).slice(0, 300); return; }
        flatten(v, key, out, depth + 1); return;
      }
      out[key] = v;
    });
    return out;
  }
  function columnsOf(rows) {
    var seen = {}, cols = [];
    rows.slice(0, 500).forEach(function (r) { Object.keys(r).forEach(function (k) { if (!seen[k]) { seen[k] = 1; cols.push(k); } }); });
    return cols;
  }
  function isNum(v) { return typeof v === 'number' || (typeof v === 'string' && /^-?\d+(\.\d+)?$/.test(v.trim()) && v.trim().length < 16); }

  // ------------------------------------------------------------- CSV
  function csvCell(v) {
    var s = v === null || v === undefined ? '' : String(v);
    // Spreadsheet formula injection: text starting with = + - @ is shown as text.
    if (/^[=+\-@\t\r]/.test(s) && !isNum(s)) s = "'" + s;
    return /[",\r\n;]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
  }
  function toCsv(rows) { return '﻿' + rows.map(function (r) { return r.map(csvCell).join(','); }).join('\r\n'); }
  function parseCsv(text) {
    text = text.replace(/^﻿/, '');
    var first = text.split(/\r?\n/)[0] || '';
    var delim = [',', ';', '\t'].sort(function (a, b) { return first.split(b).length - first.split(a).length; })[0];
    var rows = [], row = [], cell = '', q = false;
    for (var i = 0; i < text.length; i++) {
      var c = text[i];
      if (q) {
        if (c === '"') { if (text[i + 1] === '"') { cell += '"'; i++; } else q = false; }
        else cell += c;
      } else if (c === '"') q = true;
      else if (c === delim) { row.push(cell); cell = ''; }
      else if (c === '\n' || c === '\r') { if (c === '\r' && text[i + 1] === '\n') i++; row.push(cell); rows.push(row); row = []; cell = ''; }
      else cell += c;
    }
    if (cell !== '' || row.length) { row.push(cell); rows.push(row); }
    return rows.filter(function (r) { return r.some(function (c) { return String(c).trim() !== ''; }); });
  }

  // ------------------------------------------------------------- ZIP + XLSX
  var CRC = (function () { var t = [], c; for (var n = 0; n < 256; n++) { c = n; for (var k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
  function crc32(u8) { var c = 0xFFFFFFFF; for (var i = 0; i < u8.length; i++) c = CRC[(c ^ u8[i]) & 0xFF] ^ (c >>> 8); return (c ^ 0xFFFFFFFF) >>> 0; }
  function zipStore(files) { // [{name, data:string}] -> Uint8Array (no compression)
    var enc = new TextEncoder(), parts = [], central = [], off = 0;
    files.forEach(function (f) {
      var name = enc.encode(f.name), data = enc.encode(f.data), crc = crc32(data);
      var h = new DataView(new ArrayBuffer(30));
      h.setUint32(0, 0x04034b50, true); h.setUint16(4, 20, true); h.setUint16(6, 0x0800, true); h.setUint16(8, 0, true);
      h.setUint32(14, crc, true); h.setUint32(18, data.length, true); h.setUint32(22, data.length, true); h.setUint16(26, name.length, true);
      parts.push(new Uint8Array(h.buffer), name, data);
      var c = new DataView(new ArrayBuffer(46));
      c.setUint32(0, 0x02014b50, true); c.setUint16(4, 20, true); c.setUint16(6, 20, true); c.setUint16(8, 0x0800, true);
      c.setUint32(16, crc, true); c.setUint32(20, data.length, true); c.setUint32(24, data.length, true); c.setUint16(28, name.length, true); c.setUint32(42, off, true);
      central.push(new Uint8Array(c.buffer), name);
      off += 30 + name.length + data.length;
    });
    var csize = central.reduce(function (s, p) { return s + p.length; }, 0);
    var e = new DataView(new ArrayBuffer(22));
    e.setUint32(0, 0x06054b50, true); e.setUint16(8, files.length, true); e.setUint16(10, files.length, true); e.setUint32(12, csize, true); e.setUint32(16, off, true);
    var all = parts.concat(central, [new Uint8Array(e.buffer)]), total = all.reduce(function (s, p) { return s + p.length; }, 0), out = new Uint8Array(total), p = 0;
    all.forEach(function (a) { out.set(a, p); p += a.length; });
    return out;
  }
  function xesc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }).replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, ''); }
  function colName(i) { var s = ''; i++; while (i > 0) { var m = (i - 1) % 26; s = String.fromCharCode(65 + m) + s; i = Math.floor((i - 1) / 26); } return s; }
  function sheetXml(rows, opts) {
    opts = opts || {};
    var widths = [];
    rows.slice(0, 200).forEach(function (r) { r.forEach(function (v, i) { widths[i] = Math.min(60, Math.max(widths[i] || 8, String(v === null || v === undefined ? '' : v).length + 2)); }); });
    var x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    x += '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
    if (widths.length) x += '<cols>' + widths.map(function (w, i) { return '<col min="' + (i + 1) + '" max="' + (i + 1) + '" width="' + w + '" customWidth="1"/>'; }).join('') + '</cols>';
    x += '<sheetData>';
    rows.forEach(function (r, ri) {
      var bold = ri === 0 || (opts.boldLast && ri === rows.length - 1);
      x += '<row r="' + (ri + 1) + '">';
      r.forEach(function (v, ci) {
        var ref = colName(ci) + (ri + 1), st = bold ? ' s="1"' : '';
        if (v === null || v === undefined || v === '') return;
        if (typeof v === 'number' && isFinite(v)) x += '<c r="' + ref + '"' + st + '><v>' + v + '</v></c>';
        else x += '<c r="' + ref + '" t="inlineStr"' + st + '><is><t xml:space="preserve">' + xesc(v) + '</t></is></c>';
      });
      x += '</row>';
    });
    return x + '</sheetData></worksheet>';
  }
  function xlsx(sheets) { // [{name, rows, boldLast}]
    var n = sheets.length, files = [];
    files.push({ name: '[Content_Types].xml', data: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' + sheets.map(function (s, i) { return '<Override PartName="/xl/worksheets/sheet' + (i + 1) + '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'; }).join('') + '</Types>' });
    files.push({ name: '_rels/.rels', data: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' });
    files.push({ name: 'xl/workbook.xml', data: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' + sheets.map(function (s, i) { return '<sheet name="' + xesc(String(s.name).replace(/[\\\/\?\*\[\]:]/g, ' ').slice(0, 31)) + '" sheetId="' + (i + 1) + '" r:id="rId' + (i + 1) + '"/>'; }).join('') + '</sheets></workbook>' });
    files.push({ name: 'xl/_rels/workbook.xml.rels', data: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' + sheets.map(function (s, i) { return '<Relationship Id="rId' + (i + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' + (i + 1) + '.xml"/>'; }).join('') + '<Relationship Id="rId' + (n + 1) + '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>' });
    files.push({ name: 'xl/styles.xml', data: '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF8"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs></styleSheet>' });
    sheets.forEach(function (s, i) { files.push({ name: 'xl/worksheets/sheet' + (i + 1) + '.xml', data: sheetXml(s.rows, s) }); });
    return new Blob([zipStore(files)], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
  }
  // Reading .xlsx: unzip (stored or deflated entries) then read the first sheet.
  function unzip(buf) {
    var u8 = new Uint8Array(buf), dv = new DataView(buf), eocd = -1;
    for (var i = u8.length - 22; i >= Math.max(0, u8.length - 66000); i--) if (dv.getUint32(i, true) === 0x06054b50) { eocd = i; break; }
    if (eocd < 0) return Promise.reject(new Error('This is not an Excel (.xlsx) file.'));
    var count = dv.getUint16(eocd + 10, true), p = dv.getUint32(eocd + 16, true), dec = new TextDecoder(), jobs = [];
    for (var n = 0; n < count; n++) {
      if (dv.getUint32(p, true) !== 0x02014b50) break;
      var method = dv.getUint16(p + 10, true), csize = dv.getUint32(p + 20, true), nlen = dv.getUint16(p + 28, true), xlen = dv.getUint16(p + 30, true), clen = dv.getUint16(p + 32, true), loff = dv.getUint32(p + 42, true);
      var name = dec.decode(u8.subarray(p + 46, p + 46 + nlen));
      var start = loff + 30 + dv.getUint16(loff + 26, true) + dv.getUint16(loff + 28, true);
      jobs.push({ name: name, method: method, data: u8.subarray(start, start + csize) });
      p += 46 + nlen + xlen + clen;
    }
    var out = {};
    return Promise.all(jobs.filter(function (j) { return /\.(xml|rels)$/.test(j.name); }).map(function (j) {
      if (j.method === 0) { out[j.name] = dec.decode(j.data); return null; }
      if (j.method !== 8 || typeof DecompressionStream === 'undefined') return Promise.reject(new Error('Please save the file as CSV and upload that.'));
      return new Response(new Blob([j.data]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).text().then(function (t) { out[j.name] = t; });
    })).then(function () { return out; });
  }
  function readXlsx(buf) {
    return unzip(buf).then(function (files) {
      var P = new DOMParser(), doc = function (n) { return files[n] ? P.parseFromString(files[n], 'application/xml') : null; };
      var shared = [], ss = doc('xl/sharedStrings.xml');
      if (ss) Array.prototype.forEach.call(ss.getElementsByTagName('si'), function (si) { shared.push(Array.prototype.map.call(si.getElementsByTagName('t'), function (t) { return t.textContent; }).join('')); });
      var path = 'xl/worksheets/sheet1.xml', wb = doc('xl/workbook.xml'), rels = doc('xl/_rels/workbook.xml.rels');
      if (wb && rels) {
        var s1 = wb.getElementsByTagName('sheet')[0], rid = s1 && (s1.getAttribute('r:id') || s1.getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id'));
        Array.prototype.forEach.call(rels.getElementsByTagName('Relationship'), function (r) { if (r.getAttribute('Id') === rid) { var t = r.getAttribute('Target'); path = t.charAt(0) === '/' ? t.slice(1) : 'xl/' + t.replace(/^\.\//, ''); } });
      }
      var sh = doc(path);
      if (!sh) throw new Error('The workbook has no sheet we can read.');
      var rows = [];
      Array.prototype.forEach.call(sh.getElementsByTagName('row'), function (r) {
        var ri = parseInt(r.getAttribute('r'), 10) - 1, row = [];
        Array.prototype.forEach.call(r.getElementsByTagName('c'), function (c) {
          var ref = c.getAttribute('r') || '', letters = ref.replace(/\d+/g, ''), ci = 0;
          for (var i = 0; i < letters.length; i++) ci = ci * 26 + (letters.charCodeAt(i) - 64);
          ci -= 1; if (ci < 0) ci = row.length;
          var t = c.getAttribute('t'), v = c.getElementsByTagName('v')[0], val = '';
          if (t === 's') val = shared[parseInt(v && v.textContent, 10)] || '';
          else if (t === 'inlineStr') val = Array.prototype.map.call(c.getElementsByTagName('t'), function (x) { return x.textContent; }).join('');
          else if (t === 'b') val = v && v.textContent === '1' ? 'yes' : 'no';
          else val = v ? v.textContent : '';
          row[ci] = val;
        });
        for (var k = 0; k < row.length; k++) if (row[k] === undefined) row[k] = '';
        rows[isNaN(ri) ? rows.length : ri] = row;
      });
      return rows.filter(function (r) { return r && r.some(function (c) { return String(c).trim() !== ''; }); });
    });
  }

  // ------------------------------------------------------------- styles
  function css() {
    if (document.getElementById('fmt-dt-css')) return;
    var s = el('style', { id: 'fmt-dt-css' });
    s.textContent = [
      '.fmt-dt-bar{display:flex;flex-wrap:wrap;gap:8px;margin:6px 0 10px;align-items:center}',
      '.fmt-dt-btn{display:inline-flex;align-items:center;gap:6px;border:1px solid #cbd5e1;background:#fff;color:#1e1c66;border-radius:8px;padding:6px 12px;font:600 13px/1.2 Inter,system-ui,sans-serif;cursor:pointer;box-shadow:0 1px 2px rgba(15,23,42,.06)}',
      '.fmt-dt-btn:hover{border-color:#1e1c66;background:#f8fafc}.fmt-dt-btn.pri{background:#1e1c66;color:#fff;border-color:#1e1c66}.fmt-dt-btn.pri:hover{background:#2b2890}',
      '.fmt-dt-btn[disabled]{opacity:.5;cursor:not-allowed}',
      '.fmt-dt-back{position:fixed;inset:0;background:rgba(15,23,42,.45);z-index:9990;display:flex;align-items:flex-start;justify-content:center;overflow:auto;padding:4vh 12px}',
      '.fmt-dt-modal{background:#fff;border-radius:14px;max-width:880px;width:100%;box-shadow:0 20px 50px rgba(15,23,42,.3);font:14px/1.45 Inter,system-ui,sans-serif;color:#0f172a}',
      '.fmt-dt-head{display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid #e2e8f0}.fmt-dt-head h2{margin:0;font-size:18px;color:#1e1c66}',
      '.fmt-dt-x{border:0;background:none;font-size:22px;cursor:pointer;color:#64748b;line-height:1}',
      '.fmt-dt-body{padding:16px 20px;display:grid;grid-template-columns:minmax(0,1fr);gap:14px}.fmt-dt-body>*{min-width:0}.fmt-dt-foot{padding:14px 20px;border-top:1px solid #e2e8f0;display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;align-items:center}',
      '.fmt-dt-sec{display:grid;gap:8px}.fmt-dt-sec>b{font-size:13px;color:#334155}',
      '.fmt-dt-opts{display:flex;flex-wrap:wrap;gap:8px}.fmt-dt-opt{display:flex;gap:6px;align-items:center;border:1px solid #e2e8f0;border-radius:8px;padding:7px 10px;cursor:pointer;font-size:13px}',
      '.fmt-dt-opt.on{border-color:#1e1c66;background:#eef2ff}.fmt-dt-opt input{margin:0}',
      '.fmt-dt-cols{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:4px 12px;max-height:220px;overflow:auto;border:1px solid #e2e8f0;border-radius:8px;padding:8px}',
      '.fmt-dt-cols label{display:flex;gap:6px;align-items:center;font-size:12.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
      '.fmt-dt-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}.fmt-dt-row label{display:flex;gap:6px;align-items:center;font-size:13px}',
      '.fmt-dt-in{border:1px solid #cbd5e1;border-radius:6px;padding:6px 8px;font:13px Inter,system-ui,sans-serif}',
      '.fmt-dt-note{font-size:12.5px;color:#64748b}.fmt-dt-msg{font-size:13px;padding:8px 10px;border-radius:8px}.fmt-dt-msg.ok{background:#ecfdf5;color:#065f46}.fmt-dt-msg.bad{background:#fef2f2;color:#991b1b}.fmt-dt-msg.info{background:#eff6ff;color:#1e3a8a}',
      '.fmt-dt-table{overflow:auto;max-height:320px;border:1px solid #e2e8f0;border-radius:8px}.fmt-dt-table table{border-collapse:collapse;width:100%;font-size:12px}',
      '.fmt-dt-table th,.fmt-dt-table td{border-bottom:1px solid #f1f5f9;padding:5px 8px;text-align:left;white-space:nowrap}.fmt-dt-table th{position:sticky;top:0;background:#f8fafc;color:#334155}',
      '.fmt-dt-table tr.err td{background:#fff1f2}.fmt-dt-table td.err{color:#b91c1c;white-space:normal;min-width:220px}',
      '.fmt-dt-prog{height:8px;background:#e2e8f0;border-radius:99px;overflow:hidden}.fmt-dt-prog>i{display:block;height:100%;background:#1e1c66;width:0;transition:width .2s}',
      '.fmt-dt-drop{border:2px dashed #cbd5e1;border-radius:10px;padding:22px;text-align:center;cursor:pointer;color:#475569}.fmt-dt-drop.over{border-color:#1e1c66;background:#eef2ff}',
      '@media (max-width:640px){.fmt-dt-back{padding:0}.fmt-dt-modal{border-radius:0;min-height:100vh}.fmt-dt-btn{padding:6px 10px}}'
    ].join('');
    document.head.appendChild(s);
  }
  function modal(title) {
    css();
    var body = el('div', { class: 'fmt-dt-body' }), foot = el('div', { class: 'fmt-dt-foot' });
    var back, close = function () { back.remove(); document.removeEventListener('keydown', esc); };
    var esc = function (e) { if (e.key === 'Escape') close(); };
    back = el('div', { class: 'fmt-dt-back', role: 'dialog', 'aria-modal': 'true', 'aria-label': title, 'data-testid': 'fmt-dt-modal', onclick: function (e) { if (e.target === back) close(); } }, [
      el('div', { class: 'fmt-dt-modal' }, [
        el('div', { class: 'fmt-dt-head' }, [el('h2', { text: title }), el('button', { class: 'fmt-dt-x', 'aria-label': 'Close', onclick: function () { close(); } }, ['×'])]),
        body, foot])]);
    document.body.appendChild(back);
    document.addEventListener('keydown', esc);
    return { body: body, foot: foot, close: close };
  }
  function msg(box, tone, text) { box.innerHTML = ''; if (text) box.appendChild(el('div', { class: 'fmt-dt-msg ' + tone, role: tone === 'bad' ? 'alert' : 'status', text: text })); }
  function opt(name, value, label, checked, onchange) {
    var input = el('input', { type: 'radio', name: name, value: value, checked: checked });
    var l = el('label', { class: 'fmt-dt-opt' + (checked ? ' on' : '') }, [input, label]);
    input.addEventListener('change', function () {
      Array.prototype.forEach.call(l.parentNode.querySelectorAll('.fmt-dt-opt'), function (x) { x.classList.toggle('on', x.querySelector('input').checked); });
      onchange && onchange(value);
    });
    return l;
  }

  // ------------------------------------------------------------- list capture
  var lists = window.FMTDtLists = window.FMTDtLists || {};
  var IGNORE = /\/(options|active|me|recent-searches|content|currency-rates|notifications|bot-check|seo|health|countries|airports|cities|suggest|autocomplete|marketing-tags|platform-settings|privacy|loyalty|wallet\/summary|stats)(\/|$|\?)/;
  function record(cfg, res) {
    try {
      if (!cfg || String(cfg.method || 'get').toLowerCase() !== 'get' || !res || !res.data) return;
      var d = res.data, arr = Array.isArray(d.data) ? d.data : (d.data && Array.isArray(d.data.data) ? d.data.data : null);
      if (!arr) return;
      var url = String(cfg.url || ''), qs = {};
      var qi = url.indexOf('?');
      if (qi >= 0) { new URLSearchParams(url.slice(qi + 1)).forEach(function (v, k) { qs[k] = v; }); url = url.slice(0, qi); }
      if (IGNORE.test(url)) return;
      var params = Object.assign({}, qs, cfg.params || {});
      var meta = d.meta || (d.data && !Array.isArray(d.data) ? d.data : d);
      var total = meta.total != null ? Number(meta.total) : (d.total != null ? Number(d.total) : arr.length);
      var paged = meta.last_page != null || d.last_page != null || meta.current_page != null;
      var path = window.location.pathname;
      var bucket = lists[path] = lists[path] || {};
      var key = url;
      bucket[key] = { url: url, params: params, total: total, paged: paged, sample: arr.slice(0, 3), at: Date.now(), nested: !Array.isArray(d.data) };
    } catch (e) { /* never break the page */ }
  }
  function listsHere() {
    var b = lists[window.location.pathname] || {};
    return Object.keys(b).map(function (k) { return b[k]; }).sort(function (a, z) { return z.at - a.at; });
  }

  // Fetches every record of a captured list with the page's own filters.
  function fetchAll(src, onProgress, cancelled) {
    var api = window.FMTApi, out = [];
    if (!api) return Promise.reject(new Error('Please reload the page and try again.'));
    var base = Object.assign({}, src.params);
    delete base.page; delete base.per_page;
    function pick(d) { return Array.isArray(d.data) ? d.data : (d.data && Array.isArray(d.data.data) ? d.data.data : []); }
    function lastPage(d) { var m = d.meta || (d.data && !Array.isArray(d.data) ? d.data : d); return Number(m.last_page || d.last_page || 1); }
    function page(n, per) {
      return api.get(src.url, { params: Object.assign({}, base, src.paged ? { page: n, per_page: per } : {}) }).catch(function (e) {
        if (e && e.response && e.response.status === 429) return sleep(15000).then(function () { return page(n, per); });
        throw e;
      });
    }
    var per = 200;
    return page(1, per).then(function (r) {
      var rows = pick(r.data), last = src.paged ? lastPage(r.data) : 1;
      // Endpoints that cap per_page lower answer with their own size; last_page then follows it.
      out = out.concat(rows);
      onProgress && onProgress(out.length, src.total);
      var n = 2;
      function next() {
        if (n > last || n > 500 || (cancelled && cancelled())) return out;
        return page(n++, per).then(function (rr) { out = out.concat(pick(rr.data)); onProgress && onProgress(out.length, src.total); return next(); });
      }
      return next();
    });
  }

  // Visible table on the page (exactly what is on screen, current page only).
  function screenTable() {
    var t = null, ts = document.querySelectorAll('main table, table');
    for (var i = 0; i < ts.length; i++) if (!ts[i].closest('.fmt-dt-modal') && ts[i].offsetParent !== null && ts[i].querySelectorAll('tbody tr').length) { t = ts[i]; break; }
    if (!t) return null;
    var head = Array.prototype.map.call(t.querySelectorAll('thead th'), function (th) { return th.textContent.trim(); });
    var rows = Array.prototype.map.call(t.querySelectorAll('tbody tr'), function (tr) { return Array.prototype.map.call(tr.children, function (td) { return td.textContent.replace(/\s+/g, ' ').trim(); }); })
      .filter(function (r) { return r.length > 1 || (r[0] && r[0].length); });
    if (!head.length && rows.length) head = rows[0].map(function (_, i) { return 'Column ' + (i + 1); });
    // Drop an "Actions" column (buttons only).
    var drop = head.map(function (h) { return /^(actions?|)$/i.test(h); });
    return { head: head.filter(function (_, i) { return !drop[i]; }), rows: rows.map(function (r) { return r.filter(function (_, i) { return !drop[i]; }); }) };
  }

  // ------------------------------------------------------------- export
  function buildMatrix(objs, cols, opts) {
    var head = (opts.sno ? ['S.No'] : []).concat(cols.map(function (c) { return opts.labels[c] || human(c); }));
    var body = objs.map(function (o, i) {
      return (opts.sno ? [i + 1] : []).concat(cols.map(function (c) {
        var v = o[c];
        if (v === true) return 'Yes'; if (v === false) return 'No';
        if (opts.numbers && isNum(v) && MONEY.test(c) ) return Number(v);
        return v === undefined || v === null ? '' : v;
      }));
    });
    var totals = null;
    if (opts.totals && objs.length) {
      var any = false;
      totals = (opts.sno ? ['Total'] : []).concat(cols.map(function (c, i) {
        if (!MONEY.test(c) || /(_id|\bid|percent|percentage|rate|code)$/i.test(c)) return '';
        var s = 0, n = 0;
        objs.forEach(function (o) { if (isNum(o[c])) { s += Number(o[c]); n++; } });
        if (!n) return '';
        any = true; return Math.round(s * 100) / 100;
      }));
      if (!opts.sno && any) totals[0] = totals[0] === '' ? 'Total' : totals[0];
      if (!any) totals = null;
    }
    return { head: head, body: body, totals: totals };
  }
  function printPdf(title, m, note) {
    var w = window.open('', '_blank');
    if (!w) { alert('Please allow pop-ups for this site to save a PDF.'); return; }
    var brand = (document.querySelector('header img[alt]') || {}).alt || 'FyndMyTrip';
    var esc = function (s) { return String(s === null || s === undefined ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
    var num = function (v) { return typeof v === 'number' ? v.toLocaleString('en-IN', { maximumFractionDigits: 2 }) : esc(v); };
    var landscape = m.head.length > 7;
    var html = '<!doctype html><html><head><meta charset="utf-8"><title>' + esc(title) + '</title><style>' +
      '@page{size:A4 ' + (landscape ? 'landscape' : 'portrait') + ';margin:12mm}body{font:10px/1.35 Inter,Arial,sans-serif;color:#0f172a;margin:0}' +
      'h1{font-size:16px;margin:0;color:#1e1c66}.top{display:flex;justify-content:space-between;align-items:flex-end;border-bottom:2px solid #1e1c66;padding-bottom:6px;margin-bottom:8px}' +
      '.meta{color:#64748b;font-size:9.5px}table{border-collapse:collapse;width:100%}th{background:#1e1c66;color:#fff;text-align:left;padding:5px;font-size:9.5px}' +
      'td{padding:4px 5px;border-bottom:1px solid #e2e8f0;vertical-align:top;word-break:break-word}tr:nth-child(even) td{background:#f8fafc}tfoot td{font-weight:700;background:#eef2ff!important;border-top:2px solid #1e1c66}' +
      'td.n{text-align:right;white-space:nowrap}thead{display:table-header-group}tr{page-break-inside:avoid}.foot{margin-top:8px;color:#64748b;font-size:9px}</style></head><body>' +
      '<div class="top"><div><div class="meta">' + esc(brand) + '</div><h1>' + esc(title) + '</h1></div><div class="meta">' + esc(note) + '<br>Generated ' + esc(new Date().toLocaleString('en-IN')) + ' · ' + m.body.length + ' records</div></div>' +
      '<table><thead><tr>' + m.head.map(function (h) { return '<th>' + esc(h) + '</th>'; }).join('') + '</tr></thead><tbody>' +
      m.body.map(function (r) { return '<tr>' + r.map(function (v) { return '<td' + (typeof v === 'number' ? ' class="n"' : '') + '>' + num(v) + '</td>'; }).join('') + '</tr>'; }).join('') +
      '</tbody>' + (m.totals ? '<tfoot><tr>' + m.totals.map(function (v) { return '<td' + (typeof v === 'number' ? ' class="n"' : '') + '>' + num(v) + '</td>'; }).join('') + '</tr></tfoot>' : '') +
      '</table><div class="foot">Use your browser\'s print window and choose "Save as PDF".</div><script>window.onload=function(){setTimeout(function(){window.print()},300)}<\/script></body></html>';
    w.document.open(); w.document.write(html); w.document.close();
  }
  function saveMatrix(fmt, title, m, note) {
    var name = slug(title) + '-' + today();
    var rows = [m.head].concat(m.body, m.totals ? [m.totals] : []);
    if (fmt === 'csv') download(name + '.csv', new Blob([toCsv(rows)], { type: 'text/csv;charset=utf-8' }));
    else if (fmt === 'xlsx') download(name + '.xlsx', xlsx([{ name: title, rows: rows, boldLast: !!m.totals }]));
    else printPdf(title, m, note);
  }

  function openExport() {
    var title = pageTitle(), srcs = listsHere(), table = screenTable();
    // Several lists on one page (e.g. the wallet's own statement and the commission wallet's):
    // start on the one with the most records, so Download never starts on an empty list.
    srcs = srcs.slice().sort(function (a, b) { return (b.total || 0) - (a.total || 0); });
    var M = modal('Export · ' + title);
    var state = { scope: srcs.length ? 'all' : 'screen', fmt: 'xlsx', src: srcs[0] || null, rows: null, cols: [], picked: {}, sno: true, totals: true, from: '', to: '', dateCol: '', status: '' };
    var info = el('div'), colsBox = el('div', { class: 'fmt-dt-cols', 'data-testid': 'fmt-dt-cols' }), filt = el('div', { class: 'fmt-dt-row' });
    var mbox = el('div'), prog = el('div', { class: 'fmt-dt-prog', hidden: true }, [el('i')]);
    var colsSec = el('div', { class: 'fmt-dt-sec' }, [el('b', { text: 'Columns' }), el('div', { class: 'fmt-dt-row' }, [
      el('button', { class: 'fmt-dt-btn', type: 'button', onclick: function () { state.cols.forEach(function (c) { state.picked[c] = true; }); drawCols(); } }, ['Select all']),
      el('button', { class: 'fmt-dt-btn', type: 'button', onclick: function () { state.cols.forEach(function (c) { state.picked[c] = false; }); drawCols(); } }, ['Clear'])]), colsBox]);
    var memKey = 'fmt-dt-cols:' + location.pathname;

    var scopeOpts = el('div', { class: 'fmt-dt-opts' }, [
      srcs.length ? opt('fmt-dt-scope', 'all', 'All records (every page, current filters)', state.scope === 'all', function (v) { state.scope = v; refresh(); }) : null,
      table ? opt('fmt-dt-scope', 'screen', 'Only the table on screen', state.scope === 'screen', function (v) { state.scope = v; refresh(); }) : null]);
    var srcSel = srcs.length > 1 ? el('select', { class: 'fmt-dt-in', 'aria-label': 'Which list', onchange: function (e) { state.src = srcs[+e.target.value]; state.rows = null; refresh(); } },
      srcs.map(function (s, i) { return el('option', { value: i }, [human(s.url.replace(/^\//, '').replace(/\//g, ' › ')) + (s.total ? ' (' + s.total + ')' : '')]); })) : null;
    var fmtOpts = el('div', { class: 'fmt-dt-opts' }, [
      opt('fmt-dt-fmt', 'xlsx', 'Excel (.xlsx)', true, function (v) { state.fmt = v; }),
      opt('fmt-dt-fmt', 'csv', 'CSV', false, function (v) { state.fmt = v; }),
      opt('fmt-dt-fmt', 'pdf', 'PDF (print)', false, function (v) { state.fmt = v; })]);
    var extras = el('div', { class: 'fmt-dt-row' }, [
      el('label', {}, [el('input', { type: 'checkbox', checked: true, onchange: function (e) { state.sno = e.target.checked; } }), 'S.No column']),
      el('label', {}, [el('input', { type: 'checkbox', checked: true, onchange: function (e) { state.totals = e.target.checked; } }), 'Totals row for amounts'])]);

    M.body.appendChild(el('div', { class: 'fmt-dt-sec' }, [el('b', { text: 'What to export' }), scopeOpts, srcSel]));
    M.body.appendChild(info);
    M.body.appendChild(el('div', { class: 'fmt-dt-sec' }, [el('b', { text: 'Format' }), fmtOpts, extras]));
    M.body.appendChild(el('div', { class: 'fmt-dt-sec', 'data-fmt-dt': 'filters' }, [el('b', { text: 'Narrow down (optional)' }), filt]));
    M.body.appendChild(colsSec);
    M.body.appendChild(prog);
    M.body.appendChild(mbox);
    var go = el('button', { class: 'fmt-dt-btn pri', type: 'button', 'data-testid': 'fmt-dt-export-go', onclick: run }, ['Download']);
    M.foot.appendChild(el('button', { class: 'fmt-dt-btn', type: 'button', onclick: M.close }, ['Cancel']));
    M.foot.appendChild(go);

    function drawCols() {
      colsBox.innerHTML = '';
      state.cols.forEach(function (c) {
        colsBox.appendChild(el('label', { title: c }, [el('input', { type: 'checkbox', checked: state.picked[c] !== false, onchange: function (e) { state.picked[c] = e.target.checked; try { localStorage.setItem(memKey, JSON.stringify(state.picked)); } catch (x) { } } }), state.scope === 'screen' ? c : human(c)]));
      });
    }
    function drawFilters() {
      filt.innerHTML = '';
      var dateCols = state.cols.filter(function (c) { return /(_at|_date|date|_on|_from|_until|_to)$/i.test(c); });
      if (state.scope === 'all' && dateCols.length) {
        if (!state.dateCol) state.dateCol = dateCols.indexOf('created_at') >= 0 ? 'created_at' : dateCols[0];
        filt.appendChild(el('label', {}, ['Date', el('select', { class: 'fmt-dt-in', onchange: function (e) { state.dateCol = e.target.value; } }, dateCols.map(function (c) { return el('option', { value: c, selected: c === state.dateCol }, [human(c)]); }))]));
        filt.appendChild(el('label', {}, ['From', el('input', { type: 'date', class: 'fmt-dt-in', value: state.from, onchange: function (e) { state.from = e.target.value; } })]));
        filt.appendChild(el('label', {}, ['To', el('input', { type: 'date', class: 'fmt-dt-in', value: state.to, onchange: function (e) { state.to = e.target.value; } })]));
      }
      var stCol = state.cols.filter(function (c) { return /(^|\.)status$/.test(c); })[0];
      if (stCol && state.rows) {
        var vals = {};
        state.rows.forEach(function (r) { if (r[stCol] !== '' && r[stCol] != null) vals[r[stCol]] = (vals[r[stCol]] || 0) + 1; });
        state.statusCol = stCol;
        filt.appendChild(el('label', {}, ['Status', el('select', { class: 'fmt-dt-in', 'data-testid': 'fmt-dt-status', onchange: function (e) { state.status = e.target.value; } },
          [el('option', { value: '' }, ['All'])].concat(Object.keys(vals).sort().map(function (v) { return el('option', { value: v, selected: v === state.status }, [human(v) + ' (' + vals[v] + ')']); })))]));
      }
      if (!filt.childNodes.length) filt.appendChild(el('span', { class: 'fmt-dt-note', text: state.scope === 'screen' ? 'Exports exactly the rows shown in the table.' : 'The filters already set on the page are used.' }));
    }
    function refresh() {
      msg(mbox, '', '');
      if (state.scope === 'screen') {
        info.innerHTML = ''; info.appendChild(el('div', { class: 'fmt-dt-note', text: table.rows.length + ' rows on screen.' }));
        state.cols = table.head.slice(); state.picked = {}; state.rows = null; drawCols(); drawFilters(); return;
      }
      info.innerHTML = '';
      info.appendChild(el('div', { class: 'fmt-dt-note', text: 'About ' + (state.src.total || 0) + ' records match the page\'s current filters. Loading the columns…' }));
      fetchAll(state.src, function (n, t) { prog.hidden = false; prog.firstChild.style.width = Math.min(100, t ? n / t * 100 : 100) + '%'; }).then(function (rows) {
        prog.hidden = true;
        state.rows = rows.map(function (r) { return flatten(r); });
        state.cols = columnsOf(state.rows);
        try { state.picked = JSON.parse(localStorage.getItem(memKey) || '{}') || {}; } catch (x) { state.picked = {}; }
        info.innerHTML = ''; info.appendChild(el('div', { class: 'fmt-dt-msg info', 'data-testid': 'fmt-dt-count', text: state.rows.length + ' records ready to export.' }));
        drawCols(); drawFilters();
      }).catch(function (e) { prog.hidden = true; msg(mbox, 'bad', 'Could not load the records: ' + apiErr(e)); });
    }
    function run() {
      var note = '';
      if (state.scope === 'screen') {
        var keep = table.head.map(function (h) { return state.picked[h] !== false; });
        var head = table.head.filter(function (_, i) { return keep[i]; });
        var objs = table.rows.map(function (r) { var o = {}; head.forEach(function (h) { o[h] = r[table.head.indexOf(h)]; }); return o; });
        var lbl = {}; head.forEach(function (h) { lbl[h] = h; });
        var m = buildMatrix(objs, head, { sno: state.sno && !/^(s\.?\s?no|#|sl\.?\s?no)$/i.test(head[0] || ''), totals: state.totals, labels: lbl, numbers: false });
        saveMatrix(state.fmt, title, m, 'Rows on screen');
        return M.close();
      }
      if (!state.rows) return msg(mbox, 'bad', 'Still loading, one moment.');
      var cols = state.cols.filter(function (c) { return state.picked[c] !== false; });
      if (!cols.length) return msg(mbox, 'bad', 'Choose at least one column.');
      var rows = state.rows.filter(function (r) {
        if (state.status && state.statusCol && String(r[state.statusCol]) !== state.status) return false;
        if ((state.from || state.to) && state.dateCol) {
          var d = String(r[state.dateCol] || '').slice(0, 10);
          if (!d) return false;
          if (state.from && d < state.from) return false;
          if (state.to && d > state.to) return false;
        }
        return true;
      });
      if (!rows.length) return msg(mbox, 'bad', 'No records match the date / status you chose.');
      note = [state.from || state.to ? human(state.dateCol) + ': ' + (state.from || '…') + ' to ' + (state.to || '…') : '', state.status ? 'Status: ' + human(state.status) : ''].filter(Boolean).join(' · ');
      saveMatrix(state.fmt, title, buildMatrix(rows, cols, { sno: state.sno, totals: state.totals, labels: {}, numbers: true }), note || 'All records');
      msg(mbox, 'ok', 'Downloaded ' + rows.length + ' records.');
      setTimeout(M.close, 900);
    }
    refresh();
  }

  // ------------------------------------------------------------- import specs
  var bool = { type: 'bool' }, num = { type: 'number' }, date = { type: 'date' };
  function C(key, label, extra) { return Object.assign({ key: key, label: label }, extra || {}); }
  var IMPORTS = [
    {
      id: 'markup-rules', match: /^\/markup-rules\/?$/, title: 'Margin rules', endpoint: '/markup-rules', update: true,
      columns: [
        C('name', 'Name', { example: 'Domestic flights 3%' }),
        C('module', 'Service', { required: true, options: ['all'].concat(MODULES), example: 'flight' }),
        C('rule_type', 'Type', { required: true, options: ['percentage', 'flat_per_pnr', 'flat_per_pax', 'flat_per_destination'], example: 'percentage' }),
        C('applies_to_role', 'Applies to', { required: true, options: ['agent', 'sub_agent', 'b2c', 'white_label', 'api_partner', 'staff', 'admin', 'all'], example: 'b2c' }),
        C('percentage', 'Percentage', Object.assign({ example: '3', help: 'For type percentage (0-100)' }, num)),
        C('amount', 'Amount', Object.assign({ example: '', help: 'For flat types' }, num)),
        C('origin', 'Origin', { help: 'Airport / city code, flat per destination only' }),
        C('destination', 'Destination', { help: 'Needed for flat per destination' }),
        C('booking_scope', 'Domestic / international', { options: ['both', 'domestic', 'international'], example: 'both' }),
        C('supplier_code', 'Supplier code'), C('product_codes', 'Airlines / products', { help: 'e.g. 6E,AI' }),
        C('valid_from', 'Valid from', date), C('valid_until', 'Valid until', date),
        C('is_active', 'Active', Object.assign({ example: 'yes' }, bool)),
        C('target_tenant_id', 'Only for account ID', num), C('user_id', 'Only for user ID', num)
      ],
      check: function (r) { if (r.rule_type === 'percentage' && r.percentage === '') return 'Percentage is needed for a percentage rule'; if (r.rule_type && r.rule_type !== 'percentage' && r.amount === '') return 'Amount is needed for a flat rule'; }
    },
    {
      id: 'commission-rules', match: /^\/commission-rules\/?$/, title: 'Commission rules', endpoint: '/commission-rules', update: true,
      columns: [
        C('name', 'Name', { example: 'Agent flights 1%' }),
        C('module', 'Service', { options: MODULES, example: 'flight', help: 'Empty = every service' }),
        C('rule_type', 'Type', { required: true, options: ['percentage', 'flat_per_pnr', 'flat_per_pax'], example: 'percentage' }),
        C('applies_to_type', 'Paid to', { required: true, options: ['agent', 'sub_agent', 'white_label', 'api_partner'], example: 'agent' }),
        C('percentage', 'Percentage', Object.assign({ example: '1' }, num)), C('amount', 'Amount', num),
        C('max_commission_amount', 'Maximum commission', num),
        C('booking_scope', 'Domestic / international', { options: ['both', 'domestic', 'international'], example: 'both' }),
        C('supplier_code', 'Supplier code'), C('product_codes', 'Airlines / products'),
        C('valid_from', 'Valid from', date), C('valid_until', 'Valid until', date),
        C('is_active', 'Active', Object.assign({ example: 'yes' }, bool)), C('target_tenant_id', 'Only for account ID', num)
      ],
      check: function (r) { if (r.rule_type === 'percentage' && r.percentage === '') return 'Percentage is needed for a percentage rule'; if (r.rule_type && r.rule_type !== 'percentage' && r.amount === '') return 'Amount is needed for a flat rule'; }
    },
    {
      id: 'cashback-rules', match: /^\/cashback-rules\/?$/, title: 'Cashback rules', endpoint: '/cashback-rules', update: true,
      columns: [
        C('name', 'Name', { required: true, example: 'Weekend hotels 5%' }),
        C('applicable_modules', 'Services', { type: 'list', options: MODULES, example: 'hotel; holiday', help: 'Separate with ;' }),
        C('calc_type', 'Type', { required: true, options: ['percentage', 'flat'], example: 'percentage' }),
        C('value', 'Value', Object.assign({ required: true, example: '5' }, num)),
        C('max_cashback_amount', 'Maximum cashback', Object.assign({ example: '500' }, num)),
        C('airline_code', 'Airline code'), C('origin_country', 'From country (2 letters)'), C('destination_country', 'To country (2 letters)'),
        C('booking_scope', 'Domestic / international', { options: ['both', 'domestic', 'international'] }),
        C('valid_from', 'Valid from', date), C('valid_to', 'Valid to', date),
        C('min_duration_days', 'Min trip days', num), C('max_duration_days', 'Max trip days', num),
        C('priority', 'Priority (1-255)', num), C('status', 'Status', { options: ['draft', 'active', 'paused', 'expired'], example: 'active' })
      ]
    },
    {
      id: 'cancellation-policies', match: /^\/cancellation-policies\/?$/, title: 'Cancellation policies', endpoint: '/cancellation-policies', update: true,
      columns: [
        C('name', 'Name', { required: true, example: 'Domestic flights standard' }),
        C('module', 'Service', { options: MODULES, example: 'flight' }),
        C('booking_scope', 'Domestic / international', { options: ['both', 'domestic', 'international'], example: 'domestic' }),
        C('supplier_code', 'Supplier code'), C('origin', 'Origin'), C('destination', 'Destination'),
        C('bands', 'Refund bands', { required: true, type: 'bands', example: '72:90:0:More than 3 days | 24:50:250:1-3 days | 0:0:0:Last day', help: 'hours before : refund % : flat fee : label, separated by |' }),
        C('priority', 'Priority (1-255)', num), C('is_active', 'Active', Object.assign({ example: 'yes' }, bool))
      ]
    },
    {
      id: 'visa-products', match: /^\/admin\/visa-products\/?$/, title: 'Visa products', endpoint: '/visa-products', update: true,
      columns: [
        C('destination_country', 'Country code', { required: true, example: 'AE', help: '2 letters' }),
        C('destination_country_name', 'Country', { required: true, example: 'United Arab Emirates' }),
        C('visa_type', 'Visa type', { required: true, example: '30 days tourist' }),
        C('processing_time_label', 'Processing time', { example: '3-4 working days' }),
        C('entry_type', 'Entry', { options: ['single', 'multiple'], example: 'single' }),
        C('validity_days', 'Valid for (days)', Object.assign({ example: '58' }, num)), C('stay_days', 'Stay (days)', Object.assign({ example: '30' }, num)),
        C('net_price', 'Net price', Object.assign({ required: true, example: '6500' }, num)), C('markup_percent', 'Markup %', Object.assign({ example: '10' }, num)),
        C('currency', 'Currency', { example: 'INR' }),
        C('documents_required', 'Documents', { type: 'list', example: 'Passport front; Photo', help: 'Separate with ;' }),
        C('included_services', 'Included', { type: 'list' }), C('excluded_services', 'Not included', { type: 'list' }),
        C('notes', 'Notes'), C('supplier_code', 'Supplier', { example: 'manual', help: 'manual, or the supplier code from Admin > Suppliers' }), C('supplier_product_ref', 'Supplier reference'),
        C('status', 'Status', { options: ['draft', 'active', 'paused', 'expired'], example: 'active' })
      ]
    },
    {
      id: 'inventory', match: /^\/admin\/inventory\/?$/, title: 'Own inventory', kinds: {
        flights: [C('origin', 'From', { required: true, example: 'MAA' }), C('destination', 'To', { required: true, example: 'DXB' }), C('travel_date', 'Date', date), C('departure_time', 'Departs (HH:MM)', { example: '09:30' }), C('airline', 'Airline'), C('flight_number', 'Flight number'), C('cabin_class', 'Cabin', { options: ['economy', 'premium_economy', 'business', 'first'] }), C('aircraft_type', 'Aircraft'), C('duration_minutes', 'Duration (minutes)', num), C('baggage_allowance_kg', 'Baggage (kg)', num), C('is_refundable', 'Refundable', bool), C('meal_included', 'Meal', bool)],
        hotels: [C('city', 'City', { required: true, example: 'Goa' }), C('hotel_name', 'Hotel'), C('check_in_date', 'Check-in', date), C('check_out_date', 'Check-out', date), C('room_type', 'Room type'), C('star_rating', 'Stars (1-5)', num), C('meal_plan', 'Meal plan')],
        buses: [C('origin', 'From', { required: true, example: 'Chennai' }), C('destination', 'To', { required: true, example: 'Bengaluru' }), C('travel_date', 'Date', date), C('departure_time', 'Departs (HH:MM)'), C('operator_name', 'Operator'), C('bus_type', 'Bus type'), C('boarding_point', 'Boarding point'), C('dropping_point', 'Dropping point'), C('bus_brand', 'Brand')],
        cabs: [C('origin', 'From', { required: true, example: 'Chennai airport' }), C('destination', 'To'), C('travel_date', 'Date', date), C('provider_name', 'Provider'), C('car_type', 'Car type'), C('included_km', 'Included km', num), C('extra_km_fare', 'Extra km fare', num)],
        insurance: [C('plan_name', 'Plan', { required: true, example: 'Asia 15 days' }), C('provider_name', 'Provider'), C('coverage_amount', 'Cover amount', num), C('policy_term_days', 'Term (days)', num)],
        cruises: [C('cruise_line', 'Cruise line'), C('ship_name', 'Ship'), C('departure_port', 'From port'), C('arrival_port', 'To port'), C('departure_date', 'Departure date', date), C('nights', 'Nights', num), C('cabin_type', 'Cabin')],
        activities: [C('city', 'City'), C('activity_date', 'Date', date), C('provider_name', 'Provider'), C('category', 'Category'), C('duration_minutes', 'Duration (minutes)', num), C('meeting_point', 'Meeting point')]
      },
      common: [C('title', 'Title', { required: true, example: 'MAA-DXB group seats' }), C('net_price', 'Net price', Object.assign({ required: true, example: '14500' }, num)), C('currency', 'Currency', { example: 'INR' }), C('capacity', 'Seats / rooms', num), C('valid_from', 'Sell from', date), C('valid_to', 'Sell until', date), C('share_on_platform_site', 'Show on main site', bool), C('share_with_network', 'Share with partners', bool), C('status', 'Status', { options: ['active', 'inactive'], example: 'active' })],
      update: true
    },
    {
      id: 'tenant-users', match: /^\/tenants\/(\d+)\/users\/?$/, title: 'Users', endpoint: function (m) { return '/tenants/' + m[1] + '/users'; }, update: false,
      columns: [C('name', 'Name', { required: true, example: 'Priya Raman' }), C('email', 'Email', { required: true, type: 'email', example: 'priya@example.com' }), C('phone', 'Phone', { example: '9876543210' }), C('role', 'Role', { required: true, example: 'staff_user', help: 'staff_user, agent, sub_agent, partner_admin or staff (depends on the account)' })],
      passwords: true
    },
    {
      id: 'tenants', match: /^\/tenants\/?$/, title: 'Accounts', endpoint: '/tenants', update: false,
      columns: [C('type', 'Type', { required: true, options: ['agent', 'sub_agent', 'white_label', 'api_partner'], example: 'agent' }), C('name', 'Name', { required: true, example: 'Sky Holidays' }), C('legal_name', 'Legal name', { example: 'Sky Holidays Pvt Ltd' }), C('subdomain', 'Subdomain', { help: 'Must be unique' }), C('max_sub_tenant_depth', 'Levels below', num)]
    },
    {
      id: 'travellers', match: /^\/my-travellers\/?$/, title: 'Saved travellers', endpoint: '/my/travellers', update: true,
      columns: [C('title', 'Title', { options: ['Mr', 'Mrs', 'Ms', 'Miss', 'Master', 'Dr'], example: 'Mr' }), C('first_name', 'First name', { required: true, example: 'Arun' }), C('last_name', 'Last name', { example: 'Kumar' }), C('gender', 'Gender', { options: ['male', 'female', 'other'] }), C('dob', 'Date of birth', date), C('nationality', 'Nationality (2 letters)', { example: 'IN' }), C('email', 'Email', { type: 'email' }), C('phone', 'Phone'), C('passport_number', 'Passport number'), C('passport_issue_date', 'Passport issued', date), C('passport_expiry_date', 'Passport expiry', date), C('passport_country', 'Passport country (2 letters)'), C('meal_preference', 'Meal'), C('seat_preference', 'Seat', { options: ['window', 'aisle', 'middle', 'any'] })]
    }
  ];
  var IMPORT_ROLES = ['super_admin', 'staff', 'partner_admin', 'agent', 'sub_agent', 'staff_user'];
  function importSpec() {
    var p = window.location.pathname, u = user();
    for (var i = 0; i < IMPORTS.length; i++) {
      var m = p.match(IMPORTS[i].match);
      if (m) {
        if (IMPORTS[i].id !== 'travellers' && (!u || IMPORT_ROLES.indexOf(u.role) < 0)) return null;
        return Object.assign({ m: m }, IMPORTS[i]);
      }
    }
    return null;
  }
  function specColumns(spec, kind) { return spec.kinds ? spec.common.concat(spec.kinds[kind] || []) : spec.columns; }
  function specEndpoint(spec, kind) { return spec.kinds ? '/inventory/' + kind : (typeof spec.endpoint === 'function' ? spec.endpoint(spec.m) : spec.endpoint); }

  function norm(s) { return String(s || '').toLowerCase().replace(/\*|\(.*?\)/g, '').replace(/[^a-z0-9]+/g, ''); }
  function excelDate(v) { var n = Number(v); if (!isFinite(n) || n < 1 || n > 80000) return null; var d = new Date(Math.round((n - 25569) * 864e5)); return d.toISOString().slice(0, 10); }
  function normDate(v) {
    v = String(v).trim(); if (!v) return '';
    if (/^\d{4}-\d{2}-\d{2}/.test(v)) return v.slice(0, 10);
    var m = v.match(/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})$/); // dd/mm/yyyy (India)
    if (m) return m[3] + '-' + ('0' + m[2]).slice(-2) + '-' + ('0' + m[1]).slice(-2);
    if (/^\d+(\.\d+)?$/.test(v)) return excelDate(v) || null;
    return null;
  }
  // One sheet row -> { payload, errors[] }
  function convertRow(cols, raw, idCol) {
    var r = {}, errors = [], payload = {};
    cols.forEach(function (c) { r[c.key] = raw[c.key] === undefined ? '' : String(raw[c.key]).trim(); });
    cols.forEach(function (c) {
      var v = r[c.key];
      if (v === '') { if (c.required) errors.push(c.label + ' is required'); return; }
      if (c.type === 'number') { var n = Number(String(v).replace(/,/g, '')); if (!isFinite(n)) errors.push(c.label + ' must be a number'); else payload[c.key] = n; return; }
      if (c.type === 'bool') { var b = /^(1|yes|y|true|on|active)$/i.test(v) ? true : /^(0|no|n|false|off|inactive)$/i.test(v) ? false : null; if (b === null) errors.push(c.label + ' must be yes or no'); else payload[c.key] = b; return; }
      if (c.type === 'date') { var d = normDate(v); if (!d) errors.push(c.label + ' must be a date (YYYY-MM-DD or DD/MM/YYYY)'); else payload[c.key] = d; return; }
      if (c.type === 'email') { if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) errors.push(c.label + ' is not a valid email'); else payload[c.key] = v; return; }
      if (c.type === 'list') {
        var items = v.split(/[;\n]/).map(function (x) { return x.trim(); }).filter(Boolean);
        if (c.options) { var bad = items.filter(function (x) { return c.options.indexOf(x.toLowerCase()) < 0; }); if (bad.length) errors.push(c.label + ': ' + bad.join(', ') + ' not allowed'); items = items.map(function (x) { return x.toLowerCase(); }); }
        payload[c.key] = items; return;
      }
      if (c.type === 'bands') {
        var bands = v.split('|').map(function (b) { var p = b.split(':').map(function (x) { return x.trim(); }); return { hours_before_min: Number(p[0]), refund_percentage: Number(p[1]), flat_fee: Number(p[2] || 0), label: p.slice(3).join(':') || (p[0] + 'h+') }; });
        if (bands.some(function (b) { return !isFinite(b.hours_before_min) || !isFinite(b.refund_percentage) || !isFinite(b.flat_fee); })) errors.push(c.label + ' must look like 72:90:0:Label | 24:50:250:Label');
        payload[c.key] = bands; return;
      }
      if (c.options) { var lv = v.toLowerCase(), hit = c.options.filter(function (o) { return o.toLowerCase() === lv; })[0]; if (!hit) errors.push(c.label + ' must be one of: ' + c.options.join(', ')); else payload[c.key] = hit; return; }
      payload[c.key] = v;
    });
    var id = idCol ? String(raw.id || '').trim() : '';
    if (id && !/^\d+$/.test(id)) errors.push('ID must be a number');
    return { payload: payload, errors: errors, id: id, raw: r };
  }
  function templateRows(cols, withId) {
    var head = (withId ? ['id'] : []).concat(cols.map(function (c) { return c.key; }));
    var ex = (withId ? [''] : []).concat(cols.map(function (c) { return c.example || ''; }));
    return [head, ex];
  }
  function helpRows(cols, withId) {
    var rows = [['Column', 'What it is', 'Required', 'Allowed values / format']];
    if (withId) rows.push(['id', 'Leave empty to add a new record. Fill the ID (from an export) to update that record.', 'No', 'Number']);
    cols.forEach(function (c) {
      rows.push([c.key, c.label, c.required ? 'Yes' : 'No', c.options ? c.options.join(', ') + (c.type === 'list' ? ' (several: separate with ;)' : '') : c.type === 'date' ? 'YYYY-MM-DD or DD/MM/YYYY' : c.type === 'bool' ? 'yes / no' : c.type === 'number' ? 'Number' : (c.help || 'Text')]);
    });
    return rows;
  }

  function openImport() {
    var spec = importSpec(); if (!spec) return;
    var M = modal('Import · ' + spec.title);
    var kinds = spec.kinds ? Object.keys(spec.kinds) : null;
    var st = { kind: kinds ? kinds[0] : null, parsed: null, running: false, cancel: false, results: [] };
    var mbox = el('div'), preview = el('div'), prog = el('div', { class: 'fmt-dt-prog', hidden: true }, [el('i')]), summary = el('div');
    var fileIn = el('input', { type: 'file', accept: '.csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', hidden: true, 'data-testid': 'fmt-dt-file', onchange: function (e) { if (e.target.files[0]) readFile(e.target.files[0]); e.target.value = ''; } });
    var drop = el('div', { class: 'fmt-dt-drop', tabindex: '0', role: 'button', 'aria-label': 'Choose a file to import', onclick: function () { fileIn.click(); }, onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileIn.click(); } } }, [
      el('div', { style: 'font-size:26px' }, ['⬆']), el('div', {}, [el('b', { text: 'Choose a file' }), ' or drop it here']), el('div', { class: 'fmt-dt-note', text: 'Excel (.xlsx) or CSV, up to 2,000 rows. The first row must be the column names from the template.' })]);
    drop.addEventListener('dragover', function (e) { e.preventDefault(); drop.classList.add('over'); });
    drop.addEventListener('dragleave', function () { drop.classList.remove('over'); });
    drop.addEventListener('drop', function (e) { e.preventDefault(); drop.classList.remove('over'); if (e.dataTransfer.files[0]) readFile(e.dataTransfer.files[0]); });

    var kindSel = kinds ? el('label', { class: 'fmt-dt-row' }, ['What are you importing?', el('select', { class: 'fmt-dt-in', 'data-testid': 'fmt-dt-kind', onchange: function (e) { st.kind = e.target.value; st.parsed = null; preview.innerHTML = ''; summary.innerHTML = ''; updateGo(); } },
      kinds.map(function (k) { return el('option', { value: k }, [human(k)]); }))]) : null;
    var tpl = function (fmt) {
      var cols = specColumns(spec, st.kind), name = slug(spec.title + (st.kind ? '-' + st.kind : '')) + '-template';
      if (fmt === 'csv') download(name + '.csv', new Blob([toCsv(templateRows(cols, spec.update))], { type: 'text/csv;charset=utf-8' }));
      else download(name + '.xlsx', xlsx([{ name: 'Import', rows: templateRows(cols, spec.update) }, { name: 'Help', rows: helpRows(cols, spec.update) }]));
    };
    M.body.appendChild(el('div', { class: 'fmt-dt-sec' }, [el('b', { text: '1. Get the template' }), kindSel,
      el('div', { class: 'fmt-dt-row' }, [el('button', { class: 'fmt-dt-btn', type: 'button', 'data-testid': 'fmt-dt-tpl-xlsx', onclick: function () { tpl('xlsx'); } }, ['⬇ Excel template']), el('button', { class: 'fmt-dt-btn', type: 'button', onclick: function () { tpl('csv'); } }, ['⬇ CSV template'])]),
      el('div', { class: 'fmt-dt-note', text: 'The Help sheet lists every column and the values allowed.' + (spec.update ? ' Tip: Export this page, change the rows and import the file again: rows with an ID update that record, rows without an ID are added.' : '') })]));
    M.body.appendChild(el('div', { class: 'fmt-dt-sec' }, [el('b', { text: '2. Upload your file' }), drop, fileIn]));
    M.body.appendChild(preview); M.body.appendChild(prog); M.body.appendChild(summary); M.body.appendChild(mbox);

    var skipBad = el('input', { type: 'checkbox', checked: true });
    var go = el('button', { class: 'fmt-dt-btn pri', type: 'button', disabled: true, 'data-testid': 'fmt-dt-import-go', onclick: run }, ['Import']);
    var stop = el('button', { class: 'fmt-dt-btn', type: 'button', hidden: true, onclick: function () { st.cancel = true; } }, ['Stop']);
    var res = el('button', { class: 'fmt-dt-btn', type: 'button', hidden: true, 'data-testid': 'fmt-dt-results', onclick: saveResults }, ['⬇ Results']);
    M.foot.appendChild(el('label', { class: 'fmt-dt-row', style: 'margin-right:auto;font-size:13px' }, [skipBad, 'Skip rows with mistakes']));
    M.foot.appendChild(res); M.foot.appendChild(stop);
    M.foot.appendChild(el('button', { class: 'fmt-dt-btn', type: 'button', onclick: function () { st.cancel = true; M.close(); if (st.results.some(function (x) { return x.ok; })) location.reload(); } }, ['Close']));
    M.foot.appendChild(go);

    function updateGo() {
      var ok = st.parsed && st.parsed.rows.filter(function (r) { return !r.errors.length; }).length;
      go.disabled = st.running || !st.parsed || !ok || (!skipBad.checked && st.parsed.rows.some(function (r) { return r.errors.length; }));
      go.textContent = ok ? 'Import ' + ok + ' row' + (ok > 1 ? 's' : '') : 'Import';
    }
    skipBad.addEventListener('change', updateGo);

    function readFile(f) {
      msg(mbox, '', ''); preview.innerHTML = ''; summary.innerHTML = ''; st.results = []; res.hidden = true;
      if (f.size > 5 * 1024 * 1024) return msg(mbox, 'bad', 'The file is larger than 5 MB.');
      var isX = /\.xlsx$/i.test(f.name);
      if (!isX && !/\.(csv|txt)$/i.test(f.name)) return msg(mbox, 'bad', 'Please upload an Excel (.xlsx) or CSV file. Old .xls files: open in Excel and save as .xlsx.');
      (isX ? f.arrayBuffer().then(readXlsx) : f.text().then(parseCsv)).then(function (rows) {
        if (rows.length < 2) throw new Error('The file has no rows under the column names.');
        if (rows.length > 2001) throw new Error('Please import at most 2,000 rows at a time (this file has ' + (rows.length - 1) + ').');
        var cols = specColumns(spec, st.kind), head = rows[0].map(norm), map = {};
        cols.forEach(function (c) { var i = head.indexOf(norm(c.key)); if (i < 0) i = head.indexOf(norm(c.label)); if (i >= 0) map[c.key] = i; });
        var idIdx = spec.update ? head.indexOf('id') : -1;
        var missing = cols.filter(function (c) { return c.required && map[c.key] === undefined; }).map(function (c) { return c.key; });
        if (missing.length) throw new Error('These columns are missing: ' + missing.join(', ') + '. Download the template to see the column names.');
        if (!Object.keys(map).length) throw new Error('None of the column names match the template.');
        var out = rows.slice(1).map(function (r, i) {
          var raw = {}; Object.keys(map).forEach(function (k) { raw[k] = r[map[k]]; });
          if (idIdx >= 0) raw.id = r[idIdx];
          var cv = convertRow(cols, raw, idIdx >= 0);
          var extra = spec.check && spec.check(cv.raw); if (extra) cv.errors.push(extra);
          cv.line = i + 2; return cv;
        });
        st.parsed = { rows: out, cols: cols.filter(function (c) { return map[c.key] !== undefined; }), file: f.name };
        drawPreview(); updateGo();
      }).catch(function (e) { st.parsed = null; updateGo(); msg(mbox, 'bad', e.message || String(e)); });
    }
    function drawPreview() {
      var p = st.parsed, bad = p.rows.filter(function (r) { return r.errors.length; }).length, upd = p.rows.filter(function (r) { return r.id; }).length;
      preview.innerHTML = '';
      preview.appendChild(el('div', { class: 'fmt-dt-msg ' + (bad ? 'bad' : 'ok'), 'data-testid': 'fmt-dt-check', text: p.file + ': ' + p.rows.length + ' rows checked. ' + (p.rows.length - bad) + ' ready' + (upd ? ' (' + upd + ' update existing records)' : '') + (bad ? ', ' + bad + ' with mistakes (shown in red). Fix them in the file and upload again, or import the others.' : '. Nothing is saved until you press Import.') }));
      var shown = p.cols.slice(0, 8);
      var t = el('table', {}, [el('thead', {}, [el('tr', {}, [el('th', { text: 'Row' }), el('th', { text: 'Check' })].concat(shown.map(function (c) { return el('th', { text: c.label }); })))]),
        el('tbody', {}, p.rows.slice(0, 300).map(function (r) {
          return el('tr', { class: r.errors.length ? 'err' : '' }, [el('td', { text: String(r.line) }), el('td', { class: r.errors.length ? 'err' : '', text: r.errors.length ? r.errors.join('; ') : (r.id ? 'Update #' + r.id : 'New') })]
            .concat(shown.map(function (c) { return el('td', { text: r.raw[c.key] }); })));
        }))]);
      preview.appendChild(el('div', { class: 'fmt-dt-table' }, [t]));
      if (p.rows.length > 300) preview.appendChild(el('div', { class: 'fmt-dt-note', text: 'Showing the first 300 rows.' }));
    }
    function send(r, endpoint) {
      var api = window.FMTApi, tries = 0;
      function attempt() {
        var call = r.id ? api.put(endpoint + '/' + r.id, r.payload) : api.post(endpoint, r.payload);
        return call.catch(function (e) {
          var s = e && e.response && e.response.status;
          if ((s === 429 || s === 503 || !e.response) && tries++ < 6) {
            var wait = Number(e.response && e.response.headers && e.response.headers['retry-after']) || (s === 429 ? 20 : 3);
            msg(mbox, 'info', 'The server asked us to slow down. Continuing in ' + wait + ' seconds…');
            return sleep(wait * 1000).then(attempt);
          }
          throw e;
        });
      }
      return attempt();
    }
    function run() {
      var rows = st.parsed.rows.filter(function (r) { return !r.errors.length; });
      if (!rows.length) return;
      var endpoint = specEndpoint(spec, st.kind);
      st.running = true; st.cancel = false; st.results = []; updateGo(); stop.hidden = false; prog.hidden = false; msg(mbox, '', '');
      var i = 0, okN = 0, badN = 0;
      function step() {
        if (i >= rows.length || st.cancel) return Promise.resolve();
        var r = rows[i++];
        return send(r, endpoint).then(function (resp) {
          var d = resp.data || {}, rec = d.data || {};
          okN++; st.results.push({ line: r.line, ok: true, action: r.id ? 'Updated' : 'Added', id: rec.id || r.id || '', password: d.temporary_password || '', message: '' });
        }).catch(function (e) {
          badN++; st.results.push({ line: r.line, ok: false, action: r.id ? 'Update' : 'Add', id: r.id || '', password: '', message: apiErr(e) });
        }).then(function () {
          prog.firstChild.style.width = Math.round(i / rows.length * 100) + '%';
          summary.innerHTML = ''; summary.appendChild(el('div', { class: 'fmt-dt-note', text: 'Saved ' + okN + ', failed ' + badN + ' of ' + rows.length + '…' }));
          return step();
        });
      }
      step().then(function () {
        st.running = false; stop.hidden = true; res.hidden = false; updateGo();
        var skipped = st.parsed.rows.length - rows.length;
        msg(mbox, badN ? 'bad' : 'ok', (st.cancel ? 'Stopped. ' : 'Done. ') + okN + ' saved, ' + badN + ' failed' + (skipped ? ', ' + skipped + ' skipped (mistakes)' : '') + '. Download the results to see each row.' + (spec.passwords && okN ? ' The results file has each new user\'s temporary password: share it privately and delete the file.' : ''));
        var failed = st.results.filter(function (x) { return !x.ok; });
        if (failed.length) {
          summary.innerHTML = '';
          summary.appendChild(el('div', { class: 'fmt-dt-table' }, [el('table', {}, [el('thead', {}, [el('tr', {}, [el('th', { text: 'Row' }), el('th', { text: 'Why it failed' })])]),
            el('tbody', {}, failed.slice(0, 200).map(function (x) { return el('tr', { class: 'err' }, [el('td', { text: String(x.line) }), el('td', { class: 'err', text: x.message })]); }))])]));
        }
      });
    }
    function saveResults() {
      var rows = [['Row', 'Result', 'Action', 'ID'].concat(spec.passwords ? ['Temporary password'] : [], ['Message'])];
      var byLine = {}; st.results.forEach(function (x) { byLine[x.line] = x; });
      st.parsed.rows.forEach(function (r) {
        var x = byLine[r.line];
        if (x) rows.push([x.line, x.ok ? 'Saved' : 'Failed', x.action, x.id].concat(spec.passwords ? [x.password] : [], [x.message]));
        else rows.push([r.line, r.errors.length ? 'Skipped' : 'Not sent', '', r.id || ''].concat(spec.passwords ? [''] : [], [r.errors.join('; ')]));
      });
      download(slug(spec.title) + '-import-results-' + today() + '.xlsx', xlsx([{ name: 'Results', rows: rows }]));
    }
  }

  // ------------------------------------------------------------- toolbar
  var bar = null, lastPath = '';
  function wanted() {
    var p = window.location.pathname;
    // .fmt-cms: a page written in Admin settings > Website pages (legal pages layer) at its own address. Its tables are text, not records.
    if (PUBLIC.test(p) || !user() || document.querySelector('.fmt-cms')) return { exp: false, imp: false };
    return { exp: listsHere().length > 0 || !!screenTable(), imp: !!importSpec() };
  }
  function ensureBar() {
    var w = wanted(), h1 = mainH1();
    if ((!w.exp && !w.imp) || !h1) { if (bar) { bar.remove(); bar = null; } return; }
    var sig = (w.exp ? 'e' : '') + (w.imp ? 'i' : '');
    if (bar && bar.isConnected && bar.dataset.sig === sig && bar.previousElementSibling === h1) return;
    if (bar) bar.remove();
    css();
    bar = el('div', { class: 'fmt-dt-bar', 'data-testid': 'fmt-dt-bar', 'data-sig': sig }, [
      w.exp ? el('button', { class: 'fmt-dt-btn', type: 'button', 'data-testid': 'fmt-dt-export', onclick: openExport }, ['⬇ Export']) : null,
      w.imp ? el('button', { class: 'fmt-dt-btn', type: 'button', 'data-testid': 'fmt-dt-import', onclick: openImport }, ['⬆ Import']) : null]);
    h1.insertAdjacentElement('afterend', bar);
  }
  var pending = false;
  function schedule() { if (pending) return; pending = true; requestAnimationFrame(function () { pending = false; try { if (location.pathname !== lastPath) { lastPath = location.pathname; if (bar) { bar.remove(); bar = null; } } ensureBar(); } catch (e) { /* ignore */ } }); }
  function start() {
    new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
    setInterval(schedule, 1500);
    schedule();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();

  window.FMTDataTransfer = {
    record: record, openExport: openExport, openImport: openImport,
    // exposed for tests
    _xlsx: xlsx, _readXlsx: readXlsx, _parseCsv: parseCsv, _toCsv: toCsv, _flatten: flatten, _convertRow: convertRow, _imports: IMPORTS, _buildMatrix: buildMatrix
  };
})();
