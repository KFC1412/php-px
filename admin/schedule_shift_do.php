<?php
// 批量顺延排课 - 执行（v13 新增）
// 预览页已做过一次冲突预检，这里必须重新预检：从预览到点确认之间可能有人又排了课。
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/schedule_guard.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/schedule_shift.php'));
    exit;
}
csrf_check();

$from    = v_post('from');
$to      = v_post('to');
$mode    = v_post('mode', 'day', false);
$amount  = v_post_int('amount');
$coachF  = v_post_int('coach_id');
$courseF = v_post_int('course_id');

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from || $amount === 0) {
    header('Location: ' . site_url('admin/schedule_shift.php?msg=err'));
    exit;
}
if ($amount > 365 || $amount < -365) {
    header('Location: ' . site_url('admin/schedule_shift.php?msg=err'));
    exit;
}

$sql = "SELECT sc.* FROM schedule sc
        WHERE sc.status = 0 AND IFNULL(sc.deleted_at,'')=''
          AND substr(sc.start_time,1,10) BETWEEN ? AND ?";
$prm = [$from, $to];
if ($coachF > 0) { $sql .= " AND (sc.coach_id = ? OR (',' || REPLACE(sc.coach_ids,' ','') || ',') LIKE ?)"; $prm[] = $coachF; $prm[] = '%,' . $coachF . ',%'; }
if ($courseF > 0) { $sql .= " AND sc.course_id = ?"; $prm[] = $courseF; }
$sql .= " ORDER BY sc.start_time ASC LIMIT 500";
$st = $pdo->prepare($sql);
$st->execute($prm);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$delta = $mode === 'hour' ? $amount * 3600 : $amount * 86400;
$done = 0;
$skip = 0;
$skipDetail = [];
$stuIds = [];
$coachIds = [];
$now = date('Y-m-d H:i:s');

$pdo->beginTransaction();
try {
    $upd = $pdo->prepare("UPDATE schedule SET start_time=?, end_time=?, updated_at=? WHERE id=? AND status=0");
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $ns = date('Y-m-d H:i:s', strtotime((string)$r['start_time']) + $delta);
        $ne = date('Y-m-d H:i:s', strtotime((string)$r['end_time']) + $delta);
        if (sched_court_in_maintain($pdo, (int)$r['court_id'], $ns, $ne)) { $skip++; $skipDetail[] = "#{$id} 场地维护期"; continue; }
        $conf = sched_conflicts($pdo, $ns, $ne, sched_id_list($r, 'coach_ids', 'coach_id'), (int)$r['court_id'], [$id]);
        if ($conf) { $skip++; $skipDetail[] = "#{$id} " . sched_conflict_text($conf); continue; }
        $sc = sched_student_conflicts($pdo, $ns, $ne, sched_id_list($r, 'student_ids', 'student_id'), [$id]);
        if ($sc) { $skip++; $skipDetail[] = "#{$id} " . sched_student_conflict_text($sc); continue; }
        $upd->execute([$ns, $ne, $now, $id]);
        if ($upd->rowCount() > 0) {
            $done++;
            foreach (sched_id_list($r, 'student_ids', 'student_id') as $sid) $stuIds[$sid] = true;
            foreach (sched_id_list($r, 'coach_ids', 'coach_id') as $cid) $coachIds[$cid] = true;
        }
    }
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    header('Location: ' . site_url('admin/schedule_shift.php?msg=err'));
    exit;
}

$unit = $mode === 'hour' ? '小时' : '天';
log_operation('批量顺延排课', "范围 {$from} ~ {$to} 顺延 {$amount} {$unit} 成功 {$done} 节 跳过 {$skip} 节"
    . ($skipDetail ? ' 跳过明细：' . implode('；', array_slice($skipDetail, 0, 20)) : ''));

// 通知：只通知真正被移动的课涉及的学员与教练
$tip = "排课时间已顺延 {$amount} {$unit}（范围 {$from} ~ {$to}），请以「我的课表」中的最新时间为准。";
foreach (array_keys($stuIds) as $sid) {
    try { notice_to_student((int)$sid, '排课时间调整', $tip, true); } catch (Throwable $e) { }
}
foreach (array_keys($coachIds) as $cid) {
    try { mail_notify_coach((int)$cid, '排课时间调整', $tip); } catch (Throwable $e) { }
}

header('Location: ' . site_url('admin/schedule_shift.php?msg=shiftok&n=' . $done . '&s=' . $skip));
exit;