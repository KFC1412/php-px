<?php
// 补课申请处理（v13）：通过（占位）/ 驳回
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/makeup.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/makeup.php'));
    exit;
}
csrf_check();

$act  = v_post('act', '', false);
$id   = v_post_int('id');
$note = v_post('note', '', false);
if (mb_strlen($note) > 200) $note = mb_substr($note, 0, 200);
if ($id <= 0) { header('Location: ' . site_url('admin/makeup.php?msg=notfound')); exit; }

if ($act === 'approve') {
    $r = makeup_approve($pdo, $id, (string)$admin['username'], (string)$note);
    $code = $r['ok'] ? 'ok' : ($r['code'] ?? 'err');
    $map = ['full' => 'full', 'closed' => 'closed', 'conflict' => 'conflict',
            'notfound' => 'notfound', 'handled' => 'handled', 'nosched' => 'closed'];
    header('Location: ' . site_url('admin/makeup.php?msg=' . ($r['ok'] ? 'ok' : ($map[$code] ?? 'err'))));
    exit;
}

if ($act === 'reject') {
    $r = makeup_reject($pdo, $id, (string)$admin['username'], (string)$note);
    header('Location: ' . site_url('admin/makeup.php?msg=' . ($r['ok'] ? 'rejectok' : 'handled')));
    exit;
}

header('Location: ' . site_url('admin/makeup.php?msg=err'));
exit;