<?php
// 学员自助对账单：按月查看缴费、课时变动、剩余课时
require_once __DIR__ . '/../auth.php';
require_student_login();
$stu = current_student();
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训中心';
$pageTitle = '我的对账单';

$month = (string)($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$mStart = $month . '-01 00:00:00';
$mEnd   = date('Y-m-01 00:00:00', strtotime($month . '-01 +1 month'));
$sid = (int)$stu['id'];

$st = $pdo->prepare('SELECT * FROM finance WHERE student_id=? AND created_at>=? AND created_at<? ORDER BY created_at DESC');
$st->execute([$sid, $mStart, $mEnd]);
$finances = $st->fetchAll(PDO::FETCH_ASSOC);
$st = $pdo->prepare('SELECT * FROM lesson_log WHERE student_id=? AND created_at>=? AND created_at<? ORDER BY created_at DESC');
$st->execute([$sid, $mStart, $mEnd]);
$logs = $st->fetchAll(PDO::FETCH_ASSOC);

$income = 0.0; $expense = 0.0; $lessonIn = 0; $lessonOut = 0;
foreach ($finances as $r) {
    if ((string)$r['type'] === '缴费') $income += (float)$r['amount'];
    else $expense += (float)$r['amount'];
}
foreach ($logs as $r) {
    $n = (int)$r['change_num'];
    if ($n > 0) $lessonIn += $n; else $lessonOut += abs($n);
}
$prevMonth = date('Y-m', strtotime($month . '-01 -1 month'));
$nextMonth = date('Y-m', strtotime($month . '-01 +1 month'));
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>我的对账单 · <?= xclean($month) ?></h2>
  <div style="margin:10px 0 16px">
    <a href="<?= site_url('student/my_statement.php?month=' . $prevMonth) ?>" class="btn small gray">← 上月</a>
    <a href="<?= site_url('student/my_statement.php?month=' . date('Y-m')) ?>" class="btn small gray">本月</a>
    <a href="<?= site_url('student/my_statement.php?month=' . $nextMonth) ?>" class="btn small gray">下月 →</a>
  </div>
  <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:18px">
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">本月缴费</div><div style="font-size:20px;color:#0a8f2a">¥<?= number_format($income, 2) ?></div></div>
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">本月退费</div><div style="font-size:20px;color:#d93026">¥<?= number_format($expense, 2) ?></div></div>
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">课时增加</div><div style="font-size:20px;color:#0a8f2a">+<?= $lessonIn ?></div></div>
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">课时消耗</div><div style="font-size:20px;color:#d93026">-<?= $lessonOut ?></div></div>
  </div>

  <h3 style="font-size:14px;margin:0 0 8px">缴费记录</h3>
  <?php if (!$finances): ?><div class="msg">本月无缴费记录。</div><?php else: ?>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>时间</th><th>类型</th><th>金额</th><th>课时</th><th>备注</th></tr></thead>
    <tbody>
    <?php foreach ($finances as $r): ?>
      <tr><td><?= xclean($r['created_at']) ?></td>
          <td><?= xclean($r['type']) ?></td>
          <td>¥<?= number_format((float)$r['amount'], 2) ?></td>
          <td><?= (int)($r['lessons'] ?? 0) ?></td>
          <td><?= xclean($r['remark']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>

  <h3 style="font-size:14px;margin:18px 0 8px">课时流水</h3>
  <?php if (!$logs): ?><div class="msg">本月无课时变动。</div><?php else: ?>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>时间</th><th>变动</th><th>类型</th><th>备注</th></tr></thead>
    <tbody>
    <?php foreach ($logs as $r): ?>
      <tr><td><?= xclean($r['created_at']) ?></td>
          <td style="color:<?= (int)$r['change_num'] > 0 ? '#0a8f2a' : '#d93026' ?>"><?= (int)$r['change_num'] > 0 ? '+' : '' ?><?= (int)$r['change_num'] ?></td>
          <td><?= xclean($r['type']) ?></td>
          <td><?= xclean($r['remark']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
