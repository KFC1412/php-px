<?php
// 教练端 - 我的学员（按学员维度汇总，展示每学员剩余课时/总排课/已上完/待上课）
$pageTitle = '我的学员';
require __DIR__ . '/header.php';
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

// 查询该教练关联的全部排课，在 PHP 侧展开多值学员列并按学员聚合统计
$stmt = $pdo->prepare("SELECT s.student_id, s.student_ids, s.status, s.start_time
    FROM schedule s
    WHERE (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?) AND s.status<>3");
$stmt->execute([$coachId, '%,' . $coachId . ',%']);
$rows = $stmt->fetchAll();

$stuIds = [];           // 学员ID列表（去重，按出现顺序）
$stat = [];             // 学员ID => ['total'=>n,'done'=>n,'wait'=>n]
$nowTs = date('Y-m-d H:i:s');
foreach ($rows as $r) {
    foreach (sched_id_list($r, 'student_ids', 'student_id') as $sid) {
        if (!isset($stat[$sid])) {
            $stat[$sid] = ['total'=>0,'done'=>0,'wait'=>0];
            $stuIds[] = $sid;
        }
        $stat[$sid]['total']++;
        if ((int)$r['status'] === 1) $stat[$sid]['done']++;
        elseif ((int)$r['status'] === 0 && $r['start_time'] > $nowTs) $stat[$sid]['wait']++;
    }
}
// 按累计排课降序
usort($stuIds, function ($a, $b) use ($stat) {
    $d = $stat[$b]['total'] - $stat[$a]['total'];
    return $d !== 0 ? $d : ($a - $b);
});
// 档案筛选（性别 / 级别）：教练也常需要「只看某级别的学员」。
// ⚠️ 性别「未设置」是合法值('0')，判定必须写 !==''，不能写成 if ($genderFilter)。
$genderFilter = trim((string)($_GET['gender'] ?? ''));
if (!v_in($genderFilter, ['0', '1', '2'])) { $genderFilter = ''; }
$levelFilter = trim($_GET['level'] ?? '');

// 取学员基本信息（含档案字段，供列表展示与筛选）
$list = [];
if ($stuIds) {
    $ph = implode(',', array_fill(0, count($stuIds), '?'));
    $w = ''; $wp = $stuIds;
    if ($genderFilter !== '') { $w .= ' AND gender=?'; $wp[] = (int)$genderFilter; }
    if ($levelFilter !== '')  { $w .= ' AND level LIKE ?'; $wp[] = '%' . $levelFilter . '%'; }
    $stmt = $pdo->prepare("SELECT id, name, phone, remain_lesson, gender, birthday, level FROM student WHERE id IN ({$ph})" . $w);
    $stmt->execute($wp);
    $stuMap = [];
    foreach ($stmt->fetchAll() as $s) { $stuMap[(int)$s['id']] = $s; }
    foreach ($stuIds as $sid) {
        if (!isset($stuMap[$sid])) continue;
        $r = $stuMap[$sid];
        $r['total_cnt'] = $stat[$sid]['total'];
        $r['done_cnt']  = $stat[$sid]['done'];
        $r['wait_cnt']  = $stat[$sid]['wait'];
        $list[] = $r;
    }
}

// 联动提示：当前筛选条件 + 「性别/级别」单元格一键筛选（再点一次取消）
$stuTips = [];
if ($genderFilter !== '') { $stuTips[] = '性别 ' . gender_text((int)$genderFilter); }
if ($levelFilter !== '')  { $stuTips[] = '级别 ' . $levelFilter; }
$thisQ = $_GET;
$msFilterUrl = function (array $over) use ($thisQ): string {
    $qs = $thisQ;
    foreach ($over as $k => $v) {
        if ($v === null || $v === '') { unset($qs[$k]); } else { $qs[$k] = (string)$v; }
    }
    $q = http_build_query($qs);
    return site_url('coach/my_students.php' . ($q !== '' ? '?' . $q : ''));
};

// 每位学员的请假统计：student_id => [0待审, 1通过, 2驳回]（仅统计与我相关的排课）
$leaveCnt = [];
$lq = $pdo->prepare("SELECT la.student_id, la.audit_status, COUNT(*) c
    FROM leave_apply la
    LEFT JOIN schedule s ON la.schedule_id = s.id
    WHERE (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?)
    GROUP BY la.student_id, la.audit_status");
$lq->execute([$coachId, '%,' . $coachId . ',%']);
foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $leaveCnt[(int)$r['student_id']][(int)$r['audit_status']] = (int)$r['c'];
}
$leaveWaitTotal = 0;
foreach ($leaveCnt as $c) { $leaveWaitTotal += ($c[0] ?? 0); }

// 每位学员的考勤统计：student_id => [1出勤, 2迟到, 0缺席]（仅统计与我相关排课上的记录）
$attCnt = [];
$aq = $pdo->prepare("SELECT a.student_id, a.status, COUNT(*) c
    FROM attendance a
    LEFT JOIN schedule s ON a.schedule_id = s.id
    WHERE (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?)
    GROUP BY a.student_id, a.status");
$aq->execute([$coachId, '%,' . $coachId . ',%']);
foreach ($aq->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $attCnt[(int)$r['student_id']][(int)$r['status']] = (int)$r['c'];
}
?>
<div class="card">
    <h2>我的学员（<?= count($list) ?> 人）</h2>
    <div class="msg info">仅展示与您有排课记录的学员；点击学员姓名可查看该学员与您的排课历史（仅限本人与您的关联记录，不展示财务信息）。点表格内的「性别 / 级别」可一键筛选，再点一次取消。</div>
    <?php if ($stuTips): ?>
        <div class="rel">
            <b>当前筛选：</b><?= xclean(implode(' / ', $stuTips)) ?>（共 <?= count($list) ?> 人）
            <a href="<?= site_url('coach/my_students.php') ?>">清除筛选</a>
        </div>
    <?php endif; ?>
    <form method="get" style="margin-bottom:8px;">
        <input type="text" name="level" placeholder="级别" value="<?= xclean($levelFilter) ?>" style="width:auto;display:inline-block">
        <select name="gender" style="width:auto;display:inline-block">
            <option value="">全部性别</option>
            <?php foreach (gender_options() as $gk => $gv): ?>
                <option value="<?= $gk ?>" <?= $genderFilter === (string)$gk ? 'selected' : '' ?>><?= xclean($gv) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">查询</button>
    </form>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach/index.php') ?>">首页</a>
        <a href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m')) ?>">我的排课</a>
        <a href="<?= site_url('coach/leave.php' . ($leaveWaitTotal > 0 ? '?status=0' : '')) ?>">学员请假<?= $leaveWaitTotal > 0 ? '（待审 ' . $leaveWaitTotal . '）' : '' ?></a>
        <a href="<?= site_url('coach/attendance.php?month=' . date('Y-m')) ?>">签到点名</a>
    </div>
    <div class="table-wrap"><table class="grid">
        <tr><th>姓名</th><th>性别</th><th>年龄</th><th>级别</th><th>手机号</th><th>剩余课时</th><th>累计排课</th><th>已上完</th><th>待上课</th><th>请假</th><th>考勤</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="11" style="color:#999;text-align:center">您目前还没有关联学员</td></tr>
        <?php else: foreach ($list as $r):
            $lc = $leaveCnt[(int)$r['id']] ?? [];
            $ac = $attCnt[(int)$r['id']] ?? [];
        ?>
            <tr>
                <td><a href="<?= site_url('coach/my_student.php?id=' . (int)$r['id']) ?>"><?= xclean($r['name']) ?></a></td>
                <td><?php $gf = (string)(int)$r['gender']; ?><a href="<?= $msFilterUrl(['gender' => $genderFilter === $gf ? null : $gf]) ?>" title="按此性别筛选（再点一次取消）" style="text-decoration:none"><?= gender_html((int)$r['gender']) ?></a></td>
                <td><?php $age = age_text((string)$r['birthday']); ?><?= $age !== '' ? '<span title="出生日期 ' . xclean((string)$r['birthday']) . '">' . xclean($age) . '</span>' : '<span style="color:#999">—</span>' ?></td>
                <td><?php $lv = trim((string)$r['level']); ?><?php if ($lv !== ''): ?><a href="<?= $msFilterUrl(['level' => $levelFilter === $lv ? null : $lv]) ?>" title="按此级别筛选（再点一次取消）"><?= level_html($r['level']) ?></a><?php else: ?><?= level_html($r['level']) ?><?php endif; ?></td>
                <td><?= contact_link((string)$r['phone']) ?></td>
                <td class="<?= (int)$r['remain_lesson']<=5?'hl-red':'hl-green' ?>"><?= (int)$r['remain_lesson'] ?> <?= (int)$r['remain_lesson']<=5?'[预警]':'' ?></td>
                <td><?= (int)$r['total_cnt'] ?></td>
                <td><?= (int)$r['done_cnt'] ?></td>
                <td><?= (int)$r['wait_cnt'] ?></td>
                <td>
                    <?php if (!$lc): ?>
                        <span style="color:#999">—</span>
                    <?php else: ?>
                        <?php if (($lc[0] ?? 0) > 0): ?><a href="<?= site_url('coach/leave.php?student_id=' . (int)$r['id'] . '&status=0') ?>"><span class="badge orange">待审 <?= (int)$lc[0] ?></span></a><?php endif; ?>
                        <?php if (($lc[1] ?? 0) > 0): ?><a href="<?= site_url('coach/leave.php?student_id=' . (int)$r['id'] . '&status=1') ?>"><span class="badge green">已通过 <?= (int)$lc[1] ?></span></a><?php endif; ?>
                        <?php if (($lc[2] ?? 0) > 0): ?><a href="<?= site_url('coach/leave.php?student_id=' . (int)$r['id'] . '&status=2') ?>"><span class="badge red">驳回 <?= (int)$lc[2] ?></span></a><?php endif; ?>
                    <?php endif; ?>
                </td>
                <td>
                    <?php $a1 = (int)($ac[1] ?? 0); $a2 = (int)($ac[2] ?? 0); $a0 = (int)($ac[0] ?? 0); ?>
                    <?php if (!$a1 && !$a2 && !$a0): ?>
                        <span style="color:#999">—</span>
                    <?php else: ?>
                        <?php if ($a1): ?><span class="badge green">出勤 <?= $a1 ?></span><?php endif; ?>
                        <?php if ($a2): ?><span class="badge orange">迟到 <?= $a2 ?></span><?php endif; ?>
                        <?php if ($a0): ?><span class="badge red">缺席 <?= $a0 ?></span><?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div class="stat-foot">手机号可直接点击拨号。请假统计仅计入与您相关排课的申请，点徽章可查看明细；考勤统计同样只计入与您相关排课的到场记录（未记录的课不计入）。</div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
