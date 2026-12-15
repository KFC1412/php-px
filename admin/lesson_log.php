<?php
// 管理员课时流水查询 - 全部课时变动明细
require_once __DIR__ . '/header.php';
$pdo = db();

$studentId = (int)($_GET['student_id'] ?? 0);
$typeFilter = $_GET['type'] ?? '';
$monthGet = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthGet)) { $monthGet = date('Y-m'); }

$monthStart = $monthGet . '-01 00:00:00';
$monthEnd = date('Y-m-t 23:59:59', strtotime($monthStart));
$prevMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonth = date('Y-m', strtotime($monthStart . ' +1 month'));
$qTail = ($studentId > 0 ? '&student_id=' . $studentId : '') . ($typeFilter !== '' ? '&type=' . urlencode($typeFilter) : '');

$sql = "SELECT ll.*, s.name AS stu_name, s.phone AS stu_phone, sc.start_time AS sched_time,
               COUNT(*) OVER() AS __total
        FROM lesson_log ll
        LEFT JOIN student s ON ll.student_id = s.id
        LEFT JOIN schedule sc ON ll.schedule_id = sc.id
        WHERE ll.created_at BETWEEN ? AND ?";
$params = [$monthStart, $monthEnd];
if ($studentId > 0) { $sql .= " AND ll.student_id=?"; $params[] = $studentId; }
if ($typeFilter !== '') { $sql .= " AND ll.type=?"; $params[] = $typeFilter; }

// 总数与当页数据一次取回：COUNT(*) OVER() 是窗口函数（SQLite 3.28+）。
// 以前是「先 COUNT 全表 + 再取页」两条 SQL，流水涨到几万行时第一条就是一次多余的全表扫。
list($logPage, $logPer, $logOffset) = page_ctx(50);

$sql .= " ORDER BY ll.id DESC LIMIT " . (int)$logPer . " OFFSET " . (int)$logOffset;
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();
$logTotal = $list ? (int)$list[0]['__total'] : 0;
if (!$list && $logPage > 1) {
    // 页码越界时窗口函数拿不到行，退回一次 COUNT 让翻页条总数正确
    $countSql = "SELECT COUNT(*) FROM lesson_log ll WHERE ll.created_at BETWEEN ? AND ?";
    $countParams = [$monthStart, $monthEnd];
    if ($studentId > 0) { $countSql .= " AND ll.student_id=?"; $countParams[] = $studentId; }
    if ($typeFilter !== '') { $countSql .= " AND ll.type=?"; $countParams[] = $typeFilter; }
    $cs = $pdo->prepare($countSql);
    $cs->execute($countParams);
    $logTotal = (int)$cs->fetchColumn();
}

// 学员下拉
$students = $pdo->query("SELECT id,name FROM student ORDER BY name ASC")->fetchAll();
// 类型枚举
$types = ['续费','上课消耗','退费返还','管理员调整'];

// 锁定某个学员时，给出该学员在本页之外的关联入口
$stuRel = null;
if ($studentId > 0) {
    foreach ($students as $s) { if ((int)$s['id'] === $studentId) { $stuRel = $s; break; } }
}
?>
<div class="card">
    <h2>课时流水查询<?= $stuRel ? '（' . xclean($stuRel['name']) . '）' : '' ?></h2>
    <?php if ($stuRel): ?>
        <div class="rel">
            <b>该学员相关：</b>
            <a href="<?= site_url('admin/student.php?act=view&id=' . $studentId) ?>">学员档案</a>
            <a href="<?= site_url('admin/schedule.php?student_id=' . $studentId) ?>">排课记录</a>
            <a href="<?= site_url('admin/finance.php?act=pay&student_id=' . $studentId) ?>">录入缴费</a>
            <a href="<?= site_url('admin/leave.php?student_id=' . $studentId) ?>">请假申请</a>
            <a href="<?= site_url('admin/lesson_log.php') ?>">查看全部学员</a>
        </div>
    <?php endif; ?>
    <form method="get" style="margin-bottom:8px;">
        <input type="month" name="month" value="<?= xclean($monthGet) ?>" style="width:auto;display:inline-block">
        <select name="student_id" style="width:auto;display:inline-block">
            <option value="0">全部学员</option>
            <?php foreach ($students as $s): ?>
                <option value="<?= $s['id'] ?>" <?= $studentId===$s['id']?'selected':'' ?>><?= xclean($s['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="type" style="width:auto;display:inline-block">
            <option value="">全部类型</option>
            <?php foreach ($types as $t): ?>
                <option value="<?= $t ?>" <?= $typeFilter===$t?'selected':'' ?>><?= $t ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">查询</button>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('admin/lesson_log.php?month=' . $prevMonth . $qTail) ?>">‹ 上月</a>
        <a class="btn gray small" href="<?= site_url('admin/lesson_log.php?month=' . $nextMonth . $qTail) ?>">下月 ›</a>
        <a class="btn gray small" href="<?= site_url('admin/export.php?type=lesson&month=' . $monthGet) ?>">导出本月 CSV</a>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>时间</th><th>学员</th><th>关联排课</th><th>类型</th><th>变动</th><th>操作人</th><th>备注</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">该条件下暂无流水</td></tr>
        <?php else: foreach ($list as $l): ?>
            <tr>
                <td><?= (int)$l['id'] ?></td>
                <td><?= xclean($l['created_at']) ?></td>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . $l['student_id']) ?>"><?= xclean($l['stu_name']) ?></a><br><span style="color:#999;font-size:12px;"><?= xclean($l['stu_phone']) ?></span></td>
                <td><?php if ($l['sched_time']): ?><a href="<?= site_url('admin/schedule.php?month=' . substr($l['sched_time'],0,7) . '&date=' . substr($l['sched_time'],0,10)) ?>" title="查看当天的排课"><?= xclean($l['sched_time']) ?></a><?php else: ?><span style="color:#999">-</span><?php endif; ?></td>
                <td><span class="badge blue"><?= xclean($l['type']) ?></span></td>
                <td class="<?= $l['change_num']>=0?'hl-green':'hl-red' ?>"><?= $l['change_num']>=0?'+':'' ?><?= (int)$l['change_num'] ?></td>
                <td><?= xclean($l['created_by']) ?></td>
                <td><?= xclean($l['remark']) ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <?= pager_html($logTotal, $logPer, $logPage) ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
