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
            $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,change_num,type,remark,created_by,created_at)
                           VALUES(?,?,0,'请假通过','请假申请已通过，该学员本次课不消耗课时',?,?)")
                ->execute([$la['student_id'], $schedId, $actor, $now]);

            $title   = '请假审核已通过';
            $content = '您的请假申请（排课时间：' . $la['start_time'] . '）已审核通过，本次课程无需到场且不消耗课时。';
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
    notice_to_student((int)$la['student_id'], $title, $content, true);

    return [
        'ok' => true, 'code' => 'ok',
        'title' => $title, 'content' => $content,
        'schedule_id' => $schedId,
        'student_id'  => (int)$la['student_id'],
        'stu_name'    => (string)$la['stu_name'],
    ];
}
