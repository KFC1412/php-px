<?php
// 退费申请处理：提交 / 通过（真正退款）/ 驳回
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/refund.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/refund.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);
$now = date('Y-m-d H:i:s');

if ($act === 'apply') {
    $studentId  = v_post_int('student_id');
    $contractId = v_post_int('contract_id');
    $amount     = v_post_float('amount');
    $lessons    = v_post_int('lessons');
    $payType    = v_post('pay_type', '微信', false);
    $reason     = v_post('reason');

    if (!v_all([
        $studentId > 0,
        v_in($payType, ['微信', '现金', '支付宝', '银行转账']),
        v_len($reason, 2, 200),
        $amount > 0,
        $lessons >= 0,
    ])) {
        header('Location: ' . site_url('admin/refund.php?act=new&msg=err'));
        exit;
    }

    // 申请阶段先校验一次，把明显不可能的申请挡在门外（审批时还会再校验一次）
    $chk = refund_check($pdo, $studentId, $contractId, (float)$amount, (int)$lessons);
    if (!$chk['ok']) {
        $map = ['lowlesson' => 'lowlesson', 'overlesson' => 'overlesson', 'over' => 'over', 'badcontract' => 'badcontract'];
        header('Location: ' . site_url('admin/refund.php?act=new&msg=' . ($map[$chk['code']] ?? 'err')));
        exit;
    }

    $pdo->prepare("INSERT INTO refund_apply(student_id,contract_id,amount,lessons,pay_type,reason,status,apply_by,apply_at,created_at)
                   VALUES(?,?,?,?,?,?,0,?,?,?)")
        ->execute([$studentId, $contractId, $amount, $lessons, $payType, $reason, $admin['username'], $now, $now]);
    $id = (int)$pdo->lastInsertId();

    log_operation('退费申请提交', "申请单ID={$id} 学员=" . ($chk['stu']['name'] ?? '') . " ID={$studentId} 金额={$amount} 课时={$lessons}"
        . (isset($chk['contract']['no']) ? " 合同=" . $chk['contract']['no'] : ' 合同=散单'));
    header('Location: ' . site_url('admin/refund.php?msg=applied'));
    exit;
}

$id = v_post_int('id');
$note = v_post('note', '', false);
if (mb_strlen($note) > 200) $note = mb_substr($note, 0, 200);
if ($id <= 0) { header('Location: ' . site_url('admin/refund.php?msg=err')); exit; }

if ($act === 'approve') {
    $r = refund_approve($pdo, $id, $admin['username'], $note);
    $msgMap = [
        'lowlesson' => 'lowlesson', 'overlesson' => 'overlesson', 'over' => 'over',
        'handled' => 'handled', 'notfound' => 'err', 'badcontract' => 'badcontract',
    ];
    header('Location: ' . site_url('admin/refund.php?msg=' . ($r['ok'] ? 'approved' : ($msgMap[$r['code']] ?? 'err'))));
    exit;
}

if ($act === 'reject') {
    $r = refund_reject($pdo, $id, $admin['username'], $note);
    header('Location: ' . site_url('admin/refund.php?msg=' . ($r['ok'] ? 'rejected' : 'handled')));
    exit;
}

header('Location: ' . site_url('admin/refund.php?msg=err'));
exit;