<?php
// ============================================================================
// 外部定时任务 HTTP 触发入口（方案：外部 cron 服务，如 cron-job.org）
// ----------------------------------------------------------------------------
// 适用场景：虚拟主机不提供 crontab（如 InfinityFree 免费版），
//           由外部免费 cron 服务定时请求本页，替代服务器本地定时任务。
//
// 安全设计（三层）：
//   1) 密钥校验：?key= 必须与库中 cron_secret 一致（hash_equals 常数时间比较）；
//   2) 频率限制：每个任务有最小间隔，密钥泄露后也无法被高频刷；
//   3) 引导页只在「密钥从未被外部成功调用过」时展示 —— 配置完成即锁定，
//      之后任何无 key / 错 key 的请求一律 403，不泄露任何信息。
//
// 支持的任务（?job=）：
//   maintain  数据库 ANALYZE + 备份 + 轮换   建议每天 1 次（&vacuum=1 每周一次）
//   alert     合同到期/课时不足/待签署提醒   建议每天 1-2 次（当天同类型自动去重）
//   remind    课前提醒（给明天有课的学员）    建议每天上午 1 次（当天同课节自动去重）
//   sync      同步队列推送                   建议每 5-30 分钟（未开启同步则空跑）
//
// 配置完成后，把本页 URL 填进外部 cron 服务即可，例如：
//   https://你的域名/cron.php?job=maintain&key=<密钥>
// ============================================================================

// ① 关掉 config.php 的请求收尾同步钩子：本入口自带 job=sync 任务，别推两遍
if (!defined('SYNC_AUTOPUSH_OFF')) define('SYNC_AUTOPUSH_OFF', 1);
// ② 标记 HTTP 触发上下文：让 cron/*.php 的「仅限 CLI」检查放行（本页已完成密钥校验）
if (!defined('CRON_HTTP_TRIGGERED')) define('CRON_HTTP_TRIGGERED', 1);
// ③ 兜底 CLI 常量：web SAPI 没有 STDIN/STDOUT/STDERR，
//    sync_flush.php 等 CLI 脚本用 fwrite(STDOUT) 输出，不补会致命错误
if (!defined('STDIN'))  define('STDIN', fopen('php://input', 'r'));
if (!defined('STDOUT')) define('STDOUT', fopen('php://output', 'w'));
if (!defined('STDERR')) define('STDERR', fopen('php://output', 'w'));

require_once __DIR__ . '/config.php';   // 末尾的 maintenance_guard 对 cron.php 已加入白名单

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

// ---------------- 任务白名单与最小间隔（秒） ----------------
$jobs = [
    'maintain'         => ['gap' => 43200, 'desc' => '数据库维护 + 备份轮换（建议每天 1 次）'],
    'maintain_vacuum'  => ['gap' => 604800, 'desc' => '数据库维护 + 备份 + VACUUM 回收空间（建议每周日 1 次）'],
    'alert'            => ['gap' => 21600, 'desc' => '合同/课时提醒扫描（建议每天 1-2 次）'],
    'remind'           => ['gap' => 21600, 'desc' => '课前提醒：给明天有课的学员发站内通知+邮件（建议每天上午 1 次）'],
    'sync'             => ['gap' => 300,   'desc' => '同步队列推送（建议每 5-30 分钟）'],
];

$pdo = db();

// 读取/生成密钥（web_setting 键值对，与 att_secret 同一套写法）
$upsert = function (string $k, string $v, string $remark) use ($pdo) {
    $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)
                   ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
        ->execute([$k, $v, $remark, date('Y-m-d H:i:s')]);
};
$readSetting = function (string $k) use ($pdo) {
    $st = $pdo->prepare("SELECT sval FROM web_setting WHERE skey=?");
    $st->execute([$k]);
    return (string)$st->fetchColumn();
};

$secret = $readSetting('cron_secret');
$used   = $readSetting('cron_secret_used') === '1';   // 是否已有外部服务成功调用过

// 首次访问：生成密钥（引导页在下方按「未配置完成」展示）
if ($secret === '') {
    $secret = bin2hex(random_bytes(24));              // 48 位十六进制随机密钥
    $upsert('cron_secret', $secret, '外部定时任务触发密钥（cron.php，勿泄露）');
    $used = false;
}

// 密钥校验（常数时间比较）
$key   = (string)($_GET['key'] ?? '');
$keyOk = ($key !== '' && hash_equals($secret, $key));

// ---------------- 配置引导页 ----------------
// 展示条件：密钥尚未被外部服务成功调用过，且本次请求没带对密钥。
// 带对密钥的请求（测试连通 / 正式执行）会跳过本页直接执行任务，
// 首次执行成功后 used=1，本页对所有访客永久隐藏。
// ⚠️ 配置窗口期（used=0）任何访客都能看到密钥 —— 这是刻意的取舍：
//    免密才能让管理员拿到密钥完成配置；窗口期短、且站点尚无敏感调用方。
if (!$used && !$keyOk) {
    // 配置引导页（HTML，仅此阶段可见）
    $siteName = function_exists('site_config') ? (site_config('site_name') ?: '本站') : '本站';
    $base = site_url('cron.php');
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html><html lang=\"zh-CN\"><head><meta charset=\"utf-8\">";
    echo "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">";
    echo "<title>定时任务配置引导</title>";
    echo "<style>body{font-family:'Microsoft YaHei',sans-serif;max-width:760px;margin:24px auto;padding:0 16px;color:#222;line-height:1.8}";
    echo "h1{font-size:22px}code{background:#f0f0f0;padding:2px 6px;border-radius:4px;word-break:break-all}";
    echo ".key{background:#fff8e1;border:1px solid #ffe0a3;padding:12px;font-size:18px;letter-spacing:1px;word-break:break-all}";
    echo ".url{background:#eef4ff;border:1px solid #c5d6ff;padding:10px;word-break:break-all;margin:6px 0}";
    echo "li{margin:4px 0}.tip{color:#666;font-size:13px}</style></head><body>";
    echo "<h1>" . htmlspecialchars($siteName) . " — 定时任务配置引导</h1>";
    echo "<p>检测到尚未配置外部定时任务。请按以下步骤操作，<b>完成配置后本页将自动隐藏</b>：</p>";
    echo "<h2>第 1 步：复制触发密钥</h2><div class='key'>" . htmlspecialchars($secret) . "</div>";
    echo "<h2>第 2 步：在外部 cron 服务添加以下任务</h2>";
    echo "<p class='tip'>推荐免费服务：cron-job.org（注册后 Add Cronjob，URL 填下面的地址，执行间隔按建议选择）</p>";
    foreach ($jobs as $j => $meta) {
        echo "<div><b>" . htmlspecialchars($meta['desc']) . "</b>";
        echo "<div class='url'>" . htmlspecialchars($base . '?job=' . $j . '&key=' . $secret) . "</div></div>";
    }
    echo "<p class='tip'>可选参数：maintain 手动加 <code>&amp;vacuum=1</code> 可即时回收空间；"
       . "sync 加 <code>&amp;force=1</code>（忽略单表删除上限）。</p>";
    echo "<h2>第 3 步：验证</h2><p class='tip'>配置后可手动点一次上面的 URL，"
       . "看到任务执行输出（如「ANALYZE 完成…」）即成功。成功调用一次后，本引导页关闭，"
       . "之后无密钥的访问一律返回 403。</p>";
    echo "<p class='tip'>⚠️ 本密钥等同于定时任务开关，请勿公开传播；若怀疑泄露，"
       . "在后台数据库 web_setting 中删除 cron_secret 与 cron_secret_used 两行即可重新生成。</p>";
    echo "</body></html>";
    exit;
}

// ---------------- 正常调用：密钥不匹配一律 403 ----------------
if (!$keyOk) {
    http_response_code(403);
    exit("Forbidden\n");
}

$job = preg_replace('/[^a-z_]/', '', (string)($_GET['job'] ?? ''));
if (!isset($jobs[$job])) {
    http_response_code(400);
    echo "Unknown job，可选：maintain / alert / remind / sync\n";
    exit;
}

// ---------------- 频率限制（密钥泄露后也无法高频刷） ----------------
$lastKey = 'cron_last_' . $job;
$last    = (int)$readSetting($lastKey);
if (time() - $last < $jobs[$job]['gap']) {
    // 对 cron 服务返回 200，避免被当成失败反复重试
    echo 'SKIP ' . $job . '：距上次执行不足 ' . $jobs[$job]['gap'] . " 秒\n";
    exit(0);
}

// 记录执行时间并锁定引导页（首次成功调用后不再展示密钥）
$upsert($lastKey, (string)time(), '上次执行时间戳（cron.php 频率限制）');
if (!$used) $upsert('cron_secret_used', '1', '密钥已被外部服务成功调用（引导页关闭）');

// ---------------- 组装 CLI 参数并执行 ----------------
// web 下 $argv 未定义：这里赋值后，脚本里的 $argv ?? [] 就能读到
$argv = ['cron.php'];
if ($job === 'maintain_vacuum') $argv[] = '--vacuum';                       // 每周日任务自带 --vacuum
if ($job === 'maintain' && (($_GET['vacuum'] ?? '') === '1')) $argv[] = '--vacuum'; // 手动临时指定
if ($job === 'sync'     && (($_GET['force']  ?? '') === '1')) $argv[] = '--force';

echo 'RUN ' . $job . ' [' . date('Y-m-d H:i:s') . "]\n";
// 脚本内部自带输出与 exit()，执行到此即交棒
if ($job === 'maintain' || $job === 'maintain_vacuum') {
    require __DIR__ . '/cron/maintain.php';
} elseif ($job === 'alert') {
    require __DIR__ . '/cron/contract_alert.php';
} elseif ($job === 'remind') {
    require __DIR__ . '/cron/remind.php';
} else {
    require __DIR__ . '/cron/sync_flush.php';
}
exit(0);
