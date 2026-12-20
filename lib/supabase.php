<?php
/**
 * Supabase 客户端（REST / PostgREST + Storage）
 * ============================================================================
 * 为什么不用官方 SDK：本项目铁律是「原生 PHP 8.3、无框架、无 Composer、无 CDN」，
 * 因此这里手写一个零依赖的 Supabase 客户端。
 *
 * ⚠️ 最关键的一点：**很多虚拟主机没开 curl 扩展**。
 *    所以传输层做了三级自动回退，构造时会依次探测并记住最先可用的那一种：
 *      1) curl         —— 最稳，支持超时/重定向/证书校验
 *      2) fopen 流     —— 需要 allow_url_fopen = On
 *      3) socket 手工  —— 只需要 openssl 扩展（本项目的 SMTP 告警邮件已在用这条路径，
 *                          说明多数目标主机可用），自己拼 HTTP/1.1 请求并解 chunked 响应
 *    三级都不可用时 ping() 会把原因说清楚，后台「连接自检」直接展示，不用去翻服务器日志。
 *
 * 凭据约定：
 *   服务端（PHP）用 service_role key —— 它能绕过 RLS，是唯一有写权限的钥匙；
 *   桌面端（易语言）用 anon key     —— 只能读 px_v_* 视图，读不到任何密码列。
 *   **service_role key 绝不能进桌面端或前端页面。**
 */

class Supabase
{
    /** 传输方式常量 */
    public const T_CURL   = 'curl';
    public const T_FOPEN  = 'fopen';
    public const T_SOCKET = 'socket';
    public const T_NONE   = 'none';

    private string $url;          // https://xxxx.supabase.co（末尾无斜杠）
    private string $key;          // apikey / Authorization: Bearer
    private int    $timeout;      // 秒
    private string $transport;    // 已选定的传输方式
    private string $lastError = '';
    private array  $lastTrace = [];   // 每次请求的耗时/状态，便于后台展示

    public function __construct(string $url, string $key, int $timeout = 20)
    {
        $this->url    = rtrim(trim($url), '/');
        $this->key    = trim($key);
        $this->timeout = max(5, $timeout);
        $this->transport = self::detectBestTransport();
    }

    // ========================================================================
    // 环境探测
    // ========================================================================

    /**
     * 探测本机可用的传输方式（按优先级）。
     * 返回值：Supabase::T_CURL / T_FOPEN / T_SOCKET / T_NONE
     */
    public static function detectBestTransport(): string
    {
        if (function_exists('curl_init') && extension_loaded('curl')) return self::T_CURL;
        if (ini_get('allow_url_fopen') && in_array('https', stream_get_wrappers(), true)) return self::T_FOPEN;
        if (function_exists('stream_socket_client') && extension_loaded('openssl')) return self::T_SOCKET;
        return self::T_NONE;
    }

    /** 服务器环境信息（后台自检页直接展示，省得用户去翻 phpinfo） */
    public static function envInfo(): array
    {
        $wrappers = stream_get_wrappers();
        return [
            'php_version'      => PHP_VERSION,
            'sapi'             => PHP_SAPI,
            'curl_ext'         => extension_loaded('curl') ? '已开启' : '未开启',
            'curl_functions'   => function_exists('curl_init') ? '可用' : '不可用',
            'openssl_ext'      => extension_loaded('openssl') ? '已开启' : '未开启',
            'allow_url_fopen'  => ini_get('allow_url_fopen') ? 'On' : 'Off',
            'ssl_wrapper'      => in_array('ssl', $wrappers, true) ? '支持' : '不支持',
            'https_wrapper'    => in_array('https', $wrappers, true) ? '支持' : '不支持',
            'mbstring'         => extension_loaded('mbstring') ? '已开启' : '未开启',
            'sockets'          => extension_loaded('sockets') ? '已开启' : '未开启',
            'json'             => extension_loaded('json') ? '已开启' : '未开启',
            'pdo_sqlite'       => extension_loaded('pdo_sqlite') ? '已开启' : '未开启',
            'best_transport'   => self::detectBestTransport(),
            'disabled_funcs'   => (string)ini_get('disable_functions'),
            'open_basedir'     => (string)ini_get('open_basedir'),
            'curl_cainfo'      => (string)ini_get('curl.cainfo'),
            'openssl_cafile'   => (string)ini_get('openssl.cafile'),
        ];
    }

    public function transport(): string   { return $this->transport; }
    public function lastError(): string   { return $this->lastError; }
    public function trace(): array        { return $this->lastTrace; }
    public function baseUrl(): string     { return $this->url; }
    public function hasCredential(): bool { return $this->url !== '' && $this->key !== ''; }

    // ========================================================================
    // 底层请求
    // ========================================================================

    /**
     * 发起一次请求。
     *
     * @param string $method GET/POST/PATCH/DELETE/PUT/HEAD
     * @param string $path   形如 "/rest/v1/px_student?select=*"，也支持完整 URL（Storage 用）
     * @param array  $opt    headers: 额外请求头；body: 原始 body 字符串；raw: true 表示 body 已是最终形态
     * @return array ['ok'=>bool,'status'=>int,'body'=>string,'json'=>mixed,'err'=>string,'ms'=>int]
     */
    public function request(string $method, string $path, array $opt = []): array
    {
        $t0 = microtime(true);

        if (!$this->hasCredential()) {
            return $this->fail('未配置 Supabase URL 或 Key', $t0);
        }
        if ($this->transport === self::T_NONE) {
            return $this->fail('服务器没有任何可用的 HTTPS 外呼通道（curl / allow_url_fopen / openssl 均不可用）', $t0);
        }

        $url = (strpos($path, 'http://') === 0 || strpos($path, 'https://') === 0)
             ? $path
             : $this->url . $path;

        // 默认头：apikey 与 Authorization 都要带（PostgREST 与 Storage 都认）
        $headers = [
            'apikey: ' . $this->key,
            'Authorization: Bearer ' . $this->key,
            'Accept: application/json',
            'User-Agent: PxBadmintonSync/1.0',
        ];
        if (!empty($opt['headers']) && is_array($opt['headers'])) {
            foreach ($opt['headers'] as $h) $headers[] = $h;
        }

        $body = (string)($opt['body'] ?? '');
        if ($body !== '' && !$this->hasHeader($headers, 'content-type')) {
            $headers[] = 'Content-Type: application/json';
        }

        try {
            switch ($this->transport) {
                case self::T_CURL:
                    $r = $this->viaCurl($method, $url, $headers, $body);
                    break;
                case self::T_FOPEN:
                    $r = $this->viaFopen($method, $url, $headers, $body);
                    break;
                default:
                    $r = $this->viaSocket($method, $url, $headers, $body);
                    break;
            }
        } catch (Throwable $e) {
            return $this->fail('请求异常：' . $e->getMessage(), $t0);
        }

        $ms = (int)round((microtime(true) - $t0) * 1000);
        $this->lastTrace[] = ['method' => $method, 'path' => $this->shortPath($url), 'status' => $r['status'], 'ms' => $ms];

        if (!$r['ok']) {
            $this->lastError = $r['err'];
            return ['ok' => false, 'status' => $r['status'], 'body' => $r['body'],
                    'json' => null, 'err' => $r['err'], 'ms' => $ms];
        }

        $json = null;
        $trim = ltrim($r['body']);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $json = json_decode($r['body'], true);
        }

        // HTTP 状态码 >= 400 视为失败，但把服务端返回的 message 带出来（Supabase 的报错很详细）
        if ($r['status'] >= 400) {
            $msg = $json['message'] ?? $json['error_description'] ?? $json['msg'] ?? trim(substr($r['body'], 0, 300));
            $this->lastError = "HTTP {$r['status']}：" . $msg;
            return ['ok' => false, 'status' => $r['status'], 'body' => $r['body'],
                    'json' => $json, 'err' => $this->lastError, 'ms' => $ms];
        }

        return ['ok' => true, 'status' => $r['status'], 'body' => $r['body'],
                'json' => $json, 'err' => '', 'ms' => $ms];
    }

    private function fail(string $msg, float $t0): array
    {
        $this->lastError = $msg;
        return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null,
                'err' => $msg, 'ms' => (int)round((microtime(true) - $t0) * 1000)];
    }

    private function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $h) {
            if (stripos($h, $name . ':') === 0) return true;
        }
        return false;
    }

    private function shortPath(string $url): string
    {
        return str_replace($this->url, '', $url);
    }

    // ------------------------------------------------------------------ curl
    private function viaCurl(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init();
        $opts = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT        => $this->timeout,
            // 证书校验始终开启，绝不为图省事关掉（防止中间人攻击）
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER         => false,
        ];
        // CA 根证书包：虚拟主机常缺系统 CA 导致 curl 错误 60。
        // 优先级：php.ini 的 curl.cainfo → 项目内置 cacert.pem（自包含，无需改主机配置）。
        $ca = (string)ini_get('curl.cainfo');
        if ($ca === '' || !is_file($ca)) {
            $bundled = dirname(__DIR__) . '/lib/cacert.pem'; // 项目根目录/lib/cacert.pem
            if (is_file($bundled)) $ca = $bundled;
        }
        if ($ca !== '' && is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
        curl_setopt_array($ch, $opts);
        if ($body !== '') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);

        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $err  = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            // 证书类错误给出可操作的提示（虚拟主机常见：CA 包缺失）
            $hint = '';
            if (in_array($errno, [CURLOPT_SSL_VERIFYPEER ? 60 : 60, 77, 35], true)) {
                $hint = '（SSL 证书校验失败：主机缺少 CA 根证书包，请在 php.ini 指定 curl.cainfo 或改用 socket 通道）';
            }
            return ['ok' => false, 'status' => $code, 'body' => '', 'err' => "curl 错误 {$errno}：{$err}{$hint}"];
        }
        return ['ok' => true, 'status' => $code, 'body' => (string)$resp, 'err' => ''];
    }

    // ----------------------------------------------------------------- fopen
    private function viaFopen(string $method, string $url, array $headers, string $body): array
    {
        $opts = [
            'http' => [
                'method'        => $method,
                'header'        => implode("\r\n", $headers),
                'ignore_errors' => true,      // 关键：4xx/5xx 也要拿到 body
                'timeout'       => $this->timeout,
                'content'       => $body,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ];
        $ctx  = stream_context_create($opts);
        $resp = @file_get_contents($url, false, $ctx);

        $status = 0;
        if (!empty($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int)$m[1]; }
            }
        }
        if ($resp === false) {
            $e = error_get_last();
            return ['ok' => false, 'status' => $status, 'body' => '',
                    'err' => 'fopen 请求失败：' . ($e['message'] ?? '未知原因') . '（若提示 SSL，多为主机缺 CA 包）'];
        }
        return ['ok' => true, 'status' => $status, 'body' => $resp, 'err' => ''];
    }

    // ---------------------------------------------------------------- socket
    /**
     * 手工拼 HTTP/1.1 走 ssl://，用于「没有 curl、也关了 allow_url_fopen」的主机。
     * 需要自行处理 chunked 传输编码 —— 这里把两种（有/无 Content-Length）都覆盖了。
     */
    private function viaSocket(string $method, string $url, array $headers, string $body): array
    {
        $p = parse_url($url);
        if (empty($p['host'])) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'err' => 'URL 不合法：' . $url];
        }
        $scheme = $p['scheme'] ?? 'https';
        $host   = $p['host'];
        $port   = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        $path   = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');

        $remote = ($scheme === 'https' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create([
            'ssl' => [
                'SNI_enabled'       => true,
                'peer_name'         => $host,
                'verify_peer'       => true,
                'verify_peer_name'  => true,
            ],
        ]);

        $fp = @stream_socket_client($remote, $errno, $errstr, min(12, $this->timeout),
                                    STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return ['ok' => false, 'status' => 0, 'body' => '',
                    'err' => "socket 连接失败：{$errstr}（{$errno}）"];
        }
        stream_set_timeout($fp, $this->timeout);

        // 组装请求（Host 必须带端口以外的主机名；Connection: close 让服务端发完即断，省去长连接处理）
        $head  = "{$method} {$path} HTTP/1.1\r\n";
        $head .= "Host: {$host}\r\n";
        $head .= "Connection: close\r\n";
        foreach ($headers as $h) $head .= $h . "\r\n";
        if ($body !== '') $head .= 'Content-Length: ' . strlen($body) . "\r\n";
        else               $head .= "Content-Length: 0\r\n";
        $head .= "\r\n";

        @fwrite($fp, $head . $body);

        $raw = '';
        while (!feof($fp)) {
            $chunk = fread($fp, 8192);
            if ($chunk === false) break;
            $raw .= $chunk;
            $info = stream_get_meta_data($fp);
            if (!empty($info['timed_out'])) break;
        }
        fclose($fp);

        $split = strpos($raw, "\r\n\r\n");
        if ($split === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'err' => 'socket 响应不完整（未收到响应头）'];
        }
        $headRaw = substr($raw, 0, $split);
        $bodyRaw = substr($raw, $split + 4);

        $lines  = explode("\r\n", $headRaw);
        $status = 0;
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $lines[0] ?? '', $m)) $status = (int)$m[1];

        $chunked  = false;
        $gzipped  = false;
        foreach ($lines as $l) {
            if (stripos($l, 'transfer-encoding:') === 0 && stripos($l, 'chunked') !== false) $chunked = true;
            if (stripos($l, 'content-encoding:') === 0 && stripos($l, 'gzip') !== false) $gzipped = true;
        }
        if ($chunked)  $bodyRaw = $this->dechunk($bodyRaw);
        if ($gzipped && function_exists('gzdecode')) {
            $un = @gzdecode($bodyRaw);
            if ($un !== false) $bodyRaw = $un;
        }

        return ['ok' => true, 'status' => $status, 'body' => $bodyRaw, 'err' => ''];
    }

    /** 解开 HTTP chunked 编码 */
    private function dechunk(string $s): string
    {
        $out = '';
        $pos = 0;
        $len = strlen($s);
        while ($pos < $len) {
            $nl = strpos($s, "\r\n", $pos);
            if ($nl === false) break;
            $sizeHex = trim(substr($s, $pos, $nl - $pos));
            if ($sizeHex === '') break;
            $size = hexdec($sizeHex);
            if ($size <= 0) break;
            $out .= substr($s, $nl + 2, $size);
            $pos  = $nl + 2 + $size + 2;   // 跳过块数据与其后的 CRLF
        }
        return $out;
    }

    // ========================================================================
    // PostgREST 封装
    // ========================================================================

    /** 构造查询串：['select'=>'*', 'limit'=>10] → "select=*&limit=10" */
    private function qs(array $params): string
    {
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v === null || $v === '') continue;
            $pairs[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
        }
        return $pairs ? '?' . implode('&', $pairs) : '';
    }

    /**
     * 查询表 / 视图。
     * @param array $params select / order / limit / offset / 以及 PostgREST 过滤（如 'id' => 'eq.3'）
     */
    public function select(string $table, array $params = []): array
    {
        if (!isset($params['select'])) $params['select'] = '*';
        return $this->request('GET', '/rest/v1/' . $table . $this->qs($params));
    }

    /**
     * 批量 upsert（按 onConflict 列去重）。分片发送，避免单请求过大被网关拒绝。
     * @param array  $rows       行数组（关联数组）
     * @param string $onConflict 冲突列，默认主键 id
     * @param int    $chunk      每批行数
     */
    public function upsert(string $table, array $rows, string $onConflict = 'id', int $chunk = 300): array
    {
        $rows = array_values($rows);
        if (!$rows) return ['ok' => true, 'sent' => 0, 'err' => '', 'ms' => 0];

        $sent = 0; $ms = 0; $t0 = microtime(true);
        // ⚠️ onConflict 必须真的传给 PostgREST，否则参数形同虚设：
        //    web_setting 靠 UNIQUE(skey) 冲突，不传 on_conflict 会按 id 插入并撞 skey 唯一键（409）。
        $path = '/rest/v1/' . $table;
        $oc = trim((string)$onConflict);
        if ($oc !== '' && preg_match('/^[a-z_][a-z0-9_]*$/i', $oc)) {
            $path .= '?on_conflict=' . rawurlencode($oc);
        }
        foreach (array_chunk($rows, max(1, $chunk)) as $part) {
            $r = $this->request('POST', $path, [
                'headers' => [
                    'Prefer: resolution=merge-duplicates,return=minimal',
                    'Content-Profile: public',
                ],
                'body' => json_encode($part, JSON_UNESCAPED_UNICODE),
            ]);
            if (!$r['ok']) {
                return ['ok' => false, 'sent' => $sent, 'err' => $r['err'], 'ms' => (int)((microtime(true) - $t0) * 1000)];
            }
            $sent += count($part);
        }
        $ms = (int)((microtime(true) - $t0) * 1000);
        return ['ok' => true, 'sent' => $sent, 'err' => '', 'ms' => $ms];
    }

    /** 按条件删除（服务端一般不用，保留给「以云端为准」的清库场景） */
    public function delete(string $table, array $params): array
    {
        return $this->request('DELETE', '/rest/v1/' . $table . $this->qs($params),
                             ['headers' => ['Prefer: return=minimal']]);
    }

    /** 调用 Postgres 函数（如 px_sync_stats） */
    public function rpc(string $fn, array $args = []): array
    {
        return $this->request('POST', '/rest/v1/rpc/' . $fn, [
            'body' => json_encode((object)$args, JSON_UNESCAPED_UNICODE),
        ]);
    }

    // ========================================================================
    // Storage 封装（整库快照上传用）
    // ========================================================================

    /** 上传对象（同名默认覆盖） */
    public function storageUpload(string $bucket, string $path, string $content, string $mime = 'application/octet-stream'): array
    {
        $path = ltrim($path, '/');
        return $this->request('POST', '/storage/v1/object/' . rawurlencode($bucket) . '/' . $this->encodePath($path), [
            'headers' => [
                'Content-Type: ' . $mime,
                'x-upsert: true',
                'Cache-Control: no-cache',
            ],
            'body' => $content,
        ]);
    }

    /** 下载对象 */
    public function storageDownload(string $bucket, string $path): array
    {
        $path = ltrim($path, '/');
        return $this->request('GET', '/storage/v1/object/' . rawurlencode($bucket) . '/' . $this->encodePath($path));
    }

    /** 列出对象（prefix 过滤），返回 [['name'=>..,'updated_at'=>..,'metadata'=>[..]], ...] */
    public function storageList(string $bucket, string $prefix = '', int $limit = 100): array
    {
        $r = $this->request('POST', '/storage/v1/object/list/' . rawurlencode($bucket), [
            'body' => json_encode([
                'prefix' => $prefix,
                'limit'  => $limit,
                'offset' => 0,
                'sortBy' => ['column' => 'name', 'order' => 'desc'],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        return ($r['ok'] && is_array($r['json'])) ? $r['json'] : [];
    }

    /** 删除对象（清理过期快照用） */
    public function storageRemove(string $bucket, array $paths): array
    {
        return $this->request('DELETE', '/storage/v1/object/' . rawurlencode($bucket), [
            'body' => json_encode(['prefixes' => array_values($paths)], JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** 路径里含中文/空格时逐段编码，斜杠保留 */
    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    // ========================================================================
    // 连通性自检
    // ========================================================================

    /**
     * 依次探测：REST 可达性 → 目标表是否存在 → 写权限是否具备。
     * 返回结构直接给后台页面渲染用。
     */
    public function ping(): array
    {
        $out = [
            'transport' => $this->transport,
            'steps'     => [],
            'ok'        => false,
        ];

        // 1) REST 根（PostgREST 会返回 OpenAPI 或要求鉴权，200/401 都说明网络通）
        $r = $this->request('GET', '/rest/v1/');
        $out['steps'][] = [
            'name' => 'REST 接口连通',
            'ok'   => $r['status'] > 0,
            'info' => $r['status'] > 0 ? ("HTTP {$r['status']}，{$r['ms']}ms") : $r['err'],
        ];
        if ($r['status'] === 0) return $out;      // 网络层就不通，后面不用试了

        // 2) 业务表是否已按 supabase_schema.sql 建好
        $r2 = $this->select('px_student', ['select' => 'id', 'limit' => 1]);
        $out['steps'][] = [
            'name' => '表结构已就绪（px_student）',
            'ok'   => $r2['ok'],
            'info' => $r2['ok'] ? "可读，{$r2['ms']}ms" : $r2['err'],
        ];

        // 3) 统计函数（服务端靠它做「日志表只比总量」）
        $r3 = $this->rpc('px_sync_stats');
        $out['steps'][] = [
            'name' => '统计函数 px_sync_stats()',
            'ok'   => $r3['ok'] && is_array($r3['json']),
            'info' => ($r3['ok'] && is_array($r3['json'])) ? ('返回 ' . count($r3['json']) . ' 张表统计') : $r3['err'],
        ];

        // 4) 写权限（service_role 才有；anon key 这里会失败，属于预期）
        $probe = [[
            'tbl' => '__probe__', 'rid' => 0,
        ]];
        $r4 = $this->request('POST', '/rest/v1/px_sync_meta', [
            'headers' => ['Prefer: resolution=merge-duplicates,return=minimal'],
            'body'    => json_encode($probe, JSON_UNESCAPED_UNICODE),
        ]);
        $out['steps'][] = [
            'name' => '写权限（需 service_role key）',
            'ok'   => $r4['ok'],
            'info' => $r4['ok'] ? '具备写入权限' : $r4['err'],
        ];

        $out['ok'] = $r['status'] > 0 && $r2['ok'];
        return $out;
    }
}
