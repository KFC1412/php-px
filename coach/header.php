<?php
// 教练端公共头部 - 强制登录校验+顶部导航
require_once __DIR__ . '/../auth.php';
require_coach_login();
$cch = current_coach();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '阳光羽毛球培训中心';
$nav = [
    'index.php'       => '中心首页',
    'my_schedule.php' => '我的排课',
    'avail.php'       => '可排时段',
    'attendance.php'  => '签到点名',
    'my_students.php' => '我的学员',
    'leave.php'       => '学员请假',
    'review.php'      => '课后点评',
    'agreement.php'   => '合作协议',
    'profile.php'     => '个人资料',
    'my_statement.php'=> '课酬对账',
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title><?= isset($pageTitle) ? xclean($pageTitle) : '教练端' ?> - <?= xclean($_siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
</head>
<body>
<div class="topbar">
    <div class="wrap" style="display:table;width:100%;table-layout:fixed">
        <span class="logo"><?= xclean($_siteName) ?> · 教练端 · <?= xclean($cch['name']) ?></span>
        <span class="menu">
            <?php foreach ($nav as $f => $label): ?>
                <a href="<?= site_url('coach/' . $f) ?>" style="<?= $f===$cur?'color:#ffd54f;font-weight:bold':'' ?>"><?= $label ?></a>
            <?php endforeach; ?>
            <a href="<?= site_url('coach/logout.php') ?>" style="color:#ffd54f">退出</a>
        </span>
    </div>
</div>
<div class="wrap">
