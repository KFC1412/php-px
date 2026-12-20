<?php
// 教练端：把我的排课导出为 .ics（可导入手机日历，v14）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/ics.php';
require_coach_login();
$pdo = db();
$cch = current_coach();
$siteName = site_config('site_name') ?: '羽毛球培训中心';
ics_export_schedule($pdo, 'coach', (int)$cch['id'], 'coach_schedule_' . date('Ymd') . '.ics', $siteName, '教练端导出');