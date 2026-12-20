<?php
// 学员材料下载（v13）：必须管理员登录，且文件真实落在 upload/students/ 内
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/student_file.php';
require_admin_login();
$pdo = db();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { http_response_code(400); exit('参数错误'); }

$row = stu_file_row($pdo, $id);
if (!$row) { http_response_code(404); exit('文件不存在或已删除'); }

$full = realpath(dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', (string)$row['path']), '/'));
$base = realpath(stu_file_dir());
if ($full === false || $base === false || strpos($full, $base) !== 0 || !is_file($full)) {
    http_response_code(404);
    exit('文件已丢失，请联系上传人重新归档');
}

log_operation('学员材料下载', '学员ID=' . (int)$row['student_id'] . ' 材料ID=' . $id . ' 名称=' . $row['title']);

$ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
// MIME 只按扩展名判定：数据库里存的是上传时客户端报的 type，可被伪造，
// 若直接回显 text/html 就等于给了个同源 XSS 口子。
$map = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'webp' => 'image/webp', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
$mime = $map[$ext] ?? 'application/octet-stream';
// 图片类默认内联（弹窗预览用 <img src> 直接加载）；带 dl=1 时强制下载。
// 其余类型（pdf/doc/xls）一律强制下载：浏览器内联渲染 pdf 既慢又容易被当成"页面被替换"。
$inline = in_array($ext, ['jpg','jpeg','png','webp'], true) && (string)($_GET['dl'] ?? '') !== '1';
$fname = (string)$row['title'];
if ($fname === '') $fname = 'material';
// 文件名去掉路径分隔符与引号/换行，防响应头注入
$fname = str_replace(['/', '\\', '"', "\r", "\n"], '', $fname) . '.' . $ext;
$disp  = ($inline ? 'inline' : 'attachment') . '; filename="material.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($fname);

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($full));
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src none; img-src self');
header('Content-Disposition: ' . $disp);
readfile($full);
exit;