<?php
// 教练可排时段 - 增删（v13 新增）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/coach_avail.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/coach_avail.php'));
    exit;
}
csrf_check();

$act     = v_post('act', '', false);
$coachId = v_post_int('coach_id');
$back    = site_url('admin/coach_avail.php?coach_id=' . $coachId);

if ($coachId <= 0) { header('Location: ' . site_url('admin/coach_avail.php?msg=err')); exit; }

if ($act === 'del') {
    $r = coach_avail_del($pdo, v_post_int('id'), $coachId, (string)$admin['username']);
    header('Location: ' . $back . '&msg=' . ($r[0] ? 'delok' : 'err'));
    exit;
}

if ($act === 'add_weekly') {
    $r = coach_avail_add_weekly($pdo, $coachId, array(
        'weekday'    => v_post_int('weekday'),
        'start_time' => v_post('start_time', '', false),
        'end_time'   => v_post('end_time', '', false),
        'note'       => v_post('note', '', false),
    ), (string)$admin['username']);
    header('Location: ' . $back . '&msg=' . ($r[0] ? 'ok' : 'err'));
    exit;
}

if ($act === 'add_off') {
    $r = coach_avail_add_off($pdo, $coachId, array(
        'day'        => v_post('day', '', false),
        'start_time' => v_post('start_time', '', false),
        'end_time'   => v_post('end_time', '', false),
        'note'       => v_post('note', '', false),
    ), (string)$admin['username']);
    header('Location: ' . $back . '&msg=' . ($r[0] ? 'ok' : 'err'));
    exit;
}

header('Location: ' . $back . '&msg=err');
exit;