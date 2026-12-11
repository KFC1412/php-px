<?php
// 合同签署提交（公开接口，凭令牌）
// 校验链：POST → CSRF → 令牌格式 → 合同存在 → 状态为待签署 → 未过期 → 姓名/勾选 → 保存签名
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/contract.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('contract_sign.php'));
    exit;
}
csrf_check();

$token = v_post('token', '', false);
$back = function (string $token, string $msg) {
    return site_url('contract_sign.php?token=' . urlencode($token) . '&msg=' . $msg);
};

if (!preg_match('/^[a-f0-9]{32}$/i', $token)) {
    header('Location: ' . site_url('contract_sign.php?msg=notfound'));
    exit;
}

$pdo = db();
$stmt = $pdo->prepare("SELECT * FROM contract WHERE token=?");
$stmt->execute([$token]);
$c = $stmt->fetch();
if (!$c) {
    header('Location: ' . site_url('contract_sign.php?msg=notfound'));
    exit;
}
if ((int)$c['status'] === 3) {
    header('Location: ' . $back($token, 'void'));
    exit;
}
if ((int)$c['status'] !== 0) {
    header('Location: ' . $back($token, 'signed'));
    exit;
}
if (contract_expired($c)) {
    header('Location: ' . $back($token, 'expired'));
    exit;
}

$signName = v_post('sign_name');
if (!v_len($signName, 2, 20)) {
    header('Location: ' . $back($token, 'noname'));
    exit;
}
if (v_post('agree') !== '1') {
    header('Location: ' . $back($token, 'noagree'));
    exit;
}

// 未成年人合同：监护人信息必填（页面允许修改，签署时以填写的为准并回写合同）
$isMinor = (int)($c['is_minor'] ?? 0) === 1;
$gRel = (string)$c['guardian_relation'];
$gTel = (string)$c['guardian_phone'];
if ($isMinor) {
    $gRel = v_post('guardian_relation', (string)$c['guardian_relation']);
    $gTel = v_post('guardian_phone');
    if (!v_in($gRel, contract_guardian_relations()) || !v_phone($gTel)) {
        header('Location: ' . $back($token, 'noguardian'));
        exit;
    }
}

// 手写签名图（可选）：失败不阻断签署，但会记录日志便于排查
$signImage = '';
$signErr = '';
try {
    $signImage = contract_sign_save(v_post('sign_data', '', false));
} catch (Throwable $e) {
    $signErr = $e->getMessage();
}

$now = date('Y-m-d H:i:s');
$ip  = contract_ip();
// 签署设备：完整 UA 太长，存前 300 字符够追溯（浏览器/系统/机型都在里面）
$ua  = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);

// 状态守卫写在 WHERE 里：并发重复提交时只有一次能成功
if ($isMinor) {
    $upd = $pdo->prepare("UPDATE contract
                             SET status=1, sign_name=?, sign_image=?, sign_ip=?, sign_time=?, sign_ua=?,
                                 guardian_relation=?, guardian_phone=?, updated_at=?
                           WHERE id=? AND status=0");
    $upd->execute([$signName, $signImage, $ip, $now, $ua, $gRel, $gTel, $now, (int)$c['id']]);
} else {
    $upd = $pdo->prepare("UPDATE contract
                             SET status=1, sign_name=?, sign_image=?, sign_ip=?, sign_time=?, sign_ua=?, updated_at=?
                           WHERE id=? AND status=0");
    $upd->execute([$signName, $signImage, $ip, $now, $ua, $now, (int)$c['id']]);
}
if ($upd->rowCount() === 0) {
    header('Location: ' . $back($token, 'signed'));
    exit;
}

// 签署存证：重新取一遍签署后的合同（含刚写入的签名/IP/时间），生成只读 HTML 快照。
// 快照失败不影响签署结果，只记日志——签都签了，不能因为存档失败把用户卡在错误页。
$signSnapshot = '';
try {
    $st = $pdo->prepare("SELECT c.*, s.name AS stu_name FROM contract c LEFT JOIN student s ON s.id=c.student_id WHERE c.id=?");
    $st->execute([(int)$c['id']]);
    $signed = $st->fetch();
    if ($signed) {
        if ((string)($signed['content_hash'] ?? '') === '') {
            $h = contract_hash($signed);
            $pdo->prepare("UPDATE contract SET content_hash=? WHERE id=?")->execute([$h, (int)$c['id']]);
            $signed['content_hash'] = $h;
        }
        $signSnapshot = contract_snapshot_save($signed, ['by' => $signName . ' 在线签署']);
        if ($signSnapshot !== '') {
            $pdo->prepare("UPDATE contract SET sign_snapshot=? WHERE id=?")->execute([$signSnapshot, (int)$c['id']]);
        }
    }
} catch (Throwable $e) {
    error_log('[contract_sign] 快照生成失败 合同ID=' . $c['id'] . '：' . $e->getMessage());
}

// 反向联动：学员档案里还没有监护人时，把这次签署填的监护人补进档案（只补空，不覆盖）
if ($isMinor) {
    $pdo->prepare("UPDATE student SET guardian_name=?, guardian_relation=?, guardian_phone=?, updated_at=?
                    WHERE id=? AND guardian_name=''")
        ->execute([$signName, $gRel, $gTel, $now, (int)$c['student_id']]);
}

$noticeBody = $isMinor
    ? '《' . $c['title'] . '》（编号 ' . $c['no'] . '）已由监护人 ' . $signName . '（' . $gRel . '）在线代为签署，等待机构盖章确认。'
    : '《' . $c['title'] . '》（编号 ' . $c['no'] . '）已由 ' . $signName . ' 在线签署，等待机构盖章确认。';
notice_to_student((int)$c['student_id'], '培训合同已签署', $noticeBody, true);
log_operation('合同在线签署', '合同ID=' . (int)$c['id'] . ' 编号=' . $c['no']
    . ($isMinor ? ' 监护人代签=' . $signName . '(' . $gRel . ') 电话=' . $gTel : ' 签署人=' . $signName)
    . ' IP=' . $ip . ($signSnapshot !== '' ? ' 存证快照=' . $signSnapshot : '')
    . ($signErr !== '' ? ' 签名图异常=' . $signErr : ''));

header('Location: ' . $back($token, 'ok'));
exit;