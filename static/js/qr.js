/**
 * 本地二维码前端封装 —— 离线，不依赖任何 CDN / 在线接口
 * ------------------------------------------------------------------
 * 底层库：static/js/qrcode.js（MIT License, Copyright (c) 2009 Kazuhiko Arase）
 *
 * 为什么需要这层封装：
 *   1) UTF-8：底层默认按 latin-1 取字节，中文会编出错误内容，必须切到 UTF-8 映射。
 *   2) 弹窗自包含：后台与学员端/教练端没有前台的模态弹窗函数，这里自建遮罩弹窗，
 *      四个端（前台/后台/学员端/教练端）引入本文件即可用，不依赖任何其它脚本。
 *   3) SVG 自绘：与 PHP 版 lib/qr.php 使用同一套「逐行合并 + viewBox 用模块坐标」画法，
 *      保证前后端生成的矩阵一致、图形体积最小。
 *
 * 对外接口（全局 qrCode）：
 *   qrCode.svg(text, opts)                → SVG 字符串
 *   qrCode.render(elemOrId, text, opts)   → 渲染进指定元素
 *   qrCode.modal(title, text, opts)       → 弹出二维码弹窗（含放大全屏/保存图片/复制链接）
 *   qrCode.toggleFull()                   → 切换「放大全屏」（把码铺满整屏，学员更容易扫上）
 *   qrCode.closeModal()                   → 关闭弹窗并复位全屏状态
 *   qrCode.download(text, filename, opts) → 直接下载 PNG
 */
(function (global) {
    'use strict';

    if (!global.qrcode) {
        // 底层库未加载时静默降级，不影响页面其它功能
        global.qrCode = { ready: false };
        return;
    }
    // 中文/UTF-8 必须使用 UTF-8 字节映射（默认的 latin-1 无法编码中文）
    if (global.qrcode.stringToBytesFuncs && global.qrcode.stringToBytesFuncs['UTF-8']) {
        global.qrcode.stringToBytes = global.qrcode.stringToBytesFuncs['UTF-8'];
    }

    function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function build(text, ecl) {
        var qr = global.qrcode(0, ecl || 'M');   // 版本号传 0 = 自动挑选最小可用版本
        qr.addData(String(text));
        qr.make();
        return qr;
    }

    /** 取二维码矩阵（0/1 二维数组），便于测试比对与二次加工 */
    function matrix(text, ecl) {
        var qr = build(text, ecl);
        var n = qr.getModuleCount();
        var out = [];
        for (var r = 0; r < n; r++) {
            var row = [];
            for (var c = 0; c < n; c++) { row.push(qr.isDark(r, c) ? 1 : 0); }
            out.push(row);
        }
        return out;
    }

    /** 生成 SVG 二维码字符串 */
    function svgTag(text, opts) {
        opts = opts || {};
        var size   = opts.size || 180;
        var margin = (opts.margin === undefined) ? 2 : opts.margin;
        var ecl    = opts.ecl || 'M';
        var cls    = opts.className || 'qr-img';
        var alt    = opts.alt || '二维码';

        var qr = build(text, ecl);
        var n = qr.getModuleCount();
        var total = n + margin * 2;
        // 与 lib/qr.php 相同的画法：逐行把连续暗模块合并成一条 path 子路径
        var d = '';
        for (var r = 0; r < n; r++) {
            var c = 0;
            while (c < n) {
                if (!qr.isDark(r, c)) { c++; continue; }
                var s = c;
                while (c < n && qr.isDark(r, c)) { c++; }
                var w = c - s;
                d += 'M' + (s + margin) + ' ' + (r + margin) + 'h' + w + 'v1h-' + w + 'z';
            }
        }
        return '<svg class="' + esc(cls) + '" xmlns="http://www.w3.org/2000/svg" width="' + size +
            '" height="' + size + '" viewBox="0 0 ' + total + ' ' + total +
            '" shape-rendering="crispEdges" role="img" aria-label="' + esc(alt) + '">' +
            '<path fill="#ffffff" d="M0 0h' + total + 'v' + total + 'h-' + total + 'z"/>' +
            '<path fill="#000000" d="' + d + '"/>' + '</svg>';
    }

    /** 渲染进元素（支持元素或 id） */
    function render(target, text, opts) {
        var el = (typeof target === 'string') ? document.getElementById(target) : target;
        if (!el) return false;
        el.innerHTML = svgTag(text, opts);
        return true;
    }

    /** 下载 PNG（把 SVG 画进 canvas 再导出，微信/打印通用） */
    function download(text, filename, opts) {
        opts = opts || {};
        var px = opts.px || 640;
        var svg = svgTag(text, { size: px, margin: 4, ecl: opts.ecl || 'M' });
        filename = (filename || 'qrcode') + '.png';

        function saveBlob(blob) {
            try {
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                setTimeout(function () { URL.revokeObjectURL(url); }, 3000);
            } catch (e) {
                var w = window.open('', '_blank');
                if (w) { w.document.write('<img src="' + url + '">'); }
            }
        }

        var img = new Image();
        img.onload = function () {
            var cv = document.createElement('canvas');
            cv.width = cv.height = px;
            var ctx = cv.getContext('2d');
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, px, px);
            ctx.drawImage(img, 0, 0, px, px);
            if (cv.toBlob) {
                cv.toBlob(saveBlob, 'image/png');
            } else {
                var d = cv.toDataURL('image/png');
                var a = document.createElement('a');
                a.href = d; a.download = filename;
                document.body.appendChild(a); a.click(); document.body.removeChild(a);
            }
        };
        img.onerror = function () {
            alert('生成图片失败，请直接对二维码截图保存');
        };
        img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    }

    /** 自包含弹窗：不依赖任何其它脚本（学员端/教练端/后台均可用） */
    function modal(title, text, opts) {
        opts = opts || {};
        var mask = document.getElementById('qr-mask');
        if (!mask) {
            mask = document.createElement('div');
            mask.id = 'qr-mask';
            mask.className = 'qr-mask';
            mask.innerHTML =
                '<div class="qr-box" role="dialog" aria-modal="true">' +
                    '<div class="qr-box-hd"><b id="qr-box-title"></b>' +
                        '<span class="qr-box-x" id="qr-box-close" role="button" aria-label="关闭">&times;</span>' +
                    '</div>' +
                    '<div class="qr-box-bd" id="qr-box-bd"></div>' +
                '</div>';
            document.body.appendChild(mask);
            mask.addEventListener('click', function (e) {
                if (e.target === mask || e.target.id === 'qr-box-close') { closeModal(); }
            });
            document.addEventListener('keydown', function (e) {
                if (e.keyCode === 27) { closeModal(); }
            });
        }
        var tip = opts.tip || '用手机「扫一扫」';
        // ⚠️ 尺寸由 CSS（.qr-box-bd .qr-img）控制到「占满弹窗可用宽度」——二维码越大越好扫。
        //    这里的 size 只是没有 CSS 时的兜底（SVG 走 viewBox，缩放不会失真）。
        var html = svgTag(text, { size: 320, margin: 2, ecl: opts.ecl || 'M', alt: opts.alt || title || '二维码' })
            + '<div class="qr-tip">' + esc(tip) + '</div>'
            + '<div class="qr-actions">'
            // ⚠️ 「放大全屏」是「学员能不能扫上」的**最大杠杆**，不是美化：
            //    教练屏上 320px 的码，学员隔 30cm 拍在画面里只剩一两百像素（≈2~3px/模块），
            //    正好卡在「模糊÷模块」硬墙之下；把码铺满整屏后模块像素直接翻数倍。
            //    纯 CSS 实现（.qr-mask.qr-full），不依赖任何库。
            + '<button type="button" class="small" id="qr-btn-full">放大全屏</button>'
            + '<button type="button" class="small gray" id="qr-btn-save">保存图片</button>'
            + '<button type="button" class="small gray" onclick="qrCode.closeModal()">关闭</button>'
            + '</div>'
            + '<div class="qr-link" id="qr-link-text">' + esc(text) + '</div>';

        document.getElementById('qr-box-title').innerText = title || '二维码';
        var bd = document.getElementById('qr-box-bd');
        bd.innerHTML = html;
        mask.className = 'qr-mask';          // 每次打开都从非全屏开始（上次的 qr-full 必须清掉）
        mask.style.display = 'flex';

        var bfull = document.getElementById('qr-btn-full');
        if (bfull) { bfull.onclick = toggleFull; }
        var btn = document.getElementById('qr-btn-save');
        if (btn) {
            btn.onclick = function () {
                download(text, (opts.filename || 'qrcode'), { px: 640, ecl: opts.ecl || 'M' });
            };
        }
        // 长链接点击可直接复制（部分浏览器剪贴板需用户手势，故放在点击里）
        var lk = document.getElementById('qr-link-text');
        if (lk) {
            lk.title = '点击复制链接';
            lk.style.cursor = 'pointer';
            lk.onclick = function () {
                var done = function () { lk.innerText = '已复制到剪贴板'; };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(done, function () {});
                } else {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    try { document.execCommand('copy'); done(); } catch (e) {}
                    document.body.removeChild(ta);
                }
            };
        }
    }

    /** 「放大全屏」开关：把二维码铺到整屏（教练用平板/电脑出示时收益最大）。
     *  ⚠️ 必须留好退路：全屏后头部的 ×、ESC、点遮罩都能退出，底部按钮文字同步变「退出全屏」。
     *  ⚠️ `closeModal()` 必须把 qr-full 清掉，否则下次打开直接满屏，用户找不到「关闭」。 */
    function toggleFull() {
        var mask = document.getElementById('qr-mask');
        if (!mask) return false;
        var on = (' ' + mask.className + ' ').indexOf(' qr-full ') < 0;
        mask.className = on ? 'qr-mask qr-full' : 'qr-mask';
        var b = document.getElementById('qr-btn-full');
        if (b) { b.innerText = on ? '退出全屏' : '放大全屏'; }
        return on;
    }

    function closeModal() {
        var mask = document.getElementById('qr-mask');
        if (mask) {
            mask.className = 'qr-mask';      // 复位全屏，见 toggleFull 的注释
            mask.style.display = 'none';
        }
        var b = document.getElementById('qr-btn-full');
        if (b) { b.innerText = '放大全屏'; }
    }

    global.qrCode = {
        ready: true,
        svg: svgTag,
        matrix: matrix,
        render: render,
        modal: modal,
        closeModal: closeModal,
        toggleFull: toggleFull,
        download: download
    };
})(window);
