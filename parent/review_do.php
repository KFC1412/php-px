<?php
// 家长端写操作：点评回执 / 评分（只能操作自己孩子的点评）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/review.php';
require_parent_login();
csrf_check();
$pa = current_parent();
$pdo = db();
$act = v_post('act', '', false);
$id  = v_post_int('id');
$sid = (int)$pa['student_id'];

// 归属校验：点评必须属于自己孩子，否则一律当作「不存在」
$st = $pdo->prepare("SELECT student_id FROM lesson_review WHERE id=?");
$st->execute([$id]);
if ((int)$st->fetchColumn() !== $sid) {
    header('Location: ' . site_url('parent/review.php?msg=err'));
    exit;
}

$by = $pa['name'] !== '' ? (string)$pa['name'] : '家长';
if ($act === 'ack') {
    [$ok] = review_ack($pdo, $id, $by, v_post('msg'));
    header('Location: ' . site_url('parent/review.php?msg=' . ($ok ? 'ackok' : 'err')));
    exit;
}
if ($act === 'score') {
    [$ok] = review_score($pdo, $id, v_post_int('score'), 'parent');
    header('Location: ' . site_url('parent/review.php?msg=' . ($ok ? 'scoreok' : 'err')));
    exit;
}
header('Location: ' . site_url('parent/review.php'));
exit;