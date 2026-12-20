<?php
/**
 * 关键表存在性兜底（只读检测 + 缺失时按需自愈）
 * ---------------------------------------------------------------------------
 * 背景：db() 只在 user_version < SCHEMA_VER 时跑 ensure_schema。若线上库被
 * 手动改过版本号、或从旧库覆盖但版本号偏高，就会出现「版本号到位但表缺失」——
 * 页面查询抛 PDOException，display_errors 关闭时表现为整页白屏（无 Fatal 提示）。
 *
 * 本文件不校验数据库文件是否完整，只校验「页面上会直接查询的关键表」是否存在。
 * 缺失时调用 ensure_schema() 幂等补建（它内部全是 IF NOT EXISTS / addCol），
 * 并顺带把 user_version 追平，避免下次再触发。
 *
 * 用法：在依赖这些表的页面顶部（require header 之后、查询之前）调用：
 *     require_once __DIR__ . '/../lib/table_guard.php';
 *     table_guard_ensure(['class_group', 'class_member']);
 * 返回 true=表齐全；false=自愈后仍缺失（页面应显示友好提示而非继续查询）。
 */
function table_guard_ensure(array $tables): bool {
    if (!$tables) return true;
    $pdo = db();
    $missing = [];
    $check = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?");
    foreach ($tables as $t) {
        $check->execute([$t]);
        if ((int)$check->fetchColumn() < 1) $missing[] = $t;
    }
    if (!$missing) return true;

    // 缺表：按需自愈。多进程并发时 IF NOT EXISTS + busy_timeout 已足够，
    // 这里不再额外加锁，避免引入新的锁竞争（见 config.php 的 db() 注释）。
    try {
        require_once __DIR__ . '/schema.php';
        ensure_schema($pdo);
        $pdo->exec('PRAGMA user_version = ' . (int)(defined('SCHEMA_VER') ? SCHEMA_VER : 0));
    } catch (Throwable $e) {
        error_log('[table_guard] 自愈失败（缺表 ' . implode(',', $missing) . '）：' . $e->getMessage());
        return false;
    }
    foreach ($tables as $t) {
        $check->execute([$t]);
        if ((int)$check->fetchColumn() < 1) return false;
    }
    return true;
}
