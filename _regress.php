<?php
/**
 * 关键路径回归（P0 完整性基线）—— 纯静态断言，不加载 config.php、不碰生产数据
 * 用法：php _regress.php  或  /_regress.php?key=...
 *
 * 覆盖：入口文件 / 安全机制源码结构 / 会话隔离 / 状态机函数存在性
 * 设计：只做静态检查，避免任何运行期副作用（沙箱友好、部署环境通用）
 */
date_default_timezone_set('Asia/Shanghai');
$IS_CLI = (PHP_SAPI === 'cli');
$KEY = 'REGRESS_20261215';
if (!$IS_CLI) {
    if (($_GET['key'] ?? '') !== $KEY) { http_response_code(403); exit('403'); }
    header('Content-Type: text/plain; charset=utf-8');
}
$root = __DIR__;
$p = 0; $f = 0;
$out = function ($s) use ($IS_CLI) { echo $s . ($IS_CLI ? "\n" : '<br>'); };
$ok = function ($n, $d = '') use (&$p, $out) { $p++; $out("[OK]   $n" . ($d ? " — $d" : '')); };
$bad = function ($n, $d = '') use (&$f, $out) { $f++; $out("[FAIL] $n" . ($d ? " — $d" : '')); };
$wrn = function ($n, $d = '') use ($out) { $out("[WARN] $n" . ($d ? " — $d" : '')); };
$src = function (string $rel) use ($root) {
    $s = @file_get_contents($root . '/' . $rel);
    return $s === false ? '' : $s;
};

$out('=== 关键路径回归（静态检查）' . date('Y-m-d H:i:s') . ' ===');

// ---------- 1. 入口文件 ----------
$out('');
$out('--- 1. 入口文件 ---');
$entries = ['index.php','coach.php','course.php','court.php','news.php','message.php','contact.php',
            'trial_book.php','privacy.php','terms.php','refund.php','api.php',
            'admin/index.php','admin/login.php','coach/index.php','student/index.php','parent/index.php'];
$badFiles = [];
foreach ($entries as $e) {
    $code = $src($e);
    if ($code === '') { $badFiles[] = "$e(缺失/0字节)"; continue; }
    try { token_get_all($code, TOKEN_PARSE); }
    catch (ParseError $e2) { $badFiles[] = "$e(语法错)"; }
}
$badFiles ? $bad('入口文件完整', implode(', ', $badFiles)) : $ok('入口文件完整', count($entries) . ' 个');

// ---------- 2. 安全机制（源码静态断言） ----------
$out('');
$out('--- 2. 安全机制 ---');
$auth = $src('auth.php');
$cfg  = $src('config.php');
$val  = $src('lib/validator.php');

// 登录锁定四函数
foreach (['login_guard_check','login_guard_fail','login_guard_clear','require_admin_login','require_coach_login'] as $fn) {
    strpos($auth, "function $fn(") !== false ? $ok("auth.php 定义 $fn") : $bad("auth.php 缺 $fn");
}
// 密码哈希：各端 login_do.php 里用 password_verify，注册/改密用 password_hash
$loginPages = ['admin/login_do.php','coach_login_do.php','student_login_do.php','parent_login_do.php'];
$verifyFound = false; $hashFound = false;
foreach ($loginPages as $lp) {
    $ls = $src($lp);
    if (strpos($ls, 'password_verify') !== false) $verifyFound = true;
    if (strpos($ls, 'password_hash') !== false) $hashFound = true;
}
$verifyFound ? $ok('登录使用 password_verify') : $bad('password_verify 未找到');
$hashFound ? $ok('密码写入使用 password_hash') : $wrn('本批页面未见 password_hash（可能在其它改密流程）');
// CSRF
strpos($cfg, 'function csrf_field') !== false ? $ok('csrf_field() 存在') : $bad('csrf_field() 不存在');
strpos($cfg, 'function csrf_check') !== false ? $ok('csrf_check() 存在') : $bad('csrf_check() 不存在');
// 会话隔离：三端 cookie 名
foreach (['PXADMIN','PXCOACH','PXSTU','PXPARENT'] as $cookie) {
    strpos($cfg, $cookie) !== false ? $ok("会话隔离 cookie $cookie") : $bad("会话隔离缺 $cookie");
}
// 校验函数
foreach (['v_name','v_len','v_phone','v_date'] as $fn) {
    strpos($val, "function $fn(") !== false ? $ok("validator 提供 $fn") : $bad("validator 缺 $fn");
}

// ---------- 3. 状态机函数存在性 ----------
$out('');
$out('--- 3. 状态机 ---');
$maint = $src('lib/maintenance.php');
foreach (['maintenance_status','maintenance_countdown','maintenance_enabled','maintenance_guard','maintenance_banner_register'] as $fn) {
    strpos($maint, "function $fn(") !== false ? $ok("maintenance 定义 $fn") : $bad("maintenance 缺 $fn");
}
$guard = $src('admin/db_admin_guard.php');
foreach (['dbm_guard_state','dbm_guard_require','dbm_guard_ttl'] as $fn) {
    strpos($guard, "function $fn(") !== false ? $ok("2FA 守卫定义 $fn") : $bad("2FA 守卫缺 $fn");
}

// ---------- 4. 关键配置声明 ----------
$out('');
$out('--- 4. 关键配置 ---');
strpos($cfg, "define('FORCE_HTTPS'") !== false ? $ok('FORCE_HTTPS 有默认值') : $bad('FORCE_HTTPS 未定义');
strpos($cfg, "define('SCHEMA_VER'") !== false ? $ok('SCHEMA_VER 已声明') : $bad('SCHEMA_VER 未声明');

$out('');
$out("=== 结果: $p 通过 / $f 失败 ===");
exit($f > 0 ? 1 : 0);
