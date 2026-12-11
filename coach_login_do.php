<?php
// 教练登录处理
require_once __DIR__ . '/auth.php';
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('coach_login.php'));
    exit;
}
csrf_check();

$phone = v_post('phone');
$password = v_post('password', '', false);

if (!v_all([v_phone($phone), v_blen($password, 6, 0)])) {
    record_login_fail('coach_pub');
    login_guard_fail('coach', $phone);
    header('Location: ' . site_url('coach_login.php?msg=err'));
    exit;
}

// 防暴力破解：session+IP 之外再加账号维度（落库，换 IP 也绕不过）
$limit = check_login_limit('coach_pub');
$guard = login_guard_check('coach', $phone);
if (!$limit['ok'] || !$guard['ok']) {
    header('Location: ' . site_url('coach_login.php?msg=lock'));
    exit;
}

$stmt = $pdo->prepare("SELECT id, name, phone, password, status FROM coach WHERE phone=?");
$stmt->execute([$phone]);
$coach = $stmt->fetch();

if (!$coach || $coach['password'] === '' || !password_verify($password, $coach['password'])) {
    record_login_fail('coach_pub');
    login_guard_fail('coach', $phone);
    header('Location: ' . site_url('coach_login.php?msg=err'));
    exit;
}
if ($coach['status'] == 0) {
    header('Location: ' . site_url('coach_login.php?msg=stop'));
    exit;
}
if ($coach['status'] == 2) {
    // 休假状态允许登录但给出提示
    $_SESSION['coach_warn'] = '您当前状态为休假，部分功能可能受限';
}

clear_login_fail('coach_pub');
login_guard_clear('coach', $phone);
coach_login_ok(['id' => $coach['id'], 'name' => $coach['name'], 'phone' => $coach['phone']]);
header('Location: ' . site_url('coach/index.php'));
exit;
