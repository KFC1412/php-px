<?php
// ============================================================
// 数据库管理 - 「安全设置」写操作处理端
// 动作：totp_on / totp_off / totp_backup / trust_revoke / mail_save / mail_test / alert_save
// 规则：POST + CSRF；一律要求当前已通过二次验证；
//       涉及第二因子配置变更的动作额外要求 5 分钟内真实验证过（敏感窗口）。
// ============================================================
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_lib.php';
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_secure.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . dbm_guard_verify_url());
    exit;
}
csrf_check();

$act  = (string)($_POST['act'] ?? '');
$pwd  = (string)($_POST['password'] ?? '');
$back = site_url('admin/db_admin.php?act=security');

function dbms_go(string $url, string $msg, string $type = 'ok'): void {
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    header('Location: ' . $url . $sep . 'msg=' . urlencode($msg) . '&t=' . urlencode($type));
    exit;
}

// ==================== 启用动态口令（TOTP） ====================
if ($act === 'totp_on') {
    // 变更第二因子属于敏感操作：要求 5 分钟内真实验证过（信任设备不满足）
    dbm_guard_require(true, $back);

    $secret = strtoupper(trim((string)($_POST['secret'] ?? '')));
    $code   = (string)($_POST['code'] ?? '');

    if (!dbm_guard_password_check($pwd)) {
        log_operation('数据库管理-安全', '启用动态口令失败：登录密码校验不通过');
        dbms_go($back, '启用失败：管理员登录密码不正确', 'err');
    }
    if (!preg_match('/^[A-Z2-7]{16,64}$/', $secret)) {
        dbms_go($back, '启用失败：密钥格式不正确，请重新生成', 'err');
    }
    // 必须用即将绑定的密钥验证一次，避免绑错导致自己被锁在外
    if (!dbm_totp_verify($secret, $code)) {
        log_operation('数据库管理-安全', '启用动态口令失败：验证器口令校验不通过');
        dbms_go($back, '启用失败：验证器显示的口令不正确，请确认手机时间准确后重试', 'err');
    }

    dbm_setting_set(DBM_TOTP_KEY, $secret, '数据库管理动态口令（TOTP）密钥，Base32');
    $codes = dbm_totp_backup_gen();
    log_operation('数据库管理-安全', '已启用动态口令（TOTP），并生成 8 个备用恢复码');

    // 一次性把恢复码显示在页面上
    $_SESSION['dbm_new_backup_codes'] = $codes;
    dbms_go($back, '动态口令已启用。请立即抄下页面上的备用恢复码（只显示这一次）。');
}

// ==================== 关闭动态口令 ====================
if ($act === 'totp_off') {
    dbm_guard_require(true, $back);
    if (!dbm_totp_on()) {
        dbms_go($back, '当前未启用动态口令', 'warn');
    }
    if (!dbm_guard_password_check($pwd)) {
        log_operation('数据库管理-安全', '关闭动态口令失败：登录密码校验不通过');
        dbms_go($back, '关闭失败：管理员登录密码不正确', 'err');
    }
    dbm_totp_clear();
    // 信任设备是基于「已启用的第二因子」发放的，因子变更后一并吊销更安全
    $n = dbm_trust_revoke_all();
    log_operation('数据库管理-安全', '已关闭动态口令，并吊销 ' . $n . ' 个信任设备令牌');

    $msg = '动态口令已关闭。';
    $msg .= dbm_guard_has_code()
        ? '后续验证将使用 6 位静态安全码。'
        : '当前没有静态安全码，下次进入将回到「首次设置安全码」流程。';
    dbms_go($back, $msg, 'warn');
}

// ==================== 重新生成备用恢复码 ====================
if ($act === 'totp_backup') {
    dbm_guard_require(true, $back);
    if (!dbm_totp_on()) {
        dbms_go($back, '请先启用动态口令', 'warn');
    }
    if (!dbm_guard_password_check($pwd)) {
        log_operation('数据库管理-安全', '重新生成备用恢复码失败：登录密码校验不通过');
        dbms_go($back, '生成失败：管理员登录密码不正确', 'err');
    }
    $codes = dbm_totp_backup_gen();
    log_operation('数据库管理-安全', '已重新生成 8 个备用恢复码（旧的全部作废）');
    $_SESSION['dbm_new_backup_codes'] = $codes;
    dbms_go($back, '已重新生成备用恢复码，旧的立即作废。请抄下新的一组（只显示这一次）。');
}

// ==================== 吊销全部信任设备 ====================
if ($act === 'trust_revoke') {
    if (!dbm_guard_ok()) {
        header('Location: ' . dbm_guard_verify_url('timeout'));
        exit;
    }
    $n = dbm_trust_revoke_all();
    log_operation('数据库管理-安全', '吊销全部信任设备，共 ' . $n . ' 条令牌');
    dbms_go($back, '已吊销全部信任设备（共 ' . $n . ' 条），所有设备下次访问都需重新验证。');
}

// ==================== 保存告警开关 ====================
if ($act === 'alert_save') {
    if (!dbm_guard_ok()) {
        header('Location: ' . dbm_guard_verify_url('timeout'));
        exit;
    }
    $threshold = max(1, min(5, (int)($_POST['threshold'] ?? 3)));
    $interval  = max(60, min(86400, (int)($_POST['interval'] ?? 1800)));
    dbm_alert_save([
        'on'        => empty($_POST['alert_on']) ? 0 : 1,
        'threshold' => $threshold,
        'interval'  => $interval,
    ]);
    log_operation('数据库管理-安全', '告警设置已更新：' . (empty($_POST['alert_on']) ? '关闭' : '开启')
        . '，连续失败达 ' . $threshold . ' 次告警，同类事件限流 ' . (int)($interval / 60) . ' 分钟');
    dbms_go($back, '告警设置已保存');
}

// ==================== 保存 SMTP 配置 ====================
if ($act === 'mail_save') {
    if (!dbm_guard_ok()) {
        header('Location: ' . dbm_guard_verify_url('timeout'));
        exit;
    }
    $old = dbm_mail_config();
    $pass = (string)($_POST['pass'] ?? '');
    // 密码留空表示「不修改」，避免每次保存都要重填授权码
    if ($pass === '') $pass = (string)$old['pass'];

    $secure = strtolower((string)($_POST['secure'] ?? 'ssl'));
    if (!in_array($secure, ['ssl', 'tls', 'none'], true)) $secure = 'ssl';

    $cfg = [
        'enabled' => empty($_POST['enabled']) ? 0 : 1,
        'host'    => trim((string)($_POST['host'] ?? '')),
        'port'    => max(1, min(65535, (int)($_POST['port'] ?? 465))),
        'secure'  => $secure,
        'user'    => trim((string)($_POST['user'] ?? '')),
        'pass'    => $pass,
        'from'    => trim((string)($_POST['from'] ?? '')),
        'to'      => trim((string)($_POST['to'] ?? '')),
    ];
    dbm_mail_save($cfg);
    log_operation('数据库管理-安全', 'SMTP 告警邮件配置已更新：' . ($cfg['host'] !== '' ? $cfg['host'] . ':' . $cfg['port'] : '（未填写服务器）')
        . '，状态 ' . ($cfg['enabled'] ? '已启用' : '未启用'));
    dbms_go($back . '#mail', 'SMTP 配置已保存');
}

// ==================== 发送测试邮件 ====================
if ($act === 'mail_test') {
    if (!dbm_guard_ok()) {
        header('Location: ' . dbm_guard_verify_url('timeout'));
        exit;
    }
    [$ok, $err] = dbm_mail_test();
    log_operation('数据库管理-安全', '发送测试告警邮件：' . ($ok ? '成功' : '失败 - ' . $err));
    dbms_go($back . '#mail', $ok
        ? '测试邮件已发出，请检查收件箱（含垃圾邮件箱）。'
        : '发送失败：' . $err, $ok ? 'ok' : 'err');
}

dbms_go($back, '未识别的操作', 'err');
