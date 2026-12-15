<?php
/**
 * 动态口令绑定二维码（按需生成）
 * ============================================================================
 * 以前这段二维码是直接画在「安全设置」页里的，而它被放在 display:none 的折叠块里
 * —— 也就是说每次打开安全设置页都要先算一遍二维码（实测该页因此慢 140ms 左右），
 * 而绝大多数访问根本不看它。现在改成点击「显示绑定二维码」时才请求本文件生成。
 *
 * 安全：
 *   · 必须管理员登录，且（启用动态口令后）通过第二重验证，与安全设置页同一门槛；
 *   · 只输出 SVG 图像，不返回明文密钥之外的任何信息；
 *   · 加 no-store，避免二维码被浏览器或中间层留存。
 */
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_secure.php';   // dbm_totp_on / dbm_totp_secret / dbm_totp_uri
require_once __DIR__ . '/../lib/qr.php';

require_admin_login();
dbm_guard_require(false, site_url('admin/db_admin.php?act=security'));

$admin = current_admin();
// pending=1：正在启用流程中，二维码要绑定「待确认的新密钥」而不是已生效的旧密钥
$pending = (string)($_GET['pending'] ?? '') === '1';
if ($pending) {
    start_session();   // 会话锁已在鉴权后释放，这里需要读 pending 密钥
    $secret = (string)($_SESSION['dbm_totp_pending'] ?? '');
    if ($secret === '') { http_response_code(404); exit; }
} else {
    if (!dbm_totp_on()) { http_response_code(404); exit; }
    $secret = dbm_totp_secret();
}
$uri = dbm_totp_uri($secret, (string)($admin['username'] ?? ''));
$size = $pending ? 220 : 200;

header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: no-store');
echo qr_svg($uri, ['size' => $size, 'margin' => 2, 'alt' => '动态口令绑定二维码']);