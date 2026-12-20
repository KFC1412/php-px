<?php
// 管理员课时/流失预警 - 找出课时不足、已透支、久未上课、买了课却从未开始的学员
// CSV 导出必须在 require header.php 之前处理（header 输出后无法再发响应头）
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

$lostDays = (int)($_GET['lost_days'] ?? 14);
$lowTh    = (int)($_GET['low'] ?? 5);
$idleDays = (int)($_GET['idle_days'] ?? 30);
$tag      = (string)($_GET['tag'] ?? '');
if (!in_array($tag, ['', 'owe', 'low', 'lost', 'idle'], true)) $tag = '';

require_once __DIR__ . '/alert_lib.php';

$allRows = alert_build($pdo, $lostDays, $lowTh, $idleDays);

// 按标签统计（用于统计卡）
$tagCount = ['owe' => 0, 'low' => 0, 'lost' => 0, 'idle' => 0];
foreach ($allRows as $r) {
    foreach ($r['tags'] as $t) { $tagCount[$t] = ($tagCount[$t] ?? 0) + 1; }
}

// 当前筛选后展示的行
$rows = $tag === ''
    ? $allRows
    : array_filter($allRows, function ($r) use ($tag) { return in_array($tag, $r['tags'], true); });

// 查询参数字符串（筛选与通知都沿用同一套阈值）
$qsBase = 'lost_days=' . $lostDays . '&low=' . $lowTh . '&idle_days=' . $idleDays;
$qs     = $qsBase . ($tag !== '' ? '&tag=' . $tag : '');

// ---------- CSV 导出 ----------
if (($_GET['act'] ?? '') === 'export') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student_alert_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['学员', '手机号', '剩余课时', '累计上课(节)', '最后上课日', '距今天数', '预警标签', '注册时间']);
    $safe = function ($v) {
        $v = (string)$v;
        return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v;
    };
    foreach ($rows as $r) {
        $labels = [];
        foreach ($r['tags'] as $t) { $labels[] = alert_tag_meta($t)[0]; }
        fputcsv($out, [
            $safe($r['name']), $safe($r['phone']), $r['remain'], $r['cnt'],
            $r['last'] !== '' ? $r['last'] : '从未上课',
            $r['days'] === null ? '—' : $r['days'],
            implode('/', $labels), $r['created_at'],
        ]);
    }
    fclose($out);
    log_operation('预警名单导出', '导出学员预警名单，共 ' . count($rows) . ' 人（' . ($tag !== '' ? alert_tag_meta($tag)[0] : '全部标签') . '）');
    exit;
}

require_once __DIR__ . '/header.php';

?>
<div class="rel">
    <b>相关页面：</b>
    <a href="<?= site_url('admin/report.php') ?>">经营报表</a>
    <a href="<?= site_url('admin/student.php?status=1') ?>">在读学员</a>
    <a href="<?= site_url('admin/lesson_log.php') ?>">课时流水</a>
    <a href="<?= site_url('admin/finance.php?type=缴费') ?>">缴费记录</a>
</div>

<div class="card">
    <h2>学员课时 / 流失预警</h2>
<?= msg_html('admin.alert') ?>
    <form method="get">
        <input type="hidden" name="tag" value="<?= xclean($tag) ?>">
        流失阈值
        <input type="number" name="lost_days" min="1" max="365" value="<?= $lostDays ?>" style="width:70px;display:inline-block"> 天未上课
        <span style="margin:0 8px"></span>
        课时不足阈值 ≤
        <input type="number" name="low" min="0" max="200" value="<?= $lowTh ?>" style="width:70px;display:inline-block"> 课时
        <span style="margin:0 8px"></span>
        未开课阈值 ≥
        <input type="number" name="idle_days" min="1" max="365" value="<?= $idleDays ?>" style="width:70px;display:inline-block"> 天
        <button type="submit" class="small">重新分析</button>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('admin/alert.php') ?>">恢复默认</a>
        <a class="btn gray small" href="<?= site_url('admin/alert.php?act=export&' . $qs) ?>">导出 CSV</a>
    </form>
    <div style="color:#888;font-size:12px;margin-top:8px">
        口径：只看状态为「启用」的在读学员。累计上课与最后上课日来自状态为「已完成」的排课（多人班级中的每位学员各计一次）。
        「课时不足」含<b>刚好用完（剩余 0）</b>这种情况，前提是上过至少一节课（从未买过课的不会误报）；
        「流失风险」不要求还有剩余课时 —— 课时用完后再没来，正是最需要挽回的一类；
        「长期未开课」指注册已满阈值天数、已购课时但从未完成过任何一节课。
    </div>
</div>

<div class="stat-row">
    <div class="stat-cell" style="width:25%">
        <a class="stat-box red" href="<?= site_url('admin/alert.php?' . $qsBase . '&tag=owe') ?>">
            <div class="num"><?= (int)$tagCount['owe'] ?></div><div class="lbl">课时亏空</div>
        </a>
        <div class="stat-foot">剩余课时 &lt; 0，已透支</div>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box orange" href="<?= site_url('admin/alert.php?' . $qsBase . '&tag=low') ?>">
            <div class="num"><?= (int)$tagCount['low'] ?></div><div class="lbl">课时不足</div>
        </a>
        <div class="stat-foot">剩余 ≤ <?= $lowTh ?> 课时</div>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box red" href="<?= site_url('admin/alert.php?' . $qsBase . '&tag=lost') ?>">
            <div class="num"><?= (int)$tagCount['lost'] ?></div><div class="lbl">流失风险</div>
        </a>
        <div class="stat-foot">≥ <?= $lostDays ?> 天未上课且仍有课时</div>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box purple" href="<?= site_url('admin/alert.php?' . $qsBase . '&tag=idle') ?>">
            <div class="num"><?= (int)$tagCount['idle'] ?></div><div class="lbl">长期未开课</div>
        </a>
        <div class="stat-foot">有课时但从未上过课</div>
    </div>
</div>

<div class="card">
    <h2>
        <?= $tag === '' ? '全部预警学员' : xclean(alert_tag_meta($tag)[0]) ?>
        （<?= count($rows) ?> 人）
        <?php if ($tag !== ''): ?><a class="more" href="<?= site_url('admin/alert.php?' . $qsBase) ?>">查看全部标签 ›</a><?php endif; ?>
    </h2>

    <?php if (!$rows): ?>
        <div class="msg ok">当前阈值下没有需要提醒的学员。</div>
    <?php else: ?>
        <form method="post" action="<?= site_url('admin/alert_do.php') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="lost_days" value="<?= $lostDays ?>">
            <input type="hidden" name="low" value="<?= $lowTh ?>">
            <input type="hidden" name="idle_days" value="<?= $idleDays ?>">
            <input type="hidden" name="tag" value="<?= xclean($tag) ?>">
            <div class="btnbar">
                <button name="act" value="notify_selected">给勾选学员发提醒</button>
                <button name="act" value="notify_all" class="red" onclick="return confirm('给当前列表中的全部 <?= count($rows) ?> 位学员发送提醒？\n同一提醒 7 天内不会重复发送。')">给列表全部学员发提醒</button>
            </div>
            <div class="table-wrap"><table class="grid">
                <tr>
                    <th style="width:34px"><input type="checkbox" onclick="alertToggleAll(this)" title="全选"></th>
                    <th>学员</th><th>手机号</th><th>剩余课时</th><th>累计上课</th>
                    <th>最后上课日</th><th>距今天数</th><th>预警标签</th><th style="width:150px">操作</th>
                </tr>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><input type="checkbox" name="ids[]" value="<?= $r['id'] ?>"></td>
                        <td><a href="<?= site_url('admin/student.php?act=view&id=' . $r['id']) ?>"><?= xclean($r['name']) ?></a></td>
                        <td><?= xclean($r['phone']) ?></td>
                        <td class="<?= $r['remain'] < 0 ? 'hl-red' : ($r['remain'] <= $lowTh ? 'hl-orange' : '') ?>"><?= $r['remain'] ?></td>
                        <td><?= $r['cnt'] ?> 节</td>
                        <td><?= $r['last'] !== '' ? xclean($r['last']) : '<span style="color:#999">从未上课</span>' ?></td>
                        <td><?= $r['days'] === null ? '—' : $r['days'] . ' 天' ?></td>
                        <td>
                            <?php foreach ($r['tags'] as $t): [$lbl, $cls] = alert_tag_meta($t); ?>
                                <span class="badge <?= $cls ?>"><?= $lbl ?></span>
                            <?php endforeach; ?>
                        </td>
                        <td>
                            <button name="one_id" value="<?= $r['id'] ?>" class="small" title="只给该学员发送一条提醒">发提醒</button>
                            <a href="<?= site_url('admin/finance.php?act=pay&student_id=' . $r['id']) ?>" title="为该学员录入缴费" class="btn small gray">缴费</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table></div>
        </form>
        <script>
        function alertToggleAll(el) {
            var list = document.querySelectorAll('input[name="ids[]"]');
            for (var i = 0; i < list.length; i++) { list[i].checked = el.checked; }
        }
        </script>
    <?php endif; ?>
</div>

<?php
// ---------- 停课学员清单（v13）：已办理退费、且退费后没再排过课 ----------
// 与上面的「久未上课」不同：那边是还在册但没来，这边是「钱退了、人走了」。
// 用途很直接——想知道人为什么走，看这一列原因标签；想挽回，就在 30 天内打一次电话。
$stopFrom = date('Y-m-d H:i:s', strtotime('-12 month'));
$st = $pdo->prepare("SELECT ra.id, ra.student_id, ra.cause, ra.reason, ra.amount, ra.audit_at,
                            s.name, s.phone, s.remain_lesson, s.status AS stu_status
                     FROM refund_apply ra
                     JOIN student s ON s.id = ra.student_id
                     WHERE ra.status = 1 AND ra.audit_at >= ?
                     ORDER BY ra.audit_at DESC LIMIT 200");
$st->execute([$stopFrom]);
$refunded = $st->fetchAll(PDO::FETCH_ASSOC);

$stopRows = [];
foreach ($refunded as $r) {
    $sid2 = (int)$r['student_id'];
    // 退费之后是否还有待上/上课中的排课（有 = 还在上课，不算停课）
    $q = $pdo->prepare("SELECT COUNT(*) FROM schedule
                        WHERE status IN (0,4) AND IFNULL(deleted_at,'')=''
                          AND (student_id=? OR (',' || REPLACE(student_ids,' ','') || ',') LIKE ?)");
    $q->execute([$sid2, '%,' . $sid2 . ',%']);
    if ((int)$q->fetchColumn() > 0) continue;
    $q = $pdo->prepare("SELECT MAX(start_time) FROM schedule
                        WHERE status=1 AND (student_id=? OR (',' || REPLACE(student_ids,' ','') || ',') LIKE ?)");
    $q->execute([$sid2, '%,' . $sid2 . ',%']);
    $r['last_lesson'] = (string)($q->fetchColumn() ?: '');
    $stopRows[] = $r;
}
$causeCnt = [];
foreach ($stopRows as $r) {
    $k = (string)$r['cause'] !== '' ? (string)$r['cause'] : '未标注';
    $causeCnt[$k] = (int)($causeCnt[$k] ?? 0) + 1;
}
arsort($causeCnt);
?>
<div class="card">
    <h2>停课学员（已退费且退费后无新排课）<span style="font-size:13px;font-weight:normal;color:#888">　近 12 个月，<?= count($stopRows) ?> 人</span></h2>
    <?php if ($causeCnt): ?>
        <div style="margin-bottom:10px;font-size:13px">
            <b>原因分布：</b>
            <?php foreach ($causeCnt as $k => $n): ?>
                <span class="badge gray" style="margin-right:6px"><?= xclean($k) ?> <?= $n ?></span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <div class="table-wrap"><table class="grid">
        <tr><th>退费时间</th><th>学员</th><th>原因标签</th><th>申请说明</th><th>退费金额</th><th>最后上课日</th><th>剩余课时</th><th>操作</th></tr>
        <?php if (!$stopRows): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">近 12 个月没有停课学员</td></tr>
        <?php else: foreach ($stopRows as $r): ?>
            <tr>
                <td><?= xclean(mb_substr((string)$r['audit_at'], 0, 10)) ?></td>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . (int)$r['student_id']) ?>"><?= xclean((string)$r['name']) ?></a>
                    <br><span style="font-size:12px;color:#999"><?= xclean((string)$r['phone']) ?></span></td>
                <td><?= (string)$r['cause'] !== '' ? '<span class="badge orange">' . xclean((string)$r['cause']) . '</span>' : '<span class="badge gray">未标注</span>' ?></td>
                <td style="max-width:200px;font-size:13px;color:#555"><?= xclean((string)$r['reason']) ?></td>
                <td class="hl-red">¥<?= number_format((float)$r['amount'], 2) ?></td>
                <td><?= $r['last_lesson'] !== '' ? xclean(mb_substr($r['last_lesson'], 0, 10)) : '<span style="color:#999">从未上课</span>' ?></td>
                <td><?= (int)$r['remain_lesson'] ?></td>
                <td><a class="btn small gray" href="<?= site_url('admin/finance.php?act=pay&student_id=' . (int)$r['student_id']) ?>">挽回：录缴费</a></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div style="color:#888;font-size:12px;margin-top:6px">
        口径：近 12 个月状态为「已退款」的申请，且该学员当前没有「待上课 / 上课中」的排课。
        原因标签来自退费申请提交时选择的选项；没填的历史申请显示「未标注」，这类数据对归因没有帮助，建议后续都填。
    </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
