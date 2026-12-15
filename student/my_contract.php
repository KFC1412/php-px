<?php
// 学员「我的合同」：查看机构发起的培训合同，待签署的可直接进入签署页
require_once __DIR__ . '/../auth.php';
require_student_login();
require_once __DIR__ . '/../lib/contract.php';
$stu = current_student();
$pdo = db();

// 会话里只有 id/姓名/手机号，未成年判定与监护人展示都要用完整档案（birthday / guardian_*）
$qs = $pdo->prepare("SELECT id, name, phone, birthday, guardian_name, guardian_relation, guardian_phone FROM student WHERE id=?");
$qs->execute([(int)($stu['id'] ?? 0)]);
$me = $qs->fetch();
if (!is_array($me)) $me = ['id' => (int)($stu['id'] ?? 0), 'name' => '', 'phone' => '', 'birthday' => '', 'guardian_name' => '', 'guardian_relation' => '', 'guardian_phone' => ''];

// 学员端只展示与自己业务相关的合同：作废的排到最后（仍可见，便于回查），
// 其余按「生效中 → 待签 → 已到期」的优先级排序，避免最新一条作废合同顶在首行。
$stmt = $pdo->prepare("SELECT * FROM contract WHERE student_id=?
    ORDER BY CASE WHEN status=3 THEN 3 WHEN status=0 THEN 1 WHEN status=1 THEN 2 ELSE 0 END ASC, id DESC");
$stmt->execute([$stu['id']]);
$list = $stmt->fetchAll();

$statusMap = contract_status_map();
$todoCnt = 0;
foreach ($list as $c) {
    if ((int)$c['status'] === 0 && !contract_expired($c)) $todoCnt++;
}

require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>我的合同<?= $todoCnt > 0 ? '（待签署 ' . $todoCnt . '）' : '' ?><?php if (student_is_minor($me)): ?><span class="badge orange" style="font-size:12px;margin-left:8px">未成年·需监护人签署</span><?php endif; ?></h2>
    <?= msg_html('student.contract') ?>

    <?php if (student_is_minor($me)): ?>
    <div class="msg info">
        <?php $gTx = guardian_text($me); ?>
        <?php if ($gTx !== ''): ?>
            机构登记的监护人：<b><?= xclean($gTx) ?></b>，合同将由此监护人代为签署。信息有误请联系机构修改。
        <?php else: ?>
            你还未成年，签合同需要监护人代为签署。档案里还没有监护人信息，请联系机构在「学员管理」中补充监护人姓名与电话。
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('student/index.php') ?>">中心首页</a>
        <a href="<?= site_url('student/my_finance.php') ?>">缴费记录</a>
        <a href="<?= site_url('student/my_notice.php') ?>">站内通知</a>
    </div>

    <div class="table-wrap"><table class="grid">
        <tr>
            <th style="width:150px">合同编号</th>
            <th>合同名称</th>
            <th style="width:130px">费用 / 课时</th>
            <th style="width:110px">状态</th>
            <th style="width:150px">发起时间</th>
            <th style="width:150px">签署时间</th>
            <th style="width:110px">操作</th>
        </tr>
        <?php if (!$list): ?>
            <tr><td colspan="7" style="color:#999;text-align:center">暂无合同，机构发起后会显示在这里</td></tr>
        <?php else: foreach ($list as $c):
            $cst = (int)$c['status'];
            $link = contract_url((string)$c['token']);
            $needSign = $cst === 0 && !contract_expired($c);
        ?>
            <tr class="<?= $needSign ? 'hl-yellow' : '' ?>">
                <td><?= xclean($c['no']) ?></td>
                <td><?= xclean($c['title']) ?>
                    <?php if ((int)($c['is_minor'] ?? 0) === 1): ?><span class="badge orange">未成年·需监护人签署</span><?php endif; ?></td>
                <td><?= $c['amount'] > 0 ? '¥' . number_format((float)$c['amount'], 2) : '—' ?> / <?= (int)$c['total_lesson'] ?>课时</td>
                <td><?php $cs = contract_state($c); ?><span class="badge <?= $cs['cls'] ?>"><?= xclean($cs['text']) ?></span></td>
                <td><?= xclean($c['created_at']) ?></td>
                <td><?= $c['sign_time'] !== '' ? xclean($c['sign_time']) : '—' ?></td>
                <td class="nowrap">
                    <?php if ($needSign): ?>
                        <a class="btn small" href="<?= xclean($link) ?>"><?= (int)($c['is_minor'] ?? 0) === 1 ? '监护人签署' : '去签署' ?></a>
                    <?php else: ?>
                        <a class="btn small gray" href="<?= xclean($link) ?>">查看</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>

    <p style="color:#888;font-size:12px;margin-top:10px">
        合同由机构发起。未满 18 周岁的学员，合同由监护人（法定代理人）代为阅读并签署；签署后进入「待甲方签署」，
        机构经办人签名并加盖公章后合同正式生效，可下载或打印留存。
    </p>
</div>
<?php require __DIR__ . '/footer.php'; ?>