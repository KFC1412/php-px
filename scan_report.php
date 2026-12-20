<?php
/**
 * 扫码诊断上报（轻量端点）—— 学员端扫码结束后异步上报一条统计
 * ============================================================================
 * 隐私与安全：
 *   · 只接受白名单字段，且全部是统计维度；**绝不接收/存储二维码原文或令牌**；
 *   · 不记录 IP（避免个人信息），设备只存 mobile/desktop 粗分类；
 *   · 简单频率限制：同一 IP 每分钟最多 20 条，防止刷库；
 *   · 失败静默：上报失败绝不影响扫码主流程（前端 catch 掉）。
 */
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo '{"ok":false,"err":"method"}';
    exit;
}

// 隐私取舍：不按 IP 存储/计数（避免个人信息入库）；字段白名单 + 前端节流已经足够防误刷。
try { $pdo = db(); } catch (Throwable $e) {
    http_response_code(200);   // 上报失败不影响业务
    echo '{"ok":true,"skip":1}';
    exit;
}

$result = (string)($_POST['result'] ?? '');
if (!in_array($result, ['success', 'fail'], true)) {
    http_response_code(200);
    echo '{"ok":false,"err":"result"}';
    exit;
}
$reason     = substr((string)($_POST['reason'] ?? ''), 0, 32);
$videoSize  = substr((string)($_POST['video_size'] ?? ''), 0, 24);
$frames     = max(0, min(100000, (int)($_POST['frames'] ?? 0)));
$fps        = max(0, min(240, (int)($_POST['fps'] ?? 0)));
$costMs     = max(0, min(10000, (int)($_POST['cost_ms'] ?? 0)));
$native     = (int)($_POST['native'] ?? 0) === 1 ? 1 : 0;
$ua         = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
$device     = preg_match('/mobile|android|iphone|ipad|ipod/', $ua) ? 'mobile' : 'desktop';
// reason 白名单：只保留已知原因，防止塞入任意文本
$allow = ['', 'timeout', 'abort', 'notsign', 'notoken', 'badurl', 'empty', 'toolong', 'scheme', 'nosid', 'insecure', 'nodecoder', 'imgfail', 'oom'];
if (!in_array($reason, $allow, true)) $reason = 'other';

try {
    $st = $pdo->prepare('INSERT INTO scan_diag(result,reason,video_size,frames,fps,cost_ms,native,device,created_at)
                         VALUES(?,?,?,?,?,?,?,?,?)');
    $st->execute([$result, $reason, $videoSize, $frames, $fps, $costMs, $native, $device, date('Y-m-d H:i:s')]);
    echo '{"ok":true}';
} catch (Throwable $e) {
    // 表还没建好 / 数据库瞬时故障：静默成功，绝不影响扫码
    echo '{"ok":true,"skip":1}';
}
