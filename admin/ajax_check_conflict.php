<?php
// 排课冲突实时预检（AJAX）—— 供后台排课表单在填写时即时提示冲突
// 返回：{code:0, conflicts:N, text:"...", maintain:bool, items:[...]}
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/schedule_guard.php';
require_admin_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['code' => 405, 'msg' => '仅支持 POST'], 405);
}
ajax_csrf_check();

$pdo = db();
$start    = trim((string)($_POST['start_time'] ?? ''));
$end      = trim((string)($_POST['end_time'] ?? ''));
$courtId  = (int)($_POST['court_id'] ?? 0);
$excludeId = (int)($_POST['exclude_id'] ?? 0);
$coachIds = array_values(array_filter(array_map('intval', (array)($_POST['coach_id'] ?? [])), function ($v) { return $v > 0; }));

// 时间还没填完整就先不提示，避免一边输入一边弹警告
$validDt = function (string $v): bool {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $v, $m)) return false;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return false;
    return (int)$m[4] < 24 && (int)$m[5] < 60 && (int)$m[6] < 60;
};
if (!$validDt($start) || !$validDt($end) || $end <= $start) {
    json_out(['code' => 0, 'conflicts' => 0, 'text' => '', 'maintain' => false, 'items' => []]);
}

$exclude = $excludeId > 0 ? [$excludeId] : [];
$items    = sched_conflicts($pdo, $start, $end, $coachIds, $courtId, $exclude);
$conflict = count($items) > 0;
$maintain = sched_court_in_maintain($pdo, $courtId, $start, $end);

json_out([
    'code'      => 0,
    'conflicts' => count($items),
    'text'      => sched_conflict_text($items),
    'maintain'  => $maintain,
    'items'     => $items,
]);
