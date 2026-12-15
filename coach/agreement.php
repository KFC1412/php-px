<?php
// 教练端 - 合作协议列表与签署入口（仅授权教练可见）
require_once __DIR__ . '/../auth.php';
require_coach_login();
require_once __DIR__ . '/../lib/contract.php';   // 复用 contract_sign_save / contract_ip

$cch = current_coach();
$coachId = (int)($cch['id'] ?? 0);
$pdo = db();

// 服务端强制：权限实时从数据库读取（管理员授权后立即生效，不依赖登录时的 session 快照）
// 容错：老库未升级（缺字段/表）时给出明确提示，避免白屏
$schemaErr = '';
try {
    $authRow = $pdo->prepare('SELECT can_sign_agreement FROM coach WHERE id=?');
    $authRow->execute([$coachId]);
    $canSignAgreement = (int)$authRow->fetchColumn() === 1;
} catch (Throwable $e) {
    $canSignAgreement = false;
    $schemaErr = '数据库尚未升级（缺少教练权限字段），请联系管理员执行升级脚本 db/upgrade.php';
}

if ($schemaErr !== '' || !$canSignAgreement) {
    require_once __DIR__ . '/header.php';
    echo '<div class="alert alert-warn" style="margin:20px">'
        . ($schemaErr !== '' ? xclean($schemaErr) : '您暂无「签署合作协议」权限，请联系管理员开通。')
        . '</div>';
    require_once __DIR__ . '/footer.php';
    exit;
}

try {
    $list = $pdo->prepare("SELECT * FROM coach_agreement WHERE coach_id=? ORDER BY id DESC");
    $list->execute([$coachId]);
    $rows = $list->fetchAll();
} catch (Throwable $e) {
    require_once __DIR__ . '/header.php';
    echo '<div class="alert alert-warn" style="margin:20px">数据库尚未升级（缺少合作协议表），请联系管理员执行升级脚本 db/upgrade.php</div>';
    require_once __DIR__ . '/footer.php';
    exit;
}

$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训中心';
$pageTitle = '合作协议';
require_once __DIR__ . '/header.php';

$statusMap = [0 => '待签署', 1 => '已签署', 3 => '已作废'];
$msg = $_GET['msg'] ?? '';
?>
<style>
  .ag-card { background:#fff; border:1px solid #e5e8eb; border-radius:14px; padding:22px 26px; margin-bottom:18px; }
  .ag-card h3 { margin:0 0 12px; font-size:17px; }
  .ag-table { width:100%; border-collapse:collapse; font-size:13px; }
  .ag-table th { text-align:left; padding:10px; border-bottom:2px solid #e5e8eb; color:#646a73; }
  .ag-table td { padding:10px; border-bottom:1px solid #f0f1f2; }
  .badge { display:inline-block; padding:3px 10px; border-radius:16px; font-size:12px; }
  .badge-green{background:#e8ffea;color:#0a8f2a}.badge-blue{background:#eaf2ff;color:#1769e0}.badge-gray{background:#f2f3f5;color:#8a9099}
  .sign-pad canvas { display:block; width:100%; height:190px; touch-action:none; cursor:crosshair; border:1px dashed #d9dce0; border-radius:8px; }
  .ag-content { white-space:pre-wrap; line-height:2; font-size:14px; background:#fafbfc; padding:18px; border-radius:10px; }
</style>

<?php if ($msg === 'ok'): ?><div class="alert alert-success">签署成功</div><?php endif; ?>
<?php if ($msg === 'err'): ?><div class="alert alert-danger">签署失败，请重试</div><?php endif; ?>

<div class="ag-card">
  <h3>我的合作协议</h3>
  <?php if (!$rows): ?>
    <p style="color:#8a9099">暂无协议，请联系管理员发起。</p>
  <?php else: ?>
  <table class="ag-table">
    <thead><tr><th>编号</th><th>标题</th><th>状态</th><th>发起时间</th><th>操作</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $a):
        $st = (int)$a['status'];
        $bc = $st === 1 ? 'badge-green' : ($st === 3 ? 'badge-gray' : 'badge-blue');
        $expired = $st === 0 && strtotime($a['expire_at']) < time();
      ?>
        <tr>
          <td><?= xclean($a['no']) ?></td>
          <td><?= xclean($a['title']) ?></td>
          <td>
            <span class="badge <?= $bc ?>"><?= $expired ? '已过期' : ($statusMap[$st] ?? '未知') ?></span>
          </td>
          <td><?= xclean($a['created_at']) ?></td>
          <td>
            <?php if ($st === 0 && !$expired): ?>
              <a href="<?= site_url('coach/agreement_sign.php?id=' . (int)$a['id']) ?>" class="btn small">去签署</a>
            <?php else: ?>
              <a href="<?= site_url('coach/agreement_view.php?id=' . (int)$a['id']) ?>" class="btn small gray">查看</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
