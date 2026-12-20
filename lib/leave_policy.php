<?php
/**
 * 请假规则（配额 / 提前时长 / 补课有效期）
 * ============================================================================
 * 设计要点：
 *   ① 规则放单行表 leave_policy（id 恒为 1），改规则只改数据不改代码；
 *      也避免「设置项」到处散落在 web_setting 里没人知道去哪改。
 *   ② 配额按月计（自然月），按「已提交的请假申请」计数 —— 被驳回的不占额度，
 *      否则学员被驳回一次就白扣一次机会，规则会变成惩罚。
 *   ③ 补课走「申请补课」：请假通过后通知学员自助挑空位，管理员确认即可；
 *      真正排课仍走原有排课流程（含冲突检测、扣课时），不另开一条排课路径。
 *   ④ 班额上限从 web_setting.class_size_max 读，默认 8 —— 与「人多配 2 名执教人员」的
 *      规范口径不冲突：那条讲的是人员配置，不是本系统的排课容量开关。
 */

/** 读请假规则（缺行时返回默认值） */
function policy_get(PDO $pdo): array {
    try {
        $r = $pdo->query("SELECT * FROM leave_policy WHERE id=1")->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $r = null;
    }
    $def = ['monthly_quota' => 4, 'ahead_hours' => 2, 'makeup_days' => 30];
    if (!$r) return $def;
    return [
        'monthly_quota' => (int)$r['monthly_quota'],
        'ahead_hours'   => (int)$r['ahead_hours'],
        'makeup_days'   => (int)$r['makeup_days'],
    ];
}

/** 保存请假规则 */
function policy_save(PDO $pdo, array $d, string $by): array {
    $quota  = (int)($d['monthly_quota'] ?? 0);
    $ahead  = (int)($d['ahead_hours'] ?? 0);
    $days   = (int)($d['makeup_days'] ?? 30);
    if ($quota < 0 || $quota > 99) return [false, '每月可请假次数应在 0~99（0 = 不限）'];
    if ($ahead < 0 || $ahead > 168) return [false, '须提前小时数应在 0~168（0 = 不限制）'];
    if ($days < 1 || $days > 365) return [false, '补课有效期应在 1~365 天'];
    $now = date('Y-m-d H:i:s');
    $old = $pdo->query("SELECT * FROM leave_policy WHERE id=1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $pdo->prepare("INSERT INTO leave_policy(id,monthly_quota,ahead_hours,makeup_days,updated_at,updated_by)
                   VALUES(1,?,?,?,?,?)
                   ON CONFLICT(id) DO UPDATE SET monthly_quota=excluded.monthly_quota, ahead_hours=excluded.ahead_hours,
                     makeup_days=excluded.makeup_days,
                     updated_at=excluded.updated_at, updated_by=excluded.updated_by")
        ->execute([$quota, $ahead, $days, $now, $by]);
    log_operation('请假规则修改', '每月次数=' . $quota . ' 提前=' . $ahead . 'h 补课有效期=' . $days . '天',
        'leave_policy:1', $old, ['monthly_quota' => $quota, 'ahead_hours' => $ahead, 'makeup_days' => $days]);
    return [true, '规则已保存'];
}

/** 某学员某月（Y-m）已用请假次数：只统计「未驳回」的申请 */
function leave_quota_used(PDO $pdo, int $studentId, string $ym = ''): int {
    if ($ym === '') $ym = date('Y-m');
    $st = $pdo->prepare("SELECT COUNT(*) FROM leave_apply WHERE student_id=? AND audit_status<>2 AND substr(created_at,1,7)=?");
    $st->execute([$studentId, $ym]);
    return (int)$st->fetchColumn();
}

/** 申请前的规则校验：提前时长 + 当月配额 */
function leave_can_apply(PDO $pdo, int $studentId, string $scheduleStart, string $ym = ''): array {
    $p = policy_get($pdo);
    $ts = strtotime($scheduleStart);
    if ($ts === false) return [false, '课程时间无效'];
    if ($p['ahead_hours'] > 0) {
        $diff = ($ts - time()) / 3600;
        if ($diff < $p['ahead_hours']) {
            return [false, '需至少提前 ' . $p['ahead_hours'] . ' 小时请假（本节课距现在 ' . max(0, round($diff, 1)) . ' 小时）'];
        }
    }
    if ($p['monthly_quota'] > 0) {
        $used = leave_quota_used($pdo, $studentId, $ym);
        if ($used >= $p['monthly_quota']) {
            return [false, '本月请假次数已用完（' . $used . '/' . $p['monthly_quota'] . ' 次），如需特殊处理请联系教练'];
        }
    }
    return [true, ''];
}

/** 班级容量上限 */
function class_size_max(PDO $pdo): int {
    $v = (int)(site_config('class_size_max') ?: 0);
    return $v > 0 ? min(50, $v) : 8;
}
