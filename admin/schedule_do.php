<?php
// 排课操作处理 - 新增(单条记录承载多教练/多学员)/编辑/取消/标记已上完/撤销完成
// 状态：0待上课 1已上完 2请假待审 3已取消 4上课中
// 存储约定：student_ids/coach_ids 保存全部ID（CSV），student_id/coach_id 保存第一个（兼容旧关联查询）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/schedule_guard.php';
// 签到方式 / 一键签到的常量与白名单（与教练端共用同一份真源）
require_once __DIR__ . '/../lib/attendance.php';
// 合同归属（扣课时落 contract_id）用 contract_pick_for_lesson()
require_once __DIR__ . '/../lib/contract.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

// GET快速操作：取消排课/标记已上完/撤销完成
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $act = v_get('act', '', false);
    $id = v_get_int('id');
    if ($id <= 0) { header('Location: ' . site_url('admin/schedule.php')); exit; }
    if (!v_in($act, ['cancel', 'finish', 'unfinish'])) {
        header('Location: ' . site_url('admin/schedule.php'));
        exit;
    }
    csrf_check_get();   // GET 取消/标记已上完 统一 CSRF 强校验

    // 加载排课
    $stmt = $pdo->prepare("SELECT * FROM schedule WHERE id=?");
    $stmt->execute([$id]);
    $sc = $stmt->fetch();
    if (!$sc) { header('Location: ' . site_url('admin/schedule.php?msg=err')); exit; }
    $studentList = sched_id_list($sc, 'student_ids', 'student_id');
    $coachList   = sched_id_list($sc, 'coach_ids', 'coach_id');
    $coachNames  = sched_names($pdo, $coachList, 'coach');
    $stuNames    = sched_names($pdo, $studentList, 'student');
    $peopleTxt   = implode('、', $stuNames) . ' / ' . implode('、', $coachNames);

    if ($act === 'cancel') {
        // 取消排课：待上课/请假待审/上课中 可取消（上课中尚未扣课时，取消无资金影响）
        if (!in_array((int)$sc['status'], [0, 2, 4], true)) {
            header('Location: ' . site_url('admin/schedule.php?msg=err'));
            exit;
        }
        $pdo->prepare("UPDATE schedule SET status=3, updated_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $id]);
        // 如有请假待审记录，同步驳回
        $pdo->prepare("UPDATE leave_apply SET audit_status=2, audit_by=?, audit_time=? WHERE schedule_id=? AND audit_status=0")
            ->execute([$admin['username'], date('Y-m-d H:i:s'), $id]);
        log_operation('排课取消', '排课ID=' . $id . ' ' . $peopleTxt . ' 时间=' . $sc['start_time']);
        // 全部学员通知（同步发邮件）
        foreach ($studentList as $sid) {
            notice_to_student($sid, '排课已取消', '您的排课（' . $sc['start_time'] . '）已被取消，如有疑问请联系教练。', true);
        }
        // 该节课的教练同样要收到：学员不来了，教练不必白跑一趟
        foreach ($coachList as $cid) {
            mail_notify_coach($cid, '排课已取消', '您的排课（' . $sc['start_time'] . '，学员：' . implode('、', $stuNames) . '）已被管理员取消。');
        }
        header('Location: ' . site_url('admin/schedule.php?msg=cancelok'));
        exit;
    }

    if ($act === 'finish') {
        // 标记已上完：待上课(0)/上课中(4) 均可，每位学员自动扣减1课时（已获准请假的学员不扣）
        if (!in_array((int)$sc['status'], [0, 4], true)) {
            header('Location: ' . site_url('admin/schedule.php?msg=err'));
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
            $names = sched_names($pdo, $lowSids, 'student');
            log_operation('排课标记已上完失败', '排课ID=' . $id . ' 学员课时不足：' . implode('、', $names));
            header('Location: ' . site_url('admin/schedule.php?msg=low'));
            exit;
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE schedule SET status=1, updated_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $id]);
            // 每位需扣课时的学员写入课时消耗流水（change_num=-1，触发器自动同步remain_lesson）
            $ins = $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,contract_id,change_num,type,remark,created_by,created_at) VALUES(?,?,?,-1,'上课消耗','排课已上完',?,?)");
            foreach ($chargeList as $sid) {
                // 合同归属：按该学员有效合同先进先出。归不了就是 0（未归属），绝不硬塞。
                $ins->execute([$sid, $id, contract_pick_for_lesson($pdo, (int)$sid), $admin['username'], date('Y-m-d H:i:s')]);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            header('Location: ' . site_url('admin/schedule.php?msg=err'));
            exit;
        }
        log_operation('排课标记已上完', '排课ID=' . $id . ' ' . $peopleTxt . ' 扣课时学员' . count($chargeList) . '名 已请假免扣' . count($leaveIds) . '名');
        // 生成课后点评占位：只给「实际上课」的学员生成，请假的没上课，没有可评的内容
        require_once __DIR__ . '/../lib/review.php';
        $rvN = review_ensure_for_schedule($pdo, $id, $chargeList, (int)$sc['coach_id'], (string)$admin['username']);
        if ($rvN > 0) {
            // 提醒本节课的教练去填点评（点评是教练的活，不是管理员的）
            foreach ($coachList as $cid) {
                mail_notify_coach($cid, '有 ' . $rvN . ' 条课后点评待填写',
                    '排课（' . $sc['start_time'] . '）已完成，请在「课后点评」页为学员填写点评。');
            }
        }
        // 通知：扣课时的学员与已请假免扣的学员分别告知
        foreach ($chargeList as $sid) {
            notice_to_student($sid, '课程已完成', '您的排课（' . $sc['start_time'] . '）已标记为已完成，扣减1课时。');
        }
        foreach ($leaveIds as $sid) {
            notice_to_student($sid, '课程已完成（已请假免扣）', '您的排课（' . $sc['start_time'] . '）已完成。您已获准请假，本次不消耗课时。');
        }
        header('Location: ' . site_url('admin/schedule.php?msg=ok'));
        exit;
    }

    if ($act === 'unfinish') {
        // 撤销"已上完"：仅已上完(1)可撤销，回退课时并恢复为待上课
        if ((int)$sc['status'] !== 1) {
            header('Location: ' . site_url('admin/schedule.php?msg=err'));
            exit;
        }
        $pdo->beginTransaction();
        try {
            // 1) 删除该排课产生的"上课消耗"流水（触发器会自动回补 remain_lesson）
            $pdo->prepare("DELETE FROM lesson_log WHERE schedule_id=? AND type='上课消耗'")->execute([$id]);
            // 2) 同步清理该排课的"请假通过"凭证流水（change_num=0），避免撤销后凭证残留
            //    请假是否仍有效由 leave_apply.audit_status 决定，不依赖这条流水
            $pdo->prepare("DELETE FROM lesson_log WHERE schedule_id=? AND type='请假通过'")->execute([$id]);
            // 3) 同步清空本课 attendance 记录：撤销完成意味着这节课"还没上"，
            //    旧的出勤/迟到/缺席记录已不再对应实际；下次重新 finish 前需要重新点名。
            //    避免"先 finish → unfinish → 再 finish"课时扣两次但 attendance 不变的口径错位。
            $pdo->prepare("DELETE FROM attendance WHERE schedule_id=?")->execute([$id]);
            $pdo->prepare("UPDATE schedule SET status=0, updated_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $id]);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            header('Location: ' . site_url('admin/schedule.php?msg=err'));
            exit;
        }
        log_operation('排课撤销完成', '排课ID=' . $id . ' ' . $peopleTxt . ' 每位已扣课时学员返还1课时，并清空本课考勤与请假凭证流水');
        $leaveIds = sched_leave_approved_ids($pdo, $id);
        foreach ($studentList as $sid) {
            if (in_array($sid, $leaveIds, true)) {
                notice_to_student($sid, '课程已撤销完成', '您的排课（' . $sc['start_time'] . '）已由管理员撤销「已上完」（您此前已获准请假，无课时变动，本课考勤记录已清空）。');
            } else {
                notice_to_student($sid, '课程已撤销完成', '您的排课（' . $sc['start_time'] . '）已由管理员撤销「已上完」，并返还1课时，本课考勤记录已清空。');
            }
        }
        header('Location: ' . site_url('admin/schedule.php?msg=unfinishok'));
        exit;
    }
    header('Location: ' . site_url('admin/schedule.php'));
    exit;
}

// POST：新增(单条多值)/编辑/批量周期排课
csrf_check();

$act = v_post('act', 'add', false);
$id = v_post_int('id');
$startTime = v_post('start_time');
$endTime = v_post('end_time');
$remark = v_post('remark');
$batch = v_post_is('batch');
$repeatWeeks = v_post_int('repeat_weeks', 1);
if ($repeatWeeks < 1) $repeatWeeks = 1;
if ($repeatWeeks > 20) $repeatWeeks = 20;

$courtId  = v_post_int('court_id');
$courseId = v_post_int('course_id');

// 学员/教练：统一按多选数组解析（编辑表单同样提交数组），已去重并过滤非正整数
$studentIds = v_post_ids('student_id');
$coachIds   = v_post_ids('coach_id');
$studentId = $studentIds[0] ?? 0;
$coachId   = $coachIds[0] ?? 0;
$studentCsv = implode(',', $studentIds);
$coachCsv   = implode(',', $coachIds);
// v15：班级课标记（选班级排课时写入；成员已展开在 studentIds 中，学员端/签到/考勤全兼容）
$classId = v_post_int('class_id');
if ($classId > 0) {
    $ck = $pdo->prepare("SELECT COUNT(*) FROM class_group WHERE id=? AND deleted_at='' AND status=1");
    $ck->execute([$classId]);
    if ((int)$ck->fetchColumn() < 1) $classId = 0;   // 非启用班级不认，防止挂无效标记
}

$failTarget = 'admin/schedule.php' . ($act === 'edit' ? '?act=edit&id=' . $id . '&msg=err' : '?msg=err');

// 签到设置：管理员可在排课页直接设定（教练在点名台也能改，以最后一次写入为准）。
// ⚠️ 非法值一律拒绝而不是「就近取值」：静默纠正会把「一键签到」这类开关悄悄改掉，
//    而它决定了学员能不能绕过二维码/签到码签到，必须让调用方看到失败。
// ⚠️ 缺省时按最严格的一侧取值：sign_mode=0（只看二维码）、direct_sign=0（不允许一键签到）。
$signMode   = v_post_int('sign_mode', ATT_MODE_QR);
$directSign = v_post_int('direct_sign', ATT_DIRECT_OFF);
if (!v_in($signMode, array_keys(att_mode_options())) || !v_in($directSign, [ATT_DIRECT_OFF, ATT_DIRECT_ON])) {
    header('Location: ' . site_url($failTarget));
    exit;
}

// 后端校验：时间格式 + 日历有效性（v_dt 挡掉 2026-09-31、25:00 这类不存在的日期时间）
if (!v_all([
    (bool)$studentIds, (bool)$coachIds, $courtId > 0, $courseId > 0,
    v_dt($startTime), v_dt($endTime),
    $endTime > $startTime,
    v_len($remark, 0, 200),
])) {
    header('Location: ' . site_url($failTarget));
    exit;
}

// 校验对象存在（新增要求学员/教练在职；编辑仅要求存在，避免在职状态变化后无法修改历史排课）
$requireActive = ($act !== 'edit');
foreach ($studentIds as $sid) {
    $sql = "SELECT COUNT(*) FROM student WHERE id=?" . ($requireActive ? " AND status=1" : "");
    $cnt = $pdo->prepare($sql); $cnt->execute([$sid]);
    if ((int)$cnt->fetchColumn() === 0) { header('Location: ' . site_url($failTarget)); exit; }
}
foreach ($coachIds as $cid) {
    $sql = "SELECT COUNT(*) FROM coach WHERE id=?" . ($requireActive ? " AND status=1" : "");
    $cnt = $pdo->prepare($sql); $cnt->execute([$cid]);
    if ((int)$cnt->fetchColumn() === 0) { header('Location: ' . site_url($failTarget)); exit; }
}
foreach (['court' => $courtId, 'course' => $courseId] as $t => $tid) {
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM {$t} WHERE id=?");
    $cnt->execute([$tid]);
    if ((int)$cnt->fetchColumn() === 0) { header('Location: ' . site_url($failTarget)); exit; }
}

// ============ 冲突 / 场地维护时段校验（实现见 lib/schedule_guard.php） ============
// ⚠️ 冲突比对必须覆盖 coach_ids 多值列：一条排课可含多名教练，
//    只查 coach_id（首个教练那一列）会漏掉「作为第 2、3 位教练参与」的冲突。
$checkConflict = function (array $coachIds, int $courtId, string $start, string $end, int $excludeId = 0, array $excludeIds = []) use ($pdo) {
    $ex = $excludeIds;
    if ($excludeId > 0) $ex[] = $excludeId;
    return sched_conflicts($pdo, $start, $end, $coachIds, $courtId, $ex);
};

$checkMaintain = function (int $courtId, string $start, string $end) use ($pdo) {
    return sched_court_in_maintain($pdo, $courtId, $start, $end);
};

if ($act === 'edit' && $id > 0) {
    // 仅"待上课"(0) 的排课允许修改：已完成会与课时流水脱节，已取消/请假待审/上课中不应直接改时间
    $cur = $pdo->prepare("SELECT * FROM schedule WHERE id=?");
    $cur->execute([$id]);
    $curRow = $cur->fetch();
    if (!$curRow || (int)$curRow['status'] !== 0) {
        header('Location: ' . site_url('admin/schedule.php?msg=staterr'));
        exit;
    }
    // 修改排课：先校验冲突（排除自身），再更新
    if ($checkMaintain($courtId, $startTime, $endTime)) {
        header('Location: ' . site_url('admin/schedule.php?act=edit&id=' . $id . '&msg=maintain'));
        exit;
    }
    // 教练/场地冲突：排除自身；任一教练或场地冲突即拦截，并把明细回传给页面
    $conf = $checkConflict($coachIds, $courtId, $startTime, $endTime, $id);
    if ($conf) {
        log_operation('排课修改失败', '排课ID=' . $id . ' ' . sched_conflict_text($conf));
        header('Location: ' . site_url('admin/schedule.php?act=edit&id=' . $id . '&msg=conflict&cd=' . urlencode(sched_conflict_text($conf))));
        exit;
    }
    // 学员时段冲突：同一个学员不能在同一时段出现在两节课上（v13 补上）
    // 多人班 + 补课很容易撞，撞了就会重复扣课时，家长发现时已经扣完。
    $stuConf = sched_student_conflicts($pdo, $startTime, $endTime, $studentIds, [$id]);
    if ($stuConf) {
        log_operation('排课修改失败', '排课ID=' . $id . ' ' . sched_student_conflict_text($stuConf));
        header('Location: ' . site_url('admin/schedule.php?act=edit&id=' . $id . '&msg=stuconf&cd=' . urlencode(sched_student_conflict_text($stuConf))));
        exit;
    }
    $pdo->prepare("UPDATE schedule SET student_id=?, coach_id=?, student_ids=?, coach_ids=?, class_id=?, court_id=?, course_id=?, start_time=?, end_time=?, sign_mode=?, direct_sign=?, remark=?, updated_at=? WHERE id=?")
        ->execute([$studentId, $coachId, $studentCsv, $coachCsv, $classId, $courtId, $courseId, $startTime, $endTime, $signMode, $directSign, $remark, date('Y-m-d H:i:s'), $id]);
    log_operation('排课修改', '排课ID=' . $id . ' 学员' . count($studentIds) . '名 教练' . count($coachIds) . '名'
        . ' 签到方式=' . att_mode_label(['sign_mode' => $signMode]) . ' 一键签到=' . att_direct_label(['direct_sign' => $directSign]));
    foreach ($studentIds as $sid) {
        notice_to_student($sid, '排课已修改', '您的排课已修改为：' . $startTime . ' ~ ' . $endTime, true);
    }
    foreach ($coachIds as $cid) {
        mail_notify_coach($cid, '排课已修改', '您的排课已修改为：' . $startTime . ' ~ ' . $endTime . '（学员：' . implode('、', sched_names($pdo, $studentIds, 'student')) . '），请留意课表。');
    }
    header('Location: ' . site_url('admin/schedule.php?msg=editok'));
    exit;
}

// ============ 新增排课：每个时段仅生成 1 条记录，承载全部教练与学员（含批量周期排课） ============
// 计算每节排课的开始/结束时间（周期排课则按周重复）
$schedList = [[$startTime, $endTime]];
if ($batch) {
    $schedList = [];
    $stTs = strtotime($startTime);
    $edTs = strtotime($endTime);
    $dur = $edTs - $stTs;
    for ($i = 0; $i < $repeatWeeks; $i++) {
        $schedList[] = [date('Y-m-d H:i:s', $stTs + $i * 7 * 86400), date('Y-m-d H:i:s', $stTs + $i * 7 * 86400 + $dur)];
    }
}

$pdo->beginTransaction();
$created = 0;
$failed = [];
$createdIds = [];    // 本批次已创建的排课ID（同一批次内不互比冲突）
$now = date('Y-m-d H:i:s');
try {
    foreach ($schedList as $i => [$st, $et]) {
        // 维护时段校验
        if ($checkMaintain($courtId, $st, $et)) {
            $m = $st . ' 场地维护时段';
            if (!in_array($m, $failed, true)) $failed[] = $m;
            continue;
        }
        // 冲突校验：所选教练（含 coach_ids 里的每一位）或场地与既有排课时间重叠即跳过该时段
        $conf = $checkConflict($coachIds, $courtId, $st, $et, 0, $createdIds);
        if ($conf) {
            $m = $st . ' ' . sched_conflict_text($conf);
            if (!in_array($m, $failed, true)) $failed[] = $m;
            continue;
        }
        // 学员时段冲突：同一学员在同一时段不能有两节课（否则会重复扣课时）
        $stuConf = sched_student_conflicts($pdo, $st, $et, $studentIds, $createdIds);
        if ($stuConf) {
            $m = $st . ' ' . sched_student_conflict_text($stuConf);
            if (!in_array($m, $failed, true)) $failed[] = $m;
            continue;
        }
        // 单条记录：student_id/coach_id 存第一个，student_ids/coach_ids 存全部
        // sign_mode/direct_sign 由管理员在排课表单里设定（批量周期排课则各轮同一份设置）
        $pdo->prepare("INSERT INTO schedule(student_id,coach_id,student_ids,coach_ids,class_id,court_id,course_id,start_time,end_time,sign_mode,direct_sign,status,remark,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,0,?,?,?)")
            ->execute([$studentId, $coachId, $studentCsv, $coachCsv, $classId, $courtId, $courseId, $st, $et, $signMode, $directSign, $remark, $now, $now]);
        $createdIds[] = (int)$pdo->lastInsertId();
        $created++;
    }
    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    header('Location: ' . site_url('admin/schedule.php?msg=err'));
    exit;
}

// 写操作日志与学员通知（每位学员一条通知）
// ⚠️ 日志正文必须带上本次创建的排课ID：否则事后无从判断「批量周期排课到底建了哪几条」，
//    测试也无法按 ID 精确定位并回收（只能靠内容里没有的时间/计数瞎猜）。
$idTxt   = $createdIds ? ' 排课ID=' . implode(',', $createdIds) : '';
$cntInfo = "学员" . count($studentIds) . "名 教练" . count($coachIds) . "名 成功创建 {$created} 条排课记录" . $idTxt;
$failInfo = $failed ? " 跳过：" . implode(';', $failed) : '';
// 教练可排时段提醒（v13）：不拦截，只在日志里留一句「这节排在了他登记之外的时间」，
// 事后复盘为什么会有代课/临时加课时有据可查。
require_once __DIR__ . '/../lib/coach_avail.php';
$availTips = [];
foreach ($coachIds as $cid) {
    $chkA = coach_avail_check($pdo, (int)$cid, $startTime, $endTime);
    if ($chkA['state'] === 'off' || $chkA['state'] === 'outside') {
        $nmQ = $pdo->prepare("SELECT name FROM coach WHERE id=?");
        $nmQ->execute([(int)$cid]);
        $availTips[] = (string)$nmQ->fetchColumn() . '：' . $chkA['text'];
    }
}
if ($availTips) $failInfo .= ' 时段提醒：' . implode('；', $availTips);
log_operation('排课新增', $cntInfo . $failInfo);
if ($created > 0) {
    $title = $batch ? "周期排课已创建" : "排课已创建";
    foreach ($studentIds as $sid) {
        notice_to_student($sid, $title, "已为您新增 {$created} 条排课记录，开始时间：" . $startTime . "，请在「我的课表」查看。", true);
    }
    foreach ($coachIds as $cid) {
        mail_notify_coach($cid, $title, "已为您安排 {$created} 条排课，开始时间：" . $startTime . "，请在「我的课表」查看。");
    }
}
// 被跳过的时段把原因一并回传到列表页（否则管理员只能看到「部分跳过」却不知为何）
$cdParam = $failed ? '&cd=' . urlencode(implode('；', $failed)) : '';

// 补课回写：从「请假审核 → 安排补课」进来的，把新排课挂到该请假单上（只挂第一条）
$makeupLeave = v_post_int('makeup_leave');
if ($makeupLeave > 0 && $createdIds && !$batch) {
    require_once __DIR__ . '/../lib/leave_audit.php';
    $mk = leave_makeup_save($pdo, $makeupLeave, (int)$createdIds[0]);
    if (!$mk['ok']) {
        // 排课已建好，只是没挂上；把原因写进日志，避免「界面说成功、单据却空白」
        log_operation('补课回写失败', "请假ID={$makeupLeave} 排课ID={$createdIds[0]} 原因={$mk['code']}");
    }
}
header('Location: ' . site_url('admin/schedule.php?msg=' . ($created > 0 ? ($failed ? 'partok' : 'ok') : 'err') . $cdParam));
exit;
