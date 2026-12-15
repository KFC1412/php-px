<?php
// 人员管理统一入口：学员 / 教练 / 管理员 三个标签页（仅超管可见管理员标签）
require_once __DIR__ . '/../auth.php';
require_admin_login();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '人员管理';
require_once __DIR__ . '/header.php';

$tab = $_GET['tab'] ?? 'student';
$hubTabs = [
    'student' => ['学员管理', 'student.php'],
    'coach'   => ['教练管理', 'coach.php'],
];
if (admin_can('admins')) $hubTabs['admin'] = ['管理员管理', 'user.php'];
$hubActive = in_array($tab, array_keys($hubTabs), true) ? $tab : 'student';
$hubTitle = '人员管理';
require __DIR__ . '/_hub.php';
require __DIR__ . '/footer.php';
