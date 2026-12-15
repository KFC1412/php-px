<?php
// 合同与协议统一入口：合同管理 / 合同模板 / 教练协议 三个标签页
require_once __DIR__ . '/../auth.php';
require_admin_login();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '合同与协议';
require_once __DIR__ . '/header.php';

$tab = $_GET['tab'] ?? 'contract';
$hubTabs = [
    'contract'  => ['合同管理', 'contract.php'],
    'template'  => ['合同模板', 'contract_template.php'],
    'agreement' => ['教练协议', 'coach_agreement.php'],
];
$hubActive = in_array($tab, array_keys($hubTabs), true) ? $tab : 'contract';
$hubTitle = '合同与协议';
require __DIR__ . '/_hub.php';
require __DIR__ . '/footer.php';
