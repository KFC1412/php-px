<?php
// 家长端登录入口（2026-12-10 新增）
// 登录凭据：监护人手机号 + 学员本人手机号。
// 为什么不用验证码：本系统没有短信通道，且这两个号码本来就是"家长才知道"的关联信息；
// 再加上账号维度限流（login_guard），足以挡住盲目尝试。
require_once __DIR__ . '/auth.php';

if (is_parent_logged_in()) {
    $b = back_to_url((string)($_GET['back'] ?? ''));
    header('Location: ' . ($b !== '' ? $b : site_url('parent/index.php')));
    exit;
}
$backPath = safe_back_path((string)($_GET['back'] ?? ''));
$_siteName = site_config('site_name') ?: '阳光羽毛球培训中心';
$_logoUrl  = site_config('logo_url');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title>家长入口 - <?= xclean($_siteName) ?></title>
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
    <h1>家长入口</h1>
<?= msg_html('parent.login') ?>
    <form action="<?= site_url('parent_login_do.php') ?>" method="post" autocomplete="off" onsubmit="return checkForm()">
        <?= csrf_field() ?>
        <?php if ($backPath !== ''): ?><input type="hidden" name="back" value="<?= xclean($backPath) ?>"><?php endif; ?>
        <div class="form-row">
            <label>监护人手机</label>
            <div class="ctrl"><input type="tel" name="gphone" id="gphone" maxlength="11" required placeholder="报名时登记的监护人手机号"></div>
        </div>
        <div class="form-row">
            <label>学员手机</label>
            <div class="ctrl"><input type="tel" name="sphone" id="sphone" maxlength="11" required placeholder="孩子账号绑定的手机号"></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">进入家长端</button></div>
        </div>
    </form>
    <div class="footer">
        家长端可查看孩子的课表、剩余课时、合同与通知，并可直接在线签署合同。<br>
        只有登记过监护人信息的学员才能用家长端 · <?= xclean(app_ver_text()) ?>
    </div>
</div>
</div>
<script src="<?= site_url('static/js/protect.js') ?>"></script>
<script>
function checkForm() {
    var re = /^1[3-9]\d{9}$/;
    if (!re.test(document.getElementById('gphone').value.trim())) { alert('请输入正确的监护人手机号'); return false; }
    if (!re.test(document.getElementById('sphone').value.trim())) { alert('请输入正确的学员手机号'); return false; }
    return true;
}
</script>
</body>
</html>