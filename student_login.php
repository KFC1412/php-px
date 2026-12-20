<?php
// 学员登录入口页（前台访客可访问）
// 学员登录使用手机号+密码
require_once __DIR__ . '/auth.php';

// 已登录直接跳转学员中心
if (is_student_logged_in()) {
    $b = back_to_url((string)($_GET['back'] ?? ''));
    header('Location: ' . ($b !== '' ? $b : site_url('student/index.php')));
    exit;
}
// 登录后回跳地址（扫码签到等场景传入），随表单一起带给处理端
$backPath = safe_back_path((string)($_GET['back'] ?? ''));
$_siteName = site_config('site_name') ?: '阳光羽毛球培训中心';
$_logoUrl  = site_config('logo_url');

$lockKey = 'student_pub';
$limit = check_login_limit($lockKey);
// 被锁定的提示是运行时算出来的（含剩余分钟数），不走注册表
$msgHtml = $limit['ok']
    ? msg_html('student.login')
    : msg_html('student.login', ['text' => $limit['msg'], 'class' => 'warn']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>学员登录 - <?= xclean($_siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
</head>
<body>
<div class="topbar">
    <div class="wrap" style="display:table;width:100%;table-layout:fixed">
        <span class="logo">
            <?php if ($_logoUrl !== ''): ?>
                <img src="<?= xclean(img_url($_logoUrl)) ?>" alt="<?= xclean($_siteName) ?>" style="height:24px;vertical-align:middle">
            <?php else: ?>
                <?= xclean($_siteName) ?>
            <?php endif; ?>
        </span>
        <span class="menu"><a href="<?= site_url('index.php') ?>">返回首页</a></span>
    </div>
</div>

<div class="wrap">
<div class="login-wrap">
    <h1>学员登录</h1>
<?= msg_html('student.login') ?>
    <?php if ($limit['ok']): ?>
    <form action="<?= site_url('student_login_do.php') ?>" method="post" autocomplete="off" onsubmit="return checkForm()">
        <?= csrf_field() ?>
        <?php if ($backPath !== ''): ?><input type="hidden" name="back" value="<?= xclean($backPath) ?>"><?php endif; ?>
        <div class="form-row">
            <label>手机号</label>
            <div class="ctrl"><input type="tel" name="phone" id="phone" maxlength="11" required placeholder="11位手机号"></div>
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
    <div class="footer">忘记密码请联系教练或管理员重置 · <a href="<?= site_url('parent_login.php') ?>">家长入口 ›</a> · <?= xclean(app_ver_text()) ?></div>
</div>
</div>
<script src="<?= site_url('static/js/protect.js') ?>"></script>
<script>
// 前端校验：手机号必须为11位1开头，密码至少6位
function checkForm() {
    var p = document.getElementById('phone').value.trim();
    var pw = document.getElementById('password').value;
    var re = /^1[3-9]\d{9}$/;
    if (!re.test(p)) { alert('请输入正确的11位手机号'); return false; }
    if (pw.length < 6) { alert('密码至少6位'); return false; }
    return true;
}
</script>
</body>
</html>
