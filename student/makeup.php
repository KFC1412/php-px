<?php
// 学员自助补课申请（v13 新增）
// 学员自己挑可选时段提交申请，由机构确认后占位；确认/驳回都会发站内信。
$pageTitle = '申请补课';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/leave_policy.php';
require_once __DIR__ . '/../lib/makeup.php';
$stu = current_student();
$pdo = db();

$days  = 14;
$slots = makeup_slots($pdo, (int)$stu['id'], $days);
$mine  = makeup_mine($pdo, (int)$stu['id']);

// 剩余课时：本节按 1 课时计，0 课时就不该再鼓励他约课
$remain = (int)$stu['remain_lesson'];
?>
<div class="card">
    <h2>申请补课</h2>
    <?= msg_html('student.makeup') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('student/my_schedule.php') ?>">我的课表</a>
        <a href="<?= site_url('student/my_notice.php') ?>">站内通知</a>
        <a href="<?= site_url('student/index.php') ?>">返回首页</a>
    </div>

    <div style="padding:10px 12px;background:<?= $remain > 0 ? '#f1f8e9' : '#ffebee' ?>;border-left:4px solid <?= $remain > 0 ? '#7cb342' : '#e53935' ?>;font-size:13px;margin-bottom:14px">
        当前剩余课时：<b><?= $remain ?></b> 节。
        <?php if ($remain <= 0): ?>
            课时已用完，补课会被扣成负课时，请先到前台续费再申请。
        <?php elseif ($remain <= 3): ?>
            课时偏少，建议尽快续费，避免补课后无法覆盖后续课程。
        <?php endif; ?>
        补课照常计 1 课时，提交后需机构确认（同一时段名额有限，先到先得）。
    </div>

    <h3 style="margin:6px 0 8px">未来 <?= $days ?> 天可补时段</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th>上课时间</th><th>课程</th><th>教练</th><th>场地</th><th>剩余名额</th><th>申请</th></tr>
        <?php if (!$slots): ?>
            <tr><td colspan="6" style="color:#999;text-align:center">最近 <?= $days ?> 天暂时没有可补的空位，可稍后再看或联系教练</td></tr>
        <?php else: foreach ($slots as $s): ?>
            <tr>
                <td><?= xclean(mb_substr((string)$s['start_time'], 0, 16)) ?> ~ <?= xclean(mb_substr((string)$s['end_time'], 11, 5)) ?></td>
                <td><?= xclean((string)$s['course_name']) ?></td>
                <td><?= xclean((string)$s['coach_name']) ?></td>
                <td><?= xclean((string)$s['court_name']) ?></td>
                <td><?= (int)$s['left'] ?> 位</td>
                <td>
                    <?php if ($remain <= 0): ?>
                        <span class="badge gray">需先续费</span>
                    <?php else: ?>
                        <details>
                            <summary class="small blue" style="cursor:pointer">申请</summary>
                            <form method="post" action="<?= site_url('student/makeup_do.php') ?>" style="margin-top:8px">
                                <?= csrf_field() ?>
                                <input type="hidden" name="act" value="apply">
                                <input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>">
                                <input type="text" name="remark" maxlength="200" placeholder="说明（选填），如：上周请假补课" style="width:200px">
                                <button class="small green" type="submit">提交</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>我的补课申请</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>提交时间</th><th>上课时间</th><th>课程 / 教练</th><th>状态</th><th>机构回复</th><th>操作</th></tr>
        <?php if (!$mine): ?>
            <tr><td colspan="6" style="color:#999;text-align:center">暂无申请记录</td></tr>
        <?php else: foreach ($mine as $m): [$mt, $mb] = makeup_status_meta((int)$m['status']); ?>
            <tr>
                <td><?= xclean(mb_substr((string)$m['created_at'], 0, 16)) ?></td>
                <td><?= $m['start_time'] ? xclean(mb_substr((string)$m['start_time'], 0, 16)) : '课程已删除' ?></td>
                <td><?= xclean((string)$m['course_name']) ?><?= $m['coach_name'] ? ' / ' . xclean((string)$m['coach_name']) : '' ?></td>
                <td><span class="badge <?= $mb ?>"><?= $mt ?></span></td>
                <td style="font-size:13px;color:#555"><?= xclean((string)$m['audit_note']) ?></td>
                <td>
                    <?php if ((int)$m['status'] === 0): ?>
                        <form method="post" action="<?= site_url('student/makeup_do.php') ?>" onsubmit="return confirm('确定撤销这条申请？')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="cancel">
                            <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                            <button class="small gray" type="submit">撤销</button>
                        </form>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require_once __DIR__ . '/footer.php'; ?>