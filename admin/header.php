<?php
// 管理员后台公共头部 - 强制登录校验+左侧菜单+顶部导航
require_once __DIR__ . '/../auth.php';
require_admin_login();
$admin = current_admin();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$nav = [
    'index.php'          => '仪表盘',
    'coach.php'           => '教练管理',
    'course.php'          => '课程管理',
    'student.php'         => '学员管理',
    'court.php'           => '场地管理',
    'schedule.php'        => '排课管理',
    'schedule_template.php' => '排课模板',
    'leave.php'           => '请假审核',
    'contract.php'        => '合同管理',
    'finance.php'         => '财务管理',
    'coach_settle.php'    => '课酬结算',
    'lesson_log.php'      => '课时流水',
    'report.php'          => '经营报表',
    'alert.php'           => '流失预警',
    'operation_log.php'   => '操作日志',
    'mail.php'            => '邮件通知',
    'site_config.php'     => '基础信息',
    'web_config.php'      => '内容配置',
    'message_admin.php'   => '留言管理',
    'trial_admin.php'     => '体验预约',
    'backup.php'          => '数据库备份',
    'supabase.php'        => '云端同步',
    'db_admin.php'        => '数据库管理',
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title><?= isset($pageTitle) ? xclean($pageTitle) : '后台管理' ?> - <?= xclean($_siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
<style>
/* 后台布局：左侧菜单+右侧内容 */
.admin-layout { display: table; width: 100%; table-layout: fixed; }
.admin-side  { display: table-cell; width: 140px; vertical-align: top; background: #1a1a1a; }
.admin-side a { display: block; color: #fff; padding: 10px 12px; border-bottom: 1px solid #333; font-size: 13px; }
.admin-side a:hover, .admin-side a.active { background: #1565c0; text-decoration: none; }
.admin-main  { display: table-cell; vertical-align: top; padding: 0 12px; }

/* 菜单开关：仅小屏出现 */
.nav-toggle { display: none; }

/* ---------- 移动端：侧边菜单收进抽屉 ----------
   原先小屏是把 16 个菜单项横排成好几行，既占屏幕又容易误点，
   改为「一条按钮 + 展开/收起」，默认收起，点开才是完整菜单。 */
@media (max-width: 768px) {
    .admin-layout { display: block; }
    .admin-main { display: block; width: 100%; padding: 0; }
    .admin-main .wrap { padding: 8px; }

    .nav-toggle {
        display: block;
        width: 100%;
        text-align: left;
        background: #2b2b2b;
        color: #fff;
        border: none;
        border-bottom: 1px solid #444;
        padding: 11px 14px;
        font-size: 14px;
        cursor: pointer;
    }
    .nav-toggle:active { background: #1565c0; }

    .admin-side { display: none; width: 100%; }
    .admin-side.open { display: block; }
    .admin-side a { padding: 12px 14px; font-size: 14px; }

    /* 顶部条：账号与退出按钮在小屏上也排一行 */
    .topbar { padding: 0 10px; }
    .topbar .logo { font-size: 14px; }
}
</style>
</head>
<body>
<div class="topbar">
    <div class="wrap" style="display:table;width:100%;table-layout:fixed">
        <span class="logo">后台管理 · <?= xclean($admin['realname'] ?: $admin['username']) ?></span>
        <span class="menu">
            <a href="<?= site_url('index.php') ?>" target="_blank">查看前台</a>
            <a href="<?= site_url('admin/logout.php') ?>" style="color:#ffd54f">退出</a>
        </span>
    </div>
</div>
<div class="wrap" style="padding:0;">
<div class="admin-layout">
<button type="button" class="nav-toggle" id="navToggle" aria-controls="adminSide" aria-expanded="false">展开菜单</button>
<div class="admin-side" id="adminSide">
    <?php foreach ($nav as $f => $label): ?>
        <a href="<?= site_url('admin/' . $f) ?>" class="<?= $f===$cur?'active':'' ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>
<script>
// 小屏抽屉菜单：默认收起，点开才展开；点完菜单项自动收起，避免挡住内容
(function () {
    var btn  = document.getElementById('navToggle');
    var side = document.getElementById('adminSide');
    if (!btn || !side) return;

    function isNarrow() { return window.matchMedia('(max-width: 768px)').matches; }
    function setOpen(open) {
        side.classList.toggle('open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.textContent = open ? '收起菜单' : '展开菜单';
    }
    btn.addEventListener('click', function () { setOpen(!side.classList.contains('open')); });
    side.addEventListener('click', function (e) {
        if (isNarrow() && e.target && e.target.tagName === 'A') setOpen(false);
    });
    // 从窄屏放大到宽屏时，清掉抽屉状态，避免菜单被 .open 影响
    window.addEventListener('resize', function () { if (!isNarrow()) setOpen(false); });
})();
</script>
<div class="admin-main">
<div class="wrap">
