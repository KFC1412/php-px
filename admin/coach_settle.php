<?php
// 管理员教练课酬结算 - 按月份统计已完成课时，按教练单价计算应发课酬
// 注意：CSV 导出必须在 require header.php 之前完成（header.php 会立即输出 HTML，之后无法再发响应头）
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();

$monthGet = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $monthGet)) { $monthGet = date('Y-m'); }
$monthStart = $monthGet . '-01 00:00:00';
$monthEnd   = date('Y-m-t 23:59:59', strtotime($monthGet . '-01'));

// 结算计算逻辑放在公共库，页面 / 处理端 / 导出三处共用同一套口径
require_once __DIR__ . '/coach_settle_lib.php';

$rows = cst_build($pdo, $monthGet);

// ---------- CSV 导出 ----------
if (($_GET['act'] ?? '') === 'export') {
    $filename = 'coach_settle_' . $monthGet . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // BOM：让 Excel 正确识别 UTF-8 中文
    fputcsv($out, ['教练', '手机号', '结算月份', '已完成课时', '课时费单价', '应发金额', '结算状态', '发放说明', '生成时间']);
    $statusText = [0 => '待发放', 1 => '已发放'];
    foreach ($rows as $r) {
        $settle = $r['row'];
        // 单元格以 = + - @ 开头时前面补单引号，防 Excel 公式注入
        $safe = function ($v) {
            $v = (string)$v;
            return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v;
        };
        fputcsv($out, [
            $safe($r['name']),
            $safe($r['phone']),
            $monthGet,
            $r['lesson_cnt'],
            number_format($r['rate'], 2, '.', ''),
            number_format($settle ? (float)$settle['amount'] : $r['amount'], 2, '.', ''),
            $settle ? $statusText[(int)$settle['status']] ?? '未知' : '未生成',
            $safe($settle['pay_note'] ?? ''),
            $settle['created_at'] ?? '',
        ]);
    }
    fclose($out);
    log_operation('课酬结算导出', '导出 ' . $monthGet . ' 课酬结算 CSV，共 ' . count($rows) . ' 位教练');
    exit;
}

require_once __DIR__ . '/header.php';


$prevMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonth = date('Y-m', strtotime($monthStart . ' +1 month'));

// 汇总
$sumLesson = 0; $sumGen = 0.0; $sumPaid = 0.0; $sumWait = 0.0; $genCnt = 0; $noRate = 0;
foreach ($rows as $r) {
    $sumLesson += $r['lesson_cnt'];
    if ($r['rate'] <= 0) $noRate++;
    if ($r['row']) {
        $genCnt++;
        $amt = (float)$r['row']['amount'];
        $sumGen += $amt;
        if ((int)$r['row']['status'] === 1) $sumPaid += $amt; else $sumWait += $amt;
    }
}
$statusText = [0 => '待发放', 1 => '已发放'];
$statusCls  = [0 => 'orange', 1 => 'green'];
?>
<div class="rel">
    <b>相关页面：</b>
    <a href="<?= site_url('admin/report.php?to=' . $monthGet . '&months=1') ?>">经营报表</a>
    <a href="<?= site_url('admin/schedule.php?month=' . $monthGet . '&status=1') ?>">本月已完成排课</a>
    <a href="<?= site_url('admin/coach.php') ?>">教练管理</a>
    <a href="<?= site_url('admin/finance.php?month=' . $monthGet) ?>">财务管理</a>
</div>

<div class="card">
    <h2>教练课酬结算</h2>
<?= msg_html('admin.coach_settle') ?>
    <form method="get">
        <input type="month" name="month" value="<?= xclean($monthGet) ?>" style="width:auto;display:inline-block">
        <button type="submit" class="small">查询</button>
        <a class="btn gray small" style="margin-left:6px" href="<?= site_url('admin/coach_settle.php?month=' . $prevMonth) ?>">‹ 上月</a>
        <a class="btn gray small" href="<?= site_url('admin/coach_settle.php?month=' . $nextMonth) ?>">下月 ›</a>
        <?php if ($monthGet !== date('Y-m')): ?>
            <a class="btn gray small" href="<?= site_url('admin/coach_settle.php') ?>">回到本月</a>
        <?php endif; ?>
        <a class="btn gray small" href="<?= site_url('admin/coach_settle.php?month=' . $monthGet . '&act=export') ?>">导出 CSV</a>
    </form>
    <form method="post" action="<?= site_url('admin/coach_settle_do.php') ?>" style="margin-top:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="month" value="<?= xclean($monthGet) ?>">
        <input type="hidden" name="back" value="<?= xclean($monthGet) ?>">
        <button name="act" value="gen_all" class="small" onclick="return confirm('按当前单价为全部教练生成本月结算单？\n已发放的记录会自动跳过，未发放的将被覆盖为新金额。')">一键生成本月全部结算单</button>
    </form>
    <div style="color:#888;font-size:12px;margin-top:8px">
        计费口径：应发金额 = 当月状态为「已完成」的排课数 × 该教练的课时费单价。一条排课含多位教练时，每位参与教练各计 1 课时。
        结算单会记录生成时的单价快照，之后调整单价不会影响已生成的记录。
    </div>
</div>

<div class="stat-row">
    <div class="stat-cell" style="width:25%">
        <a class="stat-box" href="<?= site_url('admin/schedule.php?month=' . $monthGet . '&status=1') ?>">
            <div class="num"><?= $sumLesson ?></div><div class="lbl">本月已完成课时</div>
        </a>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box orange" href="<?= site_url('admin/coach_settle.php?month=' . $monthGet) ?>">
            <div class="num">¥<?= number_format($sumGen, 2) ?></div><div class="lbl">已生成应发合计</div>
        </a>
        <div class="stat-foot">共 <?= $genCnt ?> 份结算单</div>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box green" href="<?= site_url('admin/coach_settle.php?month=' . $monthGet) ?>">
            <div class="num">¥<?= number_format($sumPaid, 2) ?></div><div class="lbl">已发放</div>
        </a>
    </div>
    <div class="stat-cell" style="width:25%">
        <a class="stat-box red" href="<?= site_url('admin/coach_settle.php?month=' . $monthGet) ?>">
            <div class="num">¥<?= number_format($sumWait, 2) ?></div><div class="lbl">待发放</div>
        </a>
    </div>
</div>

<?php if ($noRate > 0): ?>
    <div class="msg warn">有 <b><?= $noRate ?></b> 位教练尚未设置课时费单价，其应发金额会按 0 计算。可在下表「单价」列直接填写并保存，或到<a href="<?= site_url('admin/coach.php') ?>">教练管理</a>里编辑。</div>
<?php endif; ?>

<div class="card">
    <h2>结算明细（<?= xclean($monthGet) ?>）</h2>
    <div class="table-wrap"><table class="grid">
        <tr>
            <th>教练</th><th>联系电话</th><th style="width:190px">单价（元/课时）</th>
            <th>已完成课时</th><th>应发金额</th><th>结算状态</th><th>生成时间 / 发放说明</th><th style="width:250px">操作</th>
        </tr>
        <?php if (!$rows): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">暂无教练</td></tr>
        <?php else: foreach ($rows as $r):
            $settle = $r['row'];
            $payCls = $r['rate'] <= 0 ? 'hl-red' : '';
            ?>
            <tr>
                <td><a href="<?= site_url('admin/schedule.php?coach_id=' . $r['coach_id'] . '&month=' . $monthGet) ?>" title="查看该教练本月排课"><?= xclean($r['name']) ?></a></td>
                <td><?= xclean($r['phone']) ?></td>
                <td>
                    <form method="post" action="<?= site_url('admin/coach_settle_do.php') ?>" style="display:flex;gap:4px">
                        <?= csrf_field() ?>
                        <input type="hidden" name="month" value="<?= xclean($monthGet) ?>">
                        <input type="hidden" name="coach_id" value="<?= $r['coach_id'] ?>">
                        <input type="hidden" name="back" value="<?= xclean($monthGet) ?>">
                        <input type="number" step="0.01" min="0" max="99999" name="hour_rate" value="<?= $r['rate'] > 0 ? number_format($r['rate'], 2, '.', '') : '' ?>" placeholder="未设置" style="width:100px">
                        <button name="act" value="rate" class="small gray">保存</button>
                    </form>
                </td>
                <td><?= $r['lesson_cnt'] ?></td>
                <td class="<?= $payCls ?>">¥<?= number_format($settle ? (float)$settle['amount'] : $r['amount'], 2) ?></td>
                <td>
                    <?php if ($settle): ?>
                        <span class="badge <?= $statusCls[(int)$settle['status']] ?? 'gray' ?>"><?= $statusText[(int)$settle['status']] ?? '未知' ?></span>
                    <?php else: ?>
                        <span class="badge gray">未生成</span>
                    <?php endif; ?>
                </td>
                <td style="font-size:12px;color:#666">
                    <?php if ($settle): ?>
                        <?= xclean($settle['created_at']) ?>
                        <?php if ($settle['pay_note'] !== ''): ?><br>说明：<?= xclean($settle['pay_note']) ?><?php endif; ?>
                    <?php else: ?>—<?php endif; ?>
                </td>
                <td>
                    <form method="post" action="<?= site_url('admin/coach_settle_do.php') ?>" style="display:flex;gap:4px;flex-wrap:wrap">
                        <?= csrf_field() ?>
                        <input type="hidden" name="month" value="<?= xclean($monthGet) ?>">
                        <input type="hidden" name="coach_id" value="<?= $r['coach_id'] ?>">
                        <input type="hidden" name="back" value="<?= xclean($monthGet) ?>">
                        <button name="act" value="gen" class="small"><?= $settle ? '重新生成' : '生成结算单' ?></button>
                        <?php if (!$settle || (int)$settle['status'] === 0): ?>
                            <input type="text" name="pay_note" maxlength="100" placeholder="发放说明(可选)" style="width:120px">
                            <button name="act" value="pay" class="small green">标记已发放</button>
                        <?php else: ?>
                            <button name="act" value="unpay" class="small gray">撤销发放</button>
                        <?php endif; ?>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
