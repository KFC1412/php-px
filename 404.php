<?php
// 全站 404 页（由根 .htaccess 的 ErrorDocument 404 指向）
// 注意：
//   1) 本页必须自己发 404 状态码，不能 200 —— 否则搜索引擎会把大量无效地址当正常页收录；
//   2) 解析只用前台可用的最小依赖（config/auth/error），数据库异常时也要能正常显示；
//   3) 不回显用户输入的原始 URL（避免把脚本片段原样输出成 XSS），统一给固定文案。
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/error.php';

// 记录一下来源，便于查死链（只记路径，且截断，防止日志被超长 URL 刷爆）
$uri = (string)($_SERVER['REQUEST_URI'] ?? '');
if ($uri !== '') {
    @error_log('[404] ' . substr(str_replace(["\r", "\n"], '', $uri), 0, 300));
}

err_page(404, '页面不存在或已下线', '你访问的地址可能已经变更、被删除，或链接输入有误。可以从下面的入口重新进入。', [
    'back' => site_url('index.php'),
]);