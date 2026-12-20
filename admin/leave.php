<?php
// 管理员请假审核列表（支持按学员过滤）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/leave_audit.php';   // leave_makeup_meta()：补课状态文案口径
require_once __DIR__ . '/../lib/leave_policy.php';  // 请假规则配置
$pdo = db();
$policy = policy_get($pdo);
$statusFilter = $_GET['status'] ?? '';
$stuFilter = (int)($_GET['student_id'] ?? 0);
$auditMap = [0=>'待审', 1=>'通过', 2=>'驳回'];
$auditCls = [0=>'orange', 1=>'green', 2=>'red'];

$sql = "SELECT la.*, s.start_time, s.end_time, s.coach_id, s.coach_ids, s.student_id, s.student_ids, st.name AS stu_name, st.phone AS stu_phone,
               cr.name AS course_name, sk.start_time AS mk_time, sk.status AS mk_status
        FROM leave_apply la
        LEFT JOIN schedule s  ON la.schedule_id = s.id
        LEFT JOIN schedule sk ON la.makeup_schedule_id = sk.id
        LEFT JOIN student st ON la.student_id  = st.id
        LEFT JOIN course cr  ON s.course_id    = cr.id";
$params = [];
$conds = [];
if (in_array($statusFilter, ['0','1','2'], true)) {
    $conds[] = "la.audit_status=?";
    $params[] = (int)$statusFilter;
}
if ($stuFilter > 0) {
    $conds[] = "la.student_id=?";
    $params[] = $stuFilter;
}
if ($conds) $sql .= " WHERE " . implode(' AND ', $conds);
$sql .= " ORDER BY la.audit_status ASC, la.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

// 学员信息（用于标题显示）
$stuName = '';
if ($stuFilter > 0) {
    $r = $pdo->prepare("SELECT name FROM student WHERE id=?");
    $r->execute([$stuFilter]);
    $stuName = (string)$r->fetchColumn();
}
?>
<div class="card">
    <h2>请假审核<?= $stuName ? ' · ' . xclean($stuName) : '' ?></h2>
<?= msg_html('admin.leave') ?>
    <?php if ($stuFilter > 0): ?>
        <div class="rel">
            <b>该学员相关：</b>
            <a href="<?= site_url('admin/student.php?act=view&id=' . $stuFilter) ?>">学员档案</a>
            <a href="<?= site_url('admin/schedule.php?student_id=' . $stuFilter) ?>">排课记录</a>
            <a href="<?= site_url('admin/lesson_log.php?student_id=' . $stuFilter) ?>">课时流水</a>
            <a href="<?= site_url('admin/finance.php?act=pay&student_id=' . $stuFilter) ?>">录入缴费</a>
            <a href="<?= site_url('admin/leave.php') ?>">全部请假</a>
        </div>
    <?php endif; ?>
    <form method="get" style="margin-bottom:8px;">
        <?php if ($stuFilter > 0): ?><input type="hidden" name="student_id" value="<?= $stuFilter ?>"><?php endif; ?>
        <select name="status" style="width:auto;display:inline-block">
            <option value="">全部</option>
            <?php foreach ($auditMap as $k => $v): ?>
                <option value="<?= $k ?>" <?= $statusFilter===(string)$k?'selected':'' ?>><?= $v ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="small">查询</button>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('admin/leave.php?status=0' . ($stuFilter > 0 ? '&student_id=' . $stuFilter : '')) ?>">只看待审</a>
        <?php if ($stuFilter > 0): ?>
            <a href="<?= site_url('admin/leave.php') ?>" class="btn small gray">查看全部学员</a>
        <?php endif; ?>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>申请时间</th><th>学员</th><th>排课时间</th><th>课程/教练</th><th>请假原因</th><th>状态</th><th>审核人/时间</th><th>补课</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="10" style="color:#999;text-align:center">暂无请假申请</td></tr>
        <?php else: foreach ($list as $r): ?>
            <tr>
                <td><?= (int)$r['id'] ?></td>
                <td><?= xclean($r['created_at']) ?></td>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . (int)$r['student_id']) ?>"><?= xclean($r['stu_name']) ?></a><br><span style="color:#999;font-size:12px;"><?= xclean($r['stu_phone']) ?></span></td>
                <td><?= xclean($r['start_time']) ?><br>~ <?= xclean($r['end_time']) ?>
                    <?php $clsSize = count(sched_id_list($r, 'student_ids', 'student_id')); ?>
                    <br><span style="color:#999;font-size:12px;">班级 <?= $clsSize ?> 人<?= $clsSize > 1 ? '（仅该学员请假，不影响其他学员）' : '' ?></span>
                </td>
                <td><?= xclean($r['course_name']) ?><br><span style="color:#999;font-size:12px;">教练：<?= sched_names_text(sched_names($pdo, sched_id_list($r, 'coach_ids', 'coach_id'), 'coach')) ?></span></td>
                <td><?= xclean($r['reason']) ?></td>
                <td><span class="badge <?= $auditCls[$r['audit_status']] ?? 'gray' ?>"><?= $auditMap[$r['audit_status']] ?? '?' ?></span></td>
                <td><?= xclean($r['audit_by']) ?> <?= $r['audit_time'] ? '<br>' . xclean($r['audit_time']) : '' ?></td>
                <td><?php
                    // 补课状态：只对「已通过」的请假有意义（未通过时这节课本来就要上）
                    // 口径统一由 leave_makeup_meta() 给出，避免这里和别处各写一套判断
                    $mid = (int)($r['makeup_schedule_id'] ?? 0);
                    $mk  = ['—', 'gray'];
                    if ((int)$r['audit_status'] === 1) {
                        $mkSched = $mid > 0
                            ? ['status' => (int)($r['mk_status'] ?? 0), 'start_time' => (string)($r['mk_time'] ?? '')]
                            : null;
                        [$mkTxt, $mkCls] = leave_makeup_meta($r, $mkSched);
                        if ($mid <= 0) $mkCls = 'orange';
                        if ($mid > 0 && (int)($r['mk_status'] ?? 0) !== 3 && (string)($r['mk_time'] ?? '') !== '') {
                            $mkTxt .= '<br><span style="font-size:12px;color:#666">' . xclean((string)$r['mk_time']) . '</span>';
                        }
                        $mk = [$mkTxt, $mkCls];
                    } elseif ((int)$r['audit_status'] === 0) {
                        $mk = ['待审后安排', 'gray'];
                    }
                    echo '<span class="badge ' . $mk[1] . '">' . $mk[0] . '</span>';
                ?></td>
                <td>
                    <?php if ((int)$r['audit_status'] === 0): ?>
                        <a href="<?= site_url('admin/leave_do.php?act=pass&id=' . $r['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认通过该请假申请？')" class="btn small">通过</a>
                        <a href="<?= site_url('admin/leave_do.php?act=reject&id=' . $r['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认驳回该请假申请？')" class="btn small red">驳回</a>
                    <?php elseif ((int)$r['audit_status'] === 1): ?>
                        <?php
                        $needMakeup = (int)($r['makeup_schedule_id'] ?? 0) <= 0 || (int)($r['mk_status'] ?? 0) === 3;
                        ?>
                        <?php if ($needMakeup): ?>
                            <a class="btn small" href="<?= site_url('admin/schedule.php?act=add&makeup_leave=' . (int)$r['id']) ?>">安排补课</a>
                        <?php else: ?>
                            <a class="btn small gray" href="<?= site_url('admin/schedule.php?date=' . substr((string)$r['mk_time'], 0, 10)) ?>">查看补课</a>
                        <?php endif; ?>
                    <?php else: ?>
                        <span style="color:#999">已处理</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h3>请假规则</h3>
    <?= msg_html('admin.leave') ?>
    <form action="<?= site_url('admin/leave_do.php') ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="policy">
        <div class="form-row">
            <label>每月可请假次数</label>
            <div class="ctrl"><input type="number" name="monthly_quota" min="0" max="99" value="<?= (int)$policy['monthly_quota'] ?>" style="width:100px">
                <span class="muted">次（0 = 不限制；只统计未驳回的申请）</span></div>
        </div>
        <div class="form-row">
            <label>须提前</label>
            <div class="ctrl"><input type="number" name="ahead_hours" min="0" max="168" value="<?= (int)$policy['ahead_hours'] ?>" style="width:100px">
                <span class="muted">小时（0 = 不限制；不足则学员端直接拒绝提交）</span></div>
        </div>
        <div class="form-row">
            <label>补课申请有效期</label>
            <div class="ctrl"><input type="number" name="makeup_days" min="1" max="365" value="<?= (int)$policy['makeup_days'] ?>" style="width:100px">
                <span class="muted">天（请假通过后，学员需在此期限内申请补课）</span></div>
        </div>
        <div class="form-row"><label></label><div class="ctrl"><button type="submit">保存规则</button></div></div>
    </form>
</div>
<?php require __DIR__ . '/footer.php'; ?>
