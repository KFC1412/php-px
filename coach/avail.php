<?php
// 教练端：我的可排时段（v14 自助登记）
// 与后台 admin/coach_avail.php 写的是同一张表（coach_avail），只是这里只能改自己的：
//   kind=1 每周可排时段（如「周二 09:00~22:00 有空」）
//   kind=2 特定日期不可排（请假、外出、休息日）
// 管理员排课时会在排课页看到这些时段，做「可排标绿 / 不可排标红」的提示。
$pageTitle = '我的可排时段';
require __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/coach_avail.php';
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];
$wk = [1 => '周一', 2 => '周二', 3 => '周三', 4 => '周四', 5 => '周五', 6 => '周六', 7 => '周日'];

$st = $pdo->prepare("SELECT * FROM coach_avail WHERE coach_id=? AND kind=1 ORDER BY weekday ASC, start_time ASC");
$st->execute([$coachId]);
$weekly = $st->fetchAll(PDO::FETCH_ASSOC);
$st = $pdo->prepare("SELECT * FROM coach_avail WHERE coach_id=? AND kind=2 ORDER BY day ASC");
$st->execute([$coachId]);
$offs = $st->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="card">
    <h2>我的可排时段（<?= xclean($cch['name']) ?>）</h2>
    <?= msg_html('coach.avail') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach/my_schedule.php') ?>">我的排课</a>
        <a href="<?= site_url('coach/index.php') ?>">中心首页</a>
    </div>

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
                    <form method="post" action="<?= site_url('coach/avail_do.php') ?>" onsubmit="return confirm('删除该时段？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="del">
                        <input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
                        <button class="small gray" type="submit">删除</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>

    <form method="post" action="<?= site_url('coach/avail_do.php') ?>" style="margin:10px 0 20px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="add_weekly">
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
            <tr><td colspan="4" style="color:#999;text-align:center">暂无（外出、休息日、临时请假可记在这里）</td></tr>
        <?php else: foreach ($offs as $o): ?>
            <tr>
                <td><?= xclean((string)$o['day']) ?></td>
                <td><?= xclean(substr((string)$o['start_time'], 0, 5)) ?> ~ <?= xclean(substr((string)$o['end_time'], 0, 5)) ?></td>
                <td style="font-size:13px;color:#666"><?= xclean((string)$o['note']) ?></td>
                <td>
                    <form method="post" action="<?= site_url('coach/avail_do.php') ?>" onsubmit="return confirm('删除该记录？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="del">
                        <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                        <button class="small gray" type="submit">删除</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>

    <form method="post" action="<?= site_url('coach/avail_do.php') ?>" style="margin:10px 0 0">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="add_off">
        <input type="date" name="day" value="<?= date('Y-m-d') ?>" required style="width:auto">
        <input type="time" name="start_time" value="00:00" required style="width:auto">
        ~
        <input type="time" name="end_time" value="23:59" required style="width:auto">
        <input type="text" name="note" maxlength="50" placeholder="如：年假 / 外出学习" style="width:160px">
        <button class="small" type="submit">添加不可排</button>
    </form>

    <div class="tip" style="margin-top:14px">
        <b>说明</b>：这里提交的时段与管理员在后台「教练可排时段」里维护的是同一份数据，保存后立即生效；管理员排课时会以此作为参考。
        没录每周时段时视为「任何时间都可排」。只影响您本人的排班参考，不会自动取消已有的排课。
    </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>