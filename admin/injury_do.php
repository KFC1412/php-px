<?php
// 学员异常记录处理（v13）：登记 / 代为确认
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/injury.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/injury.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);

if ($act === 'add') {
    $r = injury_add($pdo, [
        'student_id'  => v_post_int('student_id'),
        'schedule_id' => v_post_int('schedule_id'),
        'coach_id'    => v_post_int('coach_id'),
        'happen_at'   => v_post('happen_at', '', false),
        'level'       => v_post_int('level'),
        'detail'      => v_post('detail'),
        'handle'      => v_post('handle', '', false),
    ], (string)$admin['username']);
    $sid = v_post_int('student_id');
    // 统一以「?」或「&」结尾，避免 student_id=0 时拼出 injury.php&msg=addok 这种坏链接
    $back = site_url('admin/injury.php') . ($sid > 0 ? '?student_id=' . $sid . '&' : '?');
    header('Location: ' . $back . 'msg=' . ($r[0] ? 'addok' : 'err'));
    exit;
}

if ($act === 'ack') {
    $r = injury_ack($pdo, v_post_int('id'), v_post('ack_name', '', false), v_post('note', '', false), (string)$admin['username']);
    header('Location: ' . site_url('admin/injury.php?msg=' . ($r[0] ? 'ackok' : 'err')));
    exit;
}

header('Location: ' . site_url('admin/injury.php?msg=err'));
exit;