<?php
// 教练端 - 我的排课（列表+按月份/状态筛选+开始/结束上课）
$pageTitle = '我的排课';
require __DIR__ . '/header.php';
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

$monthFilter = $_GET['month'] ?? date('Y-m');
$statusFilter = $_GET['status'] ?? '';
echo msg_html('coach.my_schedule');

// 4=上课中（开始上课后、结束上课前）
$stMap = [0 => '待上课', 1 => '已上完', 2 => '请假待审', 3 => '已取消', 4 => '上课中'];
$stCls = [0 => 'orange', 1 => 'green', 2 => 'blue', 3 => 'gray', 4 => 'red'];

$sql = "SELECT s.*, c.name AS course_name, ct.name AS court_name
    FROM schedule s
    LEFT JOIN course c ON s.course_id=c.id
    LEFT JOIN court ct ON s.court_id=ct.id
    WHERE (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?)";
$params = [$coachId, '%,' . $coachId . ',%'];

// 按月份过滤（开始时间在 monthFilter-01 ~ monthFilter-t 23:59:59）
$monthStart = $monthFilter . '-01 00:00:00';
$monthEnd = $monthFilter . '-' . date('t', strtotime($monthStart)) . ' 23:59:59';
$sql .= " AND s.start_time>=? AND s.start_time<=?";
$params[] = $monthStart;
$params[] = $monthEnd;

if (in_array($statusFilter, ['0','1','2','3','4'], true)) {
    $sql .= " AND s.status=?";
    $params[] = (int)$statusFilter;
}
$sql .= " ORDER BY s.start_time DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

// 考勤进度（一次性批量取，避免逐行查库）
require_once __DIR__ . '/../lib/attendance.php';
$attCnts = att_counts($pdo, array_column($list, 'id'));

// 本班学员的请假明细（一次性批量取）：schedule_id => [ student_id => 记录 ]
$leaveAll = sched_leave_all($pdo, array_column($list, 'id'));
// 统计卡用的「与我相关」请假条数（全量，不受上方月份/状态筛选影响）
$qIds = $pdo->prepare("SELECT id FROM schedule s WHERE (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?)");
$qIds->execute([$coachId, '%,' . $coachId . ',%']);
$mySchedIds = array_map('intval', $qIds->fetchAll(PDO::FETCH_COLUMN));
$leaveWaitNum = sched_leave_count($pdo, $mySchedIds, 0);
?>
<div class="card">
    <h2>我的排课</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach/index.php') ?>">首页</a>
        <a href="<?= site_url('coach/attendance.php?month=' . xclean($monthFilter)) ?>">签到点名</a>
        <a href="<?= site_url('coach/my_students.php') ?>">我的学员</a>
        <a href="<?= site_url('coach/leave.php' . ($leaveWaitNum > 0 ? '?status=0' : '')) ?>">学员请假<?= $leaveWaitNum > 0 ? '（待审 ' . $leaveWaitNum . '）' : '' ?></a>
        <a href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m') . '&status=0') ?>">只看待上课</a>
        <a href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m') . '&status=4') ?>">只看上课中</a>
    </div>
    <?php
        // 本页二维码地址：带上当前筛选条件，扫码后看到的排课与电脑上一致
        $qrParams = array_filter(['month' => $monthFilter, 'status' => $statusFilter], function ($v) { return $v !== ''; });
        $qrUrl = site_url('coach/my_schedule.php' . ($qrParams ? '?' . http_build_query($qrParams) : ''));
    ?>
    <div class="btnbar">
        <button type="button" class="small gray" onclick="qrPage(<?= htmlspecialchars(json_encode('我的排课', JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($qrUrl, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)">手机打开本页（二维码）</button>
        <a href="<?= site_url('coach/ics.php') ?>" class="btn small gray" title="下载 .ics 文件，用手机/电脑日历打开即可看到我的全部排课">导出到日历（.ics）</a>
    </div>
    <form method="get" style="margin-bottom:8px">
        <input type="month" name="month" value="<?= xclean($monthFilter) ?>" style="width:auto;display:inline-block">
        <select name="status" style="width:auto;display:inline-block">
            <option value="">全部状态</option>
            <?php foreach ($stMap as $k => $v): ?>
                <option value="<?= $k ?>" <?= $statusFilter===(string)$k?'selected':'' ?>><?= $v ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">查询</button>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr><th>开始时间</th><th>结束时间</th><th>课程</th><th>学员</th><th>场地</th><th>签到</th><th>状态</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">该条件下暂无排课</td></tr>
        <?php else: foreach ($list as $s):
            $memIds = sched_id_list($s, 'student_ids', 'student_id');
            $attTxt = att_count_text($attCnts[(int)$s['id']] ?? [], count($memIds));
        ?>
            <tr>
                <td><?= xclean($s['start_time']) ?></td>
                <td><?= xclean($s['end_time']) ?></td>
                <td><?= xclean($s['course_name']) ?></td>
                <td><?php
                    // 学员列：姓名后紧跟「该学员本次课的请假及审核状态」徽章（鼠标悬停可看请假原因）
                    $nmArr = sched_names($pdo, $memIds, 'student');
                    $lvArr = $leaveAll[(int)$s['id']] ?? [];
                    if (!$memIds) { echo '—'; } else {
                        $parts = [];
                        foreach ($memIds as $k => $mid) {
                            $t = xclean($nmArr[$k] ?? '已删除');
                            if (isset($lvArr[(int)$mid])) {
                                $au = leave_audit_meta((int)$lvArr[(int)$mid]['audit_status']);
                                $t .= ' <span class="badge ' . $au[1] . '" title="' . xclean($lvArr[(int)$mid]['reason'])
                                   . '（申请于 ' . xclean($lvArr[(int)$mid]['created_at']) . '）">' . xclean($au[0]) . '</span>';
                            }
                            $parts[] = $t;
                        }
                        echo implode('、', $parts);
                    }
                ?></td>
                <td><?= xclean($s['court_name']) ?></td>
                <td><?php if ((int)$s['status'] === 3): ?>—<?php else: ?><a href="<?= site_url('coach/attendance.php?id=' . (int)$s['id']) ?>"><?= xclean($attTxt) ?></a><?php endif; ?></td>
                <td><span class="badge <?= $stCls[$s['status']] ?? 'gray' ?>"><?= $stMap[$s['status']] ?? '?' ?></span></td>
                <td>
                    <?php if ($s['status'] === 0): ?>
                        <a href="<?= site_url('coach/schedule_do.php?act=start&id=' . (int)$s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认开始上课？')" class="btn small">开始上课</a>
                    <?php elseif ($s['status'] === 4): ?>
                        <a href="<?= site_url('coach/schedule_do.php?act=end&id=' . (int)$s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认结束上课？将自动为每位学员扣减 1 课时')" class="btn small">结束上课</a>
                    <?php endif; ?>
                    <?php if ((int)$s['status'] !== 3): ?>
                        <a href="<?= site_url('coach/attendance.php?id=' . (int)$s['id']) ?>" class="btn small gray">点名</a>
                    <?php else: ?>
                        <span style="color:#999">已取消</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<!-- 二维码：前端本地生成（static/js/qr-pack.js，合并包），不请求任何在线接口 -->
<script src="<?= site_url('static/js/qr-pack.js') ?>"></script>
<script>
function qrPage(title, url) {
    qrCode.modal(title, url, {
        tip: '扫码用手机打开本页（需登录本人账号）',
        filename: title,
        alt: title + '二维码'
    });
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
