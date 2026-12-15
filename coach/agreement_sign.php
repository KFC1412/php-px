<?php
// 教练端 - 合作协议签署页（服务端强制权限 + 归属校验）
require_once __DIR__ . '/../auth.php';
require_coach_login();
require_once __DIR__ . '/../lib/contract.php';

$cch = current_coach();
$coachId = (int)($cch['id'] ?? 0);
$pdo = db();

// 服务端强制：权限实时查库（不依赖 session 快照）
// 容错：老库缺字段/表时跳回列表页显示升级提示，避免白屏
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
    $st->execute([$id, $coachId]);   // ⚠️ 归属约束：教练只能签自己的协议
    $a = $st->fetch();
} catch (Throwable $e) { $a = false; }
if (!$a) { header('Location: ' . site_url('coach/agreement.php')); exit; }

$status = (int)$a['status'];
$expired = $status === 0 && strtotime($a['expire_at']) < time();
$canSign = ($status === 0 && !$expired);

$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训中心';
$pageTitle = '签署合作协议';
require_once __DIR__ . '/header.php';

$signImg = $a['sign_image'] !== '' ? site_url($a['sign_image']) : '';
$msg = $_GET['msg'] ?? '';
?>
<style>
  .sg-card { background:#fff; border:1px solid #e5e8eb; border-radius:14px; padding:24px 28px; margin-bottom:18px; }
  .sg-card h3 { margin:0 0 14px; font-size:17px; }
  .sg-content { white-space:pre-wrap; line-height:2; font-size:14px; background:#fafbfc; padding:18px; border-radius:10px; }
  .sign-pad { position:relative; }
  .sign-pad canvas { display:block; width:100%; height:190px; touch-action:none; cursor:crosshair; border:1px dashed #d9dce0; border-radius:8px; background:#fff; }
  .sign-pad .ph { position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); color:#c9cdd4; font-size:14px; pointer-events:none; }
  .form-row { margin-bottom:14px; }
  .form-row label { display:block; font-weight:600; font-size:13px; margin-bottom:6px; }
  .form-row input[type=text] { width:100%; max-width:320px; padding:8px 10px; border:1px solid #d9dce0; border-radius:8px; }
  .signed-img { max-width:220px; max-height:80px; border:1px solid #ddd; border-radius:8px; }
</style>

<?php if ($msg === 'ok'): ?><div class="alert alert-success">签署成功，协议已生效</div><?php endif; ?>
<?php if ($msg === 'noname'): ?><div class="alert alert-danger">请填写签署人姓名</div><?php endif; ?>
<?php if ($msg === 'noagree'): ?><div class="alert alert-danger">请勾选同意条款</div><?php endif; ?>
<?php if ($msg === 'err'): ?><div class="alert alert-danger">签署失败，请重试</div><?php endif; ?>

<div class="sg-card">
  <h3><?= xclean($a['title']) ?></h3>
  <p style="color:#8a9099;font-size:13px">协议编号：<?= xclean($a['no']) ?> ｜ 有效期至：<?= xclean($a['expire_at']) ?></p>
  <div class="sg-content"><?= xclean($a['content']) ?></div>
</div>

<?php if ($canSign): ?>
<div class="sg-card">
  <h3>签署</h3>
  <form method="post" action="<?= site_url('coach/agreement_sign_do.php') ?>" onsubmit="return fillSign()">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
    <input type="hidden" name="sign_data" id="signData" value="">
    <div class="form-row">
      <label>签署人姓名</label>
      <input type="text" name="sign_name" maxlength="20" required value="<?= xclean($cch['name'] ?? '') ?>">
    </div>
    <div class="form-row">
      <label>手写签名（在下方区域书写）</label>
      <div class="sign-pad">
        <canvas id="pad" width="900" height="300"></canvas>
        <div class="ph" id="padPh">在此手写签名</div>
      </div>
      <button type="button" id="clearPad" style="margin-top:8px" class="btn small gray">清除重写</button>
    </div>
    <div class="form-row">
      <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;font-weight:400">
        <input type="checkbox" name="agree" value="1"> 我已阅读并同意上述协议条款
      </label>
    </div>
    <button type="submit">确认签署</button>
    <a href="<?= site_url('coach/agreement.php') ?>" class="btn gray">取消</a>
  </form>
</div>
<?php else: ?>
<div class="sg-card">
  <h3><?= $status === 1 ? '已签署' : ($status === 3 ? '已作废' : '已过期') ?></h3>
  <?php if ($status === 1): ?>
    <p>签署人：<?= xclean($a['sign_name'] ?: '—') ?></p>
    <p>签署时间：<?= xclean($a['sign_time'] ?: '—') ?></p>
    <?php if ($signImg): ?><p>签名：<br><img class="signed-img" src="<?= xclean($signImg) ?>" alt="签名"></p><?php endif; ?>
  <?php endif; ?>
  <a href="<?= site_url('coach/agreement.php') ?>" class="btn gray">返回列表</a>
</div>
<?php endif; ?>

<?php if ($canSign): ?>
<script>
(function(){
  var canvas = document.getElementById('pad');
  if (!canvas) return;
  var ctx = canvas.getContext('2d');
  var drawing = false, hasInk = false;
  var ph = document.getElementById('padPh');
  ctx.lineWidth = 3; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#1f2329';
  function pos(e){
    var r = canvas.getBoundingClientRect();
    var p = (e.touches && e.touches[0]) ? e.touches[0] : e;
    return { x:(p.clientX-r.left)*(canvas.width/r.width), y:(p.clientY-r.top)*(canvas.height/r.height) };
  }
  function start(e){ e.preventDefault(); var p=pos(e); drawing=true; hasInk=true; ph.style.display='none'; ctx.beginPath(); ctx.moveTo(p.x,p.y); }
  function move(e){ if(!drawing) return; e.preventDefault(); var p=pos(e); ctx.lineTo(p.x,p.y); ctx.stroke(); }
  function end(){ drawing=false; }
  canvas.addEventListener('mousedown',start); canvas.addEventListener('mousemove',move);
  window.addEventListener('mouseup',end);
  canvas.addEventListener('touchstart',start,{passive:false}); canvas.addEventListener('touchmove',move,{passive:false});
  window.addEventListener('touchend',end);
  document.getElementById('clearPad').addEventListener('click',function(){
    ctx.clearRect(0,0,canvas.width,canvas.height); hasInk=false; ph.style.display='block'; document.getElementById('signData').value='';
  });
  window.fillSign = function(){
    var agree = document.querySelector('input[name=agree]');
    if (!agree || !agree.checked) { alert('请先勾选同意条款'); return false; }
    if (!hasInk) { alert('请先在手写区域签名'); return false; }
    document.getElementById('signData').value = canvas.toDataURL('image/png');
    return true;
  };
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
