<?php
// 邮件通知 - 保存/测试处理（配合 admin/mail.php）
// act: save（发信配置）| test（测试邮件）| notify_save（业务通知开关）| log_clear（清空日志）
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_secure.php';

if (function_exists('dbm_totp_on') && dbm_totp_on()) {
    dbm_guard_require(false, site_url('admin/mail.php'));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/mail.php'));
    exit;
}
csrf_check();

$act = (string)($_POST['act'] ?? '');
$back = function (string $tab, string $msg, string $t = 'ok') {
    return site_url('admin/mail.php?tab=' . $tab . '&msg=' . urlencode($msg) . '&t=' . $t);
};

// ---------------- 保存发信配置 ----------------
if ($act === 'save') {
    $old  = mail_config();
    $pass = (string)($_POST['pass'] ?? '');
    // 留空表示「不修改」：页面不回显密码，避免每次保存都要重填
    if ($pass === '') $pass = (string)($old['pass'] ?? '');

    $apiKey = trim((string)($_POST['api_key'] ?? ''));
    if ($apiKey === '') $apiKey = (string)($old['api_key'] ?? '');

    $apiUrl = trim((string)($_POST['api_url'] ?? ''));
    if ($apiUrl === '') $apiUrl = MAIL_API_DEFAULT_URL;
    if (!preg_match('#^https?://#i', $apiUrl)) $apiUrl = MAIL_API_DEFAULT_URL;   // 只收 http(s)，防误填

    $secure = strtolower((string)($_POST['secure'] ?? 'ssl'));
    if (!in_array($secure, ['ssl', 'tls', 'none'], true)) $secure = 'ssl';

    $cfg = [
        'enabled'      => empty($_POST['enabled']) ? 0 : 1,
        'to'           => trim((string)($_POST['to'] ?? '')),
        'from'         => trim((string)($_POST['from'] ?? '')),
        'from_name'    => trim((string)($_POST['from_name'] ?? '')),
        'api_on'       => empty($_POST['api_on']) ? 0 : 1,
        'api_url'      => $apiUrl,
        'api_key'      => $apiKey,
        'api_timeout'  => max(3, min(30, (int)($_POST['api_timeout'] ?? 10))),
        'api_verify'   => empty($_POST['api_verify']) ? 0 : 1,
        'host'         => trim((string)($_POST['host'] ?? '')),
        'port'         => max(1, min(65535, (int)($_POST['port'] ?? 465))),
        'secure'       => $secure,
        'user'         => trim((string)($_POST['user'] ?? '')),
        'pass'         => $pass,
        'smtp_timeout' => max(5, min(30, (int)($_POST['smtp_timeout'] ?? 12))),
    ];
    mail_config_save($cfg);
    log_operation('邮件通知-通道', '发信配置已更新：API ' . ($cfg['api_on'] ? '启用' : '关闭')
        . '（' . $cfg['api_url'] . '），本地 SMTP ' . ($cfg['host'] !== '' ? $cfg['host'] . ':' . $cfg['port'] : '未填写')
        . '，总开关 ' . ($cfg['enabled'] ? '已启用' : '未启用'));
    header('Location: ' . $back('channel', '发信配置已保存'));
    exit;
}

// ---------------- 发送测试邮件 ----------------
if ($act === 'test') {
    [$ok, $msgText] = dbm_mail_test();
    header('Location: ' . $back('channel', $msgText, $ok ? 'ok' : 'err'));
    exit;
}

// ---------------- 业务通知开关 ----------------
if ($act === 'notify_save') {
    $on = !empty($_POST['notify_on']);
    mail_notify_save($on);
    log_operation('邮件通知-业务通知', '业务通知邮件已' . ($on ? '开启' : '关闭'));
    header('Location: ' . $back('notify', '通知邮件设置已保存：' . ($on ? '开启' : '关闭')));
    exit;
}

// ---------------- 清空发信日志 ----------------
if ($act === 'log_clear') {
    $n = mail_log_clear();
    log_operation('邮件通知-日志', '清空发信日志，共删除 ' . $n . ' 条');
    header('Location: ' . $back('logs', '发信日志已清空（原有 ' . $n . ' 条）'));
    exit;
}

header('Location: ' . site_url('admin/mail.php'));
exit;