<?php
// 在线留言处理 - 接收POST，写入message表
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/legal.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('message.php'));
    exit;
}
csrf_check();

// 同意条款：后端必须再判一次（未勾选一律不受理）
if (!legal_consent_ok()) {
    header('Location: ' . site_url('message.php?msg=agree'));
    exit;
}

// 后端校验（规则见 lib/validator.php）
$name = v_post('name');
$phone = v_post('phone');
$content = v_post('content');

if (!v_all([v_name($name), v_phone($phone), v_len($content, 5, 500)])) {
    header('Location: ' . site_url('message.php?msg=err'));
    exit;
}

// 入库
$pdo = db();
$stmt = $pdo->prepare("INSERT INTO message(name,phone,content,reply,is_read,created_at) VALUES(?,?,?,'',0,?)");
try {
    $stmt->execute([$name, $phone, $content, date('Y-m-d H:i:s')]);
    header('Location: ' . site_url('message.php?msg=ok'));
} catch (PDOException $e) {
    header('Location: ' . site_url('message.php?msg=err'));
}
exit;
