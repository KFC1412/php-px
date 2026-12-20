<?php
// 财务操作处理 - 缴费/退费录入
// 联动逻辑：
//   缴费：finance新增 → lesson_log新增续费流水(change_num=正) → 触发器自动加课时
//   退费：finance新增退费 → lesson_log新增退费返还流水(change_num=负) → 触发器自动扣减课时
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/contract.php';
require_once __DIR__ . '/../lib/month_close.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/finance.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);
$studentId = v_post_int('student_id');
$amount = v_post_float('amount');
$lessons = v_post_int('lessons');
$payType = v_post('pay_type', '现金', false);
$remark = v_post('remark');
$contractId = v_post_int('contract_id');

if (!v_all([
    v_in($act, ['pay', 'refund']), $studentId > 0, $amount > 0, $lessons > 0,
    v_in($payType, ['微信', '现金', '支付宝', '银行转账']), v_len($remark, 0, 200),
])) {
    header('Location: ' . site_url('admin/finance.php?act=' . $act . '&msg=err'));
    exit;
}

// 表单一次性 nonce：同一 token 只允许提交一次（防双标签页并发 / 刷新后重放），失败回录入页提示
// 此处 $act 已被上面 v_all 限定为 pay|refund，拼进跳转 URL 是安全的
if (!form_nonce_check('finance', (string)($_POST['form_nonce'] ?? ''))) {
    header('Location: ' . site_url('admin/finance.php?act=' . $act . '&msg=expired'));
    exit;
}

// 月结锁定（v14）：当月已结账 → 拒绝再写入财务/课时流水（只能反结账后更正）
if (mc_is_locked($pdo, date('Y-m'))) {
    header('Location: ' . site_url('admin/finance.php?msg=locked'));
    exit;
}

// 校验学员存在
$stmt = $pdo->prepare("SELECT name, remain_lesson FROM student WHERE id=?");
$stmt->execute([$studentId]);
$stu = $stmt->fetch();
if (!$stu) {
    header('Location: ' . site_url('admin/finance.php?act=' . $act . '&msg=err'));
    exit;
}

// 校验关联合同：必须存在、必须属于该学员、必须已签署（待签/作废的合同不能收钱）
// 注：合同 expire_at 是「签署截止日」，只约束签署动作（contract_sign_do.php 已拦截过期签署），
//     不影响已生效合同在履约期内的收款 —— 体育培训允许分期/续费补缴。
$contract = null;
if ($contractId > 0) {
    $stmt = $pdo->prepare("SELECT id,no,student_id,status,amount,total_lesson FROM contract WHERE id=?");
    $stmt->execute([$contractId]);
    $contract = $stmt->fetch();
    if (!$contract || (int)$contract['student_id'] !== $studentId || (int)$contract['status'] < 1 || (int)$contract['status'] > 2) {
        header('Location: ' . site_url('admin/finance.php?act=' . $act . '&student_id=' . $studentId . '&msg=err'));
        exit;
    }
}

// 退费时校验剩余课时是否足够扣减
if ($act === 'refund' && (int)$stu['remain_lesson'] < $lessons) {
    header('Location: ' . site_url('admin/finance.php?act=refund&msg=low'));
    exit;
}

// 退费时校验「该合同剩余可退课时」是否足够：只校验学员总课时会出现
// 「A 合同发 30 课时、B 合同发 50 课时，退 A 合同 50 课时」的跨合同错扣。
// 口径：本合同已发课时（finance 净额）－ 本合同已消耗课时（lesson_log 上课消耗）。
if ($act === 'refund' && $contract !== null) {
    $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN type='缴费' THEN lessons ELSE -lessons END),0) FROM finance WHERE contract_id=?");
    $st->execute([$contractId]);
    $bought = (int)$st->fetchColumn();
    if ($bought === 0) $bought = (int)($contract['total_lesson'] ?? 0);   // 尚未录缴费时按合同课时估算
    $st = $pdo->prepare("SELECT COALESCE(-SUM(change_num),0) FROM lesson_log WHERE contract_id=? AND type='上课消耗'");
    $st->execute([$contractId]);
    $used = (int)$st->fetchColumn();
    $left = $bought - $used;
    if ($lessons > $left) {
        header('Location: ' . site_url('admin/finance.php?act=refund&student_id=' . $studentId . '&contract_id=' . $contractId . '&msg=overlesson'));
        exit;
    }
}

// 退费挂在合同上时，还必须校验金额不超过该合同「已收净额」：
// 只校验课时会出现「收了 3000 却退 5000」的账，财务口径直接失真。
if ($act === 'refund' && $contract !== null) {
    $paidInfo = contract_paid($pdo, $contractId);
    if ($amount - (float)$paidInfo['net'] > 0.01) {
        header('Location: ' . site_url('admin/finance.php?act=refund&student_id=' . $studentId . '&contract_id=' . $contractId . '&msg=over'));
        exit;
    }
}

$finType = $act === 'pay' ? '缴费' : '退费';
$logType = $act === 'pay' ? '续费' : '退费返还';
$changeNum = $act === 'pay' ? $lessons : -$lessons;
$now = date('Y-m-d H:i:s');

$pdo->beginTransaction();
try {
    // 写财务记录（9列9占位符）：contract_id 让合同页能算出「已收 / 待收」，
    // lessons 存本次课时数，避免以后靠 lesson_log 的备注文本反推数字。
    $pdo->prepare("INSERT INTO finance(student_id,amount,type,pay_type,remark,created_by,created_at,contract_id,lessons)
                   VALUES(?,?,?,?,?,?,?,?,?)")
        ->execute([$studentId, $amount, $finType, $payType, $remark, $admin['username'], $now, $contractId, $lessons]);

    // 写课时流水：触发器会自动同步student.remain_lesson。
    // contract_id 必须一起落：否则「这份合同收的课时到底用掉没有」永远算不出来。
    $logRemark = $finType . ' ¥' . number_format($amount,2) . ' ' . $lessons . '课时'
        . ($contract ? '（合同 ' . $contract['no'] . '）' : '');
    $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,contract_id,change_num,type,remark,created_by,created_at) VALUES(?,NULL,?,?,?,?,?,?)")
        ->execute([$studentId, $contractId, $changeNum, $logType, $logRemark, $admin['username'], $now]);

    // 监管台账联动（与财务流水同事务、同生共死；失败不阻断，只记提示进操作日志）：
    //   缴费 → 自动记「存入」（2026-12-18 新增：此前缴费从不写台账，导致对账页每笔缴费都报「少记」）
    //   退费 → 自动冲减（原有）；散单（contract_id=0）不关合同，台账以合同为单位，跳过
    $supTip = '';
    if ($contractId > 0) {
        require_once __DIR__ . '/../lib/supervise.php';
        if ($act === 'pay') {
            $sr = sup_add($pdo, [
                'type' => 1, 'amount' => $amount, 'contract_id' => $contractId, 'student_id' => $studentId,
                'happen_at' => date('Y-m-d'), 'account' => sup_config()['account'], 'voucher' => '',
                'remark' => '缴费自动入账：' . $logRemark,
            ], $admin['username']);
            // 超合同金额（超收）等校验会被 sup_add 拒绝 —— 财务允许超收、台账不允许，差额留给对账页提示
            if (!empty($sr[0])) $supTip = ' 监管台账存入=' . number_format($amount, 2);
            else $supTip = ' 监管台账入账失败：' . (string)($sr[1] ?? '');
        } else {
            $sr = sup_auto_refund($pdo, $contractId, $amount, $admin['username'], '退费冲减（财务直接退费）');
            if (!empty($sr['ok'])) $supTip = ' 监管台账冲减=' . number_format((float)$sr['amount'], 2);
            elseif (($sr['code'] ?? '') === 'dup') $supTip = ' 监管台账此前已冲减';
            elseif (($sr['code'] ?? '') === 'nobal') $supTip = ' 该合同未纳入监管，未冲减';
            else $supTip = ' 监管台账冲减失败：' . (string)($sr['msg'] ?? '');
        }
    }

    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    header('Location: ' . site_url('admin/finance.php?act=' . $act . '&msg=err'));
    exit;
}

log_operation($finType . '录入', "学员=" . $stu['name'] . " ID={$studentId} 金额={$amount} 课时={$changeNum}"
    . ($contract ? " 合同={$contract['no']}(ID={$contractId})" : " 合同=散单") . ($supTip ?? ''));
notice_to_student($studentId, $finType . '已录入',
    $finType . '金额 ¥' . number_format($amount,2) . '，课时变动 ' . ($changeNum>0?'+':'') . $changeNum
    . ($contract ? '（对应合同 ' . $contract['no'] . '）' : '') . '，请前往「缴费记录」查看。', true);

// 回跳：从合同页点进来的，处理完回合同详情，省得再翻一次菜单
if ($contractId > 0 && $act === 'pay') {
    header('Location: ' . site_url('admin/contract_view.php?id=' . $contractId . '&msg=paid'));
    exit;
}
header('Location: ' . site_url('admin/finance.php?msg=ok'));
exit;
