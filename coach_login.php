<?php
// 教练登录入口页（教练端第三套登录体系）
require_once __DIR__ . '/auth.php';
if (is_coach_logged_in()) {
    header('Location: ' . site_url('coach/index.php'));
    exit;
}
$_siteName = site_config('site_name') ?: '阳光羽毛球培训中心';
$lockKey = 'coach_pub';
$limit = check_login_limit($lockKey);
// 被锁定的提示是运行时算出来的（含剩余分钟数），不走注册表
$msgHtml = $limit['ok']
    ? msg_html('coach.login')
    : msg_html('coach.login', ['text' => $limit['msg'], 'class' => 'warn']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>教练登录 - <?= xclean($_siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
</head>
<body>
<div class="topbar">
    <div class="wrap" style="display:table;width:100%;table-layout:fixed">
        <span class="logo"><?= xclean($_siteName) ?></span>
        <span class="menu"><a href="<?= site_url('index.php') ?>">返回首页</a></span>
    </div>
</div>
<div class="wrap">
    <div class="card" style="max-width:400px;margin:40px auto;">
        <h2>教练登录</h2>
<?= msg_html('coach.login') ?>
        <form action="<?= site_url('coach_login_do.php') ?>" method="post" onsubmit="return checkLogin()">
            <?= csrf_field() ?>
            <div class="form-row">
                <label>手机号</label>
                <div class="ctrl"><input type="tel" name="phone" id="phone" maxlength="11" required placeholder="11位手机号" autofocus></div>
            </div>
            <div class="form-row">
                <label>密码</label>
                <div class="ctrl"><input type="password" name="password" id="password" maxlength="20" required></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit" style="width:100%">登录</button></div>
            </div>
        </form>
        <div style="color:#999;font-size:12px;text-align:center;margin-top:8px;">
            教练账号由管理员后台开通，如忘记密码请联系管理员重置
        </div>
    </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
<script src="<?= site_url('static/js/protect.js') ?>"></script>
<script>
function checkLogin() {
    var p = document.getElementById('phone').value.trim();
    var pwd = document.getElementById('password').value;
    if (!/^1[3-9]\d{9}$/.test(p)) { alert('请输入正确的11位手机号'); return false; }
    if (pwd.length < 6) { alert('密码至少6位'); return false; }
    return true;
}
</script>
