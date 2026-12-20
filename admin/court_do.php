<?php
// 场地管理操作处理 - 新增/编辑/删除
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'GET' && v_get('act', '', false) === 'del') {
    csrf_check_get();   // 统一 GET CSRF 强校验
    // 删除（仅未被排课引用时）
    $id = v_get_int('id');
    if ($id > 0) {
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE court_id=?");
        $cnt->execute([$id]);
        if ((int)$cnt->fetchColumn() > 0) {
            $pdo->prepare("UPDATE court SET status=0 WHERE id=?")->execute([$id]);
            log_operation('场地停用', '场地ID=' . $id . ' 已被排课引用，仅停用');
        } else {
            require_once __DIR__ . '/../lib/trash.php';
            trash_delete($pdo, 'court', $id, '场地');
            log_operation('场地删除', '场地ID=' . $id . ' 已移入回收站');
        }
        header('Location: ' . site_url('admin/court.php?msg=delok'));
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/court.php'));
    exit;
}
csrf_check();

$id = v_post_int('id');
$name = v_post('name');
$type = v_post('type', '室内', false);
$status = v_post_int('status', 1);
$maintainStart = v_post('maintain_start');
$maintainEnd = v_post('maintain_end');

// 后端校验（规则见 lib/validator.php）
if (!v_all([v_len($name, 1, 20), v_in($type, ['室内', '室外']), v_in($status, [0, 1])])) {
    header('Location: ' . site_url('admin/court.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&msg=err'));
    exit;
}
// 维护时段格式化（datetime-local → Y-m-d H:i:s）
if ($maintainStart !== '') $maintainStart = date('Y-m-d H:i:s', strtotime($maintainStart));
if ($maintainEnd !== '')   $maintainEnd   = date('Y-m-d H:i:s', strtotime($maintainEnd));
// 校验维护时段合理性
if ($maintainStart !== '' && $maintainEnd !== '' && $maintainEnd <= $maintainStart) {
    header('Location: ' . site_url('admin/court.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&msg=err'));
    exit;
}

try {
    if ($id > 0) {
        $pdo->prepare("UPDATE court SET name=?, type=?, status=?, maintain_start=?, maintain_end=? WHERE id=?")
            ->execute([$name, $type, $status, $maintainStart, $maintainEnd, $id]);
        log_operation('场地编辑', '场地ID=' . $id . ' ' . $name);
    } else {
        $pdo->prepare("INSERT INTO court(name,type,status,maintain_start,maintain_end,created_at) VALUES(?,?,?,?,?,?)")
            ->execute([$name, $type, $status, $maintainStart, $maintainEnd, date('Y-m-d H:i:s')]);
        log_operation('场地新增', '场地 ' . $name);
    }
    header('Location: ' . site_url('admin/court.php?msg=ok'));
} catch (PDOException $e) {
    header('Location: ' . site_url('admin/court.php?act=' . ($id>0?'edit':'add') . '&id=' . $id . '&msg=err'));
}
exit;
