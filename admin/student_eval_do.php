<?php
// 成长档案写操作：保存（新增/修改）/ 移入回收站
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/eval.php';
require_once __DIR__ . '/../lib/trash.php';
require_admin_login();
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) csrf_check(); else csrf_check_get();

$pdo = db();
$admin = current_admin();
$act = $isPost ? v_post('act', 'save', false) : v_get('act', 'save', false);

if ($act === 'save') {
    $data = [
        'id'         => v_post_int('id'),
        'student_id' => v_post_int('student_id'),
        'eval_date'  => v_post('eval_date'),
        'height'     => v_post_float('height'),
        'weight'     => v_post_float('weight'),
        'grip'       => v_post_float('grip'),
        'jump'       => v_post_float('jump'),
        'shuttle'    => v_post_float('shuttle'),
        'tech'       => $_POST['tech'] ?? [],
        'comment'    => v_post('comment'),
        'coach_id'   => v_post_int('coach_id'),
        'photos'     => v_post('photos'),
        'source_review_id' => v_post_int('source_review_id'),
    ];
    // 照片：优先级「新上传 > 保留原值」
    if (isset($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        try {
            $rel = save_image('photo');   // 压缩到 ≤20KB，随机名 .jpg
            $data['photos'] = basename($rel);
        } catch (RuntimeException $e) {
            header('Location: ' . site_url('admin/student_eval.php?student_id=' . $data['student_id'] . '&msg=eimg'));
            exit;
        }
    }
    [$ok, $msg] = eval_save($pdo, $data, (string)$admin['username']);
    header('Location: ' . site_url('admin/student_eval.php?student_id=' . $data['student_id'] . '&msg=' . ($ok ? 'ok' : 'err')));
    exit;
}

if ($act === 'del') {
    $id = v_get_int('id');
    $st = $pdo->prepare("SELECT student_id FROM student_eval WHERE id=?");
    $st->execute([$id]);
    $sid = (int)$st->fetchColumn();
    [$ok] = trash_delete($pdo, 'student_eval', $id, (string)$admin['username']);
    header('Location: ' . site_url('admin/student_eval.php?student_id=' . $sid . '&msg=' . ($ok ? 'delok' : 'err')));
    exit;
}

header('Location: ' . site_url('admin/student_eval.php'));
exit;