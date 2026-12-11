<?php
// 家长端：站内通知（打开即把未读标记为已读，家长替孩子确认"已阅"）
// 2026-12-10 新增
require_once __DIR__ . '/header.php';
$pdo = db();
$sid = (int)$pa['student_id'];

$stmt = $pdo->prepare("SELECT id,title,content,is_read,created_at FROM notice_user WHERE student_id=? ORDER BY id DESC LIMIT 100");
$stmt->execute([$sid]);
$list = $stmt->fetchAll();

// 打开页面即标记已读：家长看过了，学员端就不必再看到红点
if ($list) {
    $pdo->prepare("UPDATE notice_user SET is_read=1 WHERE student_id=? AND is_read=0")->execute([$sid]);
}

$pageTitle = '通知';
?>
<div class="card">
    <h2>站内通知</h2>
    <?php if (!$list): ?>
        <div style="color:#999;font-size:13px">暂无通知</div>
    <?php else: ?>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:140px">时间</th><th style="width:180px">标题</th><th>内容</th></tr>
            <?php foreach ($list as $n): ?>
                <tr class="<?= (int)$n['is_read'] === 0 ? 'hl-yellow' : '' ?>">
                    <td><?= xclean(substr($n['created_at'], 0, 16)) ?></td>
                    <td><?= xclean($n['title']) ?></td>
                    <td style="word-break:break-word"><?= xclean($n['content']) ?></td>
                </tr>
            <?php endforeach; ?>
        </table></div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>