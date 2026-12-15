<?php
// 管理员系统操作日志查询
require_once __DIR__ . '/header.php';
$pdo = db();

$monthGet = $_GET['month'] ?? date('Y-m');
$typeFilter = $_GET['type'] ?? '';
$monthStart = $monthGet . '-01 00:00:00';
$monthEnd = date('Y-m-t 23:59:59', strtotime($monthStart));

// 分页 + 总数一次取回：COUNT(*) OVER() 是窗口函数（SQLite 3.28+），
// 以前这里没有任何 LIMIT，整月日志一次性 fetchAll 渲染；加上总数后仍只有 1 条 SQL，
// 比「先 COUNT 再取页」少一次全表扫描。
list($opPage, $opPer, $opOffset) = page_ctx(50);

$sql = "SELECT ol.*, u.username, u.realname, COUNT(*) OVER() AS __total
        FROM operation_log ol
        LEFT JOIN users u ON ol.admin_id = u.id
        WHERE ol.created_at BETWEEN ? AND ?";
$params = [$monthStart, $monthEnd];
if ($typeFilter !== '') { $sql .= " AND ol.operate_type LIKE ?"; $params[] = '%' . $typeFilter . '%'; }
$sql .= " ORDER BY ol.id DESC LIMIT {$opPer} OFFSET {$opOffset}";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();
$opTotal = $list ? (int)$list[0]['__total'] : 0;
if (!$list && $opPage > 1) {
    // 翻到超出范围的页时窗口函数拿不到行，退回一次 COUNT 让翻页条显示正确总数
    $cntSql = "SELECT COUNT(*) FROM operation_log ol WHERE ol.created_at BETWEEN ? AND ?";
    $cntParams = [$monthStart, $monthEnd];
    if ($typeFilter !== '') { $cntSql .= " AND ol.operate_type LIKE ?"; $cntParams[] = '%' . $typeFilter . '%'; }
    $cs = $pdo->prepare($cntSql);
    $cs->execute($cntParams);
    $opTotal = (int)$cs->fetchColumn();
}
?>
<div class="card">
    <h2>系统操作日志</h2>
    <form method="get" style="margin-bottom:8px;">
        <input type="month" name="month" value="<?= xclean($monthGet) ?>" style="width:auto;display:inline-block">
        <input type="text" name="type" placeholder="操作类型关键词" value="<?= xclean($typeFilter) ?>" style="width:auto;display:inline-block">
        <button type="submit" class="small">查询</button>
    </form>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>时间</th><th>操作人</th><th>操作类型</th><th>内容</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="5" style="color:#999;text-align:center">本月无日志</td></tr>
        <?php else: foreach ($list as $r): ?>
            <tr>
                <td><?= (int)$r['id'] ?></td>
                <td><?= xclean($r['created_at']) ?></td>
                <td><?= xclean($r['realname'] ?: $r['username']) ?></td>
                <td><span class="badge blue"><?= xclean($r['operate_type']) ?></span></td>
                <td><?= xclean($r['content']) ?></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <?= pager_html($opTotal, $opPer, $opPage) ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
