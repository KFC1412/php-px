<?php
// 税务申报 - 表单处理入口
// 仅接受 POST；所有金额均由服务端按 finance 流水重新测算，不信任前端提交的数值
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/tax.php';
require_admin_login();

// 仅允许 POST，GET 一律回列表页
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . site_url('admin/tax.php'));
    exit;
}

// CSRF 校验：本文件是最后一个漏网的写操作端口（此前全站 csrf_check 是空实现，现已恢复真实校验）
csrf_check();

$pdo = db();
$act = (string)($_POST['act'] ?? '');
$admin = current_admin();

// 从表单拼出所属期：月度取 YYYY-MM，季度取 YYYY-Qn
$periodType = (($_POST['period_type'] ?? 'month') === 'quarter') ? 'quarter' : 'month';
if ($periodType === 'month') {
    $period = trim((string)($_POST['period_month'] ?? ''));
} else {
    $period = trim((string)($_POST['period_year'] ?? '')) . '-Q' . (int)($_POST['period_quarter'] ?? 0);
}

// 统一跳转：带回提示码与所属期，便于用户继续查看
$back = 'admin/tax.php?msg=';

// ---------------- 保存税务设置 ----------------
if ($act === 'settings') {
    tax_config_save($pdo, $_POST);
    log_operation('税务设置', '修改税务申报参数');
    header('Location: ' . site_url($back . 'setok'));
    exit;
}

// ---------------- 测算并保存申报台账 ----------------
if ($act === 'save') {
    $p = tax_period($periodType, $period);
    if ($p === null) {
        header('Location: ' . site_url($back . 'err'));
        exit;
    }
    $cfg = tax_config($pdo);
    // 一般纳税人可录入进项税额与上期留抵；小规模忽略这两个值
    $inputTax = ($cfg['taxpayer_type'] === 'general') ? (float)($_POST['input_tax'] ?? 0) : 0;
    $carryIn  = ($cfg['taxpayer_type'] === 'general') ? (float)($_POST['carry_in'] ?? 0) : 0;
    // 服务端重新测算，防止前端篡改金额
    $calc = tax_calc($pdo, $cfg, $periodType, $period, $inputTax, $carryIn);
    if (empty($calc['ok'])) {
        header('Location: ' . site_url($back . 'err'));
        exit;
    }
    // 备注限制长度，避免超长文本
    $calc['remark'] = mb_substr(trim((string)($_POST['remark'] ?? '')), 0, 200, 'UTF-8');
    tax_return_save($pdo, $calc, (string)($admin['realname'] ?: $admin['username']));
    log_operation('税务申报', '保存申报台账：' . $calc['period_label'] . '，税费合计 ' . number_format($calc['total_tax'], 2) . ' 元');
    // 回跳时带上刚保存的所属期，便于继续查看同一期数据
    if ($periodType === 'month') {
        $backQuery = '&period_type=month&period_month=' . urlencode($period);
    } else {
        $backQuery = '&period_type=quarter&period_year=' . (int)($_POST['period_year'] ?? 0)
                   . '&period_quarter=' . (int)($_POST['period_quarter'] ?? 0);
    }
    header('Location: ' . site_url($back . 'saveok' . $backQuery));
    exit;
}

// ---------------- 更新申报状态 ----------------
if ($act === 'status') {
    $id = (int)($_POST['id'] ?? 0);
    $status = (int)($_POST['status'] ?? 0);
    $declareNo = mb_substr(trim((string)($_POST['declare_no'] ?? '')), 0, 60, 'UTF-8');
    if ($id <= 0 || !tax_return_get($pdo, $id)) {
        header('Location: ' . site_url($back . 'err'));
        exit;
    }
    tax_return_set_status($pdo, $id, $status, $declareNo);
    log_operation('税务申报', '更新申报状态：记录#' . $id . ' → ' . tax_status_text($status));
    header('Location: ' . site_url($back . 'stateok'));
    exit;
}

// ---------------- 删除申报台账 ----------------
if ($act === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    $row = $id > 0 ? tax_return_get($pdo, $id) : null;
    if (!$row) {
        header('Location: ' . site_url($back . 'err'));
        exit;
    }
    tax_return_delete($pdo, $id);
    log_operation('税务申报', '删除申报台账：' . $row['period'] . '（记录#' . $id . '）');
    header('Location: ' . site_url($back . 'delok'));
    exit;
}

// 未识别的操作：回列表页
header('Location: ' . site_url('admin/tax.php'));
exit;
