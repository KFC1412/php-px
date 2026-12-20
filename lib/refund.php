<?php
/**
 * 退费申请与审批（2026-12-15 新增）
 * ------------------------------------------------------------------
 * 为什么要有这一层：
 *   财务页的「退费」是**已决定、去执行**的记账动作，留下的是 finance 一条流水；
 *   而实际经营中退费是先有理由（家长要求、转学、受伤…）、再有人批、最后才打款。
 *   没有这一层，事后只能看到「某天退了 2000 元」，查不出谁提的、谁批的、为什么退。
 *
 * 状态机（refund_apply.status）：
 *   0 待审 → 1 已退款（生成 finance 退费 + lesson_log 退费返还）
 *          → 2 已驳回（写明意见）
 *          → 3 已撤销（申请人自己撤回）
 *
 * 校验口径与「财务页直接退费」保持一致（lib 里只写一份，两边都调）：
 *   · 学员必须存在，金额 > 0；
 *   · 挂合同时：合同必须属于该学员且已签署/已生效；
 *   · 课时不得超过学员余额，也不得超过该合同剩余可退课时；
 *   · 金额不得超过该合同已收净额（缴费 − 退费）。
 */

require_once __DIR__ . '/contract.php';

/** 退费原因标签（v13）：固定选项，便于按月做归因统计；不要自由输入，否则统计等于没有 */
function refund_causes(): array {
    return ['搬家/距离远', '伤病停训', '时间冲突', '价格原因', '换机构', '课程不满意', '孩子兴趣转移', '其他'];
}

/**
 * 大额退费阈值（v13）：达到该金额的退费必须由第二位管理员复核。
 * 0 表示不启用双人复核（小机构只有一个账号时也能正常退费）。
 */
function refund_threshold(): float {
    $v = (float)(site_config('refund_second_threshold') ?: 0);
    return $v > 0 ? $v : 0.0;
}

/** 保存大额退费阈值 */
function refund_threshold_save(PDO $pdo, float $v, string $by): array {
    if ($v < 0 || $v > 1000000) return [false, '阈值应在 0 ~ 1000000 之间（0 = 关闭双人复核）'];
    $now = date('Y-m-d H:i:s');
    $old = (string)(site_config('refund_second_threshold') ?: '');
    $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES('refund_second_threshold',?,'大额退费双人复核阈值',?)
                   ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
        ->execute([(string)$v, $now]);
    // 丢掉本请求的配置缓存：保存后紧接着的校验/展示要立刻用新阈值
    if (function_exists('site_config_forget')) site_config_forget();
    log_operation('退费复核阈值修改', '阈值 ' . ($old === '' ? '未设置' : $old) . ' → ' . $v . '（0=关闭复核）', 'web_setting:refund_second_threshold');
    return [true, '已保存'];
}

/** 退费状态 → [文案, 徽章类] */
function refund_status_meta(int $status): array {
    $m = [
        0 => ['待审', 'orange'],
        1 => ['已退款', 'green'],
        2 => ['已驳回', 'red'],
        3 => ['已撤销', 'gray'],
    ];
    return $m[$status] ?? ['未知', 'gray'];
}

/**
 * 退费校验（申请时先校验一次，审批通过前再校验一次 —— 两次之间余额可能已经变了）
 * @return array{ok:bool, code:string, stu?:array, contract?:?array}
 *         code: ok | noreason | badamount | nostudent | badcontract | lowlesson | overlesson | over
 */
function refund_check(PDO $pdo, int $studentId, int $contractId, float $amount, int $lessons): array {
    if ($studentId <= 0) return ['ok' => false, 'code' => 'nostudent'];
    if ($amount <= 0)    return ['ok' => false, 'code' => 'badamount'];

    $st = $pdo->prepare("SELECT id, name, remain_lesson FROM student WHERE id=?");
    $st->execute([$studentId]);
    $stu = $st->fetch();
    if (!$stu) return ['ok' => false, 'code' => 'nostudent'];

    $contract = null;
    if ($contractId > 0) {
        $st = $pdo->prepare("SELECT id,no,student_id,status,amount,total_lesson FROM contract WHERE id=?");
        $st->execute([$contractId]);
        $contract = $st->fetch();
        if (!$contract || (int)$contract['student_id'] !== $studentId || (int)$contract['status'] < 1 || (int)$contract['status'] > 2) {
            return ['ok' => false, 'code' => 'badcontract'];
        }
    }

    // 课时余额：学员总余额（不能退超过他手里还剩的课时）
    if ($lessons > 0 && (int)$stu['remain_lesson'] < $lessons) {
        return ['ok' => false, 'code' => 'lowlesson', 'stu' => $stu, 'contract' => $contract];
    }

    if ($contract !== null) {
        // 本合同剩余可退课时 = 本合同已发课时 − 本合同已消耗（上课消耗）
        $paid = contract_paid($pdo, $contractId);
        $bought = (int)$paid['lessons'];
        if ($bought === 0) $bought = (int)($contract['total_lesson'] ?? 0);
        $q = $pdo->prepare("SELECT COALESCE(-SUM(change_num),0) FROM lesson_log WHERE contract_id=? AND type='上课消耗'");
        $q->execute([$contractId]);
        $left = $bought - (int)$q->fetchColumn();
        if ($lessons > $left) {
            return ['ok' => false, 'code' => 'overlesson', 'stu' => $stu, 'contract' => $contract];
        }
        // 金额不得超过本合同已收净额
        if ($amount - (float)$paid['net'] > 0.01) {
            return ['ok' => false, 'code' => 'over', 'stu' => $stu, 'contract' => $contract];
        }
    }

    return ['ok' => true, 'code' => 'ok', 'stu' => $stu, 'contract' => $contract];
}

/**
 * 审批通过：真正执行退费（写 finance + lesson_log），并把申请单置为已退款。
 * 整个过程一个事务：要么钱和课时都退掉，要么都不动。
 *
 * 大额双人复核（v13）：金额 ≥ refund_threshold() 时，必须传 $secondBy，
 * 且第二人不能是审批人自己 —— 一个人既申请又审批又复核，等于没有复核。
 * 阈值设为 0 时不启用（单人机构仍可正常退费）。
 *
 * @return array{ok:bool, code:string, finance_id?:int}
 *         code: ok | notfound | handled | needsecond | samesec | <refund_check 的失败码> | dberr
 */
function refund_approve(PDO $pdo, int $applyId, string $auditor, string $note = '', string $secondBy = ''): array {
    $st = $pdo->prepare("SELECT * FROM refund_apply WHERE id=?");
    $st->execute([$applyId]);
    $ra = $st->fetch();
    if (!$ra) return ['ok' => false, 'code' => 'notfound'];
    if ((int)$ra['status'] !== 0) return ['ok' => false, 'code' => 'handled'];

    // 月结锁定（v14）：当月已结账，不允许再审出退费流水
    require_once __DIR__ . '/month_close.php';
    if (mc_is_locked($pdo, date('Y-m'))) return ['ok' => false, 'code' => 'locked'];

    $studentId  = (int)$ra['student_id'];
    $contractId = (int)$ra['contract_id'];
    $amount     = (float)$ra['amount'];
    $lessons    = (int)$ra['lessons'];

    // 大额退费的双人复核：先卡这一关，避免走完账再回滚
    $thr = refund_threshold();
    $secondBy = trim($secondBy);
    if ($thr > 0 && $amount + 0.0001 >= $thr) {
        if ($secondBy === '') return ['ok' => false, 'code' => 'needsecond'];
        if ($secondBy === $auditor) return ['ok' => false, 'code' => 'samesec'];
        // 复核人必须是存在且启用的管理员账号
        $chk2 = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username=? AND status=1");
        $chk2->execute([$secondBy]);
        if ((int)$chk2->fetchColumn() === 0) return ['ok' => false, 'code' => 'needsecond'];
    } else {
        $secondBy = '';   // 未达阈值时不记复核人，避免留下"看起来复核过"的假象
    }

    // 二次校验：从申请到审批之间可能已经消课/退过费
    $chk = refund_check($pdo, $studentId, $contractId, $amount, $lessons);
    if (!$chk['ok']) return $chk;

    $now = date('Y-m-d H:i:s');
    $contractNo = $chk['contract']['no'] ?? '';
    $logRemark = '退费 ¥' . number_format($amount, 2) . ' ' . $lessons . '课时'
        . ($contractNo !== '' ? '（合同 ' . $contractNo . '）' : '') . '（申请单 #' . $applyId . '）';

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO finance(student_id,amount,type,pay_type,remark,created_by,created_at,contract_id,lessons)
                       VALUES(?,?,'退费',?,?,?,?,?,?)")
            ->execute([$studentId, $amount, (string)$ra['pay_type'], $logRemark, $auditor, $now, $contractId, $lessons]);
        $finId = (int)$pdo->lastInsertId();

        if ($lessons > 0) {
            $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,contract_id,change_num,type,remark,created_by,created_at)
                           VALUES(?,NULL,?,?,'退费返还',?,?,?)")
                ->execute([$studentId, $contractId, -$lessons, $logRemark, $auditor, $now]);
        }

        $pdo->prepare("UPDATE refund_apply SET status=1, audit_by=?, audit_at=?, audit_note=?, finance_id=?, second_by=?, second_at=? WHERE id=?")
            ->execute([$auditor, $now, $note, $finId, $secondBy, $secondBy !== '' ? $now : '', $applyId]);

        // 监管台账同步冲减：退出去的钱必须从台账余额里减掉，否则台账会一直显示「钱还在监管账户」
        // 失败不阻断退费（钱已经退了是既成事实），只记日志留给人工核对
        $supTip = '';
        if ($contractId > 0) {
            require_once __DIR__ . '/supervise.php';
            $sr = sup_auto_refund($pdo, $contractId, $amount, $auditor, '退费冲减（申请单 #' . $applyId . '）');
            if (!empty($sr['ok'])) $supTip = ' 监管台账冲减=' . number_format((float)$sr['amount'], 2);
            elseif (($sr['code'] ?? '') === 'dup') $supTip = ' 监管台账此前已冲减';
            elseif (($sr['code'] ?? '') === 'nobal') $supTip = ' 该合同未纳入监管，未冲减';
            else $supTip = ' 监管台账冲减失败：' . (string)($sr['msg'] ?? '');
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'code' => 'dberr'];
    }

    log_operation('退费审批通过', "申请单ID={$applyId} 学员={$chk['stu']['name']} ID={$studentId} 金额={$amount} 课时=-{$lessons}"
        . ($contractNo !== '' ? " 合同={$contractNo}" : '') . " 审批人={$auditor}"
        . ($secondBy !== '' ? " 第二复核人={$secondBy}" : '') . ($supTip ?? ''));
    notice_to_student($studentId, '退费已办理',
        '您的退费申请已通过，金额 ¥' . number_format($amount, 2) . '，扣减课时 ' . $lessons
        . '。' . ($contractNo !== '' ? '（合同 ' . $contractNo . '）' : '') . '如有疑问请联系机构前台。', true);

    return ['ok' => true, 'code' => 'ok', 'finance_id' => $finId];
}

/** 驳回：只改状态，不动钱与课时 */
function refund_reject(PDO $pdo, int $applyId, string $auditor, string $note = ''): array {
    $st = $pdo->prepare("SELECT * FROM refund_apply WHERE id=?");
    $st->execute([$applyId]);
    $ra = $st->fetch();
    if (!$ra) return ['ok' => false, 'code' => 'notfound'];
    if ((int)$ra['status'] !== 0) return ['ok' => false, 'code' => 'handled'];

    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE refund_apply SET status=2, audit_by=?, audit_at=?, audit_note=? WHERE id=?")
        ->execute([$auditor, $now, $note, $applyId]);

    log_operation('退费审批驳回', "申请单ID={$applyId} 学员ID={$ra['student_id']} 金额={$ra['amount']} 意见={$note}");
    notice_to_student((int)$ra['student_id'], '退费申请未通过',
        '您的退费申请（¥' . number_format((float)$ra['amount'], 2) . '）未通过审核。'
        . ($note !== '' ? '意见：' . $note : '') . '如有疑问请联系机构前台。', true);

    return ['ok' => true, 'code' => 'ok'];
}