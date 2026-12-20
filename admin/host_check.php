<?php
// 主机环境自检：部署后一眼看清哪些功能可用、哪些受限（InfinityFree 适配）
require_once __DIR__ . '/../auth.php';
require_admin_perm('system');
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '环境自检';

$rows = [];
$add = function (string $item, bool $ok, string $detail, string $level = 'danger') use (&$rows) {
    $rows[] = compact('item', 'ok', 'detail', 'level');
};

// 1) PHP 版本
$pv = PHP_VERSION;
$verOk = version_compare($pv, '8.0', '>=');
$add('PHP 版本', $verOk, $pv . ($verOk ? '（满足 ≥8.0）' : '（过低，建议 8.3+）'));

// 2) 关键扩展
foreach (['pdo_sqlite' => 'SQLite 数据库', 'curl' => 'HTTP 外呼（SMTP API / 云端同步）',
          'mbstring' => '中文处理', 'json' => 'JSON', 'session' => '会话'] as $ext => $label) {
    $has = extension_loaded($ext);
    $add($label, $has, $has ? '已加载' : '未加载 —— 相关功能不可用', $ext === 'pdo_sqlite' ? 'danger' : 'warn');
}

// 3) 目录可写
foreach (['db' => '数据库目录（db/）', 'upload' => '上传目录（upload/）', 'logs' => '日志目录（logs/）'] as $dir => $label) {
    $path = dirname(__DIR__) . '/' . $dir;
    $w = is_dir($path) && is_writable($path);
    $add($label, $w, $w ? '可写' : '不可写 —— 数据无法保存，检查 FTP 上传与目录权限', 'danger');
}

// 4) 数据库文件与 10MB 余量（InfinityFree 单文件上限）
$dbFile = dirname(__DIR__) . '/db/badminton.db';
$size = is_file($dbFile) ? filesize($dbFile) : 0;
$pct = $size > 0 ? round($size / (10 * 1024 * 1024) * 100, 1) : 0;
$add('数据库文件大小', $size < 10 * 1024 * 1024,
    number_format($size / 1024, 0) . ' KB / 10 MB 上限（已用 ' . $pct . '%）', 'warn');

// 5) mail() 与 SMTP（InfinityFree 禁用 mail()，本项目走 SMTP 双通道）
$mailFn = function_exists('mail');
// 只读检查配置，不实际发信（自检页不应有任何副作用）
$mc = function_exists('mail_config') ? mail_config() : [];
$apiOn = !empty($mc['api_on']) && !empty($mc['api_key']);
$smtpOn = !empty($mc['host']) && !empty($mc['user']) && !empty($mc['pass']);
$smtpReady = $apiOn || $smtpOn;
$add('邮件发信', $smtpReady,
    'PHP mail() ' . ($mailFn ? '存在' : '被禁用（正常，本项目不依赖）') .
    ' · SMTP API ' . ($apiOn ? '已配置' : '未配置') . ' · 本地 SMTP ' . ($smtpOn ? '已配置' : '未配置'), 'warn');

// 6) cron 可用性（InfinityFree 免费版无 cron）
$add('定时任务 cron', true,
    '当前主机' . (function_exists('shell_exec') && @shell_exec('which crontab') ? '可能支持' : '大概率不提供 cron') .
    ' —— 系统已内置「访问触发」兜底，无需 cron 也能运行预警/同步', 'info');

// 7) .htaccess（InfinityFree 完整支持）
$ht = is_file(dirname(__DIR__) . '/.htaccess');
$add('.htaccess 防护', $ht, $ht ? '存在（db/、upload/ 等目录防护同理）' : '缺失 —— 敏感文件可能可被下载', 'warn');

// 8) HTTPS
$isHttps = function_exists('req_is_https') && req_is_https();
$add('HTTPS', $isHttps, $isHttps ? '已启用' : '未启用 —— 建议开启强制 HTTPS', 'warn');

$okCount = count(array_filter($rows, fn($r) => $r['ok']));
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>环境自检</h2>
  <p style="color:#646a73;font-size:13px;margin:0 0 14px">
    部署到新主机后先访问本页：绿色可用、红色需处理。当前主机：PHP <?= xclean($pv) ?>。
  </p>
  <div style="background:#f7f8fa;border-radius:8px;padding:12px;margin-bottom:16px;font-size:13px">
    通过 <b><?= $okCount ?></b> / <?= count($rows) ?> 项
  </div>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th style="width:190px">检查项</th><th style="width:70px">状态</th><th>说明</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= xclean($r['item']) ?></td>
        <td><span class="badge <?= $r['ok'] ? 'green' : ($r['level'] === 'danger' ? 'red' : 'orange') ?>">
          <?= $r['ok'] ? '正常' : '异常' ?></span></td>
        <td style="color:#666"><?= xclean($r['detail']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p style="color:#999;font-size:12px;margin-top:12px">
    提示：本页只做只读检测，不修改任何配置。目录不可写通常是 FTP 上传权限问题——**不要随意 chmod**，按主机面板说明处理。
  </p>
</div>
<?php require __DIR__ . '/footer.php'; ?>
