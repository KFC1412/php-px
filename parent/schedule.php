<?php
// 家长端：孩子课表（按月，只读）
// 2026-12-10 新增
require_once __DIR__ . '/header.php';
$pdo = db();
$sid = (int)$pa['student_id'];

$monthGet = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthGet)) { $monthGet = date('Y-m'); }
$monthStart = $monthGet . '-01 00:00:00';
$monthEnd = date('Y-m-t 23:59:59', strtotime($monthStart));
$prevMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonth = date('Y-m', strtotime($monthStart . ' +1 month'));

$sql = "SELECT s.*, c.name AS course_name, ct.name AS court_name
          FROM schedule s
          LEFT JOIN course c ON s.course_id = c.id
          LEFT JOIN court ct ON s.court_id = ct.id
         WHERE (s.student_id = ? OR (',' || s.student_ids || ',') LIKE ?)
           AND s.start_time BETWEEN ? AND ?
         ORDER BY s.start_time ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute([$sid, '%,' . $sid . ',%', $monthStart, $monthEnd]);
$list = $stmt->fetchAll();

$statusText = [0 => '待上课', 1 => '已上完', 2 => '请假待审', 3 => '已取消', 4 => '上课中'];
$statusBadge = [0 => 'orange', 1 => 'green', 2 => 'blue', 3 => 'gray', 4 => 'red'];

// 出勤：一次批量取，避免每行一次查询
$attMap = [];
if ($list) {
    $ids = implode(',', array_map(function ($x) { return (int)$x['id']; }, $list));
    $aq = $pdo->prepare("SELECT schedule_id, status FROM attendance WHERE student_id=? AND schedule_id IN ($ids)");
    $aq->execute([$sid]);
    foreach ($aq->fetchAll() as $r) { $attMap[(int)$r['schedule_id']] = (int)$r['status']; }
}

$pageTitle = '孩子课表';
?>
<div class="card">
    <h2><?= xclean($pa['student_name']) ?>的课表 · <?= xclean($monthGet) ?></h2>
    <form method="get" style="margin-bottom:8px">
        <input type="month" name="month" value="<?= xclean($monthGet) ?>" style="width:auto;display:inline-block">
        <button type="submit" class="small">查询</button>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('parent/schedule.php?month=' . $prevMonth) ?>">‹ 上月</a>
        <a class="btn gray small" href="<?= site_url('parent/schedule.php?month=' . $nextMonth) ?>">下月 ›</a>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('parent/ics.php') ?>" title="下载 .ics 文件，用手机/电脑日历打开即可看到孩子的上课时间">导出到日历（.ics）</a>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:150px">时间</th><th>课程</th><th>场地</th><th style="width:100px">状态</th><th style="width:100px">出勤</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="5" style="color:#999;text-align:center">本月暂无排课</td></tr>
        <?php else: foreach ($list as $s):
            $atte = $attMap[(int)$s['id']] ?? -1;
            $attText = $atte === 1 ? '已签到' : ($atte === 0 ? '未签到' : '—');
            ?>
            <tr>
                <td><?= xclean($s['start_time']) ?></td>
                <td><?= xclean($s['course_name'] ?: '（未设置课程）') ?></td>
                <td><?= xclean($s['court_name'] ?: '—') ?></td>
                <td><span class="badge <?= $statusBadge[(int)$s['status']] ?? 'gray' ?>"><?= $statusText[(int)$s['status']] ?? '未知' ?></span></td>
                <td><?= $attText ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <p style="color:#888;font-size:12px;margin-top:8px">家长端为只读视图；如需请假或改课，请联系教练或机构前台。</p>
</div>
<?php require __DIR__ . '/footer.php'; ?>