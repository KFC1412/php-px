<?php
// 家长端公共头部 - 强制登录校验 + 顶部导航（2026-12-10 新增）
require_once __DIR__ . '/../auth.php';
require_parent_login();
$pa  = current_parent();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '阳光羽毛球培训中心';
$nav = [
    'index.php'    => '孩子概览',
    'schedule.php' => '课表',
    'contract.php' => '合同',
    'notice.php'   => '通知',
    'review.php'   => '点评与档案',
];
// 未读通知红点
$pdo = db();
$unread = $pdo->prepare("SELECT COUNT(*) FROM notice_user WHERE student_id=? AND is_read=0");
$unread->execute([$pa['student_id']]);
$unreadCnt = (int)$unread->fetchColumn();

// 多孩切换：同一监护人手机号下有几个孩子就列几个（v13）
$kids = parent_kids($pdo, (int)$pa['student_id']);
$hasMulti = count($kids) > 1;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title><?= isset($pageTitle) ? xclean($pageTitle) : '家长端' ?> - <?= xclean($_siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
</head>
<body>
<div class="topbar">
    <div class="wrap" style="display:table;width:100%;table-layout:fixed">
        <span class="logo">家长端 · <?= xclean($pa['student_name']) ?><?= $pa['name'] !== '' ? '（' . xclean($pa['name']) . '）' : '' ?></span>
        <span class="menu">
            <?php if ($hasMulti): ?>
                <span style="display:inline-block;margin-right:8px">
                    <select onchange="if(this.value)location.href=this.value" style="font-size:12px;padding:2px 4px">
                        <?php foreach ($kids as $k): ?>
                            <option value="<?= site_url('parent/switch.php?sid=' . (int)$k['id']) ?>"
                                <?= (int)$k['id'] === (int)$pa['student_id'] ? 'selected' : '' ?>>切换孩子：<?= xclean($k['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </span>
            <?php endif; ?>
            <?php foreach ($nav as $f => $label): ?>
                <a href="<?= site_url('parent/' . $f) ?>" style="<?= $f === $cur ? 'color:#ffd54f;font-weight:bold' : '' ?>">
                    <?= $label ?>
                    <?php if ($f === 'notice.php' && $unreadCnt > 0): ?>
                        <span style="background:#c62828;color:#fff;border-radius:50%;padding:0 5px;font-size:11px;margin-left:2px;"><?= $unreadCnt ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
            <a href="<?= site_url('parent/logout.php') ?>" style="color:#ffd54f">退出</a>
        </span>
    </div>
</div>
<div class="wrap">