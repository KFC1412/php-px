<?php
/**
 * 数据库维护脚本（2026-12-10 新增）
 * ============================================================================
 *  干这几件事：
 *    ① ANALYZE —— 让 SQLite 查询计划器拿到最新统计信息（索引该不该用、用哪个）
 *    ② VACUUM  —— 回收删除数据留下的空洞（只在加了 --vacuum 时做，会短时锁库）
 *    ③ 备份轮转 —— 用 VACUUM INTO 生成一致性快照，只保留最近 N 份 + 每月 1 份
 *    ④.5 日志归档 —— 只清「日志型」表（操作日志 180 天 / 同步日志 30 天），业务表绝不自动删
 *    ④.6 PHP 错误监控 —— 扫近 24 小时错误日志，超阈值 → 站内告警 + 邮件
 *
 *  为什么要定期 ANALYZE：SQLite 的统计表不会自己更新。学员/流水涨到几千条后，
 *  如果不 ANALYZE，优化器可能还在按"表很小"的旧统计走全表扫描，索引白建。
 *
 *  用法（Linux 每天 03:10；Windows 用计划任务）：
 *    *\/10 3 * * * /usr/bin/php /站点路径/cron/maintain.php >> /站点路径/logs/maintain.log 2>&1
 *    php cron/maintain.php            # ANALYZE + 备份 + 轮转 + 归档 + 错误监控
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

// 维护告警邮件：同类型 24 小时内只发一封，避免 cron 每天跑就每天轰炸收件箱。
// 收件人取「告警接收邮箱」（mail_config 的 to），没配置就安静跳过 —— 本地/未配信环境不报错。
// 节流时间戳存 web_setting（skey = {$type}_alert_mail_at），与站内告警分开存互不干扰。
// 返回：''=已发送或静默跳过；非空=失败原因（调用方并入输出，让退出码变 1）。
function maintain_alert_mail(string $type, string $subject, string $text): string {
    try {
        $atKey = $type . '_alert_mail_at';
        $pdo = db();
        // 读上次发送时间（直接查库：本函数运行期间 site_config 的请求缓存可能已过期）
        $st = $pdo->prepare("SELECT sval FROM web_setting WHERE skey=?");
        $st->execute([$atKey]);
        $last = (string)$st->fetchColumn();
        if ($last !== '' && (time() - (int)strtotime($last)) < 86400) return '';   // 24 小时内发过，跳过
        $cfg = mail_config();
        $to  = mail_default_to($cfg);
        if ($to === '') return '';                         // 没配收件人：静默跳过（不算失败）
        $r = mail_send($to, $subject, $text, '', null, 'alert');
        if (!empty($r['ok'])) {
            // 记发送时间：下一次同类型告警 24 小时内不再发
            $now = date('Y-m-d H:i:s');
            $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)
                           ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
                ->execute([$atKey, $now, 'cron/maintain.php 告警邮件节流时间戳', $now]);
            return '';
        }
        // 配置了收件人但发送失败：返回原因，会让退出码变 1（值得运维看一眼）
        return '告警邮件发送失败：' . ($r['error'] ?? $r['via'] ?? '未知原因');
    } catch (Throwable $e) {
        return '告警邮件异常：' . $e->getMessage();
    }
}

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

// 备份失败告警闭环：站内已有 backup_alert 机制之外，再补一封邮件（24h 节流，未配收件人则静默）
if (!$okBackup) {
    $mailErr = maintain_alert_mail('backup', '[羽毛球系统] 每日备份失败',
        date('Y-m-d H:i:s') . " 自动备份失败。\n\n输出：\n- " . implode("\n- ", $out) . "\n\n请尽快登录后台「数据库备份」页手动备份并检查磁盘空间。");
    if ($mailErr !== '') $out[] = $mailErr;
}

// ③.5 可恢复性校验：备份「有文件」不等于「能打开」。
//     半截事务、损坏页、WAL 未合并都会让文件存在却恢复不了，所以在轮转之前先验一遍最近这份。
$okVerify = null;
if ($okBackup && is_file($file)) {
    try {
        require_once __DIR__ . '/../lib/backup_verify.php';
        $v = backup_verify($pdo, $file);
        $okVerify = !empty($v['ok']);
        $out[] = '自动校验：' . ($v['msg'] ?? '') . ($okVerify ? '' : '（需人工核验）');
        if (!$okVerify) {
            // 异常详情单独落一份，便于事后定位是数据差异还是文件损坏
            $bad = [];
            foreach (($v['items'] ?? []) as $it) {
                if (empty($it['ok'])) $bad[] = $it['name'] . '(主库' . $it['main'] . '/备份' . $it['bak'] . ')';
            }
            @file_put_contents(__DIR__ . '/../logs/maintain.log',
                '[' . date('Y-m-d H:i:s') . '] 备份校验异常 ' . basename($file) . '：' . implode('，', array_slice($bad, 0, 20)) . "\n",
                FILE_APPEND);
            // 通知管理员：写一条站内告警（后台首页可见）+ 操作日志，再补一封邮件（24h 节流）
            try {
                $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES('backup_alert',?,?,?)
                               ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
                    ->execute([date('Y-m-d H:i:s') . ' 自动备份 ' . basename($file) . ' 校验异常：' . ($v['msg'] ?? ''),
                               '由 cron/maintain.php 写入，后台首页据此显示告警', date('Y-m-d H:i:s')]);
            } catch (Throwable $e3) {
                $out[] = '告警写入失败：' . $e3->getMessage();
            }
            $mailErr = maintain_alert_mail('backup', '[羽毛球系统] 备份可恢复性校验异常',
                date('Y-m-d H:i:s') . ' 自动备份 ' . basename($file) . ' 校验异常：' . ($v['msg'] ?? '')
                . "\n异常明细：" . implode('，', array_slice($bad, 0, 20)) . "\n请登录后台「数据库备份」页核验，必要时手动重新备份。");
            if ($mailErr !== '') $out[] = $mailErr;
        }
    } catch (Throwable $e) {
        $out[] = '校验中断：' . $e->getMessage();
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

// ④.5 日志归档：只清「日志型」表 —— operation_log 涨得最快（7 天 351 条，年增 2.5 万+），
//     sync_log 里 1337 条是同步通道不可用时期的失败历史。业务表（finance/lesson_log/
//     attendance/schedule 等）含资金与课时流水，**绝不自动删**。
//     截止时间用 PHP 按本机时区（Asia/Shanghai）算：SQLite datetime('now') 返回 UTC，
//     直接比较 created_at 会差 8 小时（跨天边界删多/删少）。
$archivePlan = [
    ['operation_log', 'created_at', 180, '操作日志'],
    ['sync_log',      'started_at', 30,  '同步日志'],
];
foreach ($archivePlan as $ap) {
    [$tbl, $col, $days, $label] = $ap;
    try {
        $cut = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        $st = $pdo->prepare("DELETE FROM `$tbl` WHERE `$col` < ?");
        $st->execute([$cut]);
        $n = (int)$st->rowCount();
        if ($n > 0) $out[] = "归档{$label}：删除 {$n} 条（保留 {$days} 天）";
    } catch (Throwable $e) {
        $out[] = "归档{$label}失败：" . $e->getMessage();
    }
}

// ④.6 PHP 错误监控：扫近 24 小时的错误日志（按天分文件，跨天要扫今天+昨天两份）。
//     阈值：Fatal ≥1 条、或 Warning/Deprecated 累计 ≥20 条 → 站内告警（后台首页）+ 邮件（24h 节流）。
//     本次运行若没有新告警，自动清空站内告警 —— 告警只反映「最近一次维护发现的问题」，自愈不悬挂。
$errCutoff = strtotime('-24 hours');
$errFiles = [
    __DIR__ . '/../logs/php_error_' . date('Y-m-d') . '.log',
    __DIR__ . '/../logs/php_error_' . date('Y-m-d', strtotime('-1 day')) . '.log',
];
$fatalCnt = 0; $warnCnt = 0; $errSamples = [];
foreach ($errFiles as $ef) {
    if (!is_file($ef)) continue;
    foreach (file($ef, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ln) {
        // 行格式：[18-Dec-2026 12:00:00 Asia/Shanghai] PHP Warning: ... —— 抓时间戳判断是否在 24h 内
        if (!preg_match('/\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2})/', $ln, $m)) continue;
        $ts = strtotime($m[1]);
        if ($ts === false || $ts < $errCutoff) continue;
        if (stripos($ln, 'Fatal error') !== false) {
            $fatalCnt++;
            if (count($errSamples) < 5) $errSamples[] = mb_substr($ln, 0, 300, 'UTF-8');
        } elseif (stripos($ln, 'Warning') !== false || stripos($ln, 'Deprecated') !== false || stripos($ln, 'Notice') !== false) {
            $warnCnt++;
            if (count($errSamples) < 5 && $fatalCnt === 0) $errSamples[] = mb_substr($ln, 0, 300, 'UTF-8');
        }
    }
}
$errAlert = ($fatalCnt > 0 || $warnCnt >= 20);
if ($errAlert) {
    $errText = "近 24 小时 PHP 错误：Fatal {$fatalCnt} 条，Warning/Notice {$warnCnt} 条。\n样本：\n- "
             . implode("\n- ", $errSamples);
    // 站内告警：写 maintain_alert，admin/index.php 读取显示；每次覆盖为最新一次
    try {
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES('maintain_alert',?,?,?)
                       ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
            ->execute([$now . " 近24h错误 Fatal={$fatalCnt} Warn={$warnCnt}（详见 logs/php_error_*.log）",
                       '由 cron/maintain.php 写入，后台首页据此显示告警', $now]);
    } catch (Throwable $e) {
        $out[] = '错误告警写入失败：' . $e->getMessage();
    }
    $mailErr = maintain_alert_mail('php_error', '[羽毛球系统] PHP 错误告警', $errText);
    if ($mailErr !== '') $out[] = $mailErr;
    $out[] = "错误监控：告警已发出（Fatal={$fatalCnt} Warn={$warnCnt}）";
} else {
    // 无新告警 → 清空站内告警（有告警时保留，等下次运行复查）
    try {
        $pdo->exec("UPDATE web_setting SET sval='' WHERE skey='maintain_alert'");
    } catch (Throwable $e) { /* 表结构异常时静默：不影响维护主流程 */ }
}

// ⑤ 日志（同时写文件与 stderr，便于 crontab 重定向）
$line = '[' . date('Y-m-d H:i:s') . '] ' . implode('；', $out);
echo $line . "\n";
@file_put_contents(__DIR__ . '/../logs/maintain.log', $line . "\n", FILE_APPEND);

$fail = (!$okBackup) || ($okVerify === false) || strpos(implode('|', $out), '失败') !== false;
exit($fail ? 1 : 0);