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
];
$now = date('Y-m-d H:i:s');
$cnt = 0;
foreach ($allow as $k) {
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
header('Location: ' . site_url('admin/site_config.php?msg=ok'));
exit;
