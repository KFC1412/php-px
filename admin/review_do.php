<?php
// 课后点评写操作：代填发布 / 移入回收站
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/review.php';
require_once __DIR__ . '/../lib/review_photo.php';
require_once __DIR__ . '/../lib/trash.php';
require_admin_login();
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) csrf_check(); else csrf_check_get();

$pdo = db();
$admin = current_admin();
$act = $isPost ? v_post('act', '', false) : v_get('act', '', false);

if ($act === 'submit' && $isPost) {
    $id = v_post_int('id');
    // 管理员代填：coachId=0 表示跳过「只能填自己」的归属校验
    [$ok, $msg] = review_submit($pdo, $id, v_post('content'), v_post('tags'), 0, (string)$admin['username']);
    if ($ok && review_photo_has_upload('photos')) {
        [$pok, $pmsg] = review_photo_upload($pdo, $id, 'photos', 'admin', 0, (string)$admin['username']);
        if (!$pok) {
            header('Location: ' . site_url('admin/review.php?msg=photoerr&err=' . rawurlencode('点评已代填，但照片上传失败：' . $pmsg)));
            exit;
        }
    }
    header('Location: ' . site_url('admin/review.php?msg=' . ($ok ? 'ok' : 'err')));
    exit;
}

if ($act === 'del') {
    [$ok] = trash_delete($pdo, 'lesson_review', v_get_int('id'), (string)$admin['username']);
    header('Location: ' . site_url('admin/review.php?msg=' . ($ok ? 'delok' : 'err')));
    exit;
}

// 低分跟进：填写结论（status=2）；也支持放回待跟进（status=1）
if ($act === 'follow' && $isPost) {
    $id = v_post_int('id');
    $status = v_post_int('status', 2);
    [$ok, $msg] = review_follow($pdo, $id, v_post('note'), (string)($admin['realname'] ?: $admin['username']), $status);
    header('Location: ' . site_url('admin/review.php?follow=1&msg=' . ($ok ? 'followok' : 'err')));
    exit;
}

header('Location: ' . site_url('admin/review.php'));
exit;