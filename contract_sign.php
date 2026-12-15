<?php
/**
 * 合同在线签署页（公开访问，凭一次性令牌）
 * 家长/学员无需登录：链接形如 contract_sign.php?token=xxxx
 * 同一页面承担三种视图：待签署（可签）、已签署（只读展示）、无效/过期/作废提示。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/contract.php';
start_session();   // 公开页也要有会话：csrf_field() 依赖它签发令牌

$token = v_get('token', '', false);
$c = null;
if ($token !== '' && preg_match('/^[a-f0-9]{32}$/i', $token)) {
    $stmt = db()->prepare("SELECT c.*, s.name AS student_name, s.phone AS student_phone, s.birthday AS student_birthday,
                              s.guardian_name AS stu_guardian_name, s.guardian_relation AS stu_guardian_relation,
                              s.guardian_phone AS stu_guardian_phone
                         FROM contract c LEFT JOIN student s ON s.id=c.student_id WHERE c.token=?");
    $stmt->execute([$token]);
    $c = $stmt->fetch();
}

$siteName = site_config('site_name') ?: '羽毛球培训中心';
$phone    = (string)(site_config('contact_phone') ?: '');

$errText = '';
$canSign = false;
if (!$c) {
    $errText = '签署链接无效或合同不存在，请核对链接是否完整，或联系机构重新发送。';
} elseif ((int)$c['status'] === 3) {
    $errText = '该合同已作废，无法签署。如需重新签约，请联系机构。';
} elseif ((int)$c['status'] === 0 && contract_expired($c)) {
    $errText = '签署链接已过期，请联系机构重新发起。';
} elseif ((int)$c['status'] === 0) {
    $canSign = true;
}

$statusMap = contract_status_map();
$signImg = $c && $c['sign_image'] !== '' ? site_url($c['sign_image']) : '';
// 甲方经办人签名（乙方签完后由机构在后台签；未签时页面明确写「待甲方签署」）
$agencyImg  = ($c && trim((string)($c['agency_sign_image'] ?? '')) !== '') ? site_url($c['agency_sign_image']) : '';
$agencyName = $c ? trim((string)($c['agency_sign_name'] ?? '')) : '';
$agencyAt   = $c ? trim((string)($c['agency_sign_time'] ?? '')) : '';
$title = $c ? (string)$c['title'] : '培训合同签署';
// 未成年人合同：签署人应为监护人（法定代理人），成年合同为学员本人
$isMinor  = $c ? (int)($c['is_minor'] ?? 0) === 1 : false;
$ageTx    = ($c && function_exists('age_text')) ? age_text($c['student_birthday'] ?? '') : '';
$gName    = $c ? (string)($c['guardian_name'] ?? '') : '';
$gRel     = $c ? (string)($c['guardian_relation'] ?? '') : '';
$gTel     = $c ? (string)($c['guardian_phone'] ?? '') : '';
// 合同上没带监护人（老合同或发起时没填）→ 回落到学员档案里登记的监护人，签署时不用再手打一遍
if ($isMinor && $c) {
    if ($gName === '' && trim((string)($c['stu_guardian_name'] ?? '')) !== '') {
        $gName = (string)$c['stu_guardian_name'];
        if ($gRel === '') $gRel = (string)($c['stu_guardian_relation'] ?? '');
    }
    if ($gTel === '') $gTel = (string)($c['stu_guardian_phone'] ?? '');
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<title><?= xclean($title) ?> - 在线签署 - <?= xclean($siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
<style>
body { background: #f5f5f5; }
.sign-head { background: #1565c0; color: #fff; padding: 14px 16px; text-align: center; }
.sign-head .t1 { font-size: 16px; font-weight: bold; }
.sign-head .t2 { font-size: 12px; opacity: .85; margin-top: 4px; }
.sign-body { max-width: 860px; margin: 0 auto; padding: 12px; }
.paper { background: #fff; border: 1px solid #ddd; padding: 18px 16px; }
.paper .doc-title { text-align: center; font-size: 18px; font-weight: bold; margin-bottom: 14px; }
.paper .doc-body { white-space: pre-wrap; word-break: break-word; line-height: 1.95; font-size: 14px; color: #222; }
.paper .doc-body.scroll { max-height: 52vh; overflow: auto; border: 1px solid #eee; padding: 10px; }
.meta { font-size: 13px; color: #555; line-height: 1.9; margin-bottom: 10px; }
.meta b { color: #333; }
.sign-area { margin-top: 14px; }
.sign-area h3 { font-size: 15px; border-left: 4px solid #1565c0; padding-left: 8px; margin: 6px 0 10px; }
.sign-pad { position: relative; background: #fff; border: 1px dashed #999; border-radius: 4px; overflow: hidden; }
.sign-pad canvas { display: block; width: 100%; height: 190px; touch-action: none; cursor: crosshair; }
.sign-pad .ph { position: absolute; left: 0; right: 0; top: 46%; text-align: center; color: #bbb; font-size: 13px; pointer-events: none; }
.sign-pad .ph.hide { display: none; }
.pad-tools { margin-top: 6px; text-align: right; }
.pad-tools button { padding: 4px 10px; font-size: 12px; background: #757575; }
.agree-row { margin: 12px 0; font-size: 13px; line-height: 1.8; }
.agree-row input[type=checkbox] { width: 16px; height: 16px; vertical-align: -3px; margin-right: 4px; }
.sign-submit { width: 100%; padding: 12px; font-size: 16px; }
.signed-img { max-width: 220px; max-height: 90px; border-bottom: 1px solid #999; display: block; margin-top: 6px; }
.tip { color: #888; font-size: 12px; line-height: 1.8; margin-top: 10px; }
</style>
</head>
<body>
<div class="sign-head">
    <div class="t1"><?= xclean($title) ?></div>
    <div class="t2"><?= xclean($siteName) ?> · 在线签署</div>
</div>
<div class="sign-body">
    <?= msg_html('public.contract') ?>

    <?php if ($errText !== ''): ?>
        <div class="card">
            <div class="msg err"><?= xclean($errText) ?></div>
            <?php if ($phone !== ''): ?>
                <p class="tip">如需帮助，请联系：<?= xclean($phone) ?></p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="paper">
            <div class="doc-title"><?= xclean($c['title']) ?></div>
            <div class="meta">
                <b>合同编号：</b><?= xclean($c['no']) ?>　
                <b>状态：</b><span class="badge <?= contract_status_cls((int)$c['status']) ?>"><?= xclean($statusMap[(int)$c['status']] ?? '') ?></span><br>
                <b>学员：</b><?= xclean($c['student_name'] ?: '—') ?><?= $ageTx !== '' ? '（' . xclean($ageTx) . '）' : '' ?>
                <?php if ($isMinor): ?>
                    <span class="badge orange">未成年人</span>
                <?php endif; ?>
                <?php if ((float)$c['amount'] > 0): ?>
                    　<b>费用：</b>¥<?= number_format((float)$c['amount'], 2) ?>（<?= (int)$c['total_lesson'] ?> 课时）
                <?php endif; ?>
                <?php if ($isMinor && $gName !== ''): ?>
                    <br><b>监护人：</b><?= xclean($gName) ?><?= $gRel !== '' ? '（' . xclean($gRel) . '）' : '' ?><?= $gTel !== '' ? '　' . xclean($gTel) : '' ?>
                <?php endif; ?>
            </div>
            <div class="doc-body <?= $canSign ? 'scroll' : '' ?>"><?= xclean($c['content']) ?></div>

            <?php if ($canSign): ?>
                <div class="sign-area">
                    <h3><?= $isMinor ? '监护人（法定代理人）签署' : '学员本人签署' ?></h3>
                    <div class="meta" style="color:#888;font-size:12px">
                        <?php if ($isMinor): ?>
                            学员 <?= xclean($c['student_name']) ?><?= $ageTx !== '' ? '（' . xclean($ageTx) . '）' : '' ?> 为未成年人，
                            请其监护人核对上方条款、补全监护信息后，在下方书写区内手写签名。
                        <?php else: ?>
                            请核对上方条款后，在下方书写区内手写签名。
                        <?php endif; ?>
                        签名将与本合同一并存档。
                        <?php if ($c['expire_at'] !== ''): ?>
                            <br>签署截止：<?= xclean($c['expire_at']) ?>
                        <?php endif; ?>
                    </div>
                    <form method="post" action="<?= site_url('contract_sign_do.php') ?>" id="signForm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="token" value="<?= xclean($c['token']) ?>">
                        <input type="hidden" name="sign_data" id="signData" value="">
                        <?php if ($isMinor): ?>
                        <div class="form-row">
                            <label style="width:86px">监护人</label>
                            <div class="ctrl">
                                <input type="text" name="sign_name" id="signName" maxlength="20" value="<?= xclean($gName) ?>"
                                       placeholder="请填写监护人姓名" required>
                            </div>
                        </div>
                        <div class="form-row">
                            <label style="width:86px">与学员关系</label>
                            <div class="ctrl">
                                <select name="guardian_relation" id="guardianRelation" required>
                                    <?php foreach (contract_guardian_relations() as $gr): ?>
                                        <option value="<?= xclean($gr) ?>" <?= $gRel === $gr ? 'selected' : '' ?>><?= xclean($gr) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-row">
                            <label style="width:86px">联系电话</label>
                            <div class="ctrl">
                                <input type="tel" name="guardian_phone" id="guardianPhone" maxlength="11" value="<?= xclean($gTel) ?>"
                                       placeholder="11位手机号，用于突发情况联系" required>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="form-row">
                            <label style="width:86px">签署人</label>
                            <div class="ctrl">
                                <input type="text" name="sign_name" id="signName" maxlength="20"
                                       placeholder="请填写学员本人姓名" required>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="sign-pad" id="padWrap">
                            <canvas id="pad" width="900" height="300"></canvas>
                            <div class="ph" id="padPh">在此手写签名</div>
                        </div>
                        <div class="pad-tools"><button type="button" class="gray" id="clearPad">清除重写</button></div>

                        <div class="agree-row">
                            <label>
                                <input type="checkbox" name="agree" id="agree" value="1">
                                <?php if ($isMinor): ?>
                                    本人系学员 <?= xclean($c['student_name']) ?> 的法定监护人，已完整阅读并同意本合同全部条款，确认所填信息真实有效。
                                <?php else: ?>
                                    我已完整阅读并同意本合同全部条款，确认所填信息真实有效。
                                <?php endif; ?>
                            </label>
                        </div>
                        <div class="msg info" style="font-size:12px">
                            提示：本合同支持在线签署。提交后合同进入「待甲方签署」，机构经办人签名并加盖公章后正式生效。
                        </div>
                        <button type="submit" class="sign-submit">确认签署</button>
                    </form>
                </div>
            <?php else: ?>
                <div class="sign-area">
                    <h3>签署信息</h3>
                    <div class="meta">
                        <?php if ($isMinor): ?>
                            签署人：<?= xclean($c['sign_name'] ?: '—') ?>
                            <?= ($c['guardian_relation'] ?? '') !== '' ? '（学员' . xclean($c['student_name']) . '的' . xclean($c['guardian_relation']) . '）' : '' ?><br>
                            监护人电话：<?= xclean($c['guardian_phone'] ?: '—') ?><br>
                        <?php else: ?>
                            签署人：<?= xclean($c['sign_name'] ?: '—') ?><br>
                        <?php endif; ?>
                        签署时间：<?= xclean($c['sign_time'] ?: '—') ?><br>
                        甲方盖章确认：<?= $c['confirm_by'] !== '' ? xclean($c['confirm_by']) . '　' . xclean($c['confirm_time']) : '待确认' ?>
                    </div>
                    <?php if ($signImg !== ''): ?>
                        <div><?= $isMinor ? '监护人签名：' : '学员签名：' ?><img class="signed-img" src="<?= xclean($signImg) ?>" alt="签名"></div>
                    <?php endif; ?>
                    <div style="margin-top:10px">
                        <b>甲方经办人：</b><?= $agencyName !== '' ? xclean($agencyName) : '待甲方签署' ?>
                        <?php if ($agencyAt !== ''): ?>　<span style="color:#888"><?= xclean($agencyAt) ?></span><?php endif; ?>
                        <?php if ($agencyImg !== ''): ?>
                            <img class="signed-img" src="<?= xclean($agencyImg) ?>" alt="甲方经办人签名">
                        <?php endif; ?>
                    </div>
                    <div class="btnbar">
                        <button type="button" onclick="window.print()">打印 / 另存为 PDF</button>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <p class="tip">
            本页签署记录包含签署时间与 IP，仅用于合同存证。如对条款有疑问，请先联系机构
            <?= $phone !== '' ? '（' . xclean($phone) . '）' : '' ?>，确认后再签署。
        </p>
    <?php endif; ?>
</div>

<?php if ($canSign): ?>
<script>
(function () {
    var canvas = document.getElementById('pad');
    var ctx = canvas.getContext('2d');
    var ph = document.getElementById('padPh');
    var dirty = false;
    var drawing = false;

    // 画布按显示宽度等比缩放：内部坐标固定 900x300，避免不同 DPR 下笔迹错位
    function pos(e) {
        var r = canvas.getBoundingClientRect();
        var p = (e.touches && e.touches[0]) ? e.touches[0] : e;
        return {
            x: (p.clientX - r.left) * (canvas.width / r.width),
            y: (p.clientY - r.top) * (canvas.height / r.height)
        };
    }
    function start(e) {
        e.preventDefault();
        drawing = true;
        var p = pos(e);
        ctx.beginPath();
        ctx.moveTo(p.x, p.y);
    }
    function move(e) {
        if (!drawing) return;
        e.preventDefault();
        var p = pos(e);
        ctx.lineWidth = 3;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.strokeStyle = '#111';
        ctx.lineTo(p.x, p.y);
        ctx.stroke();
        if (!dirty) { dirty = true; ph.classList.add('hide'); }
    }
    function end() { drawing = false; }

    canvas.addEventListener('mousedown', start);
    canvas.addEventListener('mousemove', move);
    window.addEventListener('mouseup', end);
    canvas.addEventListener('touchstart', start, { passive: false });
    canvas.addEventListener('touchmove', move, { passive: false });
    canvas.addEventListener('touchend', end);

    document.getElementById('clearPad').addEventListener('click', function () {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        dirty = false;
        ph.classList.remove('hide');
        document.getElementById('signData').value = '';
    });

    document.getElementById('signForm').addEventListener('submit', function (e) {
        var name = document.getElementById('signName').value.trim();
        if (name.length < 2) {
            e.preventDefault();
            alert('请填写签署人姓名（2～20个字）');
            return;
        }
        // 未成年人合同：监护人电话必填，且必须是 11 位手机号（突发情况要靠它联系人）
        var telEl = document.getElementById('guardianPhone');
        if (telEl) {
            var tel = telEl.value.trim();
            if (!/^1[3-9]\d{9}$/.test(tel)) {
                e.preventDefault();
                alert('请填写 11 位监护人手机号');
                return;
            }
        }
        if (!document.getElementById('agree').checked) {
            e.preventDefault();
            alert('请先勾选「已完整阅读并同意本合同全部条款」');
            return;
        }
        // 有手写笔迹才提交签名图；没写也允许提交（以实名+勾选+时间/IP 作为签署凭据）
        document.getElementById('signData').value = dirty ? canvas.toDataURL('image/png') : '';
    });
})();
</script>
<?php endif; ?>
</body>
</html>