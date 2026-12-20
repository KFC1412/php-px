<?php
// 支出登记（v14）：机构非课酬类开销（房租、水电、器材、宣传…）
// 与「课酬结算」分开记：月度损益 = 财务收入 − 退费 − 课酬 − 其他支出，全部现算，不落冗余汇总。
// 已月结锁定的月份只读：表单会自动禁用并提示先反结账。
$pageTitle = '支出登记';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/month_close.php';
$pdo = db();
$admin = current_admin();

$month = (string)($_GET['month'] ?? '');
if (!preg_match('/^\d{4}-\d{2}$/', $month)) { $month = date('Y-m'); }
$locked = mc_is_locked($pdo, $month);
$MSG_SITE = 'admin.expense';

$CATS = ['房租', '水电', '器材', '宣传', '工资', '保险', '其他'];
$PAYS = ['银行转账', '现金', '微信', '支付宝'];

// 本月支出明细
$st = $pdo->prepare("SELECT * FROM expense WHERE expense_date LIKE ? ORDER BY expense_date DESC, id DESC");
$st->execute([$month . '%']);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
$total = 0.0;
$byCat = [];
foreach ($rows as $r) {
    $total += (float)$r['amount'];
    $c = (string)$r['category'];
    $byCat[$c] = ($byCat[$c] ?? 0.0) + (float)$r['amount'];
}
arsort($byCat);

// 最近 6 个月的支出合计（看趋势，不画图，纯表格，省得引库）
$st = $pdo->query("SELECT substr(expense_date,1,7) ym, COALESCE(SUM(amount),0) amt FROM expense GROUP BY ym ORDER BY ym DESC LIMIT 6");
$trend = $st->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="card">
    <h2>支出登记 · <?= xclean($month) ?></h2>
    <?= msg_html($MSG_SITE) ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/finance.php?month=' . $month) ?>">财务管理</a>
        <a href="<?= site_url('admin/month_close.php') ?>">月结锁定</a>
        <a href="<?= site_url('admin/report.php?to=' . $month) ?>">经营报表（月度损益）</a>
    </div>
    <form method="get" class="btnbar" style="margin-top:0">
        月份 <input type="month" name="month" value="<?= xclean($month) ?>" style="width:auto;display:inline-block">
        <button type="submit" class="small">查看</button>
        <?php if ($locked): ?>
            <span class="badge orange" style="margin-left:8px">该月已月结锁定，下面只读</span>
        <?php endif; ?>
    </form>

    <div class="stat-row" style="margin-top:8px">
        <div class="stat-cell" style="width:50%">
            <div class="stat-box <?= $total > 0 ? 'orange' : '' ?>">
                <div class="num">¥<?= number_format($total, 2) ?></div>
                <div class="lbl"><?= xclean($month) ?> 支出合计（<?= count($rows) ?> 笔）</div>
            </div>
        </div>
        <div class="stat-cell" style="width:50%">
            <div class="stat-box">
                <div class="num"><?= count($byCat) ?> 类</div>
                <div class="lbl"><?= $byCat ? xclean(implode(' / ', array_slice(array_keys($byCat), 0, 4))) : '本月暂无支出' ?></div>
            </div>
        </div>
    </div>
</div>

<?php if (!$locked): ?>
<div class="card">
    <h2>登记一笔支出</h2>
    <form method="post" action="<?= site_url('admin/expense_do.php') ?>" onsubmit="return checkExpense()">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="add">
        <div class="form-row">
            <label>分类</label>
            <div class="ctrl"><select name="category">
                <?php foreach ($CATS as $c): ?><option value="<?= xclean($c) ?>"><?= xclean($c) ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row">
            <label>金额（元）</label>
            <div class="ctrl"><input type="number" name="amount" id="ex_amount" step="0.01" min="0.01" max="9999999" required placeholder="如 3500.00"></div>
        </div>
        <div class="form-row">
            <label>发生日期</label>
            <div class="ctrl"><input type="date" name="expense_date" id="ex_date" value="<?= xclean(date('Y-m-d')) ?>" max="<?= xclean(date('Y-m-d')) ?>" required></div>
        </div>
        <div class="form-row">
            <label>支付方式</label>
            <div class="ctrl"><select name="pay_type">
                <?php foreach ($PAYS as $p): ?><option value="<?= xclean($p) ?>"><?= xclean($p) ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row">
            <label>备注</label>
            <div class="ctrl"><input type="text" name="remark" maxlength="200" placeholder="如：12月场馆电费 / 购买训练用球 20 筒"></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">保存支出</button></div>
        </div>
    </form>
    <div style="color:#999;font-size:12px">说明：发生日期落在「已月结锁定」的月份会被拒绝，请改到下个月或先反结账。</div>
</div>
<?php endif; ?>

<div class="card">
    <h2><?= xclean($month) ?> 支出明细</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>发生日期</th><th>分类</th><th>金额（元）</th><th>支付方式</th><th>备注</th><th>登记人</th><th>操作</th></tr>
        <?php if (!$rows): ?>
            <tr><td colspan="7" style="color:#999;text-align:center"><?= xclean($month) ?> 暂无支出记录</td></tr>
        <?php else: foreach ($rows as $r): ?>
            <tr>
                <td class="nowrap"><?= xclean((string)$r['expense_date']) ?></td>
                <td><span class="badge"><?= xclean((string)$r['category']) ?></span></td>
                <td class="hl-red">¥<?= number_format((float)$r['amount'], 2) ?></td>
                <td><?= xclean((string)$r['pay_type']) ?></td>
                <td style="font-size:13px;color:#555"><?= xclean((string)$r['remark']) ?></td>
                <td style="font-size:12px;color:#888"><?= xclean((string)$r['created_by']) ?></td>
                <td>
                    <?php if ($locked): ?>
                        <span style="color:#999;font-size:12px">已锁定</span>
                    <?php else: ?>
                        <form method="post" action="<?= site_url('admin/expense_do.php') ?>" style="display:inline" onsubmit="return confirm('确定删除这笔支出？')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="del">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button type="submit" class="small red">删除</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>近 6 个月支出合计</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>月份</th><th>支出合计（元）</th><th></th></tr>
        <?php if (!$trend): ?>
            <tr><td colspan="3" style="color:#999;text-align:center">暂无支出记录</td></tr>
        <?php else: foreach ($trend as $t): ?>
            <tr>
                <td><?= xclean((string)$t['ym']) ?></td>
                <td>¥<?= number_format((float)$t['amt'], 2) ?></td>
                <td><a href="<?= site_url('admin/expense.php?month=' . $t['ym']) ?>">查看</a></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<script>
function checkExpense() {
    var a = parseFloat(document.getElementById('ex_amount').value);
    if (!(a > 0)) { alert('金额必须大于 0'); return false; }
    var d = document.getElementById('ex_date').value;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) { alert('请选择发生日期'); return false; }
    return true;
}
</script>
<?php require __DIR__ . '/footer.php'; ?>