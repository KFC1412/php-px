<?php
// 教练退出登录
require_once __DIR__ . '/../auth.php';
coach_logout();
header('Location: ' . site_url('coach_login.php?msg=ok'));
exit;
