<?php
// 管理员后台仪表盘 - 统计卡片+最近动态
require_once __DIR__ . '/header.php';
$pdo = db();

// 今日排课数
$todayStart = date('Y-m-d 00:00:00');
$todayEnd = date('Y-m-d 23:59:59');
$stmt = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE start_time BETWEEN ? AND ?");
$stmt->execute([$todayStart, $todayEnd]);
$todaySched = (int)$stmt->fetchColumn();

// 本月新增学员
$monthStart = date('Y-m-01 00:00:00');
$monthEnd = date('Y-m-t 23:59:59');
$stmt = $pdo->prepare("SELECT COUNT(*) FROM student WHERE created_at BETWEEN ? AND ?");
$stmt->execute([$monthStart, $monthEnd]);
$newStu = (int)$stmt->fetchColumn();

// 本月收入
$stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='缴费' AND created_at BETWEEN ? AND ?");
$stmt->execute([$monthStart, $monthEnd]);
$monthIncome = (float)$stmt->fetchColumn();

// 待审核请假
$leaveWait = (int)$pdo->query("SELECT COUNT(*) FROM leave_apply WHERE audit_status=0")->fetchColumn();

// 课时预警学员数（剩余<=5）
$lowLesson = (int)$pdo->query("SELECT COUNT(*) FROM student WHERE remain_lesson<=5 AND status=1")->fetchColumn();

// 最近动态：5条新增学员
$newStus = $pdo->query("SELECT id, name, phone, created_at FROM student ORDER BY id DESC LIMIT 5")->fetchAll();
// 最近5条缴费
$recentPay = $pdo->query("SELECT f.id, f.student_id, f.amount, f.type, f.created_at, s.name AS stu_name FROM finance f LEFT JOIN student s ON f.student_id=s.id ORDER BY f.id DESC LIMIT 5")->fetchAll();
// 最近5条排课（学员/教练按CSV多值列解析名称）
$recentSched = $pdo->query("SELECT sc.id, sc.start_time, sc.status, sc.student_id, sc.student_ids, sc.coach_id, sc.coach_ids FROM schedule sc ORDER BY sc.id DESC LIMIT 5")->fetchAll();

// 课时/流失预警人数（复用预警模块的判定口径，避免仪表盘与预警页两套标准）
require_once __DIR__ . '/alert_lib.php';
require_once __DIR__ . '/../lib/chart.php';
$alertRows  = alert_build($pdo, 14, 5, 30);
$alertTotal = count($alertRows);

// 近6个月缴费收入（仪表盘趋势图，纯 SVG 服务端生成）
$trendLabels = [];
$trendMap    = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime(date('Y-m-01') . ' -' . $i . ' month'));
    $trendLabels[] = (int)substr($m, 5, 2) . '月';
    $trendMap[$m]  = 0.0;
}
$st = $pdo->prepare("SELECT substr(created_at,1,7) AS m, COALESCE(SUM(amount),0) AS t FROM finance
    WHERE type='缴费' AND created_at >= ? GROUP BY m");
$st->execute([date('Y-m-01', strtotime(date('Y-m-01') . ' -5 month')) . ' 00:00:00']);
foreach ($st->fetchAll() as $r) { if (isset($trendMap[$r['m']])) $trendMap[$r['m']] = (float)$r['t']; }
$trendValues = array_values($trendMap);
$trendTotal  = array_sum($trendValues);

$curMonth = date('Y-m');
$today = date('Y-m-d');

// ---- 今日待办：聚合各处待处理事项，让管理员一进后台就知道该做什么 ----
$todos = [];
$tdAdd = function (string $label, int $n, string $url, string $cls = 'gray') use (&$todos) {
    if ($n > 0) $todos[] = compact('label', 'n', 'url', 'cls');
};
if (admin_can('finance')) {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM refund_apply WHERE status=0")->fetchColumn();
    $tdAdd('待审退费', $n, site_url('admin/refund.php'), 'red');
}
if (admin_can('ops')) {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM trial_book WHERE (status=0 OR status='') AND IFNULL(deleted_at,'')=''")->fetchColumn();
    $tdAdd('待跟进体验预约', $n, site_url('admin/trial_admin.php'), 'orange');
    $n = (int)$pdo->query("SELECT COUNT(*) FROM message WHERE is_read=0 AND IFNULL(deleted_at,'')=''")->fetchColumn();
    $tdAdd('未读留言', $n, site_url('admin/inbox.php'), 'blue');
}
if (admin_can('leave')) {
    $tdAdd('待审请假', (int)$leaveWait, site_url('admin/leave.php?status=0'), 'red');
}
if (admin_can('db')) {
    // 数据体检的严重项（课时为负 / 未来排课课时不足），复用同一判定口径
    $n = (int)$pdo->query("SELECT COUNT(*) FROM student WHERE IFNULL(deleted_at,'')='' AND remain_lesson<0")->fetchColumn();
    $n += (int)$pdo->query("SELECT COUNT(DISTINCT s.id) FROM schedule sc JOIN student s ON s.id=sc.student_id
        WHERE sc.start_time>='{$today} 00:00:00' AND sc.status IN (0,4) AND IFNULL(sc.deleted_at,'')='' AND s.remain_lesson<1")->fetchColumn();
    $tdAdd('数据异常（严重）', $n, site_url('admin/health_check.php'), 'red');
}

// 合同提醒：到期 / 课时不足 / 待签署超时（判定口径统一收敛在 lib/contract.php）
require_once __DIR__ . '/../lib/contract.php';
$ctAlerts = contract_alert_scan($pdo, 30, 3, 2);
$ctAlertCnt = count($ctAlerts);

// 自动备份校验失败告警（由 cron/maintain.php 写入，人工校验通过后自动清除）
$bakAlert = (string)(site_config('backup_alert') ?: '');
// 系统维护告警（由 cron/maintain.php 写入：备份失败 / 近24h PHP 错误超阈值；
// 下次维护运行若无新问题会自动清空 —— 告警只反映「最近一次维护发现的问题」）
$mtAlert = (string)(site_config('maintain_alert') ?: '');
?>
<?= msg_html('admin.index') ?>
<?php if ($bakAlert !== ''): ?>
<div class="msg warn" style="margin-bottom:10px">
    <b>备份校验异常</b>：<?= xclean($bakAlert) ?>
    　<a href="<?= site_url('admin/backup.php') ?>">去核验备份 ›</a>
</div>
<?php endif; ?>
<?php if ($mtAlert !== ''): ?>
<div class="msg warn" style="margin-bottom:10px">
    <b>系统维护告警</b>：<?= xclean($mtAlert) ?>
    　<a href="<?= site_url('admin/backup.php') ?>">去备份页 ›</a>
</div>
<?php endif; ?>
<!-- 快捷入口：把最常用的动作放在首屏，少点两次菜单 -->
<div class="quick">
    <a href="<?= site_url('admin/student.php?act=add') ?>">＋ 新增学员</a>
    <a href="<?= site_url('admin/schedule.php?act=add') ?>">＋ 新增排课</a>
    <a href="<?= site_url('admin/finance.php?act=pay') ?>">￥ 缴费录入</a>
    <a href="<?= site_url('admin/finance.php?act=refund') ?>">￥ 退费录入</a>
    <a href="<?= site_url('admin/leave.php?status=0') ?>">请假待审</a>
    <a href="<?= site_url('admin/lesson_log.php') ?>">课时流水</a>
    <a href="<?= site_url('admin/report.php') ?>">经营报表</a>
    <a href="<?= site_url('admin/coach_settle.php') ?>">课酬结算</a>
    <a href="<?= site_url('admin/alert.php') ?>">流失预警</a>
    <a href="<?= site_url('admin/review.php') ?>">课后点评</a>
    <a href="<?= site_url('admin/supervise.php') ?>">监管台账</a>
    <a href="<?= site_url('admin/recycle.php') ?>">回收站</a>
</div>

<!-- 统计卡全部可点：点数字直接进对应明细列表，并带上筛选条件 -->
<div class="stat-row">
    <div class="stat-cell" style="width:20%">
        <a class="stat-box" href="<?= site_url('admin/schedule.php?month=' . $curMonth . '&date=' . $today) ?>">
            <div class="num"><?= $todaySched ?></div><div class="lbl">今日排课</div>
        </a>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box green" href="<?= site_url('admin/student.php?created_month=' . $curMonth) ?>">
            <div class="num"><?= $newStu ?></div><div class="lbl">本月新增学员</div>
        </a>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box orange" href="<?= site_url('admin/finance.php?month=' . $curMonth) ?>">
            <div class="num">¥<?= number_format($monthIncome,0) ?></div><div class="lbl">本月收入</div>
        </a>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box red" href="<?= site_url('admin/leave.php?status=0') ?>">
            <div class="num"><?= $leaveWait ?></div><div class="lbl">待审核请假</div>
        </a>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box red" href="<?= site_url('admin/alert.php') ?>">
            <div class="num"><?= $alertTotal ?></div><div class="lbl">课时 / 流失预警</div>
        </a>
    </div>
</div>

<!-- 今日待办：一进后台就知道有哪些事要处理 -->
<div class="card" style="margin-top:12px">
    <h2>今日待办 <a class="more" href="<?= site_url('admin/inbox.php') ?>">消息中心 ›</a></h2>
    <?php if (!$todos): ?>
        <div style="color:#2e7d32;font-size:13px">✓ 暂无待处理事项。</div>
    <?php else: ?>
    <div style="display:flex;flex-wrap:wrap;gap:10px">
        <?php foreach ($todos as $td): ?>
            <a href="<?= $td['url'] ?>" style="display:inline-flex;align-items:center;gap:8px;padding:8px 14px;
               background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;text-decoration:none;color:inherit">
                <span class="badge <?= $td['cls'] ?>"><?= (int)$td['n'] ?></span>
                <span style="font-size:13px"><?= xclean($td['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>合同 / 课时提醒 <a class="more" href="<?= site_url('admin/contract.php') ?>">合同管理 ›</a></h2>
    <?php if (!$ctAlerts): ?>
        <div style="color:#2e7d32;font-size:13px">✓ 暂无到期、课时不足或超时未签的合同。</div>
    <?php else: ?>
        <div style="color:#888;font-size:12px;margin-bottom:6px">
            共 <?= $ctAlertCnt ?> 项需要处理（到期前 30 天内、剩余课时 ≤2、发出 3 天未签）
        </div>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:80px">类型</th><th style="width:150px">合同编号</th><th style="width:90px">学员</th><th>说明</th><th style="width:110px">操作</th></tr>
            <?php foreach (array_slice($ctAlerts, 0, 8) as $a): ?>
                <tr>
                    <td><span class="badge <?= $a['cls'] ?>"><?= xclean($a['type']) ?></span></td>
                    <td><a href="<?= site_url('admin/contract_view.php?id=' . $a['id']) ?>"><?= xclean($a['no']) ?></a></td>
                    <td><a href="<?= site_url('admin/student.php?act=view&id=' . $a['student_id']) ?>"><?= xclean($a['stu_name']) ?></a></td>
                    <td><?= xclean($a['text']) ?></td>
                    <td>
                        <a class="btn small gray" href="<?= site_url('admin/contract_view.php?id=' . $a['id']) ?>">查看合同</a>
                        <?php if ($a['type'] === '待签署' || $a['type'] === '过期' || $a['type'] === '将到期'): ?>
                            <a class="btn small" href="<?= site_url('admin/contract_edit.php?from=' . $a['id']) ?>">续签</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table></div>
        <?php if ($ctAlertCnt > 8): ?>
            <div style="margin-top:6px"><a href="<?= site_url('admin/contract.php?st=2') ?>">查看全部 <?= $ctAlertCnt ?> 项 ›</a></div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h2>近6个月缴费收入 <a class="more" href="<?= site_url('admin/report.php') ?>">查看经营报表 ›</a></h2>
    <?= chart_line($trendLabels, [
        ['name' => '缴费收入', 'color' => '#43a047', 'values' => $trendValues],
    ], ['height' => 190, 'area' => true]) ?>
    <div style="color:#888;font-size:12px">近 6 个月合计 ¥<?= number_format($trendTotal, 2) ?>；完整指标（出勤率、教练课时量、课程热度、收款方式）见经营报表。</div>
</div>

<div class="card">
    <h2>最近新增学员 <a class="more" href="<?= site_url('admin/student.php') ?>">查看全部 ›</a></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>姓名</th><th>手机号</th><th>注册时间</th></tr>
        <?php if (!$newStus): ?>
            <tr><td colspan="3" style="color:#999;text-align:center">暂无</td></tr>
        <?php else: foreach ($newStus as $s): ?>
            <tr>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . (int)$s['id']) ?>"><?= xclean($s['name']) ?></a></td>
                <td><?= xclean($s['phone']) ?></td>
                <td><?= xclean($s['created_at']) ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>最近缴费记录 <a class="more" href="<?= site_url('admin/finance.php?month=' . $curMonth) ?>">查看全部 ›</a></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>时间</th><th>学员</th><th>类型</th><th>金额</th></tr>
        <?php if (!$recentPay): ?>
            <tr><td colspan="4" style="color:#999;text-align:center">暂无</td></tr>
        <?php else: foreach ($recentPay as $r): ?>
            <tr>
                <td><?= xclean($r['created_at']) ?></td>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . (int)$r['student_id']) ?>"><?= xclean($r['stu_name']) ?></a></td>
                <td><span class="badge <?= $r['type']=='缴费'?'green':'red' ?>"><?= xclean($r['type']) ?></span></td>
                <td class="<?= $r['type']=='缴费'?'hl-green':'hl-red' ?>"><?= $r['type']=='缴费'?'+':'-' ?>¥<?= number_format($r['amount'],2) ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>最近排课记录 <a class="more" href="<?= site_url('admin/schedule.php?month=' . $curMonth) ?>">查看全部 ›</a></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>开始时间</th><th>学员</th><th>教练</th><th>状态</th></tr>
        <?php if (!$recentSched): ?>
            <tr><td colspan="4" style="color:#999;text-align:center">暂无</td></tr>
        <?php else: foreach ($recentSched as $r):
            $stMap = [0=>'待上课',1=>'已上完',2=>'请假待审',3=>'已取消',4=>'上课中'];
            $stCls = [0=>'orange',1=>'green',2=>'blue',3=>'gray',4=>'red'];
            ?>
            <tr>
                <td><a href="<?= site_url('admin/schedule.php?month=' . substr($r['start_time'],0,7) . '&date=' . substr($r['start_time'],0,10)) ?>"><?= xclean($r['start_time']) ?></a></td>
                <td><?= sched_names_links($pdo, sched_id_list($r, 'student_ids', 'student_id'), 'student') ?></td>
                <td><?= sched_names_links($pdo, sched_id_list($r, 'coach_ids', 'coach_id'), 'coach') ?></td>
                <td><span class="badge <?= $stCls[$r['status']] ?? 'gray' ?>"><?= $stMap[$r['status']] ?? '未知' ?></span></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<div class="card">
    <h2>可办结业 <a class="more" href="<?= site_url('admin/student.php') ?>">学员管理 ›</a></h2>
    <?php
    // 结业口径：课时已经用完 + 有生效合同 + 没有还没上的课 —— 三条同时满足才是「读完了」，
    // 只判课时会被「课时用完但还有补课没上」的学员误伤。
    $gradReady = $pdo->query("SELECT s.id, s.name FROM student s
        WHERE s.status=1 AND IFNULL(s.deleted_at,'')='' AND s.remain_lesson<=0
          AND EXISTS (SELECT 1 FROM contract c WHERE c.student_id=s.id AND c.status=2 AND IFNULL(c.deleted_at,'')='')
          AND NOT EXISTS (SELECT 1 FROM schedule sc WHERE sc.status IN (0,4) AND IFNULL(sc.deleted_at,'')=''
                          AND (sc.student_id=s.id OR (','||sc.student_ids||',') LIKE ('%,'||s.id||',%')))
        ORDER BY s.id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <?php if (!$gradReady): ?>
        <div class="msg info" style="margin:0">当前没有可办结业的学员（课时未用完、或还有未完成排课的学员不计入）。</div>
    <?php else: ?>
        <div class="msg info">课时已用完且没有待上课程，可以打印结业证明了。</div>
        <div class="table-wrap"><table class="grid">
            <tr><th>学员</th><th>操作</th></tr>
            <?php foreach ($gradReady as $g): ?>
            <tr>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . (int)$g['id']) ?>"><?= xclean((string)$g['name']) ?></a></td>
                <td>
                    <a class="btn small" target="_blank" href="<?= site_url('admin/print.php?type=cert&id=' . (int)$g['id']) ?>">打印结业证明</a>
                    <a class="btn small gray" href="<?= site_url('admin/contract_edit.php?student_id=' . (int)$g['id']) ?>">续签新合同</a>
                </td>
            </tr>
            <?php endforeach; ?>
        </table></div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/footer.php'; ?>
