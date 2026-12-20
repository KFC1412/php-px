<?php
// 预约/请假看板：月视图聚合排课、体验预约、请假、补课申请
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '预约看板';

$ym = (string)($_GET['ym'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) $ym = date('Y-m');
$mStart = $ym . '-01 00:00:00';
$mEnd   = date('Y-m-01 00:00:00', strtotime($ym . '-01 +1 month'));

$events = [];
$put = function (string $date, string $type, string $text, string $url, string $cls) use (&$events) {
    if ($date === '') return;
    $events[substr($date, 0, 10)][] = compact('type', 'text', 'url', 'cls');
};

// 排课（按开始时间）
if (admin_can('schedule')) {
    $st = $pdo->prepare('SELECT s.id,s.start_time,s.status,s.remark,c.name cname,co.name coachname
        FROM schedule s LEFT JOIN course c ON c.id=s.course_id LEFT JOIN coach co ON co.id=s.coach_id
        WHERE s.start_time>=? AND s.start_time<? AND (s.deleted_at="" OR s.deleted_at IS NULL)
        ORDER BY s.start_time LIMIT 500');
    $st->execute([$mStart, $mEnd]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $put($r['start_time'], '排课',
            mb_substr($r['start_time'], 11, 5) . ' ' . ($r['cname'] ?: '课程') . ' · ' . ($r['coachname'] ?: '教练'),
            site_url('admin/schedule.php?act=edit&id=' . (int)$r['id']),
            $r['status'] === 'completed' ? 'green' : 'blue');
    }
}
// 体验预约
if (admin_can('ops')) {
    $st = $pdo->prepare('SELECT id,name,phone,book_time,status FROM trial_book WHERE book_time>=? AND book_time<? AND (deleted_at="" OR deleted_at IS NULL) ORDER BY book_time LIMIT 300');
    $st->execute([$mStart, $mEnd]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $put($r['book_time'], '体验课', xclean($r['name']) . ' ' . xclean($r['phone']),
            site_url('admin/trial_admin.php'), 'orange');
    }
}
// 请假申请
if (admin_can('leave')) {
    $st = $pdo->prepare('SELECT l.id,l.created_at,l.audit_status,s.name FROM leave_apply l LEFT JOIN student s ON s.id=l.student_id
        WHERE l.created_at>=? AND l.created_at<? ORDER BY l.created_at LIMIT 300');
    $st->execute([$mStart, $mEnd]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $put($r['created_at'], '请假', xclean($r['name'] ?? '学员') . ' · ' . ((int)$r['audit_status'] === 0 ? '待审' : '已处理'),
            site_url('admin/leave.php'), (int)$r['audit_status'] === 0 ? 'red' : 'gray');
    }
}
// 补课申请
if (admin_can('leave')) {
    $st = $pdo->prepare('SELECT m.id,m.created_at,m.status,s.name FROM makeup_book m LEFT JOIN student s ON s.id=m.student_id
        WHERE m.created_at>=? AND m.created_at<? ORDER BY m.created_at LIMIT 300');
    $st->execute([$mStart, $mEnd]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $put($r['created_at'], '补课', xclean($r['name'] ?? '学员') . ' · ' . ((int)$r['status'] === 0 ? '待审' : '已处理'),
            site_url('admin/makeup.php'), (int)$r['status'] === 0 ? 'red' : 'gray');
    }
}

// 生成月历网格（周一为第一天）
$firstDow = (int)date('N', strtotime($ym . '-01'));   // 1=周一
$daysInMonth = (int)date('t', strtotime($ym . '-01'));
$cells = [];
for ($i = 1; $i < $firstDow; $i++) $cells[] = null;
for ($d = 1; $d <= $daysInMonth; $d++) $cells[] = $ym . '-' . str_pad((string)$d, 2, '0', STR_PAD_LEFT);
while (count($cells) % 7 !== 0) $cells[] = null;
$prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));
$nextYm = date('Y-m', strtotime($ym . '-01 +1 month'));
$today = date('Y-m-d');
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>预约与请假看板 · <?= xclean($ym) ?></h2>
  <div style="margin:10px 0 16px">
    <a href="<?= site_url('admin/calendar.php?ym=' . $prevYm) ?>" class="btn small gray">← 上月</a>
    <a href="<?= site_url('admin/calendar.php?ym=' . date('Y-m')) ?>" class="btn small gray">本月</a>
    <a href="<?= site_url('admin/calendar.php?ym=' . $nextYm) ?>" class="btn small gray">下月 →</a>
    <span style="margin-left:12px;color:#646a73;font-size:12px">
      <span class="badge blue">排课</span> <span class="badge orange">体验课</span>
      <span class="badge red">待审</span> <span class="badge gray">已处理</span>
    </span>
  </div>
  <div style="display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px">
    <?php foreach (['一','二','三','四','五','六','日'] as $wd): ?>
      <div style="background:var(--muted,#f5f5f5);padding:6px;text-align:center;font-size:12px;font-weight:500">周<?= $wd ?></div>
    <?php endforeach; ?>
    <?php foreach ($cells as $day): ?>
      <?php if ($day === null): ?><div style="min-height:88px;border:1px solid #eee;border-radius:4px"></div>
      <?php else: ?>
        <div style="min-height:88px;border:1px solid <?= $day === $today ? '#1565c0' : '#eee' ?>;border-radius:4px;padding:4px;overflow:hidden">
          <div style="font-size:12px;color:<?= $day === $today ? '#1565c0' : '#666' ?>;margin-bottom:3px"><?= (int)substr($day, -2) ?></div>
          <?php foreach (array_slice($events[$day] ?? [], 0, 4) as $e): ?>
            <a href="<?= $e['url'] ?>" class="badge <?= $e['cls'] ?>" style="display:block;margin-bottom:2px;font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;text-decoration:none"
               title="<?= xclean($e['type'] . '：' . $e['text']) ?>"><?= xclean($e['type']) ?> <?= $e['text'] ?></a>
          <?php endforeach; ?>
          <?php if (count($events[$day] ?? []) > 4): ?>
            <div style="font-size:11px;color:#999">还有 <?= count($events[$day]) - 4 ?> 项…</div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    <?php endforeach; ?>
  </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
