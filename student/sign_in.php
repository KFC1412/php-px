<?php
// 学员自助签到 - 落地页
// ------------------------------------------------------------------
// 三条签到路径，前两条的凭据都由教练在点名台按【每节课】设定：
//   1) 扫二维码：student/sign_in.php?sid=N&t=HMAC（coach/attendance.php 出示）
//   2) 一键签到：student/sign_in.php?sid=N&d=HMAC（schedule.direct_sign=1 才放行）
//   3) 输签到码：本页表单 POST（教练在点名台读出 6 位码）
// ⚠️ 一键签到与二维码用的是**两个不同的令牌**：二维码令牌代表「学员当场看到了教练出示的码」，
//    本身就是签到凭据；若一键签到复用它，学员端点一下即可签到，二维码/签到码就都没有意义了，
//    而且教练事后关掉开关也拦不住旧链接。这里用独立的 d 令牌，服务端每次按 direct_sign 现判。
// 流程：登录校验 → 签到方式/一键签到开关校验 → 令牌/签到码校验 → 名单校验 → 时间窗校验
//       → 写 attendance（UNIQUE(schedule_id,student_id)，重复只更新不新增）
// 提示与错误全部经 lib/error.php（本页站点键 student.sign_in）。
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/attendance.php';

$pdo  = db();
$sid  = (int)($_GET['sid'] ?? 0);
$tok  = trim((string)($_GET['t'] ?? ''));
$dtok = trim((string)($_GET['d'] ?? ''));

// 未登录：带着原地址去登录，登录后自动回到这里继续签到
if (!is_student_logged_in()) {
    $back = $_SERVER['REQUEST_URI'] ?? ('/student/sign_in.php?sid=' . $sid . '&t=' . $tok);
    header('Location: ' . site_url('student_login.php?back=' . urlencode($back)));
    exit;
}

$stu   = current_student();
$stuId = (int)$stu['id'];

$sc = $sid > 0 ? att_schedule($pdo, $sid) : null;

// kind → 注册表消息码（POST 回跳用；这份清单同时被 _msg_equiv.php 用来核对「码与页面不脱节」）
$KIND_CODE = [
    'mode'    => 'errmode',
    'direct'  => 'errdirect',
    'roster'  => 'errroster',
    'leave'   => 'errleave',
    'lock'    => 'errlock',
    'coderr'  => 'errcode',
    'fail'    => 'err',
    'early'   => 'winearly',
    'late'    => 'winlate',
    'cancel'  => 'wincancel',
    'badtime' => 'winbad',
];

// ---------------- 分支一：POST 提交签到码（写操作，PRG 回跳） ----------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();   // 不通过直接 403 错误页（lib/error.php:err_page）
    if (!$sc) {
        $mq = 'errgone';
    } elseif (!att_mode_allows_code($sc)) {
        $mq = 'errmode';
    } else {
        $r  = att_student_sign_code($pdo, $sc, $stuId, (string)($_POST['code'] ?? ''));
        $mq = !empty($r['dup']) ? 'dup' : ($r['ok'] ? 'ok' : ($KIND_CODE[$r['kind']] ?? 'err'));
    }
    header('Location: ' . site_url('student/sign_in.php?sid=' . $sid . '&msg=' . $mq));
    exit;
}

// ---------------- 分支二：GET ----------------
$msg  = msg_code($_GET['msg'] ?? '');
$err  = '';
if (!$sc) {
    $err = '排课不存在或已被删除';
} elseif ($tok !== '') {
    if (!att_token_ok($sid, $tok)) {
        $err = '签到链接无效或已过期，请让教练重新出示二维码';
    } elseif (!att_mode_allows_qr($sc)) {
        $err = '本节课使用签到码签到，请在下方输入教练出示的签到码';
    } elseif (!in_array($stuId, att_members($sc), true)) {
        $err = '您不在这节课的名单中，无法签到';
    }
} elseif ($dtok !== '') {
    // 一键签到：令牌对 + 教练确实开了开关（服务端强制，页面上藏按钮不算设防）
    if (!att_direct_token_ok($sid, $dtok)) {
        $err = '签到链接无效或已过期，请在学员端「扫一扫签到」页重新进入';
    } elseif (!att_direct_allows($sc)) {
        $err = '本节课未开放「一键签到」，请扫教练出示的二维码或输入签到码';
    } elseif (!in_array($stuId, att_members($sc), true)) {
        $err = '您不在这节课的名单中，无法签到';
    }
} elseif ($msg === '' && !isset($_GET['ok']) && !att_mode_allows_code($sc)) {
    // 既没带二维码令牌、本节课又不支持签到码 —— 直接把原因说清楚，别让学员对着空白页猜
    $err = '本节课使用扫码签到，请对准教练出示的二维码';
}

$signOk = false; $signMsg = ''; $signStatus = -1;

// PRG 回跳（?ok=1 或 ?msg=ok|dup）时只读结果，不再写库
if ($err === '' && ($msg !== '' || isset($_GET['ok']))) {
    $rows       = att_rows($pdo, $sid);
    $signOk     = isset($rows[$stuId]);
    $signStatus = $signOk ? (int)$rows[$stuId]['status'] : -1;
    if ($msg === '' && !$signOk) $signMsg = '未找到签到记录，请重试';
} elseif ($err === '' && ($tok !== '' || $dtok !== '')) {
    // 扫码 / 一键签到：写库成功走 PRG，重复/失败在原页给出说明
    $via        = ($tok !== '') ? 'qr' : 'direct';
    $r          = att_student_sign($pdo, $sc, $stuId,
                                   $via === 'direct' ? '学员一键签到' : '学员扫码', $via);
    $signOk     = $r['ok'];
    $signStatus = $r['status'];
    $signMsg    = $r['msg'];
    if ($r['ok'] && empty($r['dup'])) {
        // 回跳时保留原令牌，便于「重新签到」仍可用同一条通路
        $keep = ($via === 'direct') ? '&d=' . urlencode($dtok) : '&t=' . urlencode($tok);
        header('Location: ' . site_url('student/sign_in.php?sid=' . $sid . $keep . '&ok=1'));
        exit;
    }
}

// ---------------- 提示（一律走 lib/error.php） ----------------
$notice = '';
if ($err !== '') {
    $notice = msg_html('student.sign_in', ['text' => '签到失败：' . $err, 'class' => 'err']);
} elseif ($msg !== '') {
    $notice = msg_html('student.sign_in');                 // 文案与样式都在注册表里
} elseif ($signOk) {
    $notice = msg_html('student.sign_in', ['text' => $signMsg !== '' ? $signMsg : '签到成功', 'class' => 'ok']);
} elseif ($signMsg !== '') {
    $notice = msg_html('student.sign_in', ['text' => $signMsg, 'class' => 'err']);
}

[$statusLabel, $statusCls] = att_status_meta($signStatus);
$coachNames = $sc ? sched_names($pdo, sched_id_list($sc, 'coach_ids', 'coach_id'), 'coach') : [];
$leaveIds   = $sc ? sched_leave_approved_ids($pdo, $sid) : [];
$byLeave    = $sc && in_array($stuId, $leaveIds, true);
// 这些 msg 码表示「再试也没用」，此时不再显示签到码输入框（其余情况如 errcode 要允许重试）
$noRetry    = ['errlock', 'wincancel', 'errmode', 'errdirect', 'errleave', 'errgone', 'errroster', 'winbad'];
$showForm   = $sc && $err === '' && !$signOk && !$byLeave
              && att_mode_allows_code($sc) && !in_array($msg, $noRetry, true);

$pageTitle = '扫码签到';
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>扫码签到</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('student/my_schedule.php') ?>">我的课表</a>
        <a href="<?= site_url('student/scan.php') ?>">扫一扫签到</a>
        <a href="<?= site_url('student/index.php') ?>">中心首页</a>
        <a href="<?= site_url('student/my_notice.php') ?>">站内通知</a>
    </div>

    <?= $notice ?>

    <?php if ($showForm): ?>
        <form method="post" action="<?= site_url('student/sign_in.php?sid=' . $sid) ?>" class="sign-code-form">
            <?= csrf_field() /* ⚠️ POST 分支第一件事就是 csrf_check()，表单漏带令牌 = 必然 403（实测踩过）。块注释：单行注释里的 ?> 会让守卫报警且危险 */ ?>
            <div class="form-row">
                <label>签到码</label>
                <div class="ctrl">
                    <input type="text" name="code" id="sign-code" inputmode="numeric" autocomplete="one-time-code"
                           maxlength="<?= (int)ATT_CODE_LEN + 2 ?>" placeholder="<?= (int)ATT_CODE_LEN ?> 位数字签到码" style="width:auto;display:inline-block">
                    <button type="submit" class="small">签到</button>
                    <div class="scan-hint">签到码由教练在点名台出示（<?= (int)ATT_CODE_LEN ?> 位数字）；连续输错 <?= (int)ATT_CODE_MAX_TRY ?> 次会锁定 <?= (int)ATT_CODE_LOCK_MIN ?> 分钟。</div>
                </div>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($sc): ?>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:110px">排课ID</th><td><?= (int)$sc['id'] ?></td></tr>
            <tr><th>课程</th><td><?= xclean((string)$sc['course_name']) ?></td></tr>
            <tr><th>上课时间</th><td><?= xclean($sc['start_time']) ?> ~ <?= xclean($sc['end_time']) ?></td></tr>
            <tr><th>场地</th><td><?= xclean((string)$sc['court_name']) ?></td></tr>
            <tr><th>教练</th><td><?= sched_names_text($coachNames) ?></td></tr>
            <tr><th>签到方式</th><td><span class="badge blue"><?= xclean(att_mode_label($sc)) ?></span>
                <span style="color:#999;font-size:12px;margin-left:6px">由教练设定</span></td></tr>
            <tr><th>一键签到</th><td>
                <?php if (att_direct_allows($sc)): ?>
                    <span class="badge blue">教练已开放</span>
                    <span style="color:#999;font-size:12px;margin-left:6px">在「扫一扫签到」页点「我要签到」即可，不用扫码也不用输码</span>
                <?php else: ?>
                    <span class="badge gray">未开放</span>
                    <span style="color:#999;font-size:12px;margin-left:6px">须扫教练出示的二维码或输入签到码</span>
                <?php endif; ?>
            </td></tr>
            <tr><th>签到窗口</th><td>上课前 <?= (int)ATT_BEFORE_MIN ?> 分钟 ~ 下课后 <?= (int)ATT_AFTER_MIN ?> 分钟</td></tr>
            <tr><th>本人状态</th><td>
                <?php if ($byLeave): ?>
                    <span class="badge blue">已获准请假（本次不消耗课时）</span>
                <?php elseif ($signOk): ?>
                    <span class="badge <?= $statusCls ?>"><?= xclean($statusLabel) ?></span>
                    <span style="color:#999;font-size:12px;margin-left:6px">签到时间见教练端考勤明细</span>
                <?php else: ?>
                    <span class="badge gray">未签到</span>
                <?php endif; ?>
            </td></tr>
        </table></div>
        <div class="btnbar">
            <a href="<?= site_url('student/my_schedule.php') ?>" class="btn small">查看我的课表</a>
            <?php if ($err === '' && !$signOk && ($tok !== '' || $dtok !== '')): ?>
                <a href="<?= site_url('student/sign_in.php?sid=' . $sid . ($tok !== '' ? '&t=' . urlencode($tok) : '&d=' . urlencode($dtok))) ?>" class="btn small">重新签到</a>
            <?php endif; ?>
            <a href="<?= site_url('student/scan.php') ?>" class="btn small gray">扫一扫签到</a>
        </div>
    <?php else: ?>
        <div class="btnbar">
            <a href="<?= site_url('student/my_schedule.php') ?>" class="btn small">返回我的课表</a>
        </div>
    <?php endif; ?>

    <div class="stat-foot">签到只记录到课情况，不影响课时扣减；课时在教练「结束上课」或管理员「标记已上完」时消耗。</div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
