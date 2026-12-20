<?php
// 月结锁定处理（v14）：close=结账 / unlock=反结账（仅超管）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/month_close.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/month_close.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);
$ym  = v_post('ym', '', false);
if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
    header('Location: ' . site_url('admin/month_close.php?msg=err'));
    exit;
}
$curYm = date('Y-m');

if ($act === 'close') {
    if ($ym >= $curYm) {            // 当月/未来月不结账：还在记账中
        header('Location: ' . site_url('admin/month_close.php?msg=future'));
        exit;
    }
    if (mc_is_locked($pdo, $ym)) {
        header('Location: ' . site_url('admin/month_close.php?msg=locked'));
        exit;
    }
    $snap = mc_snapshot($pdo, $ym);
    if ($snap['pay'] == 0 && $snap['refund'] == 0 && $snap['expense'] == 0 && $snap['used'] == 0 && $snap['settle'] == 0) {
        header('Location: ' . site_url('admin/month_close.php?msg=empty'));
        exit;
    }
    $pdo->prepare("INSERT INTO month_close(ymonth,closed_by,closed_at,remark,snapshot_json) VALUES(?,?,?,?,?)")
        ->execute([$ym, $admin['username'], date('Y-m-d H:i:s'), '', json_encode($snap, JSON_UNESCAPED_UNICODE)]);
    log_operation('月结锁定', "月份={$ym} 快照=" . json_encode($snap, JSON_UNESCAPED_UNICODE));
    header('Location: ' . site_url('admin/month_close.php?msg=ok'));
    exit;
}

if ($act === 'unlock') {
    if (($admin['role'] ?? '') !== 'super') {
        header('Location: ' . site_url('admin/month_close.php?msg=super'));
        exit;
    }
    $remark = trim(v_post('remark', '', false));
    if (mb_strlen($remark) > 100) $remark = mb_substr($remark, 0, 100);
    $st = $pdo->prepare("SELECT id FROM month_close WHERE ymonth=?");
    $st->execute([$ym]);
    if (!$st->fetchColumn()) {
        header('Location: ' . site_url('admin/month_close.php?msg=err'));
        exit;
    }
    $pdo->prepare("DELETE FROM month_close WHERE ymonth=?")->execute([$ym]);
    log_operation('月结反结账', "月份={$ym} 原因=" . ($remark !== '' ? $remark : '未填写'));
    header('Location: ' . site_url('admin/month_close.php?msg=unlockok'));
    exit;
}

header('Location: ' . site_url('admin/month_close.php'));
exit;