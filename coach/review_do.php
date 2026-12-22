<?php
// 教练端课后点评写操作（只能提交自己的点评）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/review.php';
require_once __DIR__ . '/../lib/review_photo.php';
require_coach_login();
csrf_check();
$coach = current_coach();
$pdo = db();
$act = v_post('act', '', false);

if ($act === 'submit') {
    $rid = v_post_int('id');
    [$ok, $msg] = review_submit($pdo, $rid, v_post('content'), v_post('tags'),
        (int)$coach['id'], '教练:' . $coach['name']);
    if ($ok && review_photo_has_upload('photos')) {
        [$pok, $pmsg] = review_photo_upload($pdo, $rid, 'photos', 'coach', (int)$coach['id'], '教练:' . $coach['name']);
        if (!$pok) {
            header('Location: ' . site_url('coach/review.php?msg=photoerr&err=' . rawurlencode('点评已提交，但照片上传失败：' . $pmsg)));
            exit;
        }
    }
    header('Location: ' . site_url('coach/review.php?msg=' . ($ok ? 'ok' : 'err')));
    exit;
}

header('Location: ' . site_url('coach/review.php'));
exit;