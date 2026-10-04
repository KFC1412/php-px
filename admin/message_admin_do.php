<?php
// 在线留言管理操作处理 - 标记已读/回复
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

// GET：标记已读
if ($_SERVER['REQUEST_METHOD'] === 'GET' && v_get('act', '', false) === 'read') {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $id = v_get_int('id');
    if ($id > 0) {
        $pdo->prepare("UPDATE message SET is_read=1 WHERE id=?")->execute([$id]);
        log_operation('留言标记已读', '留言ID=' . $id);
    }
    header('Location: ' . site_url('admin/message_admin.php?msg=ok'));
    exit;
}

// POST：回复
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/message_admin.php'));
    exit;
}
csrf_check();

$id = v_post_int('id');
$reply = v_post('reply');
if (!v_all([$id > 0, v_len($reply, 2, 500)])) {
    header('Location: ' . site_url('admin/message_admin.php?act=reply&id=' . $id . '&msg=err'));
    exit;
}
$pdo->prepare("UPDATE message SET reply=?, is_read=1 WHERE id=?")->execute([$reply, $id]);
log_operation('留言回复', '留言ID=' . $id);
header('Location: ' . site_url('admin/message_admin.php?msg=replyok'));
exit;
