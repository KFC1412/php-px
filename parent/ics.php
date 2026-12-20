<?php
// 家长端：把孩子的课表导出为 .ics（可导入手机日历，v14）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/ics.php';
require_parent_login();
$pdo = db();
$pa = current_parent();
$siteName = site_config('site_name') ?: '羽毛球培训中心';
ics_export_schedule($pdo, 'student', (int)$pa['student_id'], 'kid_schedule_' . date('Ymd') . '.ics', $siteName, '家长端导出');