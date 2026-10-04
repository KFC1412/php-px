<?php
// 学员课时/流失预警 - 写操作处理（批量 / 单个发送提醒）
require_once __DIR__ . '/../auth.php';
require_admin_login();

$pdo = db();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('admin/alert.php'));
    exit;
}
csrf_check();
require_once __DIR__ . '/alert_lib.php';

$act      = v_post('act', '', false);
$lostDays = v_post_int('lost_days', 14);
$lowTh    = v_post_int('low', 5);
$idleDays = v_post_int('idle_days', 30);
$tag      = v_post('tag', '', false);
if (!v_in($tag, ['', 'owe', 'low', 'lost', 'idle'])) $tag = '';

/** 跳回预警页（保留阈值与筛选） */
function al_redirect(int $lostDays, int $lowTh, int $idleDays, string $tag, string $msg): void {
    $q = 'lost_days=' . $lostDays . '&low=' . $lowTh . '&idle_days=' . $idleDays
       . ($tag !== '' ? '&tag=' . urlencode($tag) : '') . '&msg=' . urlencode($msg);
    header('Location: ' . site_url('admin/alert.php?' . $q));
    exit;
}

// 同一提醒 7 天内不重复发给同一位学员，避免天天轰炸
const AL_DEDUPE_DAYS = 7;

$rows = alert_build($pdo, $lostDays, $lowTh, $idleDays);

try {
    // ---------- 单个学员 ----------
    $oneId = v_post_int('one_id');
    if ($oneId > 0) {
        if (!isset($rows[$oneId])) al_redirect($lostDays, $lowTh, $idleDays, $tag, 'err');
        $res = alert_notify($pdo, $rows[$oneId], AL_DEDUPE_DAYS);
        log_operation('预警提醒发送', '学员ID=' . $oneId . ' ' . $rows[$oneId]['name'] . ' 结果=' . $res);
        al_redirect($lostDays, $lowTh, $idleDays, $tag, $res === 'sent' ? 'sent' : 'dup');
    }

    // ---------- 勾选 / 当前列表全部 ----------
    if ($act === 'notify_all') {
        $targets = $tag === ''
            ? $rows
            : array_filter($rows, function ($r) use ($tag) { return in_array($tag, $r['tags'], true); });
    } elseif ($act === 'notify_selected') {
        $ids = v_post_ids('ids');
        if (!$ids) al_redirect($lostDays, $lowTh, $idleDays, $tag, 'none');
        $targets = [];
        foreach ($ids as $i) {
            if (isset($rows[$i])) $targets[$i] = $rows[$i];
        }
    } else {
        al_redirect($lostDays, $lowTh, $idleDays, $tag, 'err');
    }

    if (!$targets) al_redirect($lostDays, $lowTh, $idleDays, $tag, 'none');

    $sent = 0; $dup = 0;
    foreach ($targets as $r) {
        $res = alert_notify($pdo, $r, AL_DEDUPE_DAYS);
        if ($res === 'sent') $sent++; elseif ($res === 'dup') $dup++;
    }
    log_operation('预警提醒发送', '批量发送 ' . count($targets) . ' 人（实际发出 ' . $sent . '，' . $dup . ' 人因 7 天内已提醒而跳过）');
    al_redirect($lostDays, $lowTh, $idleDays, $tag, $dup > 0 ? 'dup' : 'sent');
} catch (PDOException $e) {
    al_redirect($lostDays, $lowTh, $idleDays, $tag, 'err');
}
