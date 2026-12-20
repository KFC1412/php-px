<?php
// 学员中心公共头部 - 强制登录校验+顶部导航
require_once __DIR__ . '/../auth.php';
require_student_login();                // 未登录直接跳转登录页
$stu = current_student();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '阳光羽毛球培训中心';
$nav = [
    'index.php'      => '中心首页',
    'scan.php'       => '扫一扫',
    'my_schedule.php'=> '我的课表',
    'makeup.php'     => '申请补课',
    'my_finance.php' => '缴费记录',
    'my_statement.php' => '对账单',
    'my_contract.php'=> '我的合同',
    'my_eval.php'    => '成长档案',
    'my_notice.php'  => '站内通知',
    'profile.php'    => '个人资料',
];
// 顶部未读消息数（红点）
$pdo = db();
$unread = $pdo->prepare("SELECT COUNT(*) FROM notice_user WHERE student_id=? AND is_read=0");
$unread->execute([$stu['id']]);
$unreadCnt = (int)$unread->fetchColumn();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title><?= isset($pageTitle) ? xclean($pageTitle) : '学员中心' ?> - <?= xclean($_siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
</head>
<body>
<div class="topbar">
    <div class="wrap" style="display:table;width:100%;table-layout:fixed">
        <span class="logo"><?= xclean($_siteName) ?> · 学员中心 · <?= xclean($stu['name']) ?></span>
        <span class="menu">
            <?php foreach ($nav as $f => $label): ?>
                <a href="<?= site_url('student/' . $f) ?>" style="<?= $f===$cur?'color:#ffd54f;font-weight:bold':'' ?>">
                    <?= $label ?>
                    <?php if ($f === 'my_notice.php' && $unreadCnt > 0): ?>
                        <span style="background:#c62828;color:#fff;border-radius:50%;padding:0 5px;font-size:11px;margin-left:2px;"><?= $unreadCnt ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
            <a href="<?= site_url('student/logout.php') ?>" style="color:#ffd54f">退出</a>
        </span>
    </div>
</div>
<div class="wrap">
