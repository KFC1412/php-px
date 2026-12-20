<?php
// 管理员登录页 - 仅显示登录表单与提示信息
// 登录处理在 login_do.php 中执行
require_once __DIR__ . '/../auth.php';

// 已登录直接跳转后台首页
if (is_admin_logged_in()) {
    header('Location: ' . site_url('admin/index.php'));
    exit;
}

// 取上一次提交的提示信息（来自login_do跳回）
$limit = check_login_limit('admin_' . ($_SERVER['REMOTE_ADDR'] ?? ''));
// 被锁定的提示是运行时算出来的（含剩余分钟数），不走注册表
$msgHtml = $limit['ok']
    ? msg_html('admin.login')
    : msg_html('admin.login', ['text' => $limit['msg'], 'class' => 'warn']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>管理员登录 - 羽毛球培训管理系统</title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
</head>
<body>
<div class="login-wrap">
    <h1>管理员登录</h1>
<?= msg_html('admin.login') ?>
    <?php if (!$limit['ok']): ?>
        <div class="msg warn"><?= xclean($limit['msg']) ?></div>
    <?php else: ?>
    <form action="<?= site_url('admin/login_do.php') ?>" method="post" autocomplete="off" onsubmit="return checkForm()">
        <?= csrf_field() ?>
        <div class="form-row">
            <label>账号</label>
            <div class="ctrl"><input type="text" name="username" id="username" maxlength="32" required></div>
        </div>
        <div class="form-row">
            <label>密码</label>
            <div class="ctrl"><input type="password" name="password" id="password" maxlength="64" required></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">登录</button></div>
        </div>
    </form>
    <?php endif; ?>
    <!-- 返回前台首页：放在登录框下方，锁定状态下也可点击 -->
    <div class="btnbar" style="margin-top:14px;text-align:center">
        <a href="<?= site_url('index.php') ?>" class="btn gray" title="返回网站首页">返回首页</a>
    </div>
    <div class="footer">羽毛球培训管理系统 · 后台管理 · <?= xclean(app_ver_text()) ?></div>
</div>
<script src="<?= site_url('static/js/protect.js') ?>"></script>
<script>
// 前端校验：非空+长度限制
function checkForm() {
    var u = document.getElementById('username').value.trim();
    var p = document.getElementById('password').value;
    if (u.length < 3) { alert('账号至少3个字符'); return false; }
    if (p.length < 6) { alert('密码至少6位'); return false; }
    return true;
}
</script>
</body>
</html>
