<?php
// 管理员财务管理 - 缴费录入/退费录入+按月统计+按教练/课程统计+欠费标记
require_once __DIR__ . '/header.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';

// 缴费/退费录入表单
if ($act === 'pay' || $act === 'refund') {
    $presetStudent = (int)($_GET['student_id'] ?? 0);
    $presetContract = (int)($_GET['contract_id'] ?? 0);
    $students = $pdo->query("SELECT id,name,phone,remain_lesson FROM student WHERE status=1 ORDER BY name ASC")->fetchAll();
    // 可关联的合同：已签署待确认 / 已生效（未签的合同不该收钱）
    require_once __DIR__ . '/../lib/contract.php';
    $ctRows = $pdo->query("SELECT id,no,student_id,amount,total_lesson FROM contract
        WHERE status IN (1,2) ORDER BY id DESC")->fetchAll();
    $ctList = [];
    foreach ($ctRows as $ct) {
        $pd = contract_paid($pdo, (int)$ct['id']);
        $ctList[] = [
            'id'       => (int)$ct['id'],
            'sid'      => (int)$ct['student_id'],
            'no'       => (string)$ct['no'],
            'amount'   => (float)$ct['amount'],
            'lesson'   => (int)$ct['total_lesson'],
            'paid'     => (float)$pd['net'],      // 展示用「已收」= 实收净额（真实到手）
            'paidGross'=> (float)$pd['pay'],      // 待收计算用缴费合计（退费不回补，避免引导重复收款）
            'paidLes'  => (int)$pd['lessons'],
        ];
        if ($presetContract === (int)$ct['id']) { $presetStudent = (int)$ct['student_id']; }
    }
    ?>
    <div class="card">
        <h2><?= $act === 'pay' ? '缴费录入' : '退费录入' ?></h2>
<?= msg_html('admin.finance') ?>
        <form action="<?= site_url('admin/finance_do.php') ?>" method="post" onsubmit="return checkFin()">
            <?= csrf_field() ?>
            <input type="hidden" name="form_nonce" value="<?= form_nonce_issue('finance') ?>">
            <input type="hidden" name="act" value="<?= $act ?>">
            <div class="form-row">
                <label>学员</label>
                <div class="ctrl"><select name="student_id" id="student_id" required>
                    <option value="">请选择</option>
                    <?php foreach ($students as $s): ?>
                        <option value="<?= $s['id'] ?>" data-remain="<?= (int)$s['remain_lesson'] ?>" <?= $presetStudent===$s['id']?'selected':'' ?>><?= xclean($s['name']) ?> (<?= xclean($s['phone']) ?>，剩余<?= (int)$s['remain_lesson'] ?>课时)</option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>关联合同</label>
                <div class="ctrl"><select name="contract_id" id="contract_id" onchange="fillFromContract()">
                    <option value="0">不关联（散单）</option>
                    <?php foreach ($ctList as $ct): ?>
                        <option value="<?= $ct['id'] ?>" data-sid="<?= $ct['sid'] ?>"
                                data-amount="<?= $ct['amount'] ?>" data-lesson="<?= $ct['lesson'] ?>"
                                data-due="<?= max(0, round($ct['amount'] - $ct['paidGross'], 2)) ?>"
                                data-due-les="<?= max(0, $ct['lesson'] - $ct['paidLes']) ?>"
                                <?= $presetContract===$ct['id']?'selected':'' ?>><?= xclean($ct['no']) ?>（合同 ¥<?= number_format($ct['amount'],0) ?> / <?= $ct['lesson'] ?>课时，已收 ¥<?= number_format($ct['paid'],0) ?>）</option>
                    <?php endforeach; ?>
                </select>
                <div style="color:#999;font-size:12px">选择合同后自动带出「待收金额 / 未缴课时」；选学员会过滤出该学员的合同</div></div>
            </div>
            <div class="form-row">
                <label>金额(元)</label>
                <div class="ctrl"><input type="number" step="0.01" min="0.01" name="amount" id="amount" required></div>
            </div>
            <div class="form-row">
                <label>课时数</label>
                <div class="ctrl"><input type="number" step="1" min="1" name="lessons" id="lessons" required value="1">
                <div style="color:#999;font-size:12px"><?= $act === 'pay' ? '本次购买的课时数（自动加到剩余课时）' : '本次退费需扣减的课时数' ?></div></div>
            </div>
            <div class="form-row">
                <label>折合单价</label>
                <div class="ctrl"><span id="unitPrice" style="font-weight:bold;color:#1565c0">-</span> 元 / 课时
                <div style="color:#999;font-size:12px">由「金额 ÷ 课时数」自动计算，仅作参考</div></div>
            </div>
            <div class="form-row">
                <label>调整后剩余</label>
                <div class="ctrl"><span id="afterRemain" style="font-weight:bold">-</span> 课时
                <div style="color:#999;font-size:12px"><?= $act === 'pay' ? '当前剩余 + 本次课时' : '当前剩余 - 本次退费课时' ?></div></div>
            </div>
            <div class="form-row">
                <label>支付方式</label>
                <div class="ctrl"><select name="pay_type" id="pay_type">
                    <option value="微信">微信</option>
                    <option value="现金">现金</option>
                    <option value="支付宝">支付宝</option>
                    <option value="银行转账">银行转账</option>
                </select></div>
            </div>
            <div class="form-row">
                <label>备注</label>
                <div class="ctrl"><textarea name="remark" maxlength="200"></textarea></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <a href="<?= site_url('admin/finance.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <script>
    var FIN_ACT = '<?= $act ?>';   // pay=缴费 / refund=退费
    // 联动计算：折合单价 + 调整后剩余课时
    function calcUnit() {
        var amt = parseFloat(document.getElementById('amount').value);
        var ls = parseInt(document.getElementById('lessons').value);
        var upEl = document.getElementById('unitPrice');
        var arEl = document.getElementById('afterRemain');
        if (!isNaN(amt) && amt > 0 && !isNaN(ls) && ls > 0) {
            upEl.innerText = '¥' + (amt / ls).toFixed(2);
        } else {
            upEl.innerText = '-';
        }
        var sel = document.getElementById('student_id');
        var opt = sel.options[sel.selectedIndex];
        var remain = opt ? parseInt(opt.getAttribute('data-remain')) : NaN;
        if (!isNaN(remain) && !isNaN(ls) && ls > 0) {
            var after = FIN_ACT === 'pay' ? remain + ls : remain - ls;
            arEl.innerText = after;
            arEl.style.color = after < 0 ? '#c62828' : '#2e7d32';
        } else {
            arEl.innerText = '-';
            arEl.style.color = '';
        }
    }
    ['amount','lessons','student_id'].forEach(function(id) {
        var el = document.getElementById(id);
        if (el) { el.addEventListener('input', calcUnit); el.addEventListener('change', calcUnit); }
    });

    // 学员变化时，只保留该学员的合同可选（避免把 A 的钱记到 B 的合同上）
    function filterContracts() {
        var sid = document.getElementById('student_id').value;
        var sel = document.getElementById('contract_id');
        if (!sel) return;
        var cur = sel.value;
        var keep = false;
        Array.prototype.forEach.call(sel.options, function (op) {
            if (op.value === '0') return;
            var ok = (sid === '' || op.getAttribute('data-sid') === sid);
            op.hidden = !ok;
            op.disabled = !ok;
            if (ok && op.value === cur) keep = true;
        });
        if (!keep) { sel.value = '0'; }
    }

    // 选中合同 → 带出待收金额与未缴课时（缴费按待收填，退费留空让人自己填）
    function fillFromContract() {
        var sel = document.getElementById('contract_id');
        if (!sel || sel.value === '0') return;
        var op = sel.options[sel.selectedIndex];
        var due = parseFloat(op.getAttribute('data-due'));
        var dueLes = parseInt(op.getAttribute('data-due-les'));
        if (FIN_ACT === 'pay') {
            if (!isNaN(due) && due > 0) document.getElementById('amount').value = due.toFixed(2);
            if (!isNaN(dueLes) && dueLes > 0) document.getElementById('lessons').value = dueLes;
        }
        calcUnit();
    }

    var stuSel = document.getElementById('student_id');
    if (stuSel) { stuSel.addEventListener('change', function () { filterContracts(); calcUnit(); }); }
    filterContracts();
    if (document.getElementById('contract_id').value !== '0') { fillFromContract(); }
    calcUnit();

    function checkFin() {
        var sid = document.getElementById('student_id').value;
        var amt = parseFloat(document.getElementById('amount').value);
        var ls = parseInt(document.getElementById('lessons').value);
        if (!sid) { alert('请选择学员'); return false; }
        if (isNaN(amt) || amt <= 0) { alert('金额必须大于0'); return false; }
        if (isNaN(ls) || ls <= 0) { alert('课时数必须为正整数'); return false; }
        var cs = document.getElementById('contract_id');
        if (cs && cs.value !== '0') {
            var op = cs.options[cs.selectedIndex];
            if (op.getAttribute('data-sid') !== sid) { alert('所选合同不属于该学员，请重新选择'); return false; }
        }
        return true;
    }
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 列表+按月统计
$monthGet = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthGet)) { $monthGet = date('Y-m'); }
$monthStart = $monthGet . '-01 00:00:00';
$monthEnd = date('Y-m-t 23:59:59', strtotime($monthStart));
// 类型筛选（仪表盘/统计卡点进来时只看缴费或只看退费）
$typeFilter = $_GET['type'] ?? '';
if ($typeFilter !== '缴费' && $typeFilter !== '退费') { $typeFilter = ''; }
$prevMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonth = date('Y-m', strtotime($monthStart . ' +1 month'));

// 总收入/总退费
$stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='缴费' AND created_at BETWEEN ? AND ?");
$stmt->execute([$monthStart, $monthEnd]);
$monthPay = (float)$stmt->fetchColumn();
$stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='退费' AND created_at BETWEEN ? AND ?");
$stmt->execute([$monthStart, $monthEnd]);
$monthRef = (float)$stmt->fetchColumn();

// 财务记录列表（带合同编号，方便对账时一眼看到这笔钱属于哪份合同）
$sql = "SELECT f.*, s.name AS stu_name, s.phone AS stu_phone, ct.no AS ct_no
        FROM finance f LEFT JOIN student s ON f.student_id = s.id
        LEFT JOIN contract ct ON ct.id = f.contract_id
        WHERE f.created_at BETWEEN ? AND ?";
$params = [$monthStart, $monthEnd];
if ($typeFilter !== '') { $sql .= " AND f.type=?"; $params[] = $typeFilter; }
$countSql = "SELECT COUNT(*) FROM finance f WHERE f.created_at BETWEEN ? AND ?";
$countParams = [$monthStart, $monthEnd];
if ($typeFilter !== '') { $countSql .= " AND f.type=?"; $countParams[] = $typeFilter; }
$cs = $pdo->prepare($countSql);
$cs->execute($countParams);
$finTotal = (int)$cs->fetchColumn();
list($finPage, $finPer, $finOffset) = page_ctx(30);
$sql .= " ORDER BY f.id DESC LIMIT " . (int)$finPer . " OFFSET " . (int)$finOffset;
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();

// 按课程类型统计：本月缴费总额（每笔缴费只关联该学员的一条排课，避免一对多关联导致金额翻倍）
$stmt = $pdo->prepare("SELECT cr.type, COUNT(f.id) AS cnt, COALESCE(SUM(f.amount),0) AS total
    FROM finance f
    LEFT JOIN schedule sc ON sc.id = (SELECT MIN(id) FROM schedule WHERE student_id=f.student_id)
    LEFT JOIN course cr ON sc.course_id = cr.id
    WHERE f.type='缴费' AND f.created_at BETWEEN ? AND ?
    GROUP BY cr.type ORDER BY total DESC");
$stmt->execute([$monthStart, $monthEnd]);
$byType = $stmt->fetchAll();

// 欠费标记：剩余课时<=0 或 上课消耗>缴费课时
$arrears = $pdo->query("SELECT id, name, phone, remain_lesson FROM student WHERE remain_lesson < 0 AND status=1")->fetchAll();
?>
<div class="card">
    <h2>财务管理</h2>
<?= msg_html('admin.finance') ?>
    <div class="btnbar">
        <a href="<?= site_url('admin/finance.php?act=pay') ?>" class="btn">缴费录入</a>
        <a href="<?= site_url('admin/finance.php?act=refund') ?>" class="btn red">退费录入</a>
        <a href="<?= site_url('admin/refund.php') ?>" class="btn gray">退费申请（审批流）</a>
        <a href="<?= site_url('admin/export.php?type=finance&month=' . $monthGet) ?>" class="btn gray">导出本月 CSV</a>
    </div>
    <form method="get" style="margin-bottom:8px;">
        <input type="month" name="month" value="<?= xclean($monthGet) ?>" style="width:auto;display:inline-block">
        <select name="type" style="width:auto;display:inline-block">
            <option value="">全部类型</option>
            <option value="缴费" <?= $typeFilter==='缴费'?'selected':'' ?>>仅缴费</option>
            <option value="退费" <?= $typeFilter==='退费'?'selected':'' ?>>仅退费</option>
        </select>
        <button type="submit" class="small">查询</button>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('admin/finance.php?month=' . $prevMonth . ($typeFilter!==''?'&type='.$typeFilter:'')) ?>">‹ 上月</a>
        <a class="btn gray small" href="<?= site_url('admin/finance.php?month=' . $nextMonth . ($typeFilter!==''?'&type='.$typeFilter:'')) ?>">下月 ›</a>
        <?php if ($typeFilter !== '' || $monthGet !== date('Y-m')): ?>
            <a class="btn gray small" href="<?= site_url('admin/finance.php') ?>">回到本月</a>
        <?php endif; ?>
    </form>
</div>

<div class="stat-row">
    <div class="stat-cell" style="width:33%">
        <a class="stat-box green" href="<?= site_url('admin/finance.php?month=' . $monthGet . '&type=缴费') ?>">
            <div class="num">¥<?= number_format($monthPay, 2) ?></div><div class="lbl">本月缴费</div>
        </a>
    </div>
    <div class="stat-cell" style="width:33%">
        <a class="stat-box red" href="<?= site_url('admin/finance.php?month=' . $monthGet . '&type=退费') ?>">
            <div class="num">¥<?= number_format($monthRef, 2) ?></div><div class="lbl">本月退费</div>
        </a>
    </div>
    <div class="stat-cell" style="width:33%">
        <a class="stat-box blue" href="<?= site_url('admin/finance.php?month=' . $monthGet) ?>">
            <div class="num">¥<?= number_format($monthPay - $monthRef, 2) ?></div><div class="lbl">净收入</div>
        </a>
    </div>
</div>

<div class="card">
    <h2>按课程类型统计</h2>
    <table class="grid">
        <tr><th>课程类型</th><th>缴费笔数</th><th>总金额</th></tr>
        <?php if (!$byType): ?>
            <tr><td colspan="3" style="color:#999;text-align:center">暂无</td></tr>
        <?php else: foreach ($byType as $r): ?>
            <tr><td><?= xclean($r['type'] ?: '未关联课程') ?></td><td><?= (int)$r['cnt'] ?></td><td class="hl-green">¥<?= number_format($r['total'], 2) ?></td></tr>
        <?php endforeach; endif; ?>
    </table>
</div>

<?php if ($arrears): ?>
<div class="card">
    <h2>欠费预警</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>学员</th><th>手机号</th><th>欠课时</th><th>操作</th></tr>
        <?php foreach ($arrears as $a): ?>
            <tr class="hl-yellow">
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . $a['id']) ?>"><?= xclean($a['name']) ?></a></td>
                <td><?= xclean($a['phone']) ?></td>
                <td class="hl-red"><?= (int)$a['remain_lesson'] ?></td>
                <td><a href="<?= site_url('admin/finance.php?act=pay&student_id=' . $a['id']) ?>" title="直接为该学员录入缴费" class="btn small">立即缴费</a></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
</div>
<?php endif; ?>

<div class="card">
    <h2>财务记录明细<?= $typeFilter !== '' ? '（仅' . xclean($typeFilter) . '）' : '' ?><?php if ($typeFilter !== ''): ?> <a class="more" href="<?= site_url('admin/finance.php?month=' . $monthGet) ?>">查看全部类型 ›</a><?php endif; ?></h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>时间</th><th>学员</th><th>类型</th><th>方式</th><th>金额</th><th>课时</th><th>关联合同</th><th>操作人</th><th>备注</th><th>凭证</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="11" style="color:#999;text-align:center">本月无记录</td></tr>
        <?php else: foreach ($list as $r): ?>
            <tr>
                <td><?= (int)$r['id'] ?></td>
                <td><?= xclean($r['created_at']) ?></td>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . $r['student_id']) ?>"><?= xclean($r['stu_name']) ?></a></td>
                <td><span class="badge <?= $r['type']=='缴费'?'green':'red' ?>"><?= xclean($r['type']) ?></span></td>
                <td><?= xclean($r['pay_type']) ?></td>
                <td class="<?= $r['type']=='缴费'?'hl-green':'hl-red' ?>">¥<?= number_format($r['amount'], 2) ?></td>
                <td><?= (int)($r['lessons'] ?? 0) ?></td>
                <td><?php if (!empty($r['ct_no'])): ?><a href="<?= site_url('admin/contract_view.php?id=' . (int)$r['contract_id']) ?>"><?= xclean($r['ct_no']) ?></a><?php else: ?><span style="color:#999">散单</span><?php endif; ?></td>
                <td><?= xclean($r['created_by']) ?></td>
                <td><?= xclean($r['remark']) ?></td>
                <td><a class="btn small gray" href="<?= site_url('admin/print.php?type=receipt&id=' . (int)$r['id']) ?>" target="_blank">打印凭证</a></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <?= pager_html($finTotal, $finPer, $finPage) ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
