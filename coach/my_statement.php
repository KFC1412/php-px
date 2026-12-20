<?php
// 教练自助对账单：按月查看课酬结算明细
require_once __DIR__ . '/../auth.php';
require_coach_login();
$cch = current_coach();
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训中心';
$pageTitle = '我的课酬对账';

$rows = $pdo->prepare('SELECT * FROM coach_settle WHERE coach_id=? ORDER BY month DESC LIMIT 24');
$rows->execute([(int)$cch['id']]);
$list = $rows->fetchAll(PDO::FETCH_ASSOC);
$totalAmount = 0.0; $paidAmount = 0.0; $unpaidCnt = 0;
foreach ($list as $r) {
    $totalAmount += (float)$r['amount'];
    if ((int)$r['status'] === 1) $paidAmount += (float)$r['amount'];
    else $unpaidCnt++;
}
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>我的课酬对账</h2>
  <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:12px 0 18px">
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">累计课酬（近24月）</div><div style="font-size:20px">¥<?= number_format($totalAmount, 2) ?></div></div>
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">已结算</div><div style="font-size:20px;color:#0a8f2a">¥<?= number_format($paidAmount, 2) ?></div></div>
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">待结算月份</div><div style="font-size:20px;color:#d93026"><?= $unpaidCnt ?></div></div>
  </div>
  <?php if (!$list): ?>
    <div class="msg">暂无课酬结算记录。</div>
  <?php else: ?>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>月份</th><th>课时数</th><th>时薪</th><th>金额</th><th>状态</th><th>结算备注</th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr>
        <td><?= xclean($r['month']) ?></td>
        <td><?= (int)$r['lesson_cnt'] ?></td>
        <td>¥<?= number_format((float)$r['hour_rate'], 2) ?></td>
        <td>¥<?= number_format((float)$r['amount'], 2) ?></td>
        <td><span class="badge <?= (int)$r['status'] === 1 ? 'green' : 'orange' ?>"><?= (int)$r['status'] === 1 ? '已结算' : '待结算' ?></span></td>
        <td><?= xclean($r['pay_note'] ?? '') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <p style="color:#999;font-size:12px;margin-top:12px">如对账有疑问，请联系管理员核实。本页数据由系统按排课与课酬规则自动汇总。</p>
</div>
<?php require __DIR__ . '/footer.php'; ?>
