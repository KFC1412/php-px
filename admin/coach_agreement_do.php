<?php
// 教练合作协议处理 - 发起 / 作废（均需管理员 + CSRF）
require_once __DIR__ . '/../auth.php';
require_admin_login();

$act = $_GET['act'] ?? ($_POST['act'] ?? '');
$pdo = db();

// 作废走 GET（带 CSRF token），发起走 POST（csrf_check）
if ($act === 'void') {
    csrf_check_get();
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) { header('Location: ' . site_url('admin/coach_agreement.php?msg=err')); exit; }
    $st = $pdo->prepare('UPDATE coach_agreement SET status=3, updated_at=? WHERE id=? AND status=0');
    $st->execute([date('Y-m-d H:i:s'), $id]);
    log_operation('教练协议作废', '协议ID=' . $id);
    header('Location: ' . site_url('admin/coach_agreement.php?msg=ok'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $act !== 'create') {
    header('Location: ' . site_url('admin/coach_agreement.php'));
    exit;
}
csrf_check();

$coachId = (int)v_post('coach_id', '0');
$title   = v_post('title');
$content = v_post('content', '', false);
$days    = (int)v_post('expire_days', '30');

if ($coachId <= 0 || !v_len($title, 2, 100) || mb_strlen($content, 'UTF-8') < 10) {
    header('Location: ' . site_url('admin/coach_agreement.php?msg=err'));
    exit;
}
$days = max(1, min(365, $days));

// 服务端强制：教练必须已授权才能发起协议
$coach = $pdo->prepare('SELECT id, name, can_sign_agreement, status FROM coach WHERE id=?');
$coach->execute([$coachId]);
$c = $coach->fetch();
if (!$c || (int)$c['can_sign_agreement'] !== 1) {
    header('Location: ' . site_url('admin/coach_agreement.php?msg=noauth'));
    exit;
}

$now = date('Y-m-d H:i:s');
$no  = 'CA' . date('YmdHis') . str_pad((string)random_int(0, 999), 3, '0', STR_PAD_LEFT);
$token = bin2hex(random_bytes(16));
$expire = date('Y-m-d H:i:s', time() + $days * 86400);
$admin = current_admin();
$by = $admin['username'] ?? 'admin';

$st = $pdo->prepare("INSERT INTO coach_agreement
    (coach_id, no, title, content, status, token, expire_at, created_by, created_at)
    VALUES (?,?,?,?,0,?,?,?,?)");
$st->execute([$coachId, $no, $title, $content, $token, $expire, $by, $now]);

log_operation('教练协议发起', '协议ID=' . $pdo->lastInsertId() . ' 教练ID=' . $coachId . ' 编号=' . $no);
header('Location: ' . site_url('admin/coach_agreement.php?msg=ok'));
exit;
