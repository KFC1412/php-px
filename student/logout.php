<?php
// 学员退出登录 - 清除session后跳转登录页
require_once __DIR__ . '/../auth.php';

student_logout();

header('Location: ' . site_url('student_login.php?msg=ok'));
exit;
