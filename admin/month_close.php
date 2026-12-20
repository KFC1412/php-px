<?php
// 月结锁定（v14）：把某个月的账「封账」
// 语义：锁定后，该月的 finance / lesson_log / expense 不再允许新增（财务录入、课时调整、退费审批、支出登记都会被拦）。
// 反结账仅超级管理员可用，且会写入操作日志（谁、何时、为什么）。
$pageTitle = '月结锁定';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/month_close.php';
$pdo = db();
$admin = current_admin();
$isSuper = (($admin['role'] ?? '') === 'super');

$all = mc_all($pdo);                       // 已锁定的月份
$curYm = date('Y-m');

// 近 12 个月的月度汇总（收入/退费/支出/课酬/课时消耗），已锁定的显示锁标
$months = [];
for ($i = 0; $i < 12; $i++) {
    $ym = date('Y-m', strtotime($curYm . '-01 -' . $i . ' month'));
    $months[] = $ym;
}
?>
<div class="card">
    <h2>月结锁定</h2>
    <?= msg_html('admin.month_close') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/finance.php') ?>">财务管理</a>
        <a href="<?= site_url('admin/expense.php') ?>">支出登记</a>
        <a href="<?= site_url('admin/report.php') ?>">经营报表</a>
        <a href="<?= site_url('admin/coach_settle.php') ?>">课酬结算</a>
    </div>
    <div class="msg info">
        <b>规则</b>：某月结账锁定后，该月的<b>财务缴费/退费、课时调整、支出登记、退费申请审批</b>都会被拦截；
        需更正时先「反结账」（仅超级管理员），更正完再重新结账。未结账的月份照常记账。
    </div>
</div>

<div class="card">
    <h2>近 12 个月结账状态</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>月份</th><th>财务收入</th><th>退费</th><th>支出</th><th>课酬</th><th>课时消耗</th><th>结账状态</th><th>操作</th></tr>
        <?php foreach ($months as $ym):
            $snap = mc_snapshot($pdo, $ym);
            $lock = $all[$ym] ?? null;
            $hasFlow = $snap['pay'] > 0 || $snap['refund'] > 0 || $snap['expense'] > 0 || $snap['used'] > 0 || $snap['settle'] > 0;
        ?>
        <tr>
            <td class="nowrap"><b><?= xclean($ym) ?></b></td>
            <td>¥<?= number_format($snap['pay'], 2) ?></td>
            <td>¥<?= number_format($snap['refund'], 2) ?></td>
            <td>¥<?= number_format($snap['expense'], 2) ?></td>
            <td>¥<?= number_format($snap['settle'], 2) ?></td>
            <td><?= (int)$snap['used'] ?> 节</td>
            <td>
                <?php if ($lock): ?>
                    <span class="badge green">已结账</span>
                    <div style="font-size:12px;color:#888"><?= xclean((string)$lock['closed_by']) ?> · <?= xclean(mb_substr((string)$lock['closed_at'], 0, 16)) ?></div>
                <?php else: ?>
                    <span class="badge gray">未结账</span>
                <?php endif; ?>
            </td>
            <td class="nowrap">
                <?php if (!$lock && $hasFlow && $ym !== $curYm): ?>
                    <form method="post" action="<?= site_url('admin/month_close_do.php') ?>" style="display:inline" onsubmit="return confirm('锁定 <?= xclean($ym) ?> 后，该月财务/课时/支出流水都不能再改。确定结账？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="close">
                        <input type="hidden" name="ym" value="<?= xclean($ym) ?>">
                        <button type="submit" class="small">结账锁定</button>
                    </form>
                <?php elseif ($lock && $isSuper): ?>
                    <form method="post" action="<?= site_url('admin/month_close_do.php') ?>" style="display:inline" onsubmit="return confirm('反结账后该月可再次写入，操作会记入日志。确定？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="unlock">
                        <input type="hidden" name="ym" value="<?= xclean($ym) ?>">
                        <input type="text" name="remark" maxlength="100" placeholder="反结账原因" style="width:120px;display:inline-block">
                        <button type="submit" class="small red">反结账</button>
                    </form>
                <?php elseif ($lock): ?>
                    <span style="color:#999;font-size:12px">反结账需超管</span>
                <?php elseif ($ym === $curYm): ?>
                    <span style="color:#999;font-size:12px">当月不可结账</span>
                <?php else: ?>
                    <span style="color:#999;font-size:12px">无流水</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <div class="stat-foot">金额均为实时汇总，不缓存。结账时会把当时的汇总写入快照（month_close.snapshot_json），事后可核对。</div>
</div>

<?php if ($all): ?>
<div class="card">
    <h2>结账快照（已锁定月份）</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>月份</th><th>结账人</th><th>结账时间</th><th>快照（收入 / 退费 / 支出 / 课酬 / 课时）</th><th>备注</th></tr>
        <?php foreach ($all as $ym => $r):
            $sn = json_decode((string)$r['snapshot_json'], true) ?: [];
        ?>
        <tr>
            <td><b><?= xclean((string)$ym) ?></b></td>
            <td><?= xclean((string)$r['closed_by']) ?></td>
            <td class="nowrap"><?= xclean((string)$r['closed_at']) ?></td>
            <td style="font-size:12px">
                ¥<?= number_format((float)($sn['pay'] ?? 0), 2) ?> /
                ¥<?= number_format((float)($sn['refund'] ?? 0), 2) ?> /
                ¥<?= number_format((float)($sn['expense'] ?? 0), 2) ?> /
                ¥<?= number_format((float)($sn['settle'] ?? 0), 2) ?> /
                <?= (int)($sn['used'] ?? 0) ?> 节
            </td>
            <td><?= xclean((string)$r['remark']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>