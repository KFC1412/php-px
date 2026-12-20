<?php
/**
 * 排课冲突检测（教练 + 场地）
 * ------------------------------------------------------------------
 * 规则：
 *   - 同一时段（时间有重叠）同一教练不能被两节课占用；
 *   - 同一时段同一场地不能被两节课占用；
 *   - 已取消（status=3）的排课不占用资源，不参与比对；
 *   - 多教练/多学员用 CSV 存储，因此必须解析 coach_ids 再比对 ——
 *     只查 coach_id（首个教练那一列）会漏掉「作为第 2、第 3 位教练参与」的冲突。
 *
 * 返回的是「冲突明细」而不是布尔值，页面可以直接告诉管理员
 * 到底是谁/哪块场地、和哪一条排课撞了。
 */

if (!function_exists('sched_id_list')) {
    require_once __DIR__ . '/../config.php';
}

/**
 * 检测某个时段与既有排课的冲突。
 *
 * @param array $coachIds  本次要占用的教练ID列表
 * @param int   $courtId   本次要占用的场地ID
 * @param array $excludeIds 需要排除的排课ID（编辑时排除自身；批量生成时排除本批次已建的）
 * @return array 冲突明细，每项：type(coach|court) / id / name / schedule_id / start / end
 */
function sched_conflicts(PDO $pdo, string $start, string $end, array $coachIds, int $courtId, array $excludeIds = []): array {
    $coachIds = array_values(array_unique(array_filter(array_map('intval', $coachIds), function ($v) { return $v > 0; })));
    if (!$coachIds && $courtId <= 0) return [];
    if ($start === '' || $end === '' || $end <= $start) return [];

    // 时间重叠判定：other.start < this.end AND other.end > this.start
    $sql = "SELECT id, coach_id, coach_ids, court_id, start_time, end_time FROM schedule
            WHERE status != 3 AND start_time < ? AND end_time > ?";
    $params = [$end, $start];
    if ($excludeIds) {
        $ids = array_values(array_map('intval', $excludeIds));
        $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";
        foreach ($ids as $x) { $params[] = $x; }
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();
    if (!$rows) return [];

    // 先找出命中的教练ID，再一次性取名称，避免逐行查库
    $hitPairs = [];      // [ [coachId, row], ... ]
    $courtRows = [];
    foreach ($rows as $r) {
        $rc = sched_id_list($r, 'coach_ids', 'coach_id');
        $hit = array_intersect($coachIds, $rc);
        foreach ($hit as $cid) { $hitPairs[] = [(int)$cid, $r]; }
        if ($courtId > 0 && (int)$r['court_id'] === $courtId) { $courtRows[] = $r; }
    }
    if (!$hitPairs && !$courtRows) return [];

    // 批量取名称
    $names = [];
    $hitCoachIds = array_values(array_unique(array_column($hitPairs, 0)));
    if ($hitCoachIds) {
        $q = $pdo->prepare("SELECT id, name FROM coach WHERE id IN (" . implode(',', array_fill(0, count($hitCoachIds), '?')) . ")");
        $q->execute($hitCoachIds);
        foreach ($q->fetchAll() as $n) { $names['coach'][(int)$n['id']] = $n['name']; }
    }
    if ($courtRows) {
        $q = $pdo->prepare("SELECT name FROM court WHERE id=?");
        $q->execute([$courtId]);
        $names['court'][$courtId] = (string)$q->fetchColumn();
    }

    $out = [];
    foreach ($hitPairs as [$cid, $r]) {
        $out[] = [
            'type'        => 'coach',
            'id'          => $cid,
            'name'        => $names['coach'][$cid] ?? ('#' . $cid),
            'schedule_id' => (int)$r['id'],
            'start'       => $r['start_time'],
            'end'         => $r['end_time'],
        ];
    }
    foreach ($courtRows as $r) {
        $out[] = [
            'type'        => 'court',
            'id'          => $courtId,
            'name'        => $names['court'][$courtId] ?? ('#' . $courtId),
            'schedule_id' => (int)$r['id'],
            'start'       => $r['start_time'],
            'end'         => $r['end_time'],
        ];
    }
    return $out;
}

/**
 * 学员时段冲突（v13 新增）
 * ------------------------------------------------------------------
 * 原来只校验教练与场地，漏掉了最要命的一种：同一个学员在同一时段被排了两节课。
 * 多人班 + 补课场景下很容易撞（补课加入 A 班，而他本来在 B 班有课），
 * 结果是同一时段扣两次课时，家长发现时已经扣完。
 *
 * @return array 明细，每项：student_id / name / schedule_id / start / end
 */
function sched_student_conflicts(PDO $pdo, string $start, string $end, array $studentIds, array $excludeIds = []): array {
    $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds), function ($v) { return $v > 0; })));
    if (!$studentIds) return [];
    if ($start === '' || $end === '' || $end <= $start) return [];

    $sql = "SELECT id, student_id, student_ids, start_time, end_time FROM schedule
            WHERE status != 3 AND IFNULL(deleted_at,'') = '' AND start_time < ? AND end_time > ?";
    $params = [$end, $start];
    if ($excludeIds) {
        $ids = array_values(array_map('intval', $excludeIds));
        $sql .= " AND id NOT IN (" . implode(',', array_fill(0, count($ids), '?')) . ")";
        foreach ($ids as $x) { $params[] = $x; }
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();
    if (!$rows) return [];

    $hit = [];   // [ [studentId, row], ... ]
    foreach ($rows as $r) {
        foreach (array_intersect($studentIds, sched_id_list($r, 'student_ids', 'student_id')) as $sid) {
            $hit[] = [(int)$sid, $r];
        }
    }
    if (!$hit) return [];

    $ids = array_values(array_unique(array_column($hit, 0)));
    $q = $pdo->prepare("SELECT id, name FROM student WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $q->execute($ids);
    $names = [];
    foreach ($q->fetchAll() as $n) { $names[(int)$n['id']] = (string)$n['name']; }

    $out = [];
    foreach ($hit as [$sid, $r]) {
        $out[] = [
            'student_id'  => $sid,
            'name'        => $names[$sid] ?? ('#' . $sid),
            'schedule_id' => (int)$r['id'],
            'start'       => $r['start_time'],
            'end'         => $r['end_time'],
        ];
    }
    return $out;
}

/** 学员冲突明细 → 一行中文说明 */
function sched_student_conflict_text(array $conflicts): string {
    $parts = [];
    foreach ($conflicts as $c) {
        $parts[] = '学员「' . $c['name'] . '」与排课#' . $c['schedule_id'] . '（' . $c['start'] . ' ~ ' . $c['end'] . '）时间重叠';
    }
    return implode('；', array_values(array_unique($parts)));
}

/** 冲突明细 → 一行中文说明（用于提示与日志） */
function sched_conflict_text(array $conflicts): string {
    $parts = [];
    foreach ($conflicts as $c) {
        $who = $c['type'] === 'coach' ? '教练「' . $c['name'] . '」' : '场地「' . $c['name'] . '」';
        $parts[] = $who . ' 与排课#' . $c['schedule_id'] . '（' . $c['start'] . ' ~ ' . $c['end'] . '）冲突';
    }
    return implode('；', array_values(array_unique($parts)));
}

/** 场地是否处于维护时段（与排课时间有重叠即视为不可用） */
function sched_court_in_maintain(PDO $pdo, int $courtId, string $start, string $end): bool {
    if ($courtId <= 0) return false;
    $st = $pdo->prepare("SELECT maintain_start, maintain_end FROM court WHERE id=?");
    $st->execute([$courtId]);
    $c = $st->fetch();
    if (!$c || $c['maintain_start'] === '' || $c['maintain_end'] === '') return false;
    return ($start < $c['maintain_end'] && $end > $c['maintain_start']);
}
