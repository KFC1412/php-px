<?php
// 管理员学员管理 - 列表筛选+开通账号+档案页+重置密码+批量操作
require_once __DIR__ . '/header.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';

// 学员档案页：一键查看基本信息+统计+课表+课时流水+财务记录+通知记录
if ($act === 'view' && (int)($_GET['id'] ?? 0) > 0) {
    $sid = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT * FROM student WHERE id=?");
    $stmt->execute([$sid]);
    $stu = $stmt->fetch();
    if (!$stu) { echo msg_raw('学员不存在', 'err'); require __DIR__ . '/footer.php'; exit; }

    // 统计概览
    $sumPay   = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE student_id=? AND type='缴费'");
    $sumPay->execute([$sid]);  $totalPay  = (float)$sumPay->fetchColumn();
    $sumRefund= $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE student_id=? AND type='退费'");
    $sumRefund->execute([$sid]);$totalRefund = (float)$sumRefund->fetchColumn();
    $sumAdd   = $pdo->prepare("SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id=? AND change_num>0");
    $sumAdd->execute([$sid]);  $totalAdd  = (int)$sumAdd->fetchColumn();
    $sumUse   = $pdo->prepare("SELECT COALESCE(SUM(ABS(change_num)),0) FROM lesson_log WHERE student_id=? AND change_num<0");
    $sumUse->execute([$sid]); $totalUse  = (int)$sumUse->fetchColumn();
    $cntLeave = $pdo->prepare("SELECT COUNT(*) FROM leave_apply WHERE student_id=? AND audit_status=0");
    $cntLeave->execute([$sid]); $pendingLeave = (int)$cntLeave->fetchColumn();
    $cntWait  = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE (student_id=? OR (',' || student_ids || ',') LIKE ?) AND status=0 AND start_time>?");
    $cntWait->execute([$sid, '%,' . $sid . ',%', date('Y-m-d H:i:s')]); $pendingClass = (int)$cntWait->fetchColumn();

    // 课表（最近20条，学员归属匹配；教练名按CSV多值解析）
    $sched = $pdo->prepare("SELECT s.*, c.name AS course_name, ct.name AS court_name
        FROM schedule s LEFT JOIN course c ON s.course_id=c.id LEFT JOIN court ct ON s.court_id=ct.id
        WHERE (s.student_id=? OR (',' || s.student_ids || ',') LIKE ?) ORDER BY s.start_time DESC LIMIT 20");
    $sched->execute([$sid, '%,' . $sid . ',%']); $schedList = $sched->fetchAll();
    // 课时流水（最近20条）
    $logs = $pdo->prepare("SELECT * FROM lesson_log WHERE student_id=? ORDER BY id DESC LIMIT 20");
    $logs->execute([$sid]); $logList = $logs->fetchAll();
    // 财务（最近20条）
    $fins = $pdo->prepare("SELECT * FROM finance WHERE student_id=? ORDER BY id DESC LIMIT 20");
    $fins->execute([$sid]); $finList = $fins->fetchAll();
    // 通知记录（最近20条）
    $nots = $pdo->prepare("SELECT * FROM notice_user WHERE student_id=? ORDER BY id DESC LIMIT 20");
    $nots->execute([$sid]); $notList = $nots->fetchAll();
    // 请假记录（最近20条）
    $leaves = $pdo->prepare("SELECT la.*, s.start_time, s.end_time FROM leave_apply la
        LEFT JOIN schedule s ON la.schedule_id = s.id
        WHERE la.student_id=? ORDER BY la.id DESC LIMIT 20");
    $leaves->execute([$sid]); $leaveList = $leaves->fetchAll();
    // 本月消耗课时
    $mStart = date('Y-m-01 00:00:00'); $mEnd = date('Y-m-t 23:59:59');
    $mUse = $pdo->prepare("SELECT COALESCE(SUM(ABS(change_num)),0) FROM lesson_log WHERE student_id=? AND change_num<0 AND created_at BETWEEN ? AND ?");
    $mUse->execute([$sid, $mStart, $mEnd]); $monthUse = (int)$mUse->fetchColumn();
    // 请假统计
    $leaveCntByStatus = [0=>0,1=>0,2=>0];
    foreach ($leaveList as $lv) { $leaveCntByStatus[(int)$lv['audit_status']]++; }
    $leaveAuditMap = [0=>'待审', 1=>'通过', 2=>'驳回'];
    $leaveAuditCls = [0=>'orange', 1=>'green', 2=>'red'];

    $stMap = [0=>'待上课',1=>'已上完',2=>'请假待审',3=>'已取消',4=>'上课中'];
    $stCls = [0=>'orange',1=>'green',2=>'blue',3=>'gray',4=>'red'];

    // v13：健康告知里要显示「异常记录」与「归档材料」的条数，让人知道点进去有什么
    $injuryCnt = 0; $injuryPend = 0; $fileCnt = 0;
    try {
        $q = $pdo->prepare("SELECT COUNT(*), SUM(CASE WHEN ack_status=0 THEN 1 ELSE 0 END) FROM injury_log WHERE student_id=?");
        $q->execute([$sid]);
        [$injuryCnt, $injuryPend] = array_map('intval', $q->fetch(PDO::FETCH_NUM));
    } catch (PDOException $e) { }
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM student_file WHERE student_id=? AND IFNULL(deleted_at,'')=''");
        $q->execute([$sid]);
        $fileCnt = (int)$q->fetchColumn();
    } catch (PDOException $e) { }
    ?>
    <div class="card">
        <h2>学员档案：<?= xclean($stu['name']) ?>（<?= xclean($stu['phone']) ?>）</h2>
<?= msg_html('admin.student.view') ?>
        <table class="grid">
            <tr><th style="width:100px">姓名</th><td><?= xclean($stu['name']) ?></td>
                <th style="width:100px">手机号</th><td><?= xclean($stu['phone']) ?></td></tr>
            <tr><th>性别</th><td><?= gender_html($stu['gender']) ?>
                    <a href="<?= site_url('admin/student.php?gender=' . (int)$stu['gender']) ?>" title="列出全部「<?= xclean(gender_text((int)$stu['gender'])) ?>」的学员" style="font-size:12px;margin-left:6px">看同性别学员 ›</a></td>
                <th>出生日期</th><td><?= xclean(birthday_age_text($stu['birthday'])) ?>
                    <?php if (student_is_minor($stu)): ?><span class="badge orange" title="未满18周岁（或生日未填），合同需监护人代签">未成年</span><?php endif; ?>
                    <span style="color:#999;font-size:12px">（年龄按出生日期自动计算，不单独存档）</span></td></tr>
            <tr><th>监护人</th><td colspan="3"><?php $gTx = guardian_text($stu); ?>
                    <?php if ($gTx !== ''): ?><?= xclean($gTx) ?>
                    <?php elseif (student_is_minor($stu)): ?><span style="color:#e65100">未登记</span>
                        <span style="color:#999;font-size:12px">（未成年学员签署合同时必须填写，否则合同无法发起）</span>
                    <?php else: ?><span style="color:#999">—（已成年，无需监护人）</span><?php endif; ?>
                    <a href="<?= site_url('admin/student.php?act=edit&id=' . $sid) ?>" style="font-size:12px;margin-left:8px">编辑 ›</a></td></tr>
            <tr><th>级别</th><td><?= level_html($stu['level']) ?>
                    <?php if (trim((string)$stu['level']) !== ''): ?><a href="<?= site_url('admin/student.php?level=' . urlencode(trim((string)$stu['level']))) ?>" title="列出全部级别为「<?= xclean(trim((string)$stu['level'])) ?>」的学员" style="font-size:12px;margin-left:6px">看同级别学员 ›</a><?php endif; ?></td>
                <th>账号状态</th><td><?= $stu['status']==1?'<span class="badge green">启用</span>':'<span class="badge red">禁用</span>' ?></td></tr>
            <tr><th>注册时间</th><td><?= xclean($stu['created_at']) ?></td>
                <th>更新时间</th><td><?= xclean($stu['updated_at']) ?></td></tr>
            <tr><th>来源渠道</th><td colspan="3">
                    <?php if (trim((string)($stu['source'] ?? '')) !== ''): ?><?= xclean((string)$stu['source']) ?>
                    <?php else: ?><span style="color:#999">未登记</span><?php endif; ?>
                    <a href="<?= site_url('admin/student.php?act=edit&id=' . $sid) ?>" style="font-size:12px;margin-left:8px">编辑 ›</a>
                </td></tr>
            <tr><th>电子邮箱</th><td colspan="3">
                    <?php if (trim((string)$stu['email']) !== ''): ?><?= xclean($stu['email']) ?>
                        <span class="badge <?= mail_notify_on() ? 'green' : 'gray' ?>" title="后台「安全设置 → 发信通道」里的通知邮件开关"><?= mail_notify_on() ? '会收到通知邮件' : '通知邮件已关闭' ?></span>
                    <?php else: ?><span style="color:#999">未登记（不发通知邮件）</span><?php endif; ?>
                    <a href="<?= site_url('admin/student.php?act=edit&id=' . $sid) ?>" style="font-size:12px;margin-left:8px">编辑 ›</a>
                </td></tr>
            <tr><th>剩余课时</th><td class="<?= (int)$stu['remain_lesson']<=5?'hl-red':'hl-green' ?>" style="font-size:18px;font-weight:bold"><?= (int)$stu['remain_lesson'] ?> <?= (int)$stu['remain_lesson']<=5?'<span style="font-size:12px;color:#c62828">[课时预警]</span>':'' ?></td>
                <th></th><td></td></tr>
            <?php
            // 健康告知（v13）：运动培训必须知道孩子有没有哮喘、心脏病、过敏，
            // 出事时"我们不知道他有这个病"是最无力的一句话。
            $hNote = trim((string)($stu['health_note'] ?? ''));
            $hAck  = trim((string)($stu['health_ack_at'] ?? ''));
            ?>
            <tr>
                <th>健康告知</th>
                <td colspan="3">
                    <?php if ($hNote !== ''): ?>
                        <span style="color:#c62828"><?= nl2br(xclean($hNote)) ?></span>
                    <?php else: ?>
                        <span style="color:#999">未填写（无既往病史/过敏/不宜剧烈运动情况）</span>
                    <?php endif; ?>
                    <?php if ($hAck !== ''): ?>
                        <span class="badge green">监护人已确认 <?= xclean(mb_substr($hAck, 0, 10)) ?></span>
                        <?php if (trim((string)($stu['health_ack_by'] ?? '')) !== ''): ?>
                            <span style="font-size:12px;color:#888">确认人：<?= xclean((string)$stu['health_ack_by']) ?></span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="badge orange">尚未获得监护人确认</span>
                    <?php endif; ?>
                    <?php
                    // v14：教练已阅读/确认健康告知（教练端「我的学员」点确认后回写）
                    $hcAt = trim((string)($stu['health_coach_at'] ?? ''));
                    $hcBy = trim((string)($stu['health_coach_by'] ?? ''));
                    if ($hcAt !== ''): ?>
                        <span class="badge green">教练已确认 <?= xclean(mb_substr($hcAt, 0, 16)) ?><?= $hcBy !== '' ? '（' . xclean($hcBy) . '）' : '' ?></span>
                    <?php elseif ($hNote !== ''): ?>
                        <span class="badge gray">教练尚未确认阅读</span>
                    <?php endif; ?>
                    <a href="<?= site_url('admin/student.php?act=edit&id=' . $sid) ?>" style="font-size:12px;margin-left:8px">编辑 ›</a>
                    <?php if ((int)$injuryCnt > 0): ?>
                        <a href="<?= site_url('admin/injury.php?student_id=' . $sid) ?>" style="font-size:12px;margin-left:8px;color:#c62828">异常记录 <?= (int)$injuryCnt ?> 条（待确认 <?= (int)$injuryPend ?>）›</a>
                    <?php endif; ?>
                    <?php if ($fileCnt > 0): ?>
                        <a href="<?= site_url('admin/student_file.php?student_id=' . $sid) ?>" style="font-size:12px;margin-left:8px">归档材料 <?= $fileCnt ?> 份 ›</a>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
        <div class="btnbar" style="border-top:1px solid #eee;padding-top:8px;margin-top:8px">
            <span style="color:#666;font-size:12px;margin-right:8px">账号操作：</span>
            <a href="<?= site_url('admin/student.php?act=edit&id=' . $sid) ?>" class="btn small">编辑资料</a>
            <a href="<?= site_url('admin/student_do.php?act=reset&id=' . $sid . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认重置密码为123456？')" title="密码将被重置为123456，学员登录后需立即修改" class="btn small gray">重置密码</a>
            <?php if ($stu['status']==1): ?>
                <a href="<?= site_url('admin/student_do.php?act=status&id=' . $sid . '&v=0&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认禁用该账号？禁用后该学员将无法登录')" class="btn small red" title="禁止该学员登录学员中心">禁用账号</a>
            <?php else: ?>
                <a href="<?= site_url('admin/student_do.php?act=status&id=' . $sid . '&v=1&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认启用该账号？')" class="btn small" title="恢复该学员登录权限">启用账号</a>
            <?php endif; ?>
        </div>
        <div class="btnbar">
            <span style="color:#666;font-size:12px;margin-right:8px">业务操作：</span>
            <a href="<?= site_url('admin/finance.php?act=pay&student_id=' . $sid) ?>" title="直接进入缴费录入表单，并已自动选中该学员" class="btn small">新增缴费</a>
            <a href="<?= site_url('admin/schedule.php?act=add&student_id=' . $sid) ?>" title="直接进入排课表单，并已自动选中该学员" class="btn small">新增排课</a>
            <a href="<?= site_url('admin/schedule.php?student_id=' . $sid) ?>" title="查看该学员的全部排课记录" class="btn small gray">课表记录</a>
            <a href="<?= site_url('admin/lesson_log.php?student_id=' . $sid) ?>" title="查看该学员的课时流水" class="btn small gray">课时流水</a>
            <a href="<?= site_url('admin/finance.php?month=' . date('Y-m')) ?>" title="查看本月财务（可在该页按学员核对）" class="btn small gray">财务明细</a>
            <a href="<?= site_url('admin/leave.php?student_id=' . $sid) ?>" title="查看该学员的请假申请" class="btn small gray">请假审核</a>
            <a href="<?= site_url('admin/student_eval.php?student_id=' . $sid) ?>" title="体测与技术等级档案" class="btn small">成长档案</a>
            <a href="<?= site_url('admin/injury.php?student_id=' . $sid) ?>" title="上课伤病/异常记录与家长确认" class="btn small gray">异常记录</a>
            <a href="<?= site_url('admin/student_file.php?student_id=' . $sid) ?>" title="体检表/保险单/免责声明等材料归档" class="btn small gray">材料归档</a>
            <a href="<?= site_url('admin/review.php?coach_id=0') ?>" title="课后点评（可在列表按学员核对）" class="btn small gray">课后点评</a>
            <a href="<?= site_url('admin/print.php?type=cert&id=' . $sid) ?>" target="_blank" title="生成结业证明（可打印/另存 PDF）" class="btn small gray">结业证明</a>
            <a href="<?= site_url('admin/print.php?type=report&id=' . $sid) ?>" target="_blank" title="生成学期成长报告：课时+出勤+点评+成长档案一页汇总（可打印/另存 PDF）" class="btn small gray">成长报告</a>
            <a href="<?= site_url('admin/student.php') ?>" class="btn small gray" style="float:right">返回列表</a>
        </div>
    </div>

    <div class="card">
        <h2>课时调整</h2>
        <div class="msg info">课时只能通过流水记录变动，此入口用于管理员手工补录/修正课时（如活动赠送、录入更正）。提交后剩余课时由课时流水自动重算。</div>
        <form action="<?= site_url('admin/student_do.php?act=adjust_lesson') ?>" method="post" onsubmit="return checkAdjust()">
            <?= csrf_field() ?>
            <input type="hidden" name="form_nonce" value="<?= form_nonce_issue('student:adjust') ?>">
            <input type="hidden" name="id" value="<?= $sid ?>">
            <div class="form-row">
                <label>变动课时</label>
                <div class="ctrl"><input type="number" step="1" name="change_num" id="change_num" required placeholder="正数增加，负数扣减，如 5 或 -2">
                <div class="hint">当前剩余课时：<?= (int)$stu['remain_lesson'] ?> 课时</div></div>
            </div>
            <div class="form-row">
                <label>调整原因</label>
                <div class="ctrl"><input type="text" name="remark" id="adjust_remark" maxlength="100" required placeholder="如：活动赠送 / 录入更正"></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">提交课时调整</button></div>
            </div>
        </form>
        <script>
        function checkAdjust() {
            var v = parseInt(document.getElementById('change_num').value, 10);
            var r = document.getElementById('adjust_remark').value.trim();
            if (isNaN(v) || v === 0) { alert('变动课时必须为非0整数'); return false; }
            if (r.length < 2) { alert('请填写调整原因（至少2个字）'); return false; }
            var remain = <?= (int)$stu['remain_lesson'] ?>;
            if (v < 0 && remain + v < 0) { alert('扣减后剩余课时不能为负（当前 ' + remain + '）'); return false; }
            return confirm('确认将该学员课时调整为 ' + (v > 0 ? '+' : '') + v + ' 课时？');
        }
        </script>
    </div>

    <div class="card">
        <h2>数据概览</h2>
        <div class="stat-row">
            <div class="stat-cell"><div class="stat-num hl-green">¥<?= number_format($totalPay,2) ?></div><div class="stat-label">累计缴费</div></div>
            <div class="stat-cell"><div class="stat-num hl-red">¥<?= number_format($totalRefund,2) ?></div><div class="stat-label">累计退费</div></div>
            <div class="stat-cell"><div class="stat-num hl-green">+<?= $totalAdd ?></div><div class="stat-label">累计充值课时</div></div>
            <div class="stat-cell"><div class="stat-num hl-red">-<?= $totalUse ?></div><div class="stat-label">累计消耗课时</div></div>
            <div class="stat-cell"><div class="stat-num hl-red">-<?= $monthUse ?></div><div class="stat-label">本月消耗课时</div></div>
            <div class="stat-cell"><div class="stat-num <?= $pendingClass>0?'hl-orange':'' ?>"><?= $pendingClass ?></div><div class="stat-label">待上课数</div></div>
            <div class="stat-cell"><div class="stat-num <?= $pendingLeave>0?'hl-orange':'' ?>"><?= $pendingLeave ?></div><div class="stat-label">待审请假</div></div>
        </div>
    </div>

    <div class="card"><h2>最近20条课表</h2>
        <div class="table-wrap"><table class="grid">
            <tr><th>时间</th><th>课程</th><th>教练</th><th>场地</th><th>状态</th></tr>
            <?php if (!$schedList): ?><tr><td colspan="5" style="color:#999;text-align:center">暂无</td></tr>
            <?php else: foreach ($schedList as $s): ?>
                <tr><td><?= xclean($s['start_time']) ?></td><td><?= xclean($s['course_name']) ?></td><td><?= sched_names_text(sched_names($pdo, sched_id_list($s, 'coach_ids', 'coach_id'), 'coach')) ?></td><td><?= xclean($s['court_name']) ?></td><td><span class="badge <?= $stCls[$s['status']] ?? 'gray' ?>"><?= $stMap[$s['status']] ?? '?' ?></span></td></tr>
            <?php endforeach; endif; ?>
        </table></div>
    </div>

    <div class="card"><h2>最近20条课时流水</h2>
        <div class="table-wrap"><table class="grid">
            <tr><th>时间</th><th>类型</th><th>变动</th><th>操作人</th><th>备注</th></tr>
            <?php if (!$logList): ?><tr><td colspan="5" style="color:#999;text-align:center">暂无</td></tr>
            <?php else: foreach ($logList as $l): ?>
                <tr><td><?= xclean($l['created_at']) ?></td><td><?= xclean($l['type']) ?></td><td class="<?= $l['change_num']>=0?'hl-green':'hl-red' ?>"><?= $l['change_num']>=0?'+':'' ?><?= (int)$l['change_num'] ?></td><td><?= xclean($l['created_by']) ?></td><td><?= xclean($l['remark']) ?></td></tr>
            <?php endforeach; endif; ?>
        </table></div>
    </div>

    <div class="card"><h2>最近20条财务记录</h2>
        <div class="table-wrap"><table class="grid">
            <tr><th>时间</th><th>类型</th><th>方式</th><th>金额</th><th>操作人</th></tr>
            <?php if (!$finList): ?><tr><td colspan="5" style="color:#999;text-align:center">暂无</td></tr>
            <?php else: foreach ($finList as $f): ?>
                <tr><td><?= xclean($f['created_at']) ?></td><td><span class="badge <?= $f['type']=='缴费'?'green':'red' ?>"><?= xclean($f['type']) ?></span></td><td><?= xclean($f['pay_type']) ?></td><td class="hl-green">¥<?= number_format($f['amount'],2) ?></td><td><?= xclean($f['created_by']) ?></td></tr>
            <?php endforeach; endif; ?>
        </table></div>
    </div>

    <div class="card"><h2>最近20条通知记录</h2>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:150px">时间</th><th>标题</th><th>内容</th><th style="width:60px">已读</th></tr>
            <?php if (!$notList): ?><tr><td colspan="4" style="color:#999;text-align:center">暂无</td></tr>
            <?php else: foreach ($notList as $n): ?>
                <tr><td><?= xclean($n['created_at']) ?></td><td><?= xclean($n['title']) ?></td><td><?= xclean($n['content']) ?></td><td><?= $n['is_read']==1?'<span class="badge green">已读</span>':'<span class="badge gray">未读</span>' ?></td></tr>
            <?php endforeach; endif; ?>
        </table></div>
    </div>

    <div class="card"><h2>最近20条请假记录（待审 <?= $leaveCntByStatus[0] ?> / 通过 <?= $leaveCntByStatus[1] ?> / 驳回 <?= $leaveCntByStatus[2] ?>）</h2>
        <div class="table-wrap"><table class="grid">
            <tr><th>申请时间</th><th>排课时间</th><th>请假原因</th><th>状态</th><th>审核人/时间</th></tr>
            <?php if (!$leaveList): ?><tr><td colspan="5" style="color:#999;text-align:center">暂无请假记录</td></tr>
            <?php else: foreach ($leaveList as $lv): ?>
                <tr>
                    <td><?= xclean($lv['created_at']) ?></td>
                    <td><?= xclean($lv['start_time']) ?> ~ <?= xclean($lv['end_time']) ?></td>
                    <td><?= xclean($lv['reason']) ?></td>
                    <td><span class="badge <?= $leaveAuditCls[$lv['audit_status']] ?? 'gray' ?>"><?= $leaveAuditMap[$lv['audit_status']] ?? '?' ?></span></td>
                    <td><?= xclean($lv['audit_by']) ?><?= $lv['audit_time'] ? ' / ' . xclean($lv['audit_time']) : '' ?></td>
                </tr>
            <?php endforeach; endif; ?>
        </table></div>
    </div>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 编辑学员基本信息表单
if ($act === 'edit' && (int)($_GET['id'] ?? 0) > 0) {
    $sid = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT * FROM student WHERE id=?");
    $stmt->execute([$sid]);
    $stu = $stmt->fetch();
    if (!$stu) { echo msg_raw('学员不存在', 'err'); require __DIR__ . '/footer.php'; exit; }
    ?>
    <div class="card">
        <h2>编辑学员资料：<?= xclean($stu['name']) ?></h2>
<?= msg_html('admin.student.edit') ?>
        <form action="<?= site_url('admin/student_do.php?act=edit') ?>" method="post" onsubmit="return checkEdit()">
            <?= csrf_field() ?>
            <input type="hidden" name="form_nonce" value="<?= form_nonce_issue('student:edit') ?>">
            <input type="hidden" name="id" value="<?= (int)$stu['id'] ?>">
            <div class="form-row">
                <label>姓名</label>
                <div class="ctrl"><input type="text" name="name" id="name" value="<?= xclean($stu['name']) ?>" maxlength="20" required></div>
            </div>
            <div class="form-row">
                <label>手机号</label>
                <div class="ctrl"><input type="tel" name="phone" id="phone" value="<?= xclean($stu['phone']) ?>" maxlength="11" required placeholder="11位手机号"></div>
            </div>
<?= email_field_html($stu) ?>
<?= source_select_html($stu) ?>
<?= profile_fields_html($stu) ?>
<?= guardian_fields_html($stu) ?>
            <?php
            // 健康告知（v13）：填了内容就必须有人确认 —— 这是运动培训里最实在的一道保护
            $hNoteE = (string)($stu['health_note'] ?? '');
            $hAckE  = (string)($stu['health_ack_at'] ?? '');
            $hByE   = (string)($stu['health_ack_by'] ?? '');
            ?>
            <div class="form-row">
                <label>健康告知</label>
                <div class="ctrl">
                    <textarea name="health_note" maxlength="500" placeholder="既往病史、过敏、哮喘、心脏病、近期骨折或医生建议不宜剧烈运动等；无则留空"><?= xclean($hNoteE) ?></textarea>
                    <div style="margin-top:6px;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <input type="text" name="health_ack_by" value="<?= xclean($hByE) ?>" maxlength="30" placeholder="监护人姓名（确认人）" style="width:160px">
                        <label style="display:inline-flex;align-items:center;gap:4px;font-size:13px">
                            <input type="checkbox" name="health_ack" value="1" <?= $hAckE !== '' ? 'checked' : '' ?>>
                            监护人已确认以上健康信息
                        </label>
                        <?php if ($hAckE !== ''): ?><span class="badge green">确认于 <?= xclean(mb_substr($hAckE, 0, 16)) ?></span><?php endif; ?>
                    </div>
                    <div style="color:#999;font-size:12px;margin-top:4px">
                        填写内容会显示在学员档案与教练端「我的学员」中，教练上课前能看到。取消勾选会清除确认时间（内容保留）。
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label>账号状态</label>
                <div class="ctrl"><select name="status">
                    <option value="1" <?= $stu['status']==1?'selected':'' ?>>启用</option>
                    <option value="0" <?= $stu['status']==0?'selected':'' ?>>禁用</option>
                </select></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <a href="<?= site_url('admin/student.php?act=view&id=' . $sid) ?>" class="btn gray">取消</a>
                <span style="color:#999;font-size:12px;margin-left:8px">提示：剩余课时只能通过课时流水自动计算，无法在此直接修改</span></div>
            </div>
        </form>
    </div>
    <script src="<?= site_url('static/js/profile.js') ?>"></script>
    <script>
    function checkEdit() {
        var n = document.getElementById('name').value.trim();
        var p = document.getElementById('phone').value.trim();
        if (n.length < 2) { alert('姓名至少2个字'); return false; }
        if (!/^1[3-9]\d{9}$/.test(p)) { alert('请填写正确的11位手机号'); return false; }
        return true;
    }
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 开通学员账号表单
if ($act === 'add') {
    // 从体验课成交过来的：带上预约ID，姓名手机预填（成交建学员是同一条线，不让人重敲一遍）
    $fromTrial = v_get_int('trial');
    $preName = $prePhone = '';
    if ($fromTrial > 0) {
        $st = $pdo->prepare("SELECT name, phone FROM trial_book WHERE id=?");
        $st->execute([$fromTrial]);
        $tb = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $preName  = (string)($tb['name'] ?? '');
        $prePhone = (string)($tb['phone'] ?? '');
    }
    ?>
    <div class="card">
        <h2>开通学员账号</h2>
<?= msg_html('admin.student.add') ?>
        <?php if ($fromTrial > 0): ?>
        <div class="msg info">正在为<b>体验课预约 #<?= $fromTrial ?></b> 登记学员。保存后会<mark class="key">自动回写成交状态</mark>并直接跳到「发起合同」，一条线走完。</div>
        <?php endif; ?>
        <form action="<?= site_url('admin/student_do.php') ?>" method="post" onsubmit="return checkStu()" data-draft="student_add">
            <?= csrf_field() ?>
            <input type="hidden" name="form_nonce" value="<?= form_nonce_issue('student:add') ?>">
            <input type="hidden" name="trial_id" value="<?= (int)$fromTrial ?>">
            <div class="form-row">
                <label>姓名</label>
                <div class="ctrl"><input type="text" name="name" id="name" maxlength="20" value="<?= xclean($preName) ?>" required></div>
            </div>
            <div class="form-row">
                <label>手机号</label>
                <div class="ctrl"><input type="tel" name="phone" id="phone" maxlength="11" value="<?= xclean($prePhone) ?>" required placeholder="11位手机号"></div>
            </div>
<?= email_field_html([]) ?>
<?= source_select_html([]) ?>
            <div class="form-row">
                <label>初始密码</label>
                <div class="ctrl"><input type="text" name="password" id="password" maxlength="20" value="123456" required>
                <div style="color:#999;font-size:12px">默认123456，请提示学员登录后修改</div></div>
            </div>
<?= profile_fields_html([]) ?>
<?= guardian_fields_html([]) ?>
            <div class="form-row">
                <label>健康告知</label>
                <div class="ctrl">
                    <textarea name="health_note" maxlength="500" placeholder="既往病史、过敏、哮喘、心脏病、近期骨折或医生建议不宜剧烈运动等；无则留空"></textarea>
                    <div style="margin-top:6px">
                        <input type="text" name="health_ack_by" maxlength="30" placeholder="监护人姓名（确认人）" style="width:160px">
                        <label style="font-size:13px"><input type="checkbox" name="health_ack" value="1"> 监护人已确认健康信息</label>
                    </div>
                </div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">开通</button>
                <a href="<?= site_url('admin/student.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <!-- profile.js 已在上方引入，此处不再重复请求 -->
    <script>
    function checkStu() {
        var n = document.getElementById('name').value.trim();
        var p = document.getElementById('phone').value.trim();
        var pw = document.getElementById('password').value;
        if (n.length < 2) { alert('姓名至少2个字'); return false; }
        if (!/^1[3-9]\d{9}$/.test(p)) { alert('请填写正确的11位手机号'); return false; }
        if (pw.length < 6) { alert('密码至少6位'); return false; }
        return true;
    }
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 列表+筛选+批量操作
$nameFilter = trim($_GET['name'] ?? '');
$phoneFilter = trim($_GET['phone'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$lowFilter = $_GET['low'] ?? '';    // 课时预警筛选
$monthFilter = trim($_GET['created_month'] ?? '');  // 注册月份筛选（仪表盘"本月新增学员"点进来即带此参数）
if (!preg_match('/^\d{4}-\d{2}$/', $monthFilter)) { $monthFilter = ''; }
// 档案字段筛选（性别 / 级别）。⚠️ 性别用「未设置」也是合法筛选条件（值为 '0'），
//    所以判定必须写 !==''，不能写成 if ($genderFilter) —— 那样选「未设置」会被当成没选。
$genderFilter = trim((string)($_GET['gender'] ?? ''));
if (!v_in($genderFilter, ['0', '1', '2'])) { $genderFilter = ''; }
$levelFilter = trim($_GET['level'] ?? '');
// v14：来源渠道筛选（经营报表「学员来源渠道」点进来即带此参数；值为「未登记」表示 source 为空）
$sourceFilter = trim((string)($_GET['source'] ?? ''));
if ($sourceFilter !== '' && $sourceFilter !== '未登记' && !in_array($sourceFilter, stu_sources(), true)) $sourceFilter = '';

$sql = "SELECT * FROM student WHERE 1=1";
$params = [];
if ($nameFilter !== '') { $sql .= " AND name LIKE ?"; $params[] = '%' . $nameFilter . '%'; }
if ($phoneFilter !== '') { $sql .= " AND phone LIKE ?"; $params[] = '%' . $phoneFilter . '%'; }
if ($statusFilter === '1' || $statusFilter === '0') { $sql .= " AND status=?"; $params[] = (int)$statusFilter; }
if ($lowFilter === '1') { $sql .= " AND remain_lesson<=5"; }
if ($monthFilter !== '') { $sql .= " AND strftime('%Y-%m', created_at)=?"; $params[] = $monthFilter; }
if ($genderFilter !== '') { $sql .= " AND gender=?"; $params[] = (int)$genderFilter; }
if ($levelFilter !== '') { $sql .= " AND level LIKE ?"; $params[] = '%' . $levelFilter . '%'; }
if ($sourceFilter === '未登记') { $sql .= " AND IFNULL(source,'')=''"; }
elseif ($sourceFilter !== '') { $sql .= " AND source=?"; $params[] = $sourceFilter; }
// 分页：先按同一套 WHERE 数总数，再取当页（学员多了以后全量 fetchAll 会明显拖慢首屏）
$countSql = preg_replace('/^SELECT \* FROM student/', 'SELECT COUNT(*) FROM student', $sql);
$cnt = $pdo->prepare($countSql);
$cnt->execute($params);
$stuTotal = (int)$cnt->fetchColumn();
list($stuPage, $stuPer, $stuOffset) = page_ctx(20);
$sql .= " ORDER BY id DESC LIMIT " . (int)$stuPer . " OFFSET " . (int)$stuOffset;
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

$stuTips = [];
if ($monthFilter !== '') { $stuTips[] = '注册月份 ' . $monthFilter; }
if ($lowFilter === '1')  { $stuTips[] = '仅课时预警(≤5)'; }
if ($statusFilter === '1' || $statusFilter === '0') { $stuTips[] = '状态 ' . ($statusFilter === '1' ? '启用' : '禁用'); }
if ($genderFilter !== '') { $stuTips[] = '性别 ' . gender_text((int)$genderFilter); }
if ($levelFilter !== '')  { $stuTips[] = '级别 ' . $levelFilter; }
if ($sourceFilter !== '') { $stuTips[] = '来源 ' . $sourceFilter; }
$stuHasFilter = (bool)$stuTips;

// 联动：列表里的「性别 / 级别」点一下就按该值筛选（再点一次取消），并保留当前其它筛选条件
// （姓名/手机/状态/注册月份等）。⚠️ 必须叠加在当前全部筛选之上，不能只带本次条件。
$stuQ = $_GET;
unset($stuQ['act'], $stuQ['id']);   // 列表页不接受 view/edit 的 act/id
$stuFilterUrl = function (array $over) use ($stuQ): string {
    $qs = $stuQ;
    foreach ($over as $k => $v) {
        if ($v === null || $v === '') { unset($qs[$k]); } else { $qs[$k] = (string)$v; }
    }
    $q = http_build_query($qs);
    return site_url('admin/student.php' . ($q !== '' ? '?' . $q : ''));
};
?>
<div class="card">
    <h2>学员管理</h2>
<?= msg_html('admin.student.list') ?>
    <div class="btnbar"><a href="<?= site_url('admin/student.php?act=add') ?>" class="btn">开通学员账号</a>
        <a href="<?= site_url('admin/student_import.php') ?>" class="btn gray">批量导入（CSV）</a>
        <a href="<?= site_url('admin/export.php?type=student') ?>" class="btn gray small">导出学员名册 CSV</a>
    <a href="<?= site_url('admin/student_do.php?act=export&' . http_build_query($_GET) . '&csrf_token=' . csrf_token()) ?>" class="btn gray">导出CSV</a>
    </div>
    <?php if ($stuHasFilter): ?>
        <div class="rel">
            <b>当前筛选：</b><?= xclean(implode(' / ', $stuTips)) ?>（共 <?= $stuTotal ?> 人）
            <a href="<?= site_url('admin/student.php') ?>">清除筛选</a>
        </div>
    <?php endif; ?>
    <form method="get" style="margin-bottom:8px;">
        <input type="text" name="name" placeholder="姓名" value="<?= xclean($nameFilter) ?>" style="width:auto;display:inline-block">
        <input type="text" name="phone" placeholder="手机号" value="<?= xclean($phoneFilter) ?>" style="width:auto;display:inline-block">
        <input type="text" name="level" placeholder="级别" value="<?= xclean($levelFilter) ?>" style="width:auto;display:inline-block">
        <select name="source" style="width:auto;display:inline-block">
            <option value="">全部来源</option>
            <option value="未登记" <?= $sourceFilter === '未登记' ? 'selected' : '' ?>>未登记</option>
            <?php foreach (stu_sources() as $srcOpt): ?>
                <option value="<?= xclean($srcOpt) ?>" <?= $sourceFilter === $srcOpt ? 'selected' : '' ?>><?= xclean($srcOpt) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="month" name="created_month" value="<?= xclean($monthFilter) ?>" title="按注册月份筛选" style="width:auto;display:inline-block">
        <select name="gender" style="width:auto;display:inline-block">
            <option value="">全部性别</option>
            <?php foreach (gender_options() as $gk => $gv): ?>
                <option value="<?= $gk ?>" <?= $genderFilter === (string)$gk ? 'selected' : '' ?>><?= xclean($gv) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" style="width:auto;display:inline-block">
            <option value="">全部状态</option>
            <option value="1" <?= $statusFilter==='1'?'selected':'' ?>>启用</option>
            <option value="0" <?= $statusFilter==='0'?'selected':'' ?>>禁用</option>
        </select>
        <label><input type="checkbox" name="low" value="1" <?= $lowFilter==='1'?'checked':'' ?>>仅课时预警</label>
        <button type="submit" class="small">查询</button>
    </form>
    <form action="<?= site_url('admin/student_do.php?act=batch') ?>" method="post" onsubmit="return confirmBatch(this)">
        <?= csrf_field() ?>
        <input type="hidden" name="form_nonce" value="<?= form_nonce_issue('student:batch') ?>">
        <div class="table-wrap"><table class="grid">
            <tr>
                <th style="width:30px"><input type="checkbox" onclick="toggleAll(this)"></th>
                <th>ID</th><th>姓名</th><th>性别</th><th>年龄</th><th>手机号</th><th>邮箱</th><th>监护人</th><th>级别</th><th>剩余课时</th><th>状态</th><th>注册时间</th><th>操作</th>
            </tr>
            <?php if (!$list): ?>
                <tr><td colspan="13" style="color:#999;text-align:center">暂无学员</td></tr>
            <?php else: foreach ($list as $s): ?>
                <tr class="<?= (int)$s['remain_lesson']<=5?'hl-yellow':'' ?>">
                    <td><input type="checkbox" name="ids[]" value="<?= (int)$s['id'] ?>"></td>
                    <td><?= (int)$s['id'] ?></td>
                    <td><a href="<?= site_url('admin/student.php?act=view&id=' . $s['id']) ?>"><?= xclean($s['name']) ?></a></td>
                    <td><?php $gf = (string)(int)$s['gender']; ?><a href="<?= $stuFilterUrl(['gender' => $genderFilter === $gf ? null : $gf]) ?>" title="按此性别筛选（再点一次取消）" style="text-decoration:none"><?= gender_html($s['gender']) ?></a></td>
                    <td><?= $s['birthday'] === '' ? '<span style="color:#999">—</span>' : '<a href="' . site_url('admin/student.php?act=view&id=' . $s['id']) . '" title="出生日期 ' . xclean($s['birthday']) . '，点击查看档案">' . xclean(age_text($s['birthday'])) . '</a>' ?><?php if (student_is_minor($s)): ?> <span class="badge orange" title="未满18周岁（或生日未填），合同需监护人代签">未成年</span><?php endif; ?></td>
                    <td><?= xclean($s['phone']) ?></td>
                    <td><?php $em = trim((string)($s['email'] ?? '')); ?><?= $em === '' ? '<span style="color:#999" title="未登记邮箱，不会收到通知邮件">—</span>' : xclean($em) ?></td>
                    <td><?php $gTx = guardian_text($s); ?><?php if ($gTx !== '' && !student_is_minor($s)): ?>
                        <?= xclean($gTx) ?> <span class="badge gray" title="学员已成年，监护人信息可归档清理">已成年</span>
                        <a class="btn small gray" href="<?= site_url('admin/student_do.php?act=archive_guardian&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>"
                           onclick="return confirm('该学员已成年，确认归档并清空监护人信息？（会记录操作日志，历史合同里的监护人信息不受影响）')" title="成年后清空档案里的监护人字段，避免后续合同误用">归档监护人</a>
                    <?php elseif ($gTx !== ''): ?>
                        <a href="<?= site_url('admin/student.php?act=edit&id=' . $s['id']) ?>" title="点击编辑监护人信息"><?= xclean($gTx) ?></a>
                    <?php elseif (student_is_minor($s)): ?>
                        <a href="<?= site_url('admin/student.php?act=edit&id=' . $s['id']) ?>" style="color:#e65100" title="未成年学员建议登记监护人，签合同时会自动带出">待补登记</a>
                    <?php else: ?><span style="color:#999">—</span><?php endif; ?></td>
                    <td><?php $lv = trim((string)$s['level']); ?><?php if ($lv !== ''): ?><a href="<?= $stuFilterUrl(['level' => $levelFilter === $lv ? null : $lv]) ?>" title="按此级别筛选（再点一次取消）"><?= level_html($s['level']) ?></a><?php else: ?><?= level_html($s['level']) ?><?php endif; ?></td>
                    <td class="<?= (int)$s['remain_lesson']<=5?'hl-red':'hl-green' ?>"><a href="<?= site_url('admin/lesson_log.php?student_id=' . $s['id']) ?>" title="查看该学员的课时流水"><?= (int)$s['remain_lesson'] ?></a></td>
                    <td><?= $s['status']==1?'<span class="badge green">启用</span>':'<span class="badge gray">禁用</span>' ?></td>
                    <td><?= xclean($s['created_at']) ?></td>
                    <td>
                        <a href="<?= site_url('admin/student.php?act=view&id=' . $s['id']) ?>" title="查看该学员完整档案：基本信息+课表+课时流水+财务记录+通知" class="btn small">档案</a>
                        <a href="<?= site_url('admin/student_do.php?act=reset&id=' . $s['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认重置密码为123456？')" title="将该学员密码重置为初始密码123456" class="btn small gray">重置密码</a>
                        <?php if ($s['status']==1): ?>
                            <a href="<?= site_url('admin/student_do.php?act=status&id=' . $s['id'] . '&v=0&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认禁用该账号？禁用后该学员无法登录')" class="btn small red" title="禁止该学员登录学员中心">禁用</a>
                        <?php else: ?>
                            <a href="<?= site_url('admin/student_do.php?act=status&id=' . $s['id'] . '&v=1&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认启用该账号？')" class="btn small" title="恢复该学员登录权限">启用</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
        </table></div>
        <?= pager_html($stuTotal, $stuPer, $stuPage) ?>
        <div class="btnbar">
            批量操作：
            <button type="submit" name="op" value="enable" class="small">批量启用</button>
            <button type="submit" name="op" value="disable" class="small red">批量禁用</button>
        </div>
    </form>
</div>
<script>
function toggleAll(el) {
    document.querySelectorAll('input[name="ids[]"]').forEach(function(c){ c.checked = el.checked; });
}
function confirmBatch(f) {
    var checked = document.querySelectorAll('input[name="ids[]"]:checked');
    if (checked.length === 0) { alert('请选择学员'); return false; }
    return confirm('确认批量操作 ' + checked.length + ' 名学员？');
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
