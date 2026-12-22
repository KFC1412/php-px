/**
 * 课后点评照片：浏览器端读取源片 Exif + 选图即压缩（v18 修复大图上传）
 * ============================================================================
 * 背景：共享主机 post_max_size=8M / upload_max_filesize=2M，手机原图动辄 9MB，
 *       直接 POST 会被 PHP 整个丢弃，连带 $_POST 为空触发 CSRF 误报。
 * 做法：选图时先解析 JPEG APP1 的 Exif（IFD0 / ExifIFD / GPSIFD，含 GPS 十进制度）
 *       并把 JSON 写入同表单的 exif_json[]，再用 canvas 压到 ≤20KB/800px 替换上传文件。
 *       服务端 review_photo_upload() 优先采用该 JSON 写同名 .json；小图未经前端处理时
 *       仍由 PHP exif_read_data() 兜底，两条路径输出结构完全一致。
 * 兼容：本文件同时支持 Node（module.exports = ReviewPhotoExif），便于直接跑真图比对验证。
 */
(function (root) {
  'use strict';

  var LIMIT = 20480, MAXW = 800, MINW = 160, MINQ = 0.2;
  var TYPE_SIZE = { 1: 1, 2: 1, 3: 2, 4: 4, 5: 8, 7: 1, 9: 4, 10: 8 };

  var TAG_IFD0 = {
    0x0100: 'ImageWidth', 0x0101: 'ImageHeight', 0x010F: 'Make', 0x0110: 'Model',
    0x0112: 'Orientation', 0x011A: 'XResolution', 0x011B: 'YResolution',
    0x0128: 'ResolutionUnit', 0x0131: 'Software', 0x0132: 'DateTime'
  };
  var TAG_EXIF = {
    0x9000: 'ExifVersion', 0x9003: 'DateTimeOriginal', 0x9004: 'DateTimeDigitized',
    0x829A: 'ExposureTime', 0x829D: 'FNumber', 0x8822: 'ExposureProgram',
    0x8827: 'ISOSpeedRatings', 0x9207: 'MeteringMode', 0x9209: 'Flash',
    0x920A: 'FocalLength', 0xA001: 'ColorSpace', 0xA002: 'PixelXDimension',
    0xA003: 'PixelYDimension', 0xA403: 'WhiteBalance'
  };
  var TAG_GPS = {
    0x0000: 'GPSVersionID', 0x0001: 'GPSLatitudeRef', 0x0002: 'GPSLatitude',
    0x0003: 'GPSLongitudeRef', 0x0004: 'GPSLongitude', 0x0005: 'GPSAltitudeRef',
    0x0006: 'GPSAltitude', 0x0007: 'GPSTimeStamp', 0x001D: 'GPSDateStamp'
  };

  function u16(dv, off, le) { return dv.getUint16(off, le); }
  function u32(dv, off, le) { return dv.getUint32(off, le); }

  /** 读取一个 IFD entry 的值，返回与 PHP exif_read_data() 同形的标量/数组 */
  function readEntry(dv, tiffStart, entryOff, le) {
    var tag = u16(dv, entryOff, le), type = u16(dv, entryOff + 2, le);
    var count = u32(dv, entryOff + 4, le), ts = TYPE_SIZE[type];
    if (!ts || count > 512) return [tag, null];
    var byteLen = ts * count, base;
    if (byteLen <= 4) base = entryOff + 8;
    else base = tiffStart + u32(dv, entryOff + 8, le);
    if (base < 0 || base + byteLen > dv.byteLength) return [tag, null];

    var i, out;
    if (type === 2 || type === 7) { // ASCII / UNDEFINED
      var s = '';
      for (i = 0; i < byteLen; i++) {
        var c = dv.getUint8(base + i);
        if (c === 0) break;
        s += String.fromCharCode(c);
      }
      return [tag, s.replace(/\s+$/, '')];
    }
    if (type === 5 || type === 10) { // RATIONAL / SRATIONAL
      var rats = [];
      for (i = 0; i < count; i++) {
        var n = type === 10 ? dv.getInt32(base + i * 8, le) : dv.getUint32(base + i * 8, le);
        var d = type === 10 ? dv.getInt32(base + i * 8 + 4, le) : dv.getUint32(base + i * 8 + 4, le);
        rats.push(n + '/' + d);
      }
      return [tag, count === 1 ? rats[0] : rats];
    }
    out = [];
    for (i = 0; i < count; i++) {
      var p = base + i * ts;
      if (type === 1) out.push(dv.getUint8(p));
      else if (type === 3) out.push(u16(dv, p, le));
      else if (type === 4) out.push(u32(dv, p, le));
      else if (type === 9) out.push(dv.getInt32(p, le));
    }
    return [tag, count === 1 ? out[0] : out];
  }

  function readIFD(dv, tiffStart, ifdOff, le, map) {
    var out = {};
    if (ifdOff < 0 || ifdOff + 2 > dv.byteLength) return out;
    var n = u16(dv, ifdOff, le);
    if (n > 256) return out;
    for (var i = 0; i < n; i++) {
      var off = ifdOff + 2 + i * 12;
      if (off + 12 > dv.byteLength) break;
      var pair = readEntry(dv, tiffStart, off, le);
      if (map[pair[0]] && pair[1] !== null && pair[1] !== '') out[map[pair[0]]] = pair[1];
    }
    return out;
  }

  /** RATIONAL 字符串数组 → 十进制度；S/W 取负 */
  function dmsToDecimal(dms, ref) {
    if (!Array.isArray(dms) || dms.length < 2) return null;
    function frac(s) {
      var p = String(s).split('/');
      var d = parseFloat(p[1] || '1');
      return d > 0 ? parseFloat(p[0]) / d : 0;
    }
    var v = frac(dms[0]) + frac(dms[1]) / 60 + (dms[2] ? frac(dms[2]) / 3600 : 0);
    if (String(ref || '').toUpperCase() === 'S' || String(ref || '').toUpperCase() === 'W') v = -v;
    return Math.round(v * 1000000) / 1000000;
  }

  /** 解析 JPEG 源片的 Exif，输出与 lib/review_photo.php::review_exif_read() 同构 */
  function parseExif(input) {
    var buf = input instanceof ArrayBuffer ? input : new Uint8Array(input).buffer;
    var dv = new DataView(buf);
    if (dv.byteLength < 12 || dv.getUint16(0) !== 0xFFD8) return {};
    var tiffStart = -1, pos = 2;
    while (pos + 4 <= dv.byteLength) {
      if (dv.getUint8(pos) !== 0xFF) { pos++; continue; }
      var marker = dv.getUint8(pos + 1);
      if (marker === 0xD9 || marker === 0xDA) break;
      if (marker === 0x01 || (marker >= 0xD0 && marker <= 0xD7)) { pos += 2; continue; }
      var len = dv.getUint16(pos + 2, false); // JPEG 段长度恒为大端
      if (len < 2 || pos + 2 + len > dv.byteLength) break;
      if (marker === 0xE1 && pos + 10 <= dv.byteLength &&
          dv.getUint32(pos + 4, false) === 0x45786966 && dv.getUint16(pos + 8, false) === 0x0000) {
        tiffStart = pos + 10; // 跳过 marker+len+"Exif\0\0"
        break;
      }
      pos += 2 + len;
    }
    if (tiffStart < 0 || tiffStart + 8 > dv.byteLength) return {};

    var bo = dv.getUint16(tiffStart, false);
    var le = bo === 0x4949;
    if (!le && bo !== 0x4D4D) return {};
    if (u16(dv, tiffStart + 2, le) !== 42) return {};
    var ifd0Off = tiffStart + u32(dv, tiffStart + 4, le);

    var f0 = readIFD(dv, tiffStart, ifd0Off, le, TAG_IFD0);
    var fields = {};
    Object.keys(f0).forEach(function (k) { if (k !== 'Exif_IFD_Pointer' && k !== 'GPS_IFD_Pointer') fields[k] = f0[k]; });

    // 找到 ExifIFD 与 GPSIFD 指针（这两个 tag 不在展示白名单内）
    var exifPtr = 0, gpsPtr = 0, n = u16(dv, ifd0Off, le);
    for (var i = 0; i < n; i++) {
      var off = ifd0Off + 2 + i * 12, tag = u16(dv, off, le);
      if (tag === 0x8769) exifPtr = u32(dv, off + 8, le);
      if (tag === 0x8825) gpsPtr = u32(dv, off + 8, le);
    }
    if (exifPtr) {
      var fe = readIFD(dv, tiffStart, tiffStart + exifPtr, le, TAG_EXIF);
      Object.keys(fe).forEach(function (k) { fields[k] = fe[k]; });
    }

    var out = { fields: fields };
    if (gpsPtr) {
      var g = readIFD(dv, tiffStart, tiffStart + gpsPtr, le, TAG_GPS);
      if (Object.keys(g).length) {
        out.GPS = {
          lat: dmsToDecimal(g.GPSLatitude, g.GPSLatitudeRef),
          lon: dmsToDecimal(g.GPSLongitude, g.GPSLongitudeRef),
          lat_ref: g.GPSLatitudeRef || '',
          lon_ref: g.GPSLongitudeRef || '',
          altitude: g.GPSAltitude ? parseFloat(String(g.GPSAltitude).split('/')[0]) / (parseFloat(String(g.GPSAltitude).split('/')[1] || '1') || 1) : null,
          altitude_ref: g.GPSAltitudeRef !== undefined ? String(g.GPSAltitudeRef) : '',
          timestamp: g.GPSTimeStamp || null,
          datestamp: g.GPSDateStamp || '',
          raw: g
        };
      }
    }
    return out;
  }

  /**
   * 从源片抽取全部元数据 APP 段（APP1 Exif / APP1 XMP / APP2 ICC / APP13 IPTC / APP14 / COM）
   * 拼成仅含 SOI + 元数据段 + EOI 的轻量 JPEG 副本（通常几十 KB，不含图像像素）。
   * 服务端用 PHP exif_read_data() + XMP 解析这份副本，得到权威、完整的 Exif 详细。
   */
  function extractMetaFromBuffer(input) {
    var buf = input instanceof ArrayBuffer ? input : new Uint8Array(input).buffer;
    var bytes = new Uint8Array(buf), dv = new DataView(buf);
    if (bytes.length < 4 || bytes[0] !== 0xFF || bytes[1] !== 0xD8) return null;
    // 原样复制从 SOI 到 SOS 段结束的整个 JPEG 头（含 APP1 Exif/XMP、DQT、DHT、SOF、SOS），
    // 只丢弃后面的图像像素数据，再补 1 字节扫描数据 + EOI。
    // 这样得到的是结构完整、可被 PHP exif_read_data() 解析的极小 JPEG（通常几十 KB）。
    var pos = 2, hasSos = false;
    while (pos + 4 <= bytes.length) {
      if (bytes[pos] !== 0xFF) break;
      var marker = bytes[pos + 1];
      if (marker === 0xD9) break;
      if (marker === 0x01 || (marker >= 0xD0 && marker <= 0xD7)) { pos += 2; continue; }
      var len = dv.getUint16(pos + 2, false);
      if (len < 2 || pos + 2 + len > Math.min(bytes.length, 2 * 1024 * 1024)) break;
      pos += 2 + len;
      if (marker === 0xDA) { hasSos = true; break; }
    }
    if (!hasSos) return null;
    var header = bytes.subarray(0, pos);
    var out = new Uint8Array(header.length + 3);
    out.set(header, 0);
    out[header.length] = 0x00;
    out[header.length + 1] = 0xFF;
    out[header.length + 2] = 0xD9;
    return out;
  }

  /** canvas 压缩：与后端 image_compress_jpeg() 同策略，≤20KB / ≤800px */
  function compress(file, limit, maxW0) {
    var limitB = limit || LIMIT, maxW = maxW0 || MAXW;
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file), img = new Image();
      img.onload = function () {
        URL.revokeObjectURL(url);
        var w = img.naturalWidth, h = img.naturalHeight;
        if (!w || !h) { reject(new Error('bad image')); return; }
        var cv = document.createElement('canvas'), ctx = cv.getContext('2d');
        var floorW = Math.min(MINW, w), best = null, curW = 0, curH = 0;
        function draw(mw) {
          curW = mw; curH = Math.max(1, Math.round(h * mw / w));
          cv.width = curW; cv.height = curH;
          ctx.fillStyle = '#fff';
          ctx.fillRect(0, 0, curW, curH);
          ctx.drawImage(img, 0, 0, curW, curH);
        }
        function finish() {
          if (!best) { reject(new Error('encode failed')); return; }
          resolve({ blob: best, size: best.size, orig: file.size, w: curW, h: curH,
                    name: (file.name || 'photo').replace(/\.[^.]+$/, '') + '.jpg' });
        }
        function tryQuality(mw, q) {
          draw(mw);
          cv.toBlob(function (b) {
            if (!b) { reject(new Error('toBlob failed')); return; }
            best = b;
            if (b.size <= limitB) { finish(); return; }
            if (q > MINQ) { tryQuality(mw, Math.max(MINQ, Math.round((q - 0.1) * 100) / 100)); return; }
            if (mw <= floorW) { finish(); return; }
            tryQuality(Math.max(floorW, Math.round(mw * 0.8)), 0.85);
          }, 'image/jpeg', q);
        }
        tryQuality(Math.min(maxW, w), 0.85);
      };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode failed')); };
      img.src = url;
    });
  }

  function kb(n) { return (n / 1024).toFixed(1) + 'KB'; }

  function ensureExifInputs(form) {
    var old = form.querySelectorAll('input[data-review-exif], input[data-review-meta]');
    for (var i = 0; i < old.length; i++) old[i].parentNode.removeChild(old[i]);
  }
  function appendExifInputs(form, list) {
    list.forEach(function (j) {
      var h = document.createElement('input');
      h.type = 'hidden'; h.name = 'exif_json[]'; h.setAttribute('data-review-exif', '1');
      h.value = JSON.stringify(j || {});
      form.appendChild(h);
    });
  }
  function appendMetaInput(form, metas) {
    if (!metas || !metas.length) return;
    var dt = new DataTransfer();
    metas.forEach(function (m, i) {
      if (m) dt.items.add(new File([m], 'meta_' + i + '.jpg', { type: 'image/jpeg' }));
    });
    if (!dt.files.length) return;
    var f = document.createElement('input');
    f.type = 'file'; f.name = 'meta_file[]'; f.setAttribute('data-review-meta', '1');
    f.style.display = 'none';
    f.files = dt.files;
    form.appendChild(f);
  }
  function tipOf(input) {
    var t = input.parentNode.querySelector('.review-photo-tip');
    if (!t) {
      t = document.createElement('div');
      t.className = 'review-photo-tip muted';
      t.style.cssText = 'font-size:11px;margin-top:3px';
      input.parentNode.appendChild(t);
    }
    return t;
  }

  function bind() {
    var inputs = document.querySelectorAll('input[data-review-photo-input]');
    for (var k = 0; k < inputs.length; k++) (function (input) {
      var form = input.form;
      if (!form) return;
      // 提交时若仍在压缩，拦住避免绕过替换直接传原图
      form.addEventListener('submit', function (e) {
        if (window.__reviewPhotoBusy > 0) {
          e.preventDefault();
          alert('照片正在压缩，请稍候一两秒再提交');
        }
      });
      input.addEventListener('change', function () {
        ensureExifInputs(form);
        var files = input.files ? Array.prototype.slice.call(input.files) : [];
        if (!files.length) return;
        var tip = tipOf(input);
        window.__reviewPhotoBusy = (window.__reviewPhotoBusy || 0) + 1;
        tip.textContent = '正在读取 Exif 并压缩 ' + files.length + ' 张照片…';
        var tasks = files.map(function (f) {
          // 全部 APP 元数据段都在文件头，读前 2MB 即可，无需把 9MB 原图整段读入内存
          var head = f.slice(0, 2 * 1024 * 1024).arrayBuffer();
          return head.then(function (buf) {
            var exif = parseExif(buf);
            var meta = extractMetaFromBuffer(buf);
            return compress(f).then(function (r) {
              return { exif: exif, meta: meta, r: r, orig: f.size };
            });
          });
        });
        Promise.all(tasks).then(function (results) {
          var dt = new DataTransfer(), exifs = [], metas = [], totalOrig = 0, totalNew = 0, metaBytes = 0;
          results.forEach(function (x) {
            var out = new File([x.r.blob], x.r.name, { type: 'image/jpeg' });
            dt.items.add(out);
            exifs.push(x.exif);
            metas.push(x.meta);
            totalOrig += x.orig; totalNew += x.r.size;
            if (x.meta) metaBytes += x.meta.length;
          });
          var replaced = false;
          try { input.files = dt.files; replaced = true; } catch (e) { /* 老浏览器不支持替换 */ }
          if (replaced) {
            appendExifInputs(form, exifs);
            appendMetaInput(form, metas);
            tip.textContent = '已压缩：' + kb(totalOrig) + ' → ' + kb(totalNew) +
              '（' + results.length + ' 张；源片元数据 ' + kb(metaBytes) + ' 已提取，服务端将完整解析 Exif / XMP）';
          } else {
            tip.textContent = '当前浏览器不支持替换上传文件，将按原图提交；请换用 Chrome / Edge / Safari 新版';
          }
          window.__reviewPhotoBusy--;
        }).catch(function () {
          tip.textContent = '本地处理失败，请换一张 jpg/png/webp/gif 照片重试';
          window.__reviewPhotoBusy--;
        });
      });
    })(inputs[k]);
  }

  var api = { parseExif: parseExif, extractMetaFromBuffer: extractMetaFromBuffer, compress: compress, bind: bind };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else root.ReviewPhotoExif = api;

  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind);
    else bind();
  }
})(typeof window !== 'undefined' ? window : globalThis);
