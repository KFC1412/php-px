<?php
// 系统模式开关处理
require_once __DIR__ . '/../auth.php';
require_admin_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/system_mode.php'));
    exit;
}
csrf_check();

$mode  = v_post('mode');
$pdo   = db();
$now   = date('Y-m-d H:i:s');

$setCfg = function (string $key, string $val, string $remark) use ($pdo, $now): void {
    $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)
                   ON CONFLICT(skey) DO UPDATE SET sval=excluded.sval, updated_at=excluded.updated_at")
        ->execute([$key, $val, $remark, $now]);
};

// ---------- 维护模式定时计划 ----------
if ($mode === 'maintenance_schedule') {
    $scheduled = v_post('scheduled') === '1' ? '1' : '0';
    $startRaw  = trim(v_post('start', '', false));
    $endRaw    = trim(v_post('end', '', false));
    // datetime-local 提交 "YYYY-MM-DDTHH:MM"，归一化存 "YYYY-MM-DD HH:MM"
    $norm = function (string $s): string {
        $s = str_replace('T', ' ', $s);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $s) && strtotime($s) !== false) return $s;
        return '';
    };
    $start = $norm($startRaw);
    $end   = $norm($endRaw);
    if ($start === '' || $end === '') {
        header('Location: ' . site_url('admin/system_mode.php?msg=err'));
        exit;
    }
    $setCfg('maintenance_scheduled', $scheduled, '维护模式定时计划启用');
    $setCfg('maintenance_start', $start, '维护开始时间');
    $setCfg('maintenance_end', $end, '维护结束时间');
    log_operation('维护模式定时计划', ($scheduled === '1' ? '已启用' : '已保存未启用')
        . '：' . $start . ' 至 ' . $end);
    header('Location: ' . site_url('admin/system_mode.php?msg=ok'));
    exit;
}

// ---------- 维护页自定义文案（标题 + 正文，留空即恢复默认） ----------
if ($mode === 'maintenance_text') {
    $titleRaw   = trim(v_post('title', '', false));
    $messageRaw = trim(v_post('message', '', false));
    // 前后端双重校验：表单 maxlength 是第一道，这里是第二道（超长直接拒绝，不截断静默丢数据）
    if (mb_strlen($titleRaw, 'UTF-8') > 50 || mb_strlen($messageRaw, 'UTF-8') > 500) {
        header('Location: ' . site_url('admin/system_mode.php?msg=err'));
        exit;
    }
    $setCfg('maintenance_title', $titleRaw, '维护页自定义标题（空=默认「系统维护中」）');
    $setCfg('maintenance_message', $messageRaw, '维护页自定义正文（空=默认，支持{site}占位符）');
    log_operation('维护页文案', '已保存：标题=' . ($titleRaw !== '' ? $titleRaw : '(默认)')
        . '，正文=' . ($messageRaw !== '' ? mb_substr($messageRaw, 0, 30, 'UTF-8') . (mb_strlen($messageRaw, 'UTF-8') > 30 ? '…' : '') : '(默认)'));
    header('Location: ' . site_url('admin/system_mode.php?msg=ok'));
    exit;
}

$value = v_post('value');
$value = ($value === '1') ? '1' : '0';

if (!in_array($mode, ['maintenance', 'debug'], true)) {
    header('Location: ' . site_url('admin/system_mode.php?msg=err'));
    exit;
}

$key = ($mode === 'maintenance') ? 'maintenance_mode' : 'debug_mode';
$label = ($mode === 'maintenance') ? '维护模式' : '调试模式';

$setCfg($key, $value, $label . '开关');

log_operation('系统模式切换', $label . ($value === '1' ? '已开启' : '已关闭'));

// 维护模式刚开启时，跳回登录页验证管理员仍可访问（防止把自己锁死）
if ($mode === 'maintenance' && $value === '1') {
    header('Location: ' . site_url('admin/index.php'));
    exit;
}

// 支持从数据库管理页的「单表重置」开关发起，完成后跳回来源页
if (v_post('back', '') === 'db_admin' && $mode === 'debug') {
    header('Location: ' . site_url('admin/db_admin.php?act=reset&msg=mode_ok'));
    exit;
}

header('Location: ' . site_url('admin/system_mode.php?msg=ok'));
exit;
