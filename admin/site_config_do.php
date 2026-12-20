<?php
// 网站基础信息配置处理 - 保存提交的配置项
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/site_config.php'));
    exit;
}
csrf_check();   // POST统一CSRF校验

// 允许更新的字段白名单
$allow = [
    'site_name', 'site_slogan', 'site_keywords', 'site_description',
    'contact_phone', 'contact_email', 'contact_qq', 'contact_wechat',
    'contact_address', 'business_hours', 'icp', 'copyright', 'logo_url',
    // 资质与合规公示（合同/服务协议/收费公示/页脚共用一份，见 lib/legal.php）
    'legal_license', 'legal_credit_code', 'legal_rep', 'legal_supervisor',
    'legal_supervisor_phone', 'legal_complaint_phone', 'legal_account',
    'legal_bank', 'legal_insurance', 'legal_terms_ver', 'legal_terms_date',
];
// 字段长度限制（防止超长内容）
$lenLimit = [
    'site_name'        => 50,
    'site_slogan'      => 100,
    'site_keywords'    => 200,
    'site_description' => 500,
    'contact_phone'    => 30,
    'contact_email'    => 50,
    'contact_qq'       => 20,
    'contact_wechat'   => 30,
    'contact_address'  => 200,
    'business_hours'   => 100,
    'icp'              => 50,
    'copyright'        => 200,
    'logo_url'         => 255,
    'legal_license'    => 60,
    'legal_credit_code'=> 30,
    'legal_rep'        => 30,
    'legal_supervisor' => 80,
    'legal_supervisor_phone' => 40,
    'legal_complaint_phone'  => 40,
    'legal_account'    => 60,
    'legal_bank'       => 80,
    'legal_insurance'  => 80,
    'legal_terms_ver'  => 20,
    'legal_terms_date' => 20,
];
$now = date('Y-m-d H:i:s');
$cnt = 0;
foreach ($allow as $k) {
    // ⚠️ 只处理本次表单真正提交的字段。
    // 配置页有「网站基础信息」和「资质与合规公示」两个独立表单，都 POST 到本文件；
    // 之前无条件遍历 $allow 会把本次没提交的字段写成空字符串 ——
    // 保存合规公示那一张表，就把站点名称、联系电话、ICP 备案号等 13 项全清空了。
    if (!array_key_exists($k, $_POST)) {
        continue;
    }
    $v = v_post($k);
    // 长度校验
    if (!v_len($v, 0, $lenLimit[$k])) {
        header('Location: ' . site_url('admin/site_config.php?msg=err'));
        exit;
    }
    // 邮箱字段额外格式校验
    if ($k === 'contact_email' && $v !== '' && !v_email($v)) {
        header('Location: ' . site_url('admin/site_config.php?msg=err'));
        exit;
    }
    // 使用 UPSERT 语法：键已存在则更新，否则插入
    $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,COALESCE((SELECT remark FROM web_setting WHERE skey=?),''),?)
                   ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
        ->execute([$k, $v, $k, $now]);
    $cnt++;
}

log_operation('网站配置修改', "保存 {$cnt} 项网站基础信息配置");
// 配置读的是请求内缓存，这里先丢掉，避免本请求后续代码（如审计比对）拿到旧值
if (function_exists('site_config_forget')) site_config_forget();
header('Location: ' . site_url('admin/site_config.php?msg=ok'));
exit;
