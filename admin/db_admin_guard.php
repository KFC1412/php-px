<?php
// ============================================================
// 数据库管理 - 二次验证守卫（Step-up 二次验证）
// 被 admin/db_admin.php、admin/db_admin_do.php、验证页共同引用
//
// 设计要点：
//   1. 第二因子 = 管理员登录密码（第一重）+ 独立安全码（6 位数字，首次进入时设置）；
//   2. 通过后授予「验证凭证」，有效期默认 20 分钟（web_setting.dbm_verify_ttl 可调）；
//   3. 关键操作（危险 SQL / 批量删除）额外要求 5 分钟内重新验证一次（敏感窗口）；
//   4. 凭证绑定【管理员ID + 浏览器UA】，换账号、换浏览器立即失效；
//   5. 验证失败 5 次锁定 15 分钟，计数落盘 db/dbm_guard_fail.json
//      —— 不放 session，避免攻击者用新会话清空计数绕过锁定；
//   6. 安全码只存 password_hash() 哈希，库表被读走也无法还原明文。
// ============================================================

// 配置键（存 web_setting 表）
define('DBM_SEC_CODE_KEY', 'dbm_sec_code');    // 安全码哈希
define('DBM_TTL_KEY',      'dbm_verify_ttl');  // 验证有效期（秒）
// 敏感操作重新验证窗口（秒）
define('DBM_SENSITIVE_WINDOW', 300);
// 允许选择的有效期档位（秒）
function dbm_guard_ttl_options(): array {
    return [300 => '5 分钟', 600 => '10 分钟', 900 => '15 分钟', 1200 => '20 分钟（默认）', 1800 => '30 分钟', 3600 => '60 分钟'];
}

// ============================================================
// web_setting 键值读写（独立实现，避免依赖 site_config 的静态缓存）
// ============================================================
function dbm_setting_get(string $key): string {
    try {
        $st = db()->prepare('SELECT sval FROM web_setting WHERE skey = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null) ? '' : (string)$v;
    } catch (Throwable $e) {
        return '';
    }
}

function dbm_setting_set(string $key, string $val, string $remark = ''): void {
    $pdo = db();
    $now = date('Y-m-d H:i:s');
    $st  = $pdo->prepare('UPDATE web_setting SET sval = ?, updated_at = ? WHERE skey = ?');
    $st->execute([$val, $now, $key]);
    if ($st->rowCount() > 0) return;
    // 不存在则插入（先查一次，避免依赖 UNIQUE 冲突异常）
    $chk = $pdo->prepare('SELECT COUNT(*) FROM web_setting WHERE skey = ?');
    $chk->execute([$key]);
    if ((int)$chk->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)')
            ->execute([$key, $val, $remark, $now]);
    }
}

// ============================================================
// 安全码：读取哈希 / 是否已设置 / 校验 / 写入
// ============================================================
function dbm_guard_sec_hash(): string {
    return dbm_setting_get(DBM_SEC_CODE_KEY);
}

function dbm_guard_has_code(): bool {
    return dbm_guard_sec_hash() !== '';
}

// 安全码格式：6 位数字
function dbm_guard_code_valid(string $code): bool {
    return (bool)preg_match('/^\d{6}$/', $code);
}

function dbm_guard_sec_check(string $code): bool {
    $hash = dbm_guard_sec_hash();
    if ($hash === '' || $code === '') return false;
    return password_verify($code, $hash);
}

function dbm_guard_sec_save(string $code): void {
    dbm_setting_set(DBM_SEC_CODE_KEY, password_hash($code, PASSWORD_DEFAULT),
        '数据库管理二次验证安全码（哈希存储，勿手工修改）');
}

// ============================================================
// 管理员登录密码校验（第一重因子）
// ============================================================
function dbm_guard_password_check(string $pwd): bool {
    start_session();
    $uid = (int)($_SESSION['admin_id'] ?? 0);
    if ($uid <= 0) return false;
    try {
        $st = db()->prepare('SELECT password FROM users WHERE id = ? AND status = 1');
        $st->execute([$uid]);
        $hash = $st->fetchColumn();
        return ($hash !== false && $hash !== null && password_verify($pwd, (string)$hash));
    } catch (Throwable $e) {
        return false;
    }
}

// ============================================================
// 验证凭证（session）
// ============================================================
function dbm_guard_ua(): string {
    return substr(sha1((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 16);
}

// 有效期（秒）：取配置，非法值回落 20 分钟
function dbm_guard_ttl(): int {
    static $ttl = null;
    if ($ttl === null) {
        $v = (int)dbm_setting_get(DBM_TTL_KEY);
        $ttl = array_key_exists($v, dbm_guard_ttl_options()) ? $v : 1200;
    }
    return $ttl;
}

// 授予验证通过凭证
function dbm_guard_grant(): void {
    start_session();
    $_SESSION['dbm_guard'] = [
        'uid' => (int)($_SESSION['admin_id'] ?? 0),
        'at'  => time(),
        'ua'  => dbm_guard_ua(),
    ];
}

/**
 * 强制关闭调试模式（二次验证失效时的安全联动）
 * 放在 guard 文件里，确保所有涉及二次验证的页面都能调用到。
 */
if (!function_exists('debug_mode_force_off')) {
    function debug_mode_force_off(string $reason = ''): void {
        try {
            $now = date('Y-m-d H:i:s');
            db()->prepare("UPDATE web_setting SET sval='0', remark=?, updated_at=? WHERE skey='debug_mode'")
                 ->execute(['二次验证失效自动关闭' . ($reason !== '' ? '(' . $reason . ')' : ''), $now]);
            if (function_exists('log_operation')) {
                log_operation('调试模式自动关闭', '二次验证失效（' . $reason . '），系统已强制关闭调试模式');
            }
        } catch (Throwable $e) {
            // 联动写失败不中断业务；调试模式读侧仍 fail-closed 返回 false
        }
    }
}

// 撤销凭证（锁定）
function dbm_guard_revoke(): void {
    start_session();
    unset($_SESSION['dbm_guard']);
    // 安全联动：锁定二次验证时强制关闭调试模式
    if (function_exists('debug_mode_force_off')) {
        debug_mode_force_off('手动锁定');
    }
}

// 查询凭证状态：['ok','reason','left','ttl','at','via']
// reason: none(从未验证) / user(账号变更) / ua(浏览器变更) / timeout(已过期)
// via:    session(本次会话内真实验证过) / trust(来自「信任此设备」令牌)
function dbm_guard_state(): array {
    start_session();
    $empty = ['ok' => false, 'reason' => 'none', 'left' => 0, 'ttl' => dbm_guard_ttl(), 'at' => 0, 'via' => 'session'];
    $g = $_SESSION['dbm_guard'] ?? null;
    if (!is_array($g) || empty($g['at'])) {
        // 本次会话没有验证凭证：若这台设备在信任名单内，放行常规访问。
        // at=0 表示「没有真实验证时间」，因此敏感操作窗口判断必然不通过 —— 这正是期望行为。
        $uid = (int)($_SESSION['admin_id'] ?? 0);
        if ($uid > 0 && function_exists('dbm_trust_check') && dbm_trust_check($uid)) {
            return ['ok' => true, 'reason' => '', 'left' => 0, 'ttl' => dbm_guard_ttl(), 'at' => 0, 'via' => 'trust'];
        }
        return $empty;
    }
    $uid = (int)($_SESSION['admin_id'] ?? 0);
    if ($uid <= 0 || (int)($g['uid'] ?? 0) !== $uid) {
        unset($_SESSION['dbm_guard']);
        return array_merge($empty, ['reason' => 'user']);
    }
    if (!hash_equals((string)($g['ua'] ?? ''), dbm_guard_ua())) {
        unset($_SESSION['dbm_guard']);
        return array_merge($empty, ['reason' => 'ua']);
    }
    $ttl  = dbm_guard_ttl();
    $at   = (int)$g['at'];
    $left = $ttl - (time() - $at);
    if ($left <= 0) {
        unset($_SESSION['dbm_guard']);
        return array_merge($empty, ['reason' => 'timeout', 'at' => $at]);
    }
    return ['ok' => true, 'reason' => '', 'left' => $left, 'ttl' => $ttl, 'at' => $at, 'via' => 'session'];
}

// 是否已验证通过；$sensitive=true 时还要求落在敏感窗口内
// 注意：「信任此设备」只放行常规访问，敏感操作仍要求本次会话内真实验证过。
function dbm_guard_ok(bool $sensitive = false): bool {
    $st = dbm_guard_state();
    if (!$st['ok']) return false;
    if (!$sensitive) return true;
    if (($st['via'] ?? 'session') !== 'session') return false;
    return (time() - (int)$st['at']) <= DBM_SENSITIVE_WINDOW;
}

// 当前是否通过「信任设备」放行（用于页面提示文案）
function dbm_guard_via_trust(): bool {
    $st = dbm_guard_state();
    return !empty($st['ok']) && ($st['via'] ?? 'session') === 'trust';
}

// ============================================================
// 失败计数（落盘，防 session 重置绕过）
// ============================================================
function dbm_guard_fail_file(): string {
    return dirname(DB_FILE) . '/dbm_guard_fail.json';
}

// 计数键：IP + UA（换 UA 重试会更慢，但同 UA 复位无效）
function dbm_guard_fail_key(): string {
    return sha1(($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function dbm_guard_fail_read(): array {
    $f = dbm_guard_fail_file();
    if (!is_file($f)) return [];
    $d = json_decode((string)@file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

function dbm_guard_fail_write(array $d): void {
    $f = dbm_guard_fail_file();
    // 顺手清理：锁定已过期且首犯超过 24 小时的条目，防止文件无限增长
    $now = time();
    foreach ($d as $k => $v) {
        $lock = (int)($v['lock_until'] ?? 0);
        $first = (int)($v['first'] ?? 0);
        if ($lock < $now && ($now - $first) > 86400) unset($d[$k]);
    }
    @file_put_contents($f, json_encode($d), LOCK_EX);
}

// 检查是否处于锁定中：['ok'=>bool,'msg'=>string,'left'=>秒]
function dbm_guard_limit_check(): array {
    $d   = dbm_guard_fail_read();
    $now = time();
    $r   = $d[dbm_guard_fail_key()] ?? null;
    if (!$r) return ['ok' => true, 'msg' => '', 'left' => 0];
    $lock = (int)($r['lock_until'] ?? 0);
    if ($lock > $now) {
        $min = (int)ceil(($lock - $now) / 60);
        return ['ok' => false, 'left' => $lock - $now,
                'msg' => '二次验证失败次数过多，账号已锁定，请 ' . $min . ' 分钟后再试'];
    }
    return ['ok' => true, 'msg' => '', 'left' => 0];
}

// 记录一次失败，返回累计失败次数
function dbm_guard_limit_fail(): int {
    $d   = dbm_guard_fail_read();
    $k   = dbm_guard_fail_key();
    $now = time();
    $r   = $d[$k] ?? ['count' => 0, 'first' => $now, 'lock_until' => 0];
    // 超过 5 分钟窗口重新计数
    if ($now - (int)($r['first'] ?? $now) > 300) $r = ['count' => 0, 'first' => $now, 'lock_until' => 0];
    $r['count'] = (int)$r['count'] + 1;
    if ($r['count'] >= 5) $r['lock_until'] = $now + 900;   // 连错 5 次锁定 15 分钟
    $d[$k] = $r;
    dbm_guard_fail_write($d);

    // 连续失败达到告警阈值时发邮件（dbm_alert 内部按事件限流，不会被刷屏）
    if (function_exists('dbm_alert')) {
        $th = (int)(dbm_alert_config()['threshold'] ?? 3);
        if ($th > 0 && $r['count'] >= $th) {
            dbm_alert('二次验证连续失败',
                '已连续失败 ' . $r['count'] . ' 次'
                . ((int)$r['lock_until'] > 0 ? '，账号已锁定 15 分钟' : '')
                . '。来源 IP：' . (string)($_SERVER['REMOTE_ADDR'] ?? '未知'));
        }
    }
    return (int)$r['count'];
}

// 验证成功后清空失败计数
function dbm_guard_limit_clear(): void {
    $d = dbm_guard_fail_read();
    $k = dbm_guard_fail_key();
    if (isset($d[$k])) { unset($d[$k]); dbm_guard_fail_write($d); }
}

// ============================================================
// 跳转与拦截
// ============================================================
function dbm_guard_verify_url(string $reason = '', string $msg = '', string $type = ''): string {
    $q = [];
    if ($reason !== '') $q['reason'] = $reason;
    if ($msg !== '')    { $q['msg'] = $msg; $q['t'] = ($type !== '' ? $type : 'ok'); }
    return site_url('admin/db_admin_verify.php' . ($q ? '?' . http_build_query($q) : ''));
}

// 只接受本站内部的相对 URI，防开放重定向 / 响应头注入
function dbm_guard_safe_uri(string $uri): string {
    $uri = trim($uri);
    if ($uri === '' || $uri[0] !== '/') return '';
    if (strpos($uri, '//') !== false) return '';
    if (preg_match('/[\r\n"\'<>]/', $uri)) return '';
    if (!preg_match('#^/[A-Za-z0-9._~/%?&=+:,;@!-]*$#', $uri)) return '';
    if (strpos($uri, 'db_admin_verify') !== false) return '';
    return $uri;
}

// 记住验证后要回到的页面
function dbm_guard_remember_back(string $back = ''): void {
    start_session();
    $uri = $back !== '' ? $back : (string)($_SERVER['REQUEST_URI'] ?? '');
    // 允许调用方传本站绝对 URL：截取为 path + query 之后再校验（丢弃 host，杜绝开放重定向）
    if (preg_match('#^https?://[^/]+(/.*)$#i', $uri, $m)) $uri = $m[1];
    $safe = dbm_guard_safe_uri($uri);
    if ($safe !== '') $_SESSION['dbm_guard_back'] = $safe;
}

// 取出验证后要回到的页面（默认数据库管理首页）
function dbm_guard_take_back(): string {
    start_session();
    $uri = (string)($_SESSION['dbm_guard_back'] ?? '');
    unset($_SESSION['dbm_guard_back']);
    $safe = dbm_guard_safe_uri($uri);
    return $safe !== '' ? $safe : site_url('admin/db_admin.php');
}

// 拦截：未通过二次验证则跳转验证页（本函数会 exit）
// $sensitive=true 时用于危险操作，要求 5 分钟内验证过
// 注意：必须先取一次状态再判断，否则 dbm_guard_state() 内部已清空凭证，
//       再取 reason 就永远是 none（换浏览器/账号/过期都提示不出正确原因）
function dbm_guard_require(bool $sensitive = false, string $back = ''): void {
    $st   = dbm_guard_state();
    $pass = false;
    if (!empty($st['ok'])) {
        if (!$sensitive) {
            $pass = true;
        } elseif (($st['via'] ?? 'session') === 'session' && (time() - (int)$st['at']) <= DBM_SENSITIVE_WINDOW) {
            $pass = true;
        }
    }
    if ($pass) return;

    dbm_guard_remember_back($back);
    $reason = $st['ok'] ? 'reverify' : $st['reason'];

    // 浏览器环境变更（换设备 / 换浏览器）属异常信号，发一次告警（内部按事件限流）
    if ($reason === 'ua' && function_exists('dbm_alert')) {
        dbm_alert('检测到浏览器环境变更',
            '二次验证凭证绑定的浏览器与当前请求不一致，已强制重新验证。'
            . '来源 IP：' . (string)($_SERVER['REMOTE_ADDR'] ?? '未知'));
    }

    header('Location: ' . dbm_guard_verify_url($reason));
    exit;
}
