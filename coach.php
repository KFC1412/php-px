<?php
// 教练团队（列表 + 详情弹窗）
// 详情改为 AJAX 弹窗，不再有 coach.php?id=N 实际页面
require_once __DIR__ . '/config.php';
$pdo = db();

$pageTitle = '教练团队 - ' . (site_config('site_name') ?: '阳光羽毛球培训中心');
$coaches = $pdo->query("SELECT * FROM coach WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY id ASC")->fetchAll();
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>教练团队</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('course.php') ?>">课程中心</a>
        <a href="<?= site_url('court.php') ?>">训练场地</a>
        <a href="<?= site_url('trial_book.php') ?>">预约体验课</a>
    </div>
    <div class="stat-row">
        <?php if (!$coaches): ?>
            <div style="color:#999;text-align:center;padding:20px;">暂无在职教练</div>
        <?php else: foreach ($coaches as $k): ?>
            <div class="stat-cell" style="width:25%">
                <div class="stat-box" style="text-align:center">
                    <?php if ($k['avatar']): ?>
                        <img src="<?= site_url($k['avatar']) ?>" alt="" style="width:120px;height:120px;border:1px solid #ddd;">
                    <?php else: ?>
                        <div style="width:120px;height:120px;background:#eee;line-height:120px;display:inline-block;color:#999;">无图</div>
                    <?php endif; ?>
                    <div style="font-weight:bold;margin-top:8px;"><?= xclean($k['name']) ?></div>
                    <div class="lbl"><?= xclean($k['skill']) ?></div>
                    <button class="small" onclick="showCoachDetail(<?= (int)$k['id'] ?>)">查看详情</button>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </div>
</div>

<?php require __DIR__ . '/footer.php'; ?>
