<?php
// 管理员退出登录 - 清除session后跳转登录页
require_once __DIR__ . '/../auth.php';

// 已登录则记录操作日志后登出
if (is_admin_logged_in()) {
    $a = current_admin();
    log_operation('管理员退出', '管理员 ' . $a['username'] . ' 退出登录');
}
admin_logout();

header('Location: ' . site_url('admin/login.php?msg=ok'));
exit;
