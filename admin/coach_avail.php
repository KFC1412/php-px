<?php
/**
 * 教练可排时段（v13 新增）
 * ------------------------------------------------------------------
 * 解决的问题：排课时要先问一圈「谁有空」，翻微信群对档期，人一多就对错。
 * 现在把每位教练「每周哪几天、什么时间段能上」录进系统，排课页把空闲时段标绿，
 * 不可排的日期标红 —— 系统不会自动拒绝，仍然由人决定，但至少不用凭记忆。
 *
 * 两类记录：
 *   kind=1 每周可排时段（weekday 1~7 + 起止时间）
 *   kind=2 特定日期不可排（day=YYYY-MM-DD，整日或指定时段）
 */
require_once __DIR__ . '/header.php';
$pdo = db();
$admin = current_admin();

$coachId = (int)($_GET['coach_id'] ?? 0);
$coaches = $pdo->query("SELECT id, name, status FROM coach ORDER BY status DESC, id ASC")->fetchAll();
if ($coachId <= 0 && $coaches) $coachId = (int)$coaches[0]['id'];

$cur = null;
foreach ($coaches as $c) { if ((int)$c['id'] === $coachId) { $cur = $c; break; } }

$wk = [1 => '周一', 2 => '周二', 3 => '周三', 4 => '周四', 5 => '周五', 6 => '周六', 7 => '周日'];

$weekly = [];
$offs = [];
if ($cur) {
    $st = $pdo->prepare("SELECT * FROM coach_avail WHERE coach_id=? AND kind=1 ORDER BY weekday ASC, start_time ASC");
    $st->execute([$coachId]);
    $weekly = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT * FROM coach_avail WHERE coach_id=? AND kind=2 ORDER BY day ASC");
    $st->execute([$coachId]);
    $offs = $st->fetchAll(PDO::FETCH_ASSOC);
}
?>
<div class="card">
    <h2>教练可排时段</h2>
    <?= msg_html('admin.coach_avail') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/schedule.php') ?>">排课列表</a>
        <a href="<?= site_url('admin/schedule_shift.php') ?>">批量顺延</a>
        <a href="<?= site_url('admin/coach.php') ?>">教练管理</a>
    </div>

    <form method="get" style="margin-bottom:14px">
        选择教练
        <select name="coach_id" onchange="this.form.submit()" style="width:auto">
            <?php foreach ($coaches as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $coachId ? 'selected' : '' ?>>
                    <?= xclean($c['name']) ?><?= (int)$c['status'] === 1 ? '' : '（停用）' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </form>

    <?php if (!$cur): ?>
        <div class="msg err">还没有教练，请先在「人员管理 → 教练」添加。</div>
    <?php else: ?>

    <h3 style="margin:10px 0 8px">每周可排时段</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th>星期</th><th>开始</th><th>结束</th><th>备注</th><th>操作</th></tr>
        <?php if (!$weekly): ?>
            <tr><td colspan="5" style="color:#999;text-align:center">未设置（未设置时视为任何时间都可排，不做限制）</td></tr>
        <?php else: foreach ($weekly as $w): ?>
            <tr>
                <td><?= xclean($wk[(int)$w['weekday']] ?? ('周' . (int)$w['weekday'])) ?></td>
                <td><?= xclean(substr((string)$w['start_time'], 0, 5)) ?></td>
                <td><?= xclean(substr((string)$w['end_time'], 0, 5)) ?></td>
                <td style="font-size:13px;color:#666"><?= xclean((string)$w['note']) ?></td>
                <td>
                    <form method="post" action="<?= site_url('admin/coach_avail_do.php') ?>" onsubmit="return confirm('删除该时段？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="del">
                        <input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
                        <input type="hidden" name="coach_id" value="<?= $coachId ?>">
                        <button class="small gray" type="submit">删除</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>

    <form method="post" action="<?= site_url('admin/coach_avail_do.php') ?>" style="margin:10px 0 20px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="add_weekly">
        <input type="hidden" name="coach_id" value="<?= $coachId ?>">
        <select name="weekday" style="width:auto">
            <?php foreach ($wk as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?>
        </select>
        <input type="time" name="start_time" value="09:00" required style="width:auto">
        ~
        <input type="time" name="end_time" value="22:00" required style="width:auto">
        <input type="text" name="note" maxlength="50" placeholder="备注（选填）" style="width:160px">
        <button class="small" type="submit">添加时段</button>
    </form>

    <h3 style="margin:10px 0 8px">特定日期不可排</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th>日期</th><th>时段</th><th>备注</th><th>操作</th></tr>
        <?php if (!$offs): ?>
            <tr><td colspan="4" style="color:#999;text-align:center">暂无（请假、外出、休息日可记在这里）</td></tr>
        <?php else: foreach ($offs as $o): ?>
            <tr>
                <td><?= xclean((string)$o['day']) ?></td>
                <td><?= substr((string)$o['start_time'], 0, 5) ?> ~ <?= substr((string)$o['end_time'], 0, 5) ?></td>
                <td style="font-size:13px;color:#666"><?= xclean((string)$o['note']) ?></td>
                <td>
                    <form method="post" action="<?= site_url('admin/coach_avail_do.php') ?>" onsubmit="return confirm('删除该记录？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="del">
                        <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                        <input type="hidden" name="coach_id" value="<?= $coachId ?>">
                        <button class="small gray" type="submit">删除</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>

    <form method="post" action="<?= site_url('admin/coach_avail_do.php') ?>" style="margin:10px 0 0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="add_off">
        <input type="hidden" name="coach_id" value="<?= $coachId ?>">
        <input type="date" name="day" value="<?= date('Y-m-d') ?>" required style="width:auto">
        <input type="time" name="start_time" value="00:00" required style="width:auto">
        ~
        <input type="time" name="end_time" value="23:59" required style="width:auto">
        <input type="text" name="note" maxlength="50" placeholder="如：年假 / 外出培训" style="width:160px">
        <button class="small" type="submit">添加不可排</button>
    </form>

    <div class="tip" style="margin-top:14px">
        <b>这些时段怎么用</b>
        这里录的是「可排」的意愿，不是硬限制：系统不会因为时段冲突就拒绝排课，但排课页会把该教练当天的空闲时段标绿、不可排日期标红，
        让人一眼看出「这个时间他本来就有空/本来就在休息」。没录任何每周时段的教练，视为不受限制（避免新教练录不进课）。
    </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>