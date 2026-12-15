<?php
/**
 * 差异实时推送 —— 命令行兜底脚本
 * ============================================================================
 *
 * 什么时候需要它：
 *   「本地一改、云端几秒内可见」主要靠请求收尾的自动推送（config.php 里的
 *   sync_shutdown_hook → sync_autopush）。但如果站点访问量很小（比如夜里没人用后台），
 *   或者某些变更是在命令行/导入脚本里产生的，就没有「请求收尾」这一刻 —— 队列会一直等着。
 *   挂个定时任务把这个队列扫掉即可，两条路互为补充。
 *
 * 用法（在服务器上加一条 crontab，每 2 分钟跑一次）：
 *   *\/2 * * * * /usr/bin/php /home/你的站点路径/cron/sync_flush.php >> /home/你的站点路径/db/sync_flush.log 2>&1
 *
 * 手动执行：
 *   php cron/sync_flush.php           # 正常推送
 *   php cron/sync_flush.php --force   # 忽略单表删除条数上限
 *
 * 退出码：0=成功或无待推送  1=有失败项（便于监控告警）
 */

// 关掉 config.php 里注册的请求收尾钩子：本脚本自己控制节奏，别推两遍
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
require_once __DIR__ . '/../lib/sync.php';

/** 带时间戳的输出 */
$log = function (string $msg): void {
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL);
};

$cfg = sync_config();
if (empty($cfg['enabled'])) {
    $log('同步未启用（web_setting.sync_enabled = 0），退出。');
    exit(0);
}

// 上次进程被强杀可能留下抑制标记，它会让整张表再也不入队 —— 这里兜底清一次
sync_suppress_clear();

$n = sync_queue_count();
if ($n <= 0) {
    exit(0);            // 安静退出：定时任务每 2 分钟跑一次，没活干就别刷日志
}

$force = in_array('--force', $argv ?? [], true);
$log("开始推送 {$n} 条待推送变更" . ($force ? '（强制模式：忽略删除上限）' : '') . '…');

try {
    $r = sync_flush_queue(['force' => $force]);
} catch (Throwable $e) {
    $log('推送异常：' . $e->getMessage());
    exit(1);
}

$log(sprintf('完成：写入云端 %d 行（其中删除 %d 行）、跳过 %d 行、失败 %d 项，队列剩余 %d 条。',
    (int)$r['pushed'], (int)$r['deleted'], (int)$r['skipped'], count($r['errors']), (int)$r['queue_left']));

foreach ($r['errors'] as $e) {
    $log('  ✘ ' . $e);
}
if (!empty($r['need_force'])) {
    $log('  提示：本次触发删除保护，确认无误后请加 --force 重跑。');
}

exit(empty($r['errors']) ? 0 : 1);
