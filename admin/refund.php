<?php
// 退费申请与审批（列表 + 新建申请 + 通过/驳回）
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/refund.php';
$pdo = db();

$statusFilter = $_GET['status'] ?? '';
$stuFilter = (int)($_GET['student_id'] ?? 0);
$openForm  = ($_GET['act'] ?? '') === 'new' || $stuFilter > 0;

$statusMap = [0 => '待审', 1 => '已退款', 2 => '已驳回', 3 => '已撤销'];

// 大额退费双人复核（v13）：阈值与可选复核人
$thr = refund_threshold();
$adminList = $pdo->query("SELECT username, realname FROM users WHERE status=1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

$sql = "SELECT ra.*, st.name AS stu_name, st.phone AS stu_phone, c.no AS ct_no, c.total_lesson
        FROM refund_apply ra
        LEFT JOIN student st ON ra.student_id = st.id
        LEFT JOIN contract c ON ra.contract_id = c.id";
$cond = []; $prm = [];
if (in_array($statusFilter, ['0','1','2','3'], true)) { $cond[] = "ra.status=?"; $prm[] = (int)$statusFilter; }
if ($stuFilter > 0) { $cond[] = "ra.student_id=?"; $prm[] = $stuFilter; }
if ($cond) $sql .= " WHERE " . implode(' AND ', $cond);
$sql .= " ORDER BY CASE WHEN ra.status=0 THEN 0 ELSE 1 END, ra.id DESC";
$st = $pdo->prepare($sql);
$st->execute($prm);
$list = $st->fetchAll();

// 统计（待审金额一眼可见）
$pendingCnt = 0; $pendingAmt = 0.0;
foreach ($list as $r) { if ((int)$r['status'] === 0) { $pendingCnt++; $pendingAmt += (float)$r['amount']; } }

// 申请表单用：学员 + 各自可退合同
$students = $pdo->query("SELECT id,name,phone,remain_lesson FROM student WHERE status=1 ORDER BY name ASC")->fetchAll();
$contracts = $pdo->query("SELECT id,student_id,no,amount,total_lesson,status FROM contract WHERE status IN (1,2) ORDER BY id DESC")->fetchAll();
$ctByStu = [];
foreach ($contracts as $c) { $ctByStu[(int)$c['student_id']][] = $c; }
?>
<div class="card">
    <h2>退费申请<?= $stuFilter > 0 ? ' · ' . xclean((string)($students[0]['name'] ?? '')) : '' ?></h2>
    <?= msg_html('admin.refund') ?>

    <div class="msg info">
        流程：<b>提交申请</b>（写明金额、课时、原因）→ <b>审批</b>（通过才真正退款并扣课时）→ 学员收到站内与邮件通知。<br>
        口径：通过时校验「学员剩余课时 ≥ 申请课时」「不超过该合同剩余可退课时」「金额不超过该合同已收净额」，
        任一不满足则不能通过 —— 与财务页直接退费的校验是同一套。
    </div>

    <div class="stat-row">
        <div class="stat-cell" style="width:50%">
            <div class="stat-box orange"><div class="num"><?= $pendingCnt ?></div><div class="lbl">待审申请</div></div>
            <div class="stat-foot">合计 ¥<?= number_format($pendingAmt, 2) ?></div>
        </div>
        <div class="stat-cell" style="width:50%">
            <a class="stat-box" href="<?= site_url('admin/finance.php') ?>"><div class="num"><?= count($list) ?></div><div class="lbl">本页记录</div></a>
            <div class="stat-foot">财务流水请在「财务管理」查看</div>
        </div>
    </div>

    <div class="btnbar">
        <button type="button" onclick="toggleNew()">新建退费申请</button>
        <a class="btn gray small" href="<?= site_url('admin/refund.php?status=0') ?>">只看待审</a>
        <a class="btn gray small" href="<?= site_url('admin/refund.php') ?>">全部</a>
        <a class="btn gray small" href="<?= site_url('admin/export.php?type=refund') ?>">导出 CSV</a>
    </div>

    <details style="margin-bottom:12px;font-size:13px">
        <summary style="cursor:pointer;color:#555">
            大额退费双人复核：<?= $thr > 0 ? '已开启，≥ ¥' . number_format($thr, 2) . ' 需第二位管理员确认' : '未开启（当前任何金额都可单人审批）' ?>
        </summary>
        <form action="<?= site_url('admin/refund_do.php') ?>" method="post" style="margin-top:8px;background:#fafafa;border:1px solid #eee;padding:10px">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="threshold">
            <label>复核阈值（元）：</label>
            <input type="number" name="threshold" step="0.01" min="0" max="1000000" value="<?= $thr ?>" style="width:140px">
            <span style="color:#999;font-size:12px">0 = 关闭双人复核。开启后，达到该金额的退费必须选一位<b>不同</b>的管理员复核才能通过。</span>
            <button class="small" type="submit">保存</button>
        </form>
    </details>

    <!-- 新建申请 -->
    <div id="newBox" style="display:<?= $openForm ? 'block' : 'none' ?>;border:1px solid #ddd;padding:10px;margin-bottom:12px;background:#fafafa">
        <form action="<?= site_url('admin/refund_do.php') ?>" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="apply">
            <div class="form-row">
                <label>学员</label>
                <div class="ctrl"><select name="student_id" id="rf_stu" required onchange="fillContracts()">
                    <option value="">请选择学员</option>
                    <?php foreach ($students as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= $stuFilter === (int)$s['id'] ? 'selected' : '' ?>>
                            <?= xclean($s['name']) ?>（<?= xclean($s['phone']) ?>，剩余 <?= (int)$s['remain_lesson'] ?> 课时）
                        </option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>关联合同</label>
                <div class="ctrl"><select name="contract_id" id="rf_ct">
                    <option value="0">不关联合同（散单退费）</option>
                </select>
                <span style="color:#999;font-size:12px">挂合同才能校验「本合同已收净额」与「剩余可退课时」，建议优先选择</span></div>
            </div>
            <div class="form-row">
                <label>退费金额</label>
                <div class="ctrl"><input type="number" name="amount" step="0.01" min="0.01" required placeholder="0.00" style="width:160px"> 元</div>
            </div>
            <div class="form-row">
                <label>扣减课时</label>
                <div class="ctrl"><input type="number" name="lessons" min="0" value="0" style="width:120px"> 课时
                <span style="color:#999;font-size:12px">只退钱不退课时就填 0；填了会同时写一条「退费返还」负向流水</span></div>
            </div>
            <div class="form-row">
                <label>退款方式</label>
                <div class="ctrl"><select name="pay_type">
                    <?php foreach (['微信','支付宝','现金','银行转账'] as $pm): ?><option><?= $pm ?></option><?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>原因标签</label>
                <div class="ctrl"><select name="cause">
                    <?php foreach (refund_causes() as $cz): ?><option><?= $cz ?></option><?php endforeach; ?>
                </select>
                <span style="color:#999;font-size:12px">用于「经营报表 → 退费原因分布」归因，选一个最贴近的</span></div>
            </div>
            <div class="form-row">
                <label>退费原因</label>
                <div class="ctrl"><textarea name="reason" maxlength="200" required placeholder="如：学员转学 / 受伤停训 / 课程调整，家长要求退剩余课时"></textarea></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">提交申请</button>
                <button type="button" class="gray" onclick="toggleNew()">取消</button></div>
            </div>
        </form>
    </div>

    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>申请时间</th><th>学员</th><th>金额 / 课时</th><th>合同</th><th>原因</th><th>状态</th><th>审批人/意见</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="9" style="color:#999;text-align:center">暂无退费申请</td></tr>
        <?php else: foreach ($list as $r):
            $sMeta = refund_status_meta((int)$r['status']);
        ?>
            <tr>
                <td><?= (int)$r['id'] ?></td>
                <td><?= xclean($r['apply_at']) ?></td>
                <td><a href="<?= site_url('admin/student.php?act=view&id=' . (int)$r['student_id']) ?>"><?= xclean((string)$r['stu_name']) ?></a>
                    <br><span style="color:#999;font-size:12px"><?= xclean((string)$r['stu_phone']) ?></span></td>
                <td class="hl-red">¥<?= number_format((float)$r['amount'], 2) ?><br><span style="font-size:12px;color:#666">-<?= (int)$r['lessons'] ?> 课时</span></td>
                <td><?= $r['ct_no'] ? '<a href="' . site_url('admin/contract_view.php?id=' . (int)$r['contract_id']) . '">' . xclean((string)$r['ct_no']) . '</a>' : '<span style="color:#999">散单</span>' ?></td>
                <td style="max-width:220px">
                    <?php if ((string)$r['cause'] !== ''): ?><span class="badge gray"><?= xclean((string)$r['cause']) ?></span><br><?php endif; ?>
                    <?= xclean((string)$r['reason']) ?>
                </td>
                <td><span class="badge <?= $sMeta[1] ?>"><?= xclean($sMeta[0]) ?></span>
                    <?php if ((int)$r['status'] === 1 && (int)$r['finance_id'] > 0): ?>
                        <br><span style="font-size:12px;color:#666">财务 #<?= (int)$r['finance_id'] ?></span>
                    <?php endif; ?></td>
                <td><?= $r['audit_by'] !== '' ? xclean((string)$r['audit_by']) . '<br><span style="font-size:12px;color:#666">' . xclean((string)$r['audit_at']) . '</span>' : '—' ?>
                    <?php if ((string)$r['audit_note'] !== ''): ?><br><span style="font-size:12px;color:#c62828"><?= xclean((string)$r['audit_note']) ?></span><?php endif; ?></td>
                <td class="nowrap">
                    <?php if ((int)$r['status'] === 0): ?>
                        <form action="<?= site_url('admin/refund_do.php') ?>" method="post" style="display:inline" onsubmit="return confirm('确认通过并立即退款？通过后会写入财务退费记录并扣减课时。')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="approve">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <?php if ($thr > 0 && (float)$r['amount'] + 0.0001 >= $thr): ?>
                                <div style="color:#c62828;font-size:12px;margin-bottom:3px">大额退费需第二人复核</div>
                                <select name="second_by" required style="width:120px;display:inline-block">
                                    <option value="">选择复核人</option>
                                    <?php foreach ($adminList as $a2): ?>
                                        <?php if ((string)$a2['username'] === (string)$admin['username']) continue; ?>
                                        <option value="<?= xclean((string)$a2['username']) ?>"><?= xclean($a2['realname'] !== '' ? $a2['realname'] : $a2['username']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                            <input type="text" name="note" placeholder="审批意见（可空）" style="width:120px;display:inline-block">
                            <button type="submit" class="small">通过</button>
                        </form>
                        <form action="<?= site_url('admin/refund_do.php') ?>" method="post" style="display:inline" onsubmit="return confirm('确认驳回该申请？')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="reject">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="text" name="note" placeholder="驳回意见" style="width:120px;display:inline-block">
                            <button type="submit" class="small red">驳回</button>
                        </form>
                    <?php else: ?>
                        <span style="color:#999">已处理</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<script>
var CT = <?= json_encode(array_map(function ($arr) {
    return array_map(function ($c) {
        return ['id' => (int)$c['id'], 'no' => $c['no'], 'total' => (int)$c['total_lesson'], 'amount' => (float)$c['amount']];
    }, $arr);
}, $ctByStu), JSON_UNESCAPED_UNICODE) ?>;

function toggleNew() {
    var b = document.getElementById('newBox');
    b.style.display = (b.style.display === 'none' ? 'block' : 'none');
}

// 选学员后只列他自己的合同，避免把 A 的钱退到 B 的合同上
function fillContracts() {
    var sid = document.getElementById('rf_stu').value;
    var sel = document.getElementById('rf_ct');
    sel.innerHTML = '';
    var o0 = document.createElement('option');
    o0.value = '0'; o0.text = '不关联合同（散单退费）';
    sel.appendChild(o0);
    (CT[sid] || []).forEach(function (c) {
        var o = document.createElement('option');
        o.value = c.id;
        o.text = c.no + '（' + c.total + ' 课时 / ¥' + c.amount.toFixed(2) + '）';
        sel.appendChild(o);
    });
}
</script>
<?php require __DIR__ . '/footer.php'; ?>