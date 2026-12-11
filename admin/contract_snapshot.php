<?php
// 合同签署存证快照查看（仅后台登录可读，禁止直接走 upload/ 静态访问）
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

$id = v_get_int('id');
$stmt = $pdo->prepare("SELECT no, sign_snapshot FROM contract WHERE id=?");
$stmt->execute([$id]);
$c = $stmt->fetch();

$rel = $c ? (string)$c['sign_snapshot'] : '';
$file = $rel !== '' ? realpath(__DIR__ . '/../' . $rel) : false;
$base = realpath(__DIR__ . '/../upload/contract');

// 三重校验：记录存在、文件在 upload/contract 内、后缀必须是 .html
if (!$c || !$file || !$base || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0
    || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'html') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo '存证快照不存在或不可访问';
    exit;
}

// 快照为本地生成的静态 HTML，加沙箱策略避免任何脚本执行
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: sandbox allow-same-origin");
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
readfile($file);