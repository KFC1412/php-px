<?php
// 教练端 - 签到点名
// 无 id：列出我的排课（按月份）并给出签到进度与「点名」入口
// 有 id：某节课的点名台（签到二维码 + 逐人标记出勤/迟到/缺席）
$pageTitle = '签到点名';
require __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/attendance.php';
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

echo msg_html('coach.attendance');

$stMap = [0 => '待上课', 1 => '已上完', 2 => '请假待审', 3 => '已取消', 4 => '上课中'];
$stCls = [0 => 'orange', 1 => 'green', 2 => 'blue', 3 => 'gray', 4 => 'red'];

$id = (int)($_GET['id'] ?? 0);

// ============ 点名台 ============
if ($id > 0) {
    $sc = att_schedule($pdo, $id);
    // 归属校验：当前教练必须在 coach_ids（或旧数据 coach_id）中
    if (!$sc || !in_array($coachId, sched_id_list($sc, 'coach_ids', 'coach_id'), true)) {
        echo '<div class="card"><h2>签到点名</h2>' . msg_raw('排课不存在，或您不是这节课的授课教练', 'err')
           . '<div class="btnbar"><a href="' . site_url('coach/attendance.php') . '"><button type="button" class="small">返回点名列表</button></a></div></div>';
        require __DIR__ . '/footer.php';
        exit;
    }
    $stuIds   = att_members($sc);
    $rows     = att_rows($pdo, $id);
    $leaveIds = sched_leave_approved_ids($pdo, $id);          // 已通过：不参与考勤
    $leaveAll = sched_leave_all($pdo, [$id])[$id] ?? [];       // 全部状态：待审/通过/驳回
    $leaveWait = 0;
    foreach ($leaveAll as $lr) { if ((int)$lr['audit_status'] === 0) $leaveWait++; }
    $students = [];
    if ($stuIds) {
        $q = $pdo->prepare("SELECT id,name,phone,remain_lesson,level FROM student WHERE id IN (" . implode(',', array_fill(0, count($stuIds), '?')) . ")");
        $q->execute($stuIds);
        foreach ($q->fetchAll() as $r) { $students[(int)$r['id']] = $r; }
    }
    $signed  = 0; $absent = 0;
    foreach ($rows as $r0) { if ((int)$r0['status'] === 0) $absent++; else $signed++; }
    $canMark = (int)$sc['status'] !== 3;
    $modeNow = att_sign_mode($sc);
    $dirNow  = att_direct_allows($sc) ? ATT_DIRECT_ON : ATT_DIRECT_OFF;
    ?>
    <div class="card">
        <h2>点名台 · 排课 #<?= (int)$sc['id'] ?></h2>
        <div class="rel">
            <b>相关页面：</b>
            <a href="<?= site_url('coach/attendance.php') ?>">点名列表</a>
            <a href="<?= site_url('coach/my_schedule.php?month=' . substr($sc['start_time'], 0, 7)) ?>">我的排课</a>
            <a href="<?= site_url('coach/my_students.php') ?>">我的学员</a>
        </div>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:110px">课程</th><td><?= xclean((string)$sc['course_name']) ?></td>
                <th style="width:110px">场地</th><td><?= xclean((string)$sc['court_name']) ?></td></tr>
            <tr><th>上课时间</th><td><?= xclean($sc['start_time']) ?> ~ <?= xclean($sc['end_time']) ?></td>
                <th>状态</th><td><span class="badge <?= $stCls[$sc['status']] ?? 'gray' ?>"><?= $stMap[$sc['status']] ?? '?' ?></span></td></tr>
            <tr><th>签到进度</th><td>已签 <?= $signed ?>/<?= count($stuIds) ?><?= $absent ? '，缺席 ' . $absent : '' ?></td>
                <th>请假情况</th><td>已通过 <b><?= count($leaveIds) ?></b> 人（不参与考勤）<?= $leaveWait ? '，待审 <b>' . $leaveWait . '</b> 人' : '' ?>
                    <a href="<?= site_url('coach/leave.php' . ($leaveWait ? '?status=0' : '')) ?>" style="margin-left:6px">查看请假明细 ›</a></td></tr>
            <tr><th>签到方式</th><td colspan="3">
                <?php foreach (att_mode_options() as $mv => $ml): ?>
                    <?php if ($canMark && $mv !== $modeNow): ?>
                        <a href="<?= site_url('coach/attendance_do.php?act=mode&id=' . $id . '&mode=' . $mv . '&csrf_token=' . csrf_token()) ?>" class="btn small gray"><?= xclean($ml) ?></a>
                    <?php else: ?>
                        <span class="badge <?= $mv === $modeNow ? 'blue' : 'gray' ?>"><?= xclean($ml) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <span style="color:#999;font-size:12px;margin-left:6px">学员只能按该方式自助签到（点名随时可用）；管理员在排课页也可设定，以最后一次修改为准</span>
            </td></tr>
            <tr><th>一键签到</th><td colspan="3">
                <?php foreach ([ATT_DIRECT_ON => '允许', ATT_DIRECT_OFF => '不允许'] as $dv => $dl): ?>
                    <?php if ($canMark && $dv !== $dirNow): ?>
                        <a href="<?= site_url('coach/attendance_do.php?act=direct&id=' . $id . '&on=' . $dv . '&csrf_token=' . csrf_token()) ?>"
                           class="btn small<?= $dv === ATT_DIRECT_OFF ? ' gray' : '' ?>"
                           <?= $dv === ATT_DIRECT_ON ? 'onclick="return confirm(\'开启后学员在学员端点一下即可签到，本节课的二维码与签到码就不再是必需的。确认开启？\')"' : '' ?>><?= xclean($dl) ?></a>
                    <?php else: ?>
                        <span class="badge <?= $dv === $dirNow ? 'blue' : 'gray' ?>"><?= xclean($dl) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <span style="color:#999;font-size:12px;margin-left:6px">
                    <b>默认不允许</b>：学员必须扫你出示的二维码或输入签到码。
                    只有显式「允许」（在这里或管理员排课页设定），学员才能在自己的学员端点一下直接签到（不扫码、不输码）。
                </span>
            </td></tr>
        </table></div>

        <?php if ($canMark): ?>
        <div class="btnbar">
            <?php if (att_mode_allows_qr($sc)): ?>
                <button type="button" class="small" onclick="showSignQr()">出示签到二维码</button>
            <?php endif; ?>
            <a href="<?= site_url('coach/attendance_do.php?act=all&id=' . $id . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('将未请假且未签到的学员全部记为「出勤」，确认？')" class="btn small gray">一键全员出勤</a>
        </div>
        <?php else: ?>
            <div class="msg warn">该排课已取消，不能点名。</div>
        <?php endif; ?>

        <?php if (att_mode_allows_code($sc)): ?>
        <div class="sign-code-box">
            <div class="sign-code-label">本节课签到码 <button type="button" class="btn small gray" style="margin-left:8px;padding:2px 10px" onclick="copySignCode()" id="copyCodeBtn">复制发给学员</button></div>
            <div class="sign-code-num" id="signCodeNum" title="点击复制"><?= xclean(att_code($id)) ?></div>
            <div class="sign-code-hint">学员在「扫一扫签到」页输入这 <?= (int)ATT_CODE_LEN ?> 位数字；扫码失败时可点上方按钮复制，用微信发给学员粘贴。整节课固定，连续输错 <?= (int)ATT_CODE_MAX_TRY ?> 次锁定 <?= (int)ATT_CODE_LOCK_MIN ?> 分钟。</div>
        </div>
        <script>
        function copySignCode() {
            var code = document.getElementById('signCodeNum').textContent.trim();
            var done = function () {
                var b = document.getElementById('copyCodeBtn');
                if (b) { b.textContent = '已复制'; setTimeout(function () { b.textContent = '复制发给学员'; }, 1800); }
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).then(done, function () { fallbackCopy(code, done); });
            } else { fallbackCopy(code, done); }
        }
        function fallbackCopy(text, cb) {
            var ta = document.createElement('textarea');
            ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); cb(); } catch (e) { alert('复制失败，请手动记下签到码：' + text); }
            document.body.removeChild(ta);
        }
        </script>
        <?php endif; ?>

        <div class="table-wrap"><table class="grid">
            <tr><th>学员</th><th>级别</th><th>手机号</th><th>剩余课时</th><th>考勤状态</th><th>签到时间</th><th>来源</th><th style="width:260px">点名</th></tr>
            <?php if (!$stuIds): ?>
                <tr><td colspan="8" style="color:#999;text-align:center">这节课没有学员</td></tr>
            <?php else: foreach ($stuIds as $sid):
                $s = $students[$sid] ?? ['name' => '#' . $sid, 'phone' => '', 'remain_lesson' => 0, 'level' => ''];
                $r = $rows[$sid] ?? null;
                $onLeave = in_array($sid, $leaveIds, true);
            ?>
                <tr>
                    <td><?= xclean($s['name']) ?></td>
                    <td><?= level_html((string)($s['level'] ?? '')) ?></td>
                    <td><?= contact_link((string)$s['phone']) ?></td>
                    <td><?= (int)$s['remain_lesson'] ?></td>
                    <td>
                        <?php if ($r): $m = att_status_meta((int)$r['status']); ?>
                            <span class="badge <?= $m[1] ?>"><?= xclean($m[0]) ?></span>
                        <?php else: ?>
                            <span class="badge gray">未签到</span>
                        <?php endif; ?>
                        <?php if (isset($leaveAll[$sid])): $lau = leave_audit_meta((int)$leaveAll[$sid]['audit_status']); ?>
                            <span class="badge <?= $lau[1] ?>" title="<?= xclean($leaveAll[$sid]['reason']) ?>（申请于 <?= xclean($leaveAll[$sid]['created_at']) ?>）">请假<?= xclean($lau[0]) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= $r ? xclean($r['sign_at']) : '—' ?></td>
                    <td><?= $r ? xclean($r['sign_by']) : '—' ?></td>
                    <td>
                        <?php if ($canMark): ?>
                            <?php foreach ([1 => '出勤', 2 => '迟到', 0 => '缺席'] as $st => $lb): ?>
                                <a href="<?= site_url('coach/attendance_do.php?act=mark&id=' . $id . '&stu=' . $sid . '&st=' . $st . '&csrf_token=' . csrf_token()) ?>" class="btn small<?= $st === 0 ? ' red' : '' ?><?= $st === 2 ? ' gray' : '' ?>"><?= $lb ?></a>
                            <?php endforeach; ?>
                            <?php if ($r): ?>
                                <a href="<?= site_url('coach/attendance_do.php?act=clear&id=' . $id . '&stu=' . $sid . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认撤销该学员的考勤记录？')" class="btn small gray">撤销</a>
                            <?php endif; ?>
                        <?php else: ?>
                            <span style="color:#999">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
        </table></div>
        <div class="stat-foot">签到只记录到课情况，不影响课时扣减；课时在「结束上课」时消耗。已获准请假的学员不参与考勤。</div>
    </div>
    <script src="<?= site_url('static/js/qr-pack.js') ?>"></script>
    <script>
    var SIGN_URL = <?= json_encode(att_sign_url($id), JSON_UNESCAPED_UNICODE) ?>;
    function showSignQr() {
        qrCode.modal('排课 #<?= (int)$id ?> 签到二维码', SIGN_URL, {
            // 纠错 H(30%)：屏幕反光/摩尔纹/部分遮挡时仍能解出；配合缩短后的令牌，码点更少更好扫。
            ecl: 'H',
            tip: '学员打开「扫一扫」对准即可（码已用最高纠错等级）。扫不出时优先用下面的「签到码」让学员手输，或开启「一键签到」；点「放大全屏」可让码铺满屏幕',
            filename: 'sign-<?= (int)$id ?>',
            alt: '签到二维码'
        });
    }
    </script>
    <?php
    require __DIR__ . '/footer.php';
    exit;
}

// ============ 点名列表 ============
$monthFilter = $_GET['month'] ?? date('Y-m');
$monthStart  = $monthFilter . '-01 00:00:00';
$monthEnd    = $monthFilter . '-' . date('t', strtotime($monthStart)) . ' 23:59:59';
$stmt = $pdo->prepare("SELECT s.*, c.name AS course_name, ct.name AS court_name
                       FROM schedule s
                       LEFT JOIN course c ON s.course_id=c.id
                       LEFT JOIN court ct ON s.court_id=ct.id
                       WHERE (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?)
                         AND s.start_time>=? AND s.start_time<=?
                       ORDER BY s.start_time DESC");
$stmt->execute([$coachId, '%,' . $coachId . ',%', $monthStart, $monthEnd]);
$list = $stmt->fetchAll();
$cnts = att_counts($pdo, array_column($list, 'id'));

// 本月各节课的请假情况（按审核状态分组）：schedule_id => [0待审,1通过,2驳回]
$leaveCnts = [];
if ($list) {
    $lids = array_map(function ($x) { return (int)$x['id']; }, $list);
    $lq = $pdo->prepare("SELECT schedule_id, audit_status, COUNT(*) c FROM leave_apply
                         WHERE schedule_id IN (" . implode(',', array_fill(0, count($lids), '?')) . ")
                         GROUP BY schedule_id, audit_status");
    $lq->execute($lids);
    foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $leaveCnts[(int)$r['schedule_id']][(int)$r['audit_status']] = (int)$r['c'];
    }
}
?>
<div class="card">
    <h2>签到点名</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach/index.php') ?>">首页</a>
        <a href="<?= site_url('coach/my_schedule.php?month=' . xclean($monthFilter)) ?>">我的排课</a>
        <a href="<?= site_url('coach/my_students.php') ?>">我的学员</a>
    </div>
    <form method="get" style="margin-bottom:8px">
        <input type="month" name="month" value="<?= xclean($monthFilter) ?>" style="width:auto;display:inline-block">
        <button type="submit" class="small">查询</button>
        <a href="<?= site_url('coach/attendance.php?month=' . date('Y-m')) ?>" class="btn small gray">回到本月</a>
        <a href="<?= site_url('coach/leave.php') ?>" class="btn small gray">学员请假</a>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr><th>开始时间</th><th>课程</th><th>场地</th><th>学员数</th><th>签到进度</th><th>请假</th><th>签到方式</th><th>状态</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="9" style="color:#999;text-align:center">本月暂无排课</td></tr>
        <?php else: foreach ($list as $s):
            $mem = sched_id_list($s, 'student_ids', 'student_id');
            $c   = $cnts[(int)$s['id']] ?? [];
            $lc  = $leaveCnts[(int)$s['id']] ?? [];
        ?>
            <tr>
                <td class="nowrap"><?= xclean($s['start_time']) ?></td>
                <td><?= xclean((string)$s['course_name']) ?></td>
                <td><?= xclean((string)$s['court_name']) ?></td>
                <td><?= count($mem) ?></td>
                <td><?= xclean(att_count_text($c, count($mem))) ?></td>
                <td>
                    <?php if (!$lc): ?>
                        <span style="color:#999">—</span>
                    <?php else: ?>
                        <?php if (($lc[0] ?? 0) > 0): ?><span class="badge orange">待审 <?= (int)$lc[0] ?></span><?php endif; ?>
                        <?php if (($lc[1] ?? 0) > 0): ?><span class="badge blue">已通过 <?= (int)$lc[1] ?></span><?php endif; ?>
                        <?php if (($lc[2] ?? 0) > 0): ?><span class="badge red">驳回 <?= (int)$lc[2] ?></span><?php endif; ?>
                    <?php endif; ?>
                </td>
                <td><span class="badge blue"><?= xclean(att_mode_label($s)) ?></span>
                    <?php if (att_direct_allows($s)): ?>
                        <span class="badge orange" title="学员可在学员端点一下直接签到，不用扫码/输码">一键签到</span>
                    <?php endif; ?>
                </td>
                <td><span class="badge <?= $stCls[$s['status']] ?? 'gray' ?>"><?= $stMap[$s['status']] ?? '?' ?></span></td>
                <td>
                    <?php if ((int)$s['status'] !== 3): ?>
                        <a href="<?= site_url('coach/attendance.php?id=' . (int)$s['id']) ?>" class="btn small">点名</a>
                    <?php else: ?>
                        <span style="color:#999">已取消</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div class="stat-foot">点「点名」进入该节课的点名台：可出示签到二维码、或设定为 6 位签到码让学员自助签到，也可直接手动标记出勤 / 迟到 / 缺席。</div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
