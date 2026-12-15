<?php
// 学员缴费/退费记录 - 仅查询本人记录
require_once __DIR__ . '/header.php';
$stu = current_student();
$pdo = db();

$stmt = $pdo->prepare("SELECT * FROM finance WHERE student_id=? ORDER BY created_at DESC");
$stmt->execute([$stu['id']]);
$list = $stmt->fetchAll();

// 统计缴费与退费金额合计
$payTotal = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE student_id=? AND type='缴费'");
$payTotal->execute([$stu['id']]); $paySum = (float)$payTotal->fetchColumn();
$refTotal = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE student_id=? AND type='退费'");
$refTotal->execute([$stu['id']]); $refSum = (float)$refTotal->fetchColumn();

// 剩余课时（与课时流水同源，由触发器维护）
$st = $pdo->prepare("SELECT remain_lesson FROM student WHERE id=?");
$st->execute([$stu['id']]);
$remainNow = (int)$st->fetchColumn();

// 退费申请进度：把「我提的退费到哪一步了」也放到这一页，
// 否则家长只看到钱没到账，却不知道是在审批还是已经被驳回。
$rq = $pdo->prepare("SELECT ra.*, c.no AS ct_no FROM refund_apply ra
                     LEFT JOIN contract c ON ra.contract_id = c.id
                     WHERE ra.student_id=? ORDER BY ra.id DESC LIMIT 20");
$rq->execute([$stu['id']]);
$refundList = $rq->fetchAll();
?>
<!-- 相关页面：把缴费记录和课表/通知串起来，避免学员来回翻菜单 -->
<div class="rel">
    <b>相关页面：</b>
    <a href="<?= site_url('student/my_schedule.php') ?>">我的课表</a>
    <a href="<?= site_url('student/my_notice.php') ?>">站内通知</a>
    <a href="<?= site_url('student/index.php') ?>">返回首页</a>
</div>

<div class="stat-row">
    <div class="stat-cell" style="width:33%">
        <a class="stat-box green" href="<?= site_url('student/my_finance.php') ?>"><div class="num">¥<?= number_format($paySum, 2) ?></div><div class="lbl">累计缴费</div></a>
    </div>
    <div class="stat-cell" style="width:33%">
        <a class="stat-box red" href="<?= site_url('student/my_finance.php') ?>"><div class="num">¥<?= number_format($refSum, 2) ?></div><div class="lbl">累计退费</div></a>
    </div>
    <div class="stat-cell" style="width:33%">
        <a class="stat-box <?= $remainNow<=5?'red':($remainNow<=10?'orange':'blue') ?>" href="<?= site_url('student/my_schedule.php') ?>"><div class="num"><?= $remainNow ?></div><div class="lbl">剩余课时</div></a>
    </div>
</div>

<div class="card">
    <h2>缴费/退费记录</h2>
    <div class="table-wrap"><table class="grid">
        <tr>
            <th>时间</th><th>类型</th><th>支付方式</th><th>金额</th><th>操作人</th><th>操作</th>
        </tr>
        <?php if (!$list): ?>
            <tr><td colspan="6" style="color:#999;text-align:center">暂无记录</td></tr>
        <?php else: foreach ($list as $r): ?>
            <tr>
                <td><?= xclean($r['created_at']) ?></td>
                <td><span class="badge <?= $r['type']=='缴费'?'green':'red' ?>"><?= xclean($r['type']) ?></span></td>
                <td><?= xclean($r['pay_type']) ?></td>
                <td class="<?= $r['type']=='缴费'?'hl-green':'hl-red' ?>">¥<?= number_format($r['amount'], 2) ?></td>
                <td><?= xclean($r['created_by']) ?></td>
                <td><button class="small gray" onclick="showBill(<?= (int)$r['id'] ?>)">单据预览</button></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<!-- ============ 退费申请进度 ============ -->
<?php if ($refundList): ?>
<div class="card">
    <h2>退费申请进度</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>申请时间</th><th>金额 / 课时</th><th>合同</th><th>状态</th><th>说明</th></tr>
        <?php
        $rsMap = [0 => ['审批中', 'orange'], 1 => ['已退款', 'green'], 2 => ['未通过', 'red'], 3 => ['已撤销', 'gray']];
        foreach ($refundList as $r):
            $m = $rsMap[(int)$r['status']] ?? ['未知', 'gray'];
        ?>
            <tr>
                <td><?= xclean($r['apply_at']) ?></td>
                <td>¥<?= number_format((float)$r['amount'], 2) ?> / -<?= (int)$r['lessons'] ?> 课时</td>
                <td><?= $r['ct_no'] ? xclean((string)$r['ct_no']) : '散单' ?></td>
                <td><span class="badge <?= $m[1] ?>"><?= $m[0] ?></span></td>
                <td style="font-size:13px;color:#555">
                    <?= xclean((string)$r['reason']) ?>
                    <?php if ((string)$r['audit_note'] !== ''): ?>
                        <br><span style="color:#c62828">审批意见：<?= xclean((string)$r['audit_note']) ?></span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <p style="color:#888;font-size:12px;margin-top:8px">退款到账以机构实际打款为准；审批通过后课时会同步扣减。</p>
</div>
<?php endif; ?>

<!-- 单据预览弹窗 -->
<div class="modal-mask" id="billModal" onclick="if(event.target===this)this.classList.remove('show')">
    <div class="modal-box">
        <span class="close" onclick="document.getElementById('billModal').classList.remove('show')">×</span>
        <h3>缴费单据</h3>
        <div id="billBody"></div>
    </div>
</div>
<script>
var billMap = {};
<?php foreach ($list as $r): ?>
billMap[<?= (int)$r['id'] ?>] = {
    time: '<?= xclean($r['created_at']) ?>',
    type: '<?= xclean($r['type']) ?>',
    pay:  '<?= xclean($r['pay_type']) ?>',
    amt:  '<?= number_format($r['amount'], 2) ?>',
    by:   '<?= xclean($r['created_by']) ?>',
    remark: '<?= xclean($r['remark']) ?>'
};
<?php endforeach; ?>
function showBill(id) {
    var b = billMap[id];
    if (!b) { document.getElementById('billBody').innerHTML = '<div class="msg err">单据不存在</div>'; }
    else {
        document.getElementById('billBody').innerHTML =
        '<table class="grid">' +
        '<tr><th style="width:100px">单据编号</th><td>FIN-' + String(100000 + id) + '</td></tr>' +
        '<tr><th>时间</th><td>' + b.time + '</td></tr>' +
        '<tr><th>类型</th><td>' + b.type + '</td></tr>' +
        '<tr><th>支付方式</th><td>' + b.pay + '</td></tr>' +
        '<tr><th>金额</th><td>¥' + b.amt + '</td></tr>' +
        '<tr><th>操作人</th><td>' + b.by + '</td></tr>' +
        '<tr><th>备注</th><td>' + (b.remark || '无') + '</td></tr>' +
        '</table><div class="footer" style="margin-top:8px">本单据仅供参考，不作为报销凭证</div>';
    }
    document.getElementById('billModal').classList.add('show');
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
