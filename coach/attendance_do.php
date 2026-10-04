<?php
// 教练端点名处理 - mark(单人) / all(一键全员出勤) / clear(撤销单人) / mode(设定本节课的签到方式)
//                                 / direct(是否允许学员「一键签到」)
// 归属校验：当前教练必须在该排课的 coach_ids（或旧数据 coach_id）中
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/attendance.php';
require_coach_login();
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

$act  = v_get('act', '', false);
$id   = v_get_int('id');
$stu  = v_get_int('stu');
$st   = v_get_int('st', 1);
$mode = v_get_int('mode', ATT_MODE_QR);
$on   = v_get_int('on', ATT_DIRECT_OFF);

$back = 'coach/attendance.php';
if (!v_all([$id > 0, v_in($act, ['mark', 'all', 'clear', 'mode', 'direct'])])) {
    header('Location: ' . site_url($back . '?msg=err'));
    exit;
}
csrf_check_get();   // GET 快速操作统一 CSRF 强校验

$sc = att_schedule($pdo, $id);
if (!$sc || !in_array($coachId, sched_id_list($sc, 'coach_ids', 'coach_id'), true)) {
    header('Location: ' . site_url($back . '?msg=noperm'));
    exit;
}
if ((int)$sc['status'] === 3) {
    header('Location: ' . site_url($back . '?id=' . $id . '&msg=staterr'));
    exit;
}

$members  = att_members($sc);
$by       = '教练:' . $cch['name'];
$detail   = $back . '?id=' . $id;

// 设定本节课的签到方式（0二维码 1签到码 2两者均可）—— 已取消的课在上面已被拦掉
if ($act === 'mode') {
    if (!v_in($mode, array_keys(att_mode_options()))) {
        header('Location: ' . site_url($detail . '&msg=err'));
        exit;
    }
    $pdo->prepare("UPDATE schedule SET sign_mode=?, updated_at=? WHERE id=?")
        ->execute([$mode, date('Y-m-d H:i:s'), $id]);
    log_operation('教练设置签到方式',
        '排课ID=' . $id . ' 签到方式=' . att_mode_label(['sign_mode' => $mode]) . '（教练 ' . $cch['name'] . '）');
    header('Location: ' . site_url($detail . '&msg=modeok'));
    exit;
}

// 是否允许学员「一键签到」（0不允许 1允许）—— 默认不允许。
// ⚠️ 开启后本节课的二维码与签到码对学员就不再是必需的（学员端点一下就签到），
//    所以这是教练的**显式授权**，且学员端签到入口每次都由 att_direct_allows() 现判。
if ($act === 'direct') {
    if (!v_in($on, [ATT_DIRECT_OFF, ATT_DIRECT_ON])) {
        header('Location: ' . site_url($detail . '&msg=err'));
        exit;
    }
    $pdo->prepare("UPDATE schedule SET direct_sign=?, updated_at=? WHERE id=?")
        ->execute([$on, date('Y-m-d H:i:s'), $id]);
    log_operation('教练设置一键签到',
        '排课ID=' . $id . ' 一键签到=' . att_direct_label(['direct_sign' => $on]) . '（教练 ' . $cch['name'] . '）');
    header('Location: ' . site_url($detail . '&msg=directok'));
    exit;
}

if ($act === 'mark') {
    if (!v_in($stu, $members) || !v_in($st, [0, 1, 2])) {
        header('Location: ' . site_url($detail . '&msg=err'));
        exit;
    }
    att_mark($pdo, $id, $stu, $st, $by);
    [$label] = att_status_meta($st);
    $names = sched_names($pdo, [$stu], 'student');
    log_operation('教练点名', '排课ID=' . $id . ' 学员=' . implode('、', $names) . ' 记为' . $label . '（教练 ' . $cch['name'] . '）');
    // 迟到/缺席属需要告知学员的结果，出勤不打扰
    if ($st === 2) {
        notice_to_student($stu, '考勤记录：迟到', '您在 ' . $sc['start_time'] . ' 的课程被教练记为「迟到」。');
    } elseif ($st === 0) {
        notice_to_student($stu, '考勤记录：缺席', '您在 ' . $sc['start_time'] . ' 的课程被教练记为「缺席」，如有疑问请联系教练。');
    }
    header('Location: ' . site_url($detail . '&msg=markok'));
    exit;
}

if ($act === 'clear') {
    att_unmark($pdo, $id, $stu);
    log_operation('教练撤销考勤', '排课ID=' . $id . ' 学员ID=' . $stu . '（教练 ' . $cch['name'] . '）');
    header('Location: ' . site_url($detail . '&msg=clearok'));
    exit;
}

// all：一键全员出勤（已获准请假的学员跳过，已有记录的也跳过，避免覆盖教练已改的「迟到/缺席」）
$leaveIds = sched_leave_approved_ids($pdo, $id);
$rows     = att_rows($pdo, $id);
$done = 0;
foreach ($members as $sid) {
    if (in_array($sid, $leaveIds, true)) continue;
    if (isset($rows[$sid])) continue;
    if (att_mark($pdo, $id, $sid, 1, $by)) $done++;
}
log_operation('教练一键全员出勤', '排课ID=' . $id . ' 新增出勤' . $done . '人 已请假跳过' . count($leaveIds) . '人（教练 ' . $cch['name'] . '）');
header('Location: ' . site_url($detail . '&msg=allok'));
exit;
