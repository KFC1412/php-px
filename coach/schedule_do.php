<?php
// 教练端排课操作 - 开始上课(0→4) / 结束上课(4→1并每位学员扣1课时)
// 状态：0待上课 1已上完 2请假待审 3已取消 4上课中
// 归属校验：当前教练须在该排课的 coach_ids（或旧数据 coach_id）中
require_once __DIR__ . '/../auth.php';
// 合同归属（扣课时落 contract_id）用 contract_pick_for_lesson()
require_once __DIR__ . '/../lib/contract.php';
require_coach_login();
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

$act = v_get('act', '', false);
$id = v_get_int('id');
if (!v_all([$id > 0, v_in($act, ['start', 'end'])])) {
    header('Location: ' . site_url('coach/my_schedule.php'));
    exit;
}
csrf_check_get();   // GET 快速操作统一 CSRF 强校验

// 加载排课（归属校验在 PHP 侧：当前教练须在教练列表中）
$stmt = $pdo->prepare("SELECT * FROM schedule WHERE id=?");
$stmt->execute([$id]);
$sc = $stmt->fetch();
if (!$sc) { header('Location: ' . site_url('coach/my_schedule.php?msg=err')); exit; }
$coachList = sched_id_list($sc, 'coach_ids', 'coach_id');
if (!v_in($coachId, $coachList)) {
    header('Location: ' . site_url('coach/my_schedule.php?msg=err'));
    exit;
}
$studentList = sched_id_list($sc, 'student_ids', 'student_id');
$stuNames    = sched_names($pdo, $studentList, 'student');
$peopleTxt   = implode('、', $stuNames);

if ($act === 'start') {
    // 开始上课：仅"待上课"(0)可开始
    if ((int)$sc['status'] !== 0) {
        header('Location: ' . site_url('coach/my_schedule.php?msg=staterr'));
        exit;
    }
    $pdo->prepare("UPDATE schedule SET status=4, updated_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $id]);
    log_operation('教练开始上课', '排课ID=' . $id . ' 教练=' . $cch['name'] . ' 学员=' . $peopleTxt . ' 时间=' . $sc['start_time']);
    foreach ($studentList as $sid) {
        notice_to_student($sid, '课程已开始', '您的课程（' . $sc['start_time'] . '）已由教练 ' . $cch['name'] . ' 开始上课，请准时到场。');
    }
    header('Location: ' . site_url('coach/my_schedule.php?msg=startok'));
    exit;
}

if ($act === 'end') {
    // 结束上课：仅"上课中"(4)可结束；结束时每位学员扣减1课时（已获准请假的学员不扣）
    if ((int)$sc['status'] !== 4) {
        header('Location: ' . site_url('coach/my_schedule.php?msg=staterr'));
        exit;
    }
    // 学员级请假：已获准请假的学员本次课不消耗课时
    $leaveIds = sched_leave_approved_ids($pdo, $id);
    $chargeList = array_values(array_diff($studentList, $leaveIds));
    // 联动校验：所有需扣课时的学员剩余课时必须大于0，任一不足则整体拦截（避免出现负课时）
    $lowSids = [];
    $bal = $pdo->prepare("SELECT remain_lesson FROM student WHERE id=?");
    foreach ($chargeList as $sid) {
        $bal->execute([$sid]);
        if ((int)$bal->fetchColumn() <= 0) $lowSids[] = $sid;
    }
    if ($lowSids) {
        $lowNames = sched_names($pdo, $lowSids, 'student');
        log_operation('教练结束上课失败', '排课ID=' . $id . ' 学员课时不足：' . implode('、', $lowNames));
        header('Location: ' . site_url('coach/my_schedule.php?msg=low'));
        exit;
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE schedule SET status=1, updated_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $id]);
        // 每位需扣课时的学员写入课时消耗流水（change_num=-1，触发器自动同步remain_lesson）
        $ins = $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,contract_id,change_num,type,remark,created_by,created_at) VALUES(?,?,?,-1,'上课消耗','教练结束上课',?,?)");
        foreach ($chargeList as $sid) {
            // 合同归属：有效合同先进先出，归不了记 0（未归属）
            $ins->execute([$sid, $id, contract_pick_for_lesson($pdo, (int)$sid), '教练:' . $cch['name'], date('Y-m-d H:i:s')]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        header('Location: ' . site_url('coach/my_schedule.php?msg=err'));
        exit;
    }
    log_operation('教练结束上课', '排课ID=' . $id . ' 教练=' . $cch['name'] . ' 学员=' . $peopleTxt . ' 扣课时' . count($chargeList) . '名 已请假免扣' . count($leaveIds) . '名');
    // 生成课后点评占位（请假的学员没上课，不生成），并直接跳到点评页提醒教练填写
    require_once __DIR__ . '/../lib/review.php';
    $rvN = review_ensure_for_schedule($pdo, $id, $chargeList, (int)$cch['id'], '教练:' . $cch['name']);
    foreach ($chargeList as $sid) {
        notice_to_student($sid, '课程已完成', '您的排课（' . $sc['start_time'] . '）已由教练 ' . $cch['name'] . ' 结束，扣减1课时。');
    }
    foreach ($leaveIds as $sid) {
        notice_to_student($sid, '课程已完成（已请假免扣）', '您的排课（' . $sc['start_time'] . '）已由教练 ' . $cch['name'] . ' 结束。您已获准请假，本次不消耗课时。');
    }
    // 有要填的点评就直接落到点评页，省一次点击（教练结束后紧接着就是写点评）
    $back = $rvN > 0 ? 'coach/review.php?msg=needreview' : 'coach/my_schedule.php?msg=endok';
    header('Location: ' . site_url($back));
    exit;
}

header('Location: ' . site_url('coach/my_schedule.php'));
exit;
