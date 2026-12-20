<?php
// 家长端首页：孩子概览（基本信息 / 课时 / 待签合同 / 近期课表 / 未读通知）
// 2026-12-10 新增。只读视角：家长能看到、能签合同，但不能改档案数据。
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();
$sid = (int)$pa['student_id'];

$stmt = $pdo->prepare("SELECT * FROM student WHERE id=?");
$stmt->execute([$sid]);
$stu = $stmt->fetch() ?: [];

$remain = (int)($stu['remain_lesson'] ?? 0);
$isMinor = student_is_minor($stu);

// 待签合同（家长端最需要的入口就是它）
$pend = $pdo->prepare("SELECT c.*, c.id AS cid FROM contract c WHERE c.student_id=? AND c.status=0 ORDER BY c.id DESC LIMIT 5");
$pend->execute([$sid]);
$pendList = $pend->fetchAll();

// 近期课表：今天起 7 天内
$from = date('Y-m-d 00:00:00');
$to = date('Y-m-d 23:59:59', strtotime('+7 day'));
$sc = $pdo->prepare("SELECT s.*, c.name AS course_name, ct.name AS court_name
                       FROM schedule s
                       LEFT JOIN course c ON s.course_id = c.id
                       LEFT JOIN court ct ON s.court_id = ct.id
                      WHERE (s.student_id = ? OR (',' || s.student_ids || ',') LIKE ?)
                        AND s.start_time BETWEEN ? AND ?
                      ORDER BY s.start_time ASC LIMIT 8");
$sc->execute([$sid, '%,' . $sid . ',%', $from, $to]);
$schedList = $sc->fetchAll();
$statusText = [0 => '待上课', 1 => '已上完', 2 => '请假待审', 3 => '已取消', 4 => '上课中'];
$statusBadge = [0 => 'orange', 1 => 'green', 2 => 'blue', 3 => 'gray', 4 => 'red'];

// 未读通知
$nt = $pdo->prepare("SELECT id,title,content,created_at FROM notice_user WHERE student_id=? AND is_read=0 ORDER BY id DESC LIMIT 3");
$nt->execute([$sid]);
$noticeList = $nt->fetchAll();

// 健康与异常记录（v13）：家长最该知道的两件事 —— 孩子的健康告知、课上有没有受过伤
// 注意：家长端只读，确认动作在后台（admin/injury.php）由管理员登记家长意见
require_once __DIR__ . '/../lib/injury.php';
$injList = injury_list($pdo, $sid, -1, 5);
$healthNote = trim((string)($stu['health_note'] ?? ''));
$healthAck  = trim((string)($stu['health_ack_at'] ?? ''));

$pageTitle = '孩子概览';
?>
<div class="card">
    <h2>孩子概览</h2>
    <table class="grid" style="width:100%">
        <tr><th style="width:100px">学员</th><td><?= xclean($stu['name'] ?? '') ?>
                <?php if ($isMinor): ?><span class="badge orange">未成年</span><?php endif; ?></td>
            <th style="width:100px">年龄</th><td><?= xclean(age_text($stu['birthday'] ?? '')) ?></td></tr>
        <tr><th>级别</th><td><?= level_html($stu['level'] ?? '') ?></td>
            <th>剩余课时</th><td class="<?= $remain <= 5 ? 'hl-red' : 'hl-green' ?>"><?= $remain ?> 课时
                <?php if ($remain <= 5): ?><span class="badge red">请及时续费</span><?php endif; ?></td></tr>
        <tr><th>监护人</th><td><?= xclean($pa['name'] !== '' ? $pa['name'] : '—') ?></td>
            <th>合同</th><td><a href="<?= site_url('parent/contract.php') ?>">查看孩子的全部合同 ›</a></td></tr>
    </table>
</div>

<?php if ($remain <= 0): ?>
<div class="msg err">
    <b>孩子的课时已用完</b>，无法继续排课或补课。请尽快到前台办理续费，续费后即可恢复约课。
    <?php $cphone = site_config('contact_phone') ?: ''; ?>
    <?php if ($cphone !== ''): ?>咨询电话：<b><?= xclean($cphone) ?></b><?php endif; ?>
</div>
<?php elseif ($remain <= 3): ?>
<div class="msg warn">
    <b>孩子只剩 <?= $remain ?> 节课时</b>，建议尽快续费 —— 课时用完后将无法继续排课与申请补课。
    <?php $cphone = site_config('contact_phone') ?: ''; ?>
    <?php if ($cphone !== ''): ?>可致电 <b><?= xclean($cphone) ?></b> 或联系教练安排续费。<?php endif; ?>
</div>
<?php endif; ?>

<?php if ($pendList): ?>
<div class="card">
    <h2>待签署合同（<?= count($pendList) ?> 份）</h2>
    <div style="color:#c62828;font-size:13px;margin-bottom:6px">以下合同还没有签名，点「立即签署」在手机上阅读全文并手写签名即可。</div>
    <div class="table-wrap"><table class="grid">
        <tr><th>合同编号</th><th>标题</th><th>金额 / 课时</th><th>发起时间</th><th>操作</th></tr>
        <?php foreach ($pendList as $c): ?>
            <tr>
                <td><?= xclean($c['no']) ?></td>
                <td><?= xclean($c['title']) ?></td>
                <td>¥<?= number_format((float)$c['amount'], 2) ?> / <?= (int)$c['total_lesson'] ?> 课时</td>
                <td><?= xclean($c['created_at']) ?></td>
                <td><a class="btn small" href="<?= xclean(contract_url((string)$c['token'])) ?>">立即签署</a></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
</div>
<?php endif; ?>

<div class="card">
    <h2>未来 7 天课表 <a class="more" href="<?= site_url('parent/schedule.php') ?>">查看完整课表 ›</a></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:150px">时间</th><th>课程</th><th>场地</th><th style="width:90px">状态</th></tr>
        <?php if (!$schedList): ?>
            <tr><td colspan="4" style="color:#999;text-align:center">未来 7 天暂无排课</td></tr>
        <?php else: foreach ($schedList as $s): ?>
            <tr>
                <td><?= xclean(substr($s['start_time'], 5, 11)) ?></td>
                <td><?= xclean($s['course_name'] ?: '（未设置课程）') ?></td>
                <td><?= xclean($s['court_name'] ?: '—') ?></td>
                <td><span class="badge <?= $statusBadge[(int)$s['status']] ?? 'gray' ?>"><?= $statusText[(int)$s['status']] ?? '未知' ?></span></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>健康与异常记录</h2>
    <table class="grid" style="width:100%">
        <tr><th style="width:110px">健康告知</th>
            <td><?php if ($healthNote !== ''): ?><span style="color:#b71c1c"><?= nl2br(xclean($healthNote)) ?></span>
                <?php if ($healthAck !== ''): ?><span class="badge green">已确认</span><?php else: ?><span class="badge orange">待确认</span><?php endif; ?>
            <?php else: ?><span style="color:#999">机构尚未登记，如孩子有伤病、过敏或需注意事项，请主动告知教练</span><?php endif; ?></td></tr>
    </table>
    <div class="table-wrap" style="margin-top:8px">
    <table class="grid">
        <tr><th style="width:130px">发生时间</th><th style="width:70px">程度</th><th>情况与处置</th><th style="width:150px">确认状态</th></tr>
        <?php if (!$injList): ?>
            <tr><td colspan="4" style="color:#999;text-align:center">暂无异常记录</td></tr>
        <?php else: foreach ($injList as $ij):
            $lm = injury_level_meta((int)$ij['level']); ?>
            <tr>
                <td style="white-space:nowrap"><?= xclean(substr((string)$ij['happen_at'], 0, 16)) ?></td>
                <td><span class="badge <?= xclean($lm[1]) ?>"><?= xclean($lm[0]) ?></span></td>
                <td><?= nl2br(xclean((string)$ij['detail'])) ?>
                    <?php if (trim((string)$ij['handle']) !== ''): ?><div style="color:#666;font-size:12px">现场处置：<?= xclean((string)$ij['handle']) ?></div><?php endif; ?></td>
                <td style="white-space:nowrap"><?php if ((int)$ij['ack_status'] === 1): ?><span class="badge green">已确认</span>
                        <div style="color:#888;font-size:12px;white-space:normal"><?= xclean((string)$ij['ack_name']) ?> <?= xclean(substr((string)$ij['ack_at'], 0, 16)) ?></div>
                    <?php else: ?><span class="badge orange">待机构登记确认</span>
                        <div style="color:#888;font-size:12px;white-space:normal">如有异议请联系教练</div><?php endif; ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table>
    </div>
</div>

<div class="card">
    <h2>未读通知 <a class="more" href="<?= site_url('parent/notice.php') ?>">全部通知 ›</a></h2>
    <?php if (!$noticeList): ?>
        <div style="color:#999;font-size:13px">暂无未读通知</div>
    <?php else: ?>
        <ul style="margin:0;padding-left:18px;line-height:2">
            <?php foreach ($noticeList as $n): ?>
                <li><b><?= xclean($n['title']) ?></b>　<span style="color:#666"><?= xclean(mb_substr((string)$n['content'], 0, 60)) ?></span>
                    <span style="color:#aaa;font-size:12px"><?= xclean(substr($n['created_at'], 0, 16)) ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>