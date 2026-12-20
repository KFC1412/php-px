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
    // 月结锁定（v14）：当月已结账，不接受新的退费申请（避免锁定月里又冒出待审单）
    require_once __DIR__ . '/../lib/month_close.php';
    if (mc_is_locked($pdo, date('Y-m'))) {
        header('Location: ' . site_url('admin/refund.php?act=new&msg=locked'));
        exit;
    }
    $studentId  = v_post_int('student_id');
    $contractId = v_post_int('contract_id');
    $amount     = v_post_float('amount');
    $lessons    = v_post_int('lessons');
    $payType    = v_post('pay_type', '微信', false);
    $cause      = v_post('cause', '', false);
    if ($cause !== '' && !in_array($cause, refund_causes(), true)) $cause = '其他';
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

    $pdo->prepare("INSERT INTO refund_apply(student_id,contract_id,amount,lessons,pay_type,reason,cause,status,apply_by,apply_at,created_at)
                   VALUES(?,?,?,?,?,?,?,0,?,?,?)")
        ->execute([$studentId, $contractId, $amount, $lessons, $payType, $reason, $cause, $admin['username'], $now, $now]);
    $id = (int)$pdo->lastInsertId();

    log_operation('退费申请提交', "申请单ID={$id} 学员=" . ($chk['stu']['name'] ?? '') . " ID={$studentId} 金额={$amount} 课时={$lessons}"
        . (isset($chk['contract']['no']) ? " 合同=" . $chk['contract']['no'] : ' 合同=散单'));
    header('Location: ' . site_url('admin/refund.php?msg=applied'));
    exit;
}

if ($act === 'threshold') {
    [$ok, $msg] = refund_threshold_save($pdo, v_post_float('threshold'), (string)$admin['username']);
    header('Location: ' . site_url('admin/refund.php?msg=' . ($ok ? 'throk' : 'err')));
    exit;
}

$id = v_post_int('id');
$note = v_post('note', '', false);
if (mb_strlen($note) > 200) $note = mb_substr($note, 0, 200);
if ($id <= 0) { header('Location: ' . site_url('admin/refund.php?msg=err')); exit; }

if ($act === 'approve') {
    // 大额退费的第二复核人（阈值未开启时该参数会被忽略）
    $secondBy = v_post('second_by', '', false);
    $r = refund_approve($pdo, $id, $admin['username'], $note, $secondBy);
    $msgMap = [
        'lowlesson' => 'lowlesson', 'overlesson' => 'overlesson', 'over' => 'over',
        'handled' => 'handled', 'notfound' => 'err', 'badcontract' => 'badcontract',
        'needsecond' => 'needsecond', 'samesec' => 'samesec',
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