<?php
// 课后点评管理：待填写 / 已发布 / 家长回执 / 满意度评分（管理员可代填）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/review.php';
require_once __DIR__ . '/../lib/review_photo.php';
$pdo = db();
$pageTitle = '课后点评';

$statusF = isset($_GET['status']) && $_GET['status'] !== '' ? (int)$_GET['status'] : null;
$coachF  = (int)($_GET['coach_id'] ?? 0);
$lowF    = ($_GET['low'] ?? '') === '1';
$followF = ($_GET['follow'] ?? '') === '1';
$editId  = (int)($_GET['edit'] ?? 0);

$sql = "SELECT r.*, s.name AS stu_name, s.phone AS stu_phone, sc.start_time, co.name AS course_name,
               ch.name AS coach_name
        FROM lesson_review r
        LEFT JOIN student s ON r.student_id = s.id
        LEFT JOIN schedule sc ON r.schedule_id = sc.id
        LEFT JOIN course co ON sc.course_id = co.id
        LEFT JOIN coach ch ON r.coach_id = ch.id
        WHERE r.deleted_at=''";
$cond = []; $prm = [];
if ($statusF !== null) { $cond[] = "r.status=?"; $prm[] = $statusF; }
if ($coachF > 0) { $cond[] = "r.coach_id=?"; $prm[] = $coachF; }
if ($lowF) { $cond[] = "r.score>0 AND r.score<=3"; }
if ($followF) { $cond[] = "r.follow_status=1"; }
if ($cond) $sql .= " AND " . implode(' AND ', $cond);
$sql .= " ORDER BY CASE WHEN r.follow_status=1 THEN 0 WHEN r.status=0 THEN 1 ELSE 2 END, r.id DESC LIMIT 300";
$st = $pdo->prepare($sql);
$st->execute($prm);
$list = $st->fetchAll(PDO::FETCH_ASSOC);

$from = date('Y-m-d', strtotime('-30 days'));
$stat = review_stats($pdo, $from, date('Y-m-d'));
$rank = review_coach_rank($pdo, 90);
$coaches = $pdo->query("SELECT id,name FROM coach WHERE deleted_at='' ORDER BY name ASC")->fetchAll();

$editing = null;
if ($editId > 0) {
    foreach ($list as $r) { if ((int)$r['id'] === $editId) { $editing = $r; break; } }
    if (!$editing) {
        $q = $pdo->prepare("SELECT r.*, s.name AS stu_name, sc.start_time FROM lesson_review r
                            LEFT JOIN student s ON r.student_id=s.id LEFT JOIN schedule sc ON r.schedule_id=sc.id WHERE r.id=?");
        $q->execute([$editId]);
        $editing = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
?>
<div class="card">
    <h2>课后点评与满意度</h2>
<?= (isset($_GET['err']) && $_GET['err'] !== '') ? msg_raw($_GET['err'], 'err') : msg_html('admin.review') ?>
    <div class="msg info">
        流程：<b>课程完成</b>（教练结束上课 / 管理员标记已上完）→ 自动生成「待填写」→ 教练在教练端填写 →
        学员端与家长端可见、可回执、可打 1~5 分 → 低分（≤3）在下方筛选并记入操作日志。<br>
        点评是「课」产生的：一节多人课会生成多条待填写，<b>已请假的学员不生成</b>（他没上课，没什么可评）。
    </div>

    <div class="stat-row">
        <div class="stat-cell" style="width:20%"><div class="stat-box"><div class="num"><?= $stat['total'] ?></div><div class="lbl">近 30 天点评</div></div></div>
        <div class="stat-cell" style="width:20%"><div class="stat-box orange"><div class="num"><?= $stat['total'] - $stat['published'] ?></div><div class="lbl">待教练填写</div></div></div>
        <div class="stat-cell" style="width:20%"><div class="stat-box"><div class="num"><?= $stat['ack_rate'] ?>%</div><div class="lbl">家长回执率</div></div>
            <div class="stat-foot"><?= $stat['ack'] ?> / <?= $stat['published'] ?> 条已回执</div></div>
        <div class="stat-cell" style="width:20%"><div class="stat-box"><div class="num"><?= $stat['avg'] > 0 ? $stat['avg'] : '—' ?></div><div class="lbl">平均满意度</div></div>
            <div class="stat-foot"><?= $stat['scored'] ?> 条已评分</div></div>
        <div class="stat-cell" style="width:20%"><div class="stat-box" style="border-color:#c62828"><div class="num" style="color:#c62828"><?= $stat['low'] ?></div><div class="lbl">低分（≤3）</div></div>
            <div class="stat-foot"><?= $stat['follow_todo'] > 0 ? '<a href="' . site_url('admin/review.php?follow=1') . '" style="color:#c62828">待跟进 ' . $stat['follow_todo'] . ' 条 ›</a>' : '无待跟进' ?></div></div>
    </div>

    <div class="btnbar">
        <a class="btn gray small" href="<?= site_url('admin/review.php') ?>">全部</a>
        <a class="btn gray small" href="<?= site_url('admin/review.php?status=0') ?>">待填写</a>
        <a class="btn gray small" href="<?= site_url('admin/review.php?status=1') ?>">已发布</a>
        <a class="btn gray small" href="<?= site_url('admin/review.php?low=1') ?>">只看低分</a>
        <a class="btn gray small" href="<?= site_url('admin/review.php?follow=1') ?>">待跟进<?= $stat['follow_todo'] > 0 ? '（' . $stat['follow_todo'] . '）' : '' ?></a>
        <form method="get" style="display:inline-block;margin-left:8px">
            <?php if ($lowF): ?><input type="hidden" name="low" value="1"><?php endif; ?>
            <select name="coach_id" onchange="this.form.submit()" style="width:auto;display:inline-block">
                <option value="0">全部教练</option>
                <?php foreach ($coaches as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $coachF === (int)$c['id'] ? 'selected' : '' ?>><?= xclean($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if ($editing): ?>
    <div style="border:1px solid #ddd;padding:10px;margin-bottom:12px;background:#fafafa">
        <form action="<?= site_url('admin/review_do.php') ?>" method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="submit">
            <input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
            <div class="form-row"><label>学员 / 课程</label>
                <div class="ctrl"><?= xclean((string)$editing['stu_name']) ?> · <?= xclean((string)($editing['start_time'] ?? '')) ?></div></div>
            <div class="form-row"><label>点评内容</label>
                <div class="ctrl"><textarea name="content" rows="4" maxlength="1000" required placeholder="例：今天正手高远球击球点明显提前，步法到位率提升；下次课重点练反手过渡。"><?= xclean((string)$editing['content']) ?></textarea></div></div>
            <div class="form-row"><label>标签</label>
                <div class="ctrl"><input type="text" name="tags" maxlength="60" placeholder="逗号分隔，如：进步明显,专注度高" value="<?= xclean((string)$editing['tags']) ?>"></div></div>
            <div class="form-row"><label>现场照片</label>
                <div class="ctrl"><input type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp,image/gif" data-review-photo-input="1" style="font-size:12px">
                    <span class="muted" style="font-size:11px">可选 1~3 张；自动读 Exif 存为同名 JSON、压缩 ≤20KB 并编号</span></div></div>
            <div class="form-row"><label></label>
                <div class="ctrl"><button type="submit">代填并发布</button>
                    <a class="btn gray" href="<?= site_url('admin/review.php') ?>">取消</a></div></div>
        </form>
    </div>
    <?php endif; ?>

    <div class="table-wrap"><table class="grid">
        <tr><th>上课时间</th><th>学员</th><th>教练</th><th>状态</th><th>点评</th><th>评分</th><th>家长回执</th><th>跟进</th><th>操作</th></tr>
        <?php if (!$list): ?><tr><td colspan="9" style="color:#999;text-align:center">暂无点评记录（课程标记已上完后会自动生成）</td></tr>
        <?php else: foreach ($list as $r): ?>
        <tr<?= (int)$r['follow_status'] === 1 ? ' style="background:#fff8e1"' : (((int)$r['score'] > 0 && (int)$r['score'] <= 3) ? ' style="background:#fff5f5"' : '') ?>>
            <td><?= xclean((string)($r['start_time'] ?? '—')) ?></td>
            <td><?= xclean((string)$r['stu_name']) ?></td>
            <td><?= xclean((string)$r['coach_name']) ?: '—' ?></td>
            <td><?= (int)$r['status'] === 1 ? '<span class="badge green">已发布</span>' : '<span class="badge orange">待填写</span>' ?></td>
            <td><?= xclean(mb_substr((string)$r['content'], 0, 40)) ?><?= mb_strlen((string)$r['content']) > 40 ? '…' : '' ?></td>
            <td><?= (int)$r['score'] > 0 ? '<b>' . (int)$r['score'] . '</b> 分 <span class="muted">(' . xclean((string)$r['score_by']) . ')</span>' : '—' ?></td>
            <td><?= $r['ack_at'] !== '' ? '<span class="badge blue">' . xclean((string)$r['ack_by']) . '</span><div class="muted" style="font-size:12px">' . xclean(mb_substr((string)$r['parent_msg'], 0, 20)) . '</div>' : '<span class="muted">未回执</span>' ?></td>
            <td>
                <?php if ((int)($r['follow_status'] ?? 0) === 1): ?>
                    <span class="badge orange">待跟进</span>
                    <details style="margin-top:4px">
                        <summary style="cursor:pointer;color:#06c;font-size:12px">填写结论</summary>
                        <form action="<?= site_url('admin/review_do.php') ?>" method="post" style="margin-top:4px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="follow">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="text" name="note" maxlength="300" required placeholder="联系了谁、结果如何" style="font-size:12px">
                            <button type="submit" class="small">记录</button>
                        </form>
                    </details>
                <?php elseif ((int)($r['follow_status'] ?? 0) === 2): ?>
                    <span class="badge green">已跟进</span>
                    <details style="margin-top:4px">
                        <summary style="cursor:pointer;color:#06c;font-size:12px">看结论</summary>
                        <div class="muted" style="font-size:12px;max-width:220px"><?= xclean((string)$r['follow_note']) ?><br>
                            <?= xclean((string)$r['follow_at']) ?> <?= xclean((string)$r['follow_by']) ?></div>
                    </details>
                <?php else: ?>
                    <span class="muted">—</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ((int)$r['status'] === 0): ?>
                    <a class="btn small" href="<?= site_url('admin/review.php?edit=' . (int)$r['id'] . ($coachF ? '&coach_id=' . $coachF : '')) ?>">代填</a>
                <?php endif; ?>
                <a class="btn small gray" href="<?= site_url('admin/review.php?coach_id=' . (int)$r['coach_id']) ?>">该教练</a>
                <a class="btn small red" href="<?= site_url('admin/review_do.php?act=del&id=' . (int)$r['id'] . '&csrf_token=' . csrf_token()) ?>"
                   onclick="return confirm('移入回收站？')">删除</a>
            </td>
        </tr>
        <tr><td colspan="9" style="background:#fafafa"><?= review_photo_block_html($pdo, (int)$r['id'], site_url('admin/review_photo_do.php'), true) ?></td></tr>
        <?php endforeach; endif; ?>
    </table></div>

    <?php if ($rank): ?>
    <h3 style="margin-top:18px">教练满意度（近 90 天，按已评分点评）</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th>教练</th><th>评分条数</th><th>平均分</th><th>低分条数</th><th>结论</th></tr>
        <?php foreach ($rank as $r): $avg = (float)$r['avg_score']; ?>
        <tr>
            <td><?= xclean((string)$r['name']) ?></td>
            <td><?= (int)$r['cnt'] ?></td>
            <td><b><?= $avg ?></b></td>
            <td><?= (int)$r['low'] > 0 ? '<span class="badge red">' . (int)$r['low'] . '</span>' : '0' ?></td>
            <td><?= $avg >= 4.5 ? '口碑稳定' : ($avg >= 4 ? '正常' : ($avg >= 3.5 ? '需关注' : '重点回访')) ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
</div>
<script src="<?= asset_url('static/js/review_photo.js') ?>"></script>
<script src="<?= asset_url('static/js/photo_lightbox.js') ?>"></script>
<?php require __DIR__ . '/footer.php'; ?>