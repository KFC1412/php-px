<?php
// 家长端退出登录（2026-12-10 新增）
require_once __DIR__ . '/../auth.php';
parent_logout();
header('Location: ' . site_url('parent_login.php?msg=ok'));
exit;