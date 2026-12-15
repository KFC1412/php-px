<?php
// 管理员经营报表 - 收入/课时/出勤/教练课时量/课程热度/学员增长
// 全部图表由 lib/chart.php 服务端生成为内联 SVG（不引任何图表库/CDN）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/chart.php';
$pdo = db();

// ---------- 时间范围 ----------
$toMonth = $_GET['to'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $toMonth)) { $toMonth = date('Y-m'); }
$months = (int)($_GET['months'] ?? 12);
if ($months < 1) $months = 1;
if ($months > 36) $months = 36;

$toStart   = $toMonth . '-01';
$fromMonth = date('Y-m', strtotime($toStart . ' -' . ($months - 1) . ' month'));
$fromStart = $fromMonth . '-01';
$rangeStart = $fromStart . ' 00:00:00';
$rangeEnd   = date('Y-m-t 23:59:59', strtotime($toStart));

// 月份刻度（X 轴）
$monthKeys = [];
$cursor = $fromStart;
for ($i = 0; $i < $months; $i++) {
    $monthKeys[] = substr($cursor, 0, 7);
    $cursor = date('Y-m-d', strtotime($cursor . ' +1 month'));
}
$spanYears = substr($fromMonth, 0, 4) !== substr($toMonth, 0, 4);
$labels = [];
foreach ($monthKeys as $mk) {
    $labels[] = $spanYears ? substr($mk, 2, 2) . '/' . substr($mk, 5, 2) : (int)substr($mk, 5, 2) . '月';
}

// 上一个月（用于环比）
$prevToMonth    = date('Y-m', strtotime($toStart . ' -1 month'));
$prevStart      = $prevToMonth . '-01 00:00:00';
$prevEnd        = date('Y-m-t 23:59:59', strtotime($prevToMonth . '-01'));

/** 把 GROUP BY 结果转成「月份 => 值」的查表数组 */
function rep_index(array $rows, string $keyCol, string $valCol): array {
    $m = [];
    foreach ($rows as $r) { $m[$r[$keyCol]] = $r[$valCol]; }
    return $m;
}
/** 按月份刻度补齐数组（缺失月份补 0） */
function rep_fill(array $index, array $monthKeys): array {
    $out = [];
    foreach ($monthKeys as $mk) { $out[] = (float)($index[$mk] ?? 0); }
    return $out;
}
/** 环比百分比文案 */
function rep_mom(float $cur, float $prev): string {
    if ($prev == 0.0) return $cur > 0 ? '<span class="hl-green">新增</span>' : '<span style="color:#999">—</span>';
    $p = ($cur - $prev) / abs($prev) * 100;
    $cls = $p >= 0 ? 'hl-green' : 'hl-red';
    $sign = $p >= 0 ? '▲' : '▼';
    return '<span class="' . $cls . '">' . $sign . ' ' . number_format(abs($p), 1) . '%</span>';
}

// ---------- 1. 收入（按月） ----------
$st = $pdo->prepare("SELECT substr(created_at,1,7) AS m,
        COALESCE(SUM(CASE WHEN type='缴费' THEN amount ELSE 0 END),0) AS pay,
        COALESCE(SUM(CASE WHEN type='退费' THEN amount ELSE 0 END),0) AS ref
    FROM finance WHERE created_at BETWEEN ? AND ? GROUP BY m");
$st->execute([$rangeStart, $rangeEnd]);
$finRows = $st->fetchAll();
$paySeries = rep_fill(rep_index($finRows, 'm', 'pay'), $monthKeys);
$refSeries = rep_fill(rep_index($finRows, 'm', 'ref'), $monthKeys);

// 本期收入合计 + 环比
$st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN type='缴费' THEN amount ELSE 0 END),0),
                            COALESCE(SUM(CASE WHEN type='退费' THEN amount ELSE 0 END),0)
    FROM finance WHERE created_at BETWEEN ? AND ?");
$st->execute([$rangeStart, $rangeEnd]);
[$sumPay, $sumRef] = array_map('floatval', $st->fetch(PDO::FETCH_NUM));
$st->execute([$prevStart, $prevEnd]);
[$prevPay, $prevRef] = array_map('floatval', $st->fetch(PDO::FETCH_NUM));

// ---------- 2. 课时消耗（按月的上课人次） ----------
// 每位学员每完成一节课各扣 1 课时，所以「消耗课时合计」就等于「实际上课人次」
$st = $pdo->prepare("SELECT substr(created_at,1,7) AS m, COALESCE(SUM(-change_num),0) AS c
    FROM lesson_log WHERE type='上课消耗' AND created_at BETWEEN ? AND ? GROUP BY m");
$st->execute([$rangeStart, $rangeEnd]);
$attendSeries = rep_fill(rep_index($st->fetchAll(), 'm', 'c'), $monthKeys);
$sumAttend = array_sum($attendSeries);

$st->execute([$prevStart, $prevEnd]);
$prevAttend = (float)$st->fetchColumn();

// ---------- 3. 新购课时（续费）--------- 
$st = $pdo->prepare("SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE type='续费' AND created_at BETWEEN ? AND ?");
$st->execute([$rangeStart, $rangeEnd]);
$sumBuy = (float)$st->fetchColumn();

// ---------- 4. 新增学员（按月） ----------
$st = $pdo->prepare("SELECT substr(created_at,1,7) AS m, COUNT(*) AS c FROM student WHERE created_at BETWEEN ? AND ? GROUP BY m");
$st->execute([$rangeStart, $rangeEnd]);
$newStuSeries = rep_fill(rep_index($st->fetchAll(), 'm', 'c'), $monthKeys);
$sumNewStu = array_sum($newStuSeries);

$st->execute([$prevStart, $prevEnd]);
$prevNewStu = (float)$st->fetchColumn();

// 活跃学员（本期有过上课消耗的学员数）
$st = $pdo->prepare("SELECT COUNT(DISTINCT student_id) FROM lesson_log WHERE type='上课消耗' AND created_at BETWEEN ? AND ?");
$st->execute([$rangeStart, $rangeEnd]);
$activeStu = (int)$st->fetchColumn();

// ---------- 5. 出勤情况 ----------
// 口径：出勤率 = 已完成排课 / (已完成 + 已取消)。不含尚未开始或未标记的排课。
$st = $pdo->prepare("SELECT status, COUNT(*) AS c FROM schedule WHERE start_time BETWEEN ? AND ? GROUP BY status");
$st->execute([$rangeStart, $rangeEnd]);
$statusCnt = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0];
foreach ($st->fetchAll() as $r) { $statusCnt[(int)$r['status']] = (int)$r['c']; }
$doneCnt    = $statusCnt[1];
$cancelCnt  = $statusCnt[3];
$denom      = $doneCnt + $cancelCnt;
$attendRate = $denom > 0 ? round($doneCnt / $denom * 100, 1) : null;

$st = $pdo->prepare("SELECT COUNT(*) FROM leave_apply WHERE created_at BETWEEN ? AND ? AND audit_status=1");
$st->execute([$rangeStart, $rangeEnd]);
$leavePass = (int)$st->fetchColumn();

// 实际签到率：把 attendance（签到真源）接进报表，不再只看排课状态。
// 应到人次 = 本期「已上完」排课的学员数（多人班按 CSV 逐人计）；
// 实到人次 = 这些排课里签到状态为出勤(1)/迟到(2) 的记录数。
// 两者口径不同，所以与上面的「课程出勤率」并列展示，不互相替代。
$attReal = null; $attArrive = 0; $attShould = 0;
$st = $pdo->prepare("SELECT student_ids FROM schedule WHERE start_time BETWEEN ? AND ? AND status=1");
$st->execute([$rangeStart, $rangeEnd]);
foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $csv) {
    $ids = array_filter(array_map('intval', explode(',', (string)$csv)));
    $attShould += count(array_unique($ids));
}
if ($attShould > 0) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM attendance a JOIN schedule s ON a.schedule_id = s.id
        WHERE s.start_time BETWEEN ? AND ? AND a.status IN (1,2)");
    $st->execute([$rangeStart, $rangeEnd]);
    $attArrive = (int)$st->fetchColumn();
    if ($attArrive > $attShould) $attArrive = $attShould;   // 脏数据兜底，不出现 >100%
    $attReal = round($attArrive / $attShould * 100, 1);
}

// 出勤率按月趋势
$st = $pdo->prepare("SELECT substr(start_time,1,7) AS m,
        SUM(CASE WHEN status=1 THEN 1 ELSE 0 END) AS ok,
        SUM(CASE WHEN status=3 THEN 1 ELSE 0 END) AS cancel
    FROM schedule WHERE start_time BETWEEN ? AND ? GROUP BY m");
$st->execute([$rangeStart, $rangeEnd]);
$rateMap = [];
foreach ($st->fetchAll() as $r) {
    $d = (int)$r['ok'] + (int)$r['cancel'];
    $rateMap[$r['m']] = $d > 0 ? round((int)$r['ok'] / $d * 100, 1) : 0;
}
$rateSeries = rep_fill($rateMap, $monthKeys);

// ---------- 6. 支付方式构成（环形） ----------
$st = $pdo->prepare("SELECT pay_type, COALESCE(SUM(amount),0) AS t FROM finance
    WHERE type='缴费' AND created_at BETWEEN ? AND ? GROUP BY pay_type ORDER BY t DESC");
$st->execute([$rangeStart, $rangeEnd]);
$payTypeRows = $st->fetchAll();

// ---------- 7. 教练课时量（本期已完成排课，按 coach_ids 拆分） ----------
$st = $pdo->prepare("SELECT coach_id, coach_ids FROM schedule WHERE status=1 AND start_time BETWEEN ? AND ?");
$st->execute([$rangeStart, $rangeEnd]);
$coachLesson = [];
foreach ($st->fetchAll() as $r) {
    foreach (sched_id_list($r, 'coach_ids', 'coach_id') as $cid) {
        $coachLesson[$cid] = ($coachLesson[$cid] ?? 0) + 1;
    }
}
arsort($coachLesson);
$coachNames = sched_names($pdo, array_keys($coachLesson), 'coach');
$coachItems = [];
$idx = 0;
foreach ($coachLesson as $cid => $cnt) {
    $coachItems[] = [
        'label' => $coachNames[$idx] ?? ('#' . $cid),
        'value' => $cnt,
        'sub'   => $cnt . ' 课时',
        'color' => CHART_COLORS[0],
    ];
    $idx++;
}
$coachItems = array_slice($coachItems, 0, 10);

// ---------- 8. 课程热度（本期已完成排课的课时数 + 报名学员人次） ----------
$st = $pdo->prepare("SELECT sc.course_id, sc.student_ids, sc.student_id, c.name AS cname
    FROM schedule sc LEFT JOIN course c ON c.id = sc.course_id
    WHERE sc.status=1 AND sc.start_time BETWEEN ? AND ?");
$st->execute([$rangeStart, $rangeEnd]);
$courseLesson = [];   // course_id => ['name'=>, 'cnt'=>, 'stu'=>]
foreach ($st->fetchAll() as $r) {
    $cid = (int)$r['course_id'];
    if (!isset($courseLesson[$cid])) {
        $courseLesson[$cid] = ['name' => $r['cname'] ?: ('#' . $cid), 'cnt' => 0, 'stu' => 0];
    }
    $courseLesson[$cid]['cnt']++;
    $courseLesson[$cid]['stu'] += count(sched_id_list($r, 'student_ids', 'student_id'));
}
uasort($courseLesson, function ($a, $b) { return $b['cnt'] <=> $a['cnt']; });
$courseItems = [];
foreach (array_slice($courseLesson, 0, 8, true) as $cid => $v) {
    $courseItems[] = [
        'label' => $v['name'],
        'value' => $v['cnt'],
        'sub'   => $v['cnt'] . ' 课时 / ' . $v['stu'] . ' 人次',
        'color' => CHART_COLORS[1],
    ];
}

// ---------- 9. 派生指标 ----------
$st = $pdo->prepare("SELECT COUNT(*) FROM finance WHERE type='缴费' AND created_at BETWEEN ? AND ?");
$st->execute([$rangeStart, $rangeEnd]);
$payCnt = (int)$st->fetchColumn();
$avgOrder = $payCnt > 0 ? $sumPay / $payCnt : 0;      // 平均客单价
$avgUnit  = $sumBuy > 0 ? $sumPay / $sumBuy : 0;      // 平均单课时价
$avgLesson = $sumNewStu > 0 ? round($sumBuy / $sumNewStu, 1) : 0;  // 人均购课

$rangeLabel = $fromMonth . ' ~ ' . $toMonth;
?>
<div class="rel">
    <b>相关页面：</b>
    <a href="<?= site_url('admin/finance.php?month=' . $toMonth) ?>">财务管理</a>
    <a href="<?= site_url('admin/lesson_log.php?month=' . $toMonth) ?>">课时流水</a>
    <a href="<?= site_url('admin/schedule.php?month=' . $toMonth) ?>">排课管理</a>
    <a href="<?= site_url('admin/coach_settle.php?month=' . $toMonth) ?>">课酬结算</a>
    <a href="<?= site_url('admin/alert.php') ?>">流失预警</a>
</div>

<div class="card">
    <h2>经营报表</h2>
    <div class="btnbar" style="margin-top:0">
        <span style="color:#666;font-size:13px;margin-right:8px">统计区间：<b><?= xclean($rangeLabel) ?></b>（共 <?= $months ?> 个月）</span>
        <a class="btn gray small" href="<?= site_url('admin/export.php?type=attendance&month=' . $toMonth) ?>">导出<?= xclean($toMonth) ?>签到明细 CSV</a>
        <a class="btn gray small" href="<?= site_url('admin/export.php?type=finance&month=' . $toMonth) ?>">导出<?= xclean($toMonth) ?>财务流水 CSV</a>
        <a class="btn gray small" href="<?= site_url('admin/export.php?type=lesson&month=' . $toMonth) ?>">导出<?= xclean($toMonth) ?>课时流水 CSV</a>
    </div>
    <form method="get">
        截止月份 <input type="month" name="to" value="<?= xclean($toMonth) ?>" style="width:auto;display:inline-block">
        区间
        <select name="months" style="width:auto;display:inline-block">
            <?php foreach ([6 => '近 6 个月', 12 => '近 12 个月', 24 => '近 24 个月', 36 => '近 36 个月'] as $k => $v): ?>
                <option value="<?= $k ?>" <?= $months === $k ? 'selected' : '' ?>><?= $v ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">查询</button>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('admin/report.php?months=12') ?>">回到近12月</a>
    </form>
</div>

<!-- KPI 卡：全部可点，点进对应明细列表 -->
<div class="stat-row">
    <div class="stat-cell" style="width:25%">
        <a class="stat-box green" href="<?= site_url('admin/finance.php?month=' . $toMonth . '&type=缴费') ?>">
            <div class="num">¥<?= chart_val($sumPay) ?></div>
            <div class="lbl">本期缴费收入</div>
        </a>
        <div class="stat-foot">环比 <?= rep_mom($sumPay, $prevPay) ?></div>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box red" href="<?= site_url('admin/finance.php?month=' . $toMonth . '&type=退费') ?>">
            <div class="num">¥<?= chart_val($sumRef) ?></div>
            <div class="lbl">本期退费</div>
        </a>
        <div class="stat-foot">净收入 <b>¥<?= chart_val($sumPay - $sumRef) ?></b></div>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box" href="<?= site_url('admin/lesson_log.php?month=' . $toMonth . '&type=上课消耗') ?>">
            <div class="num"><?= chart_val($sumAttend) ?></div>
            <div class="lbl">上课人次（消课）</div>
        </a>
        <div class="stat-foot">环比 <?= rep_mom($sumAttend, $prevAttend) ?></div>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box orange" href="<?= site_url('admin/student.php?created_month=' . $toMonth) ?>">
            <div class="num"><?= chart_val($sumNewStu) ?></div>
            <div class="lbl">本期新增学员</div>
        </a>
        <div class="stat-foot">环比 <?= rep_mom($sumNewStu, $prevNewStu) ?></div>
    </div>
</div>

<div class="stat-row">
    <div class="stat-cell" style="width:20%">
        <a class="stat-box purple" href="<?= site_url('admin/schedule.php?month=' . $toMonth . '&status=1') ?>">
            <div class="num"><?= $attendRate === null ? '—' : $attendRate . '%' ?></div>
            <div class="lbl">课程出勤率</div>
        </a>
        <div class="stat-foot">已完成 <?= $doneCnt ?> / 取消 <?= $cancelCnt ?></div>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box green" href="<?= site_url('coach/attendance.php?month=' . $toMonth) ?>">
            <div class="num"><?= $attReal === null ? '—' : $attReal . '%' ?></div>
            <div class="lbl">实际签到率</div>
        </a>
        <div class="stat-foot">实到 <?= $attArrive ?> / 应到 <?= $attShould ?> 人次</div>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box" href="<?= site_url('admin/lesson_log.php?month=' . $toMonth . '&type=续费') ?>">
            <div class="num"><?= chart_val($sumBuy) ?></div>
            <div class="lbl">本期新购课时</div>
        </a>
        <div class="stat-foot">人均 <b><?= $avgLesson ?></b> 课时</div>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box" href="<?= site_url('admin/lesson_log.php?month=' . $toMonth . '&type=上课消耗') ?>">
            <div class="num"><?= $activeStu ?></div>
            <div class="lbl">本期活跃学员</div>
        </a>
        <div class="stat-foot">有过上课记录的学员数</div>
    </div>
    <div class="stat-cell" style="width:20%">
        <a class="stat-box green" href="<?= site_url('admin/finance.php?month=' . $toMonth) ?>">
            <div class="num">¥<?= chart_val($avgUnit, 2) ?></div>
            <div class="lbl">平均单课时价</div>
        </a>
        <div class="stat-foot">客单价 ¥<?= chart_val($avgOrder, 2) ?>（<?= $payCnt ?> 笔）</div>
    </div>
</div>

<div class="card">
    <h2>收入趋势 <a class="more" href="<?= site_url('admin/finance.php?month=' . $toMonth) ?>">前往财务明细 ›</a></h2>
    <?= chart_line($labels, [
        ['name' => '缴费收入', 'color' => '#43a047', 'values' => $paySeries],
        ['name' => '退费金额', 'color' => '#c62828', 'values' => $refSeries],
    ], ['area' => true, 'height' => 240]) ?>
    <div style="color:#888;font-size:12px">口径：按财务记录的写入月份归集；「缴费收入」绿色、「退费金额」红色。悬停数据点可看到所属序列。</div>
</div>

<div class="card">
    <h2>上课人次与新增学员</h2>
    <?= chart_bar($labels, [
        ['name' => '上课人次', 'color' => '#1565c0', 'values' => $attendSeries],
        ['name' => '新增学员', 'color' => '#fb8c00', 'values' => $newStuSeries],
    ], ['height' => 230]) ?>
    <div style="color:#888;font-size:12px">口径：上课人次 = 当月「上课消耗」流水累计扣减的课时数（每位学员每完成一节课各扣 1 课时）。</div>
</div>

<div class="card">
    <h2>出勤率趋势 <a class="more" href="<?= site_url('admin/schedule.php?month=' . $toMonth) ?>">查看排课记录 ›</a></h2>
    <?= chart_line($labels, [
        ['name' => '出勤率(%)', 'color' => '#1565c0', 'values' => $rateSeries],
    ], ['height' => 200]) ?>
    <div style="color:#888;font-size:12px">口径：出勤率 = 已完成排课 ÷（已完成 + 已取消）。尚未开始或未标记的排课不计入分母；本期通过审核的请假共 <?= $leavePass ?> 次。实际签到率来自签到表，两者口径不同不可互换。</div>
</div>

<div class="card">
    <h2>教练课时量排行 <a class="more" href="<?= site_url('admin/coach_settle.php?month=' . $toMonth) ?>">前往课酬结算 ›</a></h2>
    <?php if ($coachItems): ?>
        <?= chart_hbar($coachItems, ['barColor' => '#7b77dd', 'title' => '教练课时量排行']) ?>
        <div style="color:#888;font-size:12px">口径：统计本月区间内状态为「已完成」的排课；一条排课有多位教练时，每位参与教练各计 1 课时。</div>
    <?php else: ?>
        <?= chart_empty('本期暂无已完成的排课') ?>
    <?php endif; ?>
</div>

<div class="card">
    <h2>课程热度</h2>
    <?php if ($courseItems): ?>
        <?= chart_hbar($courseItems, ['barColor' => '#1d9e75', 'labelW' => 130, 'valW' => 150, 'title' => '课程热度']) ?>
        <div style="color:#888;font-size:12px">口径：按已完成的排课数（课时）排行，人次 = 各次排课的报名学员数之和。</div>
    <?php else: ?>
        <?= chart_empty('本期暂无已完成的排课') ?>
    <?php endif; ?>
</div>

<div class="card">
    <h2>收款方式构成</h2>
    <?php if ($payTypeRows):
        $donut = [];
        foreach ($payTypeRows as $i => $r) {
            $donut[] = ['label' => $r['pay_type'] ?: '未填写', 'value' => (float)$r['t'], 'color' => CHART_COLORS[$i % count(CHART_COLORS)]];
        } ?>
        <?= chart_donut($donut, ['centerLabel' => '缴费合计', 'center' => chart_num($sumPay), 'dec' => 0, 'title' => '收款方式构成']) ?>
        <div style="color:#888;font-size:12px">口径：本期缴费金额按「支付方式」字段分组，右侧显示金额与占比。</div>
    <?php else: ?>
        <?= chart_empty('本期暂无缴费记录') ?>
    <?php endif; ?>
</div>

<div class="card">
    <h2>指标口径说明</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:150px">指标</th><th>计算方式</th></tr>
        <tr><td>本期缴费收入</td><td>统计区间内 <code>finance</code> 中 <code>type='缴费'</code> 的金额合计</td></tr>
        <tr><td>上课人次（消课）</td><td>统计区间内 <code>lesson_log</code> 中 <code>type='上课消耗'</code> 的扣减课时合计（每人每节课扣 1）</td></tr>
        <tr><td>课程出勤率</td><td>已完成排课 ÷（已完成 + 已取消）；未开始、未标记的排课不计入</td></tr>
        <tr><td>实际签到率</td><td><code>attendance</code> 中出勤(1)+迟到(2) 的签到记录数 ÷ 本期「已上完」排课的应到人次（多人班逐人计）。与上一行口径不同：前者看课程是否正常开课，后者看学员是否真的到场</td></tr>
        <tr><td>本期新购课时</td><td>统计区间内 <code>lesson_log</code> 中 <code>type='续费'</code> 的增加课时合计</td></tr>
        <tr><td>平均单课时价</td><td>本期缴费金额 ÷ 本期新购课时；<b>客单价</b> = 本期缴费金额 ÷ 缴费笔数</td></tr>
        <tr><td>教练课时量</td><td>已完成排课数；一条排课含多位教练时每位各计 1 课时（同时授课算各自一节）</td></tr>
        <tr><td>环比</td><td>与「截止月份的上一个月」对比，即 <?= xclean($toMonth) ?> 对比 <?= xclean($prevToMonth) ?></td></tr>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
