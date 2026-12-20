<?php
// 教练端课后点评写操作（只能提交自己的点评）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/review.php';
require_coach_login();
csrf_check();
$coach = current_coach();
$pdo = db();
$act = v_post('act', '', false);

if ($act === 'submit') {
    [$ok, $msg] = review_submit($pdo, v_post_int('id'), v_post('content'), v_post('tags'),
        (int)$coach['id'], '教练:' . $coach['name']);
    header('Location: ' . site_url('coach/review.php?msg=' . ($ok ? 'ok' : 'err')));
    exit;
}

header('Location: ' . site_url('coach/review.php'));
exit;