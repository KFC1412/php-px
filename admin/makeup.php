<?php
// 补课申请确认（v13 新增）
// 学员在学员端自助挑选时段提交，这里做最后确认：通过即占位，驳回写明原因。
// 学员请假通过后在此自助挑选空位提交，管理员确认即占位。
$pageTitle = '补课申请';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/leave_policy.php';
require_once __DIR__ . '/../lib/makeup.php';
$pdo = db();

$status = isset($_GET['status']) && $_GET['status'] !== '' ? (int)$_GET['status'] : 0;
$rows   = makeup_list($pdo, $status);
$pend   = makeup_pending_count($pdo);
$maxCls = class_size_max($pdo);
?>
<div class="card">
    <h2>补课申请（学员自助提交）</h2>
    <?= msg_html('admin.makeup') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/schedule_hub.php') ?>">排课管理</a>
        <a href="<?= site_url('admin/index.php') ?>">返回仪表盘</a>
    </div>

    <div class="btn-row" style="margin-bottom:12px">
        <a class="btn <?= $status === 0 ? '' : 'gray' ?>" href="<?= site_url('admin/makeup.php?status=0') ?>">待确认<?= $pend > 0 ? '（' . $pend . '）' : '' ?></a>
        <a class="btn <?= $status === 1 ? '' : 'gray' ?>" href="<?= site_url('admin/makeup.php?status=1') ?>">已通过</a>
        <a class="btn <?= $status === 2 ? '' : 'gray' ?>" href="<?= site_url('admin/makeup.php?status=2') ?>">已驳回</a>
        <a class="btn <?= $status === 3 ? '' : 'gray' ?>" href="<?= site_url('admin/makeup.php?status=3') ?>">已取消</a>
        <a class="btn <?= $status === -1 ? '' : 'gray' ?>" href="<?= site_url('admin/makeup.php?status=-1') ?>">全部</a>
    </div>
    <?php if ($status === -1) { $rows = makeup_list($pdo, null); } ?>

    <div class="table-wrap"><table class="grid">
        <tr>
            <th>提交时间</th><th>学员</th><th>上课时间</th><th>课程 / 教练 / 场地</th><th>班级人数</th><th>学员说明</th><th>状态</th><th>处理</th>
        </tr>
        <?php if (!$rows): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">没有符合条件的申请</td></tr>
        <?php else: foreach ($rows as $r):
            [$mt, $mb] = makeup_status_meta((int)$r['status']);
            $cnt = 0;
            if ($r['student_ids'] !== null) {
                $ids = array_filter(array_map('intval', explode(',', (string)$r['student_ids'])));
                $cnt = count(array_unique($ids));
            }
        ?>
            <tr>
                <td><?= xclean(mb_substr((string)$r['created_at'], 0, 16)) ?></td>
                <td>
                    <?= xclean((string)$r['stu_name']) ?><br>
                    <span style="font-size:12px;color:#888"><?= xclean((string)$r['stu_phone']) ?> · 余 <?= (int)$r['remain_lesson'] ?> 课时</span>
                </td>
                <td><?= $r['start_time'] ? xclean(mb_substr((string)$r['start_time'], 0, 16)) : '课程已删除' ?></td>
                <td style="font-size:13px">
                    <?= xclean((string)$r['course_name']) ?><br>
                    <span style="color:#888"><?= xclean((string)$r['coach_name']) ?> / <?= xclean((string)$r['court_name']) ?></span>
                </td>
                <td><?= $cnt ?> / <?= $maxCls ?><?= $cnt >= $maxCls ? ' <span class="badge red">满</span>' : '' ?></td>
                <td style="font-size:13px;color:#555;max-width:180px"><?= xclean((string)$r['remark']) ?></td>
                <td>
                    <span class="badge <?= $mb ?>"><?= $mt ?></span>
                    <?php if ((string)$r['audit_by'] !== ''): ?>
                        <div style="font-size:12px;color:#888"><?= xclean((string)$r['audit_by']) ?> · <?= xclean(mb_substr((string)$r['audit_at'], 0, 16)) ?></div>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ((int)$r['status'] === 0): ?>
                        <form method="post" action="<?= site_url('admin/makeup_do.php') ?>" style="margin-bottom:6px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="approve">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="small green" type="submit" onclick="return confirm('通过后将把该学员加入这节课的名单（不另扣课时，课时在标记已上完时统一扣减）。确定？')">通过并占位</button>
                        </form>
                        <form method="post" action="<?= site_url('admin/makeup_do.php') ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="reject">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="text" name="note" maxlength="200" placeholder="驳回原因" style="width:120px">
                            <button class="small gray" type="submit">驳回</button>
                        </form>
                    <?php elseif ((string)$r['audit_note'] !== ''): ?>
                        <span style="font-size:12px;color:#666"><?= xclean((string)$r['audit_note']) ?></span>
                    <?php else: ?>—<?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>

    <div class="tip" style="margin-top:12px">
        <b>通过之后会发生什么</b>
        系统把学员加进这节课的名单（班级人数 +1），并立刻给学员发站内信 + 邮件告知上课时间与「照常计 1 课时」。
        <b>课时不在这里扣</b>：与正常排课一样，统一在「标记已上完」时扣减，请假的学员仍免扣。
        如果同一时段该学员已有别的课，系统会拦截并提示先处理冲突，不会强行加人。
    </div>
</div>
<?php require_once __DIR__ . '/footer.php'; ?>