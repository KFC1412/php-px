<?php
// 学员端：把我的课表导出为 .ics（可导入手机日历 / 系统日历，v14）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/ics.php';
require_student_login();
$pdo = db();
$stu = current_student();
$siteName = site_config('site_name') ?: '羽毛球培训中心';
ics_export_schedule($pdo, 'student', (int)$stu['id'], 'my_schedule_' . date('Ymd') . '.ics', $siteName, '我的课表导出');