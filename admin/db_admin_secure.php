<?php
// ============================================================
// 数据库管理 - 安全强化组件
//   1. TOTP 动态口令（RFC 6238，纯 PHP 实现，含 Base32 编解码）
//   2. 备用恢复码（一次性，哈希存储）
//   3. 「信任此设备 7 天」（令牌哈希落盘，绑定管理员 + 浏览器 UA，可随时吊销）
//   4. 异常告警邮件（极简 SMTP 客户端，支持 ssl / starttls）
//
// 依赖：db_admin_guard.php（dbm_setting_get/set、dbm_guard_ua）
// 不引入任何第三方库（项目禁用外部依赖）
// ============================================================

require_once __DIR__ . '/db_admin_ops.php';   // 用到 dbm_json_read/write

define('DBM_TOTP_KEY',     'dbm_totp_secret');    // TOTP 密钥（Base32）
define('DBM_TOTP_BAK',     'dbm_totp_codes');     // 备用恢复码（JSON 数组，逐项哈希）
define('DBM_MAIL_KEY',     'dbm_mail_config');    // SMTP 配置（JSON）
define('DBM_ALERT_KEY',    'dbm_alert_config');   // 告警开关（JSON）
define('DBM_TRUST_FILE',   dirname(DB_FILE) . '/dbm_trust.json');
define('DBM_TRUST_COOKIE', 'dbm_trust');
define('DBM_TRUST_DAYS',   7);
define('DBM_TOTP_WINDOW',  1);   // 允许前后各 1 个时间片（±30 秒）时钟漂移

// ============================================================
// 一、Base32（RFC 4648，无填充）
// ============================================================
function dbm_b32_encode(string $data): string {
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $out = ''; $buf = 0; $bits = 0;
    for ($i = 0, $n = strlen($data); $i < $n; $i++) {
        $buf = ($buf << 8) | ord($data[$i]);
        $bits += 8;
        while ($bits >= 5) { $bits -= 5; $out .= $map[($buf >> $bits) & 0x1F]; }
    }
    if ($bits > 0) $out .= $map[($buf << (5 - $bits)) & 0x1F];
    return $out;
}

function dbm_b32_decode(string $s): string {
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s   = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s));
    $out = ''; $buf = 0; $bits = 0;
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $v = strpos($map, $s[$i]);
        if ($v === false) continue;
        $buf = ($buf << 5) | $v;
        $bits += 5;
        if ($bits >= 8) { $bits -= 8; $out .= chr(($buf >> $bits) & 0xFF); }
    }
    return $out;
}

// ============================================================
// 二、TOTP 生成与校验
// ============================================================
function dbm_totp_at(string $secret, int $slice): string {
    $key = dbm_b32_decode($secret);
    if ($key === '') return '';
    // 计数器为 64 位大端整数（高 32 位恒为 0，够用数千年）
    $counter = pack('N*', 0) . pack('N*', $slice);
    $hash    = hash_hmac('sha1', $counter, $key, true);
    $offset  = ord($hash[strlen($hash) - 1]) & 0x0F;
    $part    = substr($hash, $offset, 4);
    $value   = unpack('N', $part)[1] & 0x7FFFFFFF;
    return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
}

function dbm_totp_code(string $secret, int $offset = 0): string {
    return dbm_totp_at($secret, (int)floor(time() / 30) + $offset);
}

// 校验动态口令（容忍 ±1 个时间片）
function dbm_totp_verify(string $secret, string $code): bool {
    $code = preg_replace('/\s+/', '', $code);
    if ($secret === '' || !preg_match('/^\d{6}$/', $code)) return false;
    $now = (int)floor(time() / 30);
    for ($i = -DBM_TOTP_WINDOW; $i <= DBM_TOTP_WINDOW; $i++) {
        $c = dbm_totp_at($secret, $now + $i);
        if ($c !== '' && hash_equals($c, $code)) return true;
    }
    return false;
}

function dbm_totp_new_secret(): string {
    return dbm_b32_encode(random_bytes(20));   // 160 位，与主流验证器默认一致
}

function dbm_totp_secret(): string { return dbm_setting_get(DBM_TOTP_KEY); }
function dbm_totp_on(): bool { return dbm_totp_secret() !== ''; }

// 写进验证器 App 的 otpauth 链接（手机点击可直接唤起 App）
function dbm_totp_uri(string $secret, string $account): string {
    $issuer = '羽毛球培训·数据库管理';
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
         . '?secret=' . $secret
         . '&issuer=' . rawurlencode($issuer)
         . '&algorithm=SHA1&digits=6&period=30';
}

// 密钥分组显示（每 4 位一个空格，方便手工抄录）
function dbm_totp_group(string $secret): string {
    return trim(chunk_split($secret, 4, ' '));
}

function dbm_totp_clear(): void {
    dbm_setting_set(DBM_TOTP_KEY, '');
    dbm_setting_set(DBM_TOTP_BAK, '');
}

// ============================================================
// 三、备用恢复码（一次性）
// ============================================================
function dbm_totp_backup_hashes(): array {
    $raw = dbm_setting_get(DBM_TOTP_BAK);
    if ($raw === '') return [];
    $d = json_decode($raw, true);
    return is_array($d) ? array_values($d) : [];
}

// 生成 8 个恢复码，返回明文（只在生成时可见一次）
function dbm_totp_backup_gen(): array {
    $plain  = [];
    $hashes = [];
    for ($i = 0; $i < 8; $i++) {
        $hex    = strtoupper(bin2hex(random_bytes(4)));       // 8 位十六进制
        $disp   = substr($hex, 0, 4) . '-' . substr($hex, 4, 4);
        $plain[]  = $disp;
        $hashes[] = password_hash($hex, PASSWORD_DEFAULT);
    }
    dbm_setting_set(DBM_TOTP_BAK, json_encode($hashes), '数据库管理 TOTP 备用恢复码（哈希存储）');
    return $plain;
}

// 核销一个恢复码（命中即消耗）
function dbm_totp_backup_check(string $code): bool {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    if ($code === '') return false;
    $hashes = dbm_totp_backup_hashes();
    foreach ($hashes as $k => $h) {
        if (password_verify($code, (string)$h)) {
            unset($hashes[$k]);
            dbm_setting_set(DBM_TOTP_BAK, json_encode(array_values($hashes)));
            return true;
        }
    }
    return false;
}

function dbm_totp_backup_left(): int { return count(dbm_totp_backup_hashes()); }

// ============================================================
// 四、信任此设备
// ============================================================
function dbm_trust_read(): array {
    $d = dbm_json_read(DBM_TRUST_FILE);
    return (isset($d['tokens']) && is_array($d['tokens'])) ? array_values($d['tokens']) : [];
}

function dbm_trust_write(array $tokens): void {
    dbm_json_write(DBM_TRUST_FILE, ['tokens' => array_values($tokens)]);
}

// 下发信任令牌：返回写入 cookie 的明文值（服务端只存哈希）
function dbm_trust_issue(int $uid): string {
    $token  = bin2hex(random_bytes(24));
    $now    = time();
    $tokens = array_values(array_filter(dbm_trust_read(), function ($t) use ($now) {
        return (int)($t['exp'] ?? 0) > $now;
    }));
    $tokens[] = [
        'h'   => hash('sha256', $token),
        'uid' => $uid,
        'ua'  => dbm_guard_ua(),
        'ip'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        'at'  => $now,
        'exp' => $now + DBM_TRUST_DAYS * 86400,
    ];
    dbm_trust_write($tokens);
    return $uid . '.' . $token;
}

function dbm_trust_check(int $uid): bool {
    $raw = (string)($_COOKIE[DBM_TRUST_COOKIE] ?? '');
    if ($raw === '' || strpos($raw, '.') === false) return false;
    [$cid, $token] = explode('.', $raw, 2);
    if ((int)$cid !== $uid || $token === '' || $uid <= 0) return false;

    $h   = hash('sha256', $token);
    $now = time();
    foreach (dbm_trust_read() as $t) {
        if (!hash_equals((string)($t['h'] ?? ''), $h)) continue;
        if ((int)($t['uid'] ?? 0) !== $uid) continue;
        if ((int)($t['exp'] ?? 0) <= $now) return false;
        // 绑定浏览器：换浏览器/换设备立即失效
        return hash_equals((string)($t['ua'] ?? ''), dbm_guard_ua());
    }
    return false;
}

function dbm_trust_set_cookie(string $value): void {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie(DBM_TRUST_COOKIE, $value, [
        'expires'  => time() + DBM_TRUST_DAYS * 86400,
        'path'     => '/',
        'httponly' => true,
        'secure'   => $https,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[DBM_TRUST_COOKIE] = $value;
}

function dbm_trust_clear_cookie(): void {
    setcookie(DBM_TRUST_COOKIE, '', time() - 42000, '/');
    unset($_COOKIE[DBM_TRUST_COOKIE]);
}

// 只吊销当前浏览器这一个信任令牌（「立即锁定」时用：
// 否则锁定后会被同一个信任 cookie 立刻放行，看起来像锁定没生效）
function dbm_trust_revoke_current(): int {
    $raw = (string)($_COOKIE[DBM_TRUST_COOKIE] ?? '');
    dbm_trust_clear_cookie();
    if ($raw === '' || strpos($raw, '.') === false) return 0;
    [, $token] = explode('.', $raw, 2);
    if ($token === '') return 0;

    $h = hash('sha256', $token);
    $n = 0;
    $kept = [];
    foreach (dbm_trust_read() as $t) {
        if (hash_equals((string)($t['h'] ?? ''), $h)) { $n++; continue; }
        $kept[] = $t;
    }
    if ($n > 0) dbm_trust_write($kept);
    return $n;
}

function dbm_trust_revoke_all(): int {
    $n = count(dbm_trust_read());
    dbm_trust_write([]);
    dbm_trust_clear_cookie();
    return $n;
}

function dbm_trust_list(): array {
    $now = time();
    $out = [];
    foreach (dbm_trust_read() as $t) {
        if ((int)($t['exp'] ?? 0) > $now) $out[] = $t;
    }
    usort($out, function ($a, $b) { return (int)($b['at'] ?? 0) <=> (int)($a['at'] ?? 0); });
    return $out;
}

function dbm_trust_count(): int { return count(dbm_trust_list()); }

// ============================================================
// 五、邮件（配置与发送实现都在 lib/mail.php：SMTP Hub API 优先，本地 SMTP 容灾）
// ============================================================
// 配置统一由 lib/mail.php 读写（API + SMTP 一份配置，避免两处各存一套）
function dbm_mail_config(): array {
    return mail_config();
}

function dbm_mail_save(array $c): void {
    mail_config_save($c);
}

// 发送一封邮件（兼容旧调用：直接走本地 SMTP 通道），返回 [是否成功, 错误信息]
function dbm_smtp_send(array $cfg, string $to, string $subject, string $body): array {
    return mail_smtp_send($cfg, $to, $subject, $body);
}

// 发一封测试邮件：优先 API、失败回退 SMTP，返回 [是否成功, 说明]
function dbm_mail_test(string $to = ''): array {
    $r = mail_test($to);
    if ($r['ok']) {
        $via   = $r['via'] === 'api' ? 'SMTP Hub API' : '本地 SMTP';
        $extra = !empty($r['channel']) ? '（通道：' . $r['channel'] . '）' : '';
        return [true, '已通过 ' . $via . ' 发出' . $extra];
    }
    return [false, $r['error']];
}

// ============================================================
// 六、异常告警（同类事件按 interval 限流，任何失败都不影响主流程）
// ============================================================
function dbm_alert_config(): array {
    $raw = dbm_setting_get(DBM_ALERT_KEY);
    $d   = $raw !== '' ? json_decode($raw, true) : null;
    $d   = is_array($d) ? $d : [];
    return array_merge(['on' => 0, 'threshold' => 3, 'interval' => 1800], $d);
}

function dbm_alert_save(array $c): void {
    dbm_setting_set(DBM_ALERT_KEY, json_encode($c, JSON_UNESCAPED_UNICODE), '数据库管理告警邮件开关');
}

function dbm_alert(string $event, string $detail): void {
    try {
        $a = dbm_alert_config();
        if (empty($a['on'])) return;
        $m = dbm_mail_config();
        if (empty($m['enabled'])) return;

        $to = mail_default_to($m);
        if ($to === '') return;

        // 同类事件限流（避免连错时把邮箱刷爆）
        $file = dirname(DB_FILE) . '/dbm_alert.json';
        $sent = dbm_json_read($file);
        $now  = time();
        if ($now - (int)($sent[$event] ?? 0) < (int)$a['interval']) return;
        $sent[$event] = $now;
        foreach ($sent as $k => $v) {
            if ($now - (int)$v > 604800) unset($sent[$k]);
        }
        dbm_json_write($file, $sent);

        $body = "【羽毛球培训管理系统 · 安全告警】\n\n"
              . "事件：" . $event . "\n"
              . "时间：" . date('Y-m-d H:i:s') . "\n"
              . "账号：" . (string)($_SESSION['admin_username'] ?? '（未登录）') . "\n"
              . "来源 IP：" . (string)($_SERVER['REMOTE_ADDR'] ?? '') . "\n"
              . "站点：" . (string)($_SERVER['HTTP_HOST'] ?? '') . "\n\n"
              . "详情：" . $detail . "\n\n"
              . "如非本人操作，请立即登录后台修改登录密码与安全码，并到「安全设置」吊销信任设备。\n";
        $html = '<p><strong>【羽毛球培训管理系统 · 安全告警】</strong></p>'
              . '<p>事件：' . htmlspecialchars($event, ENT_QUOTES, 'UTF-8') . '<br>'
              . '时间：' . date('Y-m-d H:i:s') . '<br>'
              . '账号：' . htmlspecialchars((string)($_SESSION['admin_username'] ?? '（未登录）'), ENT_QUOTES, 'UTF-8') . '<br>'
              . '来源 IP：' . htmlspecialchars((string)($_SERVER['REMOTE_ADDR'] ?? ''), ENT_QUOTES, 'UTF-8') . '<br>'
              . '站点：' . htmlspecialchars((string)($_SERVER['HTTP_HOST'] ?? ''), ENT_QUOTES, 'UTF-8') . '</p>'
              . '<p>详情：' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '</p>'
              . '<p>如非本人操作，请立即登录后台修改登录密码与安全码，并到「安全设置」吊销信任设备。</p>';

        // API 优先、本地 SMTP 兜底；两条都失败也只写日志，不影响业务
        mail_send($to, '【安全告警】' . $event, $body, $html, $m, 'alert');
    } catch (Throwable $e) {
        // 告警只是辅助手段，绝不能因为它让业务流程失败
    }
}
