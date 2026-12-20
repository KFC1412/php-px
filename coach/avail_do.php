<?php
// 教练端：可排时段增删（v14）—— 只允许操作自己的记录（coach_id 一律取会话里的本人 ID，不信表单）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/coach_avail.php';
require_coach_login();
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('coach/avail.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);
$back = site_url('coach/avail.php');

if ($act === 'del') {
    // 第三个参数传本人 coachId：库函数里 WHERE id=? AND coach_id=?，删不到别人的
    $r = coach_avail_del($pdo, v_post_int('id'), $coachId, (string)$cch['name']);
    header('Location: ' . $back . '?msg=' . ($r[0] ? 'delok' : 'err'));
    exit;
}

if ($act === 'add_weekly') {
    $r = coach_avail_add_weekly($pdo, $coachId, array(
        'weekday'    => v_post_int('weekday'),
        'start_time' => v_post('start_time', '', false),
        'end_time'   => v_post('end_time', '', false),
        'note'       => v_post('note', '', false),
    ), (string)$cch['name'] . '（教练本人）');
    header('Location: ' . $back . '?msg=' . ($r[0] ? 'ok' : 'bad'));
    exit;
}

if ($act === 'add_off') {
    $r = coach_avail_add_off($pdo, $coachId, array(
        'day'        => v_post('day', '', false),
        'start_time' => v_post('start_time', '00:00', false),
        'end_time'   => v_post('end_time', '23:59', false),
        'note'       => v_post('note', '', false),
    ), (string)$cch['name'] . '（教练本人）');
    header('Location: ' . $back . '?msg=' . ($r[0] ? 'ok' : 'bad'));
    exit;
}

header('Location: ' . $back . '?msg=err');
exit;