<?php
// 教练课酬结算 - 公共函数库（页面、处理端、导出共用）
// 计费口径：应发金额 = 当月「已完成」排课数 × 教练课时费单价。
//           一条排课含多位教练时（coach_ids 为 CSV），每位参与教练各计 1 课时。

/**
 * 统计指定区间内每位教练的已完成课时数。
 * @return array<int,int> coach_id => 课时数
 */
function cst_lesson_counts(PDO $pdo, string $start, string $end): array {
    $st = $pdo->prepare("SELECT coach_id, coach_ids FROM schedule WHERE status=1 AND start_time BETWEEN ? AND ?");
    $st->execute([$start, $end]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        foreach (sched_id_list($r, 'coach_ids', 'coach_id') as $cid) {
            $out[$cid] = ($out[$cid] ?? 0) + 1;
        }
    }
    return $out;
}

/** 月份区间字符串（统一口径，避免各页面各算一套） */
function cst_range(string $month): array {
    return [$month . '-01 00:00:00', date('Y-m-t 23:59:59', strtotime($month . '-01'))];
}

/**
 * 组装结算视图数据（页面与 CSV 导出共用）。
 * @return array<int,array> coach_id => [coach_id,name,phone,rate,lesson_cnt,amount,row]
 */
function cst_build(PDO $pdo, string $month): array {
    [$start, $end] = cst_range($month);
    $coaches = $pdo->query("SELECT id,name,phone,hour_rate,status FROM coach WHERE IFNULL(deleted_at,'') = '' ORDER BY name ASC")->fetchAll();
    $counts  = cst_lesson_counts($pdo, $start, $end);

    $st = $pdo->prepare("SELECT * FROM coach_settle WHERE month=?");
    $st->execute([$month]);
    $settles = [];
    foreach ($st->fetchAll() as $r) { $settles[(int)$r['coach_id']] = $r; }

    $rows = [];
    foreach ($coaches as $c) {
        $cid  = (int)$c['id'];
        $cnt  = (int)($counts[$cid] ?? 0);
        // 只展示「本月有课」或「在职/休假」的教练，避免停用多年的教练长期占位
        if ($cnt === 0 && (int)$c['status'] === 0) continue;
        $rate = round((float)$c['hour_rate'], 2);
        $rows[$cid] = [
            'coach_id'   => $cid,
            'name'       => $c['name'],
            'phone'      => $c['phone'],
            'rate'       => $rate,
            'lesson_cnt' => $cnt,
            'amount'     => round($cnt * $rate, 2),
            'row'        => $settles[$cid] ?? null,
        ];
    }
    // 课时多的排前面，其次按姓名
    uasort($rows, function ($a, $b) {
        if ($a['lesson_cnt'] !== $b['lesson_cnt']) return $b['lesson_cnt'] <=> $a['lesson_cnt'];
        return strcmp((string)$a['name'], (string)$b['name']);
    });
    return $rows;
}

/**
 * 生成（或重新生成）某位教练某月的结算单。
 * 规则：
 *   - 未设置单价 → 拒绝（norate），避免生成一堆 0 元单子
 *   - 已发放（status=1）→ 拒绝覆盖（locked），必须先撤销发放
 *   - 已存在且待发放 → 覆盖为最新课时数与单价
 * @return string 结果码：genok / nocoach / norate / locked
 */
function cst_gen_one(PDO $pdo, int $coachId, string $month): string {
    $st = $pdo->prepare("SELECT id,name,hour_rate FROM coach WHERE id=?");
    $st->execute([$coachId]);
    $coach = $st->fetch();
    if (!$coach) return 'nocoach';

    $rate = round((float)$coach['hour_rate'], 2);
    if ($rate <= 0) return 'norate';

    $st = $pdo->prepare("SELECT id,status FROM coach_settle WHERE coach_id=? AND month=?");
    $st->execute([$coachId, $month]);
    $exist = $st->fetch();
    if ($exist && (int)$exist['status'] === 1) return 'locked';

    [$start, $end] = cst_range($month);
    $cnt    = (int)(cst_lesson_counts($pdo, $start, $end)[$coachId] ?? 0);
    $amount = round($cnt * $rate, 2);
    $now    = date('Y-m-d H:i:s');
    $admin  = current_admin();
    $by     = $admin['username'] ?? 'system';

    if ($exist) {
        $pdo->prepare("UPDATE coach_settle SET lesson_cnt=?, hour_rate=?, amount=?, settle_by=?, updated_at=? WHERE id=?")
            ->execute([$cnt, $rate, $amount, $by, $now, (int)$exist['id']]);
    } else {
        $pdo->prepare("INSERT INTO coach_settle(coach_id,month,lesson_cnt,hour_rate,amount,status,pay_note,settle_by,created_at,updated_at)
                       VALUES(?,?,?,?,?,0,'',?,?,?)")
            ->execute([$coachId, $month, $cnt, $rate, $amount, $by, $now, $now]);
    }
    return 'genok';
}
