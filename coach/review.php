<?php
// 教练端：课后点评（待填写 / 已发布）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/review.php';
$coach = current_coach();
$pdo = db();
$cid = (int)$coach['id'];

$pending = review_pending_coach($pdo, $cid, 100);
$done = $pdo->prepare("SELECT r.*, s.name AS stu_name, sc.start_time FROM lesson_review r
                       LEFT JOIN student s ON r.student_id = s.id
                       LEFT JOIN schedule sc ON r.schedule_id = sc.id
                       WHERE r.coach_id=? AND r.status=1 AND r.deleted_at=''
                       ORDER BY r.id DESC LIMIT 60");
$done->execute([$cid]);
$doneRows = $done->fetchAll(PDO::FETCH_ASSOC);
$stat = review_stats($pdo, date('Y-m-d', strtotime('-30 days')), date('Y-m-d'));
?>
<div class="card">
    <h2>课后点评</h2>
    <?= msg_html('coach.review') ?>
    <div class="msg info">
        每节课结束后请给每位学员写一条点评（30 秒即可）。家长端能看到全文，可以回执与打分；<b>写完不可自行修改</b>，如需更正请联系管理员。<br>
        常用模板：<span class="muted">今天<u>正手高远球</u>击球点更稳了，<u>步法</u>到位率提升；下次重点练<u>反手过渡</u>。</span>
    </div>

    <div class="stat-row">
        <div class="stat-cell" style="width:33%"><div class="stat-box orange"><div class="num"><?= count($pending) ?></div><div class="lbl">待填写</div></div></div>
        <div class="stat-cell" style="width:33%"><div class="stat-box green"><div class="num"><?= count($doneRows) ?></div><div class="lbl">我已发布（近 60 条）</div></div></div>
        <div class="stat-cell" style="width:34%"><div class="stat-box"><div class="num"><?= $stat['avg'] > 0 ? $stat['avg'] : '—' ?></div><div class="lbl">全站近 30 天平均分</div></div></div>
    </div>

    <h3>待填写</h3>
    <?php if (!$pending): ?>
        <div class="msg ok">没有待填写的点评。</div>
    <?php else: foreach ($pending as $r): ?>
        <div style="border:1px solid #ddd;padding:10px;margin-bottom:10px;background:#fafafa">
            <div style="margin-bottom:6px">
                <b><?= xclean((string)$r['stu_name']) ?></b>
                <span class="muted">· <?= xclean((string)($r['start_time'] ?? '')) ?> · <?= xclean((string)($r['course_name'] ?? '')) ?></span>
            </div>
            <form action="<?= site_url('coach/review_do.php') ?>" method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="submit">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <textarea name="content" rows="3" maxlength="1000" required placeholder="本节课表现、进步点、下节课重点…"></textarea>
                <div style="margin-top:6px">
                    <input type="text" name="tags" maxlength="60" placeholder="标签（逗号分隔，可选）：进步明显,专注度高" style="width:60%;display:inline-block">
                    <button type="submit">提交点评</button>
                </div>
            </form>
        </div>
    <?php endforeach; endif; ?>

    <h3 style="margin-top:18px">我已发布</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th>上课时间</th><th>学员</th><th>点评</th><th>家长回执</th><th>评分</th></tr>
        <?php if (!$doneRows): ?><tr><td colspan="5" style="color:#999;text-align:center">还没有发布过点评</td></tr>
        <?php else: foreach ($doneRows as $r): ?>
        <tr>
            <td><?= xclean((string)($r['start_time'] ?? '—')) ?></td>
            <td><?= xclean((string)$r['stu_name']) ?></td>
            <td><?= xclean(mb_substr((string)$r['content'], 0, 40)) ?><?= mb_strlen((string)$r['content']) > 40 ? '…' : '' ?></td>
            <td><?= $r['ack_at'] !== '' ? '<span class="badge green">已回执</span>' : '<span class="muted">未回执</span>' ?>
                <?php if ($r['parent_msg'] !== ''): ?><div class="muted" style="font-size:12px">家长：<?= xclean(mb_substr((string)$r['parent_msg'], 0, 30)) ?></div><?php endif; ?></td>
            <td><?= (int)$r['score'] > 0 ? (int)$r['score'] . ' 分' : '—' ?></td>
        </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>