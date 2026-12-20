<?php
// 家长端切换孩子（v13 新增）
// 只允许切到「同一监护人手机号下」的孩子，切换目标必须在当场重新查出的列表里，
// 不信任 URL 里传来的任意 id。
require_once __DIR__ . '/header.php';
$pdo = db();
$pa = current_parent();
$cur = (int)$pa['student_id'];
$want = isset($_GET['sid']) ? (int)$_GET['sid'] : (isset($_POST['sid']) ? (int)$_POST['sid'] : 0);

$kids = parent_kids($pdo, $cur);
$ids  = array_map(function ($k) { return (int)$k['id']; }, $kids);
if ($want <= 0 || !in_array($want, $ids, true)) {
    header('Location: ' . site_url('parent/index.php'));
    exit;
}
if ($want === $cur) {
    header('Location: ' . site_url('parent/index.php'));
    exit;
}

$st = $pdo->prepare("SELECT id, name FROM student WHERE id=? AND status=1");
$st->execute([$want]);
$row = $st->fetch();
if (!$row) {
    header('Location: ' . site_url('parent/index.php'));
    exit;
}

$_SESSION['parent_student_id']   = (int)$row['id'];
$_SESSION['parent_student_name'] = (string)$row['name'];
$_SESSION['parent_last_active']  = time();

try {
    $pdo->prepare("INSERT INTO operation_log(admin_id,operate_type,content,created_at) VALUES(NULL,?,?,?)")
        ->execute(['家长切换孩子', '从学员ID=' . $cur . ' 切换到学员ID=' . (int)$row['id']
            . '（' . $row['name'] . '） 监护人=' . (string)$pa['name'], date('Y-m-d H:i:s')]);
} catch (PDOException $e) { }

header('Location: ' . site_url('parent/index.php'));
exit;