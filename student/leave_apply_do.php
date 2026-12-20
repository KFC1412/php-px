<?php
// 学员请假申请处理 - 写入leave_apply表 + 同步排课状态 + 发站内通知
// 校验链：登录 → CSRF → 参数合法性 → 排课归属 → 状态为待上课 → 课程未开始 → 无重复待审申请
require_once __DIR__ . '/../auth.php';
require_student_login();

// 回跳地址（保留学员原来的月份/视图筛选）
// 取值口径与原来 $_POST[x] ?? $_GET[x] ?? '' 一致：POST 一旦存在（哪怕为空串）就优先于 GET
$backMonth = isset($_POST['back_month']) ? v_post('back_month') : v_get('back_month');
$backMode  = isset($_POST['back_mode'])  ? v_post('back_mode')  : v_get('back_mode');
$backQuery = '';
if (v_ym($backMonth)) $backQuery .= '&month=' . urlencode($backMonth);
if (v_in($backMode, ['list', 'cal'])) $backQuery .= '&mode=' . $backMode;
$backUrl = function (string $msg) use ($backQuery) {
    return site_url('student/my_schedule.php?msg=' . $msg . $backQuery);
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('student/my_schedule.php'));
    exit;
}
csrf_check();

$stu = current_student();
$scheduleId = v_post_int('schedule_id');
$reason = v_post('reason');

if (!v_all([$scheduleId > 0, v_len($reason, 5, 200)])) {
    header('Location: ' . $backUrl('err'));
    exit;
}

$pdo = db();
// 校验：排课必须属于当前学员（student_id 或 student_ids 多值列）
$stmt = $pdo->prepare("SELECT id, start_time, status, student_id, student_ids FROM schedule WHERE id=?");
$stmt->execute([$scheduleId]);
$s = $stmt->fetch();
if (!$s || !in_array((int)$stu['id'], sched_id_list($s, 'student_ids', 'student_id'), true)) {
    header('Location: ' . $backUrl('nopermit'));
    exit;
}
// 校验：仅「待上课」可请假
if ((int)$s['status'] !== 0) {
    header('Location: ' . $backUrl('nopermit'));
    exit;
}
// 校验：课程尚未结束（已结束的课不允许再请假）
$endRow = $pdo->prepare("SELECT end_time FROM schedule WHERE id=?");
$endRow->execute([$scheduleId]);
$endTime = (string)$endRow->fetchColumn();
if ($endTime !== '' && $endTime <= date('Y-m-d H:i:s')) {
    header('Location: ' . $backUrl('expired'));
    exit;
}

// 校验：请假规则（须提前 N 小时、每月 N 次）——规则由管理员在「请假审核」页维护
require_once __DIR__ . '/../lib/leave_policy.php';
[$ruleOk, $ruleMsg] = leave_can_apply($pdo, (int)$stu['id'], (string)$s['start_time']);
if (!$ruleOk) {
    // 规则不满足：把具体原因写进操作日志（学员端提示仍是统一文案，避免暴露配额细节给旁人）
    log_operation('请假被规则拦截', '排课ID=' . $scheduleId . ' 学员=' . $stu['name'] . ' 原因=' . $ruleMsg);
    header('Location: ' . $backUrl('rule'));
    exit;
}

// 校验：是否已有待审请假（同一排课同一学员只允许一条待审）
$exist = $pdo->prepare("SELECT id FROM leave_apply WHERE schedule_id=? AND student_id=? AND audit_status=0");
$exist->execute([$scheduleId, $stu['id']]);
if ($exist->fetch()) {
    header('Location: ' . $backUrl('dup'));
    exit;
}

$now = date('Y-m-d H:i:s');
// 学员级请假：只有"单人排课"才把整条排课置为请假待审(2)；
// 多人班级中某学员请假不影响其他学员，排课保持待上课，请假进度在学员端单独展示。
$stuList = sched_id_list($s, 'student_ids', 'student_id');
$isSoloClass = count($stuList) <= 1;

$pdo->beginTransaction();
try {
    // 写入请假申请
    $pdo->prepare("INSERT INTO leave_apply(schedule_id,student_id,reason,audit_status,audit_by,audit_time,created_at) VALUES(?,?,?,0,'','',?)")
        ->execute([$scheduleId, $stu['id'], $reason, $now]);
    // 单人排课：同步把排课状态改为 2（请假待审），等待管理员审核
    if ($isSoloClass) {
        $pdo->prepare("UPDATE schedule SET status=2, updated_at=? WHERE id=?")->execute([$now, $scheduleId]);
    }
    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    header('Location: ' . $backUrl('err'));
    exit;
}

// 站内通知：学员本人
notice_to_student((int)$stu['id'], '请假申请已提交', '您的排课（' . $s['start_time'] . '）请假申请已提交，请等待管理员审核。');
log_operation('学员提交请假', '排课ID=' . $scheduleId . ' 学员=' . $stu['name'] . ' 原因=' . $reason);

header('Location: ' . $backUrl('ok'));
exit;
