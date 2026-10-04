<?php
// ============================================================
// 数据库管理 - 二次验证「处理端」
// 动作：verify(验证) / setup(首次设置安全码) / recode(修改安全码) / ttl(调整有效期) / lock(锁定)
// 规则：全部 POST + CSRF 校验；失败累计 5 次锁定 15 分钟；每次动作写操作日志
// ============================================================
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_lib.php';
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_secure.php';

// 只接受 POST
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . dbm_guard_verify_url());
    exit;
}
csrf_check();

$act = (string)($_POST['act'] ?? '');
$pwd = (string)($_POST['password'] ?? '');
$code = trim((string)($_POST['code'] ?? ''));
$code2 = trim((string)($_POST['code2'] ?? ''));

// 回跳辅助：带提示信息
function dbmv_go(string $url, string $msg, string $type = 'ok'): void {
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    header('Location: ' . $url . $sep . 'msg=' . urlencode($msg) . '&t=' . urlencode($type));
    exit;
}
function dbmv_sec_url(): string { return site_url('admin/db_admin.php?act=security'); }

// ==================== 立即锁定：撤销验证凭证 ====================
if ($act === 'lock') {
    dbm_guard_revoke();
    // 同时取消本设备的信任：否则锁定后会被信任 cookie 立刻放行，表现为「锁了但没锁住」
    $rev = dbm_trust_revoke_current();
    log_operation('数据库管理-安全', '手动锁定：已退出二次验证状态' . ($rev > 0 ? '，并取消本设备的信任记录' : ''));
    dbmv_go(dbm_guard_verify_url(), $rev > 0
        ? '已锁定并取消本设备信任，需要重新验证后才能进入。'
        : '已锁定，需要重新验证后才能进入数据库管理。');
}

// ==================== 调整验证有效期 ====================
if ($act === 'ttl') {
    if (!dbm_guard_ok()) {
        header('Location: ' . dbm_guard_verify_url('timeout'));
        exit;
    }
    $ttl = (int)($_POST['ttl'] ?? 0);
    if (!array_key_exists($ttl, dbm_guard_ttl_options())) {
        dbmv_go(dbmv_sec_url(), '有效期参数不合法', 'err');
    }
    dbm_setting_set(DBM_TTL_KEY, (string)$ttl, '数据库管理二次验证有效期（秒）');
    log_operation('数据库管理-安全', '调整二次验证有效期为 ' . (int)($ttl / 60) . ' 分钟');
    dbmv_go(dbmv_sec_url(), '已验证通过的有效期已改为 ' . (int)($ttl / 60) . ' 分钟（对本次验证立即生效）');
}

// ==================== 修改安全码（需先通过验证） ====================
if ($act === 'recode') {
    if (!dbm_guard_ok()) {
        header('Location: ' . dbm_guard_verify_url('timeout'));
        exit;
    }
    if (!dbm_guard_password_check($pwd)) {
        log_operation('数据库管理-安全', '修改安全码失败：登录密码校验不通过');
        dbmv_go(dbmv_sec_url(), '修改失败：管理员登录密码不正确', 'err');
    }
    if (!dbm_guard_code_valid($code)) {
        dbmv_go(dbmv_sec_url(), '修改失败：安全码必须是 6 位数字', 'err');
    }
    if ($code !== $code2) {
        dbmv_go(dbmv_sec_url(), '修改失败：两次输入的安全码不一致', 'err');
    }
    if (dbm_guard_sec_check($code)) {
        dbmv_go(dbmv_sec_url(), '修改失败：新安全码不能与当前安全码相同', 'err');
    }
    dbm_guard_sec_save($code);
    log_operation('数据库管理-安全', '安全码已修改（新安全码哈希已更新，旧码立即失效）');
    dbmv_go(dbmv_sec_url(), '安全码已修改成功，下次验证请使用新安全码');
}

// ==================== 首次设置安全码 ====================
if ($act === 'setup') {
    if (dbm_guard_has_code()) {
        dbmv_go(dbm_guard_verify_url(), '安全码已存在，请直接验证（如需更换请先验证通过后在「安全设置」中修改）', 'warn');
    }
    $limit = dbm_guard_limit_check();
    if (!$limit['ok']) {
        dbmv_go(dbm_guard_verify_url(), $limit['msg'], 'err');
    }
    if (!dbm_guard_password_check($pwd)) {
        $n = dbm_guard_limit_fail();
        log_operation('数据库管理-安全', '首次设置安全码失败：登录密码不正确（累计失败 ' . $n . ' 次）');
        $left = max(0, 5 - $n);
        dbmv_go(dbm_guard_verify_url(), $left > 0
            ? '管理员登录密码不正确，还可尝试 ' . $left . ' 次'
            : '管理员登录密码连续错误 5 次，已锁定 15 分钟', 'err');
    }
    if (!dbm_guard_code_valid($code)) {
        dbmv_go(dbm_guard_verify_url(), '安全码必须是 6 位数字', 'err');
    }
    if ($code !== $code2) {
        dbmv_go(dbm_guard_verify_url(), '两次输入的安全码不一致，请重新输入', 'err');
    }
    dbm_guard_sec_save($code);
    dbm_guard_limit_clear();
    session_regenerate_id(true);
    dbm_guard_grant();
    log_operation('数据库管理-安全', '首次设置二次验证安全码成功，并已通过验证');
    dbmv_go(dbm_guard_take_back(), '安全码设置成功，已通过二次验证');
}

// ==================== 常规验证：登录密码 + 安全码 ====================
if ($act === 'verify') {
    $limit = dbm_guard_limit_check();
    if (!$limit['ok']) {
        dbmv_go(dbm_guard_verify_url(), $limit['msg'], 'err');
    }
    $useTotp = dbm_totp_on();
    if (!$useTotp && !dbm_guard_has_code()) {
        dbmv_go(dbm_guard_verify_url(), '尚未设置安全码，请先设置', 'warn');
    }

    $mode  = (string)($_POST['mode'] ?? 'code');
    $okPwd = dbm_guard_password_check($pwd);

    if ($mode === 'backup') {
        // 备用恢复码：一次性，命中即作废
        $okCode = dbm_totp_backup_check(trim((string)($_POST['backup'] ?? '')));
        $how    = '备用恢复码';
    } elseif ($useTotp) {
        $okCode = dbm_totp_verify(dbm_totp_secret(), $code);
        $how    = '动态口令';
    } else {
        $okCode = dbm_guard_sec_check($code);
        $how    = '安全码';
    }

    if (!$okPwd || !$okCode) {
        // 不区分是哪一项错，避免给攻击者提供额外信息
        $n = dbm_guard_limit_fail();
        log_operation('数据库管理-安全', '二次验证失败（方式：' . $how . '，累计失败 ' . $n . ' 次）');
        $left = max(0, 5 - $n);
        dbmv_go(dbm_guard_verify_url(), $left > 0
            ? '登录密码或' . $how . '不正确，还可尝试 ' . $left . ' 次'
            : '连续验证失败 5 次，已锁定 15 分钟', 'err');
    }

    dbm_guard_limit_clear();
    session_regenerate_id(true);
    dbm_guard_grant();

    // 「信任此设备」：下发令牌，7 天内本机免二次验证（敏感操作仍需临时验证）
    $trusted = false;
    if (!empty($_POST['trust'])) {
        $uid = (int)($_SESSION['admin_id'] ?? 0);
        if ($uid > 0) {
            dbm_trust_set_cookie(dbm_trust_issue($uid));
            $trusted = true;
        }
    }

    log_operation('数据库管理-安全', '二次验证通过（方式：' . $how . '，有效期 '
        . (int)(dbm_guard_ttl() / 60) . ' 分钟'
        . ($trusted ? '，并信任本设备 ' . DBM_TRUST_DAYS . ' 天' : '') . '）');
    dbmv_go(dbm_guard_take_back(), '二次验证通过' . ($trusted ? '，本设备已信任 ' . DBM_TRUST_DAYS . ' 天' : ''));
}

// 未识别的动作
dbmv_go(dbm_guard_verify_url(), '未识别的操作', 'err');
