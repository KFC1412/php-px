<?php
// 家长端登录处理（2026-12-10 新增）
// 校验链：POST → CSRF → 格式 → 账号维度限流 → 匹配「监护人手机 + 学员手机」→ 建会话
require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('parent_login.php'));
    exit;
}
csrf_check();

$gphone = v_post('gphone');
$sphone = v_post('sphone');
$backPath = safe_back_path(v_post('back', '', false));
$backQuery = $backPath !== '' ? '&back=' . urlencode($backPath) : '';
$to = function (string $msg) use ($backQuery) {
    return site_url('parent_login.php?msg=' . $msg . $backQuery);
};

// 账号维度限流：按「学员手机」计，防止有人拿同一号码反复试监护人手机
$guard = login_guard_check('parent', $sphone);
$limit = check_login_limit('parent_pub');
if (!$guard['ok'] || !$limit['ok']) {
    header('Location: ' . $to('lock'));
    exit;
}

if (!v_all([v_phone($gphone), v_phone($sphone)])) {
    login_guard_fail('parent', $sphone);
    header('Location: ' . $to('err'));
    exit;
}

$pdo = db();
$stmt = $pdo->prepare("SELECT id, name, phone, status, guardian_name, guardian_relation, guardian_phone
                         FROM student
                        WHERE phone = ? AND guardian_phone = ? AND guardian_phone <> ''
                        LIMIT 1");
$stmt->execute([$sphone, $gphone]);
$stu = $stmt->fetch();

if (!$stu) {
    login_guard_fail('parent', $sphone);
    // 区分「没登记监护人」和「号码对不上」，避免家长反复试
    $chk = $pdo->prepare("SELECT guardian_phone FROM student WHERE phone=? LIMIT 1");
    $chk->execute([$sphone]);
    $row = $chk->fetch();
    if (!$row || trim((string)$row['guardian_phone']) === '') {
        header('Location: ' . $to('none'));
    } else {
        header('Location: ' . $to('err'));
    }
    exit;
}

if ((int)$stu['status'] !== 1) {
    header('Location: ' . $to('stop'));
    exit;
}

clear_login_fail('parent_pub');
login_guard_clear('parent', $sphone);
parent_login_ok(['id' => (int)$stu['id'], 'name' => $stu['name']], (string)$stu['guardian_name']);

try {
    $pdo->prepare("INSERT INTO operation_log(admin_id,operate_type,content,created_at) VALUES(NULL,?,?,?)")
        ->execute(['家长登录', '学员=' . $stu['name'] . ' ID=' . $stu['id'] . ' 监护人=' . $stu['guardian_name']
            . ' IP=' . ($_SERVER['REMOTE_ADDR'] ?? ''), date('Y-m-d H:i:s')]);
} catch (PDOException $e) { }

$backUrl = back_to_url($backPath);
header('Location: ' . ($backUrl !== '' ? $backUrl : site_url('parent/index.php')));
exit;