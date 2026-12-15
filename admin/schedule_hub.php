<?php
// 排课管理统一入口：排课管理 / 排课模板 两个标签页
require_once __DIR__ . '/../auth.php';
require_admin_login();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '排课管理';
require_once __DIR__ . '/header.php';

$tab = $_GET['tab'] ?? 'schedule';
$hubTabs = [
    'schedule'  => ['排课管理', 'schedule.php'],
    'template'  => ['排课模板', 'schedule_template.php'],
];
$hubActive = in_array($tab, array_keys($hubTabs), true) ? $tab : 'schedule';
$hubTitle = '排课管理';
require __DIR__ . '/_hub.php';
require __DIR__ . '/footer.php';
