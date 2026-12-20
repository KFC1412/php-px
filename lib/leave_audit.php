<?php
/**
 * 请假审核 —— 后台与教练端**共用的唯一实现**
 * ------------------------------------------------------------------
 * 为什么抽成库：审核规则本身有分支（单人排课 vs 多人班级的状态回退、课时凭证流水、通知文案），
 * 若后台与教练端各写一份，极易在使用中悄悄漂移（本项目历史上多次吃过复制粘贴的亏）。
 *
 * 审核语义（学员级请假）：
 *   通过：单人排课 → 整条排课置已取消(3)
 *         多人班级 → 其他学员不受影响；仅当该班全部学员都已获准请假，才整条置已取消(3)
 *         并写一条 change_num=0 的 lesson_log 作为「审核凭证」（0 变动，不影响 remain_lesson）
 *   驳回：单人排课 → 排课恢复待上课(0)；多人班级 → 状态本就未变，无需回退
 *
 * 调用方职责：自己做归属校验（教练端必须验证该排课确实是本人授课），再调用本库完成审核。
 */

if (!function_exists('sched_id_list')) {
    require_once __DIR__ . '/../config.php';
}

/** 载入请假申请（带排课/学员/课程信息），不存在返回 null */
function leave_load(PDO $pdo, int $leaveId): ?array {
    $st = $pdo->prepare("SELECT la.*, s.start_time, s.end_time, s.status AS sched_status,
                                s.coach_id, s.coach_ids, s.student_id, s.student_ids,
                                st.name AS stu_name, st.phone AS stu_phone, cr.name AS course_name
                         FROM leave_apply la
                         LEFT JOIN schedule s  ON la.schedule_id = s.id
                         LEFT JOIN student  st ON la.student_id  = st.id
                         LEFT JOIN course   cr ON s.course_id    = cr.id
                         WHERE la.id=?");
    $st->execute([$leaveId]);
    $r = $st->fetch();
    return $r ?: null;
}

/** 排课状态 → [中文, 徽章类]（与各端统一下拉一份，避免每页各写一遍） */
function sched_status_meta(int $status): array {
    $m = [0 => ['待上课', 'orange'], 1 => ['已上完', 'green'], 2 => ['请假待审', 'blue'],
          3 => ['已取消', 'gray'], 4 => ['上课中', 'red']];
    return $m[$status] ?? ['未知', 'gray'];
}

/**
 * 「某学员在某次排课」上的最终状态 —— 状态列与请假情况联动用
 * 把排课状态与该学员的请假审核结果合成**一个**主徽章，并给出补充说明。
 * 为什么不直接并排显示两个徽章：学员看到"待上课 + 请假待审"会以为还要去上课，
 * 合成后主徽章直接回答"这节课到底去不去"。
 *
 * @param ?int $auditStatus 该学员此课的请假审核状态；null 表示没有请假记录
 * @return array{0:string,1:string,2:string} [主文案, 徽章类, 补充说明(可为空)]
 */
function sched_student_state(int $schedStatus, ?int $auditStatus): array {
    $sm = sched_status_meta($schedStatus);
    if ($auditStatus === null) return [$sm[0], $sm[1], ''];

    $note = '排课：' . $sm[0];
    if ($auditStatus === 0) return ['请假待审', 'orange', $note];
    if ($auditStatus === 1) {
        // 已获准请假：单人排课会被整条取消，此时直接说清楚
        return $schedStatus === 3 ? ['已请假（该课已取消）', 'blue', ''] : ['已请假（本课不计课时）', 'blue', $note];
    }
    return ['请假被驳回', 'red', $note];
}

/** 该教练是否是这条请假对应排课的授课教练（CSV 多值匹配） */
function leave_belongs_coach(array $la, int $coachId): bool {
    return in_array($coachId, sched_id_list($la, 'coach_ids', 'coach_id'), true);
}

/**
 * 补课闭环：把「这次请假」与「补的那节课」绑起来。
 *
 * 业务口径（写进页面提示，避免家长误解）：
 *   · 请假通过时**不扣**课时（本次课不计课时）；
 *   · 补课那天照常上课、照常扣 1 课时 —— 相当于把请掉的这节课挪到补课那天上；
 *   · 一次请假原则上补一次；原补课若被取消（status=3），允许重新安排，覆盖旧关联。
 *
 * @return array{ok:bool, code:string} code: ok | badleave | notpassed | handled | badsched | dberr
 */
function leave_makeup_save(PDO $pdo, int $leaveId, int $schedId): array {
    $la = leave_load($pdo, $leaveId);
    if (!$la) return ['ok' => false, 'code' => 'badleave'];
    if ((int)$la['audit_status'] !== 1) return ['ok' => false, 'code' => 'notpassed'];

    // 新排课必须存在、且包含该学员（防止补课挂到别人课上）
    $st = $pdo->prepare("SELECT id, status, student_id, student_ids, start_time FROM schedule WHERE id=?");
    $st->execute([$schedId]);
    $sc = $st->fetch();
    if (!$sc) return ['ok' => false, 'code' => 'badsched'];
    if (!in_array((int)$la['student_id'], sched_id_list($sc, 'student_ids', 'student_id'), true)) {
        return ['ok' => false, 'code' => 'badsched'];
    }

    // 已有补课（不论是否同一节课）→ 只要那节课没被取消，就视为「已安排」，不重复挂。
    // 以前这里写成 $oldId !== $schedId 才拦，导致同一个排课被重复提交时会重复写库、
    // 重复给学员发「补课已安排」通知。已安排要改期，请先取消那节课再重排。
    $oldId = (int)($la['makeup_schedule_id'] ?? 0);
    if ($oldId > 0) {
        $q = $pdo->prepare("SELECT status FROM schedule WHERE id=?");
        $q->execute([$oldId]);
        $oldStatus = $q->fetchColumn();
        if ($oldStatus !== false && (int)$oldStatus !== 3) return ['ok' => false, 'code' => 'handled'];
    }

    try {
        // makeup_at 存的是**补课上课时间**（与列表「已补课 时间」一致），不是安排时刻
        $pdo->prepare("UPDATE leave_apply SET makeup_schedule_id=?, makeup_at=? WHERE id=?")
            ->execute([$schedId, (string)$sc['start_time'], $leaveId]);
    } catch (PDOException $e) {
        return ['ok' => false, 'code' => 'dberr'];
    }

    log_operation('安排补课', "请假ID={$leaveId} 学员={$la['stu_name']} 原课=" . ($la['start_time'] ?? '')
        . " 补课排课ID={$schedId} 时间=" . $sc['start_time']);
    notice_to_student((int)$la['student_id'], '补课已安排',
        '您 ' . ($la['start_time'] ?? '') . ' 请假的这节课，已安排在 ' . $sc['start_time'] . ' 补课，请按时到场；'
        . '补课当天照常计 1 课时。', true);

    return ['ok' => true, 'code' => 'ok'];
}

/** 请假的补课展示文案：[文案, 徽章类] */
function leave_makeup_meta(array $la, ?array $sched = null): array {
    $mid = (int)($la['makeup_schedule_id'] ?? 0);
    if ($mid <= 0) return ['未安排', 'gray'];
    if (!$sched) return ['已安排', 'green'];
    if ((int)$sched['status'] === 3) return ['补课已取消，可重排', 'red'];
    return ['已补课 ' . (string)$sched['start_time'], 'green'];
}

/**
 * 执行审核
 * @param string $act   pass | reject
 * @param string $actor 审核人标识，写入 leave_apply.audit_by（后台用用户名；教练端用「教练:姓名」）
 * @return array{ok:bool, code:string, title?:string, content?:string, schedule_id?:int, student_id?:int, stu_name?:string}
 *         code: ok | badact | notfound | handled | dberr
 */
function leave_audit(PDO $pdo, int $leaveId, string $act, string $actor): array {
    if (!in_array($act, ['pass', 'reject'], true)) return ['ok' => false, 'code' => 'badact'];

    $la = leave_load($pdo, $leaveId);
    if (!$la) return ['ok' => false, 'code' => 'notfound'];
    if ((int)$la['audit_status'] !== 0) return ['ok' => false, 'code' => 'handled'];

    $schedId = (int)$la['schedule_id'];
    $stuIds  = sched_id_list($la, 'student_ids', 'student_id');
    $isSolo  = count($stuIds) <= 1;
    $now     = date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        if ($act === 'pass') {
            $pdo->prepare("UPDATE leave_apply SET audit_status=1, audit_by=?, audit_time=? WHERE id=?")
                ->execute([$actor, $now, $leaveId]);

            if ($isSolo) {
                // 单人排课：整条排课取消
                $pdo->prepare("UPDATE schedule SET status=3, updated_at=? WHERE id=?")->execute([$now, $schedId]);
            } else {
                // 多人班级：仅当该班全部学员都已获准请假时才取消整条排课
                $ph = implode(',', array_fill(0, count($stuIds), '?'));
                $cnt = $pdo->prepare("SELECT COUNT(DISTINCT student_id) FROM leave_apply WHERE schedule_id=? AND audit_status=1 AND student_id IN ({$ph})");
                $cnt->execute(array_merge([$schedId], $stuIds));
                if ((int)$cnt->fetchColumn() >= count($stuIds)) {
                    $pdo->prepare("UPDATE schedule SET status=3, updated_at=? WHERE id=?")->execute([$now, $schedId]);
                }
            }

            // 写一条 0 变动流水作为审核凭证（change_num=0 不影响 remain_lesson）
            $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,contract_id,change_num,type,remark,created_by,created_at)
                           VALUES(?,?,0,0,'请假通过','请假申请已通过，该学员本次课不消耗课时',?,?)")
                ->execute([$la['student_id'], $schedId, $actor, $now]);

            // ⚠️ 清理该学员在本课的考勤记录：请假通过后不再参与考勤，
            //    若学员此前已扫码签到（attendance 已有出勤记录），必须一并删除，
            //    否则会出现「学员端显示已出勤，但 finish 不扣课时」的口径错位。
            $pdo->prepare("DELETE FROM attendance WHERE schedule_id=? AND student_id=?")
                ->execute([$schedId, (int)$la['student_id']]);

            $title   = '请假审核已通过';
            $content = '您的请假申请（排课时间：' . $la['start_time'] . '）已审核通过，本次课程无需到场且不消耗课时，此前的签到记录已清除。'
                . '如需补课，请在学员端「申请补课」里挑选空位提交，管理员确认后即可上课。';
        } else {
            $pdo->prepare("UPDATE leave_apply SET audit_status=2, audit_by=?, audit_time=? WHERE id=?")
                ->execute([$actor, $now, $leaveId]);
            // ⚠️ 只有排课当前确实处于「请假待审(2)」时才恢复待上课(0)。
            // 旧实现无条件 `UPDATE status=0`，会在「排课已被取消(3) 但请假还挂着待审」时
            // 把整条排课**起死回生**（已取消的课被驳回请假一下变成待上课）。已完成(1)/上课中(4) 同理不该被改。
            if ($isSolo && (int)$la['sched_status'] === 2) {
                $pdo->prepare("UPDATE schedule SET status=0, updated_at=? WHERE id=?")->execute([$now, $schedId]);
            }
            $title   = '请假审核已驳回';
            $content = '您的请假申请（排课时间：' . $la['start_time'] . '）已被驳回，请按时上课。';
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'code' => 'dberr'];
    }

    // 通知与操作日志放在事务外：写日志失败不应回滚已完成的审核
    log_operation($title, "请假申请ID={$leaveId} 排课ID={$schedId} 学员={$la['stu_name']} 审核人={$actor}");

    // v14：请假通过 → 自动推荐可补课时段（取未来 14 天、同课程优先的前 3 个空位），
    // 直接写进通过通知里，家长不用再自己翻课表找空位；失败不影响审核结果。
    $slots = [];
    $slotText = '';
    if ($act === 'pass') {
        try {
            require_once __DIR__ . '/makeup.php';
            $allSlots = makeup_slots($pdo, (int)$la['student_id'], 14, (int)($la['course_id'] ?? 0));
            $slots = array_slice($allSlots, 0, 3);
            if ($slots) {
                $slotText = "\n系统为您找到 " . count($allSlots) . " 个可补课时段，推荐：\n";
                foreach ($slots as $i => $sl) {
                    $slotText .= ($i + 1) . '. ' . mb_substr((string)$sl['start_time'], 0, 16)
                        . '《' . ((string)($sl['course_name'] ?? '') !== '' ? (string)$sl['course_name'] : '羽毛球课') . '》'
                        . ' ' . ((string)($sl['coach_name'] ?? '') !== '' ? (string)$sl['coach_name'] : '教练待定')
                        . ' / ' . ((string)($sl['court_name'] ?? '') !== '' ? (string)$sl['court_name'] : '场地待定') . "\n";
                }
                $slotText .= '可在「申请补课」里选位提交。';
            } else {
                // 暂无空位时给出明确引导，避免学员/家长以为系统会自动安排而干等
                $slotText = "\n目前暂无可补课时段。请在学员端「申请补课」页留意最新空位；也可联系教练/前台协助安排。";
            }
        } catch (Throwable $e) { $slots = []; $slotText = ''; }
    }
    notice_to_student((int)$la['student_id'], $title, $content . $slotText, true);

    // 补课引导已合并到「申请补课」：通过通知里直接推荐空位或引导学员自助申请（见上方 slotText）。

    return [
        'ok' => true, 'code' => 'ok',
        'title' => $title, 'content' => $content,
        'schedule_id' => $schedId,
        'student_id'  => (int)$la['student_id'],
        'stu_name'    => (string)$la['stu_name'],
        'slots'       => $slots,
    ];
}
