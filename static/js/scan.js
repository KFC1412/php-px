/**
 * 学员端「扫一扫」—— 摄像头取景 + 本地解码 + 安全解析（全离线，不引任何 CDN / 在线接口）
 * ------------------------------------------------------------------
 * 依赖：static/js/jsQR.js（本地解码库，Apache-2.0）
 *       若浏览器自带 BarcodeDetector（Android Chrome 等）则优先用它，更快更省电；
 *       任何异常都会永久退回 jsQR，不影响功能。
 *
 * 职责边界（很重要，安全全在这里）：
 *   本文件只做三件事：① 取摄像头画面；② 把画面解成文本；③ 把文本校验成「可以跳转的签到地址」。
 *   ⚠️ 绝不信任扫码结果：只接受路径为 student/sign_in.php 的内容，并且**用本站 origin 重新拼 URL**
 *      （只用其中的 sid 与 t），所以伪造的二维码最多把用户带到本站签到页，再由服务端
 *      student/sign_in.php 的 HMAC 令牌校验挡下。客户端从不判断「令牌是否有效」，
 *      也从不把扫码原文交给 location，更不上传任何图像（全部在本机解码）。
 *
 * 对外接口（全局 qrScan）：
 *   qrScan.supported()                → { camera, secure, decoder, reason }   环境自检
 *   qrScan.parseSignText(text, cfg)   → { ok, url, sid, token, reason }       纯函数，测试直接调
 *   qrScan.decodeImageData(d,w,h,o)   → text | null       单趟解码（纯函数，测试直接调）
 *   qrScan.decodeFrame(d,w,h,o)       → text | null       取景解码（o.stage 分档；最高档=pipeUpload）
 *   qrScan.pipeUpload(img)            → text | null       上传图片完整管线（同步，页面走 scanImage）
 *   qrScan.scanImage(img, cb)         → 异步 cb(text|null, reason)，上传图片兜底用
 *                                       reason ∈ '' | 'badimg' | 'oom'（区分「图里没码」与「图没读进来」）
 *   qrScan.boxResize/toLong/unsharp/ladderPass/livePlan                  图像处理原语（测试直接调）
 *   qrScan.start(opts) / qrScan.stop() / qrScan.running()
 *   qrScan.torchAvailable()           → 设备是否支持补光（页面据此显示/隐藏按钮）
 *   qrScan.torchOn() / qrScan.setTorch(on, cb)   → 开关补光；cb(ok=false) 时页面应收起按钮
 *   qrScan.reasonText(reason)         → 对应中文文案
 *   qrScan.TEXTS                      → 文案表（每个 reason 必须有一条，测试守着）
 */
(function (global) {
    'use strict';

    /* ============================================================
       一、文案表（客户端 UI 提示；服务端的 msg 出口在 lib/error.php，二者互不干涉）
       ============================================================ */
    var TEXTS = {
        empty:      '没有识别到内容，请对准二维码再试',
        toolong:    '二维码内容过长，不像是签到二维码',
        scheme:     '二维码内容含不支持的协议，已忽略',
        badurl:     '二维码内容无法识别为链接',
        notsign:    '这不是本中心的签到二维码，请对准教练出示的二维码',
        nosid:      '签到二维码缺少排课编号，请联系教练重新出示',
        notoken:    '签到二维码缺少校验令牌，请联系教练重新出示',
        starting:   '正在启动摄像头…',
        scanning:   '把二维码放进取景框，识别成功会自动跳转签到',
        found:      '已识别到签到二维码，正在跳转…',
        paused:     '已暂停取景，切回本页会自动继续',
        denied:     '摄像头权限被拒绝。请在浏览器设置里允许本站使用摄像头，或改用下面的「拍照识别」',
        nocam:      '没有找到可用的摄像头，可改用「拍照识别」，或直接在课表页点「我要签到」',
        busy:       '摄像头被其它程序占用，请关闭后重试，或改用「拍照识别」',
        insecure:   '当前不是 HTTPS 安全环境，浏览器不允许网页调用摄像头。请改用下面的「拍照识别」，或让教练报签到码',
        unsupported:'当前浏览器不支持扫一扫取景，请改用下面的「拍照识别」或「从相册选图」',
        nodecoder:  '解码组件未加载成功，请刷新页面重试；也可改用「拍照识别」',
        nofile:     '没有选择图片',
        opencam:    '正在打开相机…请对准教练屏幕上的二维码，拍清楚、别反光',
        imgback:    '已取消选择图片，点「拍照识别」或「开始扫码」可以重试',
        imgbusy:    '正在识别图片，请稍候…',
        imgnone:    '这张图片里没有识别到二维码：请拍得近一点、正对屏幕避免反光，或改用「输入签到码」',
        imgfail:    '这张照片打不开。部分 iPhone 原图是 HEIC 格式，浏览器解不了 —— 请改用「截图」再上传（截图一定是通用格式）',
        oom:        '这张照片太大了，手机内存不足没能读取。请改用「截图」而不是原图，或用「从相册选图」挑一张小一点的',
        hintfar:    '还没识别到：请再靠近一点，让二维码占满取景框',
        hinttry:    '还是不行？请正对屏幕、避免反光，或改用下面的「输入签到码」/「拍照识别」',
        hintswitch: '还没认出来？点下面的「拍照识别」拍一张（系统相机能对焦、能凑近，通常又快又准）',
        nofind:     '还没识别到二维码：请让二维码占满取景框、离近一点，并避免反光（也可以打开补光）'
    };

    /* ============================================================
       二、纯函数：文本 → 可跳转的签到地址
       ============================================================ */

    function bad(reason) { return { ok: false, url: '', sid: 0, token: '', reason: reason }; }

    function endsWith(s, tail) { return s.length >= tail.length && s.slice(s.length - tail.length) === tail; }

    /**
     * 取出「路径 + 查询串」，忽略协议与主机。
     * 优先用标准 URL；老浏览器没有 URL 时手工拆解（不依赖任何库）。
     */
    function pathQuery(text, base) {
        if (typeof global.URL === 'function') {
            try {
                var u = new global.URL(text, base);
                return { p: u.pathname, q: u.search };
            } catch (e) { return null; }
        }
        var s = String(text);
        var m = /^[a-z][a-z0-9+.\-]*:\/\//i.exec(s);
        if (m) {
            var i = s.indexOf('/', m[0].length);
            s = (i < 0) ? '/' : s.slice(i);
        }
        var hash = s.indexOf('#');
        if (hash >= 0) s = s.slice(0, hash);
        if (s.charAt(0) !== '/') s = '/' + s;
        var qi = s.indexOf('?');
        return { p: (qi < 0 ? s : s.slice(0, qi)), q: (qi < 0 ? '' : s.slice(qi)) };
    }

    /** 解析查询串为对象（只做一次 decodeURIComponent，值里的 + 视作空格） */
    function queryParams(q) {
        var out = {};
        var parts = String(q || '').replace(/^\?/, '').split('&');
        for (var i = 0; i < parts.length; i++) {
            if (parts[i] === '') continue;
            var eq = parts[i].indexOf('=');
            var k = (eq < 0) ? parts[i] : parts[i].slice(0, eq);
            var v = (eq < 0) ? '' : parts[i].slice(eq + 1);
            try { v = decodeURIComponent(v.replace(/\+/g, ' ')); } catch (e) { /* 保留原值 */ }
            out[k] = v;
        }
        return out;
    }

    /**
     * 把扫码文本解析成「本站签到地址」。
     * @param {string} raw 扫码得到的任意文本
     * @param {object} cfg { base: 本站 base（site_url('')）, signPath: 'student/sign_in.php', maxLen }
     * @return {object} { ok, url, sid, token, reason }  reason 为空表示成功
     *
     * 判定规则：
     *   1) 空 / 超长 / javascript:·data: 等协议 → 直接拒；
     *   2) 路径必须是 student/sign_in.php（接受绝对 URL、以 / 开头的路径、相对路径）；
     *   3) sid 必须是正整数，t 必须是 12~64 位十六进制（12 位=48bit 熵，真伪交给服务端 HMAC 判定）；
     *   4) 最终 URL **一律用本站 base 重新拼**，只带 sid 与 t，丢掉扫码内容里的其它参数。
     */
    function parseSignText(raw, cfg) {
        cfg = cfg || {};
        var base = String(cfg.base || './');
        if (base.slice(-1) !== '/') base += '/';
        var signPath = String(cfg.signPath || 'student/sign_in.php').replace(/^\/+/, '');
        var maxLen = cfg.maxLen || 2048;

        if (raw === null || raw === undefined) return bad('empty');
        var text = String(raw).replace(/^\s+|\s+$/g, '');
        if (text === '') return bad('empty');
        if (text.length > maxLen) return bad('toolong');
        // 本文件从不把扫码原文交给 location，这里再显式挡一层脚本类协议
        if (/^(javascript|data|vbscript|blob|file)\s*:/i.test(text)) return bad('scheme');

        var pq = pathQuery(text, base);
        if (!pq) return bad('badurl');

        var path = String(pq.p || '').replace(/\/{2,}/g, '/');
        var want = '/' + signPath;
        if (path !== want && !endsWith(path, want)) return bad('notsign');

        var params = queryParams(pq.q);
        var sidStr = String(params.sid === undefined ? '' : params.sid);
        if (!/^\d{1,9}$/.test(sidStr) || parseInt(sidStr, 10) <= 0) return bad('nosid');
        var token = String(params.t === undefined ? '' : params.t).toLowerCase();
        if (!/^[0-9a-f]{12,64}$/.test(token)) return bad('notoken');

        return {
            ok: true,
            // 用解析出的整数而不是原文，顺手把 sid=007 这类写法归一化
            url: base + signPath + '?sid=' + parseInt(sidStr, 10) + '&t=' + token,
            sid: parseInt(sidStr, 10),
            token: token,
            reason: ''
        };
    }

    /* ============================================================
       三、纯函数：像素 → 文本（图像处理 + 多档解码）
       ------------------------------------------------------------------
       ⚠️ 这一节的所有算法都先用 .workbuddy/tests/_scan_scene.js（真实相机链路
          模拟：传感器超采样 → 射影透视 → 光学模糊 → 光照不均 → 缩放 → 噪点）
          量化验证过，才进生产。基线与提升（57 组条件）：
            现上传 43/57(75%) → 新上传 46/57(81%)
            现取景 36/57(63%) → 新取景 46/57(81%)
          剩余失败全部是「二维码只占 90~180px 且模糊 2~3px/模块」的物理极限，
          软件救不了，只能靠提示让用户走近（见取景循环里的分级提示）。
       ============================================================ */

    /**
     * 解一次码。data 是 RGBA 像素（Uint8ClampedArray）。
     * 统一用 attemptBoth：jsQR 内部本来就会先生成「不反色」的二值图，
     * attemptBoth 只在失败时多扫一遍反色结果 —— 比先 dontInvert 再 attemptBoth
     * 少做两次整图灰度+二值化，而且**每一帧都覆盖反色**（原来只有每 3 帧才试一次）。
     * （本项目教练端二维码恒为深色模块+白底，反色趟平时是白跑，但手机深色模式、
     *   屏幕反光成像都可能反色，不能省。）
     */
    function decodeImageData(data, w, h, opts) {
        if (typeof global.jsQR !== 'function' || !data || !w || !h) return null;
        var res = null;
        try {
            res = global.jsQR(data, w, h, { inversionAttempts: (opts && opts.invert) || 'attemptBoth' });
        } catch (e) { return null; }
        return (res && res.data) ? String(res.data) : null;
    }

    /** box 平均缩放（缩小=面积平均，可压混叠/噪点；放大=邻值，够用）。
     *  ⚠️ 性能：原实现在**每个目标像素**里做 4 次 Math.floor + 除法，10.5M 目标像素时
     *     单次要 ~6 秒（手机约 40 秒），是全链路最大的瓶颈（比 jsQR 本身慢 20 倍）。
     *     改为「行/列边界预计算成表 + 内层指针步进」。
     *  ⚠️ 调用方还应避免「目标尺寸 ≈ 源尺寸」的无效缩放（见 ladderPass）。 */
    function boxResize(img, cw, ch) {
        cw = Math.max(1, Math.round(cw)); ch = Math.max(1, Math.round(ch));
        if (cw === img.w && ch === img.h) return img;
        var W = img.w, H = img.h, src = img.data;
        // ⚠️ 每个目标像素的源区间必须**各自独立**算出来。
        //    千万别用「共享边界数组 + 单调递增修正」——那样修正会**连锁推高**后续边界
        //    （放大时 ys[b+1]=ys[b]+1 又被下一轮当成基准），整张图退化成逐行取样，
        //    实测使「小图放大到 1280」的二维码完全解不出（stage0 全废）。
        var xs0 = new Int32Array(cw), xs1 = new Int32Array(cw);
        for (var i = 0; i < cw; i++) {
            var a0 = Math.floor(i * W / cw), a1 = Math.floor((i + 1) * W / cw);
            if (a1 <= a0) a1 = a0 + 1;
            xs0[i] = a0; xs1[i] = a1;
        }
        var ys0 = new Int32Array(ch), ys1 = new Int32Array(ch);
        for (var j = 0; j < ch; j++) {
            var b0 = Math.floor(j * H / ch), b1 = Math.floor((j + 1) * H / ch);
            if (b1 <= b0) b1 = b0 + 1;
            ys0[j] = b0; ys1[j] = b1;
        }
        var dst = new Uint8ClampedArray(cw * ch * 4);
        for (var y = 0; y < ch; y++) {
            var sy0 = ys0[y], sy1 = ys1[y];
            var rowOut = y * cw * 4;
            for (var x = 0; x < cw; x++) {
                var sx0 = xs0[x], sx1 = xs1[x];
                var r = 0, g = 0, bb = 0, n = 0;
                for (var sy = sy0; sy < sy1; sy++) {
                    var o = (sy * W + sx0) * 4;
                    for (var sx = sx0; sx < sx1; sx++) { r += src[o]; g += src[o + 1]; bb += src[o + 2]; n++; o += 4; }
                }
                var d = rowOut + x * 4;
                dst[d] = r / n; dst[d + 1] = g / n; dst[d + 2] = bb / n; dst[d + 3] = 255;
            }
        }
        return { data: dst, w: cw, h: ch };
    }

    /** 缩放到指定「长边」（可放大也可缩小） */
    function toLong(img, longSide) {
        var s = longSide / Math.max(img.w, img.h);
        if (Math.abs(s - 1) < 1e-6) return img;
        return boxResize(img, img.w * s, img.h * s);
    }

    /** 3×3 非锐化掩模：out = in + k*(in - boxBlur(in))。
     *  手抖/失焦的模糊只能靠它救 —— 单纯放大不改变「模糊÷模块」的比例，锐化才改变。 */
    function unsharp(img, k) {
        var W = img.w, H = img.h, src = img.data;
        // 先做一遍可分离 box 模糊（半径1，两趟 ≈ 三角核）
        var tmp = new Uint8ClampedArray(W * H * 4), bl = new Uint8ClampedArray(W * H * 4);
        for (var y = 0; y < H; y++) {
            for (var x = 0; x < W; x++) {
                var s = 0, c = 0;
                for (var t = -1; t <= 1; t++) { var xx = x + t; if (xx < 0 || xx >= W) continue; s += src[(y * W + xx) * 4]; c++; }
                var o1 = (y * W + x) * 4; tmp[o1] = s / c; tmp[o1 + 1] = s / c; tmp[o1 + 2] = s / c;
            }
        }
        for (var y2 = 0; y2 < H; y2++) {
            for (var x2 = 0; x2 < W; x2++) {
                var s2 = 0, c2 = 0;
                for (var t2 = -1; t2 <= 1; t2++) { var yy = y2 + t2; if (yy < 0 || yy >= H) continue; s2 += tmp[(yy * W + x2) * 4]; c2++; }
                var o2 = (y2 * W + x2) * 4; bl[o2] = s2 / c2; bl[o2 + 1] = s2 / c2; bl[o2 + 2] = s2 / c2;
            }
        }
        var out = new Uint8ClampedArray(W * H * 4);
        for (var i = 0; i < out.length; i += 4) {
            out[i] = src[i] + k * (src[i] - bl[i]);
            out[i + 1] = src[i + 1] + k * (src[i + 1] - bl[i + 1]);
            out[i + 2] = src[i + 2] + k * (src[i + 2] - bl[i + 2]);
            out[i + 3] = 255;
        }
        return { data: out, w: W, h: H };
    }

    /** 双向尺寸阶梯：1280（最常见，一步命中）→ 原图≤2800（大图里的小二维码）→ 720（box 平均压混叠/噪点）。
     *  ⚠️ 用「每档缩放后再锐化」而不是「先锐化整图再缩」：解码结果实测一致，
     *     但 12MP 照片的锐化耗时从 ~270ms 降到 ~50ms。 */
    var LADDER = [1280, 2800, 720];

    function ladderPass(img, useSharp) {
        var seen = {};
        for (var i = 0; i < LADDER.length; i++) {
            var cap = LADDER[i];
            // ⚠️ 目标与源相差不足 15% 就**不缩**：这种「几乎不缩」的重采样在 12MP 图上
            //    要 ~6 秒（手机 ~40s），却几乎不改变解码结果 —— 纯浪费。
            var cw = (cap >= img.w * 0.85) ? img.w : cap;
            if (seen[cw]) continue;               // 小图达不到的档位会重复，跳过
            seen[cw] = 1;
            var scaled = (cw === img.w) ? img : boxResize(img, cw, img.h * cw / img.w);
            // ⚠️ 锐化只在 ≤1700 长边上做：在 12MP 原图上锐化要数秒，收益不成比例。
            //    超过这个尺寸的档位在「不锐化」那一遍里已经试过了 —— 直接跳过，别再解一次。
            if (useSharp) {
                if (Math.max(scaled.w, scaled.h) > 1700) continue;
                scaled = unsharp(scaled, 0.7);
            }
            var t = decodeImageData(scaled.data, scaled.w, scaled.h);
            if (t) return t;
        }
        return null;
    }

    /* ------------------------------------------------ 上传图片：一次性完整管线
       实测（_scan_scene.js 57 组真实相机条件）：旧单尺度 43/57 → 本管线 46/57，
       且剩余 5 条失败全是「二维码只占 90~180px 且模糊 2~3px/模块」的物理极限。
       ⚠️ 曾验证过「九宫格数字变焦」：耗时 +6s（12MP）只多救 0~1 条，已删，别再加回来。 */
    function pipeUpload(base) {
        var t = ladderPass(base, false);
        if (t) return t;
        return ladderPass(base, true);
    }

    /** 取景画布的长边上限。见 tick()：分辨率是「二维码在画面里有多少像素」的第一决定因素，
     *  1920 能拿到摄像头给到的全部横向细节（1280 会把它砍掉 1/3）。 */
    var LIVE_MAX = 1920;

    /* ------------------------------------------------ 取景：**每帧只跑一个档位**，按失败帧数升级
       ⚠️ 三条硬约束（都是本项目真实翻过车的地方，别改回去）：
       ① **最高档必须等于 `pipeUpload` 本体** —— 否则就成了「取景另造一套弱计划」，
          它会系统性地比上传路径弱一档，而用户体感差的就是这一档（真实浏览器实测：
          同一张模糊取景帧，只缩到 1280 那一版解不出、pipeUpload 能解出）。
          于是「取景各档位的并集 ⊇ 上传路径」⇒ **取景永不弱于上传**。
       ② **`stage` 必须真的起作用**。曾经把它算出来却整段忽略、每帧无条件跑完整
          pipeUpload（4 次解码 + 2 次锐化）—— 真实 Chrome 实测每帧 125ms、只有 5fps
          （手机上 1~2fps），用户举着手机几秒就以为「根本不动」。现在一帧只跑一档，
          单帧成本有界，几秒内自然跑完全部手段。
       ③ **早期帧必须既便宜又强**。stage 0 直接按摄像头给的原生分辨率解一趟
          （画布长边见 tick，最高 1920）—— 这是最强的一枪，且只花一次解码。

       stage 0  原生分辨率解一趟（不做任何重采样）
       stage 1  + 锐化（唯一能降低「模糊÷模块」比值的手段）
       stage 2  高分屏缩到 720 压混叠/噪点；低分屏放大到 1280 稳住定位器
       stage ≥3 兜底＝`pipeUpload` 本体（含 ≤2800 长边档与低分辨率放大档） */
    function livePlan(img, stage) {
        if (stage === undefined || stage < 0) stage = 0;
        var long = Math.max(img.w, img.h);
        var t;

        if (stage === 0) {
            return decodeImageData(img.data, img.w, img.h);
        }
        if (stage === 1) {
            // 1920 上锐化要 ~80ms 且收益不成比例 → 先落到 ≤1280 再锐化
            var b = (long > 1280) ? toLong(img, 1280) : img;
            t = decodeImageData(unsharp(b, 0.7).data, b.w, b.h);
            return t;
        }
        if (stage === 2) {
            if (long < 1200) {
                // 放大不增加信息，但 jsQR 的定位器在像素太少的图上容易漏检，放大后二值化更稳
                var a = toLong(img, 1280);
                t = decodeImageData(a.data, a.w, a.h);
                if (t) return t;
                return decodeImageData(unsharp(a, 0.7).data, a.w, a.h);
            }
            // 缩小有时反而更好：box 平均能压掉混叠与噪点
            var s = toLong(img, 720);
            t = decodeImageData(s.data, s.w, s.h);
            if (t) return t;
            return decodeImageData(unsharp(s, 0.7).data, s.w, s.h);
        }
        return pipeUpload(img);
    }

    /** 取景每帧的入口（保留旧名字与 opts.stage，测试与页面都在用）。
     *  ⚠️ 缺省 stage 0 = 原生分辨率解一趟；**最高档（≥3）就是 `pipeUpload` 本体**，
     *     所以「取景所有档位的并集」不会弱于上传路径 —— 见 livePlan 的两条硬约束。 */
    function decodeFrame(data, w, h, opts) {
        opts = opts || {};
        var stage = opts.stage === undefined ? 0 : opts.stage;
        if (typeof global.jsQR !== 'function' || !data || !w || !h) return null;
        return livePlan({ data: data, w: w, h: h }, stage);
    }

    /** 上传图片兜底：把 <img> 画进 canvas 再走完整管线（异步回调，给 UI 留出「识别中」的绘制时间）
     *  ⚠️ 回调是 `cb(text, reason)`：reason ∈ '' | 'imgfail' | 'oom'。
     *     **必须区分「图里没有码」与「这张图根本没读进来」** —— 原来两种情况都回 null，
     *     页面一律提示「图片里没有识别到二维码」，而手机 12MP 原图 OOM / iPhone HEIC
     *     解不开时这句话是**假的**，用户会一直以为是拍得不够清楚。 */
    function scanImage(img, cb) {
        var w = img.naturalWidth || img.width, h = img.naturalHeight || img.height;
        if (!w || !h) { cb(null, 'imgfail'); return; }
        // ⚠️ 只有「确实过大」才缩放：任何一次缩放都会引入混叠，
        //    实测把 3024x4032 压到 3600 会把二维码压到解不出（模块 6px 的图案被重采样打乱）。
        //    而 pipeUpload 的第一档本来就会缩到 1280，这里再压一遍是**纯损失**。
        // ⚠️ 上限取 `LADDER[1]`(=2800) 而**不是** 4096：12MP 原图在 4096 画布上
        //    getImageData 要一次性分配 ~48MB 连续内存（外加画布本身的 48MB），
        //    部分安卓浏览器直接抛错 → 走 oom 分支，而用户看到的是「照片太大」，
        //    完全想不到是内存。2800 正好是 ladder 的最高档 —— 再大也永远不会被
        //    ladder 用到，纯属浪费内存。
        //    ⚠️ 改这个值必须复跑 `_scan_verify.js`：上传识别率与「零回退」都在守。
        var MAX = 2800;
        var scale = Math.max(w, h) > MAX ? MAX / Math.max(w, h) : 1;
        if (scale >= 0.98) scale = 1;                 // 差别不足 2% 就别缩，宁可不缩
        var base = null;
        try {
            var cv = global.document.createElement('canvas');
            cv.width = Math.max(1, Math.round(w * scale));
            cv.height = Math.max(1, Math.round(h * scale));
            var cx = cv.getContext('2d', { willReadFrequently: true });
            if (!cx) { cb(null, 'oom'); return; }
            cx.fillStyle = '#ffffff';
            cx.fillRect(0, 0, cv.width, cv.height);
            cx.imageSmoothingEnabled = true;
            try { cx.imageSmoothingQuality = 'high'; } catch (e) { /* 老浏览器没有这个属性 */ }
            cx.drawImage(img, 0, 0, cv.width, cv.height);
            base = { data: cx.getImageData(0, 0, cv.width, cv.height).data, w: cv.width, h: cv.height };
        } catch (e) { cb(null, 'oom'); return; }      // 手机上几乎都是内存不足（画布/取像素失败）
        // 让浏览器先把「识别中…」画出来再开始重活
        global.setTimeout(function () { cb(pipeUpload(base)); }, 20);
    }

    /* ============================================================
       四、环境自检与摄像头
       ============================================================ */

    function isSecure() {
        if (typeof global.isSecureContext === 'boolean') return global.isSecureContext;
        var h = global.location ? String(global.location.hostname) : '';
        return (global.location && global.location.protocol === 'https:') ||
               h === 'localhost' || h === '127.0.0.1' || h === '::1';
    }

    function hasDetector() {
        return typeof global.BarcodeDetector === 'function' || typeof global.BarcodeDetector === 'object';
    }

    /** 环境自检：能不能扫码，为什么不能 */
    function supported() {
        var decoder = (typeof global.jsQR === 'function');
        var secure  = isSecure();
        var hasApi  = !!(global.navigator && global.navigator.mediaDevices &&
                         global.navigator.mediaDevices.getUserMedia);
        var reason = '';
        if (!secure)                 reason = 'insecure';
        else if (!hasApi)            reason = 'unsupported';
        else if (!decoder && !hasDetector()) reason = 'nodecoder';
        return { camera: reason === '', secure: secure, decoder: decoder, reason: reason };
    }

    var st = {
        stream: null, video: null, raf: null, canvas: null, ctx: null,
        detector: null, detectorOk: null,
        running: false, pending: false, busy: false, lastTs: 0, frames: 0,
        onText: null, onState: null, parse: null,
        lastReject: '', lastRejectTs: 0, autoResume: false, visibilityBound: false,
        anyDecode: false, startedAt: 0, lastCost: 0, lastReason: '', lastStage: 0,
        track: null, torchOk: null, torchOn: false
    };

    /** 原生识别器的单帧超时（ms）。超过即视为「不可用」，永久退回 jsQR —— 见 tick()。 */
    var DETECT_MS = 900;

    function emit(kind, reason) {
        if (typeof st.onState === 'function') {
            try { st.onState(kind, reason || '', reasonText(reason)); } catch (e) { /* 提示失败不影响取景 */ }
        }
    }

    function reasonText(reason) { return TEXTS[reason] || ''; }

    /** 错误对象 → 文案键 */
    function errReason(e) {
        var n = (e && e.name) ? String(e.name) : '';
        if (n === 'NotAllowedError' || n === 'SecurityError' || n === 'PermissionDeniedError') return 'denied';
        if (n === 'NotReadableError' || n === 'TrackStartError' || n === 'AbortError') return 'busy';
        return 'nocam';
    }

    function bindVisibility() {
        if (st.visibilityBound || !global.document || !global.document.addEventListener) return;
        st.visibilityBound = true;
        global.document.addEventListener('visibilitychange', function () {
            if (global.document.hidden) {
                // 切走就释放摄像头（隐私 + 省电），切回来再自动继续
                if (st.running) { st.autoResume = true; stop(); emit('set', 'paused'); }
            } else if (st.autoResume) {
                st.autoResume = false;
                start({});
            }
        });
    }

    /** 连续自动对焦 —— 识别率的**治本**手段，不是锦上添花。
     *  近距离拍教练屏幕时，若摄像头把焦点锁在无穷远，整幅会发虚；
     *  而实验（`_probe_blur.js`）证明：一旦「模糊 ÷ 模块」≥ 0.4，
     *  锐化 / 缩放 / 提分辨率**全都救不回来**（重模糊 17 组里 16 组全灭）。
     *  所以唯一能降低这个比值的，就是在采集端让它对上焦。
     *  ⚠️ 这是增强项：任何一步失败都静默忽略，绝不影响扫码本身。 */
    function applyFocus(stream) {
        try {
            var tracks = (stream && stream.getVideoTracks) ? stream.getVideoTracks() : null;
            if (!tracks || !tracks.length) return;
            var tr = tracks[0];
            if (!tr || typeof tr.applyConstraints !== 'function') return;
            // 只试 continuous：macro 会让远景反而对不上，得不偿失
            var p = null;
            try { p = tr.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }); } catch (e) { return; }
            if (p && typeof p['catch'] === 'function') p['catch'](function () { /* 设备不支持，忽略 */ });
        } catch (e) { /* 忽略 */ }
    }

    /** 补光是否可用（设备 + 浏览器都支持才为真）。页面据此决定要不要显示按钮。 */
    function torchAvailable() { return st.torchOk === true; }

    /** 当前补光是否已开 */
    function torchOn() { return st.torchOn === true; }

    /** 开关补光。回调 `cb(ok)`：**失败时页面必须把按钮收起来** ——
     *  让用户反复点一个没用的按钮，比没有这个按钮更糟。 */
    function setTorch(on, cb) {
        var trk = st.track;
        on = !!on;
        if (!trk || typeof trk.applyConstraints !== 'function') { if (cb) cb(false); return; }
        var fin = function (ok) { if (ok) st.torchOn = on; if (cb) cb(!!ok); };
        var p = null;
        try { p = trk.applyConstraints({ advanced: [{ torch: on }] }); }
        catch (e) { fin(false); return; }
        if (p && typeof p.then === 'function') {
            p.then(function () { fin(true); }, function () { fin(false); });
        } else { fin(true); }
    }

    /** 点击取景区触发「单次对焦」——连续对焦(continuous)锁远时，点一下能重新对到近处屏幕。
     *  任何一步失败都静默忽略，绝不影响扫码本身。 */
    function focusOnTap() {
        var trk = st.track;
        if (!trk || typeof trk.applyConstraints !== 'function') return;
        var done = function () {
            try { var p = trk.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }); if (p && p['catch']) p['catch'](function () {}); } catch (e) {}
        };
        try {
            // 先切 manual 打断当前连续对焦，再切回 auto 触发一次重新对焦
            var p = trk.applyConstraints({ advanced: [{ focusMode: 'manual' }] });
            var go = function () {
                var p2 = trk.applyConstraints({ advanced: [{ focusMode: 'auto' }] });
                if (p2 && typeof p2.then === 'function') p2.then(done, done); else done();
            };
            if (p && typeof p.then === 'function') p.then(go, go); else go();
        } catch (e) { /* 设备不支持，忽略 */ }
    }

    function attach(stream) {
        st.pending = false;
        st.stream = stream;
        applyFocus(stream);
        // 点击取景区重新对焦（只绑一次，重复 attach 不会叠加）
        var vForTap = st.video;
        if (vForTap && !st.tapBound) {
            st.tapBound = true;
            vForTap.addEventListener('click', focusOnTap);
            vForTap.addEventListener('touchend', function (e) { focusOnTap(); }, { passive: true });
        }
        // 补光（后置闪光灯）：晚上/体育馆光线暗时，噪点与反光是识别率的主要杀手。
        // ⚠️ **只有设备真的支持**（getCapabilities().torch === true）才让页面把按钮露出来 ——
        //    否则用户会反复点一个永远没反应的按钮，又多一条「这功能是坏的」投诉。
        //    必须在 emit('set','scanning') 之前算好，页面才能在同一拍读 torchAvailable()。
        st.track = null;
        st.torchOk = false;
        st.torchOn = false;
        try {
            var trk = (stream && stream.getVideoTracks) ? stream.getVideoTracks()[0] : null;
            st.track = trk || null;
            if (trk && typeof trk.getCapabilities === 'function') {
                var caps = trk.getCapabilities();
                st.torchOk = !!(caps && caps.torch === true);
            }
        } catch (e) { st.track = null; st.torchOk = false; }
        var v = st.video;
        if (!v) { stop(); return; }
        v.setAttribute('playsinline', 'playsinline');
        v.setAttribute('muted', 'muted');
        v.muted = true;
        try { v.srcObject = stream; } catch (e) { v.srcObject = stream; }
        var p = null;
        try { p = v.play(); } catch (e) { /* 某些浏览器返回 void */ }
        if (p && typeof p['catch'] === 'function') p['catch'](function () {});
        st.running = true;
        st.frames = 0;
        st.lastTs = 0;
        st.anyDecode = false;
        st.startedAt = Date.now();
        emit('set', 'scanning');
        st.raf = global.requestAnimationFrame(tick);
    }

    /** 取景循环：约每 180ms 取一帧；解码计划按「连续失败帧数」逐级升级（见 livePlan） */
    function tick(ts) {
        if (!st.running) return;
        st.raf = global.requestAnimationFrame(tick);
        if (st.busy) return;
        if (ts - st.lastTs < 180) return;
        st.lastTs = ts;

        var v = st.video;
        if (!v || !v.videoWidth) return;
        // ⚠️ 长边上限 1920（原 720 → 1280 → 1920）：识别率的第一决定因素是
        //    「二维码在画面里有多少像素」。教练屏幕上的二维码只有几百像素，
        //    每一次降采样都在直接吃掉它。摄像头给多少就取多少（超过 1920 才缩）。
        var cw = Math.min(v.videoWidth, LIVE_MAX);
        var ch = Math.max(1, Math.round(v.videoHeight * cw / v.videoWidth));
        if (!st.canvas) {
            st.canvas = global.document.createElement('canvas');
            st.ctx = st.canvas.getContext('2d', { willReadFrequently: true });
        }
        if (!st.ctx) return;
        if (st.canvas.width !== cw || st.canvas.height !== ch) {
            st.canvas.width = cw;
            st.canvas.height = ch;
        }
        try { st.ctx.drawImage(v, 0, 0, cw, ch); } catch (e) { return; }
        st.frames++;

        // 迟迟没认出来 → 分级提示（原来 50/120 帧≈9s/21s 才提示，用户早就放弃了）
        if (!st.anyDecode) {
            if (st.frames === 6)  emit('hint', 'hintfar');      // ≈1.1s
            if (st.frames === 24) emit('hint', 'hinttry');      // ≈4.3s
            // ≈5.4s 还没认出来 → 主动把人指到「拍照识别」（系统相机能对焦、能凑近，
            // 绕开取景的模糊硬墙）。前两次提示只是让用户「再试」，用户会一直死磕摄像头。
            if (st.frames === 30) emit('hint', 'hintswitch');
        }

        // 每 2 帧升一档（≈0.4s）：几秒内自然跑完 stage 0→3 的全部手段。
        // ⚠️ 一帧只跑一档 —— 别改成「每帧跑完所有档」（那会让单帧成本涨到数百毫秒，见 livePlan）。
        var stage = Math.min(Math.floor((st.frames - 1) / 2), 3);
        st.lastStage = stage;
        var runJsqr = function () {
            st.busy = true;
            global.setTimeout(function () {
                var img = null;
                try { img = st.ctx.getImageData(0, 0, cw, ch); } catch (e) { st.busy = false; return; }
                var t0 = Date.now();
                var t = livePlan({ data: img.data, w: cw, h: ch }, stage);
                st.lastCost = Date.now() - t0;      // 供 stats() 暴露：单帧解码耗时是「扫不出」的关键指标
                st.busy = false;
                deliver(t);
            }, 0);
        };

        var d = detector();
        if (d) {
            // 原生识别先试（更快）；⚠️ 它认不出来时**同一帧再用 jsQR 跑一遍**——
            // 部分设备的 BarcodeDetector 是「空转」的（永远返回空数组），绝不能押注在它身上。
            // ⚠️⚠️ 更要命的是**永不 settle**：没有下面这个看门狗，st.busy 会永远停在 true，
            //    tick() 每帧都在最上面 `if (st.busy) return;` 直接返回 —— 取景彻底瘫痪，
            //    而且**不报任何错**，表现就是「扫一扫根本识别不出来」。所以必须限时。
            st.busy = true;
            var settled = false;
            var giveUp = function (killDetector) {
                if (settled) return;
                settled = true;
                if (killDetector) st.detectorOk = false;   // 超时/出错 → 永久退回 jsQR
                st.busy = false;
                runJsqr();
            };
            var wd = global.setTimeout(function () { giveUp(true); }, DETECT_MS);
            d.detect(st.canvas).then(function (codes) {
                if (settled) return;
                if (global.clearTimeout) global.clearTimeout(wd);
                if (codes && codes.length && codes[0] && codes[0].rawValue) {
                    settled = true;
                    st.busy = false;
                    deliver(String(codes[0].rawValue));
                    return;
                }
                giveUp(false);                              // 空数组：先不废掉它，只是这一帧交给 jsQR
            })['catch'](function () {
                if (global.clearTimeout) global.clearTimeout(wd);
                giveUp(true);
            });
            return;
        }
        runJsqr();
    }

    /** 懒加载原生解码器；一旦不可用就记下来 */
    function detector() {
        if (st.detectorOk === null) {
            st.detectorOk = false;
            if (hasDetector()) {
                try {
                    st.detector = new global.BarcodeDetector({ formats: ['qr_code'] });
                    st.detectorOk = !!(st.detector && typeof st.detector.detect === 'function');
                } catch (e) { st.detectorOk = false; }
            }
        }
        return st.detectorOk ? st.detector : null;
    }

    /** 现场诊断：把「取景分辨率 / 已试帧数 / 单帧解码耗时」暴露给页面。
     *  这几个数字是「扫不出来」时唯一能区分**画面太小 / 太糊 / 太慢 / 分辨率被砍**的依据 ——
     *  没有它就只能靠猜（本项目已经因为"猜"翻过两次车）。只读，不改任何状态。 */
    function stats() {
        var v = st.video;
        var secs = st.startedAt ? Math.max(0.001, (Date.now() - st.startedAt) / 1000) : 0;
        return {
            video: (v && v.videoWidth) ? (v.videoWidth + 'x' + v.videoHeight) : '',
            canvas: st.canvas ? (st.canvas.width + 'x' + st.canvas.height) : '',
            frames: st.frames,
            fps: secs ? Math.round(st.frames / secs) : 0,
            cost: st.lastCost,
            stage: st.lastStage,
            native: st.detectorOk === true,
            reject: st.lastReason
        };
    }

    /** 解出文本后的统一下发口：能签就跳，不是签到码就提示一次 */
    function deliver(text) {
        if (!text) return;
        st.anyDecode = true;
        var parsed = (typeof st.parse === 'function') ? st.parse(text) : { ok: true, url: String(text), reason: '' };
        if (parsed && parsed.ok) {
            emit('set', 'found');
            stop();
            if (typeof st.onText === 'function') st.onText(parsed);
            return;
        }
        var now = Date.now();
        var reason = (parsed && parsed.reason) || 'notsign';
        st.lastReason = reason;                      // 供 stats() 暴露：区分「认不出码」与「认出来但内容不对」
        // 同一条内容 3 秒内只提示一次，避免连续取景刷屏
        if (text !== st.lastReject || now - st.lastRejectTs > 3000) {
            st.lastReject = text;
            st.lastRejectTs = now;
            emit('reject', reason);
        }
    }

    function start(opts) {
        opts = opts || {};
        if (opts.video) st.video = opts.video;
        if (opts.onText) st.onText = opts.onText;
        if (opts.onState) st.onState = opts.onState;
        if (opts.parse) st.parse = opts.parse;
        if (opts.base || opts.signPath) {
            var cfg = { base: opts.base, signPath: opts.signPath };
            st.parse = function (t) { return parseSignText(t, cfg); };
        }
        // pending 挡连点：getUserMedia 是异步的，只靠 running 会在等待期间重复开流
        if (st.running || st.pending) return;

        var sup = supported();
        if (!sup.camera) { emit('reject', sup.reason); return; }
        bindVisibility();
        st.pending = true;
        emit('set', 'starting');

        var strict = { audio: false, video: { facingMode: { ideal: 'environment' },
                                              width: { ideal: 1920 }, height: { ideal: 1080 },
                                              // advanced 是 best-effort：设备不支持也不报错，故与 applyFocus() 双保险
                                              advanced: [{ focusMode: 'continuous' }] } };
        // 要更高的分辨率：识别率的第一决定因素是「二维码在画面里有多少像素」。
        // 设备给不了 1080p 会自动落到它能给的最大值；再不行还有下面的宽松兜底。
        open(strict, true);
    }

    /** 先按「后置摄像头 + 高清」试，失败再退回最宽松约束（老设备/单摄像头） */
    function open(constraints, allowFallback) {
        var p = global.navigator.mediaDevices.getUserMedia(constraints);
        p.then(function (stream) { attach(stream); })['catch'](function (e) {
            var n = (e && e.name) ? String(e.name) : '';
            var retryable = (n === 'OverconstrainedError' || n === 'NotFoundError' ||
                             n === 'DevicesNotFoundError' || n === 'TypeError');
            if (allowFallback && retryable) { open({ video: true, audio: false }, false); return; }
            st.pending = false;
            emit('reject', errReason(e));
        });
    }

    function stop() {
        if (st.raf) { global.cancelAnimationFrame(st.raf); st.raf = null; }
        st.running = false;
        st.pending = false;
        st.busy = false;
        st.track = null;            // 轨道随流一起释放；下次开流要重新探测是否支持补光
        st.torchOn = false;
        st.torchOk = null;
        if (st.stream) {
            try {
                var tracks = st.stream.getTracks();
                for (var i = 0; i < tracks.length; i++) tracks[i].stop();
            } catch (e) { /* 已释放 */ }
            st.stream = null;
        }
        if (st.video) { try { st.video.srcObject = null; } catch (e) { /* 忽略 */ } }
    }

    /* ⚠️ 此处曾有第二个 `scanImage` 定义（把图压到 1280 长边 + 单趟解码）。
       JS 里后声明的函数**覆盖**先声明的，于是上部那份「压 3600 + pipeUpload 全管线」
       的新实现从未生效 —— 这就是「上传二维码图片识别率极低」的真正原因。
       ⚠️ `scanImage` 全文件只能定义一次，`scan_e2e` 有重名静态扫描守卫。 */

    global.qrScan = {
        TEXTS: TEXTS,
        supported: supported,
        parseSignText: parseSignText,
        decodeImageData: decodeImageData,
        decodeFrame: decodeFrame,
        boxResize: boxResize,
        toLong: toLong,
        unsharp: unsharp,
        ladderPass: ladderPass,
        pipeUpload: pipeUpload,
        livePlan: livePlan,
        scanImage: scanImage,
        reasonText: reasonText,
        stats: stats,
        torchAvailable: torchAvailable,
        torchOn: torchOn,
        setTorch: setTorch,
        start: start,
        stop: stop,
        running: function () { return st.running; }
    };
})(window);
