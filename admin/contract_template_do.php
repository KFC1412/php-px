<?php
// 合同模板保存 / 启停
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();

$act = v_get('act', '');

// 启用/停用（GET + csrf）
if ($act === 'toggle') {
    csrf_check_get();
    $id = v_get_int('id');
    $q = $pdo->prepare("SELECT status FROM contract_template WHERE id=?");
    $q->execute([$id]);
    $cur = $q->fetchColumn();
    if ($cur === false) {
        header('Location: ' . site_url('admin/contract_template.php?msg=err'));
        exit;
    }
    $new = (int)$cur === 1 ? 0 : 1;
    $pdo->prepare("UPDATE contract_template SET status=?, updated_at=? WHERE id=?")
        ->execute([$new, date('Y-m-d H:i:s'), $id]);
    log_operation('合同模板状态', '模板ID=' . $id . ' 状态=' . $new);
    header('Location: ' . site_url('admin/contract_template.php?msg=ok'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/contract_template.php'));
    exit;
}
csrf_check();

$id      = v_post_int('id');
$name    = v_post('name');
$version = v_post('version', 'v1.0');
$status  = v_in(v_post('status'), ['0', '1']) ? (int)v_post('status') : 1;
$content = v_post('content');

if (!v_all([v_len($name, 2, 50), v_len($version, 1, 20), v_len($content, 50, 20000)])) {
    header('Location: ' . site_url('admin/contract_template.php?msg=err'));
    exit;
}
$now = date('Y-m-d H:i:s');

try {
    if ($id > 0) {
        $pdo->prepare("UPDATE contract_template SET name=?, version=?, content=?, status=?, updated_at=? WHERE id=?")
            ->execute([$name, $version, $content, $status, $now, $id]);
        log_operation('合同模板编辑', '模板ID=' . $id . ' ' . $name . ' ' . $version);
    } else {
        $pdo->prepare("INSERT INTO contract_template(name,version,content,status,created_at,updated_at) VALUES(?,?,?,?,?,?)")
            ->execute([$name, $version, $content, $status, $now, $now]);
        log_operation('合同模板新增', '模板 ' . $name . ' ' . $version);
    }
    header('Location: ' . site_url('admin/contract_template.php?msg=ok'));
} catch (PDOException $e) {
    header('Location: ' . site_url('admin/contract_template.php?msg=err'));
}
exit;