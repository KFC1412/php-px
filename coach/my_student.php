<?php
// 教练端 - 单个学员档案（仅显示与该教练相关的排课记录，不显示财务）
$pageTitle = '学员排课档案';
require __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/leave_audit.php';   // sched_student_state()：状态列与请假联动
require_once __DIR__ . '/../lib/attendance.php';    // att_status_meta()：考勤列与出席情况联动
$pdo = db();
$cch = current_coach();
$coachId = (int)$cch['id'];
$sid = (int)($_GET['id'] ?? 0);
if ($sid <= 0) { echo msg_raw('参数错误', 'err'); require __DIR__ . '/footer.php'; exit; }

// 查学员基本信息（含健康告知，v13：教练上课前必须能看到病史/过敏）
$stmt = $pdo->prepare("SELECT id, name, phone, remain_lesson, status, gender, birthday, level, health_note, health_ack_at, health_coach_by, health_coach_at FROM student WHERE id=?");
$stmt->execute([$sid]);
$stu = $stmt->fetch();
if (!$stu) { echo msg_raw('学员不存在', 'err'); require __DIR__ . '/footer.php'; exit; }

// v14：教练健康告知确认留痕后回到本页的结果提示（用会话外的一次性 GET 参数即可）
$hcMsg = (string)($_GET['hc'] ?? '');
if ($hcMsg === 'ok')     { echo '<div class="msg ok">已记录：您已阅读并确认该学员的健康告知。</div>'; }
elseif ($hcMsg === 'err'){ echo '<div class="msg err">确认失败：请确认健康告知有内容，且该学员与您有排课关联。</div>'; }

// 查该学员与当前教练的关联排课（权限隔离：只能看自己关联的，含CSV多值匹配）
$schedStmt = $pdo->prepare("SELECT s.*, c.name AS course_name, ct.name AS court_name
    FROM schedule s
    LEFT JOIN course c ON s.course_id=c.id
    LEFT JOIN court ct ON s.court_id=ct.id
    WHERE (s.student_id=? OR (',' || s.student_ids || ',') LIKE ?)
      AND (s.coach_id=? OR (',' || s.coach_ids || ',') LIKE ?)
    ORDER BY s.start_time DESC LIMIT 50");
$schedStmt->execute([$sid, '%,' . $sid . ',%', $coachId, '%,' . $coachId . ',%']);
$schedList = $schedStmt->fetchAll();

// 排课状态文案/样式已统一由 lib/leave_audit.php 的 sched_status_meta() 提供，本页不再本地维护一份

// 该学员在这些排课上的请假与审核状态：schedule_id => audit_status
$leaveMap = sched_leave_map($pdo, array_column($schedList, 'id'), $sid);
// 请假申请详情（用于展示原因/审核人）：schedule_id => 记录
$leaveDetail = [];
if ($schedList) {
    $ph = implode(',', array_fill(0, count($schedList), '?'));
    $q = $pdo->prepare("SELECT * FROM leave_apply WHERE student_id=? AND schedule_id IN ({$ph}) ORDER BY id ASC");
    $q->execute(array_merge([$sid], array_map(function ($x) { return (int)$x['id']; }, $schedList)));
    foreach ($q->fetchAll() as $r) { $leaveDetail[(int)$r['schedule_id']] = $r; }
}
// 待审条数（用于顶部提示）
$waitNum = 0;
foreach ($leaveMap as $v) { if ($v === 0) $waitNum++; }

// 该学员在这些排课上的考勤记录：schedule_id => row（student_id + schedule_id 唯一）
$attMap = [];
$attSum = ['attend' => 0, 'late' => 0, 'absent' => 0];
$attTotal = count($schedList);
if ($schedList) {
    $aIds = array_map(function ($x) { return (int)$x['id']; }, $schedList);
    $aph  = implode(',', array_fill(0, count($aIds), '?'));
    $aq   = $pdo->prepare("SELECT * FROM attendance WHERE student_id=? AND schedule_id IN ({$aph}) ORDER BY id ASC");
    $aq->execute(array_merge([$sid], $aIds));
    foreach ($aq->fetchAll() as $r) {
        $attMap[(int)$r['schedule_id']] = $r;
        $attSum[(int)$r['status'] === 1 ? 'attend' : ((int)$r['status'] === 2 ? 'late' : 'absent')]++;
    }
}
$attUnsigned = $attTotal - count($attMap);   // 与您相关但尚无考勤记录的课节数
?>
<div class="card">
    <h2>学员档案：<?= xclean($stu['name']) ?></h2>
    <?php if ($waitNum > 0): ?>
        <div class="msg warn">该学员有 <b><?= $waitNum ?></b> 条请假申请等待处理，
            <a href="<?= site_url('coach/leave.php?student_id=' . $sid . '&status=0') ?>">去审核 ›</a></div>
    <?php endif; ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('coach/my_students.php') ?>">我的学员</a>
        <a href="<?= site_url('coach/leave.php?student_id=' . $sid) ?>">该学员的请假记录</a>
        <a href="<?= site_url('coach/leave.php') ?>">全部学员请假</a>
        <a href="<?= site_url('coach/attendance.php?month=' . date('Y-m')) ?>">签到点名</a>
    </div>
    <table class="grid">
        <tr><th style="width:100px">姓名</th><td><?= xclean($stu['name']) ?></td></tr>
        <tr><th>性别</th><td><?= gender_html((int)$stu['gender']) ?>
                <a href="<?= site_url('coach/my_students.php?gender=' . (int)$stu['gender']) ?>" title="在我的学员里只看「<?= xclean(gender_text((int)$stu['gender'])) ?>」" style="font-size:12px;margin-left:6px">看同性别学员 ›</a></td></tr>
        <tr><th>出生日期</th><td><?= xclean(birthday_age_text((string)$stu['birthday'])) ?> <span style="color:#999;font-size:12px">（年龄按出生日期自动计算，不单独存档）</span></td></tr>
        <tr><th>级别</th><td><?= level_html((string)$stu['level']) ?>
                <?php if (trim((string)$stu['level']) !== ''): ?><a href="<?= site_url('coach/my_students.php?level=' . urlencode(trim((string)$stu['level']))) ?>" title="在我的学员里只看此级别" style="font-size:12px;margin-left:6px">看同级别学员 ›</a><?php endif; ?></td></tr>
        <tr><th>手机号</th><td><?= contact_link((string)$stu['phone']) ?> <span style="color:#999;font-size:12px">（点击可直接拨打）</span></td></tr>
        <tr><th>剩余课时</th><td class="<?= (int)$stu['remain_lesson']<=5?'hl-red':'hl-green' ?>"><?= (int)$stu['remain_lesson'] ?> <?= (int)$stu['remain_lesson']<=5?'[预警]':'' ?></td></tr>
        <tr><th>账号状态</th><td><?= $stu['status']==1?'<span class="badge green">启用</span>':'<span class="badge red">禁用</span>' ?></td></tr>
        <?php // 健康告知：有内容就红底醒目提示，没内容也明确写"未填写"，方便教练判断要不要问家长 ?>
        <tr><th>健康告知</th><td>
            <?php if (trim((string)($stu['health_note'] ?? '')) !== ''): ?>
                <div style="background:#fff4f4;border:1px solid #ffcdd2;padding:6px 8px;color:#b71c1c">
                    <?= nl2br(xclean((string)$stu['health_note'])) ?>
                </div>
                <?php if (trim((string)($stu['health_ack_at'] ?? '')) !== ''): ?>
                    <span class="badge green">监护人已确认 <?= xclean(mb_substr((string)$stu['health_ack_at'], 0, 10)) ?></span>
                <?php else: ?>
                    <span class="badge orange">监护人尚未确认（建议上课前口头核实）</span>
                <?php endif; ?>
                <?php
                // v14：教练已阅读并确认（课前安全留痕）——未确认且有内容时给一个确认按钮
                $hcAt = trim((string)($stu['health_coach_at'] ?? ''));
                $hcBy = trim((string)($stu['health_coach_by'] ?? ''));
                if ($hcAt !== ''): ?>
                    <span class="badge green">教练已确认 <?= xclean(mb_substr($hcAt, 0, 16)) ?><?= $hcBy !== '' ? '（' . xclean($hcBy) . '）' : '' ?></span>
                <?php else: ?>
                    <form method="post" action="<?= site_url('coach/health_ack_do.php') ?>" style="display:inline;margin-left:6px"
                          onsubmit="return confirm('确认您已阅读该学员的健康告知，并会在上课时注意相应事项？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= $sid ?>">
                        <button type="submit" class="small">我已阅读并确认</button>
                    </form>
                    <span class="badge gray">教练尚未确认</span>
                <?php endif; ?>
            <?php else: ?>
                <span style="color:#999">未填写（无既往病史/过敏/不宜剧烈运动情况）</span>
            <?php endif; ?>
        </td></tr>
        <tr><th>考勤情况</th><td>
            <?php if ($attTotal === 0): ?>
                <span style="color:#999">暂无与您相关的排课，无法统计考勤</span>
            <?php else: ?>
                <span class="badge green">出勤 <?= $attSum['attend'] ?></span>
                <span class="badge orange">迟到 <?= $attSum['late'] ?></span>
                <span class="badge red">缺席 <?= $attSum['absent'] ?></span>
                <span class="badge gray">未记录 <?= $attUnsigned ?></span>
                <span style="color:#999;font-size:12px">（与您相关的排课共 <?= $attTotal ?> 节）</span>
                <a href="<?= site_url('coach/attendance.php') ?>" style="margin-left:6px">去点名 ›</a>
            <?php endif; ?>
        </td></tr>
    </table>
    <div class="btnbar">
        <a href="<?= site_url('coach/my_students.php') ?>" class="btn small gray">返回学员列表</a>
        <a href="<?= site_url('coach/leave.php?student_id=' . $sid) ?>" class="btn small gray">查看该学员请假记录</a>
    </div>
</div>

<div class="card">
    <h2>与您关联的排课记录（最近50节）</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>开始时间</th><th>结束时间</th><th>课程</th><th>场地</th><th>状态</th><th>考勤</th><th>请假详情</th></tr>
        <?php if (!$schedList): ?>
            <tr><td colspan="7" style="color:#999;text-align:center">暂无与您的排课记录</td></tr>
        <?php else: foreach ($schedList as $s):
            $audit = $leaveMap[(int)$s['id']] ?? null;
            // 状态列与请假联动：把「排课状态 + 该学员的请假审核结果」合成一个主徽章，
            // 直接回答"这节课该学员到底去不去"，而不是让教练自己对着两个徽章推理。
            $state = sched_student_state((int)$s['status'], $audit);
            $lr = $leaveDetail[(int)$s['id']] ?? null;
            $att = $attMap[(int)$s['id']] ?? null;
        ?>
            <tr>
                <td class="nowrap"><?= xclean($s['start_time']) ?></td>
                <td class="nowrap"><?= xclean($s['end_time']) ?></td>
                <td><?= xclean($s['course_name']) ?></td>
                <td><?= xclean($s['court_name']) ?></td>
                <td>
                    <span class="badge <?= $state[1] ?>"><?= xclean($state[0]) ?></span>
                    <?php if ($state[2] !== ''): ?>
                        <div style="color:#999;font-size:12px;margin-top:2px"><?= xclean($state[2]) ?></div>
                    <?php endif; ?>
                </td>
                <td class="nowrap">
                    <?php
                    // 考勤列：只显示**该学员本人**在这节课的到场情况，与状态列各管一件事——
                    // 状态列回答"这节课上不上"，考勤列回答"这天他到底来没来"。
                    if ($att):
                        $am = att_status_meta((int)$att['status']);
                    ?>
                        <span class="badge <?= $am[1] ?>"><?= xclean($am[0]) ?></span>
                        <div style="color:#999;font-size:12px;margin-top:2px"><?= xclean((string)$att['sign_at']) ?><br><?= xclean((string)$att['sign_by']) ?></div>
                    <?php elseif ($audit === 1): ?>
                        <span class="badge gray">免签（已请假）</span>
                    <?php elseif ((int)$s['status'] === 3): ?>
                        <span style="color:#999">—</span>
                    <?php elseif ((int)$s['status'] === 1 || (int)$s['status'] === 4): ?>
                        <span class="badge gray">未记录</span>
                        <div style="color:#999;font-size:12px;margin-top:2px">课后补录</div>
                    <?php else: ?>
                        <span class="badge gray">未签到</span>
                        <div style="margin-top:2px"><a href="<?= site_url('coach/attendance.php?id=' . (int)$s['id']) ?>" class="btn small gray">去点名</a></div>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($lr): ?>
                        <div style="color:#666;font-size:12px">原因：<?= xclean($lr['reason']) ?></div>
                        <?php if ($lr['audit_by'] !== '' || $lr['audit_time'] !== ''): ?>
                            <div style="color:#999;font-size:12px">审核：<?= xclean($lr['audit_by']) ?> <?= xclean($lr['audit_time']) ?></div>
                        <?php else: ?>
                            <div style="margin-top:2px"><a href="<?= site_url('coach/leave.php?student_id=' . $sid . '&status=0') ?>" class="btn small">去审核</a></div>
                        <?php endif; ?>
                    <?php else: ?>
                        <span style="color:#999">—</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div class="stat-foot">状态列已与请假情况联动：有请假时显示该学员在这节课的最终状态（请假待审 / 已请假 / 请假被驳回），括号内保留原排课状态。<br>考勤列显示该学员本人在这节课的到场情况（出勤 / 迟到 / 缺席 / 未签到 / 免签），与课时的关系：考勤只记录到没到，课时在「标记已上完」时才消耗。<br>请假为「学员级」：多人班级中该学员请假不影响其他学员正常上课与扣课时。</div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
