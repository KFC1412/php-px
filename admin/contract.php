<?php
// 合同管理 - 列表（发起签约 / 查看 / 确认生效 / 作废 / 复制签署链接）
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();

// 首次进入自动写入默认模板（幂等，只在模板表为空时插入）
contract_ensure_seed($pdo);

// ---------- 筛选 ----------
$st = v_get('st', '');
$kw = v_get('kw', '');
$where = [];
$args  = [];
if ($st !== '' && v_in($st, ['0', '1', '2', '3'])) {
    $where[] = 'c.status = ?';
    $args[]  = (int)$st;
}
if ($kw !== '') {
    $where[] = '(c.no LIKE ? OR s.name LIKE ? OR s.phone LIKE ?)';
    $args[]  = '%' . $kw . '%';
    $args[]  = '%' . $kw . '%';
    $args[]  = '%' . $kw . '%';
}
$sql = "SELECT c.*, s.name AS student_name, s.phone AS student_phone
          FROM contract c LEFT JOIN student s ON s.id = c.student_id";
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$countSql = "SELECT COUNT(*) FROM contract c LEFT JOIN student s ON s.id = c.student_id";
if ($where) $countSql .= ' WHERE ' . implode(' AND ', $where);
$cnt = $pdo->prepare($countSql);
$cnt->execute($args);
$listTotal = (int)$cnt->fetchColumn();
list($listPage, $listPer, $listOffset) = page_ctx(20);
$sql .= ' ORDER BY c.id DESC LIMIT ' . (int)$listPer . ' OFFSET ' . (int)$listOffset;
$stmt = $pdo->prepare($sql);
$stmt->execute($args);
$list = $stmt->fetchAll();

// 已收/已退批量聚合：替代原「每行两个 finance 标量子查询」（N+1）。
// 一页 20 行要查 40 次；改为拿本页 contract_id 一次 GROUP BY，再内存拼装成
// 原来的 paid_net / paid_pay 两个键 —— 下游模板（约 110 行处）零改动。
$paidNet = [];
$paidPay = [];
if ($list) {
    $ids = array_map(fn($r) => (int)$r['id'], $list);
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $st2 = $pdo->prepare("SELECT contract_id,
                 COALESCE(SUM(CASE WHEN type='缴费' THEN amount ELSE 0 END),0) AS pay,
                 COALESCE(SUM(CASE WHEN type='退费' THEN amount ELSE 0 END),0) AS ref
            FROM finance WHERE contract_id IN ($ph) GROUP BY contract_id");
    $st2->execute($ids);
    foreach ($st2->fetchAll() as $fr) {
        $cid = (int)$fr['contract_id'];
        $paidNet[$cid] = (float)$fr['pay'] - (float)$fr['ref'];   // 已收净额（展示用）
        $paidPay[$cid] = (float)$fr['pay'];                       // 缴费合计（待收计算口径）
    }
    foreach ($list as &$row) {                                     // 注入同名键，未匹配到流水的合同补 0
        $cid = (int)$row['id'];
        $row['paid_net'] = $paidNet[$cid] ?? 0.0;
        $row['paid_pay'] = $paidPay[$cid] ?? 0.0;
    }
    unset($row);
}

// 各状态数量（顶部统计）
$counts = [0 => 0, 1 => 0, 2 => 0, 3 => 0];
foreach ($pdo->query("SELECT status, COUNT(*) AS n FROM contract GROUP BY status") as $r) {
    $counts[(int)$r['status']] = (int)$r['n'];
}
$totalCnt = array_sum($counts);
$statusMap = contract_status_map();

require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>合同管理</h2>
    <?= msg_html('admin.contract') ?>

    <div class="rel">
        <b>快捷入口：</b>
        <a href="<?= site_url('admin/contract_edit.php') ?>">发起签约</a>
        <a href="<?= site_url('admin/contract_template.php') ?>">合同模板</a>
        <a href="<?= site_url('admin/student.php') ?>">学员管理</a>
    </div>

    <div class="btnbar">
        <a class="btn" href="<?= site_url('admin/contract_edit.php') ?>">＋ 发起签约</a>
        <a class="btn gray" href="<?= site_url('admin/contract.php') ?>">全部（<?= $totalCnt ?>）</a>
        <a class="btn gray" href="<?= site_url('admin/contract.php?st=0') ?>">待签署（<?= $counts[0] ?>）</a>
        <a class="btn gray" href="<?= site_url('admin/contract.php?st=1') ?>">待确认（<?= $counts[1] ?>）</a>
        <a class="btn gray" href="<?= site_url('admin/contract.php?st=2') ?>">已生效（<?= $counts[2] ?>）</a>
        <a class="btn gray" href="<?= site_url('admin/contract.php?st=3') ?>">已作废（<?= $counts[3] ?>）</a>
        <a class="btn gray" href="<?= site_url('admin/export.php?type=contract') ?>">导出合同台账 CSV</a>
    </div>

    <form method="get" action="<?= site_url('admin/contract.php') ?>" class="mb8">
        <input type="text" name="kw" value="<?= xclean($kw) ?>" placeholder="按合同编号 / 学员姓名 / 手机号搜索" style="width:280px">
        <input type="hidden" name="st" value="<?= xclean($st) ?>">
        <button type="submit">搜索</button>
        <?php if ($kw !== '' || $st !== ''): ?>
            <a class="btn gray" href="<?= site_url('admin/contract.php') ?>">重置</a>
        <?php endif; ?>
    </form>

    <div class="table-wrap"><table class="grid">
        <tr>
            <th style="width:150px">合同编号</th>
            <th style="width:110px">学员</th>
            <th style="width:130px">费用 / 课时</th>
            <th style="width:130px">收款</th>
            <th style="width:110px">状态</th>
            <th style="width:140px">发起时间</th>
            <th style="width:140px">签署时间</th>
            <th>操作</th>
        </tr>
        <?php if (!$list): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">暂无合同，点上方「发起签约」开始</td></tr>
        <?php else: foreach ($list as $c):
            $cid = (int)$c['id'];
            $cst = (int)$c['status'];
            $link = contract_url((string)$c['token']);
        ?>
            <tr>
                <td><a href="<?= site_url('admin/contract_view.php?id=' . $cid) ?>"><?= xclean($c['no']) ?></a></td>
                <td><?= xclean($c['student_name'] ?: '（已删除）') ?>
                    <?php if ((int)($c['is_minor'] ?? 0) === 1): ?><span class="badge orange">未成年</span><?php endif; ?></td>
                <td><?= $c['amount'] > 0 ? '¥' . number_format((float)$c['amount'], 2) : '—' ?> / <?= (int)$c['total_lesson'] ?>课时</td>
                <td><?php
                    // 收款进度：欠款判定用缴费合计（退费不回补待收），「已收」展示实收净额（真实到手）
                    $paidNet = (float)($c['paid_net'] ?? 0);
                    $paidPay = (float)($c['paid_pay'] ?? $paidNet);
                    $paySt = contract_pay_state($c, ['pay' => $paidPay, 'net' => $paidNet]);
                    echo '<span class="badge ' . $paySt['cls'] . '">' . $paySt['text'] . '</span>';
                    if ($paidNet > 0.009) echo '<br><span style="color:#666;font-size:12px">已收 ¥' . number_format($paidNet, 0) . '</span>';
                ?></td>
                <td><?php
                    // 状态用 contract_state()：status=2 但已过 expire_at 时显示「已到期」，
                    // 而不是继续显示「已生效」——到期合同的课时与责任仍要履约，只是需要续签提醒。
                    $cstate = contract_state($c);
                    echo '<span class="badge ' . $cstate['cls'] . '">' . xclean($cstate['text']) . '</span>';
                ?>
                    <?php if ($cst === 1 && !contract_agency_signed($c)): ?><br><span class="badge red">甲方未签</span><?php endif; ?></td>
                <td><?= xclean($c['created_at']) ?></td>
                <td><?= $c['sign_time'] !== '' ? xclean($c['sign_time']) : '—' ?></td>
                <td class="nowrap">
                    <a class="btn small gray" href="<?= site_url('admin/contract_view.php?id=' . $cid) ?>">查看</a>
                    <?php if (($c['sign_snapshot'] ?? '') !== ''): ?>
                        <!-- 存证快照入口：签署留痕的只读 HTML，仅后台登录可打开 -->
                        <a class="btn small" href="<?= site_url('admin/contract_snapshot.php?id=' . $cid) ?>"
                           target="_blank" title="查看签署时的正文存证快照">存证</a>
                    <?php endif; ?>
                    <?php if ($cst === 0): ?>
                        <button type="button" class="small" data-copy="<?= xclean($link) ?>">复制签署链接</button>
                        <a class="btn small gray" href="<?= site_url('admin/contract_do.php?act=void&id=' . $cid . '&csrf_token=' . csrf_token()) ?>"
                           onclick="return confirm('确认作废这份待签署合同？作废后链接立即失效。')">作废</a>
                    <?php elseif ($cst === 1): ?>
                        <?php if (contract_agency_signed($c)): ?>
                            <a class="btn small" href="<?= site_url('admin/contract_do.php?act=confirm&id=' . $cid . '&csrf_token=' . csrf_token()) ?>"
                               onclick="return confirm('确认甲方已加盖公章、合同生效？')">确认生效</a>
                        <?php else: ?>
                            <!-- 只有乙方签名、没有甲方经办人签名时不给「确认生效」按钮，避免绕过签署环节 -->
                            <a class="btn small orange" href="<?= site_url('admin/contract_view.php?id=' . $cid . '#agencySign') ?>"
                               title="合同须双方签署，请先在详情页完成甲方经办人签名">签经办人</a>
                        <?php endif; ?>
                        <a class="btn small gray" href="<?= site_url('admin/contract_view.php?id=' . $cid . '&print=1') ?>">打印</a>
                        <a class="btn small gray" href="<?= site_url('admin/contract_do.php?act=void&id=' . $cid . '&csrf_token=' . csrf_token()) ?>"
                           onclick="return confirm('确认作废该合同？')">作废</a>
                    <?php elseif ($cst === 2): ?>
                        <a class="btn small gray" href="<?= site_url('admin/contract_view.php?id=' . $cid . '&print=1') ?>">打印</a>
                        <a class="btn small" href="<?= site_url('admin/contract_do.php?act=renew&id=' . $cid . '&csrf_token=' . csrf_token()) ?>"
                           onclick="return confirm('按原合同金额与课时生成续签合同（周期顺延、套用现行模板）？原合同保留不动。')">续签</a>
                        <a class="btn small gray" href="<?= site_url('admin/contract_do.php?act=void&id=' . $cid . '&csrf_token=' . csrf_token()) ?>"
                           onclick="return confirm('确认作废该合同？已生效合同作废后仍保留记录。')">作废</a>
                    <?php else: ?>
                        <a class="btn small gray" href="<?= site_url('admin/contract_edit.php?from=' . $cid) ?>">重新发起</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <?= pager_html($listTotal, $listPer, $listPage) ?>

    <p style="color:#888;font-size:12px;margin-top:10px">
        流程：发起签约 → 家长打开签署链接并手写签名 → 后台「签经办人」录入甲方经办人签名 → 「确认生效」（盖章）→ 打印存档。
        签署链接含一次性令牌，仅对「待签署」合同有效，可随时作废。
    </p>
</div>

<script>
// 复制签署链接：优先用 Clipboard API，http 或旧浏览器回退到临时 textarea
document.querySelectorAll('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var text = btn.getAttribute('data-copy');
        function fallback() {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
            alert('签署链接已复制：\n' + text);
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () {
                alert('签署链接已复制，可直接发给家长：\n' + text);
            }, fallback);
        } else {
            fallback();
        }
    });
});
</script>
<?php require __DIR__ . '/footer.php'; ?>