<?php
// 教练中心首页 - 今日/本周排课统计+待上课列表+休假提示
$pageTitle = '教练中心首页';
require __DIR__ . '/header.php';
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

// 休假提示
$warnText = $_SESSION['coach_warn'] ?? '';
if ($warnText !== '') { unset($_SESSION['coach_warn']); echo msg_raw($warnText, 'warn'); }

// 统计：今日/本周/本月排课数（按教练归属匹配：coach_id 或 coach_ids CSV 列）
$today = date('Y-m-d');
$weekStart = date('Y-m-d', strtotime('monday this week'));
$weekEnd = date('Y-m-d', strtotime('sunday this week 23:59:59'));
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t 23:59:59');
$memSql = "(coach_id=? OR (',' || coach_ids || ',') LIKE ?)";
$memPrm = [$coachId, '%,' . $coachId . ',%'];

$cntToday = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE {$memSql} AND start_time LIKE ? AND status<>3");
$cntToday->execute(array_merge($memPrm, [$today . '%'])); $todayNum = (int)$cntToday->fetchColumn();

$cntWeek = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE {$memSql} AND start_time>=? AND end_time<=? AND status<>3");
$cntWeek->execute(array_merge($memPrm, [$weekStart . ' 00:00:00', $weekEnd])); $weekNum = (int)$cntWeek->fetchColumn();

// 本月「已完成课时」——必须与结算口径一致（admin/coach_settle_lib.php 只结算 status=1 的已上完课）。
// 以前这里用 status<>3，把请假待审(2)、未上课(0)也算成课时，教练看到的数和结算单上的数永远不一样。
$cntMonth = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE {$memSql} AND start_time>=? AND end_time<=? AND status=1");
$cntMonth->execute(array_merge($memPrm, [$monthStart . ' 00:00:00', $monthEnd . ' 23:59:59'])); $monthDoneNum = (int)$cntMonth->fetchColumn();

// 本月计划排课（含未上、请假待审，不含已取消）——只作参考，不参与结算
$cntPlan = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE {$memSql} AND start_time>=? AND end_time<=? AND status<>3");
$cntPlan->execute(array_merge($memPrm, [$monthStart . ' 00:00:00', $monthEnd . ' 23:59:59'])); $monthNum = (int)$cntPlan->fetchColumn();

// 不同状态课次数
$cntWait = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE {$memSql} AND status=0 AND start_time>?");
$cntWait->execute(array_merge($memPrm, [date('Y-m-d H:i:s')])); $waitNum = (int)$cntWait->fetchColumn();

// 上课中数量（已开始、未结束）
$cntDoing = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE {$memSql} AND status=4");
$cntDoing->execute($memPrm); $doingNum = (int)$cntDoing->fetchColumn();

// 与我相关排课的学员请假：待审 / 已通过（供统计卡与列表徽章）
$qMyIds = $pdo->prepare("SELECT id FROM schedule s WHERE {$memSql}");
$qMyIds->execute($memPrm);
$myIds = array_map('intval', $qMyIds->fetchAll(PDO::FETCH_COLUMN));
$leaveWaitNum = sched_leave_count($pdo, $myIds, 0);
$leavePassNum = sched_leave_count($pdo, $myIds, 1);

// 待上课/上课中列表（最近10节，未取消且未结束）
$future = $pdo->prepare("SELECT s.*, c.name AS course_name, ct.name AS court_name
    FROM schedule s
    LEFT JOIN course c ON s.course_id=c.id
    LEFT JOIN court ct ON s.court_id=ct.id
    WHERE (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?) AND s.status IN (0,4) AND s.end_time>?
    ORDER BY s.start_time ASC LIMIT 10");
$future->execute([$coachId, '%,' . $coachId . ',%', date('Y-m-d H:i:s')]);
$futureList = $future->fetchAll();
// 这批排课的学员请假明细（学员级请假：某人请假不影响其他学员）
$futureLeave = sched_leave_all($pdo, array_column($futureList, 'id'));

$stMap = [0 => '待上课', 1 => '已上完', 2 => '请假待审', 3 => '已取消', 4 => '上课中'];
$stCls = [0 => 'orange', 1 => 'green', 2 => 'blue', 3 => 'gray', 4 => 'red'];
?>
<div class="card">
    <h2>欢迎回来，<?= xclean($cch['name']) ?> 教练</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m')) ?>">我的排课</a>
        <a href="<?= site_url('coach/my_students.php') ?>">我的学员</a>
        <a href="<?= site_url('coach/leave.php' . ($leaveWaitNum > 0 ? '?status=0' : '')) ?>">学员请假<?= $leaveWaitNum > 0 ? '（待审 ' . $leaveWaitNum . '）' : '' ?></a>
        <a href="<?= site_url('coach/attendance.php?month=' . date('Y-m')) ?>">签到点名</a>
        <a href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m') . '&status=0') ?>">只看待上课</a>
    </div>
    <div class="stat-row">
        <div class="stat-cell" style="width:16.66%">
            <a class="stat-box" href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m')) ?>"><div class="num"><?= $todayNum ?></div><div class="lbl">今日排课</div></a>
        </div>
        <div class="stat-cell" style="width:16.66%">
            <a class="stat-box green" href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m')) ?>"><div class="num"><?= $weekNum ?></div><div class="lbl">本周排课</div></a>
        </div>
        <div class="stat-cell" style="width:16.66%">
            <a class="stat-box orange" href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m') . '&status=1') ?>"><div class="num"><?= $monthDoneNum ?></div><div class="lbl">本月已完成</div></a>
        </div>
        <div class="stat-cell" style="width:16.66%">
            <a class="stat-box" href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m')) ?>"><div class="num"><?= $monthNum ?></div><div class="lbl">本月计划排课</div></a>
        </div>
        <div class="stat-cell" style="width:16.66%">
            <a class="stat-box red" href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m') . '&status=0') ?>"><div class="num"><?= $waitNum ?></div><div class="lbl">待上课数</div></a>
        </div>
        <div class="stat-cell" style="width:16.66%">
            <a class="stat-box red" href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m') . '&status=4') ?>"><div class="num"><?= $doingNum ?></div><div class="lbl">上课中</div></a>
        </div>
        <div class="stat-cell" style="width:16.66%">
            <a class="stat-box purple" href="<?= site_url('coach/leave.php' . ($leaveWaitNum > 0 ? '?status=0' : '')) ?>"><div class="num"><?= $leaveWaitNum ?></div><div class="lbl">请假待审</div></a>
        </div>
    </div>
</div>

<div class="card">
    <h2>待上课 / 上课中（最近10节） <a class="more" href="<?= site_url('coach/my_schedule.php?month=' . date('Y-m')) ?>">查看全部 ›</a></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>开始时间</th><th>结束时间</th><th>课程</th><th>学员</th><th>场地</th><th>状态</th><th>操作</th></tr>
        <?php if (!$futureList): ?>
            <tr><td colspan="7" style="color:#999;text-align:center">近期暂无待上课</td></tr>
        <?php else: foreach ($futureList as $s):
            $fMem = sched_id_list($s, 'student_ids', 'student_id');
            $fLv  = $futureLeave[(int)$s['id']] ?? [];
        ?>
            <tr>
                <td class="nowrap"><a href="<?= site_url('coach/my_schedule.php?month=' . substr($s['start_time'],0,7)) ?>" title="在我的排课中定位"><?= xclean($s['start_time']) ?></a></td>
                <td class="nowrap"><?= xclean($s['end_time']) ?></td>
                <td><?= xclean($s['course_name']) ?></td>
                <td><?php
                    // 学员名后紧跟请假与审核状态徽章，便于上课前掌握到课情况
                    if (!$fMem) { echo '—'; } else {
                        $nms = sched_names($pdo, $fMem, 'student');
                        $ps = [];
                        foreach ($fMem as $k => $mid) {
                            $t = xclean($nms[$k] ?? '已删除');
                            if (isset($fLv[(int)$mid])) {
                                $au = leave_audit_meta((int)$fLv[(int)$mid]['audit_status']);
                                $t .= ' <span class="badge ' . $au[1] . '" title="' . xclean($fLv[(int)$mid]['reason']) . '">' . xclean($au[0]) . '</span>';
                            }
                            $ps[] = $t;
                        }
                        echo implode('、', $ps);
                    }
                ?></td>
                <td><?= xclean($s['court_name']) ?></td>
                <td><span class="badge <?= $stCls[$s['status']] ?? 'gray' ?>"><?= $stMap[$s['status']] ?? '?' ?></span></td>
                <td>
                    <?php if ($s['status'] === 0): ?>
                        <a href="<?= site_url('coach/schedule_do.php?act=start&id=' . (int)$s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认开始上课？')" class="btn small">开始上课</a>
                    <?php elseif ($s['status'] === 4): ?>
                        <a href="<?= site_url('coach/schedule_do.php?act=end&id=' . (int)$s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认结束上课？将自动为每位学员扣减 1 课时')" class="btn small">结束上课</a>
                    <?php else: ?>
                        <span style="color:#999">-</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
