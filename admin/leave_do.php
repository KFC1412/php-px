<?php
// 请假审核处理（后台入口）—— 通过 / 驳回
// 审核规则本身全部在 lib/leave_audit.php 里（与教练端共用同一实现，避免两边规则漂移）
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/leave_audit.php';
$pdo = db();
$admin = current_admin();

// 请假规则配置（POST）：规则属请假业务，归本页面处理
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    if (v_post('act', '', false) !== 'policy') {
        header('Location: ' . site_url('admin/leave.php?msg=err'));
        exit;
    }
    require_once __DIR__ . '/../lib/leave_policy.php';
    [$ok, $msg] = policy_save($pdo, [
        'monthly_quota' => v_post_int('monthly_quota'),
        'ahead_hours'   => v_post_int('ahead_hours'),
        'makeup_days'   => v_post_int('makeup_days', 30),
    ], (string)$admin['username']);
    header('Location: ' . site_url('admin/leave.php?msg=' . ($ok ? 'policyok' : 'err')));
    exit;
}

$act = v_get('act', '', false);
$id = v_get_int('id');
if (!v_all([v_in($act, ['pass', 'reject']), $id > 0])) {
    header('Location: ' . site_url('admin/leave.php?msg=err'));
    exit;
}
csrf_check_get();   // GET 审核操作统一 CSRF 强校验

$r = leave_audit($pdo, $id, $act, (string)$admin['username']);
if (!$r['ok']) {
    header('Location: ' . site_url('admin/leave.php?msg=err'));
    exit;
}

header('Location: ' . site_url('admin/leave.php?msg=' . ($act === 'pass' ? 'pass' : 'reject')));
exit;
