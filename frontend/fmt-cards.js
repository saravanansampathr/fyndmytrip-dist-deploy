/* QR Code Generator for JavaScript 1.4.4, (c) 2009 Kazuhiko Arase, MIT licence (vendor/qrcode.js). */
(function(){var define,exports,module;
//---------------------------------------------------------------------
//
// QR Code Generator for JavaScript
//
// Copyright (c) 2009 Kazuhiko Arase
//
// URL: http://www.d-project.com/
//
// Licensed under the MIT license:
//  http://www.opensource.org/licenses/mit-license.php
//
// The word 'QR Code' is registered trademark of
// DENSO WAVE INCORPORATED
//  http://www.denso-wave.com/qrcode/faqpatent-e.html
//
//---------------------------------------------------------------------

var qrcode = function() {

  //---------------------------------------------------------------------
  // qrcode
  //---------------------------------------------------------------------

  /**
   * qrcode
   * @param typeNumber 1 to 40
   * @param errorCorrectionLevel 'L','M','Q','H'
   */
  var qrcode = function(typeNumber, errorCorrectionLevel) {

    var PAD0 = 0xEC;
    var PAD1 = 0x11;

    var _typeNumber = typeNumber;
    var _errorCorrectionLevel = QRErrorCorrectionLevel[errorCorrectionLevel];
    var _modules = null;
    var _moduleCount = 0;
    var _dataCache = null;
    var _dataList = [];

    var _this = {};

    var makeImpl = function(test, maskPattern) {

      _moduleCount = _typeNumber * 4 + 17;
      _modules = function(moduleCount) {
        var modules = new Array(moduleCount);
        for (var row = 0; row < moduleCount; row += 1) {
          modules[row] = new Array(moduleCount);
          for (var col = 0; col < moduleCount; col += 1) {
            modules[row][col] = null;
          }
        }
        return modules;
      }(_moduleCount);

      setupPositionProbePattern(0, 0);
      setupPositionProbePattern(_moduleCount - 7, 0);
      setupPositionProbePattern(0, _moduleCount - 7);
      setupPositionAdjustPattern();
      setupTimingPattern();
      setupTypeInfo(test, maskPattern);

      if (_typeNumber >= 7) {
        setupTypeNumber(test);
      }

      if (_dataCache == null) {
        _dataCache = createData(_typeNumber, _errorCorrectionLevel, _dataList);
      }

      mapData(_dataCache, maskPattern);
    };

    var setupPositionProbePattern = function(row, col) {

      for (var r = -1; r <= 7; r += 1) {

        if (row + r <= -1 || _moduleCount <= row + r) continue;

        for (var c = -1; c <= 7; c += 1) {

          if (col + c <= -1 || _moduleCount <= col + c) continue;

          if ( (0 <= r && r <= 6 && (c == 0 || c == 6) )
              || (0 <= c && c <= 6 && (r == 0 || r == 6) )
              || (2 <= r && r <= 4 && 2 <= c && c <= 4) ) {
            _modules[row + r][col + c] = true;
          } else {
            _modules[row + r][col + c] = false;
          }
        }
      }
    };

    var getBestMaskPattern = function() {

      var minLostPoint = 0;
      var pattern = 0;

      for (var i = 0; i < 8; i += 1) {

        makeImpl(true, i);

        var lostPoint = QRUtil.getLostPoint(_this);

        if (i == 0 || minLostPoint > lostPoint) {
          minLostPoint = lostPoint;
          pattern = i;
        }
      }

      return pattern;
    };

    var setupTimingPattern = function() {

      for (var r = 8; r < _moduleCount - 8; r += 1) {
        if (_modules[r][6] != null) {
          continue;
        }
        _modules[r][6] = (r % 2 == 0);
      }

      for (var c = 8; c < _moduleCount - 8; c += 1) {
        if (_modules[6][c] != null) {
          continue;
        }
        _modules[6][c] = (c % 2 == 0);
      }
    };

    var setupPositionAdjustPattern = function() {

      var pos = QRUtil.getPatternPosition(_typeNumber);

      for (var i = 0; i < pos.length; i += 1) {

        for (var j = 0; j < pos.length; j += 1) {

          var row = pos[i];
          var col = pos[j];

          if (_modules[row][col] != null) {
            continue;
          }

          for (var r = -2; r <= 2; r += 1) {

            for (var c = -2; c <= 2; c += 1) {

              if (r == -2 || r == 2 || c == -2 || c == 2
                  || (r == 0 && c == 0) ) {
                _modules[row + r][col + c] = true;
              } else {
                _modules[row + r][col + c] = false;
              }
            }
          }
        }
      }
    };

    var setupTypeNumber = function(test) {

      var bits = QRUtil.getBCHTypeNumber(_typeNumber);

      for (var i = 0; i < 18; i += 1) {
        var mod = (!test && ( (bits >> i) & 1) == 1);
        _modules[Math.floor(i / 3)][i % 3 + _moduleCount - 8 - 3] = mod;
      }

      for (var i = 0; i < 18; i += 1) {
        var mod = (!test && ( (bits >> i) & 1) == 1);
        _modules[i % 3 + _moduleCount - 8 - 3][Math.floor(i / 3)] = mod;
      }
    };

    var setupTypeInfo = function(test, maskPattern) {

      var data = (_errorCorrectionLevel << 3) | maskPattern;
      var bits = QRUtil.getBCHTypeInfo(data);

      // vertical
      for (var i = 0; i < 15; i += 1) {

        var mod = (!test && ( (bits >> i) & 1) == 1);

        if (i < 6) {
          _modules[i][8] = mod;
        } else if (i < 8) {
          _modules[i + 1][8] = mod;
        } else {
          _modules[_moduleCount - 15 + i][8] = mod;
        }
      }

      // horizontal
      for (var i = 0; i < 15; i += 1) {

        var mod = (!test && ( (bits >> i) & 1) == 1);

        if (i < 8) {
          _modules[8][_moduleCount - i - 1] = mod;
        } else if (i < 9) {
          _modules[8][15 - i - 1 + 1] = mod;
        } else {
          _modules[8][15 - i - 1] = mod;
        }
      }

      // fixed module
      _modules[_moduleCount - 8][8] = (!test);
    };

    var mapData = function(data, maskPattern) {

      var inc = -1;
      var row = _moduleCount - 1;
      var bitIndex = 7;
      var byteIndex = 0;
      var maskFunc = QRUtil.getMaskFunction(maskPattern);

      for (var col = _moduleCount - 1; col > 0; col -= 2) {

        if (col == 6) col -= 1;

        while (true) {

          for (var c = 0; c < 2; c += 1) {

            if (_modules[row][col - c] == null) {

              var dark = false;

              if (byteIndex < data.length) {
                dark = ( ( (data[byteIndex] >>> bitIndex) & 1) == 1);
              }

              var mask = maskFunc(row, col - c);

              if (mask) {
                dark = !dark;
              }

              _modules[row][col - c] = dark;
              bitIndex -= 1;

              if (bitIndex == -1) {
                byteIndex += 1;
                bitIndex = 7;
              }
            }
          }

          row += inc;

          if (row < 0 || _moduleCount <= row) {
            row -= inc;
            inc = -inc;
            break;
          }
        }
      }
    };

    var createBytes = function(buffer, rsBlocks) {

      var offset = 0;

      var maxDcCount = 0;
      var maxEcCount = 0;

      var dcdata = new Array(rsBlocks.length);
      var ecdata = new Array(rsBlocks.length);

      for (var r = 0; r < rsBlocks.length; r += 1) {

        var dcCount = rsBlocks[r].dataCount;
        var ecCount = rsBlocks[r].totalCount - dcCount;

        maxDcCount = Math.max(maxDcCount, dcCount);
        maxEcCount = Math.max(maxEcCount, ecCount);

        dcdata[r] = new Array(dcCount);

        for (var i = 0; i < dcdata[r].length; i += 1) {
          dcdata[r][i] = 0xff & buffer.getBuffer()[i + offset];
        }
        offset += dcCount;

        var rsPoly = QRUtil.getErrorCorrectPolynomial(ecCount);
        var rawPoly = qrPolynomial(dcdata[r], rsPoly.getLength() - 1);

        var modPoly = rawPoly.mod(rsPoly);
        ecdata[r] = new Array(rsPoly.getLength() - 1);
        for (var i = 0; i < ecdata[r].length; i += 1) {
          var modIndex = i + modPoly.getLength() - ecdata[r].length;
          ecdata[r][i] = (modIndex >= 0)? modPoly.getAt(modIndex) : 0;
        }
      }

      var totalCodeCount = 0;
      for (var i = 0; i < rsBlocks.length; i += 1) {
        totalCodeCount += rsBlocks[i].totalCount;
      }

      var data = new Array(totalCodeCount);
      var index = 0;

      for (var i = 0; i < maxDcCount; i += 1) {
        for (var r = 0; r < rsBlocks.length; r += 1) {
          if (i < dcdata[r].length) {
            data[index] = dcdata[r][i];
            index += 1;
          }
        }
      }

      for (var i = 0; i < maxEcCount; i += 1) {
        for (var r = 0; r < rsBlocks.length; r += 1) {
          if (i < ecdata[r].length) {
            data[index] = ecdata[r][i];
            index += 1;
          }
        }
      }

      return data;
    };

    var createData = function(typeNumber, errorCorrectionLevel, dataList) {

      var rsBlocks = QRRSBlock.getRSBlocks(typeNumber, errorCorrectionLevel);

      var buffer = qrBitBuffer();

      for (var i = 0; i < dataList.length; i += 1) {
        var data = dataList[i];
        buffer.put(data.getMode(), 4);
        buffer.put(data.getLength(), QRUtil.getLengthInBits(data.getMode(), typeNumber) );
        data.write(buffer);
      }

      // calc num max data.
      var totalDataCount = 0;
      for (var i = 0; i < rsBlocks.length; i += 1) {
        totalDataCount += rsBlocks[i].dataCount;
      }

      if (buffer.getLengthInBits() > totalDataCount * 8) {
        throw 'code length overflow. ('
          + buffer.getLengthInBits()
          + '>'
          + totalDataCount * 8
          + ')';
      }

      // end code
      if (buffer.getLengthInBits() + 4 <= totalDataCount * 8) {
        buffer.put(0, 4);
      }

      // padding
      while (buffer.getLengthInBits() % 8 != 0) {
        buffer.putBit(false);
      }

      // padding
      while (true) {

        if (buffer.getLengthInBits() >= totalDataCount * 8) {
          break;
        }
        buffer.put(PAD0, 8);

        if (buffer.getLengthInBits() >= totalDataCount * 8) {
          break;
        }
        buffer.put(PAD1, 8);
      }

      return createBytes(buffer, rsBlocks);
    };

    _this.addData = function(data, mode) {

      mode = mode || 'Byte';

      var newData = null;

      switch(mode) {
      case 'Numeric' :
        newData = qrNumber(data);
        break;
      case 'Alphanumeric' :
        newData = qrAlphaNum(data);
        break;
      case 'Byte' :
        newData = qr8BitByte(data);
        break;
      case 'Kanji' :
        newData = qrKanji(data);
        break;
      default :
        throw 'mode:' + mode;
      }

      _dataList.push(newData);
      _dataCache = null;
    };

    _this.isDark = function(row, col) {
      if (row < 0 || _moduleCount <= row || col < 0 || _moduleCount <= col) {
        throw row + ',' + col;
      }
      return _modules[row][col];
    };

    _this.getModuleCount = function() {
      return _moduleCount;
    };

    _this.make = function() {
      if (_typeNumber < 1) {
        var typeNumber = 1;

        for (; typeNumber < 40; typeNumber++) {
          var rsBlocks = QRRSBlock.getRSBlocks(typeNumber, _errorCorrectionLevel);
          var buffer = qrBitBuffer();

          for (var i = 0; i < _dataList.length; i++) {
            var data = _dataList[i];
            buffer.put(data.getMode(), 4);
            buffer.put(data.getLength(), QRUtil.getLengthInBits(data.getMode(), typeNumber) );
            data.write(buffer);
          }

          var totalDataCount = 0;
          for (var i = 0; i < rsBlocks.length; i++) {
            totalDataCount += rsBlocks[i].dataCount;
          }

          if (buffer.getLengthInBits() <= totalDataCount * 8) {
            break;
          }
        }

        _typeNumber = typeNumber;
      }

      makeImpl(false, getBestMaskPattern() );
    };

    _this.createTableTag = function(cellSize, margin) {

      cellSize = cellSize || 2;
      margin = (typeof margin == 'undefined')? cellSize * 4 : margin;

      var qrHtml = '';

      qrHtml += '<table style="';
      qrHtml += ' border-width: 0px; border-style: none;';
      qrHtml += ' border-collapse: collapse;';
      qrHtml += ' padding: 0px; margin: ' + margin + 'px;';
      qrHtml += '">';
      qrHtml += '<tbody>';

      for (var r = 0; r < _this.getModuleCount(); r += 1) {

        qrHtml += '<tr>';

        for (var c = 0; c < _this.getModuleCount(); c += 1) {
          qrHtml += '<td style="';
          qrHtml += ' border-width: 0px; border-style: none;';
          qrHtml += ' border-collapse: collapse;';
          qrHtml += ' padding: 0px; margin: 0px;';
          qrHtml += ' width: ' + cellSize + 'px;';
          qrHtml += ' height: ' + cellSize + 'px;';
          qrHtml += ' background-color: ';
          qrHtml += _this.isDark(r, c)? '#000000' : '#ffffff';
          qrHtml += ';';
          qrHtml += '"/>';
        }

        qrHtml += '</tr>';
      }

      qrHtml += '</tbody>';
      qrHtml += '</table>';

      return qrHtml;
    };

    _this.createSvgTag = function(cellSize, margin, alt, title) {

      var opts = {};
      if (typeof arguments[0] == 'object') {
        // Called by options.
        opts = arguments[0];
        // overwrite cellSize and margin.
        cellSize = opts.cellSize;
        margin = opts.margin;
        alt = opts.alt;
        title = opts.title;
      }

      cellSize = cellSize || 2;
      margin = (typeof margin == 'undefined')? cellSize * 4 : margin;

      // Compose alt property surrogate
      alt = (typeof alt === 'string') ? {text: alt} : alt || {};
      alt.text = alt.text || null;
      alt.id = (alt.text) ? alt.id || 'qrcode-description' : null;

      // Compose title property surrogate
      title = (typeof title === 'string') ? {text: title} : title || {};
      title.text = title.text || null;
      title.id = (title.text) ? title.id || 'qrcode-title' : null;

      var size = _this.getModuleCount() * cellSize + margin * 2;
      var c, mc, r, mr, qrSvg='', rect;

      rect = 'l' + cellSize + ',0 0,' + cellSize +
        ' -' + cellSize + ',0 0,-' + cellSize + 'z ';

      qrSvg += '<svg version="1.1" xmlns="http://www.w3.org/2000/svg"';
      qrSvg += !opts.scalable ? ' width="' + size + 'px" height="' + size + 'px"' : '';
      qrSvg += ' viewBox="0 0 ' + size + ' ' + size + '" ';
      qrSvg += ' preserveAspectRatio="xMinYMin meet"';
      qrSvg += (title.text || alt.text) ? ' role="img" aria-labelledby="' +
          escapeXml([title.id, alt.id].join(' ').trim() ) + '"' : '';
      qrSvg += '>';
      qrSvg += (title.text) ? '<title id="' + escapeXml(title.id) + '">' +
          escapeXml(title.text) + '</title>' : '';
      qrSvg += (alt.text) ? '<description id="' + escapeXml(alt.id) + '">' +
          escapeXml(alt.text) + '</description>' : '';
      qrSvg += '<rect width="100%" height="100%" fill="white" cx="0" cy="0"/>';
      qrSvg += '<path d="';

      for (r = 0; r < _this.getModuleCount(); r += 1) {
        mr = r * cellSize + margin;
        for (c = 0; c < _this.getModuleCount(); c += 1) {
          if (_this.isDark(r, c) ) {
            mc = c*cellSize+margin;
            qrSvg += 'M' + mc + ',' + mr + rect;
          }
        }
      }

      qrSvg += '" stroke="transparent" fill="black"/>';
      qrSvg += '</svg>';

      return qrSvg;
    };

    _this.createDataURL = function(cellSize, margin) {

      cellSize = cellSize || 2;
      margin = (typeof margin == 'undefined')? cellSize * 4 : margin;

      var size = _this.getModuleCount() * cellSize + margin * 2;
      var min = margin;
      var max = size - margin;

      return createDataURL(size, size, function(x, y) {
        if (min <= x && x < max && min <= y && y < max) {
          var c = Math.floor( (x - min) / cellSize);
          var r = Math.floor( (y - min) / cellSize);
          return _this.isDark(r, c)? 0 : 1;
        } else {
          return 1;
        }
      } );
    };

    _this.createImgTag = function(cellSize, margin, alt) {

      cellSize = cellSize || 2;
      margin = (typeof margin == 'undefined')? cellSize * 4 : margin;

      var size = _this.getModuleCount() * cellSize + margin * 2;

      var img = '';
      img += '<img';
      img += '\u0020src="';
      img += _this.createDataURL(cellSize, margin);
      img += '"';
      img += '\u0020width="';
      img += size;
      img += '"';
      img += '\u0020height="';
      img += size;
      img += '"';
      if (alt) {
        img += '\u0020alt="';
        img += escapeXml(alt);
        img += '"';
      }
      img += '/>';

      return img;
    };

    var escapeXml = function(s) {
      var escaped = '';
      for (var i = 0; i < s.length; i += 1) {
        var c = s.charAt(i);
        switch(c) {
        case '<': escaped += '&lt;'; break;
        case '>': escaped += '&gt;'; break;
        case '&': escaped += '&amp;'; break;
        case '"': escaped += '&quot;'; break;
        default : escaped += c; break;
        }
      }
      return escaped;
    };

    var _createHalfASCII = function(margin) {
      var cellSize = 1;
      margin = (typeof margin == 'undefined')? cellSize * 2 : margin;

      var size = _this.getModuleCount() * cellSize + margin * 2;
      var min = margin;
      var max = size - margin;

      var y, x, r1, r2, p;

      var blocks = {
        '██': '█',
        '█ ': '▀',
        ' █': '▄',
        '  ': ' '
      };

      var blocksLastLineNoMargin = {
        '██': '▀',
        '█ ': '▀',
        ' █': ' ',
        '  ': ' '
      };

      var ascii = '';
      for (y = 0; y < size; y += 2) {
        r1 = Math.floor((y - min) / cellSize);
        r2 = Math.floor((y + 1 - min) / cellSize);
        for (x = 0; x < size; x += 1) {
          p = '█';

          if (min <= x && x < max && min <= y && y < max && _this.isDark(r1, Math.floor((x - min) / cellSize))) {
            p = ' ';
          }

          if (min <= x && x < max && min <= y+1 && y+1 < max && _this.isDark(r2, Math.floor((x - min) / cellSize))) {
            p += ' ';
          }
          else {
            p += '█';
          }

          // Output 2 characters per pixel, to create full square. 1 character per pixels gives only half width of square.
          ascii += (margin < 1 && y+1 >= max) ? blocksLastLineNoMargin[p] : blocks[p];
        }

        ascii += '\n';
      }

      if (size % 2 && margin > 0) {
        return ascii.substring(0, ascii.length - size - 1) + Array(size+1).join('▀');
      }

      return ascii.substring(0, ascii.length-1);
    };

    _this.createASCII = function(cellSize, margin) {
      cellSize = cellSize || 1;

      if (cellSize < 2) {
        return _createHalfASCII(margin);
      }

      cellSize -= 1;
      margin = (typeof margin == 'undefined')? cellSize * 2 : margin;

      var size = _this.getModuleCount() * cellSize + margin * 2;
      var min = margin;
      var max = size - margin;

      var y, x, r, p;

      var white = Array(cellSize+1).join('██');
      var black = Array(cellSize+1).join('  ');

      var ascii = '';
      var line = '';
      for (y = 0; y < size; y += 1) {
        r = Math.floor( (y - min) / cellSize);
        line = '';
        for (x = 0; x < size; x += 1) {
          p = 1;

          if (min <= x && x < max && min <= y && y < max && _this.isDark(r, Math.floor((x - min) / cellSize))) {
            p = 0;
          }

          // Output 2 characters per pixel, to create full square. 1 character per pixels gives only half width of square.
          line += p ? white : black;
        }

        for (r = 0; r < cellSize; r += 1) {
          ascii += line + '\n';
        }
      }

      return ascii.substring(0, ascii.length-1);
    };

    _this.renderTo2dContext = function(context, cellSize) {
      cellSize = cellSize || 2;
      var length = _this.getModuleCount();
      for (var row = 0; row < length; row++) {
        for (var col = 0; col < length; col++) {
          context.fillStyle = _this.isDark(row, col) ? 'black' : 'white';
          context.fillRect(row * cellSize, col * cellSize, cellSize, cellSize);
        }
      }
    }

    return _this;
  };

  //---------------------------------------------------------------------
  // qrcode.stringToBytes
  //---------------------------------------------------------------------

  qrcode.stringToBytesFuncs = {
    'default' : function(s) {
      var bytes = [];
      for (var i = 0; i < s.length; i += 1) {
        var c = s.charCodeAt(i);
        bytes.push(c & 0xff);
      }
      return bytes;
    }
  };

  qrcode.stringToBytes = qrcode.stringToBytesFuncs['default'];

  //---------------------------------------------------------------------
  // qrcode.createStringToBytes
  //---------------------------------------------------------------------

  /**
   * @param unicodeData base64 string of byte array.
   * [16bit Unicode],[16bit Bytes], ...
   * @param numChars
   */
  qrcode.createStringToBytes = function(unicodeData, numChars) {

    // create conversion map.

    var unicodeMap = function() {

      var bin = base64DecodeInputStream(unicodeData);
      var read = function() {
        var b = bin.read();
        if (b == -1) throw 'eof';
        return b;
      };

      var count = 0;
      var unicodeMap = {};
      while (true) {
        var b0 = bin.read();
        if (b0 == -1) break;
        var b1 = read();
        var b2 = read();
        var b3 = read();
        var k = String.fromCharCode( (b0 << 8) | b1);
        var v = (b2 << 8) | b3;
        unicodeMap[k] = v;
        count += 1;
      }
      if (count != numChars) {
        throw count + ' != ' + numChars;
      }

      return unicodeMap;
    }();

    var unknownChar = '?'.charCodeAt(0);

    return function(s) {
      var bytes = [];
      for (var i = 0; i < s.length; i += 1) {
        var c = s.charCodeAt(i);
        if (c < 128) {
          bytes.push(c);
        } else {
          var b = unicodeMap[s.charAt(i)];
          if (typeof b == 'number') {
            if ( (b & 0xff) == b) {
              // 1byte
              bytes.push(b);
            } else {
              // 2bytes
              bytes.push(b >>> 8);
              bytes.push(b & 0xff);
            }
          } else {
            bytes.push(unknownChar);
          }
        }
      }
      return bytes;
    };
  };

  //---------------------------------------------------------------------
  // QRMode
  //---------------------------------------------------------------------

  var QRMode = {
    MODE_NUMBER :    1 << 0,
    MODE_ALPHA_NUM : 1 << 1,
    MODE_8BIT_BYTE : 1 << 2,
    MODE_KANJI :     1 << 3
  };

  //---------------------------------------------------------------------
  // QRErrorCorrectionLevel
  //---------------------------------------------------------------------

  var QRErrorCorrectionLevel = {
    L : 1,
    M : 0,
    Q : 3,
    H : 2
  };

  //---------------------------------------------------------------------
  // QRMaskPattern
  //---------------------------------------------------------------------

  var QRMaskPattern = {
    PATTERN000 : 0,
    PATTERN001 : 1,
    PATTERN010 : 2,
    PATTERN011 : 3,
    PATTERN100 : 4,
    PATTERN101 : 5,
    PATTERN110 : 6,
    PATTERN111 : 7
  };

  //---------------------------------------------------------------------
  // QRUtil
  //---------------------------------------------------------------------

  var QRUtil = function() {

    var PATTERN_POSITION_TABLE = [
      [],
      [6, 18],
      [6, 22],
      [6, 26],
      [6, 30],
      [6, 34],
      [6, 22, 38],
      [6, 24, 42],
      [6, 26, 46],
      [6, 28, 50],
      [6, 30, 54],
      [6, 32, 58],
      [6, 34, 62],
      [6, 26, 46, 66],
      [6, 26, 48, 70],
      [6, 26, 50, 74],
      [6, 30, 54, 78],
      [6, 30, 56, 82],
      [6, 30, 58, 86],
      [6, 34, 62, 90],
      [6, 28, 50, 72, 94],
      [6, 26, 50, 74, 98],
      [6, 30, 54, 78, 102],
      [6, 28, 54, 80, 106],
      [6, 32, 58, 84, 110],
      [6, 30, 58, 86, 114],
      [6, 34, 62, 90, 118],
      [6, 26, 50, 74, 98, 122],
      [6, 30, 54, 78, 102, 126],
      [6, 26, 52, 78, 104, 130],
      [6, 30, 56, 82, 108, 134],
      [6, 34, 60, 86, 112, 138],
      [6, 30, 58, 86, 114, 142],
      [6, 34, 62, 90, 118, 146],
      [6, 30, 54, 78, 102, 126, 150],
      [6, 24, 50, 76, 102, 128, 154],
      [6, 28, 54, 80, 106, 132, 158],
      [6, 32, 58, 84, 110, 136, 162],
      [6, 26, 54, 82, 110, 138, 166],
      [6, 30, 58, 86, 114, 142, 170]
    ];
    var G15 = (1 << 10) | (1 << 8) | (1 << 5) | (1 << 4) | (1 << 2) | (1 << 1) | (1 << 0);
    var G18 = (1 << 12) | (1 << 11) | (1 << 10) | (1 << 9) | (1 << 8) | (1 << 5) | (1 << 2) | (1 << 0);
    var G15_MASK = (1 << 14) | (1 << 12) | (1 << 10) | (1 << 4) | (1 << 1);

    var _this = {};

    var getBCHDigit = function(data) {
      var digit = 0;
      while (data != 0) {
        digit += 1;
        data >>>= 1;
      }
      return digit;
    };

    _this.getBCHTypeInfo = function(data) {
      var d = data << 10;
      while (getBCHDigit(d) - getBCHDigit(G15) >= 0) {
        d ^= (G15 << (getBCHDigit(d) - getBCHDigit(G15) ) );
      }
      return ( (data << 10) | d) ^ G15_MASK;
    };

    _this.getBCHTypeNumber = function(data) {
      var d = data << 12;
      while (getBCHDigit(d) - getBCHDigit(G18) >= 0) {
        d ^= (G18 << (getBCHDigit(d) - getBCHDigit(G18) ) );
      }
      return (data << 12) | d;
    };

    _this.getPatternPosition = function(typeNumber) {
      return PATTERN_POSITION_TABLE[typeNumber - 1];
    };

    _this.getMaskFunction = function(maskPattern) {

      switch (maskPattern) {

      case QRMaskPattern.PATTERN000 :
        return function(i, j) { return (i + j) % 2 == 0; };
      case QRMaskPattern.PATTERN001 :
        return function(i, j) { return i % 2 == 0; };
      case QRMaskPattern.PATTERN010 :
        return function(i, j) { return j % 3 == 0; };
      case QRMaskPattern.PATTERN011 :
        return function(i, j) { return (i + j) % 3 == 0; };
      case QRMaskPattern.PATTERN100 :
        return function(i, j) { return (Math.floor(i / 2) + Math.floor(j / 3) ) % 2 == 0; };
      case QRMaskPattern.PATTERN101 :
        return function(i, j) { return (i * j) % 2 + (i * j) % 3 == 0; };
      case QRMaskPattern.PATTERN110 :
        return function(i, j) { return ( (i * j) % 2 + (i * j) % 3) % 2 == 0; };
      case QRMaskPattern.PATTERN111 :
        return function(i, j) { return ( (i * j) % 3 + (i + j) % 2) % 2 == 0; };

      default :
        throw 'bad maskPattern:' + maskPattern;
      }
    };

    _this.getErrorCorrectPolynomial = function(errorCorrectLength) {
      var a = qrPolynomial([1], 0);
      for (var i = 0; i < errorCorrectLength; i += 1) {
        a = a.multiply(qrPolynomial([1, QRMath.gexp(i)], 0) );
      }
      return a;
    };

    _this.getLengthInBits = function(mode, type) {

      if (1 <= type && type < 10) {

        // 1 - 9

        switch(mode) {
        case QRMode.MODE_NUMBER    : return 10;
        case QRMode.MODE_ALPHA_NUM : return 9;
        case QRMode.MODE_8BIT_BYTE : return 8;
        case QRMode.MODE_KANJI     : return 8;
        default :
          throw 'mode:' + mode;
        }

      } else if (type < 27) {

        // 10 - 26

        switch(mode) {
        case QRMode.MODE_NUMBER    : return 12;
        case QRMode.MODE_ALPHA_NUM : return 11;
        case QRMode.MODE_8BIT_BYTE : return 16;
        case QRMode.MODE_KANJI     : return 10;
        default :
          throw 'mode:' + mode;
        }

      } else if (type < 41) {

        // 27 - 40

        switch(mode) {
        case QRMode.MODE_NUMBER    : return 14;
        case QRMode.MODE_ALPHA_NUM : return 13;
        case QRMode.MODE_8BIT_BYTE : return 16;
        case QRMode.MODE_KANJI     : return 12;
        default :
          throw 'mode:' + mode;
        }

      } else {
        throw 'type:' + type;
      }
    };

    _this.getLostPoint = function(qrcode) {

      var moduleCount = qrcode.getModuleCount();

      var lostPoint = 0;

      // LEVEL1

      for (var row = 0; row < moduleCount; row += 1) {
        for (var col = 0; col < moduleCount; col += 1) {

          var sameCount = 0;
          var dark = qrcode.isDark(row, col);

          for (var r = -1; r <= 1; r += 1) {

            if (row + r < 0 || moduleCount <= row + r) {
              continue;
            }

            for (var c = -1; c <= 1; c += 1) {

              if (col + c < 0 || moduleCount <= col + c) {
                continue;
              }

              if (r == 0 && c == 0) {
                continue;
              }

              if (dark == qrcode.isDark(row + r, col + c) ) {
                sameCount += 1;
              }
            }
          }

          if (sameCount > 5) {
            lostPoint += (3 + sameCount - 5);
          }
        }
      };

      // LEVEL2

      for (var row = 0; row < moduleCount - 1; row += 1) {
        for (var col = 0; col < moduleCount - 1; col += 1) {
          var count = 0;
          if (qrcode.isDark(row, col) ) count += 1;
          if (qrcode.isDark(row + 1, col) ) count += 1;
          if (qrcode.isDark(row, col + 1) ) count += 1;
          if (qrcode.isDark(row + 1, col + 1) ) count += 1;
          if (count == 0 || count == 4) {
            lostPoint += 3;
          }
        }
      }

      // LEVEL3

      for (var row = 0; row < moduleCount; row += 1) {
        for (var col = 0; col < moduleCount - 6; col += 1) {
          if (qrcode.isDark(row, col)
              && !qrcode.isDark(row, col + 1)
              &&  qrcode.isDark(row, col + 2)
              &&  qrcode.isDark(row, col + 3)
              &&  qrcode.isDark(row, col + 4)
              && !qrcode.isDark(row, col + 5)
              &&  qrcode.isDark(row, col + 6) ) {
            lostPoint += 40;
          }
        }
      }

      for (var col = 0; col < moduleCount; col += 1) {
        for (var row = 0; row < moduleCount - 6; row += 1) {
          if (qrcode.isDark(row, col)
              && !qrcode.isDark(row + 1, col)
              &&  qrcode.isDark(row + 2, col)
              &&  qrcode.isDark(row + 3, col)
              &&  qrcode.isDark(row + 4, col)
              && !qrcode.isDark(row + 5, col)
              &&  qrcode.isDark(row + 6, col) ) {
            lostPoint += 40;
          }
        }
      }

      // LEVEL4

      var darkCount = 0;

      for (var col = 0; col < moduleCount; col += 1) {
        for (var row = 0; row < moduleCount; row += 1) {
          if (qrcode.isDark(row, col) ) {
            darkCount += 1;
          }
        }
      }

      var ratio = Math.abs(100 * darkCount / moduleCount / moduleCount - 50) / 5;
      lostPoint += ratio * 10;

      return lostPoint;
    };

    return _this;
  }();

  //---------------------------------------------------------------------
  // QRMath
  //---------------------------------------------------------------------

  var QRMath = function() {

    var EXP_TABLE = new Array(256);
    var LOG_TABLE = new Array(256);

    // initialize tables
    for (var i = 0; i < 8; i += 1) {
      EXP_TABLE[i] = 1 << i;
    }
    for (var i = 8; i < 256; i += 1) {
      EXP_TABLE[i] = EXP_TABLE[i - 4]
        ^ EXP_TABLE[i - 5]
        ^ EXP_TABLE[i - 6]
        ^ EXP_TABLE[i - 8];
    }
    for (var i = 0; i < 255; i += 1) {
      LOG_TABLE[EXP_TABLE[i] ] = i;
    }

    var _this = {};

    _this.glog = function(n) {

      if (n < 1) {
        throw 'glog(' + n + ')';
      }

      return LOG_TABLE[n];
    };

    _this.gexp = function(n) {

      while (n < 0) {
        n += 255;
      }

      while (n >= 256) {
        n -= 255;
      }

      return EXP_TABLE[n];
    };

    return _this;
  }();

  //---------------------------------------------------------------------
  // qrPolynomial
  //---------------------------------------------------------------------

  function qrPolynomial(num, shift) {

    if (typeof num.length == 'undefined') {
      throw num.length + '/' + shift;
    }

    var _num = function() {
      var offset = 0;
      while (offset < num.length && num[offset] == 0) {
        offset += 1;
      }
      var _num = new Array(num.length - offset + shift);
      for (var i = 0; i < num.length - offset; i += 1) {
        _num[i] = num[i + offset];
      }
      return _num;
    }();

    var _this = {};

    _this.getAt = function(index) {
      return _num[index];
    };

    _this.getLength = function() {
      return _num.length;
    };

    _this.multiply = function(e) {

      var num = new Array(_this.getLength() + e.getLength() - 1);

      for (var i = 0; i < _this.getLength(); i += 1) {
        for (var j = 0; j < e.getLength(); j += 1) {
          num[i + j] ^= QRMath.gexp(QRMath.glog(_this.getAt(i) ) + QRMath.glog(e.getAt(j) ) );
        }
      }

      return qrPolynomial(num, 0);
    };

    _this.mod = function(e) {

      if (_this.getLength() - e.getLength() < 0) {
        return _this;
      }

      var ratio = QRMath.glog(_this.getAt(0) ) - QRMath.glog(e.getAt(0) );

      var num = new Array(_this.getLength() );
      for (var i = 0; i < _this.getLength(); i += 1) {
        num[i] = _this.getAt(i);
      }

      for (var i = 0; i < e.getLength(); i += 1) {
        num[i] ^= QRMath.gexp(QRMath.glog(e.getAt(i) ) + ratio);
      }

      // recursive call
      return qrPolynomial(num, 0).mod(e);
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // QRRSBlock
  //---------------------------------------------------------------------

  var QRRSBlock = function() {

    var RS_BLOCK_TABLE = [

      // L
      // M
      // Q
      // H

      // 1
      [1, 26, 19],
      [1, 26, 16],
      [1, 26, 13],
      [1, 26, 9],

      // 2
      [1, 44, 34],
      [1, 44, 28],
      [1, 44, 22],
      [1, 44, 16],

      // 3
      [1, 70, 55],
      [1, 70, 44],
      [2, 35, 17],
      [2, 35, 13],

      // 4
      [1, 100, 80],
      [2, 50, 32],
      [2, 50, 24],
      [4, 25, 9],

      // 5
      [1, 134, 108],
      [2, 67, 43],
      [2, 33, 15, 2, 34, 16],
      [2, 33, 11, 2, 34, 12],

      // 6
      [2, 86, 68],
      [4, 43, 27],
      [4, 43, 19],
      [4, 43, 15],

      // 7
      [2, 98, 78],
      [4, 49, 31],
      [2, 32, 14, 4, 33, 15],
      [4, 39, 13, 1, 40, 14],

      // 8
      [2, 121, 97],
      [2, 60, 38, 2, 61, 39],
      [4, 40, 18, 2, 41, 19],
      [4, 40, 14, 2, 41, 15],

      // 9
      [2, 146, 116],
      [3, 58, 36, 2, 59, 37],
      [4, 36, 16, 4, 37, 17],
      [4, 36, 12, 4, 37, 13],

      // 10
      [2, 86, 68, 2, 87, 69],
      [4, 69, 43, 1, 70, 44],
      [6, 43, 19, 2, 44, 20],
      [6, 43, 15, 2, 44, 16],

      // 11
      [4, 101, 81],
      [1, 80, 50, 4, 81, 51],
      [4, 50, 22, 4, 51, 23],
      [3, 36, 12, 8, 37, 13],

      // 12
      [2, 116, 92, 2, 117, 93],
      [6, 58, 36, 2, 59, 37],
      [4, 46, 20, 6, 47, 21],
      [7, 42, 14, 4, 43, 15],

      // 13
      [4, 133, 107],
      [8, 59, 37, 1, 60, 38],
      [8, 44, 20, 4, 45, 21],
      [12, 33, 11, 4, 34, 12],

      // 14
      [3, 145, 115, 1, 146, 116],
      [4, 64, 40, 5, 65, 41],
      [11, 36, 16, 5, 37, 17],
      [11, 36, 12, 5, 37, 13],

      // 15
      [5, 109, 87, 1, 110, 88],
      [5, 65, 41, 5, 66, 42],
      [5, 54, 24, 7, 55, 25],
      [11, 36, 12, 7, 37, 13],

      // 16
      [5, 122, 98, 1, 123, 99],
      [7, 73, 45, 3, 74, 46],
      [15, 43, 19, 2, 44, 20],
      [3, 45, 15, 13, 46, 16],

      // 17
      [1, 135, 107, 5, 136, 108],
      [10, 74, 46, 1, 75, 47],
      [1, 50, 22, 15, 51, 23],
      [2, 42, 14, 17, 43, 15],

      // 18
      [5, 150, 120, 1, 151, 121],
      [9, 69, 43, 4, 70, 44],
      [17, 50, 22, 1, 51, 23],
      [2, 42, 14, 19, 43, 15],

      // 19
      [3, 141, 113, 4, 142, 114],
      [3, 70, 44, 11, 71, 45],
      [17, 47, 21, 4, 48, 22],
      [9, 39, 13, 16, 40, 14],

      // 20
      [3, 135, 107, 5, 136, 108],
      [3, 67, 41, 13, 68, 42],
      [15, 54, 24, 5, 55, 25],
      [15, 43, 15, 10, 44, 16],

      // 21
      [4, 144, 116, 4, 145, 117],
      [17, 68, 42],
      [17, 50, 22, 6, 51, 23],
      [19, 46, 16, 6, 47, 17],

      // 22
      [2, 139, 111, 7, 140, 112],
      [17, 74, 46],
      [7, 54, 24, 16, 55, 25],
      [34, 37, 13],

      // 23
      [4, 151, 121, 5, 152, 122],
      [4, 75, 47, 14, 76, 48],
      [11, 54, 24, 14, 55, 25],
      [16, 45, 15, 14, 46, 16],

      // 24
      [6, 147, 117, 4, 148, 118],
      [6, 73, 45, 14, 74, 46],
      [11, 54, 24, 16, 55, 25],
      [30, 46, 16, 2, 47, 17],

      // 25
      [8, 132, 106, 4, 133, 107],
      [8, 75, 47, 13, 76, 48],
      [7, 54, 24, 22, 55, 25],
      [22, 45, 15, 13, 46, 16],

      // 26
      [10, 142, 114, 2, 143, 115],
      [19, 74, 46, 4, 75, 47],
      [28, 50, 22, 6, 51, 23],
      [33, 46, 16, 4, 47, 17],

      // 27
      [8, 152, 122, 4, 153, 123],
      [22, 73, 45, 3, 74, 46],
      [8, 53, 23, 26, 54, 24],
      [12, 45, 15, 28, 46, 16],

      // 28
      [3, 147, 117, 10, 148, 118],
      [3, 73, 45, 23, 74, 46],
      [4, 54, 24, 31, 55, 25],
      [11, 45, 15, 31, 46, 16],

      // 29
      [7, 146, 116, 7, 147, 117],
      [21, 73, 45, 7, 74, 46],
      [1, 53, 23, 37, 54, 24],
      [19, 45, 15, 26, 46, 16],

      // 30
      [5, 145, 115, 10, 146, 116],
      [19, 75, 47, 10, 76, 48],
      [15, 54, 24, 25, 55, 25],
      [23, 45, 15, 25, 46, 16],

      // 31
      [13, 145, 115, 3, 146, 116],
      [2, 74, 46, 29, 75, 47],
      [42, 54, 24, 1, 55, 25],
      [23, 45, 15, 28, 46, 16],

      // 32
      [17, 145, 115],
      [10, 74, 46, 23, 75, 47],
      [10, 54, 24, 35, 55, 25],
      [19, 45, 15, 35, 46, 16],

      // 33
      [17, 145, 115, 1, 146, 116],
      [14, 74, 46, 21, 75, 47],
      [29, 54, 24, 19, 55, 25],
      [11, 45, 15, 46, 46, 16],

      // 34
      [13, 145, 115, 6, 146, 116],
      [14, 74, 46, 23, 75, 47],
      [44, 54, 24, 7, 55, 25],
      [59, 46, 16, 1, 47, 17],

      // 35
      [12, 151, 121, 7, 152, 122],
      [12, 75, 47, 26, 76, 48],
      [39, 54, 24, 14, 55, 25],
      [22, 45, 15, 41, 46, 16],

      // 36
      [6, 151, 121, 14, 152, 122],
      [6, 75, 47, 34, 76, 48],
      [46, 54, 24, 10, 55, 25],
      [2, 45, 15, 64, 46, 16],

      // 37
      [17, 152, 122, 4, 153, 123],
      [29, 74, 46, 14, 75, 47],
      [49, 54, 24, 10, 55, 25],
      [24, 45, 15, 46, 46, 16],

      // 38
      [4, 152, 122, 18, 153, 123],
      [13, 74, 46, 32, 75, 47],
      [48, 54, 24, 14, 55, 25],
      [42, 45, 15, 32, 46, 16],

      // 39
      [20, 147, 117, 4, 148, 118],
      [40, 75, 47, 7, 76, 48],
      [43, 54, 24, 22, 55, 25],
      [10, 45, 15, 67, 46, 16],

      // 40
      [19, 148, 118, 6, 149, 119],
      [18, 75, 47, 31, 76, 48],
      [34, 54, 24, 34, 55, 25],
      [20, 45, 15, 61, 46, 16]
    ];

    var qrRSBlock = function(totalCount, dataCount) {
      var _this = {};
      _this.totalCount = totalCount;
      _this.dataCount = dataCount;
      return _this;
    };

    var _this = {};

    var getRsBlockTable = function(typeNumber, errorCorrectionLevel) {

      switch(errorCorrectionLevel) {
      case QRErrorCorrectionLevel.L :
        return RS_BLOCK_TABLE[(typeNumber - 1) * 4 + 0];
      case QRErrorCorrectionLevel.M :
        return RS_BLOCK_TABLE[(typeNumber - 1) * 4 + 1];
      case QRErrorCorrectionLevel.Q :
        return RS_BLOCK_TABLE[(typeNumber - 1) * 4 + 2];
      case QRErrorCorrectionLevel.H :
        return RS_BLOCK_TABLE[(typeNumber - 1) * 4 + 3];
      default :
        return undefined;
      }
    };

    _this.getRSBlocks = function(typeNumber, errorCorrectionLevel) {

      var rsBlock = getRsBlockTable(typeNumber, errorCorrectionLevel);

      if (typeof rsBlock == 'undefined') {
        throw 'bad rs block @ typeNumber:' + typeNumber +
            '/errorCorrectionLevel:' + errorCorrectionLevel;
      }

      var length = rsBlock.length / 3;

      var list = [];

      for (var i = 0; i < length; i += 1) {

        var count = rsBlock[i * 3 + 0];
        var totalCount = rsBlock[i * 3 + 1];
        var dataCount = rsBlock[i * 3 + 2];

        for (var j = 0; j < count; j += 1) {
          list.push(qrRSBlock(totalCount, dataCount) );
        }
      }

      return list;
    };

    return _this;
  }();

  //---------------------------------------------------------------------
  // qrBitBuffer
  //---------------------------------------------------------------------

  var qrBitBuffer = function() {

    var _buffer = [];
    var _length = 0;

    var _this = {};

    _this.getBuffer = function() {
      return _buffer;
    };

    _this.getAt = function(index) {
      var bufIndex = Math.floor(index / 8);
      return ( (_buffer[bufIndex] >>> (7 - index % 8) ) & 1) == 1;
    };

    _this.put = function(num, length) {
      for (var i = 0; i < length; i += 1) {
        _this.putBit( ( (num >>> (length - i - 1) ) & 1) == 1);
      }
    };

    _this.getLengthInBits = function() {
      return _length;
    };

    _this.putBit = function(bit) {

      var bufIndex = Math.floor(_length / 8);
      if (_buffer.length <= bufIndex) {
        _buffer.push(0);
      }

      if (bit) {
        _buffer[bufIndex] |= (0x80 >>> (_length % 8) );
      }

      _length += 1;
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // qrNumber
  //---------------------------------------------------------------------

  var qrNumber = function(data) {

    var _mode = QRMode.MODE_NUMBER;
    var _data = data;

    var _this = {};

    _this.getMode = function() {
      return _mode;
    };

    _this.getLength = function(buffer) {
      return _data.length;
    };

    _this.write = function(buffer) {

      var data = _data;

      var i = 0;

      while (i + 2 < data.length) {
        buffer.put(strToNum(data.substring(i, i + 3) ), 10);
        i += 3;
      }

      if (i < data.length) {
        if (data.length - i == 1) {
          buffer.put(strToNum(data.substring(i, i + 1) ), 4);
        } else if (data.length - i == 2) {
          buffer.put(strToNum(data.substring(i, i + 2) ), 7);
        }
      }
    };

    var strToNum = function(s) {
      var num = 0;
      for (var i = 0; i < s.length; i += 1) {
        num = num * 10 + chatToNum(s.charAt(i) );
      }
      return num;
    };

    var chatToNum = function(c) {
      if ('0' <= c && c <= '9') {
        return c.charCodeAt(0) - '0'.charCodeAt(0);
      }
      throw 'illegal char :' + c;
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // qrAlphaNum
  //---------------------------------------------------------------------

  var qrAlphaNum = function(data) {

    var _mode = QRMode.MODE_ALPHA_NUM;
    var _data = data;

    var _this = {};

    _this.getMode = function() {
      return _mode;
    };

    _this.getLength = function(buffer) {
      return _data.length;
    };

    _this.write = function(buffer) {

      var s = _data;

      var i = 0;

      while (i + 1 < s.length) {
        buffer.put(
          getCode(s.charAt(i) ) * 45 +
          getCode(s.charAt(i + 1) ), 11);
        i += 2;
      }

      if (i < s.length) {
        buffer.put(getCode(s.charAt(i) ), 6);
      }
    };

    var getCode = function(c) {

      if ('0' <= c && c <= '9') {
        return c.charCodeAt(0) - '0'.charCodeAt(0);
      } else if ('A' <= c && c <= 'Z') {
        return c.charCodeAt(0) - 'A'.charCodeAt(0) + 10;
      } else {
        switch (c) {
        case ' ' : return 36;
        case '$' : return 37;
        case '%' : return 38;
        case '*' : return 39;
        case '+' : return 40;
        case '-' : return 41;
        case '.' : return 42;
        case '/' : return 43;
        case ':' : return 44;
        default :
          throw 'illegal char :' + c;
        }
      }
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // qr8BitByte
  //---------------------------------------------------------------------

  var qr8BitByte = function(data) {

    var _mode = QRMode.MODE_8BIT_BYTE;
    var _data = data;
    var _bytes = qrcode.stringToBytes(data);

    var _this = {};

    _this.getMode = function() {
      return _mode;
    };

    _this.getLength = function(buffer) {
      return _bytes.length;
    };

    _this.write = function(buffer) {
      for (var i = 0; i < _bytes.length; i += 1) {
        buffer.put(_bytes[i], 8);
      }
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // qrKanji
  //---------------------------------------------------------------------

  var qrKanji = function(data) {

    var _mode = QRMode.MODE_KANJI;
    var _data = data;

    var stringToBytes = qrcode.stringToBytesFuncs['SJIS'];
    if (!stringToBytes) {
      throw 'sjis not supported.';
    }
    !function(c, code) {
      // self test for sjis support.
      var test = stringToBytes(c);
      if (test.length != 2 || ( (test[0] << 8) | test[1]) != code) {
        throw 'sjis not supported.';
      }
    }('\u53cb', 0x9746);

    var _bytes = stringToBytes(data);

    var _this = {};

    _this.getMode = function() {
      return _mode;
    };

    _this.getLength = function(buffer) {
      return ~~(_bytes.length / 2);
    };

    _this.write = function(buffer) {

      var data = _bytes;

      var i = 0;

      while (i + 1 < data.length) {

        var c = ( (0xff & data[i]) << 8) | (0xff & data[i + 1]);

        if (0x8140 <= c && c <= 0x9FFC) {
          c -= 0x8140;
        } else if (0xE040 <= c && c <= 0xEBBF) {
          c -= 0xC140;
        } else {
          throw 'illegal char at ' + (i + 1) + '/' + c;
        }

        c = ( (c >>> 8) & 0xff) * 0xC0 + (c & 0xff);

        buffer.put(c, 13);

        i += 2;
      }

      if (i < data.length) {
        throw 'illegal char at ' + (i + 1);
      }
    };

    return _this;
  };

  //=====================================================================
  // GIF Support etc.
  //

  //---------------------------------------------------------------------
  // byteArrayOutputStream
  //---------------------------------------------------------------------

  var byteArrayOutputStream = function() {

    var _bytes = [];

    var _this = {};

    _this.writeByte = function(b) {
      _bytes.push(b & 0xff);
    };

    _this.writeShort = function(i) {
      _this.writeByte(i);
      _this.writeByte(i >>> 8);
    };

    _this.writeBytes = function(b, off, len) {
      off = off || 0;
      len = len || b.length;
      for (var i = 0; i < len; i += 1) {
        _this.writeByte(b[i + off]);
      }
    };

    _this.writeString = function(s) {
      for (var i = 0; i < s.length; i += 1) {
        _this.writeByte(s.charCodeAt(i) );
      }
    };

    _this.toByteArray = function() {
      return _bytes;
    };

    _this.toString = function() {
      var s = '';
      s += '[';
      for (var i = 0; i < _bytes.length; i += 1) {
        if (i > 0) {
          s += ',';
        }
        s += _bytes[i];
      }
      s += ']';
      return s;
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // base64EncodeOutputStream
  //---------------------------------------------------------------------

  var base64EncodeOutputStream = function() {

    var _buffer = 0;
    var _buflen = 0;
    var _length = 0;
    var _base64 = '';

    var _this = {};

    var writeEncoded = function(b) {
      _base64 += String.fromCharCode(encode(b & 0x3f) );
    };

    var encode = function(n) {
      if (n < 0) {
        // error.
      } else if (n < 26) {
        return 0x41 + n;
      } else if (n < 52) {
        return 0x61 + (n - 26);
      } else if (n < 62) {
        return 0x30 + (n - 52);
      } else if (n == 62) {
        return 0x2b;
      } else if (n == 63) {
        return 0x2f;
      }
      throw 'n:' + n;
    };

    _this.writeByte = function(n) {

      _buffer = (_buffer << 8) | (n & 0xff);
      _buflen += 8;
      _length += 1;

      while (_buflen >= 6) {
        writeEncoded(_buffer >>> (_buflen - 6) );
        _buflen -= 6;
      }
    };

    _this.flush = function() {

      if (_buflen > 0) {
        writeEncoded(_buffer << (6 - _buflen) );
        _buffer = 0;
        _buflen = 0;
      }

      if (_length % 3 != 0) {
        // padding
        var padlen = 3 - _length % 3;
        for (var i = 0; i < padlen; i += 1) {
          _base64 += '=';
        }
      }
    };

    _this.toString = function() {
      return _base64;
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // base64DecodeInputStream
  //---------------------------------------------------------------------

  var base64DecodeInputStream = function(str) {

    var _str = str;
    var _pos = 0;
    var _buffer = 0;
    var _buflen = 0;

    var _this = {};

    _this.read = function() {

      while (_buflen < 8) {

        if (_pos >= _str.length) {
          if (_buflen == 0) {
            return -1;
          }
          throw 'unexpected end of file./' + _buflen;
        }

        var c = _str.charAt(_pos);
        _pos += 1;

        if (c == '=') {
          _buflen = 0;
          return -1;
        } else if (c.match(/^\s$/) ) {
          // ignore if whitespace.
          continue;
        }

        _buffer = (_buffer << 6) | decode(c.charCodeAt(0) );
        _buflen += 6;
      }

      var n = (_buffer >>> (_buflen - 8) ) & 0xff;
      _buflen -= 8;
      return n;
    };

    var decode = function(c) {
      if (0x41 <= c && c <= 0x5a) {
        return c - 0x41;
      } else if (0x61 <= c && c <= 0x7a) {
        return c - 0x61 + 26;
      } else if (0x30 <= c && c <= 0x39) {
        return c - 0x30 + 52;
      } else if (c == 0x2b) {
        return 62;
      } else if (c == 0x2f) {
        return 63;
      } else {
        throw 'c:' + c;
      }
    };

    return _this;
  };

  //---------------------------------------------------------------------
  // gifImage (B/W)
  //---------------------------------------------------------------------

  var gifImage = function(width, height) {

    var _width = width;
    var _height = height;
    var _data = new Array(width * height);

    var _this = {};

    _this.setPixel = function(x, y, pixel) {
      _data[y * _width + x] = pixel;
    };

    _this.write = function(out) {

      //---------------------------------
      // GIF Signature

      out.writeString('GIF87a');

      //---------------------------------
      // Screen Descriptor

      out.writeShort(_width);
      out.writeShort(_height);

      out.writeByte(0x80); // 2bit
      out.writeByte(0);
      out.writeByte(0);

      //---------------------------------
      // Global Color Map

      // black
      out.writeByte(0x00);
      out.writeByte(0x00);
      out.writeByte(0x00);

      // white
      out.writeByte(0xff);
      out.writeByte(0xff);
      out.writeByte(0xff);

      //---------------------------------
      // Image Descriptor

      out.writeString(',');
      out.writeShort(0);
      out.writeShort(0);
      out.writeShort(_width);
      out.writeShort(_height);
      out.writeByte(0);

      //---------------------------------
      // Local Color Map

      //---------------------------------
      // Raster Data

      var lzwMinCodeSize = 2;
      var raster = getLZWRaster(lzwMinCodeSize);

      out.writeByte(lzwMinCodeSize);

      var offset = 0;

      while (raster.length - offset > 255) {
        out.writeByte(255);
        out.writeBytes(raster, offset, 255);
        offset += 255;
      }

      out.writeByte(raster.length - offset);
      out.writeBytes(raster, offset, raster.length - offset);
      out.writeByte(0x00);

      //---------------------------------
      // GIF Terminator
      out.writeString(';');
    };

    var bitOutputStream = function(out) {

      var _out = out;
      var _bitLength = 0;
      var _bitBuffer = 0;

      var _this = {};

      _this.write = function(data, length) {

        if ( (data >>> length) != 0) {
          throw 'length over';
        }

        while (_bitLength + length >= 8) {
          _out.writeByte(0xff & ( (data << _bitLength) | _bitBuffer) );
          length -= (8 - _bitLength);
          data >>>= (8 - _bitLength);
          _bitBuffer = 0;
          _bitLength = 0;
        }

        _bitBuffer = (data << _bitLength) | _bitBuffer;
        _bitLength = _bitLength + length;
      };

      _this.flush = function() {
        if (_bitLength > 0) {
          _out.writeByte(_bitBuffer);
        }
      };

      return _this;
    };

    var getLZWRaster = function(lzwMinCodeSize) {

      var clearCode = 1 << lzwMinCodeSize;
      var endCode = (1 << lzwMinCodeSize) + 1;
      var bitLength = lzwMinCodeSize + 1;

      // Setup LZWTable
      var table = lzwTable();

      for (var i = 0; i < clearCode; i += 1) {
        table.add(String.fromCharCode(i) );
      }
      table.add(String.fromCharCode(clearCode) );
      table.add(String.fromCharCode(endCode) );

      var byteOut = byteArrayOutputStream();
      var bitOut = bitOutputStream(byteOut);

      // clear code
      bitOut.write(clearCode, bitLength);

      var dataIndex = 0;

      var s = String.fromCharCode(_data[dataIndex]);
      dataIndex += 1;

      while (dataIndex < _data.length) {

        var c = String.fromCharCode(_data[dataIndex]);
        dataIndex += 1;

        if (table.contains(s + c) ) {

          s = s + c;

        } else {

          bitOut.write(table.indexOf(s), bitLength);

          if (table.size() < 0xfff) {

            if (table.size() == (1 << bitLength) ) {
              bitLength += 1;
            }

            table.add(s + c);
          }

          s = c;
        }
      }

      bitOut.write(table.indexOf(s), bitLength);

      // end code
      bitOut.write(endCode, bitLength);

      bitOut.flush();

      return byteOut.toByteArray();
    };

    var lzwTable = function() {

      var _map = {};
      var _size = 0;

      var _this = {};

      _this.add = function(key) {
        if (_this.contains(key) ) {
          throw 'dup key:' + key;
        }
        _map[key] = _size;
        _size += 1;
      };

      _this.size = function() {
        return _size;
      };

      _this.indexOf = function(key) {
        return _map[key];
      };

      _this.contains = function(key) {
        return typeof _map[key] != 'undefined';
      };

      return _this;
    };

    return _this;
  };

  var createDataURL = function(width, height, getPixel) {
    var gif = gifImage(width, height);
    for (var y = 0; y < height; y += 1) {
      for (var x = 0; x < width; x += 1) {
        gif.setPixel(x, y, getPixel(x, y) );
      }
    }

    var b = byteArrayOutputStream();
    gif.write(b);

    var base64 = base64EncodeOutputStream();
    var bytes = b.toByteArray();
    for (var i = 0; i < bytes.length; i += 1) {
      base64.writeByte(bytes[i]);
    }
    base64.flush();

    return 'data:image/gif;base64,' + base64;
  };

  //---------------------------------------------------------------------
  // returns qrcode function.

  return qrcode;
}();

// multibyte support
!function() {

  qrcode.stringToBytesFuncs['UTF-8'] = function(s) {
    // http://stackoverflow.com/questions/18729405/how-to-convert-utf8-string-to-byte-array
    function toUTF8Array(str) {
      var utf8 = [];
      for (var i=0; i < str.length; i++) {
        var charcode = str.charCodeAt(i);
        if (charcode < 0x80) utf8.push(charcode);
        else if (charcode < 0x800) {
          utf8.push(0xc0 | (charcode >> 6),
              0x80 | (charcode & 0x3f));
        }
        else if (charcode < 0xd800 || charcode >= 0xe000) {
          utf8.push(0xe0 | (charcode >> 12),
              0x80 | ((charcode>>6) & 0x3f),
              0x80 | (charcode & 0x3f));
        }
        // surrogate pair
        else {
          i++;
          // UTF-16 encodes 0x10000-0x10FFFF by
          // subtracting 0x10000 and splitting the
          // 20 bits of 0x0-0xFFFFF into two halves
          charcode = 0x10000 + (((charcode & 0x3ff)<<10)
            | (str.charCodeAt(i) & 0x3ff));
          utf8.push(0xf0 | (charcode >>18),
              0x80 | ((charcode>>12) & 0x3f),
              0x80 | ((charcode>>6) & 0x3f),
              0x80 | (charcode & 0x3f));
        }
      }
      return utf8;
    }
    return toUTF8Array(s);
  };

}();

(function (factory) {
  if (typeof define === 'function' && define.amd) {
      define([], factory);
  } else if (typeof exports === 'object') {
      module.exports = factory();
  }
}(function () {
    return qrcode;
}));

window.FMTQr=qrcode;})();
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
        return (co.logo ? Promise.resolve(co.logo) : loadLogo(co.logo_url || '/logo.png?v=396dc8e0').then(function (l) { return l || loadLogo('/logo.png?v=396dc8e0'); })).then(function (l) { st.info._logo = l; drawAll(); });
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
          var co = info.company || {}, key = co.logo_url || '/logo.png?v=396dc8e0';
          if (co.logo) { info._logo = co.logo; return null; }
          logos[key] = logos[key] || loadLogo(key).then(function (l) { return l || loadLogo('/logo.png?v=396dc8e0'); });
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
