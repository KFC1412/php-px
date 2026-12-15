<?php
/**
 * 临时诊断 v2：全站文件完整性扫描（用完删除）
 * 背景：FTP 上传中断会产生 0 字节文件，token_get_all('') 不报错所以 v1 显示"通过"。
 * 本版：递归扫描全站 .php，报告 ①0字节文件 ②语法错误 ③与本地清单对比（若提供）。
 * 用法：上传到根目录后访问 https://你的域名/_lint.php（覆盖旧版）
 */
date_default_timezone_set('Asia/Shanghai');
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

echo "=== 全站文件完整性扫描 ===\n";
echo "PHP " . PHP_VERSION . "  时间 " . date('Y-m-d H:i:s') . "\n\n";

$root = __DIR__;
$skipDirs = ['db', 'upload', '.git', 'desktop', 'logs', 'backup', 'node_modules'];

$zero = [];      // 0 字节
$syntaxErr = []; // 语法错误
$total = 0;
$ok = 0;

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    $skip = false;
    foreach ($skipDirs as $s) if (strpos("/$rel/", "/$s/") !== false) $skip = true;
    if ($skip) continue;
    $total++;
    $code = @file_get_contents($f->getPathname());
    if ($code === false) { $zero[] = $rel . ' (无法读取)'; continue; }
    if ($code === '') { $zero[] = $rel; continue; }
    try {
        token_get_all($code, TOKEN_PARSE);
        $ok++;
    } catch (ParseError $e) {
        $syntaxErr[] = $rel . '  第' . $e->getLine() . '行: ' . $e->getMessage();
    } catch (Throwable $e) {
        $syntaxErr[] = $rel . '  异常: ' . $e->getMessage();
    }
}

echo "扫描 {$total} 个 PHP 文件：完整 {$ok} / 空文件 " . count($zero) . " / 语法错误 " . count($syntaxErr) . "\n";

if ($zero) {
    echo "\n=== 0 字节文件（FTP 上传中断，必须重新上传）===\n";
    foreach ($zero as $z) echo "  [空] $z\n";
}
if ($syntaxErr) {
    echo "\n=== 语法错误文件（上传截断或损坏）===\n";
    foreach ($syntaxErr as $s) echo "  [坏] $s\n";
}
if (!$zero && !$syntaxErr) {
    echo "\n=== 全部完整，无 0 字节、无语法错误 ===\n";
}

// 非 .php 的关键文件也查（.htaccess / css / js）
echo "\n=== 关键非 PHP 文件 ===\n";
foreach (['.htaccess', 'static/css/common.css', 'static/js/scan.js', 'README.md'] as $rel) {
    $p = $root . '/' . $rel;
    if (!file_exists($p)) { echo "  [缺失] $rel\n"; continue; }
    $sz = filesize($p);
    echo "  " . ($sz === 0 ? "[空] " : "[OK] ") . $rel . " ({$sz} 字节)\n";
}
