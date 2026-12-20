<?php
// 扫码诊断看板（P2）—— 用真实上报数据统计扫码成功率与失败原因
require_once __DIR__ . '/../auth.php';
require_admin_perm('ops');
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '扫码诊断';
require_once __DIR__ . '/header.php';

// 时间范围：today / 7d / all
$range = $_GET['range'] ?? 'today';
$since = $range === 'today' ? date('Y-m-d 00:00:00')
       : ($range === '7d' ? date('Y-m-d 00:00:00', strtotime('-6 days')) : '1970-01-01 00:00:00');
// 时间条件用占位符绑定，不做字符串拼接（$since 来自固定分支的 date()）
$wf = 'created_at >= ?';
$q  = function (string $sql, array $args = []) use ($pdo, $since): array {
    $st = $pdo->prepare($sql);
    $st->execute(array_merge([$since], $args));
    return $st->fetchAll(PDO::FETCH_ASSOC);
};

$total    = (int)($q("SELECT COUNT(*) c FROM scan_diag WHERE $wf")[0]['c'] ?? 0);
$success  = (int)($q("SELECT COUNT(*) c FROM scan_diag WHERE $wf AND result='success'")[0]['c'] ?? 0);
$fail     = $total - $success;
$rate     = $total > 0 ? round($success * 100 / $total, 1) : 0;

$byReason = $q("SELECT reason, COUNT(*) c FROM scan_diag WHERE $wf AND result='fail' GROUP BY reason ORDER BY c DESC LIMIT 10");
$byDevice = $q("SELECT device, result, COUNT(*) c FROM scan_diag WHERE $wf GROUP BY device, result ORDER BY device");
$avgStats = $q("SELECT ROUND(AVG(frames),1) frames, ROUND(AVG(fps),1) fps, ROUND(AVG(cost_ms),0) cost FROM scan_diag WHERE $wf")[0] ?? [];
$recent   = $q("SELECT * FROM scan_diag WHERE $wf ORDER BY id DESC LIMIT 30");
?>
<div class="card">
  <h2>扫码诊断</h2>
  <p style="color:#646a73;font-size:13px;margin:0 0 14px">
    数据来自学员端真实扫码上报（不含二维码原文/令牌）。用于判断失败原因分布，避免凭猜测优化。
  </p>
  <div style="margin-bottom:14px">
    <?php foreach (['today'=>'今天','7d'=>'近7天','all'=>'全部'] as $k=>$lb): ?>
      <a href="<?= site_url('admin/scan_diag.php?range='.$k) ?>" class="btn small <?= $range===$k?'':'gray' ?>"><?= $lb ?></a>
    <?php endforeach; ?>
  </div>

  <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:18px">
    <div style="background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;padding:14px">
      <div style="color:#646a73;font-size:12px">上报总数</div><div style="font-size:26px;font-weight:600"><?= $total ?></div></div>
    <div style="background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;padding:14px">
      <div style="color:#646a73;font-size:12px">成功</div><div style="font-size:26px;color:#0a8f2a;font-weight:600"><?= $success ?></div></div>
    <div style="background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;padding:14px">
      <div style="color:#646a73;font-size:12px">失败</div><div style="font-size:26px;color:#d93026;font-weight:600"><?= $fail ?></div></div>
    <div style="background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;padding:14px">
      <div style="color:#646a73;font-size:12px">成功率</div><div style="font-size:26px;font-weight:600"><?= $rate ?>%</div></div>
  </div>

  <?php if ($total === 0): ?>
    <div class="msg">该时间段暂无上报数据。学员扫码成功后会自动上报，可在学员端「扫一扫签到」页测试。</div>
  <?php else: ?>
  <h3 style="font-size:15px;margin:0 0 8px">失败原因分布</h3>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>原因</th><th>次数</th><th>占比</th></tr></thead>
    <tbody>
    <?php if (!$byReason): ?><tr><td colspan="3" style="color:#999">无失败记录</td></tr><?php endif; ?>
    <?php foreach ($byReason as $r): ?>
      <tr><td><?= xclean($r['reason'] === '' ? '未识别到码(空结果)' : $r['reason']) ?></td>
          <td><?= (int)$r['c'] ?></td>
          <td><?= $fail ? round((int)$r['c'] * 100 / $fail, 1) : 0 ?>%</td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

  <h3 style="font-size:15px;margin:18px 0 8px">设备与平均指标</h3>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>设备</th><th>成功</th><th>失败</th></tr></thead>
    <tbody>
    <?php foreach ($byDevice as $r): ?>
      <tr><td><?= $r['device'] === 'mobile' ? '手机' : '桌面/其它' ?></td>
          <td><?= $r['result'] === 'success' ? (int)$r['c'] : 0 ?></td>
          <td><?= $r['result'] === 'fail' ? (int)$r['c'] : 0 ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p style="color:#999;font-size:12px;margin-top:8px">
    平均：<?= $avgStats['frames'] ?? 0 ?> 帧 · <?= $avgStats['fps'] ?? 0 ?> fps · 单帧 <?= $avgStats['cost'] ?? 0 ?>ms
    （帧数多但成功率低 → 画面对焦/距离问题；单帧耗时长 → 手机性能问题）
  </p>

  <h3 style="font-size:15px;margin:18px 0 8px">最近上报</h3>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>时间</th><th>结果</th><th>原因</th><th>分辨率</th><th>帧数</th><th>设备</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $r): ?>
      <tr><td><?= xclean($r['created_at']) ?></td>
          <td><?= $r['result'] === 'success' ? '<span style="color:#0a8f2a">成功</span>' : '<span style="color:#d93026">失败</span>' ?></td>
          <td><?= xclean($r['reason']) ?></td><td><?= xclean($r['video_size']) ?></td>
          <td><?= (int)$r['frames'] ?></td><td><?= $r['device'] === 'mobile' ? '手机' : '桌面' ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
