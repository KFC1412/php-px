<?php
// ============================================================
// lib/mail.php —— 全站统一发信层
//
// 投递策略（按顺序，前一个失败自动切下一个）：
//   ① SMTP Hub HTTP API（默认 https://apis.gt.tc/api/send.php，X-API-Key 头鉴权）
//   ② 本地 SMTP（ssl / starttls / 不加密，纯 Socket 实现，作为容灾备用）
//
// 配置与后台「数据库管理 → 异常告警邮件」共用 web_setting 的 dbm_mail_config（JSON），
// 不引入任何第三方库，符合「原生 PHP + 零 CDN」约束。
//
// 对外函数：
//   mail_config()                          读配置（含默认值）
//   mail_config_save(array $c)             写配置
//   mail_send($to,$subject,$text,$html)    发信（API 优先，SMTP 兜底）
//   mail_api_send(...) / mail_smtp_send(...)  单独调用某一路
//   mail_test($to)                         测试发信（返回实际走通的通道）
//   mail_log_tail($n)                      读最近发信记录
// ============================================================

if (!defined('MAIL_SETTING_KEY')) {
    define('MAIL_SETTING_KEY', 'dbm_mail_config');          // 与后台邮件配置同一个键
}
if (!defined('MAIL_API_DEFAULT_URL')) {
    define('MAIL_API_DEFAULT_URL', 'https://apis.gt.tc/api/send.php');
}
if (!defined('MAIL_LOG_FILE')) {
    // 发信日志独立成 logs/ 目录，不跟数据库文件混在 db/ 里（logs/ 整目录禁止 Web 访问）
    // 用 realpath 收掉路径里的 “db/..”，日志里打印出来的路径才是干净的
    $__dbdir  = defined('DB_FILE') ? dirname(DB_FILE) : __DIR__ . '/../db';
    $__logdir = @realpath(rtrim($__dbdir, '/\\') . '/../logs');
    if ($__logdir === false) $__logdir = rtrim($__dbdir, '/\\') . '/../logs';
    define('MAIL_LOG_FILE', rtrim($__logdir, '/\\') . '/mail.log');
    define('MAIL_LOG_DIR', rtrim($__logdir, '/\\'));
    unset($__dbdir, $__logdir);
}

// ------------------------------------------------------------
// 一、配置读写
// ------------------------------------------------------------
function mail_config(): array {
    // 直接查库（不依赖 site_config 的静态缓存，保存后同请求内也能读到新值）
    $raw = '';
    try {
        $st = db()->prepare('SELECT sval FROM web_setting WHERE skey = ?');
        $st->execute([MAIL_SETTING_KEY]);
        $v = $st->fetchColumn();
        $raw = ($v === false || $v === null) ? '' : (string)$v;
    } catch (Throwable $e) {
        $raw = '';
    }
    $d = $raw !== '' ? json_decode($raw, true) : null;
    $d = is_array($d) ? $d : [];

    return array_merge([
        // 总开关 + 收件人
        'enabled'    => 0,                        // 启用邮件（告警/通知总开关）
        'to'         => '',                       // 默认收件人（留空则用 from / user）
        'from'       => '',                       // 发件人邮箱
        'from_name'  => '',                       // 发件人显示名（留空用站点名）
        // ① 主通道：SMTP Hub HTTP API
        'api_on'     => 0,
        'api_url'    => MAIL_API_DEFAULT_URL,
        'api_key'    => '',                       // sk_xxx，只存本地库，页面不回显
        'api_timeout'=> 10,                       // 秒
        'api_verify' => 1,                        // 是否校验证书（自签证书可关）
        // ② 备用通道：本地 SMTP
        'host'       => '',
        'port'       => 465,
        'secure'     => 'ssl',                    // ssl | tls | none
        'user'       => '',
        'pass'       => '',
        'smtp_timeout' => 12,
    ], $d);
}

function mail_config_save(array $c): void {
    $pdo = db();
    $now = date('Y-m-d H:i:s');
    $val = json_encode($c, JSON_UNESCAPED_UNICODE);
    $st  = $pdo->prepare('UPDATE web_setting SET sval = ?, remark = ?, updated_at = ? WHERE skey = ?');
    $st->execute([$val, '全站发信配置（SMTP Hub API + 本地 SMTP 容灾）', $now, MAIL_SETTING_KEY]);
    if ($st->rowCount() > 0) return;
    $chk = $pdo->prepare('SELECT COUNT(*) FROM web_setting WHERE skey = ?');
    $chk->execute([MAIL_SETTING_KEY]);
    if ((int)$chk->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)')
            ->execute([MAIL_SETTING_KEY, $val, '全站发信配置（SMTP Hub API + 本地 SMTP 容灾）', $now]);
    }
}

// 发件人邮箱：from → user → 空
function mail_from_addr(array $cfg): string {
    return trim((string)($cfg['from'] ?? '')) !== '' ? trim((string)$cfg['from']) : trim((string)($cfg['user'] ?? ''));
}

// 发件人显示名：from_name → 站点名称 → 固定字样
function mail_from_name(array $cfg): string {
    $n = trim((string)($cfg['from_name'] ?? ''));
    if ($n !== '') return $n;
    $n = trim((string)site_config('site_name'));
    return $n !== '' ? $n : '羽毛球培训管理系统';
}

// 默认收件人：to → from → user
function mail_default_to(array $cfg): string {
    foreach (['to', 'from', 'user'] as $k) {
        $v = trim((string)($cfg['to'] ?? ''));
        if ($k === 'to') { if ($v !== '') return $v; continue; }
        if (trim((string)($cfg[$k] ?? '')) !== '') return trim((string)$cfg[$k]);
    }
    return '';
}

// ------------------------------------------------------------
// 二、发信日志（JSON 行，超过 200KB 自动轮转，只留最近 400 行）
// ------------------------------------------------------------
function mail_log_write(array $row): void {
    try {
        $row['at'] = date('Y-m-d H:i:s');
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $file = MAIL_LOG_FILE;
        if (!is_dir(MAIL_LOG_DIR)) @mkdir(MAIL_LOG_DIR, 0775, true);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        if (@filesize($file) > 204800) {
            $keep = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $keep = array_slice($keep, -400);
            @file_put_contents($file, implode("\n", $keep) . "\n", LOCK_EX);
        }
    } catch (Throwable $e) {
        // 日志失败绝不影响发信主流程
    }
}

// 读取最近 $n 条发信记录（新的在前），后台排障用
function mail_log_tail(int $n = 10): array {
    if (!is_file(MAIL_LOG_FILE)) return [];
    $lines = @file(MAIL_LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach (array_reverse($lines) as $l) {
        $d = json_decode($l, true);
        if (is_array($d)) $out[] = $d;
        if (count($out) >= $n) break;
    }
    return $out;
}

// 日志概览：条数、文件大小、最后一条时间（后台「发信日志」页顶部展示）
function mail_log_stat(): array {
    $file = MAIL_LOG_FILE;
    if (!is_file($file)) return ['lines' => 0, 'size' => 0, 'last' => '', 'file' => $file];
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $last  = '';
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $d = json_decode($lines[$i], true);
        if (is_array($d) && !empty($d['at'])) { $last = (string)$d['at']; break; }
    }
    return ['lines' => count($lines), 'size' => (int)@filesize($file), 'last' => $last, 'file' => $file];
}

// 分页读取发信日志（新的在前）。$onlyFail=true 只看失败；$onlyNotify=true 只看业务通知
// 返回 ['rows'=>[], 'total'=>N]
function mail_log_page(int $page = 1, int $per = 20, bool $onlyFail = false, bool $onlyNotify = false): array {
    if (!is_file(MAIL_LOG_FILE)) return ['rows' => [], 'total' => 0];
    $lines = @file(MAIL_LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $all = [];
    foreach (array_reverse($lines) as $l) {
        $d = json_decode($l, true);
        if (!is_array($d)) continue;
        if ($onlyFail && !empty($d['ok'])) continue;
        if ($onlyNotify && empty($d['notify'])) continue;
        $all[] = $d;
    }
    $total = count($all);
    $per   = max(5, min(200, $per));
    $page  = max(1, $page);
    $rows  = array_slice($all, ($page - 1) * $per, $per);
    return ['rows' => $rows, 'total' => $total];
}

// 清空发信日志（保留文件本身与目录权限；返回清掉的条数）
function mail_log_clear(): int {
    $n = mail_log_stat()['lines'];
    @file_put_contents(MAIL_LOG_FILE, '', LOCK_EX);
    return $n;
}

// ------------------------------------------------------------
// 三、HTTP POST（curl 优先，缺失时退回 stream context）
//     返回 [HTTP 状态码(int，0=未拿到响应), 响应体, 错误信息]
// ------------------------------------------------------------
function mail_http_post(string $url, array $headers, string $body, int $timeout = 10, bool $verify = true): array {
    $timeout = max(3, min(30, $timeout));

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => min(6, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,     // 接口不应重定向，避免密钥被带到别处
            CURLOPT_USERAGENT      => 'BadmintonMail/1.0',
        ]);
        $res  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($res === false) return [0, '', 'curl 执行失败：' . ($err !== '' ? $err : '未知错误')];
        return [$code, (string)$res, ''];
    }

    // 回退方案：需要 allow_url_fopen 且 https 需要 openssl 扩展
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return [0, '', '本机 PHP 未启用 curl，且 allow_url_fopen 已关闭，无法调用邮件 API'];
    }
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => implode("\r\n", $headers),
            'content'       => $body,
            'timeout'       => $timeout,
            'ignore_errors' => true,             // 4xx/5xx 也要拿到响应体
        ],
        'ssl' => [
            'verify_peer'       => $verify,
            'verify_peer_name'  => $verify,
            'allow_self_signed' => !$verify,
        ],
    ]);
    $res = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    }
    if ($res === false) {
        $last = error_get_last();
        return [$code, '', 'HTTP 请求失败：' . (($last['message'] ?? '') !== '' ? $last['message'] : '网络不可达或未启用 openssl 扩展')];
    }
    return [$code, (string)$res, ''];
}

// ------------------------------------------------------------
// 四、通道①：SMTP Hub HTTP API
//     返回 ['ok'=>bool,'err'=>string,'id'=>string,'channel'=>string,'code'=>int]
// ------------------------------------------------------------
function mail_api_send(array $cfg, string $to, string $subject, string $text, string $html = ''): array {
    $url = trim((string)($cfg['api_url'] ?? ''));
    if ($url === '') $url = MAIL_API_DEFAULT_URL;
    $key = trim((string)($cfg['api_key'] ?? ''));
    if ($key === '') return ['ok' => false, 'err' => '未配置 API 密钥', 'id' => '', 'channel' => '', 'code' => 0];
    if (trim($to) === '') return ['ok' => false, 'err' => '缺少收件人', 'id' => '', 'channel' => '', 'code' => 0];

    $payload = [
        'to'      => $to,
        'subject' => $subject,
        'text'    => $text,
    ];
    if ($html !== '') $payload['html'] = $html;
    $from = mail_from_addr($cfg);
    if ($from !== '') {
        $payload['from_email'] = $from;
        $payload['from_name']  = mail_from_name($cfg);
    }

    [$code, $body, $err] = mail_http_post(
        $url,
        ['Content-Type: application/json; charset=UTF-8', 'X-API-Key: ' . $key, 'Accept: application/json'],
        json_encode($payload, JSON_UNESCAPED_UNICODE),
        (int)($cfg['api_timeout'] ?? 10),
        !empty($cfg['api_verify'])
    );

    if ($err !== '') return ['ok' => false, 'err' => $err, 'id' => '', 'channel' => '', 'code' => $code];

    $d = json_decode($body, true);
    $msgId   = is_array($d) ? (string)($d['message_id'] ?? '') : '';
    $channel = is_array($d) ? (string)($d['channel']['name'] ?? '') : '';

    // 不是 JSON：常见于 WAF / 人机验证页、反向代理错误页、地址填错落到首页
    if (!is_array($d)) {
        $isHtml = stripos((string)$body, '<html') !== false || stripos((string)$body, '<script') !== false;
        $snippet = $isHtml ? '（返回的是 HTML 页面，含脚本）' : trim(preg_replace('/\s+/', ' ', strip_tags((string)$body)));
        $snippet = mb_substr($snippet, 0, 80);
        $tip = '接口返回的不是 JSON（HTTP ' . $code . '），可能被 WAF 人机验证/防火墙拦截，或接口地址填错';
        return ['ok' => false, 'err' => $tip . ($snippet !== '' ? '：' . $snippet : ''), 'id' => '', 'channel' => '', 'code' => $code];
    }

    if (($d['ok'] ?? false) === true) {
        return ['ok' => true, 'err' => '', 'id' => $msgId, 'channel' => $channel, 'code' => $code];
    }

    // 失败：把 HTTP 语义翻成中文，便于后台直接看懂
    $hint = [
        400 => '参数错误（收件人/主题/正文）',
        401 => 'API 密钥缺失或无效',
        405 => '请求方法不被支持',
        413 => '请求体或附件超出上限',
        429 => '超出速率限制',
        502 => '所有通道均发送失败',
    ][$code] ?? '';
    $apiErr = is_array($d) ? (string)($d['error'] ?? '') : '';
    if ($apiErr === '' && $body !== '') $apiErr = mb_substr(strip_tags($body), 0, 200);
    $msg = 'API 返回 HTTP ' . $code . ($hint !== '' ? '（' . $hint . '）' : '')
         . ($apiErr !== '' ? '：' . $apiErr : '');
    return ['ok' => false, 'err' => $msg, 'id' => $msgId, 'channel' => $channel, 'code' => $code];
}

// ------------------------------------------------------------
// 五、通道②：本地 SMTP（纯 Socket，ssl / starttls / 免加密）
//     返回 [bool, 错误信息]
// ------------------------------------------------------------
function mail_smtp_send(array $cfg, string $to, string $subject, string $text, string $html = ''): array {
    $host = trim((string)($cfg['host'] ?? ''));
    if ($host === '')          return [false, '未配置 SMTP 服务器地址'];
    if (trim($to) === '')      return [false, '未配置收件人邮箱'];

    $port    = (int)($cfg['port'] ?? 465) ?: 465;
    $secure  = strtolower((string)($cfg['secure'] ?? 'ssl'));
    $timeout = max(5, min(30, (int)($cfg['smtp_timeout'] ?? 12)));

    // 优先用 IPv4 连接：部分邮件服务商（如 QQ 邮箱）会拒收来自 IPv6 出口的会话
    // （返回 502 Invalid input from 2409:...），而 PHP 默认会先解析到 AAAA 记录
    $target = $host;
    if (!filter_var($host, FILTER_VALIDATE_IP) && function_exists('gethostbynamel')) {
        $v4 = @gethostbynamel($host);
        if (is_array($v4) && !empty($v4[0])) $target = $v4[0];
    }

    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $target . ':' . $port;
    $ctx = stream_context_create(['ssl' => [
        'verify_peer'       => false,
        'verify_peer_name'  => false,
        'allow_self_signed' => true,
        'peer_name'         => $host,     // 证书校验关闭时仅作 SNI 用
    ]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return [false, "连接 {$host}:{$port} 失败：{$errstr}"];
    stream_set_timeout($fp, $timeout);

    $read = function () use ($fp) {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            if (strlen($line) > 3 && $line[3] === ' ') break;   // 多行响应最后一行
        }
        return $data;
    };
    $cmd = function (string $c, int $expect) use ($fp, $read) {
        fwrite($fp, $c . "\r\n");
        $r = $read();
        return [((int)substr($r, 0, 3) === $expect), $r];
    };

    $read();                                            // 220 欢迎语

    [$ok, $r] = $cmd('EHLO localhost', 250);
    if (!$ok) { fclose($fp); return [false, 'EHLO 失败：' . trim($r)]; }

    if ($secure === 'tls') {
        [$ok, $r] = $cmd('STARTTLS', 220);
        if (!$ok) { fclose($fp); return [false, 'STARTTLS 失败：' . trim($r)]; }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            return [false, 'TLS 握手失败（本机 PHP 可能未启用 openssl 扩展）'];
        }
        [$ok, $r] = $cmd('EHLO localhost', 250);
        if (!$ok) { fclose($fp); return [false, 'TLS 后 EHLO 失败：' . trim($r)]; }
    }

    $user = (string)($cfg['user'] ?? '');
    $pass = (string)($cfg['pass'] ?? '');
    if ($user !== '') {
        [$ok, $r] = $cmd('AUTH LOGIN', 334);
        if (!$ok) { fclose($fp); return [false, 'AUTH LOGIN 被拒：' . trim($r)]; }
        [$ok, $r] = $cmd(base64_encode($user), 334);
        if (!$ok) { fclose($fp); return [false, 'SMTP 用户名被拒：' . trim($r)]; }
        [$ok, $r] = $cmd(base64_encode($pass), 235);
        if (!$ok) {
            fclose($fp);
            return [false, 'SMTP 密码被拒（多数邮箱需使用「SMTP 授权码」而非登录密码）：' . trim($r)];
        }
    }

    $from = mail_from_addr($cfg);
    if ($from === '') { fclose($fp); return [false, '缺少发件人地址']; }

    [$ok, $r] = $cmd('MAIL FROM:<' . $from . '>', 250);
    if (!$ok) { fclose($fp); return [false, 'MAIL FROM 被拒：' . trim($r)]; }
    [$ok, $r] = $cmd('RCPT TO:<' . $to . '>', 250);
    if (!$ok) { fclose($fp); return [false, 'RCPT TO 被拒：' . trim($r)]; }
    [$ok, $r] = $cmd('DATA', 354);
    if (!$ok) { fclose($fp); return [false, 'DATA 被拒：' . trim($r)]; }

    $name  = mail_from_name($cfg);
    $encName = '=?UTF-8?B?' . base64_encode($name) . '?=';
    $headers = "From: {$encName} <{$from}>\r\n"
             . "To: <{$to}>\r\n"
             . 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n"
             . "MIME-Version: 1.0\r\n"
             . 'Date: ' . date('r') . "\r\n";

    // 有 HTML 就发 multipart/alternative，没有就发纯文本
    $norm = function (string $s): string { return str_replace(["\r\n", "\r"], "\n", $s); };
    if ($html !== '') {
        $b1 = '=_alt_' . bin2hex(random_bytes(8));
        $plain = chunk_split(base64_encode(str_replace("\n", "\r\n", $norm($text))), 76, "\r\n");
        $rich  = chunk_split(base64_encode(str_replace("\n", "\r\n", $norm($html))), 76, "\r\n");
        $headers .= "Content-Type: multipart/alternative; boundary=\"{$b1}\"\r\n";
        $payload = "--{$b1}\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n{$plain}\r\n"
                 . "--{$b1}\r\n"
                 . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n{$rich}\r\n"
                 . "--{$b1}--";
    } else {
        $headers .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
        $payload = rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $norm($text))), 76, "\r\n"), "\r\n");
    }

    fwrite($fp, $headers . "\r\n" . $payload . "\r\n.\r\n");
    $r = $read();
    fwrite($fp, "QUIT\r\n");
    fclose($fp);

    return ((int)substr($r, 0, 3) === 250) ? [true, ''] : [false, '投递失败：' . trim($r)];
}

// ------------------------------------------------------------
// 六、统一发信入口：API 优先 → 本地 SMTP 兜底
//     返回 ['ok'=>bool,'via'=>'api|smtp|none','error'=>string,'tried'=>array]
// ------------------------------------------------------------
function mail_send(string $to, string $subject, string $text, string $html = '', ?array $cfg = null, string $tag = ''): array {
    // $tag：日志里的用途标记（notify=业务通知、alert=安全告警、test=测试），只影响日志显示，不影响投递
    $cfg = $cfg ?? mail_config();
    $to  = trim($to);
    if ($to === '') return ['ok' => false, 'via' => 'none', 'error' => '收件人为空', 'tried' => []];
    // 明细兜底：收件人不是合法邮箱就别去打扰 API/SMTP（真按这串发出去也只会被退信）
    if (!v_email($to))  return ['ok' => false, 'via' => 'none', 'error' => '收件人邮箱格式不正确：' . $to, 'tried' => []];

    $tried = [];
    $apiReady  = !empty($cfg['api_on']) && trim((string)($cfg['api_key'] ?? '')) !== '';
    $smtpReady = trim((string)($cfg['host'] ?? '')) !== '';

    // ① 主通道：SMTP Hub API
    if ($apiReady) {
        $r = mail_api_send($cfg, $to, $subject, $text, $html);
        if ($r['ok']) {
            mail_log_write(['to' => $to, 'subject' => $subject, 'ok' => 1, 'via' => 'api', 'tag' => $tag,
                            'channel' => $r['channel'], 'id' => $r['id'], 'tried' => $tried]);
            return ['ok' => true, 'via' => 'api', 'error' => '', 'tried' => $tried, 'id' => $r['id'], 'channel' => $r['channel']];
        }
        $tried[] = ['via' => 'api', 'ok' => 0, 'error' => $r['err']];
    }

    // ② 备用通道：本地 SMTP
    if ($smtpReady) {
        [$ok, $err] = mail_smtp_send($cfg, $to, $subject, $text, $html);
        $tried[] = ['via' => 'smtp', 'ok' => $ok ? 1 : 0, 'error' => $err];
        if ($ok) {
            mail_log_write(['to' => $to, 'subject' => $subject, 'ok' => 1, 'via' => 'smtp', 'tag' => $tag, 'tried' => $tried]);
            return ['ok' => true, 'via' => 'smtp', 'error' => '', 'tried' => $tried];
        }
    }

    if (!$apiReady && !$smtpReady) {
        $err = '未配置任何发信通道（API 未启用/无密钥，本地 SMTP 也未填写服务器）';
    } else {
        $err = implode(' | ', array_map(function ($t) {
            return ($t['via'] === 'api' ? 'API' : 'SMTP') . '：' . $t['error'];
        }, $tried));
    }
    mail_log_write(['to' => $to, 'subject' => $subject, 'ok' => 0, 'via' => 'none', 'tag' => $tag,
                    'error' => $err, 'tried' => $tried]);
    return ['ok' => false, 'via' => 'none', 'error' => $err, 'tried' => $tried];
}

// ------------------------------------------------------------
// 七、测试发信（后台按钮用，把两路的真实报错都带回来）
// ------------------------------------------------------------
function mail_test(string $to = ''): array {
    $cfg = mail_config();
    if (trim($to) === '') $to = mail_default_to($cfg);
    if (trim($to) === '') {
        return ['ok' => false, 'via' => 'none', 'error' => '没有可用的收件人，请先填写「告警接收邮箱」', 'tried' => []];
    }
    $text = "这是一封来自「羽毛球培训管理系统」的测试邮件。\n\n"
          . "收到它说明发信通道可用；系统默认先走 SMTP Hub 接口，失败会自动回退本地 SMTP。\n"
          . "发送时间：" . date('Y-m-d H:i:s') . "\n";
    $html = '<p>这是一封来自「羽毛球培训管理系统」的测试邮件。</p>'
          . '<p>收到它说明发信通道可用；系统默认先走 SMTP Hub 接口，失败会自动回退本地 SMTP。</p>'
          . '<p>发送时间：' . date('Y-m-d H:i:s') . '</p>';
    return mail_send($to, '【测试】羽毛球培训管理系统发信配置', $text, $html, $cfg, 'test');
}

// ------------------------------------------------------------
// 八、业务通知邮件（学员 / 教练）
//
// 开关：web_setting 的 mail_notify_on（'1' 开、其它值关），与「告警邮件」刻意分开——
//      告警是给管理员看的，通知是发给学员/教练的，两者该不该发互不影响。
// 约束：开关关闭、收件人为空、账号已停用、同一请求内重复标题，一律安静跳过，
//      且**任何异常都不抛出**（通知失败绝不能影响缴费、排课这些主流程）。
// ------------------------------------------------------------
function mail_notify_on(): bool {
    // 按请求缓存一次（同一页面里多次调用只查一次库）；保存开关时由 mail_notify_save() 清掉缓存
    if (isset($GLOBALS['__mail_notify_on'])) return (bool)$GLOBALS['__mail_notify_on'];
    $v = strtolower(trim((string)site_config('mail_notify_on')));
    $GLOBALS['__mail_notify_on'] = in_array($v, ['1', 'on', 'true', 'yes'], true);
    return (bool)$GLOBALS['__mail_notify_on'];
}

function mail_notify_save(bool $on): void {
    $GLOBALS['__mail_notify_on'] = $on;     // 同步缓存：保存后本请求内再读就是新值
    $pdo = db();
    $now = date('Y-m-d H:i:s');
    $val = $on ? '1' : '0';
    $st  = $pdo->prepare('UPDATE web_setting SET sval = ?, updated_at = ? WHERE skey = ?');
    $st->execute([$val, $now, 'mail_notify_on']);
    if ($st->rowCount() > 0) return;
    $chk = $pdo->prepare('SELECT COUNT(*) FROM web_setting WHERE skey = ?');
    $chk->execute(['mail_notify_on']);
    if ((int)$chk->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)')
            ->execute(['mail_notify_on', $val, '业务通知邮件开关（学员/教练）', $now]);
    }
}

// 把纯文本正文排成一张简单 HTML 卡片（不引外部样式、不引图片，邮件客户端里也不会错位）
function mail_notice_html(string $title, string $text): string {
    $site = trim((string)site_config('site_name')) ?: '羽毛球培训管理系统';
    $bar  = (string)site_config('site_color');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $bar)) $bar = '#1565c0';
    $body = nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), false);
    return '<div style="max-width:600px;margin:0 auto;font-family:-apple-system,Segoe UI,Microsoft YaHei,sans-serif;color:#333;font-size:14px;line-height:1.7">'
        . '<div style="background:' . $bar . ';color:#fff;padding:14px 18px;font-size:16px;font-weight:bold">'
        . htmlspecialchars($site, ENT_QUOTES, 'UTF-8') . '</div>'
        . '<div style="border:1px solid #e5e5e5;border-top:0;padding:18px">'
        . '<div style="font-size:15px;font-weight:bold;margin-bottom:10px">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</div>'
        . '<div>' . $body . '</div>'
        . '<div style="margin-top:18px;padding-top:12px;border-top:1px dashed #e0e0e0;color:#999;font-size:12px">'
        . '本邮件由系统自动发送，请勿直接回复。时间：' . date('Y-m-d H:i:s') . '</div>'
        . '</div></div>';
}

// 内部实现：查收件人 → 校验开关与状态 → 发信。$scope=student|coach
function mail_notify(int $scopeId, string $title, string $text, string $scope = 'student'): array {
    static $sent = [];      // 同一请求内同收件人同标题只发一次（循环里调用也不会轰炸）
    $skip = function (string $why): array { return ['ok' => false, 'skipped' => $why]; };

    try {
        if ($scopeId <= 0 || trim($title) === '') return $skip('参数不完整');
        if (!mail_notify_on()) return $skip('通知邮件开关未开启');

        $table = $scope === 'coach' ? 'coach' : 'student';
        $st = db()->prepare("SELECT name, email, status FROM {$table} WHERE id = ?");
        $st->execute([$scopeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $skip('对象不存在');

        $to = email_norm((string)($row['email'] ?? ''));
        if ($to === '' || !email_ok($to)) return $skip('未登记有效邮箱');
        if ((int)$row['status'] !== 1) return $skip('账号已停用');

        $key = $table . ':' . $scopeId . ':' . $title;
        if (isset($sent[$key])) return $skip('本次请求内已发过同标题邮件');
        $sent[$key] = 1;

        $greet = trim((string)$row['name']);
        $body  = ($greet !== '' ? $greet . "，您好：\n\n" : '') . $text;
        $r = mail_send($to, '【' . (trim((string)site_config('site_name')) ?: '羽毛球培训') . '】' . $title,
                       $body, mail_notice_html($title, $body), null, 'notify');
        return $r;
    } catch (Throwable $e) {
        return $skip('异常：' . $e->getMessage());
    }
}

function mail_notify_student(int $studentId, string $title, string $text): array {
    return mail_notify($studentId, $title, $text, 'student');
}

function mail_notify_coach(int $coachId, string $title, string $text): array {
    return mail_notify($coachId, $title, $text, 'coach');
}