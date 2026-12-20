<?php
// 班级管理处理端：新增/编辑（含成员同步）/软删
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();
$me  = current_admin();

function cls_back(string $msg = '', string $act = 'list', int $id = 0): void {
    $url = 'admin/classes.php';
    $q = [];
    if ($act !== 'list') { $q['act'] = $act; if ($id > 0) $q['id'] = (string)$id; }
    if ($msg !== '') $q['msg'] = $msg;
    if ($q) $url .= '?' . http_build_query($q);
    header('Location: ' . site_url($url));
    exit;
}

// ---------- 删除（GET + CSRF，软删班级，保留班级课历史） ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    csrf_check_get();
    if (v_get('act', '', false) !== 'del') cls_back();
    $id = v_get_int('id');
    if ($id <= 0) cls_back();
    $st = $pdo->prepare("SELECT name FROM class_group WHERE id=? AND deleted_at=''");
    $st->execute([$id]);
    $name = (string)$st->fetchColumn();
    if ($name === '') cls_back('nodelete');
    $pdo->prepare("UPDATE class_group SET deleted_at=?, deleted_by=? WHERE id=?")
        ->execute([date('Y-m-d H:i:s'), (int)($me['id'] ?? 0), $id]);
    log_operation('班级删除', '班级ID=' . $id . '（' . $name . '）已软删，成员与班级课历史保留');
    cls_back('delok');
}

// ---------- 新增 / 编辑（POST） ----------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') cls_back();
csrf_check();

$act    = v_post('act', '', false);
$id     = v_post_int('id');
$name   = v_post('name');
$course = v_post_int('course_id');
$coach  = v_post_int('coach_id');
$level  = v_post('level');
$cap    = v_post_int('capacity');
$status = v_post_int('status', 1) === 1 ? 1 : 0;
$remark = v_post('remark');
$ids    = v_post_ids('student_ids');   // 已转 int 数组

if (!in_array($act, ['add', 'edit'], true)) cls_back();
if (!v_len($name, 2, 40)) cls_back('err', $act, $id);
if ($cap < 0 || $cap > 999) cls_back('err', $act, $id);
if ($course > 0 && !(int)$pdo->query("SELECT COUNT(*) FROM course WHERE id=" . (int)$course)->fetchColumn()) cls_back('err', $act, $id);
if ($coach  > 0 && !(int)$pdo->query("SELECT COUNT(*) FROM coach WHERE id=" . (int)$coach)->fetchColumn()) cls_back('err', $act, $id);
// 成员必须是存在的在读学员
if ($ids) {
    $in = implode(',', array_map('intval', $ids));
    $valid = (int)$pdo->query("SELECT COUNT(*) FROM student WHERE id IN ($in) AND status=1 AND IFNULL(deleted_at,'')=''")->fetchColumn();
    if ($valid !== count($ids)) cls_back('err', $act, $id);
}

$pdo->beginTransaction();
try {
    if ($act === 'add') {
        $pdo->prepare("INSERT INTO class_group(name,course_id,coach_id,level,capacity,status,remark,created_at) VALUES(?,?,?,?,?,?,?,?)")
            ->execute([$name, $course, $coach, $level, $cap, $status, $remark, date('Y-m-d H:i:s')]);
        $id = (int)$pdo->lastInsertId();
    } else {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM class_group WHERE id=? AND deleted_at=''");
        $chk->execute([$id]);
        if ((int)$chk->fetchColumn() < 1) { $pdo->rollBack(); cls_back('nodelete'); }
        $pdo->prepare("UPDATE class_group SET name=?,course_id=?,coach_id=?,level=?,capacity=?,status=?,remark=? WHERE id=? AND deleted_at=''")
            ->execute([$name, $course, $coach, $level, $cap, $status, $remark, $id]);
        // 全量重建成员
        $pdo->prepare("DELETE FROM class_member WHERE class_id=?")->execute([$id]);
    }
    $now = date('Y-m-d H:i:s');
    $ins = $pdo->prepare("INSERT OR IGNORE INTO class_member(class_id,student_id,joined_at) VALUES(?,?,?)");
    foreach ($ids as $sid) $ins->execute([$id, $sid, $now]);
    $pdo->commit();
    log_operation('班级' . ($act === 'add' ? '新增' : '编辑'), '班级ID=' . $id . '（' . $name . '）成员' . count($ids) . '人');
    cls_back('ok', 'edit', $id);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    cls_back('err', $act, $id);
}
