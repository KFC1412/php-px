<?php
// 课程管理操作处理 - 新增/编辑/删除
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'GET' && v_get('act', '', false) === 'del') {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $id = v_get_int('id');
    if ($id > 0) {
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE course_id=?");
        $cnt->execute([$id]);
        if ((int)$cnt->fetchColumn() > 0) {
            // 已被引用，软删除：直接物理删除会导致历史排课无课程，改为只是不显示在前台
            // 这里采取：仅记录日志，禁止删除，提示用户
            header('Location: ' . site_url('admin/course.php?msg=err'));
        } else {
            require_once __DIR__ . '/../lib/trash.php';
            trash_delete($pdo, 'course', $id, '课程');
            log_operation('课程删除', '课程ID=' . $id . ' 已移入回收站');
            header('Location: ' . site_url('admin/course.php?msg=delok'));
        }
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/course.php'));
    exit;
}
csrf_check();

$id = v_post_int('id');
$name = v_post('name');
$type = v_post('type', '私教', false);
$price = v_post_float('price');
$desc = v_post('desc');

if (!v_all([v_len($name, 2, 30), v_in($type, ['私教', '小班', '大班']), v_between($price, 0), v_len($desc, 5, 500)])) {
    header('Location: ' . site_url('admin/course.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&msg=err'));
    exit;
}

try {
    if ($id > 0) {
        $pdo->prepare("UPDATE course SET name=?, type=?, price=?, `desc`=? WHERE id=?")
            ->execute([$name, $type, $price, $desc, $id]);
        log_operation('课程编辑', '课程ID=' . $id . ' ' . $name);
    } else {
        $pdo->prepare("INSERT INTO course(name,type,price,`desc`,created_at) VALUES(?,?,?,?,?)")
            ->execute([$name, $type, $price, $desc, date('Y-m-d H:i:s')]);
        log_operation('课程新增', '课程 ' . $name);
    }
    header('Location: ' . site_url('admin/course.php?msg=ok'));
} catch (PDOException $e) {
    header('Location: ' . site_url('admin/course.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&msg=err'));
}
exit;
