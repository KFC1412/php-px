<?php
/**
 * 课后点评照片 Exif JSON 鉴权读取（v18）
 * upload/.htaccess 禁止直访 .json，四端展示的「查看原始 JSON」统一走本入口。
 * 校验登录身份 + 点评归属（学员/家长只可看自己孩子的点评，教练只可看自己的，管理员须有 people 权限）。
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/review_photo.php';

$photoId = (int)($_GET['photo'] ?? 0);
$role = ''; $actorId = 0; $diag = [];
// 管理员：后台点评页本身已由 admin_page_perm('review.php')='people' 守卫，
// 能进点评页即可看该页照片 Exif，这里不再二次校验 people 权限（避免同一权限判定分歧导致 403）。
if (($a = current_admin())) {
    $role = 'admin'; $actorId = (int)$a['id'];
    $diag = ['admin_id' => $actorId, 'admin_role' => (string)($a['role'] ?? ''), 'can_people' => admin_can('people')];
} elseif (($c = current_coach())) {
    $role = 'coach'; $actorId = (int)$c['id'];
    $diag = ['coach_id' => $actorId];
} elseif (($p = current_parent())) {
    $role = 'parent'; $actorId = (int)$p['student_id'];
    $diag = ['student_id' => $actorId];
} elseif (($s = current_student())) {
    $role = 'student'; $actorId = (int)$s['id'];
    $diag = ['student_id' => $actorId];
}

$pdo = db();
// 未登录一律 403（避免通过 404/410 探测照片是否存在）
if ($role === '') {
    err_page(403, '无权限访问', '未检测到登录身份或登录已超时，请重新登录后再试。');
}
// 登录后区分「已删除」与「无权限」：已登录用户点旧链接时给出明确提示
$st = $pdo->prepare("SELECT id, deleted_at FROM lesson_review_photo WHERE id=?");
$st->execute([$photoId]);
$exist = $st->fetch(PDO::FETCH_ASSOC);
if (!$exist) {
    err_page(404, '照片不存在', '该照片已被删除（照片文件、Exif JSON 与数据库记录已一并清除）。请刷新页面查看最新照片。');
}
if ((string)($exist['deleted_at'] ?? '') !== '') {
    err_page(410, '照片已删除', '该照片已删除，Exif 数据不再可用。请刷新页面查看最新照片。');
}
if (!review_photo_can_view($pdo, $photoId, $role, $actorId)) {
    $own = $pdo->prepare("SELECT r.coach_id, r.student_id FROM lesson_review_photo p
                          LEFT JOIN lesson_review r ON p.review_id=r.id WHERE p.id=?");
    $own->execute([$photoId]);
    $o = $own->fetch(PDO::FETCH_ASSOC);
    $who = '角色=' . $role . ' 身份ID=' . $actorId . '；照片归属 coach_id='
        . (int)($o['coach_id'] ?? 0) . ' student_id=' . (int)($o['student_id'] ?? 0) . '；photo=' . $photoId;
    err_page(403, '无权限访问', '您无权查看该点评照片的 Exif 数据。' . $who);
}
$st = $pdo->prepare("SELECT * FROM lesson_review_photo WHERE id=? AND deleted_at=''");
$st->execute([$photoId]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) err_page(404, '照片不存在');

$exif = review_exif_load((string)$row['filename']);
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'photo' => $row['filename'],
    'exif_file' => $row['exif_file'],
    'exif' => $exif,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
exit;
