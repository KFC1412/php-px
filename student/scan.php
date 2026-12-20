<?php
// 学员扫一扫签到页 —— 摄像头取景 / 拍照识别 / 签到码输入 三条签到链路
// ------------------------------------------------------------------
// 扫码链路：static/js/scan.js（本地 jsQR 解码，全离线）
//   ① 摄像头实时取景 → 识别到签到二维码 → 自动跳转 sign_in.php?sid=&t=
//   ② 拍照/上传二维码图片 → 本地解码 → 跳转签到
//   ③ 手动输入签到码 → POST 到 sign_in.php 完成签到
// 任何一条链路失败，其余链路仍可用（摄像头不可用 → 用拍照；拍照失败 → 用签到码）。
// ⚠️ 另有一条「一键签到」（sign_in.php?sid=&d=，点一下即完成）：**必须由教练按每节课
//    显式开启**（schedule.direct_sign），默认关闭 —— 否则二维码与签到码就失去意义。
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/attendance.php';
require_student_login();
$stu   = current_student();
$stuId = (int)$stu['id'];
$pdo   = db();

$today    = date('Y-m-d H:i:s');
$weekEnd  = date('Y-m-d 23:59:59', strtotime('+7 days'));
// 归属过滤必须双条件：单值列 student_id + CSV 多值列 student_ids（与 my_schedule/index 一致）
// 另外排除「已经签到过」的课：否则学员签完再回到本页，还会看到「我要签到」，
// 以为没签上（学员端自助签到 + 教练点名都要算已签到）。
$upcoming = $pdo->prepare("SELECT s.id, s.start_time, s.end_time, c.name AS course_name, ct.name AS court_name, s.sign_mode, s.direct_sign
    FROM schedule s
    LEFT JOIN course c  ON s.course_id  = c.id
    LEFT JOIN court  ct ON s.court_id  = ct.id
    WHERE (s.student_id=? OR (',' || s.student_ids || ',') LIKE ?)
      AND s.status=0 AND s.start_time>=? AND s.start_time<=?
      AND NOT EXISTS (SELECT 1 FROM attendance a WHERE a.schedule_id=s.id AND a.student_id=?)
    ORDER BY s.start_time ASC");
$upcoming->execute([$stuId, '%,' . $stuId . ',%', date('Y-m-d 00:00:00'), $weekEnd, $stuId]);
$signable = $upcoming->fetchAll();

// 可签到课程的签到码表单提交目标统一走 sign_in.php（POST + CSRF + PRG）
$pageTitle = '扫一扫签到';
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>扫一扫签到</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('student/my_schedule.php') ?>">我的课表</a>
        <a href="<?= site_url('student/sign_in.php') ?>">签到说明</a>
        <a href="<?= site_url('student/index.php') ?>">中心首页</a>
    </div>

    <!-- ============ 0. 环境告警（摄像头不可用时必须显眼） ============
         ⚠️ 这是六轮「手机端一直识别不到二维码」的真凶所在：手机用 http:// 打开本站时，
            isSecureContext=false，浏览器**硬性禁止**网页调摄像头（getUserMedia 根本不存在），
            「开始扫码」按钮被禁用 → 用户点了没反应、也没人告诉他为什么。
            以前只在下面那行灰字里说一句，等于没说。见 browser_e2e「6. 非安全上下文」。 -->
    <div id="envWarn" class="scan-warn" style="display:none;">
        <b id="envWarnTitle">当前浏览器无法调用摄像头</b>
        <div id="envWarnText" style="margin-top:4px;"></div>
        <div id="envWarnFix" style="margin-top:6px;display:none;">
            若要让「扫一扫」也能用，必须用 <b>https://</b> 打开本站 —— 手机经
            <code>192.168.x.x</code> 这类「非 https」地址访问时，浏览器一律禁止网页调摄像头，
            这是浏览器的安全策略，与本站无关。
            现在请用下面的 <b>「拍照识别」</b> 或 <b>「从相册选图」</b> 识别教练屏幕上的二维码；
            若「当前可签到课程」里给了入口，也可以直接用它完成签到。
        </div>
    </div>

    <!-- ============ 1. 摄像头取景扫码 ============ -->
    <div class="scan-cam" style="text-align:center;margin:12px 0;">
        <div id="scanStage" style="position:relative;max-width:320px;margin:0 auto;background:#000;border-radius:6px;overflow:hidden;">
            <video id="camVideo" playsinline muted style="width:100%;display:block;background:#000;"></video>
            <!-- 取景框遮罩 -->
            <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:220px;height:220px;border:2px solid #4caf50;border-radius:8px;pointer-events:none;box-shadow:0 0 0 9999px rgba(0,0,0,0.45);"></div>
            <!-- 对齐引导：先对准再扫，取景框内提示 -->
            <div id="scanAlignTip" style="position:absolute;left:50%;bottom:8px;transform:translateX(-50%);color:#fff;font-size:12px;text-shadow:0 1px 3px #000;pointer-events:none;white-space:nowrap;">把二维码放进绿框 · 点屏幕可对焦</div>
        </div>
        <div id="scanStatus" style="margin-top:8px;min-height:22px;color:#555;font-size:14px;">点击下方「开始扫码」启动摄像头</div>
        <div class="btnbar" style="margin-top:10px;">
            <button type="button" id="btnStart" class="small">开始扫码</button>
            <button type="button" id="btnTorch" class="small gray" style="display:none;">打开补光</button>
            <button type="button" id="btnStop" class="small gray" style="display:none;">停止</button>
        </div>
        <!-- 现场诊断（帧率/分辨率/档位，帮助排查扫不出的原因） -->
        <div id="scanStats" style="color:#999;font-size:12px;margin-top:6px;"></div>
    </div>

    <!-- ============ 2. 当前可签到课程（按教练的设定给出入口） ============
         ⚠️ 免扫码直签**不是默认能力**：只有教练在点名台（或管理员在排课页）把本节课设为允许
            （schedule.direct_sign=1）才会出现可点入口 —— 否则学员点一下就能签到，
            教练出示的二维码与签到码就都没有意义了。
         ⚠️ 本注释里**不要**写出按钮文案（如「一键直签」的具体字样）：HTML 注释会随页面
            一起发给浏览器，测试若用字符串判断「按钮是否存在」就会永远为真（鉴别力归零）。
         三种形态由 lib/attendance.php:att_enter_kind() 统一判定，服务端每次签到再校验一次。 -->
    <?php if ($signable): $modeLabels = att_mode_options(); ?>
    <div class="scan-alt" style="margin-top:10px;">
        <b>当前可签到课程</b>（按「操作」列的提示完成签到）
        <div class="table-wrap" style="margin-top:8px;">
            <table class="grid">
                <tr><th>课程</th><th>上课时间</th><th>场地</th><th>签到方式</th><th>操作</th></tr>
                <?php foreach ($signable as $sc): $kind = att_enter_kind($sc); ?>
                <tr>
                    <td><?= xclean($sc['course_name']) ?></td>
                    <td><?= xclean($sc['start_time']) ?></td>
                    <td><?= xclean($sc['court_name']) ?></td>
                    <td><?= xclean($modeLabels[(int)$sc['sign_mode']] ?? '') ?>
                        <?php if (att_direct_allows($sc)): ?><span class="badge orange">一键签到</span><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($kind === 'scan'): ?>
                            <!-- 只能扫码时给的是**按钮**（滚到取景区并启动取景），不是跳转链接 -->
                            <button type="button" class="btn small gray js-go-scan"><?= xclean(att_enter_label($sc)) ?></button>
                        <?php else: ?>
                            <a class="btn small" href="<?= xclean(att_enter_url($sc)) ?>"><?= xclean(att_enter_label($sc)) ?></a>
                        <?php endif; ?>
                        <div class="scan-hint"><?= xclean(att_enter_hint($sc)) ?></div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- ============ 3. 拍照/上传二维码图片识别 ============ -->
    <div class="scan-alt" id="photoAlt" style="border-top:1px dashed #eee;padding-top:12px;margin-top:8px;">
        <div style="color:#666;font-size:13px;margin-bottom:8px;">
            <b>扫不出来？</b>对准教练屏幕上的二维码，拍一张清晰的照片（别反光、离近一点）。
            <br>
            <span style="color:#999;">
                若二维码是别人发给你的（截图/照片）：iPhone 请先「截屏」再点「从相册选图」——
                微信里直接保存的 HEIC 原图浏览器打不开，会显示「这张照片打不开」。
            </span>
        </div>
        <div class="btnbar">
            <label for="fileCam" class="btn" style="cursor:pointer;">拍照识别</label>
            <label for="filePick" class="btn small gray" style="cursor:pointer;">从相册选图</label>
        </div>
        <!-- capture="environment" 在移动端直接调起后置摄像头；accept 限定图片类型 -->
        <input type="file" id="fileCam"  accept="image/*" capture="environment" class="vh-file">
        <input type="file" id="filePick" accept="image/*" class="vh-file">
        <div id="imgStatus" style="margin-top:8px;min-height:20px;color:#555;font-size:13px;"></div>
    </div>

    <!-- ============ 3. 手动输入签到码（终极兜底） ============ -->
    <details style="margin-top:14px;border:1px solid #eee;border-radius:6px;padding:8px 12px;">
        <summary style="cursor:pointer;color:#1565c0;font-size:14px;">还是不行？输入签到码签到</summary>
        <div style="margin-top:10px;">
            <?php if (!$signable): ?>
                <div style="color:#999;font-size:13px;">未来 7 天内暂无待上课程，无需签到。</div>
            <?php else: ?>
                <div style="color:#666;font-size:13px;margin-bottom:8px;">
                    选择本节课，输入教练在点名台出示的 <?= (int)ATT_CODE_LEN ?> 位签到码：
                </div>
                <?php foreach ($signable as $sc): ?>
                    <form method="post" action="<?= site_url('student/sign_in.php?sid=' . (int)$sc['id']) ?>" style="border:1px solid #eee;border-radius:6px;padding:8px;margin-bottom:8px;">
                        <?= csrf_field() ?>
                        <div style="font-weight:bold;font-size:13px;"><?= xclean($sc['course_name']) ?></div>
                        <div style="color:#999;font-size:12px;margin-bottom:6px;"><?= xclean($sc['start_time']) ?> · <?= xclean($sc['court_name']) ?></div>
                        <div style="display:flex;gap:6px;">
                            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="<?= (int)ATT_CODE_LEN + 2 ?>" placeholder="<?= (int)ATT_CODE_LEN ?> 位签到码" style="flex:1;width:auto;">
                            <button type="submit" class="small">签到</button>
                        </div>
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </details>

    <div class="stat-foot" style="margin-top:12px;">
        提示：扫码和拍照识别均在手机本地完成，不会上传任何图像；签到码由教练在点名台实时出示，每节课不同。
    </div>
</div>

<!-- 扫码库（本地，无 CDN） -->
<script src="<?= site_url('static/js/jsQR.js') ?>"></script>
<script src="<?= site_url('static/js/scan.js') ?>"></script>
<script>
(function () {
    'use strict';

    var base      = '<?= site_url('') ?>';
    var signPath  = 'student/sign_in.php';
    var elVideo   = document.getElementById('camVideo');
    var elStatus  = document.getElementById('scanStatus');
    var elStats   = document.getElementById('scanStats');
    var elImgStat = document.getElementById('imgStatus');
    var btnStart  = document.getElementById('btnStart');
    var btnStop   = document.getElementById('btnStop');
    var btnTorch  = document.getElementById('btnTorch');

    function setStatus(text, cls) {
        elStatus.textContent = text;
        elStatus.className = cls || '';
    }
    function setImg(text, cls) {
        elImgStat.textContent = text;
        elImgStat.className = cls || '';
    }

    // ---- 诊断上报（P2）：一次取景会话只报一条，失败静默，绝不传二维码原文/令牌 ----
    var reportUrl = '<?= site_url('scan_report.php') ?>';
    var reported  = false;
    function reportScan(result, reason) {
        if (reported) return;
        reported = true;
        try {
            var s = qrScan.stats();
            var params = new URLSearchParams({
                result: result, reason: reason || '', video_size: s.video || s.canvas || '',
                frames: s.frames || 0, fps: s.fps || 0, cost_ms: s.cost || 0, native: s.native ? 1 : 0
            });
            var body = params.toString();
            if (navigator.sendBeacon) {
                navigator.sendBeacon(reportUrl, new Blob([body], { type: 'application/x-www-form-urlencoded' }));
            } else {
                fetch(reportUrl, { method: 'POST', body: body, headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, keepalive: true })
                    .catch(function () {});
            }
        } catch (e) { /* 上报失败绝不影响扫码 */ }
    }

    // ---- 环境自检：把「为什么扫不了」摆在最显眼处，并保住一条真能用的通路 ----
    var elWarn  = document.getElementById('envWarn');
    var elStage = document.getElementById('scanStage');
    var sup = qrScan.supported();

    /** 常驻环境指纹：用户报障只要读这一行就能定位，不必再靠猜 */
    function envLine() {
        return '环境 ' + location.origin +
               ' · 安全上下文 ' + (sup.secure ? '是' : '否') +
               ' · 摄像头 ' + (sup.camera ? '可用' : '不可用（' + (qrScan.reasonText(sup.reason) || sup.reason) + '）');
    }
    elStats.textContent = envLine();

    if (!sup.camera) {
        setStatus(qrScan.reasonText(sup.reason) || '当前环境不支持摄像头扫码', 'err');
        btnStart.disabled = true;
        // 摄像头用不了就收起黑色取景区（别让用户对着黑框发呆），把原因摆到卡片最上面
        elStage.style.display = 'none';
        document.getElementById('envWarnText').textContent =
            qrScan.reasonText(sup.reason) || '当前环境不支持摄像头扫码';
        if (sup.reason === 'insecure') {
            // 只有「不是 HTTPS」是用户自己能解决的，给出明确办法
            document.getElementById('envWarnFix').style.display = 'block';
        }
        elWarn.style.display = 'block';
    }

    // 「当前可签到课程」里的「去扫码」按钮：
    // ⚠️ 摄像头不可用时**隐藏它**（顶部 envWarn 已经说明原因并指了别的路）。
    //    留一个点不动的按钮，比没有这个按钮更糟 —— 用户只会认为「这个功能是坏的」。
    var goBtns = document.querySelectorAll('.js-go-scan');
    for (var gi = 0; gi < goBtns.length; gi++) {
        if (!sup.camera) { goBtns[gi].style.display = 'none'; continue; }
        goBtns[gi].addEventListener('click', function () {
            elStage.scrollIntoView({ block: 'center' });
            if (!qrScan.running()) btnStart.click();
        });
    }

    btnStart.addEventListener('click', function () {
        setStatus(qrScan.TEXTS.starting);
        qrScan.start({
            video: elVideo,
            base: base,
            signPath: signPath,
            onState: function (kind, reason, text) {
                if (kind === 'set')      setStatus(text);
                else if (kind === 'hint') {
                    setStatus(text, 'warn');
                    // 取景 5 秒仍认不出来 → 把「拍照识别」那块闪两下。
                    // 前两次提示只是让用户「再试」，用户会一直死磕摄像头（系统相机能对焦、能凑近，
                    // 绕开取景的模糊硬墙，是没 HTTPS 时更可靠的通路）。
                    if (reason === 'hintswitch') {
                        var blk = document.getElementById('photoAlt');
                        if (blk) {
                            blk.classList.add('scan-flash');
                            setTimeout(function () { blk.classList.remove('scan-flash'); }, 2400);
                        }
                    }
                }
                else if (kind === 'reject') setStatus(text, 'err');
            },
            onText: function (parsed) {
                setStatus(qrScan.TEXTS.found, 'ok');
                reportScan('success', '');   // 诊断：本次扫码成功
                // 只跳转 parseSignText 产出的地址（已校验路径+sid+t，用本站 base 重拼）
                window.location.href = parsed.url;
            }
        });
        btnStart.style.display = 'none';
        btnStop.style.display  = 'inline-block';
        // 定时刷新诊断信息
        statsTimer = setInterval(function () {
            var s = qrScan.stats();
            if (s.frames > 0) {
                // ⚠️ 单帧解码耗时（cost）必须显示：用户报障截一张图就能区分
                //    「画面太小」（canvas 分辨率低）/「解码太慢」（cost 高，手机 1~2fps）/「码认出来了但内容不对」（reject 非空）。
                elStats.textContent = '画面 ' + s.canvas + ' · 已扫 ' + s.frames + ' 帧 · ' + s.fps +
                                      'fps · 档位 ' + s.stage + ' · 单帧 ' + s.cost + 'ms' +
                                      (s.reject ? ' · 认出但非签到码(' + s.reject + ')' : '');
            }
            // 补光按钮只在设备真的支持时出现（不支持却显示按钮 = 又一个「功能是坏的」投诉）
            if (qrScan.torchAvailable() && btnTorch.style.display === 'none') {
                btnTorch.style.display = 'inline-block';
            }
        }, 500);
    });

    // 补光开关：手机上点「开始扫码」后，若设备支持闪光灯才会出现这个按钮
    btnTorch.addEventListener('click', function () {
        if (!qrScan.torchAvailable()) { btnTorch.style.display = 'none'; return; }
        var next = !qrScan.torchOn();
        btnTorch.disabled = true;
        qrScan.setTorch(next, function (ok) {
            btnTorch.disabled = false;
            if (!ok) {
                btnTorch.style.display = 'none';
                setStatus('这台设备/浏览器不支持补光，请把教练的屏幕亮度调到最高', 'warn');
                return;
            }
            btnTorch.textContent = next ? '关闭补光' : '打开补光';
        });
    });

    var statsTimer = null;
    btnStop.addEventListener('click', function () {
        if (qrScan.running()) {
            var st = qrScan.stats();
            reportScan('fail', st.reject || (st.frames > 20 ? 'timeout' : 'abort'));
        }
        qrScan.stop();
        if (statsTimer) { clearInterval(statsTimer); statsTimer = null; }
        btnStart.style.display = 'inline-block';
        btnStop.style.display  = 'none';
        btnTorch.style.display = 'none';        // 轨道已随流释放，补光状态作废
        btnTorch.textContent   = '打开补光';
        setStatus('已停止扫码');
        elStats.textContent = envLine();      // 退出取景后恢复环境指纹（报障用）
    });

    // ---- 拍照/上传图片识别 ----
    function handleFile(file) {
        if (!file) { setImg(qrScan.TEXTS.nofile, 'err'); return; }
        if (!file.type || file.type.indexOf('image/') !== 0) {
            setImg('请选择图片文件', 'err'); return;
        }
        setImg(qrScan.TEXTS.imgbusy);
        var reader = new FileReader();
        reader.onload = function () {
            var img = new Image();
            img.onload = function () {
                qrScan.scanImage(img, function (text, reason) {
                    // ⚠️ 必须区分「图里没有码」与「图根本没读进来」（手机内存不足 / HEIC 解不开）。
                    //    后者若提示「图片里没有识别到二维码」，是**假话**，用户会一直以为是拍得不清楚。
                    if (!text) { setImg(qrScan.TEXTS[reason] || qrScan.TEXTS.imgnone, 'err'); return; }
                    var parsed = qrScan.parseSignText(text, { base: base, signPath: signPath });
                    if (!parsed.ok) {
                        setImg(qrScan.reasonText(parsed.reason) || qrScan.TEXTS.notsign, 'err');
                        return;
                    }
                    setImg(qrScan.TEXTS.found, 'ok');
                    window.location.href = parsed.url;
                });
            };
            img.onerror = function () { setImg(qrScan.TEXTS.imgfail, 'err'); };
            img.src = reader.result;
        };
        reader.onerror = function () { setImg(qrScan.TEXTS.imgfail, 'err'); };
        reader.readAsDataURL(file);
    }

    document.getElementById('fileCam').addEventListener('change', function (e) {
        handleFile(e.target.files && e.target.files[0]);
        e.target.value = '';   // 允许重复选同一张
    });
    document.getElementById('filePick').addEventListener('change', function (e) {
        handleFile(e.target.files && e.target.files[0]);
        e.target.value = '';
    });

    // 离开页面自动释放摄像头；未上报的取景会话按失败记一条（reported 去重，成功页不会重复报）
    window.addEventListener('pagehide', function () {
        if (qrScan.running()) {
            var st = qrScan.stats();
            reportScan('fail', st.reject || (st.frames > 20 ? 'timeout' : 'abort'));
        }
        qrScan.stop();
    });
})();
</script>
<?php require __DIR__ . '/footer.php'; ?>
