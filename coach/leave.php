<?php
// 教练端 - 学员请假信息（只看与我本人排课相关的请假申请及审核状态）
// 权限：leave_apply JOIN schedule，仅保留 coach_id / coach_ids(CSV) 命中当前教练的记录
// 说明：教练为「只读」视角——审核动作仍由管理员在后台完成，这里只同步展示结果
$pageTitle = '学员请假';
require __DIR__ . '/header.php';
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

// 审核结果提示（本页不涉及跳转，直接输出即可）

$monthFilter = $_GET['month'] ?? '';
$statusFilter = $_GET['status'] ?? '';
$stuFilter = (int)($_GET['student_id'] ?? 0);

// 我的排课（用于按月份收窄 + 统计卡口径一致）
$memSql = "(s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?)";
$memPrm = [$coachId, '%,' . $coachId . ',%'];

$sql = "SELECT la.*, s.start_time, s.end_time, s.student_id, s.student_ids, s.coach_id, s.coach_ids,
               st.name AS stu_name, st.phone AS stu_phone,
               cr.name AS course_name
        FROM leave_apply la
        LEFT JOIN schedule s  ON la.schedule_id = s.id
        LEFT JOIN student  st ON la.student_id  = st.id
        LEFT JOIN course   cr ON s.course_id    = cr.id
        WHERE {$memSql}";
$params = $memPrm;
if ($monthFilter !== '' && preg_match('/^\d{4}-\d{2}$/', $monthFilter)) {
    $sql .= " AND s.start_time>=? AND s.start_time<=?";
    $params[] = $monthFilter . '-01 00:00:00';
    $params[] = date('Y-m-t 23:59:59', strtotime($monthFilter . '-01'));
}
if (in_array($statusFilter, ['0', '1', '2'], true)) {
    $sql .= " AND la.audit_status=?";
    $params[] = (int)$statusFilter;
}
if ($stuFilter > 0) {
    $sql .= " AND la.student_id=?";
    $params[] = $stuFilter;
}
$sql .= " ORDER BY la.audit_status ASC, la.id DESC LIMIT 300";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

// 统计卡：各审核状态条数（沿用同一归属条件，月份/学员筛选一并生效，保证卡片与下方列表口径一致）
$cntSql = "SELECT la.audit_status, COUNT(*) c
           FROM leave_apply la
           LEFT JOIN schedule s ON la.schedule_id = s.id
           WHERE {$memSql}";
$cntPrm = $memPrm;
if ($monthFilter !== '' && preg_match('/^\d{4}-\d{2}$/', $monthFilter)) {
    $cntSql .= " AND s.start_time>=? AND s.start_time<=?";
    $cntPrm[] = $monthFilter . '-01 00:00:00';
    $cntPrm[] = date('Y-m-t 23:59:59', strtotime($monthFilter . '-01'));
}
if ($stuFilter > 0) { $cntSql .= " AND la.student_id=?"; $cntPrm[] = $stuFilter; }
$cntSql .= " GROUP BY la.audit_status";
$cst = $pdo->prepare($cntSql);
$cst->execute($cntPrm);
$cnt = [0 => 0, 1 => 0, 2 => 0];
foreach ($cst->fetchAll(PDO::FETCH_ASSOC) as $r) { $cnt[(int)$r['audit_status']] = (int)$r['c']; }
$cntAll = $cnt[0] + $cnt[1] + $cnt[2];

// 筛选参数基串：统计卡点击后要带上一组同样的条件
$qsBase = [];
if ($monthFilter !== '' && preg_match('/^\d{4}-\d{2}$/', $monthFilter)) $qsBase['month'] = $monthFilter;
if ($stuFilter > 0) $qsBase['student_id'] = $stuFilter;
$link = function (array $extra) use ($qsBase) {
    $q = array_merge($qsBase, $extra);
    return site_url('coach/leave.php' . ($q ? '?' . http_build_query($q) : ''));
};

// 审核按钮的链接：带上当前筛选条件作为 back_*，审核完跳回来还停在原来那批数据上
$auditUrl = function (string $act, int $lid) use ($monthFilter, $statusFilter, $stuFilter) {
    $q = ['act' => $act, 'id' => $lid, 'csrf_token' => csrf_token()];
    if ($monthFilter !== '' && preg_match('/^\d{4}-\d{2}$/', $monthFilter)) $q['back_month'] = $monthFilter;
    if (in_array($statusFilter, ['0', '1', '2'], true)) $q['back_status'] = $statusFilter;
    if ($stuFilter > 0) $q['back_student_id'] = $stuFilter;
    return site_url('coach/leave_do.php?' . http_build_query($q));
};

// 待审条数（用于顶部提示"有 n 条待您处理"）
$waitNum = $cnt[0];

// PDF/列表里用到的学员姓名（用于筛选回显）
$stuName = '';
if ($stuFilter > 0) {
    $q = $pdo->prepare("SELECT name FROM student WHERE id=?");
    $q->execute([$stuFilter]);
    $stuName = (string)$q->fetchColumn();
}
?>
<div class="card">
    <h2>学员请假信息<?= $stuName !== '' ? ' · ' . xclean($stuName) : '' ?></h2>
<?= msg_html('coach.leave') ?>
    <?php if ($waitNum > 0): ?>
        <div class="msg warn">有 <b><?= $waitNum ?></b> 条请假申请等待处理，可直接在本页「通过 / 驳回」；处理结果会同步到学员的站内通知。</div>
    <?php endif; ?>
    <div class="msg info">仅展示与您有排课记录的学员的请假申请，您可以直接审核。多人班级中某位学员请假<b>不影响</b>其他学员上课与扣课时；已通过的学员在本次课不消耗课时。</div>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach/index.php') ?>">首页</a>
        <a href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m')) ?>">我的排课</a>
        <a href="<?= site_url('coach/my_students.php') ?>">我的学员</a>
        <a href="<?= site_url('coach/attendance.php?month=' . date('Y-m')) ?>">签到点名</a>
    </div>

    <div class="stat-row">
        <div class="stat-cell" style="width:25%">
            <a class="stat-box" href="<?= $link([]) ?>"><div class="num"><?= $cntAll ?></div><div class="lbl">全部申请</div></a>
        </div>
        <div class="stat-cell" style="width:25%">
            <a class="stat-box orange" href="<?= $link(['status' => 0]) ?>"><div class="num"><?= $cnt[0] ?></div><div class="lbl">待审核</div></a>
        </div>
        <div class="stat-cell" style="width:25%">
            <a class="stat-box green" href="<?= $link(['status' => 1]) ?>"><div class="num"><?= $cnt[1] ?></div><div class="lbl">已通过</div></a>
        </div>
        <div class="stat-cell" style="width:25%">
            <a class="stat-box red" href="<?= $link(['status' => 2]) ?>"><div class="num"><?= $cnt[2] ?></div><div class="lbl">已驳回</div></a>
        </div>
    </div>

    <form method="get" style="margin-bottom:8px">
        <input type="month" name="month" value="<?= xclean($monthFilter) ?>" style="width:auto;display:inline-block" title="按上课月份筛选">
        <select name="status" style="width:auto;display:inline-block">
            <option value="">全部状态</option>
            <option value="0" <?= $statusFilter === '0' ? 'selected' : '' ?>>待审核</option>
            <option value="1" <?= $statusFilter === '1' ? 'selected' : '' ?>>已通过</option>
            <option value="2" <?= $statusFilter === '2' ? 'selected' : '' ?>>已驳回</option>
        </select>
        <?php if ($stuFilter > 0): ?><input type="hidden" name="student_id" value="<?= $stuFilter ?>"><?php endif; ?>
        <button type="submit" class="small">查询</button>
        <a href="<?= site_url('coach/leave.php?status=0') ?>" class="btn small gray">只看待审</a>
        <a href="<?= site_url('coach/leave.php') ?>" class="btn small gray">重置</a>
        <?php if ($stuFilter > 0): ?>
            <a href="<?= site_url('coach/leave.php') ?>" class="btn small gray">查看全部学员</a>
        <?php endif; ?>
    </form>

    <div class="table-wrap"><table class="grid">
        <tr><th>申请时间</th><th>学员</th><th>上课时间</th><th>课程</th><th>请假原因</th><th>审核状态</th><th>审核人 / 时间</th><th style="width:130px">操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">该条件下暂无学员请假申请</td></tr>
        <?php else: foreach ($list as $r):
            $au = leave_audit_meta((int)$r['audit_status']);
            $clsSize = count(sched_id_list($r, 'student_ids', 'student_id'));
        ?>
            <tr>
                <td class="nowrap"><?= xclean($r['created_at']) ?></td>
                <td class="nowrap">
                    <?php if ((int)$r['student_id'] > 0): ?>
                        <a href="<?= site_url('coach/my_student.php?id=' . (int)$r['student_id']) ?>" title="查看该学员与您的排课档案"><?= xclean((string)$r['stu_name']) ?></a>
                    <?php else: ?>—<?php endif; ?>
                    <br><span style="color:#666;font-size:12px"><?= contact_link((string)$r['stu_phone']) ?></span>
                </td>
                <td class="nowrap"><?= xclean($r['start_time']) ?><br><span style="color:#666;font-size:12px">~ <?= xclean($r['end_time']) ?></span>
                    <?php if ($clsSize > 1): ?><br><span style="color:#999;font-size:12px">班级 <?= $clsSize ?> 人（仅本人请假）</span><?php endif; ?>
                </td>
                <td><?= xclean((string)$r['course_name']) ?></td>
                <td><?= xclean($r['reason']) ?></td>
                <td><span class="badge <?= $au[1] ?>"><?= xclean($au[0]) ?></span></td>
                <td class="nowrap"><?= xclean($r['audit_by']) !== '' ? xclean($r['audit_by']) : '—' ?>
                    <?= $r['audit_time'] ? '<br><span style="color:#666;font-size:12px">' . xclean($r['audit_time']) . '</span>' : '' ?>
                </td>
                <td class="nowrap">
                    <?php if ((int)$r['audit_status'] === 0): ?>
                        <a href="<?= $auditUrl('pass', (int)$r['id']) ?>" onclick="return confirm('确认通过该学员的请假申请？\n通过后该学员本次课不消耗课时<?= $clsSize > 1 ? '' : '，且该排课将被取消' ?>。')" class="btn small">通过</a>
                        <a href="<?= $auditUrl('reject', (int)$r['id']) ?>" onclick="return confirm('确认驳回该学员的请假申请？')" class="btn small red">驳回</a>
                    <?php else: ?>
                        <span style="color:#999">已处理</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div class="stat-foot">最多展示最近 300 条。已通过的学员在「签到点名」中自动免签、且本次课不扣课时；驳回后学员可重新提交申请。</div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
