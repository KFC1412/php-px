<?php
// 税务申报 - 增值税/附加税费/企业所得税测算与申报台账
// 政策参数全部来自 tax_setting 表，可在本页「税务设置」中维护
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/tax.php';
require_admin_login();

$pdo = db();

// ---------------- 打印视图：独立页面，不套后台框架 ----------------
if (($_GET['act'] ?? '') === 'print') {
    $row = tax_return_get($pdo, (int)($_GET['id'] ?? 0));
    if (!$row) {
        err_page(404, '申报记录不存在', '该申报台账可能已被删除，请返回列表刷新。');
    }
    $cfg = tax_config($pdo);
    // 输出可打印的申报测算表（A4 纵向），打印时隐藏按钮
    ?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>纳税申报测算表 - <?= xclean($row['period']) ?></title>
<style>
/* 打印页样式：白底黑字、细边框，尽量贴近申报表外观 */
body { font-family: "Microsoft YaHei", SimSun, sans-serif; color: #111; margin: 0; padding: 20px; font-size: 13px; }
.sheet { max-width: 780px; margin: 0 auto; }
h1 { text-align: center; font-size: 20px; margin: 0 0 4px; letter-spacing: 2px; }
.sub { text-align: center; color: #555; margin-bottom: 16px; }
table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
th, td { border: 1px solid #333; padding: 6px 8px; }
th { background: #f2f2f2; font-weight: normal; text-align: left; width: 38%; }
td.num { text-align: right; font-family: Consolas, monospace; }
.note { color: #444; font-size: 12px; line-height: 1.8; }
.sign { margin-top: 32px; display: table; width: 100%; }
.sign span { display: table-cell; width: 50%; }
.toolbar { text-align: center; margin-bottom: 16px; }
.toolbar button { padding: 6px 18px; cursor: pointer; }
@media print {
    /* 打印时去掉工具栏与页边距 */
    .toolbar { display: none; }
    body { padding: 0; }
    @page { margin: 16mm; }
}
</style>
</head>
<body>
<div class="toolbar"><button type="button" onclick="window.print()">打印 / 另存为 PDF</button></div>
<div class="sheet">
    <h1>纳税申报测算表</h1>
    <div class="sub"><?= xclean($row['period_type'] === 'quarter' ? '按季申报' : '按月申报') ?> · 所属期 <?= xclean($row['period']) ?></div>
    <table>
        <tr><th>单位名称</th><td><?= xclean($cfg['company_name'] ?: '（未填写）') ?></td></tr>
        <tr><th>纳税人识别号</th><td><?= xclean($cfg['taxpayer_no'] ?: '（未填写）') ?></td></tr>
        <tr><th>纳税人类型</th><td><?= $row['taxpayer_type'] === 'general' ? '增值税一般纳税人' : '增值税小规模纳税人' ?></td></tr>
        <tr><th>主管税务机关</th><td><?= xclean($cfg['declare_place'] ?: '（未填写）') ?></td></tr>
    </table>
    <table>
        <tr><th>当期缴费（含税）</th><td class="num"><?= number_format((float)$row['pay_total'], 2) ?></td></tr>
        <tr><th>当期退费（含税）</th><td class="num"><?= number_format((float)$row['refund_total'], 2) ?></td></tr>
        <tr><th>净销售额（含税）</th><td class="num"><?= number_format((float)$row['net_revenue'], 2) ?></td></tr>
        <tr><th>不含税销售额</th><td class="num"><?= number_format((float)$row['sales_ex_tax'], 2) ?></td></tr>
        <tr><th>适用征收率/税率</th><td class="num"><?= number_format((float)$row['vat_rate'], 2) ?>%</td></tr>
        <tr><th>增值税<?= (int)$row['vat_exempt'] === 1 ? '（本期免征）' : '' ?></th><td class="num"><?= number_format((float)$row['vat_payable'], 2) ?></td></tr>
        <tr><th>城市维护建设税</th><td class="num"><?= number_format((float)$row['city_tax'], 2) ?></td></tr>
        <tr><th>教育费附加</th><td class="num"><?= number_format((float)$row['edu_tax'], 2) ?></td></tr>
        <tr><th>地方教育附加</th><td class="num"><?= number_format((float)$row['local_edu_tax'], 2) ?></td></tr>
        <tr><th>附加税费合计<?= (int)$row['surtax_halve'] === 1 ? '（已减半）' : '' ?></th><td class="num"><?= number_format((float)$row['surtax_amount'], 2) ?></td></tr>
        <tr><th>企业所得税（季度预缴测算）</th><td class="num"><?= number_format((float)$row['cit_amount'], 2) ?></td></tr>
        <tr><th>本期税费合计</th><td class="num"><strong><?= number_format((float)$row['total_tax'], 2) ?></strong></td></tr>
        <tr><th>申报状态</th><td><?= xclean(tax_status_text((int)$row['status'])) ?><?= $row['declare_no'] !== '' ? '（' . xclean($row['declare_no']) . '）' : '' ?></td></tr>
        <tr><th>备注</th><td><?= xclean($row['remark']) ?></td></tr>
    </table>
    <div class="note">
        说明：本表为内部申报测算与台账留存，不替代税务机关法定申报表。税收政策会调整，最终应纳税额以电子税务局申报结果及主管税务机关认定为准。
    </div>
    <div class="sign">
        <span>制表人：<?= xclean($row['created_by']) ?></span>
        <span>制表日期：<?= xclean(substr((string)$row['updated_at'], 0, 10)) ?></span>
    </div>
</div>
</body>
</html><?php
    exit;
}

// ---------------- 正常页面：加载后台框架 ----------------
require_once __DIR__ . '/header.php';

// 提示文案：本页操作结果
$msgMap = [
    'setok'   => '税务设置已保存',
    'saveok'  => '申报测算已保存到台账',
    'stateok' => '申报状态已更新',
    'delok'   => '申报台账已删除',
    'err'     => '操作失败，请检查输入',
];
$msgKey = msg_code($_GET['msg'] ?? '');
$msgHtml = isset($msgMap[$msgKey]) ? msg_raw($msgMap[$msgKey], $msgKey === 'err' ? 'err' : 'ok') : '';

// 当前年度与季度（用于所属期下拉默认值）
$yearNow  = (int)date('Y');
$monthNow = date('Y-m');
$qNow     = (int)ceil((int)date('n') / 3);

// 解析所属期：月度 YYYY-MM，季度 YYYY-Qn
$periodType = (($_GET['period_type'] ?? 'month') === 'quarter') ? 'quarter' : 'month';
if ($periodType === 'month') {
    $periodMonth = (string)($_GET['period_month'] ?? $monthNow);
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodMonth)) { $periodMonth = $monthNow; }
    $period = $periodMonth;
} else {
    $periodYear = (int)($_GET['period_year'] ?? $yearNow);
    if ($periodYear < 2000 || $periodYear > 2100) { $periodYear = $yearNow; }
    $periodQuarter = (int)($_GET['period_quarter'] ?? $qNow);
    if ($periodQuarter < 1 || $periodQuarter > 4) { $periodQuarter = $qNow; }
    $period = $periodYear . '-Q' . $periodQuarter;
}

// 一般纳税人手工输入项（仅测算预览用，保存时服务端会重新取）
$inputTax = max(0, (float)($_GET['input_tax'] ?? 0));
$carryIn  = max(0, (float)($_GET['carry_in'] ?? 0));

// 读取税务参数并执行测算
$cfg  = tax_config($pdo);
$calc = tax_calc($pdo, $cfg, $periodType, $period, $inputTax, $carryIn);

// 申报台账列表
$rows = tax_return_list($pdo, 60);
?>
<div class="card">
    <h2>税务申报</h2>
<?= $msgHtml ?>
    <div style="color:#666;font-size:12px;line-height:1.9">
        本模块按「生活服务—文化体育服务」测算增值税及附加税费，并给出企业所得税季度预缴参考。
        税率与免税标准可在下方「税务设置」中按最新政策调整；最终申报以电子税务局为准。
    </div>
</div>

<!-- ================= 申报测算 ================= -->
<div class="card">
    <h2>申报测算</h2>
    <form method="get" action="<?= site_url('admin/tax.php') ?>">
        <div class="form-row">
            <label>申报周期</label>
            <div class="ctrl">
                <select name="period_type" id="periodType" onchange="togglePeriod()">
                    <option value="month" <?= $periodType === 'month' ? 'selected' : '' ?>>按月申报</option>
                    <option value="quarter" <?= $periodType === 'quarter' ? 'selected' : '' ?>>按季申报</option>
                </select>
            </div>
        </div>
        <div class="form-row" id="rowMonth">
            <label>所属月份</label>
            <div class="ctrl"><input type="month" name="period_month" value="<?= xclean($periodMonth ?? $monthNow) ?>"></div>
        </div>
        <div class="form-row" id="rowQuarter">
            <label>所属季度</label>
            <div class="ctrl">
                <select name="period_year" style="width:auto;display:inline-block">
                    <?php for ($y = $yearNow - 2; $y <= $yearNow + 1; $y++): ?>
                        <option value="<?= $y ?>" <?= (isset($periodYear) && $periodYear === $y) ? 'selected' : '' ?>><?= $y ?>年</option>
                    <?php endfor; ?>
                </select>
                <select name="period_quarter" style="width:auto;display:inline-block">
                    <?php for ($q = 1; $q <= 4; $q++): ?>
                        <option value="<?= $q ?>" <?= (isset($periodQuarter) && $periodQuarter === $q) ? 'selected' : '' ?>>第<?= $q ?>季度</option>
                    <?php endfor; ?>
                </select>
            </div>
        </div>
        <?php if ($cfg['taxpayer_type'] === 'general'): ?>
        <div class="form-row">
            <label>本期进项税额</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" name="input_tax" value="<?= number_format($inputTax, 2, '.', '') ?>">
            <div style="color:#999;font-size:12px">一般纳税人可抵扣的进项税额（元）</div></div>
        </div>
        <div class="form-row">
            <label>上期留抵税额</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" name="carry_in" value="<?= number_format($carryIn, 2, '.', '') ?>">
            <div style="color:#999;font-size:12px">上期期末尚未抵扣完的税额（元）</div></div>
        </div>
        <?php endif; ?>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">测算</button></div>
        </div>
    </form>

    <?php if (empty($calc['ok'])): ?>
        <div class="msg err">所属期格式不正确，请重新选择</div>
    <?php else: ?>
    <h3 style="margin-top:18px"><?= xclean($calc['period_label']) ?> 测算结果</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th>项目</th><th>金额 / 说明</th></tr>
        <tr><td>当期缴费（含税）</td><td class="hl-green">¥<?= number_format($calc['pay_total'], 2) ?></td></tr>
        <tr><td>当期退费（含税）</td><td class="hl-red">¥<?= number_format($calc['refund_total'], 2) ?></td></tr>
        <tr><td>净销售额（含税）</td><td>¥<?= number_format($calc['net_revenue'], 2) ?></td></tr>
        <tr><td>不含税销售额</td><td>¥<?= number_format($calc['sales_ex_tax'], 2) ?></td></tr>
        <tr><td>适用<?= $cfg['taxpayer_type'] === 'general' ? '税率' : '征收率' ?></td><td><?= number_format($calc['vat_rate'], 2) ?>%</td></tr>
        <tr>
            <td>增值税</td>
            <td>
                <?php if ((int)$calc['vat_exempt'] === 1): ?>
                    <span class="badge green">免征</span> ¥0.00
                <?php else: ?>
                    ¥<?= number_format($calc['vat_payable'], 2) ?>
                <?php endif; ?>
                <?php if ($cfg['taxpayer_type'] === 'general'): ?>
                    <span style="color:#888;font-size:12px">（销项 ¥<?= number_format($calc['vat_output'], 2) ?> － 进项 ¥<?= number_format($calc['input_tax'], 2) ?> － 留抵 ¥<?= number_format($calc['carry_in'], 2) ?>）</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php if ($cfg['taxpayer_type'] === 'general'): ?>
            <tr><td>期末留抵结转</td><td>¥<?= number_format($calc['carry_out'], 2) ?></td></tr>
        <?php endif; ?>
        <tr><td>城市维护建设税（<?= number_format((float)$cfg['surtax_city'], 2) ?>%）</td><td>¥<?= number_format($calc['city_tax'], 2) ?></td></tr>
        <tr><td>教育费附加（<?= number_format((float)$cfg['surtax_edu'], 2) ?>%）</td><td>¥<?= number_format($calc['edu_tax'], 2) ?></td></tr>
        <tr><td>地方教育附加（<?= number_format((float)$cfg['surtax_local_edu'], 2) ?>%）</td><td>¥<?= number_format($calc['local_edu_tax'], 2) ?></td></tr>
        <tr><td>附加税费合计<?= (int)$calc['surtax_halve'] === 1 ? '（六税两费减半）' : '' ?></td><td>¥<?= number_format($calc['surtax_amount'], 2) ?></td></tr>
        <tr><td>企业所得税（季度预缴）</td><td>¥<?= number_format($calc['cit_amount'], 2) ?>
            <?php if ($calc['cit_mode'] === 'revenue' && $calc['cit_taxable'] > 0): ?>
                <span style="color:#888;font-size:12px">（应纳税所得额 ¥<?= number_format($calc['cit_taxable'], 2) ?> × <?= number_format($calc['cit_rate'], 2) ?>%）</span>
            <?php elseif ($calc['cit_mode'] === 'profit' && $calc['cit_taxable'] > 0): ?>
                <span style="color:#888;font-size:12px">（收入 ¥<?= number_format($calc['sales_ex_tax'], 2) ?> － 课酬 ¥<?= number_format($calc['coach_cost'], 2) ?>）</span>
            <?php endif; ?>
        </td></tr>
        <tr class="hl-yellow"><td><strong>本期税费合计</strong></td><td><strong class="hl-red">¥<?= number_format($calc['total_tax'], 2) ?></strong></td></tr>
        <tr><td>申报期限</td><td><?= xclean($calc['due_date']) ?> 前（遇节假日顺延，以税务局公告为准）</td></tr>
    </table></div>

    <?php if (!empty($calc['notes'])): ?>
    <div style="margin-top:12px;background:#fff8e1;border:1px solid #ffe0a3;padding:10px 12px;font-size:12px;line-height:1.9;color:#7a5b00">
        <?php foreach ($calc['notes'] as $n): ?>
            <div>· <?= xclean($n) ?></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- 保存到台账：服务端会重新测算，前端只传期间与人工输入项 -->
    <form method="post" action="<?= site_url('admin/tax_do.php') ?>" style="margin-top:14px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="save">
        <input type="hidden" name="period_type" value="<?= xclean($periodType) ?>">
        <?php if ($periodType === 'month'): ?>
            <input type="hidden" name="period_month" value="<?= xclean($period) ?>">
        <?php else: ?>
            <input type="hidden" name="period_year" value="<?= (int)$periodYear ?>">
            <input type="hidden" name="period_quarter" value="<?= (int)$periodQuarter ?>">
        <?php endif; ?>
        <input type="hidden" name="input_tax" value="<?= number_format($inputTax, 2, '.', '') ?>">
        <input type="hidden" name="carry_in" value="<?= number_format($carryIn, 2, '.', '') ?>">
        <div class="form-row">
            <label>备注</label>
            <div class="ctrl"><textarea name="remark" maxlength="200" placeholder="如：已开票金额、特殊事项说明"></textarea></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">保存到申报台账</button></div>
        </div>
    </form>
    <?php endif; ?>
</div>

<!-- ================= 税务设置 ================= -->
<div class="card">
    <h2>税务设置</h2>
    <form method="post" action="<?= site_url('admin/tax_do.php') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="settings">
        <div class="form-row">
            <label>单位名称</label>
            <div class="ctrl"><input type="text" name="company_name" maxlength="100" value="<?= xclean($cfg['company_name']) ?>"></div>
        </div>
        <div class="form-row">
            <label>纳税人识别号</label>
            <div class="ctrl"><input type="text" name="taxpayer_no" maxlength="30" value="<?= xclean($cfg['taxpayer_no']) ?>"></div>
        </div>
        <div class="form-row">
            <label>主管税务机关</label>
            <div class="ctrl"><input type="text" name="declare_place" maxlength="100" value="<?= xclean($cfg['declare_place']) ?>"></div>
        </div>
        <div class="form-row">
            <label>纳税人类型</label>
            <div class="ctrl">
                <select name="taxpayer_type">
                    <option value="small" <?= $cfg['taxpayer_type'] === 'small' ? 'selected' : '' ?>>增值税小规模纳税人</option>
                    <option value="general" <?= $cfg['taxpayer_type'] === 'general' ? 'selected' : '' ?>>增值税一般纳税人</option>
                </select>
            </div>
        </div>
        <div class="form-row">
            <label>小规模征收率(%)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" max="100" name="vat_rate_small" value="<?= number_format((float)$cfg['vat_rate_small'], 2, '.', '') ?>">
            <div style="color:#999;font-size:12px">现行 3% 征收率减按 1%，政策执行至 2027-12-31</div></div>
        </div>
        <div class="form-row">
            <label>一般纳税人税率(%)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" max="100" name="vat_rate_general" value="<?= number_format((float)$cfg['vat_rate_general'], 2, '.', '') ?>">
            <div style="color:#999;font-size:12px">文化体育服务适用 6%</div></div>
        </div>
        <div class="form-row">
            <label>小规模免税标准(元/月)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" name="small_exempt" value="<?= number_format((float)$cfg['small_exempt'], 2, '.', '') ?>">
            <div style="color:#999;font-size:12px">月销售额不超过该值时免征增值税；季度按 3 倍计算。填 0 表示不启用</div></div>
        </div>
        <div class="form-row">
            <label>城建税税率(%)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" max="100" name="surtax_city" value="<?= number_format((float)$cfg['surtax_city'], 2, '.', '') ?>">
            <div style="color:#999;font-size:12px">市区 7%、县城/镇 5%、其他 1%</div></div>
        </div>
        <div class="form-row">
            <label>教育费附加(%)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" max="100" name="surtax_edu" value="<?= number_format((float)$cfg['surtax_edu'], 2, '.', '') ?>"></div>
        </div>
        <div class="form-row">
            <label>地方教育附加(%)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" max="100" name="surtax_local_edu" value="<?= number_format((float)$cfg['surtax_local_edu'], 2, '.', '') ?>"></div>
        </div>
        <div class="form-row">
            <label>六税两费减半</label>
            <div class="ctrl">
                <select name="surtax_halve">
                    <option value="1" <?= (int)$cfg['surtax_halve'] === 1 ? 'selected' : '' ?>>享受（小规模纳税人减半）</option>
                    <option value="0" <?= (int)$cfg['surtax_halve'] === 0 ? 'selected' : '' ?>>不享受</option>
                </select>
            </div>
        </div>
        <div class="form-row">
            <label>企业所得税方式</label>
            <div class="ctrl">
                <select name="cit_mode">
                    <option value="none" <?= $cfg['cit_mode'] === 'none' ? 'selected' : '' ?>>不测算</option>
                    <option value="revenue" <?= $cfg['cit_mode'] === 'revenue' ? 'selected' : '' ?>>按收入核定征收</option>
                    <option value="profit" <?= $cfg['cit_mode'] === 'profit' ? 'selected' : '' ?>>按收入减课酬估算</option>
                </select>
                <div style="color:#999;font-size:12px">按季预缴；查账征收请以账载成本费用为准，本模块仅做参考测算</div>
            </div>
        </div>
        <div class="form-row">
            <label>应税所得率(%)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" max="100" name="cit_income_rate" value="<?= number_format((float)$cfg['cit_income_rate'], 2, '.', '') ?>"></div>
        </div>
        <div class="form-row">
            <label>所得税实际税负(%)</label>
            <div class="ctrl"><input type="number" step="0.01" min="0" max="100" name="cit_rate" value="<?= number_format((float)$cfg['cit_rate'], 2, '.', '') ?>">
            <div style="color:#999;font-size:12px">小型微利企业实际税负 5%；非小微企业一般为 25%</div></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">保存设置</button></div>
        </div>
    </form>
</div>

<!-- ================= 申报台账 ================= -->
<div class="card">
    <h2>申报台账</h2>
    <div class="table-wrap"><table class="grid">
        <tr>
            <th>所属期</th><th>周期</th><th>含税净收入</th><th>不含税销售额</th>
            <th>增值税</th><th>附加税费</th><th>企业所得税</th><th>合计</th>
            <th>状态</th><th>操作</th>
        </tr>
        <?php if (!$rows): ?>
            <tr><td colspan="10" style="color:#999;text-align:center">暂无申报记录，请先在上方测算并保存</td></tr>
        <?php else: foreach ($rows as $r): ?>
            <tr>
                <td><?= xclean($r['period']) ?></td>
                <td><?= $r['period_type'] === 'quarter' ? '按季' : '按月' ?></td>
                <td>¥<?= number_format((float)$r['net_revenue'], 2) ?></td>
                <td>¥<?= number_format((float)$r['sales_ex_tax'], 2) ?></td>
                <td><?= (int)$r['vat_exempt'] === 1 ? '<span class="badge green">免征</span>' : '¥' . number_format((float)$r['vat_payable'], 2) ?></td>
                <td>¥<?= number_format((float)$r['surtax_amount'], 2) ?></td>
                <td>¥<?= number_format((float)$r['cit_amount'], 2) ?></td>
                <td class="hl-red">¥<?= number_format((float)$r['total_tax'], 2) ?></td>
                <td><span class="badge <?= tax_status_class((int)$r['status']) ?>"><?= xclean(tax_status_text((int)$r['status'])) ?></span></td>
                <td style="white-space:nowrap">
                    <a class="btn small gray" href="<?= site_url('admin/tax.php?act=print&id=' . (int)$r['id']) ?>" target="_blank" title="打印或另存为PDF">打印</a>
                    <form method="post" action="<?= site_url('admin/tax_do.php') ?>" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="status">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <input type="text" name="declare_no" value="<?= xclean($r['declare_no']) ?>" placeholder="申报流水号" style="width:90px;display:inline-block">
                        <button type="submit" name="status" value="1" class="small" title="标记为已申报">已申报</button>
                        <button type="submit" name="status" value="2" class="small" title="标记为已缴款">已缴款</button>
                    </form>
                    <form method="post" action="<?= site_url('admin/tax_do.php') ?>" style="display:inline" onsubmit="return confirm('确定删除该申报台账？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <button type="submit" class="small red">删除</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>政策说明</h2>
    <div style="font-size:12px;line-height:2;color:#555">
        1. 羽毛球培训属于「生活服务—文化体育服务」，一般纳税人适用 6% 增值税税率，小规模纳税人适用 3% 征收率（现行减按 1%）。<br>
        2. 小规模纳税人月销售额不超过 10 万元（季度 30 万元）免征增值税，销售额为不含税销售额。<br>
        3. 如开具增值税专用发票，专票对应的销售额不适用免税政策，应就专票金额单独计算缴纳增值税。<br>
        4. 城市维护建设税、教育费附加、地方教育附加以实际缴纳的增值税为计税依据，增值税免征时一并免征。<br>
        5. 增值税小规模纳税人可享受「六税两费」减半优惠，本模块在附加税费中自动减半。<br>
        6. 企业所得税按季预缴，小型微利企业实际税负 5%（政策执行至 2027-12-31）。<br>
        7. 培训服务合同不属于印花税税目，不征印花税；场地租赁合同需另行申报。<br>
        8. 本模块仅用于内部测算与台账管理，不替代法定申报，最终以电子税务局及主管税务机关认定为准。
    </div>
</div>

<script>
// 切换按月/按季时，显示对应的所属期输入框
function togglePeriod() {
    var t = document.getElementById('periodType').value;
    document.getElementById('rowMonth').style.display = (t === 'month') ? '' : 'none';
    document.getElementById('rowQuarter').style.display = (t === 'quarter') ? '' : 'none';
}
togglePeriod();
</script>
<?php require __DIR__ . '/footer.php'; ?>
