<?php
// 学员端写操作：点评打分 / 已阅回执（只能操作自己的点评）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/review.php';
require_student_login();
csrf_check();
$stu = current_student();
$pdo = db();
$act = v_post('act', '', false);
$id  = v_post_int('id');

$st = $pdo->prepare("SELECT student_id FROM lesson_review WHERE id=?");
$st->execute([$id]);
if ((int)$st->fetchColumn() !== (int)$stu['id']) {
    header('Location: ' . site_url('student/my_eval.php?msg=err'));
    exit;
}
if ($act === 'score') {
    [$ok] = review_score($pdo, $id, v_post_int('score'), 'student');
    header('Location: ' . site_url('student/my_eval.php?msg=' . ($ok ? 'scoreok' : 'err')));
    exit;
}
if ($act === 'ack') {
    [$ok] = review_ack($pdo, $id, (string)$stu['name'], '');
    header('Location: ' . site_url('student/my_eval.php?msg=' . ($ok ? 'ackok' : 'err')));
    exit;
}
header('Location: ' . site_url('student/my_eval.php'));
exit;