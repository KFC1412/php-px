<?php
// 消息中心：聚合在线留言 / 待审请假 / 待审退费 / 待审体验预约 / 学员未读通知
require_once __DIR__ . '/../auth.php';
require_admin_perm('ops');
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '消息中心';

// 标记在线留言已读（POST + CSRF）
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = v_post('act', '', false);
    $id  = v_post_int('id');
    if ($act === 'read' && $id > 0) {
        $pdo->prepare('UPDATE message SET is_read=1 WHERE id=?')->execute([$id]);
        log_operation('留言已读', '留言ID=' . $id);
    }
    header('Location: ' . site_url('admin/inbox.php'));
    exit;
}

$items = [];
// 1) 在线留言（未读优先）
foreach ($pdo->query("SELECT id,name,content,created_at,is_read FROM message WHERE deleted_at='' OR deleted_at IS NULL ORDER BY is_read ASC,id DESC LIMIT 50") as $r) {
    $items[] = [
        'type' => '在线留言', 'tone' => (int)$r['is_read'] === 0 ? 'warn' : 'muted',
        'title' => xclean($r['name']) . '：' . xclean(mb_substr($r['content'], 0, 40)),
        'time' => $r['created_at'],
        'action' => (int)$r['is_read'] === 0
            ? '<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="act" value="read"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button type="submit" class="btn small gray">标已读</button></form>'
                 . ' <a href="' . site_url('admin/message_admin.php') . '" class="btn small">处理</a>'
            : '<a href="' . site_url('admin/message_admin.php') . '" class="btn small gray">查看</a>',
        'sort' => (int)$r['is_read'] === 0 ? 0 : 2,
    ];
}
// 2) 待审请假（按权限）
if (admin_can('leave')) {
    foreach ($pdo->query("SELECT l.id,l.reason,l.created_at,s.name FROM leave_apply l LEFT JOIN student s ON s.id=l.student_id WHERE l.audit_status=0 ORDER BY l.id DESC LIMIT 50") as $r) {
        $items[] = ['type' => '待审请假', 'tone' => 'warn',
            'title' => xclean($r['name'] ?? '学员') . '：' . xclean(mb_substr($r['reason'], 0, 40)),
            'time' => $r['created_at'], 'sort' => 0,
            'action' => '<a href="' . site_url('admin/leave.php') . '" class="btn small">审核</a>'];
    }
}
// 3) 待审退费
if (admin_can('finance')) {
    foreach ($pdo->query("SELECT r.id,r.amount,r.reason,r.created_at,s.name FROM refund_apply r LEFT JOIN student s ON s.id=r.student_id WHERE r.status=0 ORDER BY r.id DESC LIMIT 50") as $r) {
        $items[] = ['type' => '待审退费', 'tone' => 'warn',
            'title' => xclean($r['name'] ?? '学员') . ' · ¥' . number_format((float)$r['amount'], 2),
            'time' => $r['created_at'], 'sort' => 0,
            'action' => '<a href="' . site_url('admin/refund.php') . '" class="btn small">审核</a>'];
    }
}
// 4) 待跟进体验预约
if (admin_can('ops')) {
    foreach ($pdo->query("SELECT id,name,phone,created_at,status FROM trial_book WHERE (status=0 OR status='') AND (deleted_at='' OR deleted_at IS NULL) ORDER BY id DESC LIMIT 50") as $r) {
        $items[] = ['type' => '体验预约', 'tone' => 'warn',
            'title' => xclean($r['name']) . ' · ' . xclean($r['phone']),
            'time' => $r['created_at'], 'sort' => 0,
            'action' => '<a href="' . site_url('admin/trial_admin.php') . '" class="btn small">跟进</a>'];
    }
}
// 5) 学员未读通知（统计，不逐条列）
$unreadNotices = (int)$pdo->query("SELECT COUNT(*) FROM notice_user WHERE is_read=0 AND (deleted_at='' OR deleted_at IS NULL)")->fetchColumn();

usort($items, fn($a, $b) => ($a['sort'] <=> $b['sort']) ?: strcmp($b['time'], $a['time']));
$pending = count(array_filter($items, fn($x) => $x['sort'] === 0));
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>消息中心</h2>
  <p style="color:#646a73;font-size:13px;margin:0 0 14px">
    统一查看待办与留言。当前 <b style="color:#d93026"><?= $pending ?></b> 条待处理；学员侧另有 <b><?= $unreadNotices ?></b> 条未读通知。
  </p>
  <?php if (!$items): ?>
    <div class="msg">暂无消息。</div>
  <?php else: ?>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th style="width:90px">类型</th><th>内容</th><th style="width:150px">时间</th><th style="width:150px">操作</th></tr></thead>
    <tbody>
    <?php foreach ($items as $it): ?>
      <tr>
        <td><span class="badge <?= $it['tone'] === 'warn' ? 'red' : 'gray' ?>"><?= xclean($it['type']) ?></span></td>
        <td><?= $it['title'] ?></td>
        <td style="color:#999"><?= xclean($it['time']) ?></td>
        <td><?= $it['action'] ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
