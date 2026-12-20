<?php
// 凭证打印留痕（v14）：谁、什么时间、打印了哪张凭证、第几次
// 每次打开 admin/print.php（收据/结业证明/成长报告）都会在此留一条记录；同一凭证第 2 次起标记「重打」。
$pageTitle = '打印留痕';
require_once __DIR__ . '/header.php';
$pdo = db();

$type = (string)($_GET['type'] ?? '');
if (!in_array($type, ['', 'receipt', 'cert', 'report'], true)) $type = '';
$typeName = ['receipt' => '收费/退费凭证', 'cert' => '结业证明', 'report' => '成长报告'];

// 汇总：各类型打印次数 & 重打份数（同一 doc 第 2 次起算重打）
$sum = [];
foreach ($pdo->query("SELECT doc_type, COUNT(*) c, COUNT(DISTINCT doc_type || '#' || doc_id) d FROM print_log GROUP BY doc_type") as $r) {
    $sum[(string)$r['doc_type']] = ['c' => (int)$r['c'], 'd' => (int)$r['d']];
}

$sql = "SELECT * FROM print_log" . ($type !== '' ? " WHERE doc_type=?" : "") . " ORDER BY id DESC LIMIT 200";
$st = $pdo->prepare($sql);
$st->execute($type !== '' ? [$type] : []);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

// 文档当前打印次数（用于标「重打」）：按 doc 统计
$cntMap = [];
foreach ($pdo->query("SELECT doc_type, doc_id, COUNT(*) c FROM print_log GROUP BY doc_type, doc_id") as $r) {
    $cntMap[$r['doc_type'] . '#' . $r['doc_id']] = (int)$r['c'];
}
// 序号：某条记录是这份文档的第几次打印（按 id 升序在内存里数）
$seqMap = [];
$asc = $pdo->query("SELECT id, doc_type, doc_id FROM print_log ORDER BY id ASC");
$tmp = [];
foreach ($asc as $r) {
    $k = $r['doc_type'] . '#' . $r['doc_id'];
    $tmp[$k] = ($tmp[$k] ?? 0) + 1;
    $seqMap[(int)$r['id']] = $tmp[$k];
}
?>
<div class="card">
    <h2>凭证打印留痕</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/finance.php') ?>">财务管理（收费/退费凭证）</a>
        <a href="<?= site_url('admin/people.php') ?>">人员管理（结业证明 / 成长报告）</a>
        <a href="<?= site_url('admin/operation_log.php') ?>">操作日志</a>
    </div>
    <div class="stat-row">
        <?php foreach (['receipt' => '收费/退费凭证', 'cert' => '结业证明', 'report' => '成长报告'] as $k => $nm):
            $c = $sum[$k]['c'] ?? 0; $d = $sum[$k]['d'] ?? 0; ?>
        <div class="stat-cell" style="width:33%">
            <div class="stat-box"><div class="num"><?= $c ?></div><div class="lbl"><?= xclean($nm) ?> 打印次数</div></div>
            <div class="stat-foot">涉及 <?= $d ?> 份文书 · 其中重打 <?= max(0, $c - $d) ?> 次</div>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="btnbar">
        <a class="btn small <?= $type === '' ? '' : 'gray' ?>" href="<?= site_url('admin/print_log.php') ?>">全部</a>
        <?php foreach ($typeName as $k => $nm): ?>
            <a class="btn small <?= $type === $k ? '' : 'gray' ?>" href="<?= site_url('admin/print_log.php?type=' . $k) ?>"><?= xclean($nm) ?></a>
        <?php endforeach; ?>
    </div>
    <div class="table-wrap"><table class="grid">
        <tr><th>#</th><th>打印时间</th><th>文书类型</th><th>凭证编号</th><th>对象ID</th><th>打印次数</th><th>操作人</th><th>IP</th><th>重打</th></tr>
        <?php if (!$rows): ?>
            <tr><td colspan="9" style="color:#999;text-align:center">暂无打印记录</td></tr>
        <?php else: foreach ($rows as $r):
            $seq = $seqMap[(int)$r['id']] ?? 1; ?>
        <tr>
            <td><?= (int)$r['id'] ?></td>
            <td class="nowrap"><?= xclean((string)$r['printed_at']) ?></td>
            <td><?= xclean($typeName[(string)$r['doc_type']] ?? (string)$r['doc_type']) ?></td>
            <td><?= xclean((string)$r['doc_no']) ?></td>
            <td><?= (int)$r['doc_id'] ?></td>
            <td>第 <?= $seq ?> 次</td>
            <td><?= xclean((string)$r['printed_by']) ?></td>
            <td style="font-size:12px;color:#888"><?= xclean((string)$r['ip']) ?></td>
            <td><?= $seq > 1 ? '<span class="badge orange">重打</span>' : '<span class="badge green">首次</span>' ?></td>
        </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div class="stat-foot">说明：只记录最近 200 条；同一份凭证（类型 + 对象ID）第 2 次起标为「重打」，重打时凭证页面顶部会显示红色提示与首次打印时间，并写一条「凭证重打」操作日志。</div>
</div>
<?php require __DIR__ . '/footer.php'; ?>