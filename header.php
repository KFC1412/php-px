<?php
// 前台官网公共头部 - 顶部导航条
// 各前台页面 require 此文件即可复用导航
require_once __DIR__ . '/auth.php';
$cur = basename($_SERVER['SCRIPT_NAME']);   // 当前文件名高亮菜单
$_siteName    = site_config('site_name') ?: '阳光羽毛球培训中心';
$_siteSlogan  = site_config('site_slogan');
$_logoUrl     = site_config('logo_url');
$_keywords    = site_config('site_keywords');
$_description = site_config('site_description');
$nav = [
    'index.php'    => '首页',
    'course.php'   => '课程中心',
    'coach.php'    => '教练团队',
    'court.php'    => '场地介绍',
    'news.php'     => '新闻公告',
    'trial_book.php' => '体验预约',
    'contact.php'  => '联系我们',
];
// 顶部「登录入口」三个：学员 / 教练 / 管理员（管理员入口便于从官网直达后台）。
// ⚠️ 地址一律走 site_url()（出绝对地址，子目录部署才不会错）；
// ⚠️ 跳转类一律用 <a>，绝不能写成 <button>（<button> 会吞掉外层跳转，见 common.css 的 a > button 规则）；
// ⚠️ 这段说明写在 PHP 里而不是 HTML 注释里：HTML 注释会随页面发给浏览器，
//    用它出现过的字样做字符串断言会永远为真、鉴别力为零（本轮实测踩过）。
// 已登录时点它也没问题：登录页自身会跳回后台首页。
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<?php if ($_keywords !== ''): ?><meta name="keywords" content="<?= xclean($_keywords) ?>"><?php endif; ?>
<?php if ($_description !== ''): ?><meta name="description" content="<?= xclean($_description) ?>"><?php endif; ?>
<title><?= isset($pageTitle) ? xclean($pageTitle) : xclean($_siteName) ?></title>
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
        <span class="menu">
            <?php foreach ($nav as $f => $label): ?>
                <a href="<?= site_url($f) ?>" style="<?= $f === $cur ? 'color:#ffd54f;font-weight:bold' : '' ?>"><?= $label ?></a>
            <?php endforeach; ?>
            <a href="<?= site_url('student_login.php') ?>" style="color:#ffd54f">学员登录</a>
            <a href="<?= site_url('coach_login.php') ?>" style="color:#ffd54f">教练登录</a>
            <a href="<?= site_url('admin/login.php') ?>" style="color:#ffd54f">管理员登录</a>
        </span>
    </div>
</div>
<div class="wrap">
