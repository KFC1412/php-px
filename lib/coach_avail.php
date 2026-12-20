<?php
/**
 * 教练可排时段（v13）
 * ------------------------------------------------------------------
 * 定位：这是「排课时的参考信息」，不是硬拦截。
 * 为什么不硬拦：教练临时换班、代课、加课在培训机构里天天发生，
 * 一刀切拒绝会让管理员绕过系统去手工排，反而更乱。
 * 所以这里只提供两件事：① 录入；② 查询「某教练某天某时段是否在他自己的可排范围内」。
 */

/** 周几（1=周一 … 7=周日），与 coach_avail.weekday 对齐 */
function avail_weekday(string $date): int {
    $w = (int)date('N', strtotime($date));
    return $w >= 1 && $w <= 7 ? $w : 1;
}

/** 校验 HH:MM 时间串 */
function avail_time_ok(string $t): bool {
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
}

/** 新增每周可排时段 */
function coach_avail_add_weekly(PDO $pdo, int $coachId, array $d, string $by = ''): array {
    $wd = (int)($d['weekday'] ?? 0);
    $st = (string)($d['start_time'] ?? '');
    $et = (string)($d['end_time'] ?? '');
    $note = trim((string)($d['note'] ?? ''));
    if ($wd < 1 || $wd > 7) return [false, '星期不正确'];
    if (!avail_time_ok($st) || !avail_time_ok($et)) return [false, '时间格式应为 HH:MM'];
    if ($et <= $st) return [false, '结束时间必须晚于开始时间'];
    if (mb_strlen($note) > 50) $note = mb_substr($note, 0, 50);

    // 同一星期同一起点不重复录
    $ex = $pdo->prepare("SELECT id FROM coach_avail WHERE coach_id=? AND kind=1 AND weekday=? AND start_time=?");
    $ex->execute([$coachId, $wd, $st]);
    if ((int)$ex->fetchColumn() > 0) return [false, '该星期已有同起点的时段'];

    $pdo->prepare("INSERT INTO coach_avail(coach_id,kind,weekday,day,start_time,end_time,note,created_at) VALUES(?,1,?,'',?,?,?,?)")
        ->execute([$coachId, $wd, $st, $et, $note, date('Y-m-d H:i:s')]);
    log_operation('教练时段新增', '教练ID=' . $coachId . ' 每周 周' . $wd . ' ' . $st . '~' . $et . ($by !== '' ? ' 操作人=' . $by : ''));
    return [true, '已添加'];
}

/** 新增特定日期不可排 */
function coach_avail_add_off(PDO $pdo, int $coachId, array $d, string $by = ''): array {
    $day = (string)($d['day'] ?? '');
    $st = (string)($d['start_time'] ?? '00:00');
    $et = (string)($d['end_time'] ?? '23:59');
    $note = trim((string)($d['note'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return [false, '日期格式应为 YYYY-MM-DD'];
    if (!avail_time_ok($st) || !avail_time_ok($et)) return [false, '时间格式应为 HH:MM'];
    if ($et <= $st) return [false, '结束时间必须晚于开始时间'];
    if (mb_strlen($note) > 50) $note = mb_substr($note, 0, 50);

    $pdo->prepare("INSERT INTO coach_avail(coach_id,kind,weekday,day,start_time,end_time,note,created_at) VALUES(?,2,0,?,?,?,?,?)")
        ->execute([$coachId, $day, $st, $et, $note, date('Y-m-d H:i:s')]);
    log_operation('教练不可排登记', '教练ID=' . $coachId . ' ' . $day . ' ' . $st . '~' . $et . ($by !== '' ? ' 操作人=' . $by : ''));
    return [true, '已添加'];
}

/** 删除（只能删该教练自己的记录） */
function coach_avail_del(PDO $pdo, int $id, int $coachId, string $by = ''): array {
    $st = $pdo->prepare("DELETE FROM coach_avail WHERE id=? AND coach_id=?");
    $st->execute([$id, $coachId]);
    $ok = $st->rowCount() > 0;
    if ($ok) log_operation('教练时段删除', '记录ID=' . $id . ' 教练ID=' . $coachId . ($by !== '' ? ' 操作人=' . $by : ''));
    return [$ok, $ok ? '已删除' : '记录不存在'];
}

/**
 * 判断某教练在某个时间段是否落在「自己的可排范围」内
 * @return array{state:string, text:string}
 *         state: ok 可排 / off 不可排 / outside 不在每周时段内 / unset 未设置（不限制）
 */
function coach_avail_check(PDO $pdo, int $coachId, string $start, string $end): array {
    if ($coachId <= 0) return ['state' => 'unset', 'text' => ''];
    $day  = substr($start, 0, 10);
    $t1   = substr($start, 11, 5);
    $t2   = substr($end, 11, 5);

    // 特定日期不可排优先
    $st = $pdo->prepare("SELECT note FROM coach_avail WHERE coach_id=? AND kind=2 AND day=? AND start_time < ? AND end_time > ?");
    $st->execute([$coachId, $day, $t2, $t1]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return ['state' => 'off', 'text' => '该教练此日期已登记不可排' . (($row['note'] ?? '') !== '' ? '（' . $row['note'] . '）' : '')];
    }

    // 每周时段：全无记录 = 不限制
    $wd = avail_weekday($day);
    $st = $pdo->prepare("SELECT COUNT(*) FROM coach_avail WHERE coach_id=? AND kind=1");
    $st->execute([$coachId]);
    if ((int)$st->fetchColumn() === 0) return ['state' => 'unset', 'text' => ''];

    $st = $pdo->prepare("SELECT COUNT(*) FROM coach_avail WHERE coach_id=? AND kind=1 AND weekday=? AND start_time <= ? AND end_time >= ?");
    $st->execute([$coachId, $wd, $t1, $t2]);
    if ((int)$st->fetchColumn() > 0) return ['state' => 'ok', 'text' => '在其可排时段内'];
    return ['state' => 'outside', 'text' => '不在其登记的可排时段内'];
}