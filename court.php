<?php
// 场地介绍
require_once __DIR__ . '/config.php';
$pdo = db();
$pageTitle = '场地介绍 - ' . (site_config('site_name') ?: '阳光羽毛球培训中心');
$courts = $pdo->query("SELECT * FROM court WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY id ASC")->fetchAll();
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>场地介绍</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('course.php') ?>">课程中心</a>
        <a href="<?= site_url('coach.php') ?>">教练团队</a>
        <a href="<?= site_url('trial_book.php') ?>">预约体验课</a>
    </div>
    <div class="table-wrap"><table class="grid">
        <tr><th>场地名称</th><th>类型</th><th>状态</th></tr>
        <?php foreach ($courts as $c): ?>
            <tr>
                <td><?= xclean($c['name']) ?></td>
                <td><?= xclean($c['type']) ?></td>
                <td><span class="badge green">可用</span></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
