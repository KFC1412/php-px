<?php
// 管理员登录处理 - 仅接收POST，校验后跳转
require_once __DIR__ . '/../auth.php';

// 仅接受POST请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/login.php'));
    exit;
}

// CSRF校验
csrf_check();

// 防暴力破解：检查是否被锁定
$lockKey = 'admin_' . ($_SERVER['REMOTE_ADDR'] ?? '');
$limit = check_login_limit($lockKey);
if (!$limit['ok']) {
    header('Location: ' . site_url('admin/login.php?msg=lock'));
    exit;
}

// 后端校验输入
$username = v_post('username');
$password = v_post('password', '', false);
if (!v_all([v_blen($username, 3, 0), v_blen($password, 6, 0)])) {
    record_login_fail($lockKey);
    header('Location: ' . site_url('admin/login.php?msg=err'));
    exit;
}

// 查询管理员账号
$pdo = db();
$stmt = $pdo->prepare("SELECT id, username, password, realname, status FROM users WHERE username = ? LIMIT 1");
$stmt->execute([$username]);
$user = $stmt->fetch();

// 账号不存在或密码错误或账号已禁用
if (!$user || !password_verify($password, $user['password']) || (int)$user['status'] !== 1) {
    record_login_fail($lockKey);
    header('Location: ' . site_url('admin/login.php?msg=err'));
    exit;
}

// 登录成功：清空失败计数+写入session
clear_login_fail($lockKey);
admin_login_ok([
    'id'       => $user['id'],
    'username' => $user['username'],
    'realname' => $user['realname'],
]);

// 写入操作日志
log_operation('管理员登录', '管理员 ' . $user['username'] . ' 登录后台');

// 跳转后台首页
header('Location: ' . site_url('admin/index.php'));
exit;
