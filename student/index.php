<?php
// 学员中心首页 - 课时预警卡片+未读消息+近3天待上课
require_once __DIR__ . '/header.php';
$stu = current_student();
$pdo = db();

// 剩余课时
$remain = (int)$pdo->query("SELECT remain_lesson FROM student WHERE id=" . (int)$stu['id'])->fetchColumn();

// 未读消息数
$unread = $pdo->prepare("SELECT COUNT(*) FROM notice_user WHERE student_id=? AND is_read=0");
$unread->execute([$stu['id']]); $unreadCnt = (int)$unread->fetchColumn();

// 近3天待上课
$today = date('Y-m-d 00:00:00');
$threeDay = date('Y-m-d 23:59:59', strtotime('+3 days'));
$stmt = $pdo->prepare("SELECT s.*, c.name AS course_name, ct.name AS court_name
    FROM schedule s
    LEFT JOIN course c  ON s.course_id = c.id
    LEFT JOIN court ct  ON s.court_id   = ct.id
    WHERE (s.student_id=? OR (',' || s.student_ids || ',') LIKE ?) AND s.status=0 AND s.start_time BETWEEN ? AND ?
    ORDER BY s.start_time ASC");
$stmt->execute([$stu['id'], '%,' . $stu['id'] . ',%', $today, $threeDay]);
$soon = $stmt->fetchAll();
?>
<div class="card">
    <h2>欢迎您，<?= xclean($stu['name']) ?></h2>
</div>

<!-- 统计卡可点：直接进对应的明细页 -->
<div class="stat-row">
    <div class="stat-cell" style="width:50%">
        <a class="stat-box <?= $remain<=5?'red':($remain<=10?'orange':'green') ?>" href="<?= site_url('student/my_finance.php') ?>">
            <div class="num"><?= $remain ?></div>
            <div class="lbl">剩余课时</div>
        </a>
    </div>
    <div class="stat-cell" style="width:50%">
        <a class="stat-box blue" href="<?= site_url('student/my_notice.php') ?>">
            <div class="num"><?= $unreadCnt ?></div>
            <div class="lbl">未读消息</div>
        </a>
    </div>
</div>

<?php if ($remain <= 0): ?>
<div class="msg err">课时已用完，无法继续排课或补课。请尽快到前台办理续费，续费后即可恢复约课。</div>
<?php elseif ($remain <= 3): ?>
<div class="msg warn">
    只剩 <b><?= $remain ?></b> 节课时了，建议尽快续费 —— 续费后可继续正常上课与申请补课。
    <a href="<?= site_url('student/my_finance.php') ?>">查看课时明细 ›</a>
    <a href="<?= site_url('student/makeup.php') ?>">申请补课 ›</a>
</div>
<?php elseif ($remain <= 5): ?>
<div class="msg warn">课时偏少（剩 <?= $remain ?> 节），可提前联系教练安排续费，避免影响后续排课。</div>
<?php endif; ?>

<div class="card">
    <h2>近3天待上课 <a class="more" href="<?= site_url('student/my_schedule.php?status=0') ?>">查看全部 ›</a></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>开始时间</th><th>课程</th><th>教练</th><th>场地</th><th>状态</th><th>操作</th></tr>
        <?php if (!$soon): ?>
            <tr><td colspan="6" style="color:#999;text-align:center">近3天无课程安排</td></tr>
        <?php else: foreach ($soon as $s): ?>
            <tr class="hl-yellow">
                <td><a href="<?= site_url('student/my_schedule.php?month=' . substr($s['start_time'],0,7) . '&status=0') ?>" title="在我的课表中定位"><?= xclean($s['start_time']) ?></a></td>
                <td><?= xclean($s['course_name']) ?></td>
                <td><?= sched_names_text(sched_names($pdo, sched_id_list($s, 'coach_ids', 'coach_id'), 'coach')) ?></td>
                <td><?= xclean($s['court_name']) ?></td>
                <td><span class="badge orange">待上课</span></td>
                <td><a href="<?= site_url('student/my_schedule.php?month=' . substr($s['start_time'],0,7) . '&status=0') ?>" class="btn small gray">去请假</a></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>我的教练 <a class="more" href="<?= site_url('student/my_schedule.php') ?>">查看完整课表 ›</a></h2>
    <?php
    // 与我有排课关系的教练（含已取消之外的课），仅这些教练的联系方式对我可见
    $coachIds = [];
    $cq = $pdo->prepare("SELECT coach_id, coach_ids FROM schedule
                         WHERE (student_id=? OR (',' || student_ids || ',') LIKE ?) AND status<>3 AND coach_id>0");
    $cq->execute([(int)$stu['id'], '%,' . (int)$stu['id'] . ',%']);
    foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $r) {
        foreach (sched_id_list($r, 'coach_ids', 'coach_id') as $cid) { $coachIds[$cid] = true; }
    }
    $coachIds = array_keys($coachIds);
    $coachList = [];
    if ($coachIds) {
        $ph = implode(',', array_fill(0, count($coachIds), '?'));
        $q = $pdo->prepare("SELECT id, name, skill, phone, job_type FROM coach WHERE id IN ({$ph}) ORDER BY id ASC");
        $q->execute($coachIds);
        $coachList = $q->fetchAll();
    }
    ?>
    <div class="table-wrap"><table class="grid">
        <tr><th>教练</th><th>擅长项目</th><th>任职类型</th><th>联系方式</th></tr>
        <?php if (!$coachList): ?>
            <tr><td colspan="4" style="color:#999;text-align:center">暂无关联教练（有了排课后这里会自动出现）</td></tr>
        <?php else: foreach ($coachList as $c): ?>
            <tr>
                <td class="nowrap"><?= xclean($c['name']) ?></td>
                <td><?= xclean($c['skill']) !== '' ? xclean($c['skill']) : '<span style="color:#999">—</span>' ?></td>
                <td class="nowrap"><?= coach_job_html((int)$c['job_type']) ?></td>
                <td class="nowrap"><?= contact_link((string)$c['phone']) ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div class="stat-foot">手机号仅对「教过你课程的教练」展示，点击可直接拨打。课表中每节课的「查看教练」还可看到教练简介。</div>
</div>

<div class="card">
    <h2>快捷操作</h2>
    <div class="btnbar">
        <a href="<?= site_url('student/scan.php') ?>" class="btn">扫一扫签到</a>
        <a href="<?= site_url('student/my_schedule.php') ?>" class="btn gray">查看完整课表</a>
        <a href="<?= site_url('student/my_finance.php') ?>" class="btn gray">我的缴费/课时</a>
        <a href="<?= site_url('student/my_notice.php') ?>" class="btn gray">站内通知</a>
        <a href="<?= site_url('student/profile.php') ?>" class="btn gray">修改密码</a>
        <button type="button" class="gray" title="生成课表二维码，扫码在手机上查看"
                onclick="qrPage(<?= htmlspecialchars(json_encode('我的课表', JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode(site_url('student/my_schedule.php'), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)">手机看课表（二维码）</button>
    </div>
</div>
<!-- 二维码：前端本地生成（static/js/qr-pack.js，合并包），不请求任何在线接口 -->
<script src="<?= site_url('static/js/qr-pack.js') ?>"></script>
<script>
function qrPage(title, url) {
    qrCode.modal(title, url, {
        tip: '扫码用手机打开本页（需登录本人账号）',
        filename: title,
        alt: title + '二维码'
    });
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
