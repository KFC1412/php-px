<?php
// 数据体检：列出业务数据中的矛盾/异常，每条可一键跳转到处理页（纯只读）
require_once __DIR__ . '/../auth.php';
require_admin_perm('db');
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '数据体检';

$today = date('Y-m-d');
$issues = [];
$add = function (string $level, string $cat, string $desc, int $cnt, string $link, string $perm = '') use (&$issues) {
    if ($perm !== '' && !admin_can($perm)) return;      // 无权限的项不展示
    if ($cnt <= 0) return;
    $issues[] = compact('level', 'cat', 'desc', 'cnt', 'link');
};

// 1) 课时为负
$n = (int)$pdo->query("SELECT COUNT(*) FROM student WHERE IFNULL(deleted_at,'')='' AND remain_lesson<0")->fetchColumn();
$add('danger', '课时异常', '学员剩余课时为负（签到/扣课产生）', $n, site_url('admin/student.php'), 'people');

// 2) 在读学员无生效合同
$n = (int)$pdo->query("SELECT COUNT(*) FROM student s WHERE s.status=1 AND IFNULL(s.deleted_at,'')=''
    AND NOT EXISTS (SELECT 1 FROM contract c WHERE c.student_id=s.id AND c.status=2 AND IFNULL(c.deleted_at,'')='')")->fetchColumn();
$add('warn', '合同缺失', '在读学员没有生效合同（上课存在计费风险）', $n, site_url('admin/contract_hub.php'), 'contract');

// 3) 生效合同已过结束日期
$n = (int)$pdo->query("SELECT COUNT(*) FROM contract WHERE status=2 AND IFNULL(deleted_at,'')=''
    AND end_date<>'' AND end_date<'{$today}'")->fetchColumn();
$add('warn', '合同过期', '生效合同的结束日期已过（需续签或确认延期）', $n, site_url('admin/contract_hub.php'), 'contract');

// 4) 排课卡在"请假待审"超过 7 天
$cut7 = date('Y-m-d H:i:s', strtotime('-7 days'));
$n = (int)$pdo->query("SELECT COUNT(*) FROM schedule WHERE status=2 AND IFNULL(deleted_at,'')=''
    AND updated_at<'{$cut7}'")->fetchColumn();
$add('warn', '排课滞留', '排课停在「请假待审」超过 7 天未处理', $n, site_url('admin/leave.php'), 'leave');

// 5) 待审请假超 3 天
$cut3 = date('Y-m-d H:i:s', strtotime('-3 days'));
$n = (int)$pdo->query("SELECT COUNT(*) FROM leave_apply WHERE audit_status=0 AND created_at<'{$cut3}'")->fetchColumn();
$add('warn', '请假积压', '请假申请待审超过 3 天', $n, site_url('admin/leave.php'), 'leave');

// 6) 待审退费超 3 天
if (admin_can('finance')) {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM refund_apply WHERE status=0 AND created_at<'{$cut3}'")->fetchColumn();
    $add('warn', '退费积压', '退费申请待审超过 3 天', $n, site_url('admin/refund.php'), 'finance');
}

// 7) 未来排课的学员课时不足
$n = (int)$pdo->query("SELECT COUNT(DISTINCT s.id) FROM schedule sc JOIN student s ON s.id=sc.student_id
    WHERE sc.start_time>='{$today} 00:00:00' AND sc.status IN (0,4) AND IFNULL(sc.deleted_at,'')=''
    AND s.remain_lesson<1")->fetchColumn();
$add('danger', '课时不足', '已有未来排课但学员剩余课时 < 1（可能扣成负课时）', $n, site_url('admin/schedule.php'), 'schedule');

// 8) 未读在线留言
$n = (int)$pdo->query("SELECT COUNT(*) FROM message WHERE is_read=0 AND IFNULL(deleted_at,'')=''")->fetchColumn();
$add('info', '未读留言', '在线留言未读（可在消息中心处理）', $n, site_url('admin/inbox.php'), 'ops');

// 9) 体验预约未跟进超 7 天
$n = (int)$pdo->query("SELECT COUNT(*) FROM trial_book WHERE (status=0 OR status='') AND IFNULL(deleted_at,'')=''
    AND created_at<'{$cut7}'")->fetchColumn();
$add('info', '体验待跟进', '体验预约超过 7 天未跟进', $n, site_url('admin/trial_admin.php'), 'ops');

// 10) 排课无场地
$n = (int)$pdo->query("SELECT COUNT(*) FROM schedule WHERE court_id=0 AND status IN (0,4) AND IFNULL(deleted_at,'')=''
    AND start_time>='{$today} 00:00:00'")->fetchColumn();
$add('info', '场地待定', '未来排课未指定场地', $n, site_url('admin/schedule.php'), 'schedule');

$byLevel = ['danger' => 0, 'warn' => 0, 'info' => 0];
foreach ($issues as $x) $byLevel[$x['level']] += $x['cnt'];
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>数据体检</h2>
  <p style="color:#646a73;font-size:13px;margin:0 0 14px">
    自动扫描业务数据中的矛盾与积压。只读检查，不会修改任何数据；点击条目可跳转到处理页面。
  </p>
  <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:18px">
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">严重</div><div style="font-size:22px;color:#d93026"><?= $byLevel['danger'] ?></div></div>
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">警告</div><div style="font-size:22px;color:#ef6c00"><?= $byLevel['warn'] ?></div></div>
    <div style="background:#f7f8fa;border-radius:8px;padding:12px"><div style="color:#999;font-size:12px">提示</div><div style="font-size:22px;color:#1565c0"><?= $byLevel['info'] ?></div></div>
  </div>

  <?php if (!$issues): ?>
    <div class="msg">很好，未发现数据异常。</div>
  <?php else: ?>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th style="width:90px">级别</th><th style="width:120px">类别</th><th>说明</th><th style="width:70px">数量</th><th style="width:90px">操作</th></tr></thead>
    <tbody>
    <?php foreach ($issues as $x): ?>
      <tr>
        <td><span class="badge <?= $x['level'] === 'danger' ? 'red' : ($x['level'] === 'warn' ? 'orange' : 'blue') ?>">
          <?= $x['level'] === 'danger' ? '严重' : ($x['level'] === 'warn' ? '警告' : '提示') ?></span></td>
        <td><?= xclean($x['cat']) ?></td>
        <td><?= xclean($x['desc']) ?></td>
        <td><b><?= (int)$x['cnt'] ?></b></td>
        <td><a href="<?= $x['link'] ?>" class="btn small">查看</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <p style="color:#999;font-size:12px;margin-top:12px">
    说明：规则基于业务常识（如"在读无合同""课时为负"），阈值（待审超 3 天/7 天）仅作提醒，不代表错误。请结合实际情况判断。
  </p>
</div>
<?php require __DIR__ . '/footer.php'; ?>
