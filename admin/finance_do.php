<?php
// 财务操作处理 - 缴费/退费录入
// 联动逻辑：
//   缴费：finance新增 → lesson_log新增续费流水(change_num=正) → 触发器自动加课时
//   退费：finance新增退费 → lesson_log新增退费返还流水(change_num=负) → 触发器自动扣减课时
require_once __DIR__ . '/../auth.php';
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

if (!v_all([
    v_in($act, ['pay', 'refund']), $studentId > 0, $amount > 0, $lessons > 0,
    v_in($payType, ['微信', '现金', '支付宝', '银行转账']), v_len($remark, 0, 200),
])) {
    header('Location: ' . site_url('admin/finance.php?act=' . $act . '&msg=err'));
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

// 退费时校验剩余课时是否足够扣减
if ($act === 'refund' && (int)$stu['remain_lesson'] < $lessons) {
    header('Location: ' . site_url('admin/finance.php?act=refund&msg=low'));
    exit;
}

$finType = $act === 'pay' ? '缴费' : '退费';
$logType = $act === 'pay' ? '续费' : '退费返还';
$changeNum = $act === 'pay' ? $lessons : -$lessons;
$now = date('Y-m-d H:i:s');

$pdo->beginTransaction();
try {
    // 写财务记录（7列7占位符）
    $pdo->prepare("INSERT INTO finance(student_id,amount,type,pay_type,remark,created_by,created_at) VALUES(?,?,?,?,?,?,?)")
        ->execute([$studentId, $amount, $finType, $payType, $remark, $admin['username'], $now]);

    // 写课时流水：触发器会自动同步student.remain_lesson（schedule_id=NULL，共7列6占位符+1NULL）
    $pdo->prepare("INSERT INTO lesson_log(student_id,schedule_id,change_num,type,remark,created_by,created_at) VALUES(?,NULL,?,?,?,?,?)")
        ->execute([$studentId, $changeNum, $logType, $finType . ' ¥' . number_format($amount,2) . ' ' . $lessons . '课时', $admin['username'], $now]);

    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    header('Location: ' . site_url('admin/finance.php?act=' . $act . '&msg=err'));
    exit;
}

log_operation($finType . '录入', "学员=" . $stu['name'] . " ID={$studentId} 金额={$amount} 课时={$changeNum}");
notice_to_student($studentId, $finType . '已录入',
    $finType . '金额 ¥' . number_format($amount,2) . '，课时变动 ' . ($changeNum>0?'+':'') . $changeNum . '，请前往「缴费记录」查看。');

header('Location: ' . site_url('admin/finance.php?msg=ok'));
exit;
