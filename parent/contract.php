<?php
// 家长端：孩子的合同（含待签合同的本地二维码，扫码即可用手机签署）
// 2026-12-10 新增
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/contract.php';
require_once __DIR__ . '/../lib/qr.php';
$pdo = db();
$sid = (int)$pa['student_id'];

$stmt = $pdo->prepare("SELECT c.*, (SELECT COALESCE(SUM(CASE WHEN f.type='缴费' THEN f.amount ELSE 0 END),0)
                                        - COALESCE(SUM(CASE WHEN f.type='退费' THEN f.amount ELSE 0 END),0)
                                     FROM finance f WHERE f.contract_id=c.id) AS paid_net
                         FROM contract c WHERE c.student_id=? ORDER BY c.id DESC");
$stmt->execute([$sid]);
$list = $stmt->fetchAll();
$statusMap = contract_status_map();

$pageTitle = '孩子合同';
?>
<div class="card">
    <h2><?= xclean($pa['student_name']) ?>的合同</h2>
    <div style="color:#888;font-size:12px;margin-bottom:8px">
        合同签署无需登录：点「立即签署」直接打开签署页；也可以让家长用手机扫二维码签署（二维码由本机生成，不依赖外部服务）。
    </div>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:150px">合同编号</th><th>标题</th><th style="width:130px">金额 / 课时</th>
            <th style="width:90px">状态</th><th style="width:110px">签署时间</th><th style="width:220px">操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="6" style="color:#999;text-align:center">暂无合同</td></tr>
        <?php else: foreach ($list as $c): $cst = (int)$c['status']; ?>
            <tr>
                <td><?= xclean($c['no']) ?></td>
                <td><?= xclean($c['title']) ?></td>
                <td>¥<?= number_format((float)$c['amount'], 2) ?><br><span style="color:#888;font-size:12px"><?= (int)$c['total_lesson'] ?> 课时</span></td>
                <td><?php $cs = contract_state($c); ?><span class="badge <?= $cs['cls'] ?>"><?= xclean($cs['text']) ?></span></td>
                <td><?= $c['sign_time'] !== '' ? xclean(substr($c['sign_time'], 0, 16)) : '—' ?></td>
                <td>
                    <?php if ($cst === 0): ?>
                        <a class="btn small" href="<?= xclean(contract_url((string)$c['token'])) ?>">立即签署</a>
                        <span style="display:inline-block;vertical-align:middle;margin-left:6px">
                            <img src="<?= xclean(site_url('qr.php?t=contract&token=' . urlencode((string)$c['token']) . '&size=64')) ?>"
                                 width="64" height="64" alt="签署二维码">
                        </span>
                    <?php elseif ($cst === 2): ?>
                        <span style="color:#2e7d32;font-size:12px">已生效 · 已收 ¥<?= number_format((float)$c['paid_net'], 2) ?></span>
                    <?php else: ?>
                        <span style="color:#999;font-size:12px">等待机构确认</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>