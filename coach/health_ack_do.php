<?php
// 教练端：确认已阅读学员健康告知（v14，课前安全留痕）
// 规则：只能确认「与该教练有排课关联」的学员；健康告知为空时不允许确认（没内容可确认什么）。
require_once __DIR__ . '/../auth.php';
require_coach_login();
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('coach/my_students.php'));
    exit;
}
csrf_check();

$sid = v_post_int('id');
if ($sid <= 0) {
    header('Location: ' . site_url('coach/my_students.php'));
    exit;
}
$back = site_url('coach/my_student.php?id=' . $sid . '&hc=');

// 1) 学员必须存在，且健康告知有内容
$st = $pdo->prepare("SELECT id, name, health_note, health_coach_at FROM student WHERE id=?");
$st->execute([$sid]);
$stu = $st->fetch(PDO::FETCH_ASSOC);
if (!$stu || trim((string)$stu['health_note']) === '') {
    header('Location: ' . $back . 'err');
    exit;
}

// 2) 权限隔离：该学员必须与当前教练有排课关联（与 coach/my_student.php 的 SQL 同口径）
$q = $pdo->prepare("SELECT COUNT(*) FROM schedule s
                    WHERE IFNULL(s.deleted_at,'')=''
                      AND (s.student_id=? OR (',' || REPLACE(s.student_ids,' ','') || ',') LIKE ?)
                      AND (s.coach_id=? OR (',' || REPLACE(s.coach_ids,' ','') || ',') LIKE ?)");
$q->execute([$sid, '%,' . $sid . ',%', $coachId, '%,' . $coachId . ',%']);
if ((int)$q->fetchColumn() === 0) {
    header('Location: ' . $back . 'err');
    exit;
}

// 3) 已确认过就不覆盖原时间（保留「第一次确认」的留痕）
if (trim((string)($stu['health_coach_at'] ?? '')) === '') {
    $pdo->prepare("UPDATE student SET health_coach_by=?, health_coach_at=? WHERE id=?")
        ->execute([(string)$cch['name'], date('Y-m-d H:i:s'), $sid]);
    log_operation('教练确认健康告知', '学员=' . $stu['name'] . ' ID=' . $sid . ' 教练=' . $cch['name'] . ' ID=' . $coachId);
}

header('Location: ' . $back . 'ok');
exit;