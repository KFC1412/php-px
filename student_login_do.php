<?php
// 学员登录处理 - 仅接收POST，校验后跳转
require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('student_login.php'));
    exit;
}

csrf_check();

// 防暴力破解：基于IP+手机号双重锁定
$phone = v_post('phone');
$password = v_post('password', '', false);
$lockKey = 'student_' . ($_SERVER['REMOTE_ADDR'] ?? '') . '_' . $phone;

// 失败跳转时保留回跳地址，避免用户输错密码后丢失来源页
$backPath  = safe_back_path(v_post('back', '', false));
$backQuery = $backPath !== '' ? '&back=' . urlencode($backPath) : '';

$limit = check_login_limit($lockKey);
if (!$limit['ok']) {
    header('Location: ' . site_url('student_login.php?msg=lock' . $backQuery));
    exit;
}
// 账号维度限流（落库），手机号被反复试错时即使换 IP 也会被锁
$guard = login_guard_check('student', $phone);
if (!$guard['ok']) {
    header('Location: ' . site_url('student_login.php?msg=lock' . $backQuery));
    exit;
}

// 后端校验手机号格式与密码长度
if (!v_all([v_phone($phone), v_blen($password, 6, 0)])) {
    record_login_fail($lockKey);
    login_guard_fail('student', $phone);
    header('Location: ' . site_url('student_login.php?msg=err' . $backQuery));
    exit;
}

// 查询学员账号
$pdo = db();
$stmt = $pdo->prepare("SELECT id, name, phone, password, status FROM student WHERE phone = ? LIMIT 1");
$stmt->execute([$phone]);
$stu = $stmt->fetch();

// 账号不存在或密码错误或账号已禁用
if (!$stu || !password_verify($password, $stu['password']) || (int)$stu['status'] !== 1) {
    record_login_fail($lockKey);
    login_guard_fail('student', $phone);
    header('Location: ' . site_url('student_login.php?msg=err' . $backQuery));
    exit;
}

// 登录成功
clear_login_fail($lockKey);
login_guard_clear('student', $phone);
student_login_ok([
    'id'    => $stu['id'],
    'name'  => $stu['name'],
    'phone' => $stu['phone'],
]);

// 跳转：优先回到来源页（扫码签到等），否则学员中心首页
$backUrl = back_to_url(v_post('back', '', false));
header('Location: ' . ($backUrl !== '' ? $backUrl : site_url('student/index.php')));
exit;
