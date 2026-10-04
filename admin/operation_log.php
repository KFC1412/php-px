<?php
// 管理员系统操作日志查询
require_once __DIR__ . '/header.php';
$pdo = db();

$monthGet = $_GET['month'] ?? date('Y-m');
$typeFilter = $_GET['type'] ?? '';
$monthStart = $monthGet . '-01 00:00:00';
$monthEnd = date('Y-m-t 23:59:59', strtotime($monthStart));

$sql = "SELECT ol.*, u.username, u.realname
        FROM operation_log ol
        LEFT JOIN users u ON ol.admin_id = u.id
        WHERE ol.created_at BETWEEN ? AND ?";
$params = [$monthStart, $monthEnd];
if ($typeFilter !== '') { $sql .= " AND ol.operate_type LIKE ?"; $params[] = '%' . $typeFilter . '%'; }
$sql .= " ORDER BY ol.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$list = $stmt->fetchAll();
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
</div>
<?php require __DIR__ . '/footer.php'; ?>
