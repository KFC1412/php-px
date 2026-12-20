<?php
/**
 * 批量顺延排课（v13 新增）
 * ------------------------------------------------------------------
 * 为什么单独一个页面：节假日停课、寒暑假顺延是培训机构的固定动作，
 * 但现有排课页只能一节一节改时间，一次调整几十节课就是一个下午。
 *
 * 两条原则：
 *   ① 先预览后执行。预览会把「哪几节会被跳过、为什么」全部列出来，
 *      人看清楚再点确认，不会一按就把整个月的课推到错误的时间。
 *   ② 只动「待上课」的排课。已上完（已扣课时）、请假待审、上课中的排课不动 ——
 *      动了会和课时流水、请假单、考勤记录对不上。
 *
 * 顺延方式：按天整段后移（最常见的节假日顺延）/ 按小时平移（临时延后几小时）。
 */
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/schedule_guard.php';
$pdo = db();
$admin = current_admin();

$from = (string)($_GET['from'] ?? date('Y-m-d'));
$to   = (string)($_GET['to'] ?? date('Y-m-d', strtotime('+7 days')));
$mode = (string)($_GET['mode'] ?? 'day');           // day=整天 / hour=小时
$amount = (int)($_GET['amount'] ?? 7);
$coachF = (int)($_GET['coach_id'] ?? 0);
$courseF = (int)($_GET['course_id'] ?? 0);
$preview = isset($_GET['preview']) && $_GET['preview'] === '1';

$coaches = $pdo->query("SELECT id, name FROM coach WHERE status=1 ORDER BY id ASC")->fetchAll();
$courses = $pdo->query("SELECT id, name FROM course ORDER BY id ASC")->fetchAll();

// 取范围内的待上课程
$rows = [];
if ($preview) {
    $sql = "SELECT sc.*, c.name AS course_name, ct.name AS court_name
            FROM schedule sc
            LEFT JOIN course c ON c.id = sc.course_id
            LEFT JOIN court ct ON ct.id = sc.court_id
            WHERE sc.status = 0 AND IFNULL(sc.deleted_at,'')=''
              AND substr(sc.start_time,1,10) BETWEEN ? AND ?";
    $prm = [$from, $to];
    if ($coachF > 0) { $sql .= " AND (sc.coach_id = ? OR (',' || REPLACE(sc.coach_ids,' ','') || ',') LIKE ?)"; $prm[] = $coachF; $prm[] = '%,' . $coachF . ',%'; }
    if ($courseF > 0) { $sql .= " AND sc.course_id = ?"; $prm[] = $courseF; }
    $sql .= " ORDER BY sc.start_time ASC LIMIT 500";
    $st = $pdo->prepare($sql);
    $st->execute($prm);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // 逐条算新时间并预检冲突（不与本批其他记录互比 —— 整段平移后相对关系不变）
    $delta = $mode === 'hour' ? $amount * 3600 : $amount * 86400;
    foreach ($rows as $i => $r) {
        $ns = date('Y-m-d H:i:s', strtotime((string)$r['start_time']) + $delta);
        $ne = date('Y-m-d H:i:s', strtotime((string)$r['end_time']) + $delta);
        $rows[$i]['new_start'] = $ns;
        $rows[$i]['new_end']   = $ne;
        $rows[$i]['skip'] = '';
        if ($delta === 0) { $rows[$i]['skip'] = '顺延量为 0'; continue; }
        if (sched_court_in_maintain($pdo, (int)$r['court_id'], $ns, $ne)) { $rows[$i]['skip'] = '新时段处于场地维护期'; continue; }
        $conf = sched_conflicts($pdo, $ns, $ne, sched_id_list($r, 'coach_ids', 'coach_id'), (int)$r['court_id'], [(int)$r['id']]);
        if ($conf) { $rows[$i]['skip'] = '教练/场地冲突：' . sched_conflict_text($conf); continue; }
        $sc = sched_student_conflicts($pdo, $ns, $ne, sched_id_list($r, 'student_ids', 'student_id'), [(int)$r['id']]);
        if ($sc) { $rows[$i]['skip'] = '学员冲突：' . sched_student_conflict_text($sc); continue; }
    }
}

$okCnt = 0;
foreach ($rows as $r) { if ($r['skip'] === '') $okCnt++; }
?>
<div class="card">
    <h2>批量顺延排课</h2>
    <?= msg_html('admin.schedule_shift') ?>
    <?php if (isset($_GET['n'])): ?>
        <div class="msg ok" style="margin-top:-6px">
            本次实际移动 <b><?= (int)$_GET['n'] ?></b> 节，跳过 <b><?= (int)($_GET['s'] ?? 0) ?></b> 节。
            <?php if ((int)($_GET['s'] ?? 0) > 0): ?>跳过原因（交叉冲突/维护期）已写入操作日志，可到「操作日志」按「批量顺延排课」翻查。<?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/schedule_hub.php') ?>">排课管理</a>
        <a href="<?= site_url('admin/schedule.php') ?>">排课列表</a>
    </div>

    <div class="warn" style="margin-bottom:12px">
        只调整<strong>待上课</strong>的排课。已上完（已扣课时）、请假待审、上课中的排课不会被移动 ——
        那些记录和课时流水、请假单、考勤绑在一起，改动会造成账目与实际不符。
        建议先「预览」看清会跳过哪几节及其原因，再执行。
    </div>

    <form method="get" style="margin-bottom:14px">
        <input type="hidden" name="preview" value="1">
        日期范围
        <input type="date" name="from" value="<?= xclean($from) ?>" style="width:150px;display:inline-block">
        ~
        <input type="date" name="to" value="<?= xclean($to) ?>" style="width:150px;display:inline-block">
        <span style="margin:0 10px"></span>
        方式
        <select name="mode" style="width:auto">
            <option value="day" <?= $mode === 'day' ? 'selected' : '' ?>>按天顺延</option>
            <option value="hour" <?= $mode === 'hour' ? 'selected' : '' ?>>按小时平移</option>
        </select>
        <input type="number" name="amount" value="<?= (int)$amount ?>" min="-365" max="365" style="width:80px;display:inline-block">
        <?= $mode === 'hour' ? '小时' : '天' ?>
        <span style="margin:0 10px"></span>
        教练
        <select name="coach_id" style="width:auto">
            <option value="0">全部</option>
            <?php foreach ($coaches as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $coachF === (int)$c['id'] ? 'selected' : '' ?>><?= xclean($c['name']) ?></option>
            <?php endforeach; ?>
        </select>
        课程
        <select name="course_id" style="width:auto">
            <option value="0">全部</option>
            <?php foreach ($courses as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $courseF === (int)$c['id'] ? 'selected' : '' ?>><?= xclean($c['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="small" type="submit">预览</button>
    </form>

    <?php if ($preview): ?>
        <div class="msg <?= $okCnt > 0 ? 'warn' : 'err' ?>">
            范围内待上课共 <b><?= count($rows) ?></b> 节，其中可顺延 <b><?= $okCnt ?></b> 节，将跳过 <b><?= count($rows) - $okCnt ?></b> 节。
            <?php if ($okCnt > 0): ?>
                确认无误后点下方「执行顺延」。
            <?php endif; ?>
        </div>
        <div class="table-wrap"><table class="grid">
            <tr><th>排课ID</th><th>课程 / 场地</th><th>原时间</th><th>新时间</th><th>状态</th></tr>
            <?php if (!$rows): ?>
                <tr><td colspan="5" style="color:#999;text-align:center">该范围内没有待上课的排课</td></tr>
            <?php else: foreach ($rows as $r): ?>
                <tr class="<?= $r['skip'] !== '' ? 'hl-red' : '' ?>">
                    <td><?= (int)$r['id'] ?></td>
                    <td><?= xclean((string)$r['course_name']) ?><br><span style="font-size:12px;color:#888"><?= xclean((string)$r['court_name']) ?></span></td>
                    <td><?= xclean(mb_substr((string)$r['start_time'], 0, 16)) ?></td>
                    <td><?= xclean(mb_substr((string)$r['new_start'], 0, 16)) ?></td>
                    <td><?= $r['skip'] === '' ? '<span class="badge green">可顺延</span>' : '<span class="badge red">跳过</span> <span style="font-size:12px;color:#c62828">' . xclean($r['skip']) . '</span>' ?></td>
                </tr>
            <?php endforeach; endif; ?>
        </table></div>

        <?php if ($okCnt > 0): ?>
            <form method="post" action="<?= site_url('admin/schedule_shift_do.php') ?>" style="margin-top:12px"
                  onsubmit="return confirm('确认顺延 <?= $okCnt ?> 节排课？执行后会立即生效，并给涉及的学员与教练发通知。')">
                <?= csrf_field() ?>
                <input type="hidden" name="from" value="<?= xclean($from) ?>">
                <input type="hidden" name="to" value="<?= xclean($to) ?>">
                <input type="hidden" name="mode" value="<?= xclean($mode) ?>">
                <input type="hidden" name="amount" value="<?= (int)$amount ?>">
                <input type="hidden" name="coach_id" value="<?= (int)$coachF ?>">
                <input type="hidden" name="course_id" value="<?= (int)$courseF ?>">
                <button type="submit">执行顺延（<?= $okCnt ?> 节）</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>

    <div class="tip" style="margin-top:14px">
        <b>几个容易踩的坑</b>
        ① 顺延后的时间如果撞上别人的课（教练、场地、学员任一维度），该节会被跳过并标红，不会覆盖既有排课；
        ② 请假待审的排课不动，请先处理完请假再顺延，否则补课时间会和请假单对不上；
        ③ 顺延会同步通知学员与教练，通知发的是新时间，旧时间的通知不会撤回（站内信保留历史）。
    </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>