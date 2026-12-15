<?php
/**
 * 数据库维护脚本（2026-12-10 新增）
 * ============================================================================
 *  干三件事：
 *    ① ANALYZE —— 让 SQLite 查询计划器拿到最新统计信息（索引该不该用、用哪个）
 *    ② VACUUM  —— 回收删除数据留下的空洞（只在加了 --vacuum 时做，会短时锁库）
 *    ③ 备份轮转 —— 用 VACUUM INTO 生成一致性快照，只保留最近 N 份 + 每月 1 份
 *
 *  为什么要定期 ANALYZE：SQLite 的统计表不会自己更新。学员/流水涨到几千条后，
 *  如果不 ANALYZE，优化器可能还在按"表很小"的旧统计走全表扫描，索引白建。
 *
 *  用法（Linux 每天 03:10；Windows 用计划任务）：
 *    *\/10 3 * * * /usr/bin/php /站点路径/cron/maintain.php >> /站点路径/logs/maintain.log 2>&1
 *    php cron/maintain.php            # ANALYZE + 备份 + 轮转
 *    php cron/maintain.php --vacuum   # 额外做一次 VACUUM（建议每周一次）
 *
 *  备份放在 db/backup/，文件名 db_YYYYmmdd_His.db；轮转规则见 backup_rotate()。
 *  退出码：0=成功 1=有失败项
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

$pdo = db();
$vacuum = in_array('--vacuum', $argv ?? [], true);
$keepDaily = 14;   // 最近 14 份
$keepMonthly = 6; // 每月 1 份，保留 6 个月
$out = [];

try {
    // ① 统计信息：整库 ANALYZE（表不多，几十毫秒级）
    $pdo->exec('ANALYZE');
    $out[] = 'ANALYZE 完成';
} catch (Throwable $e) {
    $out[] = 'ANALYZE 失败：' . $e->getMessage();
}

if ($vacuum) {
    try {
        $pdo->exec('VACUUM');
        $out[] = 'VACUUM 完成';
    } catch (Throwable $e) {
        $out[] = 'VACUUM 失败：' . $e->getMessage();
    }
}

// ③ 备份：VACUUM INTO 生成的是"一致性快照"，比直接 copy 数据库文件安全
//    （WAL 模式下直接复制可能拿到半截事务）
$dir = __DIR__ . '/../db/backup';
if (!is_dir($dir)) @mkdir($dir, 0755, true);

$file = $dir . '/db_' . date('Ymd_His') . '.db';
$okBackup = false;
try {
    $pdo->exec("VACUUM INTO " . $pdo->quote($file));
    $okBackup = is_file($file) && filesize($file) > 0;
    $out[] = '备份' . ($okBackup ? '成功：' : '失败：') . basename($file) . ($okBackup ? '（' . round(filesize($file) / 1024) . ' KB）' : '');
} catch (Throwable $e) {
    // 老版本 SQLite 不支持 VACUUM INTO → 退回整文件复制（WAL 已 checkpoint 也基本可用）
    try {
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $src = defined('DB_FILE') ? DB_FILE : (__DIR__ . '/../db/badminton.db');
        if (@copy($src, $file)) {
            $okBackup = true;
            $out[] = '备份成功（复制模式）：' . basename($file);
        } else {
            $out[] = '备份失败：' . $e->getMessage();
        }
    } catch (Throwable $e2) {
        $out[] = '备份失败：' . $e2->getMessage();
    }
}

// ④ 轮转：按时间倒序保留最近 $keepDaily 份；另外每月 1 号那份额外保留最多 $keepMonthly 份
$all = glob($dir . '/db_*.db') ?: [];
usort($all, function ($a, $b) { return filemtime($b) <=> filemtime($a); });
$keptDaily = 0;
$keptMonth = [];
$deleted = 0;
foreach ($all as $f) {
    $isFirstOfMonth = (substr(basename($f), 3, 8) !== '' && substr(basename($f), 11, 2) === '01');
    $keep = false;
    if ($keptDaily < $keepDaily) { $keep = true; $keptDaily++; }
    elseif ($isFirstOfMonth) {
        $mk = substr(basename($f), 3, 6);          // YYYYMM
        if (!isset($keptMonth[$mk]) && count($keptMonth) < $keepMonthly) { $keptMonth[$mk] = true; $keep = true; }
    }
    if (!$keep) { if (@unlink($f)) $deleted++; }
}
$out[] = '轮转：保留 ' . (count($all) - $deleted) . ' 份，清理 ' . $deleted . ' 份';

// ⑤ 日志（同时写文件与 stderr，便于 crontab 重定向）
$line = '[' . date('Y-m-d H:i:s') . '] ' . implode('；', $out);
echo $line . "\n";
@file_put_contents(__DIR__ . '/../logs/maintain.log', $line . "\n", FILE_APPEND);

$fail = (!$okBackup) || strpos(implode('|', $out), '失败') !== false;
exit($fail ? 1 : 0);