<?php
// 教练个人资料处理 - 保存基本资料（性别/出生日期/级别）与修改密码
require_once __DIR__ . '/../auth.php';
require_coach_login();
$cch = current_coach();     // ⚠️ 与 coach/leave_do.php 一致：先 require ../auth.php + require_coach_login()，
                            //    绝不 require header.php（header 会输出 HTML，之后 header('Location') 就失效了）
$act = v_get('act', '', false);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('coach/profile.php'));
    exit;
}
csrf_check();

// ---------- 保存基本资料（自助填写性别 / 出生日期 / 级别） ----------
// ⚠️ 只允许改这三项。任职类型（专职/兼职）、课时费、擅长项目等由管理员设定，
//    本入口不接受它们的字段 —— 即使请求里带了也不读、不写。
//    入库的只有出生日期，**年龄不入库**（每次按当天现算，见 lib/profile.php）。
if ($act === 'info') {
    $gRaw     = v_post('gender', '', false);
    $birthday = trim(v_post('birthday', '', false));
    $level    = trim(v_post('level', '', false));
    // 邮箱：本人可自助填写/修改（用于接收排课、请假审核等通知）；空=不接收
    $email    = email_norm(v_post('email', '', false));

    $ok = ($gRaw === '' || v_in($gRaw, ['0', '1', '2']))
       && profile_birthday_ok($birthday)
       && mb_strlen($level, 'UTF-8') <= LEVEL_MAX_LEN;
    if (!$ok) {
        header('Location: ' . site_url('coach/profile.php?msg=infoerr'));
        exit;
    }
    if (!email_ok($email)) {
        header('Location: ' . site_url('coach/profile.php?msg=infoemail'));
        exit;
    }
    $gender = $gRaw === '' ? GENDER_UNKNOWN : (int)$gRaw;

    $pdo = db();
    $pdo->prepare("UPDATE coach SET gender=?, birthday=?, level=?, email=?, updated_at=? WHERE id=?")
        ->execute([$gender, $birthday, $level, $email, date('Y-m-d H:i:s'), $cch['id']]);
    log_operation('教练修改资料', '教练ID=' . $cch['id'] . ' 姓名=' . $cch['name']
        . ' 性别=' . gender_text($gender)
        . ' 出生日期=' . ($birthday === '' ? '未填' : $birthday)
        . ' 级别=' . ($level === '' ? '未填' : $level)
        . ' 邮箱=' . ($email === '' ? '未填' : $email));
    header('Location: ' . site_url('coach/profile.php?msg=infook'));
    exit;
}

// ---------- 修改密码 ----------
$old = v_post('old_pwd', '', false);
$new = v_post('new_pwd', '', false);
$new2 = v_post('new_pwd2', '', false);

if (!v_all([v_blen($old, 6, 0), v_blen($new, 6, 32), $new === $new2, $new !== $old])) {
    header('Location: ' . site_url('coach/profile.php?msg=err'));
    exit;
}

$pdo = db();
$stmt = $pdo->prepare("SELECT password FROM coach WHERE id=?");
$stmt->execute([$cch['id']]);
$hash = $stmt->fetchColumn();
if (!$hash || !password_verify($old, $hash)) {
    header('Location: ' . site_url('coach/profile.php?msg=err'));
    exit;
}

$stmt = $pdo->prepare("UPDATE coach SET password=?, updated_at=? WHERE id=?");
$stmt->execute([password_hash($new, PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $cch['id']]);

header('Location: ' . site_url('coach/profile.php?msg=ok'));
exit;
