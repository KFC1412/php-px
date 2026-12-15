<?php
// 调试工具 - 单表完全重置处理（服务端强制校验）
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/debug_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/db_admin.php?act=reset'));
    exit;
}

// 支持从「数据库管理 → 单表重置」或独立调试工具页发起，完成后跳回来源页
$backTo   = v_post('back', '');
$base     = ($backTo === 'db_admin')
    ? site_url('admin/db_admin.php?act=reset')
    : site_url('admin/debug_tools.php');
$baseJoin = (strpos($base, '?') !== false) ? '&' : '?';

// 🔒 单表完全重置是最高危的数据操作：必须在 5 分钟敏感窗口内重新 2FA 验证过。
// 这样即使普通 2FA 凭证仍在有效期内，重置也要求"刚刚验证过"，且验证过期后无法执行。
dbm_guard_require(true, $base);

csrf_check();

// 服务端强制：调试模式未开启时拒绝（不依赖前端是否显示按钮）
if (!debug_mode_enabled()) {
    header('Location: ' . site_url('admin/system_mode.php?msg=err'));
    exit;
}

$table  = v_post('table');
$confirm = v_post('confirm_table');

// 二次确认：输入的表名必须与目标完全一致
if ($table === '' || $confirm !== $table) {
    header('Location: ' . $base . $baseJoin . 'msg=confirm_err');
    exit;
}

// 白名单校验（服务端强制）
if (!debug_is_resettable($table)) {
    log_operation('数据表重置被拒', '尝试重置非白名单表：' . $table);
    header('Location: ' . $base . $baseJoin . 'msg=reset_err');
    exit;
}

$pdo = db();
$label = debug_reset_whitelist()[$table] ?? $table;
$r = debug_reset_table($pdo, $table, $label);

if ($r['ok']) {
    $extra = !empty($r['orphan_tables']) ? '；残留引用表：' . implode(',', $r['orphan_tables']) : '';
    log_operation('数据表完全重置', '表=' . $table . '（' . $label . '）清空 ' . $r['deleted'] . ' 行，自增ID归零' . $extra);
    header('Location: ' . $base . $baseJoin . 'msg=reset_ok&done=' . urlencode($table));
} else {
    log_operation('数据表重置失败', '表=' . $table . ' 原因=' . $r['msg']);
    header('Location: ' . $base . $baseJoin . 'msg=reset_err');
}
exit;
