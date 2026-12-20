<?php
// 支出登记处理（v14）：新增 / 删除
// 联动：写入前先查 month_close，已锁定的月份拒绝写入；删除也要查（防止反结账前被改账）。
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/month_close.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/expense.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);
$CATS = ['房租', '水电', '器材', '宣传', '工资', '保险', '其他'];
$PAYS = ['银行转账', '现金', '微信', '支付宝'];

if ($act === 'add') {
    $category = v_post('category', '其他', false);
    $amount   = v_post_float('amount');
    $date     = v_post('expense_date', '', false);
    $payType  = v_post('pay_type', '银行转账', false);
    $remark   = trim(v_post('remark', '', false));
    if (mb_strlen($remark) > 200) $remark = mb_substr($remark, 0, 200);

    $ok = v_in($category, $CATS) && $amount > 0 && $amount <= 9999999
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && v_in($payType, $PAYS);
    if (!$ok) {
        header('Location: ' . site_url('admin/expense.php?month=' . substr($date, 0, 7) . '&msg=err'));
        exit;
    }
    $ym = substr($date, 0, 7);
    if (mc_is_locked($pdo, $ym)) {
        header('Location: ' . site_url('admin/expense.php?month=' . $ym . '&msg=locked'));
        exit;
    }
    $pdo->prepare("INSERT INTO expense(category,amount,expense_date,pay_type,remark,created_by,created_at) VALUES(?,?,?,?,?,?,?)")
        ->execute([$category, round($amount, 2), $date, $payType, $remark, $admin['username'], date('Y-m-d H:i:s')]);
    log_operation('支出登记', "分类={$category} 金额={$amount} 日期={$date} 方式={$payType} 备注={$remark}");
    header('Location: ' . site_url('admin/expense.php?month=' . $ym . '&msg=ok'));
    exit;
}

if ($act === 'del') {
    $id = v_post_int('id');
    $st = $pdo->prepare("SELECT * FROM expense WHERE id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        header('Location: ' . site_url('admin/expense.php?msg=err'));
        exit;
    }
    $ym = substr((string)$r['expense_date'], 0, 7);
    if (mc_is_locked($pdo, $ym)) {
        header('Location: ' . site_url('admin/expense.php?month=' . $ym . '&msg=locked'));
        exit;
    }
    $pdo->prepare("DELETE FROM expense WHERE id=?")->execute([$id]);
    log_operation('支出删除', "ID={$id} 分类={$r['category']} 金额={$r['amount']} 日期={$r['expense_date']} 备注={$r['remark']}");
    header('Location: ' . site_url('admin/expense.php?month=' . $ym . '&msg=delok'));
    exit;
}

header('Location: ' . site_url('admin/expense.php'));
exit;