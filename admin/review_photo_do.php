<?php
// 管理员后台：课后点评照片上传 / 删除（可代传、可管理任意点评照片）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/review_photo.php';
require_admin_login();
csrf_check();
$admin = current_admin();
$pdo = db();
$operator = '管理员:' . $admin['username'];
$act = v_post('act', 'upload', false);

if ($act === 'del') {
    [$ok, $msg] = review_photo_delete($pdo, v_post_int('photo_id'), 'admin', 0, $operator);
} else {
    [$ok, $msg] = review_photo_upload($pdo, v_post_int('review_id'), 'photos', 'admin', 0, $operator);
}
$code = $ok ? ($act === 'del' ? 'photodel' : 'photook') : 'photoerr';
header('Location: ' . site_url('admin/review.php?msg=' . $code . ($ok ? '' : '&err=' . rawurlencode($msg))));
exit;
