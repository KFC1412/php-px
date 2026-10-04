<?php
// 前台课程详情 AJAX 接口（访客可访问，只读）
// 返回 JSON：{code:0, data:{id,name,type,price,desc}} 或 {code:1, msg:'...'}
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    echo json_encode(['code' => 1, 'msg' => '参数错误'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
$stmt = $pdo->prepare("SELECT id, name, type, price, `desc` FROM course WHERE id=?");
$stmt->execute([$id]);
$c = $stmt->fetch();

if (!$c) {
    echo json_encode(['code' => 1, 'msg' => '课程不存在'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'code' => 0,
    'data' => [
        'id'    => (int)$c['id'],
        'name'  => $c['name'],
        'type'  => $c['type'],
        'price' => (float)$c['price'],
        'desc'  => $c['desc'],
    ],
], JSON_UNESCAPED_UNICODE);
