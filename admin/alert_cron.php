<?php
/**
 * 定时任务：扫描「课时不足 / 流失风险 / 长期未开课」学员并自动发送站内提醒
 * ------------------------------------------------------------------
 * 用法（命令行）：
 *   php admin/alert_cron.php                       # 默认 14 天未上课 / 剩余≤5 课时 / 30 天未开课
 *   php admin/alert_cron.php 21 3 45               # 自定义三个阈值
 *   php admin/alert_cron.php 14 5 30 --dry-run     # 只打印将要发送的名单，不写库
 *
 * 去重：同一标题的提醒，同一位学员 7 天内只发一次，避免每日任务重复轰炸。
 * 注意：CLI 下没有管理员会话，operation_log.admin_id 必须写 NULL
 *       （该列有外键 REFERENCES users(id)，写 0 会外键失败）。
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("该脚本仅限命令行运行\n");
}

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/alert_lib.php';

$args     = array_slice($argv, 1);
$dryRun   = in_array('--dry-run', $args, true);
$nums     = array_values(array_filter($args, function ($a) { return ctype_digit((string)$a); }));
$lostDays = (int)($nums[0] ?? 14);
$lowTh    = (int)($nums[1] ?? 5);
$idleDays = (int)($nums[2] ?? 30);
$dedupe   = 7;

$pdo  = db();
$rows = alert_build($pdo, $lostDays, $lowTh, $idleDays);

$sent = 0; $dup = 0; $fail = 0;
foreach ($rows as $r) {
    $tag = alert_top_tag($r['tags']);
    if ($dryRun) {
        [$title] = alert_notice_text($r, $tag);
        echo '  [将发送] ' . $r['name'] . '（剩余 ' . $r['remain'] . ' 课时'
           . ($r['days'] === null ? '' : '，' . $r['days'] . ' 天未上课') . '）→ ' . $title . "\n";
        continue;
    }
    $res = alert_notify($pdo, $r, $dedupe);
    if ($res === 'sent')        $sent++;
    elseif ($res === 'dup')     $dup++;
    else                        $fail++;
}

$stamp = date('Y-m-d H:i:s');
if (!$dryRun) {
    $content = '阈值 流失' . $lostDays . '天/课时≤' . $lowTh . '/未开课' . $idleDays . '天；'
             . '扫描到 ' . count($rows) . ' 人，发出 ' . $sent . ' 条，跳过 ' . $dup . ' 条（7天内已提醒）';
    $pdo->prepare("INSERT INTO operation_log(admin_id,operate_type,content,created_at) VALUES(NULL,?,?,?)")
        ->execute(['预警定时任务', $content, $stamp]);
}

echo '[' . $stamp . '] 预警扫描完成' . ($dryRun ? '（试运行，未写库）' : '') . "\n";
echo '  阈值：流失 ' . $lostDays . ' 天 / 课时 ≤ ' . $lowTh . ' / 未开课 ' . $idleDays . " 天\n";
echo '  命中 ' . count($rows) . ' 人，已发送 ' . $sent . ' 条，重复跳过 ' . $dup . ' 条' . ($fail ? '，失败 ' . $fail . ' 条' : '') . "\n";
exit(0);
