<?php
// 学员端：我的成长档案 + 课后点评（可回执 + 打分）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/review.php';
require_once __DIR__ . '/../lib/eval.php';
require_once __DIR__ . '/../lib/review_photo.php';
$stu = current_student();
$pdo = db();
$sid = (int)$stu['id'];
$pageTitle = '成长档案';

$reviews = review_of_student($pdo, $sid, 30, true);
$evals   = eval_list($pdo, $sid, false);
$latest  = $evals[0] ?? null;
$techT   = eval_tech_trend($pdo, $sid);
$trend   = eval_trend($pdo, $sid);
?>
<div class="card">
    <h2>我的成长档案</h2>
    <?= msg_html('student.eval') ?>
    <?php if (!$latest): ?>
        <div class="msg info">还没有体测记录。教练做完成长评估后，这里会显示你的身体数据与技术等级变化。</div>
    <?php else: ?>
        <div class="msg info">
            <b><?= xclean((string)$latest['eval_date']) ?></b> 评估 · 教练 <?= xclean((string)($latest['coach_name'] ?? '')) ?: '—' ?><br>
            <?= xclean((string)$latest['comment']) ?>
        </div>
        <div class="table-wrap"><table class="grid">
            <tr><th>身高</th><th>体重</th><th>握力</th><th>立定跳远</th><th>往返跑</th></tr>
            <tr>
                <td><?= $latest['height'] > 0 ? $latest['height'] . ' cm' : '—' ?></td>
                <td><?= $latest['weight'] > 0 ? $latest['weight'] . ' kg' : '—' ?></td>
                <td><?= $latest['grip'] > 0 ? $latest['grip'] . ' kg' : '—' ?></td>
                <td><?= $latest['jump'] > 0 ? $latest['jump'] . ' cm' : '—' ?></td>
                <td><?= $latest['shuttle'] > 0 ? $latest['shuttle'] . ' s' : '—' ?></td>
            </tr>
        </table></div>

        <?php if ($techT): ?>
        <h3 style="margin-top:14px">技术等级变化</h3>
        <div class="table-wrap"><table class="grid">
            <tr><th>考核项</th><th>历次等级</th><th>变化</th></tr>
            <?php foreach ($techT as $item => $hist): ?>
            <tr>
                <td><?= xclean($item) ?></td>
                <td><?php foreach ($hist as $h): ?><span class="badge <?= $h[1] === 'A' ? 'green' : ($h[1] === 'D' ? 'red' : 'blue') ?>" style="margin-right:4px"><?= xclean($h[1]) ?></span><?php endforeach; ?></td>
                <td><?= xclean(eval_tech_delta($hist)) ?: '—' ?></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>

        <?php if (count($evals) > 1): ?>
        <h3 style="margin-top:14px">体测历史</h3>
        <div class="table-wrap"><table class="grid">
            <tr><th>日期</th><th>身高</th><th>体重</th><th>握力</th><th>跳远</th><th>往返跑</th></tr>
            <?php foreach ($evals as $e): ?>
            <tr>
                <td><?= xclean((string)$e['eval_date']) ?></td>
                <td><?= $e['height'] > 0 ? $e['height'] : '—' ?></td>
                <td><?= $e['weight'] > 0 ? $e['weight'] : '—' ?></td>
                <td><?= $e['grip'] > 0 ? $e['grip'] : '—' ?></td>
                <td><?= $e['jump'] > 0 ? $e['jump'] : '—' ?></td>
                <td><?= $e['shuttle'] > 0 ? $e['shuttle'] : '—' ?></td>
            </tr>
            <?php endforeach; ?>
        </table></div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h2>教练课后点评</h2>
    <?php if (!$reviews): ?>
        <div class="msg info">还没有点评。课程上完后教练会为你写一条。</div>
    <?php else: foreach ($reviews as $r): ?>
        <div style="border:1px solid #e0e0e0;padding:10px;margin-bottom:12px;border-radius:4px">
            <div style="margin-bottom:6px">
                <b><?= xclean((string)($r['coach_name'] ?? '教练')) ?></b>
                <span class="muted">· <?= xclean((string)($r['start_time'] ?? '')) ?></span>
                <?php if ($r['ack_at'] !== ''): ?><span class="badge green" style="margin-left:6px">已回执</span><?php endif; ?>
            </div>
            <div style="line-height:1.8;white-space:pre-wrap"><?= xclean((string)$r['content']) ?></div>
            <?php if ($r['tags'] !== ''): ?>
                <div style="margin-top:6px"><?php foreach (array_filter(array_map('trim', explode(',', (string)$r['tags']))) as $t): ?>
                    <span class="badge blue"><?= xclean($t) ?></span><?php endforeach; ?></div>
            <?php endif; ?>
            <?php if ((int)$r['score'] === 0): ?>
            <form action="<?= site_url('student/my_eval_do.php') ?>" method="post" style="margin-top:8px">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="score">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                给这节课打分：
                <?php for ($i = 1; $i <= 5; $i++): ?>
                    <button type="submit" name="score" value="<?= $i ?>" class="btn small <?= $i >= 4 ? '' : 'gray' ?>"><?= $i ?> 分</button>
                <?php endfor; ?>
            </form>
            <?php else: ?>
                <div style="margin-top:6px">我的评分：<b><?= (int)$r['score'] ?> 分</b></div>
            <?php endif; ?>
            <?php if ($r['ack_at'] === ''): ?>
            <form action="<?= site_url('student/my_eval_do.php') ?>" method="post" style="margin-top:6px">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="ack">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <button type="submit" class="small gray">我已看过</button>
            </form>
            <?php endif; ?>
            <?= review_photo_block_html($pdo, (int)$r['id'], '', false) ?>
        </div>
    <?php endforeach; endif; ?>
</div>
<script src="<?= asset_url('static/js/photo_lightbox.js') ?>"></script>
<?php require __DIR__ . '/footer.php'; ?>