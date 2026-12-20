<?php
// 监管台账写操作：记一笔 / 保存上限
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/supervise.php';
require_admin_login();
csrf_check();
$pdo = db();
$admin = current_admin();
$who = (string)$admin['username'];
$act = v_post('act', '', false);

if ($act === 'add') {
    [$ok, $msg] = sup_add($pdo, [
        'contract_id' => v_post_int('contract_id'),
        'type'        => v_post_int('type', 1),
        'amount'      => v_post_float('amount'),
        'happen_at'   => v_post('happen_at'),
        'account'     => v_post('account'),
        'voucher'     => v_post('voucher'),
        'remark'      => v_post('remark'),
    ], $who);
    header('Location: ' . site_url('admin/supervise.php?msg=' . ($ok ? 'ok' : 'err')));
    exit;
}

if ($act === 'cfg') {
    $now = date('Y-m-d H:i:s');
    $items = [
        'sup_lesson_max' => (string)max(1, min(500, v_post_int('sup_lesson_max', 60))),
        'sup_month_max'  => (string)max(1, min(36, v_post_int('sup_month_max', 3))),
        'sup_amount_max' => (string)max(100, min(1000000, v_post_int('sup_amount_max', 5000))),
        'sup_account'    => mb_substr(v_post('sup_account'), 0, 100),
    ];
    $up = $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,'',?)
                         ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at");
    foreach ($items as $k => $v) $up->execute([$k, $v, $now]);
    log_operation('监管上限修改', '课时=' . $items['sup_lesson_max'] . ' 期限=' . $items['sup_month_max']
        . '月 金额=' . $items['sup_amount_max'] . ' 账户=' . $items['sup_account']);
    header('Location: ' . site_url('admin/supervise.php?msg=cfgok'));
    exit;
}

header('Location: ' . site_url('admin/supervise.php'));
exit;