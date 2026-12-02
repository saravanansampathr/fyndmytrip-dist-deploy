/*!
 * FyndMyTrip passport reader (window.FmtPassport)
 *
 * Optional passport upload with auto-check, shared by the portal, every
 * white-label storefront and the mobile app. The passport (photo or PDF, any
 * country) is read on the traveller's own device with tesseract.js; the
 * two-line machine-readable code (MRZ) gives name, number, birth/expiry dates,
 * sex, issuing country and nationality, proven by its check digits. The file
 * and the text read go to POST /api/passport-scans, which checks everything
 * again and stores the file encrypted. The traveller then reviews every field,
 * can correct any of them, and confirms before the details are used.
 *
 * No paid OCR or AI service: all libraries are self-hosted next to this file.
 * Built by tools/passport/build_reader.py; edit the .src.js, not the output.
 */
(function (root) {
  'use strict';
  if (root.FmtPassport) return;

  var ISO2 = [["AF","Afghanistan"],["AL","Albania"],["DZ","Algeria"],["AS","American Samoa"],["AD","Andorra"],["AO","Angola"],["AI","Anguilla"],["AQ","Antarctica"],["AG","Antigua and Barbuda"],["AR","Argentina"],["AM","Armenia"],["AW","Aruba"],["AU","Australia"],["AT","Austria"],["AZ","Azerbaijan"],["BS","Bahamas"],["BH","Bahrain"],["BD","Bangladesh"],["BB","Barbados"],["BY","Belarus"],["BE","Belgium"],["BZ","Belize"],["BJ","Benin"],["BM","Bermuda"],["BT","Bhutan"],["BO","Bolivia"],["BQ","Bonaire, Sint Eustatius and Saba"],["BA","Bosnia and Herzegovina"],["BW","Botswana"],["BV","Bouvet Island"],["BR","Brazil"],["IO","British Indian Ocean Territory"],["BN","Brunei Darussalam"],["BG","Bulgaria"],["BF","Burkina Faso"],["BI","Burundi"],["CV","Cabo Verde"],["KH","Cambodia"],["CM","Cameroon"],["CA","Canada"],["KY","Cayman Islands"],["CF","Central African Republic"],["TD","Chad"],["CL","Chile"],["CN","China"],["CX","Christmas Island"],["CC","Cocos (Keeling) Islands"],["CO","Colombia"],["KM","Comoros"],["CG","Congo"],["CD","Congo, The Democratic Republic of the"],["CK","Cook Islands"],["CR","Costa Rica"],["HR","Croatia"],["CU","Cuba"],["CW","Curaçao"],["CY","Cyprus"],["CZ","Czechia"],["CI","Côte d'Ivoire"],["DK","Denmark"],["DJ","Djibouti"],["DM","Dominica"],["DO","Dominican Republic"],["EC","Ecuador"],["EG","Egypt"],["SV","El Salvador"],["GQ","Equatorial Guinea"],["ER","Eritrea"],["EE","Estonia"],["SZ","Eswatini"],["ET","Ethiopia"],["FK","Falkland Islands (Malvinas)"],["FO","Faroe Islands"],["FJ","Fiji"],["FI","Finland"],["FR","France"],["GF","French Guiana"],["PF","French Polynesia"],["TF","French Southern Territories"],["GA","Gabon"],["GM","Gambia"],["GE","Georgia"],["DE","Germany"],["GH","Ghana"],["GI","Gibraltar"],["GR","Greece"],["GL","Greenland"],["GD","Grenada"],["GP","Guadeloupe"],["GU","Guam"],["GT","Guatemala"],["GG","Guernsey"],["GN","Guinea"],["GW","Guinea-Bissau"],["GY","Guyana"],["HT","Haiti"],["HM","Heard Island and McDonald Islands"],["VA","Holy See (Vatican City State)"],["HN","Honduras"],["HK","Hong Kong"],["HU","Hungary"],["IS","Iceland"],["IN","India"],["ID","Indonesia"],["IR","Iran"],["IQ","Iraq"],["IE","Ireland"],["IM","Isle of Man"],["IL","Israel"],["IT","Italy"],["JM","Jamaica"],["JP","Japan"],["JE","Jersey"],["JO","Jordan"],["KZ","Kazakhstan"],["KE","Kenya"],["KI","Kiribati"],["KW","Kuwait"],["KG","Kyrgyzstan"],["LA","Laos"],["LV","Latvia"],["LB","Lebanon"],["LS","Lesotho"],["LR","Liberia"],["LY","Libya"],["LI","Liechtenstein"],["LT","Lithuania"],["LU","Luxembourg"],["MO","Macao"],["MG","Madagascar"],["MW","Malawi"],["MY","Malaysia"],["MV","Maldives"],["ML","Mali"],["MT","Malta"],["MH","Marshall Islands"],["MQ","Martinique"],["MR","Mauritania"],["MU","Mauritius"],["YT","Mayotte"],["MX","Mexico"],["FM","Micronesia, Federated States of"],["MD","Moldova"],["MC","Monaco"],["MN","Mongolia"],["ME","Montenegro"],["MS","Montserrat"],["MA","Morocco"],["MZ","Mozambique"],["MM","Myanmar"],["NA","Namibia"],["NR","Nauru"],["NP","Nepal"],["NL","Netherlands"],["NC","New Caledonia"],["NZ","New Zealand"],["NI","Nicaragua"],["NE","Niger"],["NG","Nigeria"],["NU","Niue"],["NF","Norfolk Island"],["KP","North Korea"],["MK","North Macedonia"],["MP","Northern Mariana Islands"],["NO","Norway"],["OM","Oman"],["PK","Pakistan"],["PW","Palau"],["PS","Palestine, State of"],["PA","Panama"],["PG","Papua New Guinea"],["PY","Paraguay"],["PE","Peru"],["PH","Philippines"],["PN","Pitcairn"],["PL","Poland"],["PT","Portugal"],["PR","Puerto Rico"],["QA","Qatar"],["RO","Romania"],["RU","Russian Federation"],["RW","Rwanda"],["RE","Réunion"],["BL","Saint Barthélemy"],["SH","Saint Helena, Ascension and Tristan da Cunha"],["KN","Saint Kitts and Nevis"],["LC","Saint Lucia"],["MF","Saint Martin (French part)"],["PM","Saint Pierre and Miquelon"],["VC","Saint Vincent and the Grenadines"],["WS","Samoa"],["SM","San Marino"],["ST","Sao Tome and Principe"],["SA","Saudi Arabia"],["SN","Senegal"],["RS","Serbia"],["SC","Seychelles"],["SL","Sierra Leone"],["SG","Singapore"],["SX","Sint Maarten (Dutch part)"],["SK","Slovakia"],["SI","Slovenia"],["SB","Solomon Islands"],["SO","Somalia"],["ZA","South Africa"],["GS","South Georgia and the South Sandwich Islands"],["KR","South Korea"],["SS","South Sudan"],["ES","Spain"],["LK","Sri Lanka"],["SD","Sudan"],["SR","Suriname"],["SJ","Svalbard and Jan Mayen"],["SE","Sweden"],["CH","Switzerland"],["SY","Syria"],["TW","Taiwan"],["TJ","Tajikistan"],["TZ","Tanzania"],["TH","Thailand"],["TL","Timor-Leste"],["TG","Togo"],["TK","Tokelau"],["TO","Tonga"],["TT","Trinidad and Tobago"],["TN","Tunisia"],["TM","Turkmenistan"],["TC","Turks and Caicos Islands"],["TV","Tuvalu"],["TR","Türkiye"],["UG","Uganda"],["UA","Ukraine"],["AE","United Arab Emirates"],["GB","United Kingdom"],["US","United States"],["UM","United States Minor Outlying Islands"],["UY","Uruguay"],["UZ","Uzbekistan"],["VU","Vanuatu"],["VE","Venezuela"],["VN","Vietnam"],["VG","Virgin Islands, British"],["VI","Virgin Islands, U.S."],["WF","Wallis and Futuna"],["EH","Western Sahara"],["YE","Yemen"],["ZM","Zambia"],["ZW","Zimbabwe"],["AX","Åland Islands"]];           // [[code, name], ...] sorted by name
  var ICAO = {"ABW":"AW","AFG":"AF","AGO":"AO","AIA":"AI","ALA":"AX","ALB":"AL","AND":"AD","ARE":"AE","ARG":"AR","ARM":"AM","ASM":"AS","ATA":"AQ","ATF":"TF","ATG":"AG","AUS":"AU","AUT":"AT","AZE":"AZ","BDI":"BI","BEL":"BE","BEN":"BJ","BES":"BQ","BFA":"BF","BGD":"BD","BGR":"BG","BHR":"BH","BHS":"BS","BIH":"BA","BLM":"BL","BLR":"BY","BLZ":"BZ","BMU":"BM","BOL":"BO","BRA":"BR","BRB":"BB","BRN":"BN","BTN":"BT","BVT":"BV","BWA":"BW","CAF":"CF","CAN":"CA","CCK":"CC","CHE":"CH","CHL":"CL","CHN":"CN","CIV":"CI","CMR":"CM","COD":"CD","COG":"CG","COK":"CK","COL":"CO","COM":"KM","CPV":"CV","CRI":"CR","CUB":"CU","CUW":"CW","CXR":"CX","CYM":"KY","CYP":"CY","CZE":"CZ","DEU":"DE","DJI":"DJ","DMA":"DM","DNK":"DK","DOM":"DO","DZA":"DZ","ECU":"EC","EGY":"EG","ERI":"ER","ESH":"EH","ESP":"ES","EST":"EE","ETH":"ET","FIN":"FI","FJI":"FJ","FLK":"FK","FRA":"FR","FRO":"FO","FSM":"FM","GAB":"GA","GBR":"GB","GEO":"GE","GGY":"GG","GHA":"GH","GIB":"GI","GIN":"GN","GLP":"GP","GMB":"GM","GNB":"GW","GNQ":"GQ","GRC":"GR","GRD":"GD","GRL":"GL","GTM":"GT","GUF":"GF","GUM":"GU","GUY":"GY","HKG":"HK","HMD":"HM","HND":"HN","HRV":"HR","HTI":"HT","HUN":"HU","IDN":"ID","IMN":"IM","IND":"IN","IOT":"IO","IRL":"IE","IRN":"IR","IRQ":"IQ","ISL":"IS","ISR":"IL","ITA":"IT","JAM":"JM","JEY":"JE","JOR":"JO","JPN":"JP","KAZ":"KZ","KEN":"KE","KGZ":"KG","KHM":"KH","KIR":"KI","KNA":"KN","KOR":"KR","KWT":"KW","LAO":"LA","LBN":"LB","LBR":"LR","LBY":"LY","LCA":"LC","LIE":"LI","LKA":"LK","LSO":"LS","LTU":"LT","LUX":"LU","LVA":"LV","MAC":"MO","MAF":"MF","MAR":"MA","MCO":"MC","MDA":"MD","MDG":"MG","MDV":"MV","MEX":"MX","MHL":"MH","MKD":"MK","MLI":"ML","MLT":"MT","MMR":"MM","MNE":"ME","MNG":"MN","MNP":"MP","MOZ":"MZ","MRT":"MR","MSR":"MS","MTQ":"MQ","MUS":"MU","MWI":"MW","MYS":"MY","MYT":"YT","NAM":"NA","NCL":"NC","NER":"NE","NFK":"NF","NGA":"NG","NIC":"NI","NIU":"NU","NLD":"NL","NOR":"NO","NPL":"NP","NRU":"NR","NZL":"NZ","OMN":"OM","PAK":"PK","PAN":"PA","PCN":"PN","PER":"PE","PHL":"PH","PLW":"PW","PNG":"PG","POL":"PL","PRI":"PR","PRK":"KP","PRT":"PT","PRY":"PY","PSE":"PS","PYF":"PF","QAT":"QA","REU":"RE","ROU":"RO","RUS":"RU","RWA":"RW","SAU":"SA","SDN":"SD","SEN":"SN","SGP":"SG","SGS":"GS","SHN":"SH","SJM":"SJ","SLB":"SB","SLE":"SL","SLV":"SV","SMR":"SM","SOM":"SO","SPM":"PM","SRB":"RS","SSD":"SS","STP":"ST","SUR":"SR","SVK":"SK","SVN":"SI","SWE":"SE","SWZ":"SZ","SXM":"SX","SYC":"SC","SYR":"SY","TCA":"TC","TCD":"TD","TGO":"TG","THA":"TH","TJK":"TJ","TKL":"TK","TKM":"TM","TLS":"TL","TON":"TO","TTO":"TT","TUN":"TN","TUR":"TR","TUV":"TV","TWN":"TW","TZA":"TZ","UGA":"UG","UKR":"UA","UMI":"UM","URY":"UY","USA":"US","UZB":"UZ","VAT":"VA","VCT":"VC","VEN":"VE","VGB":"VG","VIR":"VI","VNM":"VN","VUT":"VU","WLF":"WF","WSM":"WS","YEM":"YE","ZAF":"ZA","ZMB":"ZM","ZWE":"ZW","D":"DE","GBD":"GB","GBN":"GB","GBO":"GB","GBP":"GB","GBS":"GB","RKS":"XK","EUE":null,"UNO":null,"UNA":null,"UNK":"XK","XXA":null,"XXB":null,"XXC":null,"XXX":null,"XOM":null,"XPO":null,"UTO":null};           // ICAO 3-letter -> ISO-2 (or null)
  var script = document.currentScript;
  var BASE = (script && script.src ? script.src.replace(/[^/]*$/, '') : '/ocr/');
  var cfg = { apiBase: '', assetBase: BASE, authToken: null, headers: {} };

  // ---------------------------------------------------------------- MRZ
  var TO_DIGIT = { O: '0', Q: '0', D: '0', U: '0', I: '1', L: '1', J: '1', T: '7', Z: '2', S: '5', B: '8', G: '6', A: '4', '<': '0' };
  var TO_LETTER = { '0': 'O', '1': 'I', '2': 'Z', '4': 'A', '5': 'S', '6': 'G', '7': 'T', '8': 'B' };
  var SWAP = { '0': 'O', O: '0', '1': 'I', I: '1', '8': 'B', B: '8', '5': 'S', S: '5', '2': 'Z', Z: '2', '6': 'G', G: '6', D: '0', Q: '0' };
  function map(s, t) { var o = ''; for (var i = 0; i < s.length; i++) o += t[s[i]] !== undefined ? t[s[i]] : s[i]; return o; }
  function check(v) {
    var w = [7, 3, 1], sum = 0;
    for (var i = 0; i < v.length; i++) {
      var c = v[i], n = c >= '0' && c <= '9' ? +c : (c >= 'A' && c <= 'Z' ? c.charCodeAt(0) - 55 : 0);
      sum += n * w[i % 3];
    }
    return String(sum % 10);
  }
  function fit(s) { s = s + '<'.repeat(44); return s.slice(0, 44); }
  function clean(s) { return String(s).toUpperCase().replace(/[^A-Z0-9<]/g, ''); }
  function lines(text) {
    var out = [];
    String(text || '').toUpperCase().replace(/[«‹≪〈＜﹤]/g, '<').split(/\r?\n/).forEach(function (raw) {
      var l = clean(raw);
      if (l.length < 28) return;
      var p = l.indexOf('P');
      if (l.length >= 80 && p > -1 && p < 4) { out.push(l.substr(p, 44)); out.push(l.substr(p + 44)); return; }
      out.push(l);
    });
    return out;
  }
  function date(s, future) {
    if (!/^\d{6}$/.test(s)) return null;
    var yy = +s.slice(0, 2), mm = +s.slice(2, 4), dd = +s.slice(4, 6), now = new Date().getFullYear() % 100;
    var y = future ? 2000 + yy : (yy > now ? 1900 + yy : 2000 + yy);
    var d = new Date(Date.UTC(y, mm - 1, dd));
    if (d.getUTCMonth() !== mm - 1 || d.getUTCDate() !== dd) return null;
    return y + '-' + String(mm).padStart(2, '0') + '-' + String(dd).padStart(2, '0');
  }
  function repairNumber(n, c) {
    if (check(n) === c) return n;
    var pos = [];
    for (var i = 0; i < 9; i++) if (SWAP[n[i]]) pos.push(i);
    function sw(s, i) { return s.slice(0, i) + SWAP[s[i]] + s.slice(i + 1); }
    for (var a = 0; a < pos.length; a++) { var t = sw(n, pos[a]); if (check(t) === c) return t; }
    return n;
  }
  function line2(l) {
    var sex = l[20]; sex = 'MFX'.indexOf(sex) > -1 ? sex : ({ H: 'M', N: 'M', E: 'F', P: 'F' })[sex] || '<';
    var raw = l.slice(0, 9), num = repairNumber(raw, map(l[9], TO_DIGIT));
    var nat = map(l.slice(10, 13), TO_LETTER), dob = map(l.slice(13, 19), TO_DIGIT), exp = map(l.slice(21, 27), TO_DIGIT);
    var personal = l.slice(28, 42), pc = l[42] === '<' ? '<' : map(l[42], TO_DIGIT);
    var full = num + map(l[9], TO_DIGIT) + nat + dob + map(l[19], TO_DIGIT) + sex + exp + map(l[27], TO_DIGIT) + personal + pc + map(l[43], TO_DIGIT);
    var filler = personal.replace(/</g, '') === '';
    var checks = {
      passport_number: check(num) === full[9],
      dob: check(dob) === full[19] && !!date(dob, false),
      expiry: check(exp) === full[27] && !!date(exp, true),
      personal_number: filler ? (pc === '<' || pc === '0') : check(personal) === pc,
      composite: check(full.slice(0, 10) + full.slice(13, 20) + full.slice(21, 43)) === full[43]
    };
    var passed = 0; for (var k in checks) if (checks[k]) passed++;
    return { line: full, repaired: num !== raw || /^</.test(raw), number: num.replace(/</g, ''), nat: nat, dob: date(dob, false), exp: date(exp, true), sex: sex, checks: checks, passed: passed };
  }
  function parseLines(a, b) {
    a = clean(a); b = clean(b);
    var p = a.indexOf('P');
    // "P<" sometimes gets lost at the edge; accept a line that starts with a country code + name.
    var lost = false;
    if ((p < 0 || p > 3) && /^[A-Z<]{3}[A-Z]/.test(a) && a.slice(0, 3).replace(/<+$/, '') in ICAO) { a = 'P<' + a; p = 0; lost = true; }
    if (p < 0 || p > 3) return null;
    a = fit(a.slice(p));
    var names = a.slice(5).replace(/(<[<KCEL]{2,}|[KC]{3,})$/, function (m) { return '<'.repeat(m.length); }).replace(/<[KC](?=<)/g, '<<');
    a = a.slice(0, 5) + map(names, { '0': 'O', '1': 'I', '5': 'S', '8': 'B', '2': 'Z', '6': 'G' });
    var best = null, tries = [];
    for (var off = 0; off <= Math.min(6, Math.max(0, b.length - 40)); off++) tries.push(b.slice(off));
    // Line it up on nationality + birth date + sex + expiry when characters were lost or added in front.
    var D = '[0-9OIDQSBZGTUL]', anchor = new RegExp('[A-Z0-9<]{3}' + D + '{7}[MFX<HNEP]' + D + '{7}').exec(b);
    if (anchor && anchor.index !== 10) tries.push(anchor.index < 10 ? '<'.repeat(10 - anchor.index) + b : b.slice(anchor.index - 10));
    tries.forEach(function (t) { var c = line2(fit(t)); if (!best || c.passed > best.passed || (c.passed === best.passed && best.repaired && !c.repaired)) best = c; });
    if (!best || (!best.dob && !best.exp)) return null;
    var parts = a.slice(5).split('<<'), issuer = map(a.slice(2, 5), TO_LETTER).replace(/<+$/, ''), nat = best.nat.replace(/<+$/, '');
    var hard = ['passport_number', 'dob', 'expiry', 'composite'].filter(function (k) { return best.checks[k]; }).length;
    return {
      mrz: [a, best.line],
      score: hard * 10 + (issuer in ICAO ? 2 : 0) + (nat in ICAO ? 2 : 0) - (best.repaired || lost ? 5 : 0),
      // A number that had to be patched (look-alike swap or lost characters) is never "verified".
      verified: hard === 4 && !best.repaired && !lost && best.checks.personal_number && issuer in ICAO && nat in ICAO,
      uncertain: best.repaired ? ['passport_number'] : [],
      fields: {
        last_name: parts[0].replace(/</g, ' ').replace(/\s+/g, ' ').trim(),
        first_name: parts.slice(1).join(' ').replace(/</g, ' ').replace(/\s+/g, ' ').trim(),
        passport_number: best.number, dob: best.dob, passport_expiry_date: best.exp,
        gender: ({ M: 'male', F: 'female', X: 'other' })[best.sex] || null,
        issuing_country: ICAO[issuer] || null, nationality: ICAO[nat] || null
      }
    };
  }
  function parseText(text) {
    var ls = lines(text), best = null;
    for (var i = 0; i < ls.length - 1; i++) {
      var p = ls[i].indexOf('P');
      if ((ls[i].match(/</g) || []).length < 2) continue;
      if ((p < 0 || p > 3) && !(ls[i].slice(0, 3).replace(/<+$/, '') in ICAO)) continue;
      for (var j = i + 1; j <= Math.min(i + 2, ls.length - 1); j++) {
        var r = parseLines(ls[i], ls[j]);
        if (r && (!best || r.score > best.score)) best = r;
      }
    }
    return best;
  }

  // ---------------------------------------------------------- loading
  var loaded = {};
  function loadScript(src) {
    return loaded[src] || (loaded[src] = new Promise(function (ok, fail) {
      var s = document.createElement('script'); s.src = src; s.async = true; s.crossOrigin = 'anonymous';
      s.onload = ok; s.onerror = function () { delete loaded[src]; fail(new Error('Could not load the passport reader. Check your connection and try again.')); };
      document.head.appendChild(s);
    }));
  }
  var workerP = null;
  function worker(progress) {
    if (!workerP) {
      workerP = loadScript(cfg.assetBase + 'tesseract.min.js').then(function () {
        return root.Tesseract.createWorker('eng', 1, {
          workerPath: cfg.assetBase + 'worker.min.js', corePath: cfg.assetBase + 'core', langPath: cfg.assetBase + 'lang',
          workerBlobURL: true, gzip: true,
          logger: function (m) { if (progress && m && typeof m.progress === 'number') progress(m.status, m.progress); }
        });
      });
      workerP.catch(function () { workerP = null; });
    }
    return workerP;
  }
  var pdfP = null;
  function pdfjs() {
    if (!pdfP) {
      pdfP = import(/* webpackIgnore: true */ cfg.assetBase + 'pdf/pdf.min.mjs').then(function (m) {
        m.GlobalWorkerOptions.workerSrc = cfg.assetBase + 'pdf/pdf.worker.min.mjs';
        return m;
      });
      pdfP.catch(function () { pdfP = null; });
    }
    return pdfP;
  }

  // ----------------------------------------------------------- images
  function canvasOf(w, h) { var c = document.createElement('canvas'); c.width = Math.max(1, Math.round(w)); c.height = Math.max(1, Math.round(h)); return c; }
  function scaleTo(src, maxSide) {
    var w = src.width, h = src.height, k = Math.min(1, maxSide / Math.max(w, h));
    var c = canvasOf(w * k, h * k); c.getContext('2d').drawImage(src, 0, 0, c.width, c.height); return c;
  }
  function imageFromFile(file) {
    if (root.createImageBitmap) {
      return createImageBitmap(file).catch(function () { return imgTag(file); });
    }
    return imgTag(file);
  }
  function imgTag(file) {
    return new Promise(function (ok, fail) {
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () { ok(img); setTimeout(function () { URL.revokeObjectURL(url); }, 1000); };
      img.onerror = function () { URL.revokeObjectURL(url); fail(new Error('This photo format cannot be opened here. Please upload a JPG, PNG or PDF.')); };
      img.src = url;
    });
  }
  function isPdf(file) { return /pdf$/i.test(file.type) || /\.pdf$/i.test(file.name || ''); }
  // Returns one canvas per page to read (an image is one page; a PDF up to 2).
  function pages(file) {
    if (isPdf(file)) {
      return pdfjs().then(function (lib) {
        return file.arrayBuffer().then(function (buf) {
          return lib.getDocument({ data: buf, wasmUrl: cfg.assetBase + 'pdf/wasm/', isEvalSupported: false }).promise;
        });
      }).then(function (doc) {
        var out = [], n = Math.min(2, doc.numPages), chain = Promise.resolve();
        for (var i = 1; i <= n; i++) (function (i) {
          chain = chain.then(function () { return doc.getPage(i); }).then(function (page) {
            var v = page.getViewport({ scale: 1 }), k = 2200 / Math.max(v.width, v.height);
            var vp = page.getViewport({ scale: k }), c = canvasOf(vp.width, vp.height), ctx = c.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
            return page.render({ canvasContext: ctx, viewport: vp }).promise.then(function () { out.push(c); });
          });
        })(i);
        return chain.then(function () { return out; });
      }).catch(function (e) { throw new Error(e && /password/i.test(e.message) ? 'This PDF is password-protected. Please upload one without a password.' : 'This PDF could not be opened. Please try a photo instead.'); });
    }
    return imageFromFile(file).then(function (img) { return [scaleTo(img, 2200)]; });
  }
  function rotate(src, deg) {
    if (!deg) return src;
    var side = deg % 180 !== 0, c = canvasOf(side ? src.height : src.width, side ? src.width : src.height), x = c.getContext('2d');
    x.translate(c.width / 2, c.height / 2); x.rotate(deg * Math.PI / 180); x.drawImage(src, -src.width / 2, -src.height / 2); return c;
  }
  // A horizontal band of the page, enlarged and turned into high-contrast grey.
  function band(src, y0, y1) {
    var h = Math.round(src.height * (y1 - y0)), k = Math.min(3, 1800 / src.width);
    var c = canvasOf(src.width * k, h * k), x = c.getContext('2d');
    x.drawImage(src, 0, Math.round(src.height * y0), src.width, h, 0, 0, c.width, c.height);
    var img = x.getImageData(0, 0, c.width, c.height), d = img.data, sum = 0;
    for (var i = 0; i < d.length; i += 4) { var g = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2]; d[i] = g; sum += g; }
    var mean = sum / (d.length / 4);
    for (i = 0; i < d.length; i += 4) { var v = (d[i] - mean) * 1.6 + 150; v = v < 0 ? 0 : v > 255 ? 255 : v; d[i] = d[i + 1] = d[i + 2] = v; }
    x.putImageData(img, 0, 0); return c;
  }

  /**
   * Reads a passport file on this device.
   * Resolves { text, mrz (parsed or null), preview (canvas) }.
   */
  function read(file, onProgress) {
    var say = function (label, p) { if (onProgress) try { onProgress(label, p); } catch (e) {} };
    say('Opening your file', 0.02);
    return pages(file).then(function (pgs) {
      return worker(function (status, p) { if (/loading|initializ/i.test(status)) say('Getting the reader ready', 0.05 + p * 0.15); }).then(function (w) {
        var allText = '', best = null, step = 0, total = pgs.length * 6;
        var tick = function (label) { step++; say(label, 0.2 + 0.8 * Math.min(1, step / total)); };
        var good = function () { return best && best.score >= 40; };
        total = pgs.length * 9;
        var chain = Promise.resolve();
        pgs.forEach(function (pg) {
          chain = chain.then(function () {
            if (good()) return;
            return w.setParameters({ tessedit_pageseg_mode: '3', tessedit_char_whitelist: '' })
              .then(function () { tick('Reading the photo page'); return w.recognize(pg); })
              .then(function (r) {
                allText += '\n' + r.data.text;
                var m = parseText(r.data.text); if (m && (!best || m.score > best.score)) best = m;
                if (good()) return;
                return w.setParameters({ tessedit_pageseg_mode: '6', tessedit_char_whitelist: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<' }).then(function () {
                  // [rotation, band top, band bottom]; a null band = whole page with layout analysis.
                  var tries = [[0, 0.5, 1], [0, 0.25, 0.8], [180, 0.5, 1], [90, 0.5, 1], [270, 0.5, 1], [90, null], [270, null], [180, null]], c2 = Promise.resolve();
                  tries.forEach(function (t) {
                    c2 = c2.then(function () {
                      if (good()) return;
                      tick('Looking for the code strip');
                      var img = t[1] === null ? scaleTo(rotate(pg, t[0]), 2000) : band(rotate(pg, t[0]), t[1], t[2]);
                      return w.setParameters({ tessedit_pageseg_mode: t[1] === null ? '3' : '6' }).then(function () { return w.recognize(img); }).then(function (r2) {
                        var m2 = parseText(r2.data.text);
                        if (m2 && (!best || m2.score > best.score)) { best = m2; best.rot = t[0]; best.full = t[1] === null; allText += '\n' + r2.data.text; }
                      });
                    });
                  });
                  // Turned photo: read the whole page the right way up too, for the date of issue.
                  return c2.then(function () {
                    if (!best || !best.rot || best.full) return;
                    tick('Reading the date of issue');
                    return w.setParameters({ tessedit_pageseg_mode: '3', tessedit_char_whitelist: '' })
                      .then(function () { return w.recognize(scaleTo(rotate(pg, best.rot), 2000)); })
                      .then(function (r3) { allText += '\n' + r3.data.text; });
                  });
                });
              });
          });
        });
        return chain.then(function () { say('Done', 1); return { text: allText.slice(0, 18000), mrz: best, preview: pgs[0] }; });
      });
    });
  }

  // ----------------------------------------------------------- server
  function headers(extra) {
    var h = { Accept: 'application/json' }, k;
    for (k in cfg.headers) h[k] = cfg.headers[k];
    // Bot check pass from the page (website/portal: bot-check.js).
    var bot = window.FMTBot ? window.FMTBot.headers() : {};
    for (k in bot) h[k] = bot[k];
    var t = typeof cfg.authToken === 'function' ? cfg.authToken() : cfg.authToken;
    if (t) h.Authorization = 'Bearer ' + t;
    for (k in extra || {}) if (extra[k]) h[k] = extra[k];
    return h;
  }
  function api(method, path, body, extra, retried) {
    return fetch(cfg.apiBase.replace(/\/$/, '') + path, { method: method, headers: headers(extra), body: body, credentials: 'omit' }).then(function (r) {
      if (r.status === 204) return null;
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!retried && window.FMTBot && window.FMTBot.isBotCheck(r.status, j)) {
          return window.FMTBot.refresh().then(function (p) { if (!p) throw new Error((j && j.message) || 'Please try again.'); return api(method, path, body, extra, true); });
        }
        if (!r.ok) {
          var msg = (j && (j.message || (j.errors && Object.values(j.errors)[0][0]))) || 'Upload failed. Please try again.';
          throw new Error(msg);
        }
        return j;
      });
    });
  }
  // What goes to the server: photos re-encoded as JPEG (smaller, and without
  // location/camera metadata); PDFs as they are.
  function uploadable(file, preview) {
    // A PDF goes up as read, copied into memory first: a disk-backed File can be
    // dropped from the request body by some WebViews and network proxies.
    if (isPdf(file)) return file.arrayBuffer().then(function (b) { return new File([b], file.name || 'passport.pdf', { type: 'application/pdf' }); });
    return new Promise(function (ok) {
      var c = scaleTo(preview, 2400);
      c.toBlob(function (b) { ok(b ? new File([b], 'passport.jpg', { type: 'image/jpeg' }) : file); }, 'image/jpeg', 0.88);
    });
  }
  function upload(file, result, opts) {
    return uploadable(file, result.preview).then(function (f) {
      if (f.size > 8 * 1024 * 1024) throw new Error('This file is larger than 8 MB. Please upload a smaller photo or PDF.');
      var fd = new FormData();
      fd.append('file', f);
      fd.append('ocr_text', result.text || '');
      if (opts.module) fd.append('module', opts.module);
      if (opts.travelDate) fd.append('travel_date', opts.travelDate);
      return api('POST', '/passport-scans', fd);
    });
  }

  // --------------------------------------------------------------- UI
  var CSS = '.fpp{--fpp-brand:var(--fmt-brand,#0f766e);font:14px/1.45 inherit;color:#0f172a;border:1px dashed #94a3b8;border-radius:12px;background:#f8fafc;padding:12px;margin:6px 0;box-sizing:border-box;max-width:100%}' +
    '.fpp *{box-sizing:border-box}.fpp-row{display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap}' +
    '.fpp-t{font-weight:700;font-size:14px}.fpp-s{font-size:12px;color:#64748b;margin-top:2px}' +
    '.fpp-b{appearance:none;border:1px solid var(--fpp-brand);background:#fff;color:var(--fpp-brand);border-radius:10px;padding:9px 14px;font-weight:600;font-size:14px;cursor:pointer;min-height:40px}' +
    '.fpp-b.p{background:var(--fpp-brand);color:#fff}.fpp-b:disabled{opacity:.55;cursor:default}.fpp-b.l{border-color:transparent;background:none;color:#64748b;padding:9px 6px}' +
    '.fpp-bar{height:6px;background:#e2e8f0;border-radius:6px;overflow:hidden;margin-top:8px}.fpp-bar i{display:block;height:100%;background:var(--fpp-brand);width:0;transition:width .3s}' +
    '.fpp-msg{font-size:12.5px;margin-top:8px;border-radius:8px;padding:8px 10px}.fpp-msg.ok{background:#ecfdf5;color:#065f46}.fpp-msg.warn{background:#fffbeb;color:#92400e}.fpp-msg.err{background:#fef2f2;color:#991b1b}' +
    '.fpp-msg ul{margin:4px 0 0 16px;padding:0}' +
    '.fpp-g{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px;margin-top:10px}' +
    '.fpp-f label{display:flex;justify-content:space-between;gap:6px;font-size:12px;font-weight:600;color:#334155;margin-bottom:3px}' +
    '.fpp-f input,.fpp-f select{width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:8px 10px;font-size:14px;background:#fff;color:#0f172a;min-height:40px}' +
    '.fpp-f input:focus,.fpp-f select:focus{outline:2px solid var(--fpp-brand);outline-offset:0}' +
    '.fpp-k{font-size:11px;font-weight:600;border-radius:999px;padding:1px 7px;white-space:nowrap}.fpp-k.ok{background:#d1fae5;color:#065f46}.fpp-k.chk{background:#fef3c7;color:#92400e}.fpp-k.ed{background:#e0e7ff;color:#3730a3}' +
    '.fpp-d{font-size:11.5px;color:#b45309;margin-top:3px}.fpp-th{width:72px;height:52px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0;background:#fff}' +
    '.fpp-done{display:flex;gap:10px;align-items:center}.fpp-act{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;justify-content:flex-end}' +
    // Sized by the box, not the screen: the box often sits in a narrow column.
    '.fpp{container-type:inline-size}.fpp-b{white-space:nowrap}' +
    '@container (max-width:460px){.fpp-g{grid-template-columns:1fr}.fpp-act .fpp-b{flex:1 1 auto}.fpp-f label{flex-wrap:wrap}}' +
    '@supports not (container-type:inline-size){@media (max-width:520px){.fpp-g{grid-template-columns:1fr}.fpp-act .fpp-b{flex:1 1 auto}}}';
  function css() {
    if (document.getElementById('fpp-css')) return;
    var s = document.createElement('style'); s.id = 'fpp-css'; s.textContent = CSS; document.head.appendChild(s);
  }
  function el(tag, attrs, kids) {
    var e = document.createElement(tag), k;
    for (k in attrs || {}) {
      if (k === 'class') e.className = attrs[k]; else if (k === 'text') e.textContent = attrs[k];
      else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), attrs[k]); else if (attrs[k] !== null && attrs[k] !== undefined) e.setAttribute(k, attrs[k]);
    }
    (kids || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return e;
  }
  var FIELDS = [
    ['first_name', 'First & middle name', 'text'], ['last_name', 'Last name (surname)', 'text'], ['passport_number', 'Passport number', 'text'],
    ['dob', 'Date of birth', 'date'], ['gender', 'Gender', 'gender'], ['passport_issue_date', 'Date of issue', 'date'],
    ['passport_expiry_date', 'Date of expiry', 'date'], ['issuing_country', 'Issuing country', 'country'], ['nationality', 'Nationality', 'country']
  ];
  // Which MRZ check proves which field.
  var PROOF = { passport_number: ['passport_number'], dob: ['dob'], passport_expiry_date: ['expiry'], first_name: ['composite'], last_name: ['composite'],
    gender: ['composite'], issuing_country: ['issuing_country'], nationality: ['nationality'] };

  /**
   * Mounts the full widget (upload button → reading → review & edit → confirmed)
   * into `node`. opts: { module, travelDate, title, hint, onConfirm(fields, scan), onRemove(), initial }
   * Returns { destroy() }.
   */
  function mount(node, opts) {
    css();
    opts = opts || {};
    var box = el('div', { class: 'fpp', 'data-fpp': '' }), state = { scan: null, token: null, file: null, thumb: null };
    node.innerHTML = ''; node.appendChild(box);
    // The box often sits inside a booking form: Enter in a field must not submit it.
    box.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target && e.target.tagName === 'INPUT') e.preventDefault(); });
    var input = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/heic,image/heif,application/pdf,.pdf,.heic', style: 'display:none', 'data-fpp-file': '' });
    input.addEventListener('change', function () { var f = input.files && input.files[0]; input.value = ''; if (f) start(f); });

    function idle(msg, kind) {
      box.innerHTML = '';
      box.appendChild(el('div', { class: 'fpp-row' }, [
        el('div', {}, [
          el('div', { class: 'fpp-t', text: opts.title || 'Upload passport (optional)' }),
          el('div', { class: 'fpp-s', text: opts.hint || 'Photo or PDF of the photo page, any country. We read it and fill in the details for you to check.' })
        ]),
        el('button', { type: 'button', class: 'fpp-b', 'data-fpp-pick': '', onclick: function () { input.click(); } }, ['Upload passport'])
      ]));
      box.appendChild(input);
      if (msg) box.appendChild(el('div', { class: 'fpp-msg ' + (kind || 'err'), text: msg }));
    }
    function busy(label, p) {
      box.innerHTML = '';
      var bar = el('i'); bar.style.width = Math.round((p || 0) * 100) + '%';
      box.appendChild(el('div', { class: 'fpp-t', text: (label || 'Reading your passport') + '…' }));
      box.appendChild(el('div', { class: 'fpp-s', text: 'This runs on your device and takes a few seconds.' }));
      box.appendChild(el('div', { class: 'fpp-bar' }, [bar]));
    }
    function start(file) {
      if (file.size > 20 * 1024 * 1024) { idle('This file is too large. Please choose a photo or PDF under 20 MB.'); return; }
      state.file = file;
      busy('Opening your file', 0);
      var result;
      read(file, busy).then(function (r) {
        result = r;
        state.thumb = r.preview ? scaleTo(r.preview, 240).toDataURL('image/jpeg', 0.7) : null;
        busy('Checking the details', 0.98);
        return upload(file, r, opts);
      }).then(function (res) {
        state.scan = res.data; state.token = res.token || null;
        review();
      }).catch(function (e) { idle((e && e.message) || 'Something went wrong. Please try again or type the details.'); });
    }
    function proved(key) {
      var s = state.scan, ch = (s && s.checks) || {}, need = PROOF[key];
      if (s && (s.uncertain || []).indexOf(key) > -1) return false;
      return !!(need && s && s.status !== 'unreadable' && need.every(function (k) { return ch[k]; }));
    }
    function review() {
      var s = state.scan, f = s.fields || {}, ex = s.extracted || {};
      box.innerHTML = '';
      var head = el('div', { class: 'fpp-row' }, [
        el('div', { class: 'fpp-done' }, [
          state.thumb ? el('img', { class: 'fpp-th', src: state.thumb, alt: 'Your passport' }) : null,
          el('div', {}, [
            el('div', { class: 'fpp-t', text: 'Check your passport details' }),
            el('div', { class: 'fpp-s', text: 'Compare each field with your passport and correct anything that is wrong.' })
          ])
        ])
      ]);
      box.appendChild(head);
      var status = s.status === 'verified' ? ['ok', 'We read the code strip on your passport and every check passed.']
        : s.status === 'needs_review' ? ['warn', 'We read your passport, but some parts need a careful look.']
          : ['err', 'We could not read the code strip. Please type the details below.'];
      var msg = el('div', { class: 'fpp-msg ' + status[0] }, [status[1]]);
      if ((s.warnings || []).length) msg.appendChild(el('ul', {}, s.warnings.map(function (w) { return el('li', { text: w }); })));
      box.appendChild(msg);
      var grid = el('div', { class: 'fpp-g' }), inputs = {};
      FIELDS.forEach(function (d) {
        var key = d[0], val = f[key] == null ? '' : String(f[key]), orig = ex[key] == null ? '' : String(ex[key]), inp;
        if (d[2] === 'country') {
          inp = el('select', { name: key }, [el('option', { value: '', text: 'Select' })].concat(ISO2.map(function (c) { return el('option', { value: c[0], text: c[1] }); })));
        } else if (d[2] === 'gender') {
          inp = el('select', { name: key }, [['', 'Select'], ['male', 'Male'], ['female', 'Female'], ['other', 'Other / X']].map(function (o) { return el('option', { value: o[0], text: o[1] }); }));
        } else {
          inp = el('input', { name: key, type: d[2], autocomplete: 'off', spellcheck: 'false' });
          if (key === 'passport_number') inp.style.textTransform = 'uppercase';
        }
        inp.value = val;
        var badge = el('span'), diff = el('div', { class: 'fpp-d' });
        function upd() {
          var now = inp.value.trim(), same = now.toUpperCase() === orig.toUpperCase();
          if (orig && !same) { badge.className = 'fpp-k ed'; badge.textContent = 'Edited'; }
          else if (proved(key) && now) { badge.className = 'fpp-k ok'; badge.textContent = '✓ Matches passport'; }
          else if (now) { badge.className = 'fpp-k chk'; badge.textContent = 'Please check'; }
          else { badge.className = ''; badge.textContent = ''; }
          diff.textContent = orig && !same && proved(key) && key !== 'first_name' && key !== 'last_name' ? 'Your passport code says ' + orig + '.' : '';
        }
        inp.addEventListener('input', upd); inp.addEventListener('change', upd); upd();
        inputs[key] = inp;
        grid.appendChild(el('div', { class: 'fpp-f' }, [el('label', {}, [el('span', { text: d[1] }), badge]), inp, diff]));
      });
      box.appendChild(grid);
      var err = el('div');
      box.appendChild(err);
      var ok = el('button', { type: 'button', class: 'fpp-b p', 'data-fpp-confirm': '' }, ['Use these details']);
      ok.addEventListener('click', function () {
        var out = {};
        FIELDS.forEach(function (d) { var v = inputs[d[0]].value.trim(); out[d[0]] = v === '' ? null : (d[0] === 'passport_number' ? v.toUpperCase().replace(/\s+/g, '') : v); });
        if (!out.first_name && !out.last_name) { err.className = 'fpp-msg err'; err.textContent = 'Please enter the name as printed on the passport.'; return; }
        if (out.passport_issue_date && out.passport_expiry_date && out.passport_issue_date >= out.passport_expiry_date) { err.className = 'fpp-msg err'; err.textContent = 'The date of issue must be before the date of expiry.'; return; }
        ok.disabled = true; ok.textContent = 'Saving…';
        api('PATCH', '/passport-scans/' + s.id, JSON.stringify(out), { 'Content-Type': 'application/json', 'X-Passport-Token': state.token }).then(function (res) {
          state.scan = res.data; done(out);
          if (opts.onConfirm) opts.onConfirm(out, state.scan);
        }).catch(function (e) { ok.disabled = false; ok.textContent = 'Use these details'; err.className = 'fpp-msg err'; err.textContent = e.message; });
      });
      box.appendChild(el('div', { class: 'fpp-act' }, [
        el('button', { type: 'button', class: 'fpp-b l', onclick: remove }, ['Remove upload']),
        el('button', { type: 'button', class: 'fpp-b', onclick: function () { input.click(); } }, ['Upload again']), ok, input
      ]));
      box.appendChild(el('div', { class: 'fpp-s', style: 'margin-top:8px', text: 'Your passport is stored encrypted, seen only by you and our support team, and deleted automatically after your trip.' }));
    }
    function done(out) {
      box.innerHTML = '';
      box.appendChild(el('div', { class: 'fpp-row', 'data-fpp-done': '' }, [
        el('div', { class: 'fpp-done' }, [
          state.thumb ? el('img', { class: 'fpp-th', src: state.thumb, alt: 'Your passport' }) : null,
          el('div', {}, [
            el('div', { class: 'fpp-t', text: '✓ Passport details added' }),
            el('div', { class: 'fpp-s', text: [out.first_name, out.last_name].filter(Boolean).join(' ') + (out.passport_number ? ' · ' + out.passport_number : '') + '. You can still edit these details on the form.' })
          ])
        ]),
        el('div', {}, [el('button', { type: 'button', class: 'fpp-b l', onclick: review }, ['Review again']), el('button', { type: 'button', class: 'fpp-b l', onclick: remove }, ['Remove'])])
      ]));
    }
    function remove() {
      var s = state.scan;
      state.scan = null;
      if (s) api('DELETE', '/passport-scans/' + s.id, null, { 'X-Passport-Token': state.token }).catch(function () {});
      idle();
      if (opts.onRemove) opts.onRemove();
    }
    idle();
    return { destroy: function () { node.innerHTML = ''; }, scan: function () { return state.scan; } };
  }

  root.FmtPassport = {
    version: 1,
    configure: function (o) { for (var k in o || {}) cfg[k] = o[k]; if (cfg.assetBase && !/\/$/.test(cfg.assetBase)) cfg.assetBase += '/'; return root.FmtPassport; },
    parseText: parseText, check: check, read: read, upload: upload, mount: mount,
    countries: ISO2
  };
})(window);
