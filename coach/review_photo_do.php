<?php
// 教练端：课后点评照片上传 / 删除（只允许操作自己的点评）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/review_photo.php';
require_coach_login();
csrf_check();
$coach = current_coach();
$pdo = db();
$operator = '教练:' . $coach['name'];
$act = v_post('act', 'upload', false);

if ($act === 'del') {
    [$ok, $msg] = review_photo_delete($pdo, v_post_int('photo_id'), 'coach', (int)$coach['id'], $operator);
} else {
    [$ok, $msg] = review_photo_upload($pdo, v_post_int('review_id'), 'photos', 'coach', (int)$coach['id'], $operator);
}
$code = $ok ? ($act === 'del' ? 'photodel' : 'photook') : 'photoerr';
header('Location: ' . site_url('coach/review.php?msg=' . $code . ($ok ? '' : '&err=' . rawurlencode($msg))));
exit;
