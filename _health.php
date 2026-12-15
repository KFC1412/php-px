<?php
/**
 * 系统健康检查（P0 完整性基线）
 * 用法：
 *   CLI:  php _health.php
 *   HTTP: /_health.php?key=<与下方面板KEY一致>
 *
 * 检查项：PHP环境 / 文件完整性(空文件+语法+manifest) / 数据库 / 触发器 / 关键配置
 * 只读，不改任何数据。退出码：0=全绿 1=有问题。
 */
date_default_timezone_set('Asia/Shanghai');
$IS_CLI = (PHP_SAPI === 'cli');
$KEY = 'HEALTH_20261215';   // HTTP 访问密钥，可自行修改

if (!$IS_CLI) {
    if (($_GET['key'] ?? '') !== $KEY) { http_response_code(403); exit('403'); }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
}

$root = __DIR__;
$pass = 0; $fail = 0; $warn = 0;
$out = function (string $line) use ($IS_CLI) { echo $line . ($IS_CLI ? "\n" : "<br>"); };
$ok   = function (string $n, string $d = '') use (&$pass, $out) { $pass++; $out("[OK]   $n" . ($d !== '' ? " — $d" : '')); };
$bad  = function (string $n, string $d = '') use (&$fail, $out) { $fail++; $out("[FAIL] $n" . ($d !== '' ? " — $d" : '')); };
$wrn  = function (string $n, string $d = '') use (&$warn, $out) { $warn++; $out("[WARN] $n" . ($d !== '' ? " — $d" : '')); };

$out('=== 系统健康检查 ' . date('Y-m-d H:i:s') . ' ===');
$out('');

// ---------- 1. PHP 环境 ----------
$out('--- 1. PHP 环境 ---');
$need = ['pdo_sqlite' => 'PDO SQLite', 'mbstring' => 'mbstring', 'curl' => 'cURL'];
$exts = get_loaded_extensions();
foreach ($need as $e => $label) {
    in_array($e, $exts, true) ? $ok("扩展 $label") : $bad("扩展 $label 未加载");
}
version_compare(PHP_VERSION, '8.0', '>=') ? $ok('PHP 版本', PHP_VERSION) : $bad('PHP 版本过低', PHP_VERSION);
$ca = (string)ini_get('curl.cainfo');
if ($ca !== '' && is_file($ca)) {
    $ok('curl.cainfo 已配置（ini）', basename($ca));
} elseif (is_file($root . '/lib/cacert.pem')) {
    $ok('CA 根证书包已内置（代码自动加载）', 'lib/cacert.pem ' . round(filesize($root . '/lib/cacert.pem') / 1024) . 'KB');
} else {
    $wrn('CA 根证书包缺失（云端同步可能 SSL 失败）');
}

// ---------- 2. 文件完整性 ----------
$out('');
$out('--- 2. 文件完整性 ---');
$skipDirs = ['.git', '.workbuddy', 'node_modules', 'db', 'upload', 'logs', 'backup'];
$zero = []; $syntax = []; $files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    $top = explode('/', $rel)[0];
    if (in_array($top, $skipDirs, true)) continue;
    if (!preg_match('/\.(php|js|css|sql|htaccess)$/i', $rel)) continue;
    if (preg_match('/^_(health|selftest|regress|clean)\.php$/', $rel)) continue; // 工具自身
    if (preg_match('/\.bak/', $rel)) continue;
    $code = file_get_contents($f->getPathname());
    if ($code === false || $code === '') { $zero[] = $rel; continue; }
    if (preg_match('/\.php$/', $rel)) {
        try { token_get_all($code, TOKEN_PARSE); }
        catch (ParseError $e) { $syntax[] = "$rel 第{$e->getLine()}行"; }
    }
    $files[$rel] = hash('sha256', $code);
}
$zero ? $bad('0 字节文件 ' . count($zero), implode(', ', array_slice($zero, 0, 8))) : $ok('无 0 字节文件');
$syntax ? $bad('语法错误 ' . count($syntax), implode(', ', array_slice($syntax, 0, 8))) : $ok('PHP 语法全部通过');

// manifest 比对（存在则校验）
$manifestFile = $root . '/_manifest.json';
if (is_file($manifestFile)) {
    $mdata = json_decode((string)file_get_contents($manifestFile), true);
    if (!is_array($mdata)) {
        $bad('_manifest.json 格式错误');
    } else {
        $manifest = isset($mdata['files']) && is_array($mdata['files']) ? $mdata['files'] : $mdata;
        $changed = [];
        foreach ($manifest as $rel => $h) {
            if (!isset($files[$rel])) { $changed[] = "$rel(缺失)"; continue; }
            if ($files[$rel] !== $h) { $changed[] = "$rel(已修改)"; }
        }
        $changed ? $wrn('与清单不一致 ' . count($changed), implode(', ', array_slice($changed, 0, 8)))
                 : $ok('全部文件与 _manifest.json 一致', count($manifest) . ' 个');
    }
} else {
    $wrn('_manifest.json 不存在（无法校验文件篡改/截断）');
}

// ---------- 3. 数据库 ----------
$out('');
$out('--- 3. 数据库 ---');
try {
    require_once $root . '/config.php';
    $pdo = db();
    $ok('数据库可连接');
    $ver = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    $ok('SCHEMA_VER', (string)$ver);
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    $needTables = ['student','coach','course','court','schedule','lesson_log','finance','contract','users','web_setting','operation_log'];
    $miss = array_diff($needTables, $tables);
    $miss ? $bad('关键表缺失', implode(',', $miss)) : $ok('关键表齐全', count($tables) . ' 张表');
    $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
    $integrity === 'ok' ? $ok('SQLite integrity_check', 'ok') : $bad('SQLite integrity_check', $integrity);
} catch (Throwable $e) {
    $bad('数据库检查异常', $e->getMessage());
}

// ---------- 4. 触发器 ----------
$out('');
$out('--- 4. 关键触发器 ---');
try {
    $triggers = $pdo->query("SELECT name FROM sqlite_master WHERE type='trigger'")->fetchAll(PDO::FETCH_COLUMN);
    $needTriggers = ['tr_lesson_log_insert','tr_lesson_log_update','tr_lesson_log_delete'];
    $missT = array_diff($needTriggers, $triggers);
    $missT ? $bad('课时回算触发器缺失', implode(',', $missT)) : $ok('课时回算触发器齐全');
    $ok('触发器总数', count($triggers) . ' 个');
} catch (Throwable $e) {
    $bad('触发器检查异常', $e->getMessage());
}

// ---------- 5. 关键配置 ----------
$out('');
$out('--- 5. 关键配置 ---');
try {
    $cfg = [];
    foreach ($pdo->query("SELECT skey,sval FROM web_setting WHERE skey IN ('site_name','maintenance_mode','sync_enabled','sync_autopush')") as $r) {
        $cfg[$r['skey']] = $r['sval'];
    }
    ($cfg['site_name'] ?? '') !== '' ? $ok('站点名称已配置', $cfg['site_name']) : $bad('站点名称为空');
    ($cfg['sync_autopush'] ?? '') === '0' ? $ok('自动推送已关闭') : $wrn('自动推送仍开启');
} catch (Throwable $e) {
    $bad('配置检查异常', $e->getMessage());
}
$out('');
$out("=== 结果: $pass 通过 / $fail 失败 / $warn 警告 ===");
if (!$IS_CLI) $out('<p><a href="_health.php?key=' . htmlspecialchars($KEY) . '">刷新</a></p>');
exit($fail > 0 ? 1 : 0);
