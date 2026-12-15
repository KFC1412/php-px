<?php
// 管理员查看教练协议详情（含签名存证）
require_once __DIR__ . '/../auth.php';
require_admin_login();

$id = (int)($_GET['id'] ?? 0);
$st = db()->prepare("SELECT a.*, c.name AS coach_name, c.phone AS coach_phone
                     FROM coach_agreement a LEFT JOIN coach c ON c.id=a.coach_id WHERE a.id=?");
$st->execute([$id]);
$a = $st->fetch();
if (!$a) { header('Location: ' . site_url('admin/coach_agreement.php')); exit; }

$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '教练协议详情';
require_once __DIR__ . '/header.php';

$statusMap = [0 => '待签署', 1 => '已签署', 3 => '已作废'];
$signImg = $a['sign_image'] !== '' ? site_url($a['sign_image']) : '';
?>
<style>
  .av-card { background:#fff; border:1px solid #e5e8eb; border-radius:14px; padding:24px 28px; margin-bottom:18px; }
  .av-card h3 { margin:0 0 14px; font-size:17px; }
  .av-kv { display:grid; grid-template-columns:110px 1fr; gap:10px 16px; font-size:14px; line-height:1.7; }
  .av-kv dt { color:#646a73; }
  .av-content { white-space:pre-wrap; font-size:14px; line-height:2; color:#1f2329; }
  .av-sign img { max-width:240px; max-height:90px; border:1px solid #ddd; border-radius:8px; }
</style>

<div class="av-card">
  <h3>协议信息</h3>
  <dl class="av-kv">
    <dt>编号</dt><dd><?= xclean($a['no']) ?></dd>
    <dt>教练</dt><dd><?= xclean($a['coach_name'] ?: '—') ?>（<?= xclean($a['coach_phone'] ?: '—') ?>）</dd>
    <dt>标题</dt><dd><?= xclean($a['title']) ?></dd>
    <dt>状态</dt><dd><?= $statusMap[(int)$a['status']] ?? '未知' ?></dd>
    <dt>发起时间</dt><dd><?= xclean($a['created_at']) ?></dd>
    <dt>有效期至</dt><dd><?= xclean($a['expire_at'] ?: '—') ?></dd>
    <dt>发起教练签署链接</dt><dd>
      <?php if ((int)$a['status'] === 0): ?>
        <a class="link-btn" href="<?= site_url('coach/agreement_sign.php?token=' . urlencode($a['token'])) ?>" target="_blank">打开签署页（需教练登录）</a>
      <?php else: ?>—<?php endif; ?>
    </dd>
  </dl>
</div>

<div class="av-card">
  <h3>协议条款</h3>
  <div class="av-content"><?= xclean($a['content']) ?></div>
</div>

<?php if ((int)$a['status'] === 1): ?>
<div class="av-card">
  <h3>签署存证</h3>
  <dl class="av-kv">
    <dt>签署人</dt><dd><?= xclean($a['sign_name'] ?: '—') ?></dd>
    <dt>签署时间</dt><dd><?= xclean($a['sign_time'] ?: '—') ?></dd>
    <dt>签署 IP</dt><dd><?= xclean($a['sign_ip'] ?: '—') ?></dd>
    <dt>内容哈希</dt><dd style="word-break:break-all;font-family:monospace;font-size:12px"><?= xclean($a['content_hash'] ?: '—') ?></dd>
    <dt>手写签名</dt><dd class="av-sign"><?= $signImg ? '<img src="' . xclean($signImg) . '" alt="签名">' : '—' ?></dd>
  </dl>
</div>
<?php endif; ?>

<p><a href="<?= site_url('admin/coach_agreement.php') ?>" class="btn gray">返回列表</a></p>

<?php require_once __DIR__ . '/footer.php'; ?>
