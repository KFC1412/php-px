<?php
/**
 * 月结锁定（v14）
 * ============================================================================
 * 「结账」语义：某个月一旦锁定，该月内的财务流水（finance）、课时流水（lesson_log）、
 * 支出登记（expense）都不允许再新增；需要更正只能先「反结账」（仅超级管理员）或改到下个月。
 * 不缓存：每次判断直接读 month_close 表（表很小，按 ymonth 唯一索引命中）。
 *
 * 约定：所有写入财务/课时/支出的入口，在写库前调用 mc_guard($pdo, $date)，
 *       $date 可以是 'YYYY-MM-DD HH:MM:SS'、'YYYY-MM-DD' 或 'YYYY-MM'，空值取当前时间。
 */

/** 返回某月锁定记录（未锁定返回 null） */
function mc_get(PDO $pdo, string $ym): ?array {
    $ym = substr($ym, 0, 7);
    $st = $pdo->prepare("SELECT * FROM month_close WHERE ymonth=?");
    $st->execute([$ym]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** 某时间点所属月份是否已锁定 */
function mc_is_locked(PDO $pdo, string $date = ''): bool {
    $ym = $date !== '' ? substr($date, 0, 7) : date('Y-m');
    return mc_get($pdo, $ym) !== null;
}

/** 已锁定的月份集合：['2026-11' => row, ...]（一次查完，供列表批量标灰） */
function mc_all(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT * FROM month_close ORDER BY ymonth DESC") as $r) {
        $out[(string)$r['ymonth']] = $r;
    }
    return $out;
}

/** 某月的收支快照（结账时写入 snapshot_json，事后可对照） */
function mc_snapshot(PDO $pdo, string $ym): array {
    $like = $ym . '%';
    $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN type='缴费' THEN amount ELSE 0 END),0) pay,
                                COALESCE(SUM(CASE WHEN type='退费' THEN amount ELSE 0 END),0) refund
                         FROM finance WHERE created_at LIKE ?");
    $st->execute([$like]);
    $f = $st->fetch(PDO::FETCH_ASSOC) ?: ['pay' => 0, 'refund' => 0];

    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM expense WHERE expense_date LIKE ?");
    $st->execute([$like]);
    $expense = (float)$st->fetchColumn();

    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM coach_settle WHERE month = ?");
    // 课酬结算表由「课酬结算」页按需生成，某月没生成时这里自然为 0
    $settle = 0.0;
    try { $st->execute([$ym]); $settle = (float)$st->fetchColumn(); } catch (PDOException $e) { $settle = 0.0; }

    $st = $pdo->prepare("SELECT COALESCE(-SUM(change_num),0) FROM lesson_log WHERE type='上课消耗' AND created_at LIKE ?");
    $st->execute([$like]);
    $used = (int)$st->fetchColumn();

    return [
        'ymonth'   => $ym,
        'pay'      => round((float)$f['pay'], 2),
        'refund'   => round((float)$f['refund'], 2),
        'net'      => round((float)$f['pay'] - (float)$f['refund'], 2),
        'expense'  => round($expense, 2),
        'settle'   => round($settle, 2),
        'profit'   => round((float)$f['pay'] - (float)$f['refund'] - $expense - $settle, 2),
        'used'     => $used,
        'at'       => date('Y-m-d H:i:s'),
    ];
}

/** 生成一条后台提示用的锁定错误文案（HTML） */
function mc_locked_msg(string $ym): string {
    return '该月份（' . htmlspecialchars($ym, ENT_QUOTES, 'UTF-8') . '）已月结锁定，不能再写入流水。'
         . '如需更正请先到「月结锁定」页面反结账（仅超级管理员）。';
}