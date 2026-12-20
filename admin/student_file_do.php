<?php
// 学员材料上传 / 删除（v13）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/student_file.php';
require_admin_login();
$pdo = db();
$admin = current_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/student_file.php'));
    exit;
}
csrf_check();

$act = v_post('act', '', false);
$studentId = v_post_int('student_id');
// 返回地址统一带上「?」或「&」结尾，后面拼 msg= 才不会出现 xxx.php&msg=err 这种坏链接
$back = site_url('admin/student_file.php') . ($studentId > 0 ? '?student_id=' . $studentId . '&' : '?');

if ($act === 'upload') {
    if (!isset($_FILES['file'])) {
        header('Location: ' . $back . 'msg=err');
        exit;
    }
    $r = stu_file_save($pdo, $studentId, $_FILES['file'], v_post('title', '', false), v_post('category', '其他', false), (string)$admin['username']);
    header('Location: ' . $back . 'msg=' . ($r['ok'] ? 'ok' : 'err'));
    exit;
}

if ($act === 'del') {
    $r = stu_file_del($pdo, v_post_int('id'), (string)$admin['username']);
    header('Location: ' . $back . 'msg=' . ($r[0] ? 'delok' : 'err'));
    exit;
}

header('Location: ' . $back . 'msg=err');
exit;