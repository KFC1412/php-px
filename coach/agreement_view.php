<?php
// 教练端 - 合作协议详情（只读）
require_once __DIR__ . '/../auth.php';
require_coach_login();

$cch = current_coach();
$coachId = (int)($cch['id'] ?? 0);
$pdo = db();
// 服务端强制：未授权不可查看协议内容（老库缺字段时跳回列表，避免白屏）
try {
    $authSt = $pdo->prepare('SELECT can_sign_agreement FROM coach WHERE id=?');
    $authSt->execute([$coachId]);
    $authOk = (int)$authSt->fetchColumn() === 1;
} catch (Throwable $e) { $authOk = false; }
if (!$authOk) {
    header('Location: ' . site_url('coach/agreement.php'));
    exit;
}
$id = (int)($_GET['id'] ?? 0);
try {
    $st = $pdo->prepare('SELECT * FROM coach_agreement WHERE id=? AND coach_id=?');
    $st->execute([$id, $coachId]);
    $a = $st->fetch();
} catch (Throwable $e) { $a = false; }
if (!$a) { header('Location: ' . site_url('coach/agreement.php')); exit; }

$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训中心';
$pageTitle = '协议详情';
require_once __DIR__ . '/header.php';

$statusMap = [0 => '待签署', 1 => '已签署', 3 => '已作废'];
$signImg = $a['sign_image'] !== '' ? site_url($a['sign_image']) : '';
?>
<style>
  .av-card { background:#fff; border:1px solid #e5e8eb; border-radius:14px; padding:24px 28px; margin-bottom:18px; }
  .av-card h3 { margin:0 0 14px; font-size:17px; }
  .av-kv { display:grid; grid-template-columns:100px 1fr; gap:10px 16px; font-size:14px; line-height:1.7; }
  .av-kv dt { color:#646a73; }
  .av-content { white-space:pre-wrap; line-height:2; font-size:14px; }
  .signed-img { max-width:220px; max-height:80px; border:1px solid #ddd; border-radius:8px; }
</style>

<div class="av-card">
  <h3><?= xclean($a['title']) ?></h3>
  <dl class="av-kv">
    <dt>编号</dt><dd><?= xclean($a['no']) ?></dd>
    <dt>状态</dt><dd><?= $statusMap[(int)$a['status']] ?? '未知' ?></dd>
    <dt>签署人</dt><dd><?= xclean($a['sign_name'] ?: '—') ?></dd>
    <dt>签署时间</dt><dd><?= xclean($a['sign_time'] ?: '—') ?></dd>
  </dl>
</div>

<div class="av-card">
  <h3>协议条款</h3>
  <div class="av-content"><?= xclean($a['content']) ?></div>
</div>

<?php if ($signImg): ?>
<div class="av-card">
  <h3>我的签名</h3>
  <img class="signed-img" src="<?= xclean($signImg) ?>" alt="签名">
</div>
<?php endif; ?>

<p><a href="<?= site_url('coach/agreement.php') ?>" class="btn gray">返回列表</a></p>

<?php require_once __DIR__ . '/footer.php'; ?>
