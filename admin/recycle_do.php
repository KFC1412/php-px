<?php
// 回收站写操作：恢复 / 彻底清理
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/trash.php';
require_admin_login();
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) csrf_check(); else csrf_check_get();
$pdo = db();
$admin = current_admin();
$who = (string)$admin['username'];
$act = $isPost ? v_post('act', '', false) : v_get('act', '', false);
$back = 'admin/recycle.php';

if ($act === 'del') {
    // 通用软删入口：各列表页的「删除」按钮统一打到?act=del&table=xxx&id=x
    $table = (string)v_get('table', '', false);
    [$ok, $msg] = trash_delete($pdo, $table, v_get_int('id'), $who);
    $backTo = (string)v_get('back', '', false);
    if ($backTo === '' || !preg_match('/^[\w\/\.\?=&%-]+$/', $backTo)) {
        $map = trash_tables();
        $backTo = $map[$table]['link'] ?? $back;
    }
    header('Location: ' . site_url($backTo . (strpos($backTo, '?') === false ? '?' : '&') . 'msg=' . ($ok ? 'delok' : 'err')));
    exit;
}

if ($act === 'restore') {
    $table = (string)v_get('table', '', false);
    [$ok, $msg] = trash_restore($pdo, $table, v_get_int('id'), $who);
    header('Location: ' . site_url($back . '?table=' . urlencode($table) . '&msg=' . ($ok ? 'restoreok' : 'err')));
    exit;
}

if ($act === 'purge' && $isPost) {
    $days = v_post_int('days', 30);
    [$n, $fail] = trash_purge($pdo, $days, $who);
    header('Location: ' . site_url($back . '?msg=' . ($n > 0 || $fail ? 'purgeok' : 'purgenone')));
    exit;
}

header('Location: ' . site_url($back));
exit;