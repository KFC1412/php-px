<?php
/**
 * 学员自助补课申请（2026-12-16 新增，SCHEMA_VER=13）
 * ============================================================================
 * 在此之前，「补课」这件事完全发生在系统之外：学员请假 → 管理员在后台点「找空位」
 * → 自己打电话或发微信问家长能不能来 → 家长回复 → 管理员再去排课页加人。
 * 系统只记录结果，承担不了沟通过程。
 *
 * 现在的分工：
 *   学员端：自己进来挑可选时段，提交申请（有说明栏）
 *   后台：看到待确认清单，一键通过（自动占位）或驳回（可写原因）
 *
 * 三条不做的事（避免把简单问题做复杂）：
 *   ① 不自动通过。班额有限，先到先得，最终仍要人确认一次，否则两个学员能抢到一个位子。
 *   ② 不在这里扣课时。扣减统一发生在「标记已上完」，与正常排课同一条路径，
 *      否则补课生会走另一套记账逻辑，日后对账必然对不上。
 *   ③ 不新建排课。补课是「加入已有的一节课」，不是「给某个人开一节课」。
 *
 * 状态机（makeup_book.status）：
 *   0 待确认 → 1 已通过（已占位） / 2 已驳回 / 3 已取消
 */

// 依赖：class_size_max()（班额上限，读 web_setting.class_size_max）
// 这个函数在 lib/leave_policy.php 里定义，本文件被 student/makeup_do.php、
// admin/makeup_do.php 等直接 require，必须自己带上依赖，否则会「500 未定义函数」。
require_once __DIR__ . '/leave_policy.php';

/** 状态 → [文案, 徽章色] */
function makeup_status_meta(int $s): array {
    $m = [0 => ['待确认', 'orange'], 1 => ['已通过', 'green'], 2 => ['已驳回', 'red'], 3 => ['已取消', 'gray']];
    return $m[$s] ?? ['未知', 'gray'];
}

/**
 * 学员可选的补课时段
 * 空位口径：未来 N 天内、待上课/上课中、未满班、本人不在名单、未开始。
 * @return array<int,array> 每行含 joined（已报名人数）
 */
function makeup_slots(PDO $pdo, int $studentId, int $days = 14, int $courseId = 0): array {
    if ($studentId <= 0) return [];
    $max  = class_size_max($pdo);
    $from = date('Y-m-d H:i:s', time() + 1800);       // 至少留 30 分钟路程时间，避免刚提交就上课
    $to   = date('Y-m-d H:i:s', strtotime('+' . max(1, min(60, $days)) . ' days'));
    $sql  = "SELECT sc.*, co.name AS course_name, ch.name AS coach_name, ct.name AS court_name
             FROM schedule sc
             LEFT JOIN course co ON sc.course_id = co.id
             LEFT JOIN coach  ch ON sc.coach_id  = ch.id
             LEFT JOIN court  ct ON sc.court_id  = ct.id
             WHERE sc.start_time BETWEEN ? AND ?
               AND sc.status IN (0,4)
               AND IFNULL(sc.deleted_at,'') = ''";
    $prm = [$from, $to];
    if ($courseId > 0) { $sql .= " AND sc.course_id = ?"; $prm[] = $courseId; }
    $sql .= " ORDER BY sc.start_time ASC LIMIT 200";
    $st = $pdo->prepare($sql);
    $st->execute($prm);

    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $ids = array_filter(array_map('intval', explode(',', (string)$r['student_ids'])));
        if ((int)$r['student_id'] > 0) $ids[] = (int)$r['student_id'];
        $ids = array_values(array_unique(array_filter($ids)));
        if (count($ids) >= $max) continue;                  // 已满班
        if (in_array($studentId, $ids, true)) continue;      // 本来就在这节课上
        $r['joined'] = count($ids);
        $r['left']   = max(0, $max - count($ids));
        $rows[] = $r;
    }
    return $rows;
}

/** 某学员的申请记录（含课程/教练/场地/时间，按状态排序） */
function makeup_mine(PDO $pdo, int $studentId, int $limit = 50): array {
    $st = $pdo->prepare("SELECT m.*, sc.start_time, sc.end_time, co.name AS course_name,
                                ch.name AS coach_name, ct.name AS court_name
                         FROM makeup_book m
                         LEFT JOIN schedule sc ON m.schedule_id = sc.id
                         LEFT JOIN course  co ON sc.course_id = co.id
                         LEFT JOIN coach   ch ON sc.coach_id  = ch.id
                         LEFT JOIN court   ct ON sc.court_id  = ct.id
                         WHERE m.student_id = ?
                         ORDER BY CASE m.status WHEN 0 THEN 0 WHEN 1 THEN 1 ELSE 2 END, m.id DESC
                         LIMIT " . max(1, min(200, $limit)));
    $st->execute([$studentId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 后台待确认清单（status=null 取全部） */
function makeup_list(PDO $pdo, ?int $status = 0, int $limit = 200): array {
    $sql = "SELECT m.*, s.name AS stu_name, s.phone AS stu_phone, s.remain_lesson,
                   sc.start_time, sc.end_time, sc.status AS sc_status, sc.student_ids,
                   co.name AS course_name, ch.name AS coach_name, ct.name AS court_name
            FROM makeup_book m
            LEFT JOIN student s  ON m.student_id = s.id
            LEFT JOIN schedule sc ON m.schedule_id = sc.id
            LEFT JOIN course  co ON sc.course_id = co.id
            LEFT JOIN coach   ch ON sc.coach_id  = ch.id
            LEFT JOIN court   ct ON sc.court_id  = ct.id
            WHERE 1=1";
    $prm = [];
    if ($status !== null) { $sql .= " AND m.status = ?"; $prm[] = $status; }
    $sql .= " ORDER BY CASE m.status WHEN 0 THEN 0 WHEN 1 THEN 1 ELSE 2 END, m.id DESC LIMIT " . max(1, min(500, $limit));
    $st = $pdo->prepare($sql);
    $st->execute($prm);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 待确认条数（后台首页角标用） */
function makeup_pending_count(PDO $pdo): int {
    try { return (int)$pdo->query("SELECT COUNT(*) FROM makeup_book WHERE status=0")->fetchColumn(); }
    catch (PDOException $e) { return 0; }
}

/**
 * 学员提交申请
 * @return array{ok:bool, code:string, msg:string, id?:int}
 */
function makeup_apply(PDO $pdo, int $studentId, int $scheduleId, string $remark = '', int $leaveId = 0): array {
    if ($studentId <= 0) return ['ok' => false, 'code' => 'nostudent', 'msg' => '学员不存在'];
    $st = $pdo->prepare("SELECT id,name,remain_lesson,status FROM student WHERE id=?");
    $st->execute([$studentId]);
    $stu = $st->fetch(PDO::FETCH_ASSOC);
    if (!$stu) return ['ok' => false, 'code' => 'nostudent', 'msg' => '学员不存在'];
    if ((int)$stu['status'] !== 1) return ['ok' => false, 'code' => 'stuoff', 'msg' => '账号状态异常，请联系机构前台'];

    $st = $pdo->prepare("SELECT * FROM schedule WHERE id=? AND IFNULL(deleted_at,'')=''");
    $st->execute([$scheduleId]);
    $sc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sc) return ['ok' => false, 'code' => 'nosched', 'msg' => '该节课不存在或已取消'];
    if (!in_array((int)$sc['status'], [0, 4], true)) return ['ok' => false, 'code' => 'closed', 'msg' => '该节课已上完或已取消，无法申请补课'];
    if (strtotime((string)$sc['start_time']) < time() + 1800) return ['ok' => false, 'code' => 'late', 'msg' => '距离上课不足 30 分钟，请直接联系教练'];

    $ids = array_filter(array_map('intval', explode(',', (string)$sc['student_ids'])));
    if ((int)$sc['student_id'] > 0) $ids[] = (int)$sc['student_id'];
    $ids = array_values(array_unique(array_filter($ids)));
    if (in_array($studentId, $ids, true)) return ['ok' => false, 'code' => 'already', 'msg' => '你已在这节课的名单里，无需申请'];
    if (count($ids) >= class_size_max($pdo)) return ['ok' => false, 'code' => 'full', 'msg' => '该时段人数已满，请选择其他时间'];

    // 同一节课不允许挂两条待确认申请（否则通过时会把同一个人加两次）
    $st = $pdo->prepare("SELECT id FROM makeup_book WHERE student_id=? AND schedule_id=? AND status=0");
    $st->execute([$studentId, $scheduleId]);
    if ((int)$st->fetchColumn() > 0) return ['ok' => false, 'code' => 'dup', 'msg' => '这节课你已经提交过申请，请等待确认'];

    $now = date('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO makeup_book(student_id,leave_id,schedule_id,status,remark,created_at) VALUES(?,?,?,0,?,?)")
        ->execute([$studentId, max(0, $leaveId), $scheduleId, mb_substr($remark, 0, 200), $now]);
    $id = (int)$pdo->lastInsertId();

    log_operation('补课申请提交', '申请ID=' . $id . ' 学员=' . $stu['name'] . ' ID=' . $studentId
        . ' 排课ID=' . $scheduleId . ' 上课时间=' . $sc['start_time'] . ($remark !== '' ? ' 说明=' . $remark : ''));

    // 后台不需要额外推送：首页与补课页都显示「待确认 N 条」角标，进来就能看到
    return ['ok' => true, 'code' => 'ok', 'msg' => '申请已提交，等待机构确认', 'id' => $id];
}

/** 学员撤销自己的待确认申请 */
function makeup_cancel(PDO $pdo, int $id, int $studentId): array {
    $st = $pdo->prepare("SELECT * FROM makeup_book WHERE id=? AND student_id=?");
    $st->execute([$id, $studentId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['ok' => false, 'msg' => '申请不存在'];
    if ((int)$row['status'] !== 0) return ['ok' => false, 'msg' => '只有待确认的申请可以撤销'];
    $pdo->prepare("UPDATE makeup_book SET status=3, audit_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $id]);
    log_operation('补课申请撤销', '申请ID=' . $id . ' 学员ID=' . $studentId);
    return ['ok' => true, 'msg' => '已撤销'];
}

/**
 * 通过申请：把学员加进这节课的名单（占位），并通知学员。
 * 注意：这里不写 lesson_log，课时统一在「标记已上完」时扣减。
 * @return array{ok:bool, code:string, msg:string}
 */
function makeup_approve(PDO $pdo, int $id, string $by, string $note = ''): array {
    $st = $pdo->prepare("SELECT * FROM makeup_book WHERE id=?");
    $st->execute([$id]);
    $mb = $st->fetch(PDO::FETCH_ASSOC);
    if (!$mb) return ['ok' => false, 'code' => 'notfound', 'msg' => '申请不存在'];
    if ((int)$mb['status'] !== 0) return ['ok' => false, 'code' => 'handled', 'msg' => '该申请已处理过'];

    $sid = (int)$mb['student_id'];
    $scId = (int)$mb['schedule_id'];

    $st = $pdo->prepare("SELECT * FROM schedule WHERE id=? AND IFNULL(deleted_at,'')=''");
    $st->execute([$scId]);
    $sc = $st->fetch(PDO::FETCH_ASSOC);
    if (!$sc) return ['ok' => false, 'code' => 'nosched', 'msg' => '该节课已删除，无法通过'];
    if (!in_array((int)$sc['status'], [0, 4], true)) return ['ok' => false, 'code' => 'closed', 'msg' => '该节课已上完或已取消，请驳回该申请'];

    $ids = array_filter(array_map('intval', explode(',', (string)$sc['student_ids'])));
    if ((int)$sc['student_id'] > 0) $ids[] = (int)$sc['student_id'];
    $ids = array_values(array_unique(array_filter($ids)));
    if (in_array($sid, $ids, true)) {
        // 名单里已经有他（可能管理员手动加过），直接把申请置为通过，避免出现「已加人但申请还挂着」
        $pdo->prepare("UPDATE makeup_book SET status=1, audit_by=?, audit_at=?, audit_note=? WHERE id=?")
            ->execute([$by, date('Y-m-d H:i:s'), mb_substr($note, 0, 200), $id]);
        return ['ok' => true, 'code' => 'alreadin', 'msg' => '该学员已在这节课名单中，申请已置为通过'];
    }
    if (count($ids) >= class_size_max($pdo)) return ['ok' => false, 'code' => 'full', 'msg' => '该时段人数已满，无法通过'];

    // 学员同一时段只能上一节课：撞了就是排课出错，宁可拦住让人工处理
    $st = $pdo->prepare("SELECT id FROM schedule WHERE id<>? AND IFNULL(deleted_at,'')='' AND status IN (0,4)
                         AND start_time < ? AND end_time > ?
                         AND (',' || REPLACE(student_ids,' ','') || ',') LIKE ? LIMIT 1");
    $st->execute([$scId, $sc['end_time'], $sc['start_time'], '%,' . $sid . ',%']);
    if ((int)$st->fetchColumn() > 0) return ['ok' => false, 'code' => 'conflict', 'msg' => '该学员在此时间段已有其他课程，请先处理冲突'];

    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $newIds = $ids; $newIds[] = $sid;
        $newIds = array_values(array_unique($newIds));
        $first  = (int)$sc['student_id'] > 0 ? (int)$sc['student_id'] : $newIds[0];
        $pdo->prepare("UPDATE schedule SET student_id=?, student_ids=?, updated_at=? WHERE id=?")
            ->execute([$first, implode(',', $newIds), $now, $scId]);
        $pdo->prepare("UPDATE makeup_book SET status=1, audit_by=?, audit_at=?, audit_note=? WHERE id=?")
            ->execute([$by, $now, mb_substr($note, 0, 200), $id]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'code' => 'dberr', 'msg' => '写入失败，请重试'];
    }

    log_operation('补课申请通过', '申请ID=' . $id . ' 学员ID=' . $sid . ' 排课ID=' . $scId
        . ' 上课时间=' . $sc['start_time'] . ($note !== '' ? ' 备注=' . $note : ''), 'schedule:' . $scId);

    try {
        notice_to_student($sid, '补课申请已通过',
            '你的补课申请已通过：' . mb_substr((string)$sc['start_time'], 0, 16) . ' 的课程已把你加入名单。'
            . '这节课照常计 1 课时，请按时到课；如时间冲突请提前联系机构。', true);
    } catch (Throwable $e) { /* 通知失败不影响占位结果 */ }

    return ['ok' => true, 'code' => 'ok', 'msg' => '已通过并占位'];
}

/** 驳回申请 */
function makeup_reject(PDO $pdo, int $id, string $by, string $note = ''): array {
    $st = $pdo->prepare("SELECT * FROM makeup_book WHERE id=?");
    $st->execute([$id]);
    $mb = $st->fetch(PDO::FETCH_ASSOC);
    if (!$mb) return ['ok' => false, 'code' => 'notfound', 'msg' => '申请不存在'];
    if ((int)$mb['status'] !== 0) return ['ok' => false, 'code' => 'handled', 'msg' => '该申请已处理过'];
    $pdo->prepare("UPDATE makeup_book SET status=2, audit_by=?, audit_at=?, audit_note=? WHERE id=?")
        ->execute([$by, date('Y-m-d H:i:s'), mb_substr($note, 0, 200), $id]);
    log_operation('补课申请驳回', '申请ID=' . $id . ' 学员ID=' . $mb['student_id'] . ($note !== '' ? ' 原因=' . $note : ''));
    try {
        notice_to_student((int)$mb['student_id'], '补课申请未通过',
            '你的补课申请未通过。' . ($note !== '' ? '原因：' . $note : '如仍需补课，请选择其他时段重新提交。'), true);
    } catch (Throwable $e) { }
    return ['ok' => true, 'code' => 'ok', 'msg' => '已驳回'];
}