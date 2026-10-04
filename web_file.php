<?php
// 官网内容附件下载 —— 附件的唯一访问入口
// ------------------------------------------------------------------
// ⚠️ 附件存放在 upload/files/：upload/.htaccess 只放行图片扩展名，
//    附件**无法被直链访问**（Apache 下直接 403），必须经本端点下载。
// 鉴权：父内容 status=1 且未过期；visible='student' 时要求学员登录（管理员预览放行）。
// 路径防穿越：DB 里的 path 拼接后 realpath 必须仍落在 upload/ 内。
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';   // is_admin_logged_in / is_student_logged_in 在这里
$pdo = db();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT f.*, c.visible AS c_visible, c.status AS c_status, c.expire_at AS c_expire
                       FROM web_file f JOIN web_content c ON c.id = f.content_id WHERE f.id = ?");
$stmt->execute([$id]);
$f = $stmt->fetch();

$expired = $f && (string)$f['c_expire'] !== '' && (string)$f['c_expire'] < date('Y-m-d H:i:s');
if (!$f || (int)$f['c_status'] !== 1 || $expired) {
    http_response_code(404);
    exit('附件不存在或已下线');
}

$isAdmin = is_admin_logged_in();
if (!$isAdmin && (string)$f['c_visible'] === 'student' && !is_student_logged_in()) {
    header('Location: ' . site_url('student_login.php?back=' . urlencode('web_file.php?id=' . $id)));
    exit;
}

// 路径双重校验（防路径穿越：DB 值被篡改时也出不了 upload/）
$base = realpath(UPLOAD_DIR);
$full = realpath(__DIR__ . '/' . ltrim(str_replace('\\', '/', (string)$f['path']), '/'));
if ($base === false || $full === false || strpos($full, $base) !== 0 || !is_file($full)) {
    http_response_code(404);
    exit('附件文件缺失');
}

$name = (string)$f['name'];
$fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
if ($fallback === '' || $fallback === null) $fallback = 'attachment';
header('Content-Type: application/octet-stream');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . (string)filesize($full));
// filename= 给不认 RFC 5987 的老客户端兜底；filename*= 还原中文原名
header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('Cache-Control: private, max-age=0');
readfile($full);
exit;
