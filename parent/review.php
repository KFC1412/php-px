<?php
// 家长端：课后点评（回执 + 打分）与孩子成长档案（只读）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/review.php';
require_once __DIR__ . '/../lib/eval.php';
require_once __DIR__ . '/../lib/review_photo.php';
$pa = current_parent();
$pdo = db();
$sid = (int)$pa['student_id'];
$pageTitle = '点评与档案';

$reviews = review_of_student($pdo, $sid, 30, true);
$evals   = eval_list($pdo, $sid, false);
$trend   = eval_trend($pdo, $sid);
$latest  = $evals[0] ?? null;
?>
<div class="card">
    <h2>教练点评</h2>
    <?= msg_html('parent.review') ?>
    <?php if (!$reviews): ?>
        <div class="msg info">还没有教练点评。课程上完后教练会填写，届时这里会出现并推送站内通知。</div>
    <?php else: foreach ($reviews as $r): ?>
        <div style="border:1px solid #e0e0e0;padding:10px;margin-bottom:12px;border-radius:4px">
            <div style="margin-bottom:6px">
                <b><?= xclean((string)($r['coach_name'] ?? '教练')) ?></b>
                <span class="muted">· <?= xclean((string)($r['start_time'] ?? '')) ?> · <?= xclean((string)($r['course_name'] ?? '')) ?></span>
                <?php if ($r['ack_at'] !== ''): ?><span class="badge green" style="margin-left:6px">已回执</span><?php endif; ?>
            </div>
            <div style="line-height:1.8;white-space:pre-wrap"><?= xclean((string)$r['content']) ?></div>
            <?php if ($r['tags'] !== ''): ?>
                <div style="margin-top:6px"><?php foreach (array_filter(array_map('trim', explode(',', (string)$r['tags']))) as $t): ?>
                    <span class="badge blue"><?= xclean($t) ?></span><?php endforeach; ?></div>
            <?php endif; ?>

            <?php if ((int)$r['score'] === 0): ?>
            <form action="<?= site_url('parent/review_do.php') ?>" method="post" style="margin-top:8px">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="score">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                给这节课打分：
                <?php for ($i = 1; $i <= 5; $i++): ?>
                    <button type="submit" name="score" value="<?= $i ?>" class="btn small <?= $i >= 4 ? '' : 'gray' ?>"><?= $i ?> 分</button>
                <?php endfor; ?>
            </form>
            <?php else: ?>
                <div style="margin-top:6px">评分：<b><?= (int)$r['score'] ?> 分</b>
                    <span class="muted">（<?= $r['score_by'] === 'parent' ? '家长' : '学员' ?>打分 <?= xclean((string)$r['score_at']) ?>）</span></div>
            <?php endif; ?>

            <?php if ($r['ack_at'] === ''): ?>
            <form action="<?= site_url('parent/review_do.php') ?>" method="post" style="margin-top:8px">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="ack">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="text" name="msg" maxlength="200" placeholder="给教练留句话（可选）" style="width:60%;display:inline-block">
                <button type="submit" class="small">已阅并回执</button>
            </form>
            <?php elseif ($r['parent_msg'] !== ''): ?>
                <div class="muted" style="margin-top:6px">我的留言：<?= xclean((string)$r['parent_msg']) ?></div>
            <?php endif; ?>
            <?= review_photo_block_html($pdo, (int)$r['id'], '', false) ?>
        </div>
    <?php endforeach; endif; ?>
</div>

<div class="card">
    <h2>孩子成长档案</h2>
    <?php if (!$latest): ?>
        <div class="msg info">暂无体测记录。教练会定期做体测与技术评估，结果会同步到这里。</div>
    <?php else: ?>
        <div class="msg info">
            最近评估：<b><?= xclean((string)$latest['eval_date']) ?></b>　评估教练：<?= xclean((string)($latest['coach_name'] ?? '')) ?: '—' ?><br>
            <?= xclean((string)$latest['comment']) ?>
        </div>
        <div class="table-wrap"><table class="grid">
            <tr><th>项目</th><th>身高</th><th>体重</th><th>握力</th><th>立定跳远</th><th>往返跑</th></tr>
            <tr>
                <td>最近一次</td>
                <td><?= $latest['height'] > 0 ? $latest['height'] . ' cm' : '—' ?></td>
                <td><?= $latest['weight'] > 0 ? $latest['weight'] . ' kg' : '—' ?></td>
                <td><?= $latest['grip'] > 0 ? $latest['grip'] . ' kg' : '—' ?></td>
                <td><?= $latest['jump'] > 0 ? $latest['jump'] . ' cm' : '—' ?></td>
                <td><?= $latest['shuttle'] > 0 ? $latest['shuttle'] . ' s' : '—' ?></td>
            </tr>
        </table></div>

        <?php $tw = eval_tech($latest['tech']); if ($tw): ?>
        <h3 style="margin-top:14px">技术等级（最近一次）</h3>
        <div class="table-wrap"><table class="grid">
            <tr><th>考核项</th><th>等级</th><th>考核项</th><th>等级</th></tr>
            <?php $items = array_keys($tw); for ($i = 0; $i < count($items); $i += 2): ?>
            <tr>
                <td><?= xclean($items[$i]) ?></td><td><?= eval_grade_label($tw[$items[$i]]) ?></td>
                <td><?= isset($items[$i + 1]) ? xclean($items[$i + 1]) : '' ?></td>
                <td><?= isset($items[$i + 1]) ? eval_grade_label($tw[$items[$i + 1]]) : '' ?></td>
            </tr>
            <?php endfor; ?>
        </table></div>
        <?php endif; ?>

        <?php if ($trend): ?>
        <h3 style="margin-top:14px">历史记录</h3>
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
<script src="<?= asset_url('static/js/photo_lightbox.js') ?>"></script>
<?php require __DIR__ . '/footer.php'; ?>