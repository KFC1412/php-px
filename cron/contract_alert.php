<?php
/**
 * 合同到期 / 课时不足 / 待签署提醒（2026-12-10 新增）
 * ============================================================================
 *  每天跑一次：扫描全部合同，把需要处理的事项写入学员站内通知（家长登录学员端即可看到）。
 *  判定口径全部来自 lib/contract.php::contract_alert_scan()，后台仪表盘用的是同一份，
 *  避免「仪表盘说有 3 条、通知却发 5 条」这种两套标准。
 *
 *  去重：同一学员 + 同一类型，当天只发一次（查 notice_user 当天标题前缀即可），
 *  所以哪怕这个脚本一小时跑一次也不会轰炸家长。
 *
 *  用法：
 *    0 8 * * * /usr/bin/php /站点路径/cron/contract_alert.php
 *    php cron/contract_alert.php            # 手动跑一次
 *    php cron/contract_alert.php --dry      # 只看会发什么，不写库
 */

// 根 cron.php 已定义过则跳过，避免「Constant already defined」警告/输出污染
if (!defined('SYNC_AUTOPUSH_OFF')) define('SYNC_AUTOPUSH_OFF', 1);

// 仅限 CLI；根目录 cron.php（外部定时任务触发器，带密钥校验）可携带 CRON_HTTP_TRIGGERED 豁免
if (PHP_SAPI !== 'cli' && !defined('CRON_HTTP_TRIGGERED')) {
    http_response_code(403);
    exit("本脚本仅限命令行执行\n");
}

// require_once：本脚本也可能被根目录 cron.php（HTTP 触发器）include，
// 那时 config.php 已加载过，裸 require 会二次执行导致函数重复声明（500）
require_once __DIR__ . '/../config.php';
// notice_to_student 定义在 auth.php：不加载则有提醒项时直接 Fatal（undefined function）
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/contract.php';

$pdo  = db();
$dry  = in_array('--dry', $argv ?? [], true);
$list = contract_alert_scan($pdo, 30, 3, 2);

$todayStart = date('Y-m-d 00:00:00');
$sent = 0;
$skip = 0;
$log  = [];

foreach ($list as $a) {
    // 同一学员同类型当天已发过就跳过
    $title = '合同' . $a['type'] . '提醒';
    $st = $pdo->prepare("SELECT COUNT(*) FROM notice_user WHERE student_id=? AND title=? AND created_at>=?");
    $st->execute([$a['student_id'], $title, $todayStart]);
    if ((int)$st->fetchColumn() > 0) { $skip++; continue; }

    $body = $a['text'] . '（合同 ' . $a['no'] . '）';
    if ($a['type'] === '待签署') {
        $body .= '。签署链接可在合同详情页扫码或复制。';
    } elseif ($a['type'] === '课时不足') {
        $body .= '。请及时续费，以免影响正常上课。';
    } else {
        $body .= '。如需续签请联系机构前台。';
    }

    if ($dry) {
        $log[] = '[dry] ' . $a['type'] . ' → ' . $a['stu_name'] . '：' . $body;
        $sent++;
        continue;
    }
    if (function_exists('notice_to_student')) {
        notice_to_student((int)$a['student_id'], $title, $body . '', true);
        $sent++;
    } else {
        $pdo->prepare("INSERT INTO notice_user(student_id,title,content,is_read,created_at) VALUES(?,?,?,0,?)")
            ->execute([$a['student_id'], $title, $body, date('Y-m-d H:i:s')]);
        $sent++;
    }
    $log[] = $a['type'] . ' → ' . $a['stu_name'] . '：' . $body;
}

$line = '[' . date('Y-m-d H:i:s') . '] 扫描 ' . count($list) . ' 项，发送 ' . $sent . ' 条，跳过 ' . $skip . ' 条（当天已发）';
echo $line . "\n";
foreach ($log as $l) echo $l . "\n";
@file_put_contents(__DIR__ . '/../logs/contract_alert.log', $line . "\n" . implode("\n", $log) . "\n", FILE_APPEND);
exit(0);