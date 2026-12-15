<?php
/**
 * 合同「甲方经办人签名」处理端（仅 POST）
 * ---------------------------------------------------------------------------
 * 为什么单独一个文件：签名要保存 canvas 图片、要留痕 IP 与时间、还要重生成存证快照，
 * 直接塞进 contract_do.php 的 GET 动作里会把「一次点击」和「一次签名」混成同一件事。
 *
 * 语义：
 *   · 只允许对「已签署待确认(1)」「已生效(2)」的合同签 —— 乙方都还没签，甲方先签没有意义；
 *   · 姓名 + 手写笔迹 + 时间 三者齐全才算签完（见 lib/contract.php::contract_agency_signed()）；
 *   · 已生效的合同允许重签（笔迹写坏了/换了经办人），旧签名图不删，改动记进操作日志；
 *   · 签完立即重生成存证快照，让快照里同时含双方签名要素。
 */
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();
$admin = current_admin();

$back = function (int $id, string $msg) {
    return site_url('admin/contract_view.php?id=' . $id . '&msg=' . $msg);
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/contract.php'));
    exit;
}
csrf_check();

$id      = v_post_int('id');
$name    = trim(v_post('agency_name', '', false));
$signRaw = (string)v_post('sign_data', '', false);

if ($id <= 0) {
    header('Location: ' . site_url('admin/contract.php'));
    exit;
}

$stmt = $pdo->prepare("SELECT c.*, s.name AS stu_name FROM contract c LEFT JOIN student s ON s.id=c.student_id WHERE c.id=?");
$stmt->execute([$id]);
$c = $stmt->fetch();
if (!$c) {
    header('Location: ' . site_url('admin/contract.php?msg=err'));
    exit;
}
// 只有乙方签过（1）或已生效（2）才允许甲方签；待签(0)/作废(3) 一律拒绝
if (!in_array((int)$c['status'], [1, 2], true)) {
    header('Location: ' . $back($id, 'agencerr'));
    exit;
}
// 姓名 2～20 字（与乙方签署同口径），且不允许纯数字/纯符号
if (!v_len($name, 2, 20) || !preg_match('/[\x{4e00}-\x{9fa5}A-Za-z]/u', $name)) {
    header('Location: ' . $back($id, 'agencyname'));
    exit;
}
if ($signRaw === '') {
    header('Location: ' . $back($id, 'agencypad'));
    exit;
}

try {
    $imgPath = contract_sign_save($signRaw, 'agency');
} catch (Throwable $e) {
    $imgPath = '';
}
if ($imgPath === '') {
    header('Location: ' . $back($id, 'agencypad'));
    exit;
}

$now = date('Y-m-d H:i:s');
$oldImg = (string)($c['agency_sign_image'] ?? '');
$pdo->prepare("UPDATE contract SET agency_sign_name=?, agency_sign_image=?, agency_sign_time=?, agency_sign_ip=?, updated_at=? WHERE id=?")
    ->execute([$name, $imgPath, $now, contract_ip(), $now, $id]);

// 签名后重生成存证快照：让快照同时含乙方签名与甲方经办人签名要素
$row = $c;
$row['agency_sign_name']  = $name;
$row['agency_sign_image'] = $imgPath;
$row['agency_sign_time']  = $now;
$snap = contract_snapshot_save($row, ['by' => '甲方签名 ' . ($admin['realname'] ?: $admin['username'])]);
if ($snap !== '') {
    $pdo->prepare("UPDATE contract SET sign_snapshot=? WHERE id=?")->execute([$snap, $id]);
}

log_operation('合同甲方经办人签名', '合同ID=' . $id . ' 编号=' . $c['no'] . ' 经办人=' . $name
    . ' 状态=' . (int)$c['status'] . ($oldImg !== '' ? '（覆盖旧签名 ' . $oldImg . '）' : '')
    . ' 操作账号=' . $admin['username'] . ' IP=' . contract_ip());

// 已生效的合同重签：告知学员（合同要素变更，家长有权知道）
if ((int)$c['status'] === 2) {
    notice_to_student((int)$c['student_id'], '合同签字信息已更新',
        '《' . $c['title'] . '》（编号 ' . $c['no'] . '）的甲方经办人签字已更新，可前往「我的合同」查看。', true);
}

header('Location: ' . $back($id, 'agencyok'));
exit;