<?php
/**
 * 上课异常 / 伤病记录（v13 新增）
 * ------------------------------------------------------------------
 * 运动培训最容易出纠纷的地方不是课没上，而是「孩子在你这里受了伤，你却拿不出任何记录」。
 * 所以这套东西的重点不是统计，而是留痕三件事：
 *   ① 什么时候、哪节课、哪位教练在场、发生了什么、现场怎么处理的；
 *   ② 有没有通知家长；
 *   ③ 家长有没有确认（确认人 + 时间 + 意见）。
 *
 * 设计取舍：不做伤病"审批流"，登记即生效。真有争议时，需要的是原始记录而不是流程状态。
 */

function injury_level_meta(int $lv): array {
    $m = [1 => ['轻微', 'gray'], 2 => ['需就医', 'orange'], 3 => ['较严重', 'red']];
    return $m[$lv] ?? ['轻微', 'gray'];
}

/** 登记一条异常记录 */
function injury_add(PDO $pdo, array $d, string $by): array {
    $studentId = (int)($d['student_id'] ?? 0);
    $detail    = trim((string)($d['detail'] ?? ''));
    if ($studentId <= 0) return [false, '请选择学员'];
    if (mb_strlen($detail) < 5) return [false, '情况描述至少 5 个字（写清楚发生了什么、哪个部位）'];
    if (mb_strlen($detail) > 1000) $detail = mb_substr($detail, 0, 1000);

    $chk = $pdo->prepare("SELECT name FROM student WHERE id=?");
    $chk->execute([$studentId]);
    $stuName = (string)($chk->fetchColumn() ?: '');
    if ($stuName === '') return [false, '学员不存在'];

    $scheduleId = (int)($d['schedule_id'] ?? 0);
    $coachId    = (int)($d['coach_id'] ?? 0);
    $happenAt   = trim((string)($d['happen_at'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $happenAt)) {
        $happenAt = date('Y-m-d H:i:s');
    } elseif (strlen($happenAt) === 16) {
        $happenAt .= ':00';
    } elseif (strlen($happenAt) === 10) {
        $happenAt .= ' 00:00:00';
    }
    $level  = (int)($d['level'] ?? 1);
    if (!in_array($level, [1, 2, 3], true)) $level = 1;
    $handle = mb_substr(trim((string)($d['handle'] ?? '')), 0, 500);

    $pdo->prepare("INSERT INTO injury_log(student_id,schedule_id,coach_id,happen_at,level,detail,handle,ack_status,created_by,created_at)
                   VALUES(?,?,?,?,?,?,?,0,?,?)")
        ->execute([$studentId, $scheduleId, $coachId, $happenAt, $level, $detail, $handle, $by, date('Y-m-d H:i:s')]);
    $id = (int)$pdo->lastInsertId();

    log_operation('学员异常记录', '学员=' . $stuName . ' ID=' . $studentId . ' 记录ID=' . $id
        . ' 等级=' . injury_level_meta($level)[0] . ' 时间=' . $happenAt . ' 排课ID=' . $scheduleId);

    // 立刻通知家长/学员本人：现场处理完不等于家长知道了，越晚告知越像"瞒着"
    try {
        $tip = '孩子在 ' . mb_substr($happenAt, 0, 16) . ' 的课程中出现身体不适/受伤：'
            . mb_substr($detail, 0, 80) . '。现场处置：' . ($handle !== '' ? $handle : '已作简单处理') . '。'
            . '请登录家长端在「孩子概览 → 健康与异常记录」查看完整记录，并回复教练确认已了解；如有异议请立即联系教练。';
        notice_to_student($studentId, '课程异常记录（请确认）', $tip, true);
    } catch (Throwable $e) { /* 通知失败不影响记录 */ }

    return [true, '已登记' . ($level >= 2 ? '（需就医/较严重，建议当天再次电话确认）' : '')];
}

/** 家长/管理员确认 */
function injury_ack(PDO $pdo, int $id, string $ackName, string $note, string $by): array {
    $st = $pdo->prepare("SELECT * FROM injury_log WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return [false, '记录不存在'];
    $ackName = trim($ackName);
    if ($ackName === '') return [false, '请填写确认人姓名'];
    $pdo->prepare("UPDATE injury_log SET ack_status=1, ack_name=?, ack_at=?, ack_note=? WHERE id=?")
        ->execute([mb_substr($ackName, 0, 30), date('Y-m-d H:i:s'), mb_substr(trim($note), 0, 300), $id]);
    log_operation('异常记录已确认', '记录ID=' . $id . ' 学员ID=' . (int)$r['student_id'] . ' 确认人=' . $ackName
        . ' 操作人=' . $by);
    return [true, '已确认'];
}

/** 列表（可按学员或状态筛选） */
function injury_list(PDO $pdo, int $studentId = 0, int $ackStatus = -1, int $limit = 200): array {
    $sql = "SELECT i.*, s.name AS stu_name, c.name AS coach_name
            FROM injury_log i
            LEFT JOIN student s ON s.id = i.student_id
            LEFT JOIN coach c ON c.id = i.coach_id
            WHERE 1=1";
    $prm = [];
    if ($studentId > 0) { $sql .= " AND i.student_id=?"; $prm[] = $studentId; }
    if ($ackStatus >= 0) { $sql .= " AND i.ack_status=?"; $prm[] = $ackStatus; }
    $sql .= " ORDER BY CASE WHEN i.ack_status=0 THEN 0 ELSE 1 END, i.happen_at DESC LIMIT " . max(1, min(500, $limit));
    $st = $pdo->prepare($sql);
    $st->execute($prm);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 待确认条数（后台首页/教练端提示用） */
function injury_pending_count(PDO $pdo): int {
    try { return (int)$pdo->query("SELECT COUNT(*) FROM injury_log WHERE ack_status=0")->fetchColumn(); }
    catch (PDOException $e) { return 0; }
}