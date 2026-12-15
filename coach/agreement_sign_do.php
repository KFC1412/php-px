<?php
// 教练合作协议签署提交（服务端强制：管理员授权 + 归属 + CSRF + 状态守卫）
require_once __DIR__ . '/../auth.php';
require_coach_login();
require_once __DIR__ . '/../lib/contract.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . site_url('coach/agreement.php'));
    exit;
}
csrf_check();

$cch = current_coach();
$coachId = (int)($cch['id'] ?? 0);

// 服务端强制：权限实时查库（不依赖前端是否隐藏按钮，也不依赖登录时快照）
try {
    $authSt = db()->prepare('SELECT can_sign_agreement FROM coach WHERE id=?');
    $authSt->execute([$coachId]);
    $authOk = (int)$authSt->fetchColumn() === 1;
} catch (Throwable $e) { $authOk = false; }
if (!$authOk) {
    header('Location: ' . site_url('coach/agreement.php'));
    exit;
}

$id = (int)v_post('id', '0');
$name = v_post('sign_name');
if ($id <= 0 || !v_len($name, 2, 20) || v_post('agree') !== '1') {
    $which = (!v_len($name, 2, 20)) ? 'noname' : 'noagree';
    header('Location: ' . site_url('coach/agreement_sign.php?id=' . $id . '&msg=' . $which));
    exit;
}

$pdo = db();
$st = $pdo->prepare('SELECT * FROM coach_agreement WHERE id=? AND coach_id=?');
$st->execute([$id, $coachId]);   // 归属约束
$a = $st->fetch();
if (!$a || (int)$a['status'] !== 0) { header('Location: ' . site_url('coach/agreement.php')); exit; }
if (strtotime($a['expire_at']) < time()) { header('Location: ' . site_url('coach/agreement.php')); exit; }

// 手写签名图（复用现有合同签名保存；失败不阻断签署）
$signImage = '';
try { $signImage = contract_sign_save(v_post('sign_data', '', false)); } catch (Throwable $e) { }

$now = date('Y-m-d H:i:s');
$ip = contract_ip();
$ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);

// 正文哈希：冻结"签的是哪一版"
$hash = hash('sha256', implode("\x1F", [
    (string)$a['no'], (string)$a['coach_id'], (string)$a['title'],
    str_replace(["\r\n", "\r"], "\n", (string)$a['content']),
]));

// 状态守卫写在 WHERE：并发重复提交只有一次成功
$upd = $pdo->prepare("UPDATE coach_agreement
                      SET status=1, sign_name=?, sign_image=?, sign_ip=?, sign_time=?, sign_ua=?, content_hash=?, updated_at=?
                      WHERE id=? AND coach_id=? AND status=0");
$upd->execute([$name, $signImage, $ip, $now, $ua, $hash, $now, $id, $coachId]);

if ($upd->rowCount() === 0) { header('Location: ' . site_url('coach/agreement.php')); exit; }

log_operation('教练签署合作协议', '协议ID=' . $id . ' 教练ID=' . $coachId . ' 编号=' . $a['no']);
header('Location: ' . site_url('coach/agreement_sign.php?id=' . $id . '&msg=ok'));
exit;
