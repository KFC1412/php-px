<?php
// ============================================================
// 数据库管理 - 二次验证网关页
// 用途：进入「数据库管理」前强制二次验证（登录密码 + 安全码）
// 首次使用：必须先设置安全码；忘记安全码请见页面底部说明
// ============================================================
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_lib.php';
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_secure.php';

$admin  = current_admin();
$reason = (string)($_GET['reason'] ?? '');
$msg    = trim((string)($_GET['msg'] ?? ''));
$msgT   = in_array(($_GET['t'] ?? ''), ['ok', 'err', 'warn', 'info'], true) ? $_GET['t'] : 'ok';

$reasonMap = [
    'none'     => '进入「数据库管理」需要二次验证：请重新输入管理员登录密码，并填写安全码。',
    'timeout'  => '二次验证已超过有效期，为安全起见请重新验证。',
    'user'     => '检测到登录账号发生变化，请重新验证。',
    'ua'       => '检测到浏览器环境发生变化（换设备或换浏览器），请重新验证。',
    'reverify' => '这一步属于关键操作（危险 SQL / 删除数据），需要在 5 分钟内重新验证。验证通过后请重新执行刚才的操作。',
];
$reasonText = $reasonMap[$reason] ?? '';

$hasCode   = dbm_guard_has_code();
$useTotp   = dbm_totp_on();
$needSetup = (!$hasCode && !$useTotp);   // 两种第二因子都没配置 → 首次设置
$state     = dbm_guard_state();
$limit     = dbm_guard_limit_check();
$secCodeOk = (bool)$state['ok'];
$viaTrust  = ($state['via'] ?? '') === 'trust';

// 已通过验证时，提示还剩多少时间（信任设备没有倒计时，单独提示）
$leftMin = ($secCodeOk && !$viaTrust) ? max(1, (int)ceil($state['left'] / 60)) : 0;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>二次验证 - 数据库管理</title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
<style>
.dbmv-wrap { max-width: 460px; }
.dbmv-wrap h1 { font-size: 19px; }
.dbmv-tip { font-size: 12px; color: #666; line-height: 1.7; }
.dbmv-tip code { background: #f5f5f5; padding: 1px 4px; }
.dbmv-code { letter-spacing: 8px; font-size: 18px; font-family: Consolas, Monaco, monospace; text-align: center; }
.dbmv-foot { margin-top: 14px; padding-top: 10px; border-top: 1px dashed #e0e0e0; }
.dbmv-steps { font-size: 12px; color: #888; line-height: 1.8; margin: 6px 0 0 0; padding-left: 18px; }
.dbmv-ck { font-weight: normal; }
/* 移动端：小屏下收紧内边距，口令框不因字距过大而溢出 */
@media (max-width: 520px) {
    .dbmv-wrap { max-width: 100%; }
    .dbmv-code { letter-spacing: 4px; font-size: 17px; }
    .dbmv-wrap .form-row { display: block; }
    .dbmv-wrap .form-row > label { display: block; margin-bottom: 4px; }
    .dbmv-wrap .form-row .ctrl { display: block; }
}
</style>
</head>
<body>
<div class="login-wrap dbmv-wrap">
    <h1>数据库管理 · 二次验证</h1>

    <div class="msg info">
        当前账号：<strong><?= xclean($admin['realname'] ?: $admin['username']) ?></strong>
        <span class="dbmv-tip">（<?= xclean($admin['username']) ?>）</span>
    </div>

    <?= msg_raw($msg, $msgT) ?>
    <?php if ($reasonText !== '' && $msg === ''): ?>
        <div class="msg <?= $reason === 'reverify' ? 'warn' : 'info' ?>"><?= xclean($reasonText) ?></div>
    <?php endif; ?>

    <?php if (!$limit['ok']): ?>
        <div class="msg err"><?= xclean($limit['msg']) ?></div>

    <?php elseif ($secCodeOk): ?>
        <?php if ($viaTrust): ?>
            <div class="msg ok">
                本设备已通过「<strong>信任此设备</strong>」放行，<?= DBM_TRUST_DAYS ?> 天内可直接进入数据库管理，无需重复验证。
                <br><span class="dbmv-tip">注意：危险 SQL、批量删除、数据回滚等<strong>敏感操作仍需临时验证一次</strong>，信任设备不参与该判断。</span>
            </div>
        <?php else: ?>
            <div class="msg ok">二次验证已通过，剩余有效时间约 <?= $leftMin ?> 分钟。</div>
        <?php endif; ?>
        <div class="form-row">
            <label></label>
            <div class="ctrl">
                <a href="<?= site_url('admin/db_admin.php') ?>">进入数据库管理</a>
            </div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl">
                <form method="post" action="<?= site_url('admin/db_admin_verify_do.php') ?>" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="lock">
                    <button type="submit" class="small gray"><?= $viaTrust ? '取消信任本设备' : '立即锁定（重新验证）' ?></button>
                </form>
                <a href="<?= site_url('admin/db_admin.php?act=security') ?>" class="dbmv-tip" style="margin-left:8px">安全设置</a>
            </div>
        </div>

    <?php elseif ($needSetup): ?>
        <div class="msg warn">
            <strong>首次使用：请先设置安全码。</strong><br>
            安全码是独立于登录密码的第二道口令，只在进入数据库管理时使用，不设置无法进入。
        </div>
        <form method="post" action="<?= site_url('admin/db_admin_verify_do.php') ?>" autocomplete="off" onsubmit="return checkSetup(this)">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="setup">
            <div class="form-row">
                <label>登录密码</label>
                <div class="ctrl"><input type="password" name="password" maxlength="64" required></div>
            </div>
            <div class="form-row">
                <label>设置安全码</label>
                <div class="ctrl"><input type="password" name="code" class="dbmv-code" inputmode="numeric" maxlength="6" placeholder="6 位数字" required></div>
            </div>
            <div class="form-row">
                <label>确认安全码</label>
                <div class="ctrl"><input type="password" name="code2" class="dbmv-code" inputmode="numeric" maxlength="6" placeholder="再输一次" required></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">设置并进入</button></div>
            </div>
        </form>
        <div class="dbmv-tip">建议选择与登录密码无关、且自己能记住的 6 位数字（如常用纪念日的变体）。</div>

    <?php else: ?>
        <form method="post" action="<?= site_url('admin/db_admin_verify_do.php') ?>" autocomplete="off" onsubmit="return checkVerify(this)">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="verify">
            <input type="hidden" name="mode" value="code">
            <div class="form-row">
                <label>登录密码</label>
                <div class="ctrl"><input type="password" name="password" maxlength="64" required></div>
            </div>
            <div class="form-row" id="rowCode">
                <label><?= $useTotp ? '动态口令' : '安全码' ?></label>
                <div class="ctrl">
                    <input type="text" name="code" class="dbmv-code" inputmode="numeric" maxlength="6"
                           placeholder="6 位数字" <?= $useTotp ? 'autocomplete="one-time-code"' : '' ?>>
                    <?php if ($useTotp): ?>
                        <div class="dbmv-tip" style="margin-top:4px">打开手机验证器 App，填入当前显示的 6 位数字（每 30 秒变化）。</div>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($useTotp && dbm_totp_backup_left() > 0): ?>
                <div class="form-row" id="rowBackup" style="display:none">
                    <label>备用恢复码</label>
                    <div class="ctrl">
                        <input type="text" name="backup" maxlength="12" placeholder="形如 A1B2-C3D4">
                        <div class="dbmv-tip" style="margin-top:4px">剩余 <?= dbm_totp_backup_left() ?> 个可用，每个只能用一次。</div>
                    </div>
                </div>
            <?php endif; ?>
            <div class="form-row">
                <label>信任设备</label>
                <div class="ctrl">
                    <label class="dbmv-ck chk"><input type="checkbox" name="trust" value="1"> <span>信任此设备 <?= DBM_TRUST_DAYS ?> 天（本机免重复验证）</span></label>
                    <div class="dbmv-tip">共用电脑请勿勾选。危险 SQL、删除、回滚等敏感操作仍会要求临时验证。</div>
                </div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl">
                    <button type="submit">验证并进入</button>
                    <?php if ($useTotp && dbm_totp_backup_left() > 0): ?>
                        <a href="javascript:;" id="lnkBackup" class="dbmv-tip" style="margin-left:10px" onclick="switchBackup(true)">用备用恢复码验证</a>
                        <a href="javascript:;" id="lnkCode" class="dbmv-tip" style="margin-left:10px;display:none" onclick="switchBackup(false)">改用动态口令</a>
                    <?php endif; ?>
                </div>
            </div>
        </form>
        <div class="dbmv-tip">
            验证通过后 <?= (int)(dbm_guard_ttl() / 60) ?> 分钟内有效；连续输错 5 次将锁定 15 分钟。
            <?php if (!$useTotp): ?>
                <br>建议到「安全设置」启用<strong>动态口令（TOTP）</strong>：用手机验证器每 30 秒生成一次性口令，比固定的 6 位安全码更难被偷看或猜测。
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="dbmv-foot dbmv-tip">
        <strong>忘记<?= $useTotp ? '动态口令' : '安全码' ?>怎么办？</strong>
        <ol class="dbmv-steps">
            <li>用服务器文件管理器打开数据库文件 <code>db/badminton.db</code>（或任意 SQLite 客户端）；</li>
            <li>删除 <code>web_setting</code> 表中 <code>skey = '<?= $useTotp ? 'dbm_totp_secret' : 'dbm_sec_code' ?>'</code> 的那一行<?= $useTotp ? '（要连备用恢复码一并作废，再删 <code>dbm_totp_codes</code>）' : '' ?>；</li>
            <li>重新打开本页，即会回到「首次设置安全码」流程。</li>
        </ol>
        <div style="margin-top:8px">
            <a href="<?= site_url('admin/index.php') ?>">返回后台首页</a>
            &nbsp;|&nbsp;
            <a href="<?= site_url('admin/logout.php') ?>">退出登录</a>
        </div>
    </div>
    <div class="footer">羽毛球培训管理系统 · 数据库管理二次验证 · <?= xclean(app_ver_text()) ?></div>
</div>
<script>
// 前端基础校验（服务端仍会再校验一次）
function checkVerify(f) {
    if (!f.password.value) { alert('请输入管理员登录密码'); return false; }
    var m = f.mode ? f.mode.value : 'code';
    if (m === 'backup') {
        if (!(f.backup && f.backup.value.trim())) { alert('请输入备用恢复码'); return false; }
    } else if (!/^\d{6}$/.test((f.code.value || '').trim())) {
        alert('口令为 6 位数字'); return false;
    }
    return true;
}
// 动态口令 / 备用恢复码 两种方式切换
function switchBackup(on) {
    var rc = document.getElementById('rowCode'), rb = document.getElementById('rowBackup');
    if (!rc || !rb) return;
    rb.style.display = on ? '' : 'none';
    rc.style.display = on ? 'none' : '';
    var lc = document.getElementById('lnkCode'), lb = document.getElementById('lnkBackup');
    if (lc) lc.style.display = on ? '' : 'none';
    if (lb) lb.style.display = on ? 'none' : '';
    var mi = document.querySelector('input[name="mode"]');
    if (mi) mi.value = on ? 'backup' : 'code';
}
function checkSetup(f) {
    if (!f.password.value) { alert('请输入管理员登录密码'); return false; }
    if (!/^\d{6}$/.test(f.code.value)) { alert('安全码必须是 6 位数字'); return false; }
    if (f.code.value !== f.code2.value) { alert('两次输入的安全码不一致'); return false; }
    return true;
}
</script>
</body>
</html>
