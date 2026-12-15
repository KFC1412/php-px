<?php
/**
 * 生成文件清单 _manifest.json（部署前后各跑一次，用于比对完整性）
 * 用法：php _manifest_gen.php
 * 说明：清单记录每个代码文件的 sha256。上传前在本地生成作为基线；
 *       部署后在服务器生成，用 _health.php 比对即可发现空文件/截断/篡改。
 */
date_default_timezone_set('Asia/Shanghai');
$root = __DIR__;
$skipDirs = ['.git', '.workbuddy', 'node_modules', 'db', 'upload', 'logs', 'backup'];
$manifest = [];

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) continue;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    $top = explode('/', $rel)[0];
    if (in_array($top, $skipDirs, true)) continue;
    if (!preg_match('/\.(php|js|css|sql|htaccess)$/i', $rel)) continue;
    if (preg_match('/^_(health|selftest|regress|clean|manifest_gen|check_upload)\.php$/', $rel)) continue;
    if (preg_match('/\.bak/', $rel)) continue;
    $code = file_get_contents($f->getPathname());
    if ($code === false) continue;
    $manifest[$rel] = hash('sha256', $code);
}
ksort($manifest);
$out = [
    '_generated_at' => date('Y-m-d H:i:s'),
    '_php_version'  => PHP_VERSION,
    '_count'        => count($manifest),
    'files'         => $manifest,
];
$json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
file_put_contents($root . '/_manifest.json', $json . "\n");
echo "已生成 _manifest.json：{$out['_count']} 个文件，时间 {$out['_generated_at']}\n";
echo "用法：部署后上传本生成器跑一次，对比两次结果；或用 _health.php 自动比对。\n";
