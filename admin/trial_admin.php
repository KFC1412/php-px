<?php
// 管理员体验课预约管理
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();
$act = $_GET['act'] ?? 'list';

// 标记状态切换
// 必须在 require header.php（会立即输出 HTML）之前跳转，否则 header() 失效
if ($act === 'status' && (int)($_GET['id'] ?? 0) > 0) {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $id = (int)$_GET['id'];
    $v = (int)($_GET['v'] ?? 0);
    if (in_array($v, [0,1,2], true)) {
        $pdo->prepare("UPDATE trial_book SET status=? WHERE id=?")->execute([$v, $id]);
        log_operation('体验预约状态', '预约ID=' . $id . ' 状态=' . $v);
    }
    header('Location: ' . site_url('admin/trial_admin.php?msg=ok'));
    exit;
}

require __DIR__ . '/header.php';

$list = $pdo->query("SELECT tb.*, cr.name AS course_name FROM trial_book tb LEFT JOIN course cr ON tb.course_id = cr.id ORDER BY tb.status ASC, tb.id DESC")->fetchAll();
$statusMap = [0=>'未联系',1=>'已联系',2=>'已转化'];
$statusCls = [0=>'orange',1=>'blue',2=>'green'];
?>
<div class="card">
    <h2>体验课预约管理</h2>
<?= msg_html('admin.trial_admin') ?>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>姓名</th><th>手机号</th><th>课程</th><th>期望时间</th><th>备注</th><th>状态</th><th>提交时间</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="9" style="color:#999;text-align:center">暂无预约</td></tr>
        <?php else: foreach ($list as $t): ?>
            <tr>
                <td><?= (int)$t['id'] ?></td>
                <td><?= xclean($t['name']) ?></td>
                <td><?= xclean($t['phone']) ?></td>
                <td><?= xclean($t['course_name'] ?: '不限') ?></td>
                <td><?= xclean($t['book_time']) ?></td>
                <td><?= xclean($t['remark']) ?></td>
                <td><span class="badge <?= $statusCls[$t['status']] ?? 'gray' ?>"><?= $statusMap[$t['status']] ?? '?' ?></span></td>
                <td><?= xclean($t['created_at']) ?></td>
                <td>
                    <?php if ($t['status'] == 0): ?>
                        <a href="<?= site_url('admin/trial_admin.php?act=status&id=' . $t['id'] . '&v=1&csrf_token=' . csrf_token()) ?>" class="btn small">标记已联系</a>
                    <?php endif; ?>
                    <?php if ($t['status'] != 2): ?>
                        <a href="<?= site_url('admin/trial_admin.php?act=status&id=' . $t['id'] . '&v=2&csrf_token=' . csrf_token()) ?>" class="btn small">标记已转化</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
