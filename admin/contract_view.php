<?php
// 合同详情 / 打印页
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();

$id = v_get_int('id');
$stmt = $pdo->prepare("SELECT c.*, s.name AS student_name, s.phone AS student_phone
                         FROM contract c LEFT JOIN student s ON s.id = c.student_id WHERE c.id=?");
$stmt->execute([$id]);
$c = $stmt->fetch();
if (!$c) {
    header('Location: ' . site_url('admin/contract.php?msg=err'));
    exit;
}

$print = v_get('print') === '1';
$statusMap = contract_status_map();
$cst = (int)$c['status'];

// 签名图：库里存的是相对路径（upload/sign/xxx.jpg）
$signUrl = $c['sign_image'] !== '' ? site_url($c['sign_image']) : '';
// 未成年人合同：签署人为法定代理人（监护人）
$isMinor = (int)($c['is_minor'] ?? 0) === 1;
$gName = (string)($c['guardian_name'] ?? '');
$gRel  = (string)($c['guardian_relation'] ?? '');
$gTel  = (string)($c['guardian_phone'] ?? '');

// 收款 / 课时履约：合同金额与实收净额对比
$paid = contract_paid($pdo, (int)$c['id']);
$payState = contract_pay_state($c, $paid);
$due = max(0, (float)$c['amount'] - $paid['net']);
$finRows = [];
if ($paid['rows'] > 0) {
    $st = $pdo->prepare("SELECT id,amount,type,pay_type,lessons,created_at,created_by FROM finance
                         WHERE contract_id=? ORDER BY id DESC LIMIT 50");
    $st->execute([(int)$c['id']]);
    $finRows = $st->fetchAll();
}
// 学员剩余课时（含所有合同与散单，课时本身不分合同，按学员汇总）
$remainLesson = 0;
$st = $pdo->prepare("SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id=?");
$st->execute([(int)$c['student_id']]);
$remainLesson = (int)$st->fetchColumn();
$hashOk = contract_hash_ok($c);

require __DIR__ . '/header.php';
?>
<style>
/* 合同正文：保留换行、首行缩进交给文本自身；打印时只留合同本身 */
.contract-paper { background:#fff; border:1px solid #ddd; padding:28px 32px; line-height:1.9; font-size:14px; color:#111; }
.contract-paper .doc-title { text-align:center; font-size:20px; font-weight:bold; margin:6px 0 18px; }
.contract-paper .doc-body { white-space:pre-wrap; word-break:break-word; }
/* 签署区：原来是 table-cell 强制 50% 宽，长名字 + 签名图必然顶破右边界（手机端尤其明显）。
   改成可换行的 flex：每栏最小 240px，放不下就自动换到下一行，签名图最大宽度跟着容器走。 */
.contract-sign { margin-top:26px; display:flex; flex-wrap:wrap; gap:14px 24px; align-items:flex-start; }
.contract-sign > div { flex:1 1 240px; min-width:0; font-size:14px; line-height:2; word-break:break-word; overflow-wrap:anywhere; }
.contract-sign .sig-label { white-space:nowrap; }
.contract-sign img { display:block; max-width:100%; max-height:80px; height:auto; margin:4px 0 2px; border-bottom:1px solid #999; }
@media print {
    .topbar, .admin-side, .nav-toggle, .footer, .no-print, .msg { display:none !important; }
    .admin-layout, .admin-main { display:block !important; }
    .wrap { padding:0 !important; max-width:none !important; }
    .card { border:none !important; padding:0 !important; margin:0 !important; }
    .contract-paper { border:none; padding:0; }
    .contract-sign { display:block; }
    .contract-sign > div { width:100%; margin-bottom:14px; }
    body { background:#fff; }
}
/* 收款块：左收款进度、右二维码，窄屏自动上下排 */
.pay-grid { display:flex; flex-wrap:wrap; gap:16px; align-items:flex-start; }
.pay-grid .pay-main { flex:1 1 380px; min-width:0; }
.pay-grid .pay-qr { flex:0 0 auto; text-align:center; }
.pay-grid .pay-qr img { width:150px; height:150px; }
</style>

<div class="card">
    <h2>合同详情</h2>
    <?= msg_html('admin.contract') ?>
    <?php if (v_get('msg') === 'paid'): ?>
        <div class="msg ok no-print">缴费已录入，并计入本合同的收款进度（课时同步加到学员剩余课时）。</div>
    <?php endif; ?>

    <!-- 窄屏下四列表格横向滚动，避免把整页撑宽导致签字段被挤出屏幕 -->
    <div class="table-wrap"><table class="grid mb8" style="width:100%">
        <tr><th style="width:110px">合同编号</th><td><?= xclean($c['no']) ?></td>
            <th style="width:110px">状态</th>
            <td><span class="badge <?= contract_status_cls($cst) ?>"><?= xclean($statusMap[$cst] ?? '未知') ?></span></td></tr>
        <tr><th>学员</th><td><?= xclean($c['student_name'] ?: '（已删除）') ?>　<?= xclean($c['student_phone']) ?>
                <?php if ($isMinor): ?><span class="badge orange">未成年人</span><?php endif; ?></td>
            <th>课程费用</th><td><?= $c['amount'] > 0 ? '¥' . number_format((float)$c['amount'], 2) : '—' ?>（<?= (int)$c['total_lesson'] ?> 课时）</td></tr>
        <?php if ($isMinor): ?>
        <tr><th>监护人</th><td colspan="3">
            <?= xclean($gName ?: '（未填）') ?><?= $gRel !== '' ? '（' . xclean($gRel) . '）' : '' ?>
            <?= $gTel !== '' ? '　电话 ' . xclean($gTel) : '' ?>
            <span style="color:#888">　本合同由监护人作为法定代理人代为签署</span>
        </td></tr>
        <?php endif; ?>
        <tr><th>发起人</th><td><?= xclean($c['created_by']) ?>　<?= xclean($c['created_at']) ?></td>
            <th>签署截止</th><td><?= $c['expire_at'] !== '' ? xclean($c['expire_at']) : '不限' ?></td></tr>
        <tr><th>签署人</th><td><?= $c['sign_name'] !== '' ? xclean($c['sign_name']) : '—' ?>　<?= xclean($c['sign_time']) ?></td>
            <th>签署 IP</th><td><?= $c['sign_ip'] !== '' ? xclean($c['sign_ip']) : '—' ?></td></tr>
        <tr><th>甲方确认</th><td><?= $c['confirm_by'] !== '' ? xclean($c['confirm_by']) . '　' . xclean($c['confirm_time']) : '—' ?></td>
            <th>备注</th><td><?= $c['remark'] !== '' ? xclean($c['remark']) : '—' ?></td></tr>
        <tr><th>签署设备</th><td colspan="3" style="font-size:12px;color:#555;word-break:break-all"><?= $c['sign_ua'] !== '' ? xclean($c['sign_ua']) : '—' ?></td></tr>
        <?php if ($cst === 3 && $c['void_reason'] !== ''): ?>
        <tr><th>作废原因</th><td colspan="3"><?= xclean($c['void_reason']) ?></td></tr>
        <?php endif; ?>
        <tr><th>正文指纹</th><td colspan="3" style="word-break:break-all;font-size:12px;color:#555">
            <?php if (($c['content_hash'] ?? '') === ''): ?>
                <span style="color:#999">未记录（该合同创建于存证功能上线前）</span>
            <?php else: ?>
                sha256:<?= xclean($c['content_hash']) ?>
                <?php if ($hashOk): ?><span class="badge green">校验一致</span><?php else: ?><span class="badge red">正文已变动</span><?php endif; ?>
            <?php endif; ?>
            <?php if (($c['sign_snapshot'] ?? '') !== ''): ?>
                　<a href="<?= xclean(site_url('admin/contract_snapshot.php?id=' . (int)$c['id'])) ?>" target="_blank">查看签署快照</a>
            <?php endif; ?>
        </td></tr>
    </table></div>

    <!-- 收款 / 课时履约：合同金额 ↔ 实收 ↔ 剩余课时，一屏看清"这份合同收完没有、课上完没有" -->
    <h3 style="font-size:15px;margin:16px 0 8px">收款与课时</h3>
    <div class="pay-grid">
        <div class="pay-main">
            <div class="table-wrap"><table class="grid" style="width:100%">
                <tr><th style="width:110px">合同金额</th><td><?= $c['amount'] > 0 ? '¥' . number_format((float)$c['amount'], 2) : '—' ?>（<?= (int)$c['total_lesson'] ?> 课时）</td>
                    <th style="width:110px">收款状态</th><td><span class="badge <?= $payState['cls'] ?>"><?= $payState['text'] ?></span></td></tr>
                <tr><th>已收（缴费−退费）</th><td class="hl-green">¥<?= number_format($paid['net'], 2) ?></td>
                    <th>待收</th><td class="<?= $due > 0.009 ? 'hl-red' : '' ?>"><?= $c['amount'] > 0 ? '¥' . number_format($due, 2) : '—' ?></td></tr>
                <tr><th>合同课时</th><td><?= (int)$c['total_lesson'] ?></td>
                    <th>学员剩余课时</th><td class="<?= $remainLesson <= 2 ? 'hl-red' : 'hl-green' ?>"><?= $remainLesson ?>
                        <?php if ((int)$c['total_lesson'] > 0 && $remainLesson <= 2): ?><span class="badge red">需续费</span><?php endif; ?></td></tr>
            </table></div>
            <div class="btnbar no-print">
                <?php if ($cst >= 1 && $cst <= 2): ?>
                    <a class="btn" href="<?= site_url('admin/finance.php?act=pay&student_id=' . (int)$c['student_id'] . '&contract_id=' . (int)$c['id']) ?>">按本合同录入缴费</a>
                    <?php if ($paid['net'] > 0): ?>
                        <a class="btn gray" href="<?= site_url('admin/finance.php?act=refund&student_id=' . (int)$c['student_id'] . '&contract_id=' . (int)$c['id']) ?>">录入退费</a>
                    <?php endif; ?>
                <?php else: ?>
                    <span style="color:#999;font-size:12px">合同签署后才能关联收款（当前状态：<?= xclean($statusMap[$cst] ?? '未知') ?>）</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="pay-qr">
            <?php if ($cst === 0): ?>
                <?php require_once __DIR__ . '/../lib/qr.php'; ?>
                <?= qr_svg(contract_url((string)$c['token']), ['size' => 150, 'margin' => 2, 'alt' => '签署二维码']) ?>
                <div style="font-size:12px;color:#666;margin-top:4px">扫码签署<br>（本机生成，不联网）</div>
            <?php else: ?>
                <?php require_once __DIR__ . '/../lib/qr.php'; ?>
                <?= qr_svg(contract_url((string)$c['token']), ['size' => 110, 'margin' => 2, 'alt' => '合同二维码']) ?>
                <div style="font-size:12px;color:#666;margin-top:4px">合同二维码</div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($finRows): ?>
    <div class="table-wrap" style="margin-top:8px"><table class="grid">
        <tr><th>时间</th><th>类型</th><th>金额</th><th>课时</th><th>方式</th><th>操作人</th></tr>
        <?php foreach ($finRows as $fr): ?>
            <tr>
                <td><?= xclean($fr['created_at']) ?></td>
                <td><span class="badge <?= $fr['type'] === '缴费' ? 'green' : 'red' ?>"><?= xclean($fr['type']) ?></span></td>
                <td class="<?= $fr['type'] === '缴费' ? 'hl-green' : 'hl-red' ?>">¥<?= number_format((float)$fr['amount'], 2) ?></td>
                <td><?= (int)$fr['lessons'] ?></td>
                <td><?= xclean($fr['pay_type']) ?></td>
                <td><?= xclean($fr['created_by']) ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <?php elseif ($cst >= 1): ?>
        <div style="color:#999;font-size:12px">本合同还没有关联的收款记录，点上方「按本合同录入缴费」录入第一笔。</div>
    <?php endif; ?>

    <?php if ($cst === 0): ?>
    <div class="msg info no-print" style="word-break:break-all">
        <?= $isMinor ? '待监护人' . xclean($gName) . '签署' : '待学员签署' ?>。签署链接：<a href="<?= xclean(contract_url((string)$c['token'])) ?>" target="_blank"><?= xclean(contract_url((string)$c['token'])) ?></a>
    </div>
    <?php endif; ?>

    <div class="btnbar no-print">
        <button type="button" onclick="window.print()">打印 / 另存为 PDF</button>
        <?php if ($cst === 1): ?>
            <a class="btn" href="<?= site_url('admin/contract_do.php?act=confirm&id=' . (int)$c['id'] . '&csrf_token=' . csrf_token()) ?>"
               onclick="return confirm('确认甲方已盖章、合同生效？')">确认生效</a>
        <?php endif; ?>
        <a class="btn gray" href="<?= site_url('admin/contract.php') ?>">返回列表</a>
    </div>

    <!-- 打印内容 -->
    <div class="contract-paper">
        <div class="doc-title"><?= xclean($c['title']) ?></div>
        <div class="doc-body"><?= xclean($c['content']) ?></div>

        <div class="contract-sign">
            <div>
                <span class="sig-label">甲方（盖章）：</span><?= xclean(site_config('site_name') ?: '') ?><br>
                <span class="sig-label">经办人：</span><?= xclean($c['confirm_by'] ?: '　') ?><br>
                <span class="sig-label">日期：</span><?= xclean($c['confirm_time'] ?: '　') ?>
            </div>
            <div>
                <span class="sig-label">乙方（<?= $isMinor ? '监护人代签' : '学员' ?>）签字：</span><?= xclean($c['sign_name'] ?: '　') ?>
                <?php if ($isMinor): ?>
                    <br><span style="color:#666;font-size:12px">法定代理人：<?= xclean($gName ?: '—') ?><?= $gRel !== '' ? '（' . xclean($gRel) . '）' : '' ?>　代 <?= xclean($c['student_name'] ?: '') ?> 签署</span>
                <?php endif; ?>
                <?php if ($signUrl !== ''): ?>
                    <img src="<?= xclean($signUrl) ?>" alt="乙方签名">
                <?php endif; ?>
                <span class="sig-label">日期：</span><?= xclean($c['sign_time'] ?: '　') ?>
            </div>
        </div>
    </div>

    <p style="color:#888;font-size:12px;margin-top:10px" class="no-print">
        本合同正文在发起时已冻结为快照，修改模板不会影响本页内容；签署时会记录 IP、设备 UA，把正文 SHA-256 指纹
        与当时的正文一起存成只读快照文件（「查看签署快照」），事后改动正文会显示「正文已变动」。
    </p>
</div>

<?php if ($print): ?>
<script>window.addEventListener('load', function () { window.print(); });</script>
<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>