<?php
/**
 * 预收费监管台账（四川·成都口径）
 * ============================================================================
 * 政策硬指标（与 lib/legal.php 引用一致，改政策时两处一起改）：
 *   · 单次收费不得超过 3 个月或 60 课时；
 *   · 单次收费金额不得超过 5000 元（地方监管上限，可由后台 sup_amount_max 覆盖）。
 * 本模块做两件事：
 *   ① 合同发起前用 sup_check_new() 拦住超限（拦在源头，不做事后补救）；
 *   ② 用 supervise_flow 记「存入 / 核销 / 退款划出」逐笔流水，回答「监管账户里还有多少钱、
 *      对应哪些合同的未消课时」——这是检查时最常被问的两个数。
 * 注意：台账金额一律正数，方向由 type 决定，不用正负号表示方向（负数在报表里最容易被误读）。
 */

// 本文件的 sup_add() 会调 log_operation()（定义在 auth.php）。
// 调用方 contract_do.php / finance_do.php 不一定已引入 auth.php，这里显式引入避免
// 「Call to undefined function log_operation()」致命错误（2026-12-18 修复）。
require_once __DIR__ . '/../auth.php';

/** 监管配置（后台可改，缺省取政策默认值） */
function sup_config(): array {
    $lessonMax = (int)(site_config('sup_lesson_max') ?: 60);
    $monthMax  = (int)(site_config('sup_month_max') ?: 3);
    $amountMax = (float)(site_config('sup_amount_max') ?: 5000);
    return [
        'lesson_max' => $lessonMax > 0 ? $lessonMax : 60,
        'month_max'  => $monthMax > 0 ? $monthMax : 3,
        'amount_max' => $amountMax > 0 ? $amountMax : 5000,
        'account'    => (string)(site_config('sup_account') ?: ''),
    ];
}

/**
 * 新合同是否超监管上限。
 * @param string $startDate 培训开始日 Y-m-d（用于算月数）
 * @param int    $months    合同期限月数（0=按 start~end 现算由调用方传入）
 */
function sup_check_new(PDO $pdo, int $studentId, int $lessons, float $amount, string $startDate = '', int $months = 0): array {
    $cfg = sup_config();
    if ($lessons > $cfg['lesson_max']) {
        return [false, '课时数 ' . $lessons . ' 超过监管上限（单次不超过 ' . $cfg['lesson_max'] . ' 课时）'];
    }
    if ($months > 0 && $months > $cfg['month_max']) {
        return [false, '培训期限 ' . $months . ' 个月超过监管上限（单次不超过 ' . $cfg['month_max'] . ' 个月）'];
    }
    if ($amount > $cfg['amount_max']) {
        return [false, '金额 ' . number_format($amount, 2) . ' 元超过监管上限（单次不超过 '
            . number_format($cfg['amount_max'], 2) . ' 元）'];
    }
    // 同一学员 90 天内累计预收也纳入判断：拆单规避是最常见的超限方式
    if ($studentId > 0) {
        $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM contract
                             WHERE student_id=? AND status IN (0,1,2) AND created_at >= ?");
        $st->execute([$studentId, date('Y-m-d H:i:s', strtotime('-90 days'))]);
        $sum = (float)$st->fetchColumn() + $amount;
        if ($sum > $cfg['amount_max'] * 2) {
            return [false, '该学员 90 天内累计合同金额将达到 ' . number_format($sum, 2)
                . ' 元，超过监管参考线（上限 ' . number_format($cfg['amount_max'] * 2, 2) . ' 元），请改为分期或缩短周期'];
        }
    }
    return [true, ''];
}

/** 记一笔监管流水 */
function sup_add(PDO $pdo, array $d, string $by): array {
    $type = (int)($d['type'] ?? 1);
    if (!in_array($type, [1, 2, 3], true)) return [false, '类型无效'];
    $amount = (float)($d['amount'] ?? 0);
    if ($amount <= 0) return [false, '金额必须大于 0'];
    if ($amount > 1000000) return [false, '金额超出合理范围'];
    $contractId = (int)($d['contract_id'] ?? 0);
    $studentId  = (int)($d['student_id'] ?? 0);
    $happen     = trim((string)($d['happen_at'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $happen)) $happen = date('Y-m-d');
    $account = mb_substr(trim((string)($d['account'] ?? '')), 0, 60);
    $voucher = mb_substr(trim((string)($d['voucher'] ?? '')), 0, 60);
    $remark  = mb_substr(trim((string)($d['remark'] ?? '')), 0, 200);

    // 合同必须存在且属于该学员（防止把 A 的钱记到 B 的合同上）
    if ($contractId > 0) {
        $st = $pdo->prepare("SELECT student_id, amount FROM contract WHERE id=?");
        $st->execute([$contractId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return [false, '合同不存在'];
        $studentId = (int)$c['student_id'];
        if ($type === 1) {
            $cur = sup_balance($pdo, $contractId);
            if ($cur['in'] + $amount > (float)$c['amount'] + 0.01) {
                return [false, '存入金额超过合同金额（合同 ' . number_format((float)$c['amount'], 2)
                    . ' 元，已存 ' . number_format($cur['in'], 2) . ' 元）'];
            }
        }
        if ($type === 3) {
            // 退款划出是减项：只能划走台账里还在的钱，否则余额会变负数（负数余额等于账不平）
            $cur = sup_balance($pdo, $contractId);
            if ($amount > $cur['balance'] + 0.01) {
                return [false, '退款金额超过该合同监管余额（余额 ' . number_format($cur['balance'], 2)
                    . ' 元，本次 ' . number_format($amount, 2) . ' 元）'];
            }
        }
    }
    $now = date('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO supervise_flow(contract_id,student_id,type,amount,happen_at,account,voucher,remark,created_by,created_at)
                   VALUES(?,?,?,?,?,?,?,?,?,?)")
        ->execute([$contractId, $studentId, $type, $amount, $happen, $account, $voucher, $remark, $by, $now]);
    $id = (int)$pdo->lastInsertId();
    $tMap = [1 => '存入', 2 => '核销支出', 3 => '退款划出'];
    log_operation('监管台账记账', '流水ID=' . $id . ' 类型=' . $tMap[$type] . ' 金额=' . $amount
        . ' 合同ID=' . $contractId . ' 学员ID=' . $studentId);
    return [true, '已记账'];
}

/** 某合同的监管余额：存入 - 核销 - 退款 */
function sup_balance(PDO $pdo, int $contractId): array {
    $st = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN type=1 THEN amount END),0) tin,
            COALESCE(SUM(CASE WHEN type=2 THEN amount END),0) tout,
            COALESCE(SUM(CASE WHEN type=3 THEN amount END),0) trefund,
            COUNT(*) cnt
        FROM supervise_flow WHERE contract_id=?");
    $st->execute([$contractId]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['tin' => 0, 'tout' => 0, 'trefund' => 0, 'cnt' => 0];
    $in = (float)$r['tin'];
    $out = (float)$r['tout'] + (float)$r['trefund'];
    return ['in' => $in, 'out' => $out, 'balance' => $in - $out, 'cnt' => (int)$r['cnt']];
}

/** 全站监管总览 */
function sup_overview(PDO $pdo): array {
    $r = $pdo->query("SELECT
            COALESCE(SUM(CASE WHEN type=1 THEN amount END),0) tin,
            COALESCE(SUM(CASE WHEN type=2 THEN amount END),0) tout,
            COALESCE(SUM(CASE WHEN type=3 THEN amount END),0) trefund
        FROM supervise_flow")->fetch(PDO::FETCH_ASSOC) ?: [];
    $in = (float)($r['tin'] ?? 0);
    $out = (float)($r['tout'] ?? 0) + (float)($r['trefund'] ?? 0);
    // 生效合同中尚未核销的课时：用合同课时 - 已消耗课时（lesson_log 归属到该合同）
    $pending = $pdo->query("SELECT COALESCE(SUM(c.total_lesson - COALESCE(u.used,0)),0)
        FROM contract c
        LEFT JOIN (SELECT contract_id, -SUM(change_num) used FROM lesson_log
                   WHERE contract_id>0 AND type='上课消耗' GROUP BY contract_id) u ON u.contract_id=c.id
        WHERE c.status=2")->fetchColumn();
    return ['in' => $in, 'out' => $out, 'balance' => $in - $out, 'pending_lesson' => (int)$pending];
}

/** 某学员的监管余额合计 */
function sup_balance_student(PDO $pdo, int $studentId): float {
    $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN type=1 THEN amount ELSE -amount END),0)
                         FROM supervise_flow WHERE student_id=?");
    $st->execute([$studentId]);
    return (float)$st->fetchColumn();
}

/**
 * 退费时自动冲减台账（业务侧调用：审批通过、财务直接退费都走这里）
 * —— 只冲减台账里还在的钱，绝不产生负余额；该合同没纳入监管（余额为 0）就静默跳过。
 * —— 幂等：同一条备注已有退款流水则跳过，防止重复执行把余额扣两次。
 * @return array{ok:bool, code:string, amount:float, msg:string}
 */
function sup_auto_refund(PDO $pdo, int $contractId, float $amount, string $by, string $remark): array {
    if ($contractId <= 0 || $amount <= 0) return ['ok' => false, 'code' => 'skip', 'amount' => 0.0, 'msg' => ''];
    $remark = mb_substr($remark, 0, 200);
    $st = $pdo->prepare("SELECT COUNT(*) FROM supervise_flow WHERE contract_id=? AND type=3 AND remark=?");
    $st->execute([$contractId, $remark]);
    if ((int)$st->fetchColumn() > 0) return ['ok' => false, 'code' => 'dup', 'amount' => 0.0, 'msg' => '已冲减过'];
    $bal = sup_balance($pdo, $contractId);
    if ($bal['balance'] <= 0.01) return ['ok' => false, 'code' => 'nobal', 'amount' => 0.0, 'msg' => '该合同无监管余额'];
    $cut = min($amount, $bal['balance']);
    $cfg = sup_config();
    $r = sup_add($pdo, [
        'type' => 3, 'amount' => $cut, 'contract_id' => $contractId, 'student_id' => 0,
        'happen_at' => date('Y-m-d'), 'account' => $cfg['account'], 'voucher' => '', 'remark' => $remark,
    ], $by);
    return ['ok' => !empty($r[0]), 'code' => !empty($r[0]) ? 'ok' : 'fail', 'amount' => $cut, 'msg' => (string)($r[1] ?? '')];
}