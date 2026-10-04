<?php
// 前台教练详情 AJAX 接口（访客可访问，只读）
// 返回 JSON：{code:0, data:{id,name,avatar,intro,skill,gender,job,level,status}} 或 {code:1, msg:'...'}
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    echo json_encode(['code' => 1, 'msg' => '参数错误'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
$stmt = $pdo->prepare("SELECT id, name, avatar, intro, skill, gender, job_type, level, status FROM coach WHERE id=?");
$stmt->execute([$id]);
$k = $stmt->fetch();

if (!$k) {
    echo json_encode(['code' => 1, 'msg' => '教练不存在'], JSON_UNESCAPED_UNICODE);
    exit;
}

$statusText = [1 => '在职', 2 => '休假', 0 => '停用'];

echo json_encode([
    'code' => 0,
    'data' => [
        'id'     => (int)$k['id'],
        'name'   => $k['name'],
        'avatar' => $k['avatar'] ? site_url($k['avatar']) : '',
        'intro'  => $k['intro'],
        'skill'  => $k['skill'],
        // 档案字段：性别/任职类型/级别是自由文本或短枚举，一律先规范成文本再下发，前端只做转义展示
        'gender' => gender_text((int)$k['gender']),
        'job'    => coach_job_text((int)$k['job_type']),
        'level'  => level_text((string)$k['level']),
        'status'  => $statusText[$k['status']] ?? '未知',
    ],
], JSON_UNESCAPED_UNICODE);
