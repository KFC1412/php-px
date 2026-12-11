<?php
// 学员个人资料处理 - 保存基本资料（性别/出生日期/级别）与修改密码
require_once __DIR__ . '/../auth.php';
require_student_login();
$stu = current_student();
$act = v_get('act', '', false);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('student/profile.php'));
    exit;
}
csrf_check();

// ---------- 保存基本资料（自助填写性别 / 出生日期 / 级别） ----------
// ⚠️ 只允许改这三项：姓名与手机号是登录凭据，由机构维护，不在本入口的可写范围内。
//    入库的只有出生日期，**年龄不入库**（每次按当天现算，见 lib/profile.php）。
if ($act === 'info') {
    $gRaw     = v_post('gender', '', false);
    $birthday = trim(v_post('birthday', '', false));
    $level    = trim(v_post('level', '', false));
    // 邮箱：本人可自助填写/修改（用于接收合同、课时、排课通知）；空=不接收
    $email    = email_norm(v_post('email', '', false));

    // 只要传了就必须合法（性别不在白名单、出生日期是未来/不存在的日子、级别超长 → 一律拒绝）
    $ok = ($gRaw === '' || v_in($gRaw, ['0', '1', '2']))
       && profile_birthday_ok($birthday)
       && mb_strlen($level, 'UTF-8') <= LEVEL_MAX_LEN;
    if (!$ok) {
        header('Location: ' . site_url('student/profile.php?msg=infoerr'));
        exit;
    }
    if (!email_ok($email)) {
        header('Location: ' . site_url('student/profile.php?msg=infoemail'));
        exit;
    }
    $gender = $gRaw === '' ? GENDER_UNKNOWN : (int)$gRaw;

    $pdo = db();
    $pdo->prepare("UPDATE student SET gender=?, birthday=?, level=?, email=?, updated_at=? WHERE id=?")
        ->execute([$gender, $birthday, $level, $email, date('Y-m-d H:i:s'), $stu['id']]);
    log_operation('学员修改资料', '学员ID=' . $stu['id'] . ' 姓名=' . $stu['name']
        . ' 性别=' . gender_text($gender)
        . ' 出生日期=' . ($birthday === '' ? '未填' : $birthday)
        . ' 级别=' . ($level === '' ? '未填' : $level)
        . ' 邮箱=' . ($email === '' ? '未填' : $email));
    header('Location: ' . site_url('student/profile.php?msg=infook'));
    exit;
}

// ---------- 修改密码 ----------
$old = v_post('old_pwd', '', false);
$new = v_post('new_pwd', '', false);
$new2 = v_post('new_pwd2', '', false);

// 后端校验（规则见 lib/validator.php）
if (!v_all([v_blen($old, 6, 0), v_blen($new, 6, 32), $new === $new2, $new !== $old])) {
    header('Location: ' . site_url('student/profile.php?msg=err'));
    exit;
}

// 校验原密码
$pdo = db();
$stmt = $pdo->prepare("SELECT password FROM student WHERE id=?");
$stmt->execute([$stu['id']]);
$hash = $stmt->fetchColumn();
if (!$hash || !password_verify($old, $hash)) {
    header('Location: ' . site_url('student/profile.php?msg=err'));
    exit;
}

// 更新新密码（password_hash自动加盐）
$newHash = password_hash($new, PASSWORD_DEFAULT);
$stmt = $pdo->prepare("UPDATE student SET password=?, updated_at=? WHERE id=?");
$stmt->execute([$newHash, date('Y-m-d H:i:s'), $stu['id']]);

header('Location: ' . site_url('student/profile.php?msg=ok'));
exit;
