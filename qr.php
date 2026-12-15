<?php
/**
 * 公共二维码图片端点（SVG，按需生成）
 * ============================================================================
 * 为什么要有它：`qr_svg()` 是纯 PHP 计算二维码矩阵，一张 160px 的码约 70ms，
 * 160px 的三张就是 200ms —— 以前这些码是同步画在页面里的，等于每个访客都要等。
 * 现在页面只放一个 <img>，浏览器并行取图，HTML 首字节立刻就能到，二维码稍后补上。
 *
 * 安全（重要）：
 *   · **只接受白名单类型**，不接受任意文本 —— 否则本站就成了免费的「二维码生成服务」，
 *     会被别人拿去批量生成任意内容的码（占资源、还可能被用来包装钓鱼链接）。
 *   · 参数只用于拼本站固定地址，课程 id 强制转整数。
 *   · no-store：二维码里含联系方式，不留在浏览器与中间层。
 *
 * 用法：
 *   qr.php?t=vcard            机构名片（电话/地址/邮箱）
 *   qr.php?t=book             体验课预约入口
 *   qr.php?t=share&cid=3      体验课预约入口（预选课程 3）
 *   qr.php?t=wechat           客服微信号
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/qr.php';

$t = (string)($_GET['t'] ?? '');
$size = 160;
$payload = '';

switch ($t) {
    case 'vcard':
        // 与 contact.php 里的名片内容保持同一口径（改一处漏一处会印出错码）
        $name  = site_config('site_name') ?: '阳光羽毛球培训中心';
        $phone = site_config('contact_phone');
        $email = site_config('contact_email');
        $addr  = site_config('contact_address');
        $esc = function ($v) { return str_replace([',', ';', '\\'], ['\\,', '\\;', '\\\\'], (string)$v); };
        $vc = ['BEGIN:VCARD', 'VERSION:3.0', 'FN:' . $esc($name), 'ORG:' . $esc($name)];
        if ($phone !== '') $vc[] = 'TEL;TYPE=VOICE:' . $esc($phone);
        if ($email !== '') $vc[] = 'EMAIL:' . $esc($email);
        if ($addr  !== '') $vc[] = 'ADR;TYPE=WORK:;;' . $esc($addr) . ';;;;';
        $vc[] = 'URL:' . site_url('index.php');
        $vc[] = 'END:VCARD';
        $payload = implode("\r\n", $vc) . "\r\n";
        break;

    case 'book':
        $payload = site_url('trial_book.php');
        $size = 170;
        break;

    case 'share':
        $cid = (int)($_GET['cid'] ?? 0);
        $payload = $cid > 0 ? site_url('trial_book.php?course_id=' . $cid) : site_url('trial_book.php');
        $size = 170;
        break;

    case 'wechat':
        $payload = (string)site_config('contact_wechat');
        break;

    case 'contract':
        // 合同签署码：token 必须真的存在于 contract 表，否则不生成（防被当作任意链接生成器）
        require_once __DIR__ . '/lib/contract.php';
        $tk = (string)($_GET['token'] ?? '');
        if ($tk === '' || !preg_match('/^[A-Za-z0-9]{6,64}$/', $tk)) { http_response_code(404); exit; }
        $st = db()->prepare('SELECT id FROM contract WHERE token = ? LIMIT 1');
        $st->execute([$tk]);
        if (!$st->fetchColumn()) { http_response_code(404); exit; }
        $payload = contract_url($tk);
        $size = max(64, min(200, (int)($_GET['size'] ?? 150)));
        break;

    default:
        http_response_code(404);
        exit;
}

if ($payload === '') { http_response_code(404); exit; }

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: no-store');
echo qr_svg($payload, ['size' => $size, 'margin' => 2, 'alt' => '二维码']);