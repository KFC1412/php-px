<?php
// 体验课预约处理 - 接收POST，写入trial_book表
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/legal.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('trial_book.php'));
    exit;
}
csrf_check();

// 同意条款：前端勾选只是防手滑，后端必须再判一次（未勾选一律不受理）
// 体验课面向未成年人，另需监护人确认（未满18周岁由监护人代为提交）
if (!legal_consent_ok() || !legal_guardian_ok()) {
    header('Location: ' . site_url('trial_book.php?msg=agree'));
    exit;
}

// 后端校验（规则见 lib/validator.php）
$name = v_post('name');
$phone = v_post('phone');
$courseId = v_post_int('course_id');
$bookTime = v_post('book_time');
$remark = v_post('remark');

if (!v_all([v_name($name), v_phone($phone), v_len($bookTime, 2, 50), v_len($remark, 0, 200)])) {
    header('Location: ' . site_url('trial_book.php?msg=err'));
    exit;
}

// 若指定课程则校验课程存在
$pdo = db();
if ($courseId > 0) {
    $cnt = $pdo->prepare("SELECT COUNT(*) FROM course WHERE id=?");
    $cnt->execute([$courseId]);
    if ((int)$cnt->fetchColumn() == 0) $courseId = 0;
}

$now = date('Y-m-d H:i:s');
try {
    // 7 列对应 7 值。⚠️ 不选课程时 course_id 必须是**第 3 位**的 NULL 字面量：
    //    写成 VALUES(?,NULL,?,?,?,0,?) 会让 phone 落到 NULL（NOT NULL 约束直接失败），
    //    course_id 反而收到手机号 —— 「不选课程的预约」因此永远提交不了。
    if ($courseId > 0) {
        $stmt = $pdo->prepare("INSERT INTO trial_book(name,phone,course_id,book_time,remark,status,created_at) VALUES(?,?,?,?,?,0,?)");
        $stmt->execute([$name, $phone, $courseId, $bookTime, $remark, $now]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO trial_book(name,phone,course_id,book_time,remark,status,created_at) VALUES(?,?,NULL,?,?,0,?)");
        $stmt->execute([$name, $phone, $bookTime, $remark, $now]);
    }
    header('Location: ' . site_url('trial_book.php?msg=ok'));
} catch (PDOException $e) {
    header('Location: ' . site_url('trial_book.php?msg=err'));
}
exit;
