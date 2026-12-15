<?php
/**
 * 库结构升级 / 维护脚本（命令行专用）
 * ============================================================================
 * 原来这件事是「每个请求都做」：db() 里每次跑 8~9 条 sqlite_master / PRAGMA 体检，
 * 缺表就在请求里跑整套建表 DDL。现改为：请求只比对 user_version，升级在这里做。
 *
 * 用法（部署新版本后执行一次）：
 *     php db/upgrade.php
 *
 * 做的事：
 *   ① 按 lib/schema.php 的 DDL 补齐缺表 / 缺列 / 缺索引 / 缺触发器
 *   ② 把 PRAGMA user_version 写成 config.php 里的 SCHEMA_VER
 *   ③ ANALYZE 刷新统计信息（让优化器选对索引）
 *   ④ 打印表/索引/触发器数量与完整性检查结果，便于确认升级成功
 *
 * 注意：本脚本会写库，但只做「补结构」，不删任何数据、不改任何业务数据。
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("本脚本只允许命令行执行\n");
}

require __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/schema.php';

$pdo = db();

echo "== 升级前 ==\n";
$ver = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
printf("user_version=%d  目标 SCHEMA_VER=%d\n", $ver, SCHEMA_VER);

// ① 补结构
ensure_schema($pdo);

// ② 写版本号
$pdo->exec('PRAGMA user_version = ' . SCHEMA_VER);

// ③ ANALYZE
$pdo->exec('ANALYZE');

// ④ 结果
echo "\n== 升级后 ==\n";
printf("user_version=%d\n", (int)$pdo->query('PRAGMA user_version')->fetchColumn());
foreach (['table', 'index', 'trigger'] as $t) {
    printf("%-8s %d\n", $t, (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='$t'")->fetchColumn());
}
printf("integrity_check=%s\n", $pdo->query('PRAGMA integrity_check')->fetchColumn());
$fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
printf("foreign_key_violations=%d\n", count($fk));
printf("db_size=%s KB\n", number_format(filesize(DB_FILE) / 1024, 1));
echo "\n完成。\n";