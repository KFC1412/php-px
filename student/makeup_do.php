<?php
// 学员补课申请处理（v13）：提交 / 撤销
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/makeup.php';
require_student_login();
$pdo = db();
$stu = current_student();
$sid = (int)$stu['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('student/makeup.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);

if ($act === 'apply') {
    $scId   = v_post_int('schedule_id');
    $remark = v_post('remark', '', false);
    $r = makeup_apply($pdo, $sid, $scId, (string)$remark);
    $map = ['full' => 'full', 'closed' => 'closed', 'late' => 'late', 'already' => 'already',
            'dup' => 'dup', 'stuoff' => 'stuoff', 'nosched' => 'closed', 'nostudent' => 'stuoff'];
    header('Location: ' . site_url('student/makeup.php?msg=' . ($r['ok'] ? 'ok' : ($map[$r['code']] ?? 'err'))));
    exit;
}

if ($act === 'cancel') {
    $r = makeup_cancel($pdo, v_post_int('id'), $sid);
    header('Location: ' . site_url('student/makeup.php?msg=' . ($r['ok'] ? 'cancelok' : 'notfound')));
    exit;
}

header('Location: ' . site_url('student/makeup.php?msg=err'));
exit;