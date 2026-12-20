<?php
// 预收费监管台账（四川·成都）：总览 + 逐笔流水 + 上限配置
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/supervise.php';
$pdo = db();
$pageTitle = '监管台账';

$cfg = sup_config();
$ov = sup_overview($pdo);

$typeMap = [1 => '存入', 2 => '核销支出', 3 => '退款划出'];
$rows = $pdo->query("SELECT f.*, s.name AS stu_name, c.no AS ct_no
                     FROM supervise_flow f
                     LEFT JOIN student s ON f.student_id = s.id
                     LEFT JOIN contract c ON f.contract_id = c.id
                     ORDER BY f.happen_at DESC, f.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);

// 合同维度汇总：合同金额 vs 已存入 vs 已核销/退款 vs 未消课时
$byContract = $pdo->query("SELECT c.id, c.no, c.amount, c.total_lesson, c.status, s.name AS stu_name,
        COALESCE(f.tin,0) tin, COALESCE(f.tout,0) tout, COALESCE(f.trefund,0) trefund,
        COALESCE(u.used,0) used
    FROM contract c
    LEFT JOIN student s ON c.student_id = s.id
    LEFT JOIN (SELECT contract_id, SUM(CASE WHEN type=1 THEN amount END) tin,
                      SUM(CASE WHEN type=2 THEN amount END) tout,
                      SUM(CASE WHEN type=3 THEN amount END) trefund
               FROM supervise_flow GROUP BY contract_id) f ON f.contract_id = c.id
    LEFT JOIN (SELECT contract_id, -SUM(change_num) used FROM lesson_log
               WHERE contract_id>0 AND type='上课消耗' GROUP BY contract_id) u ON u.contract_id = c.id
    WHERE c.deleted_at=''
    ORDER BY c.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);

$contracts = $pdo->query("SELECT c.id, c.no, c.amount, c.total_lesson, s.name AS stu_name
                          FROM contract c LEFT JOIN student s ON c.student_id = s.id
                          WHERE c.status IN (1,2) AND c.deleted_at=''
                          ORDER BY c.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);

// 内控对账：台账「已存入」应当等于合同「已收净额」（缴费 − 退费）。
$recon = $pdo->query("SELECT c.id, c.no, s.name AS stu_name, c.amount, c.status,
        COALESCE((SELECT SUM(CASE WHEN type='缴费' THEN amount ELSE -amount END) FROM finance WHERE contract_id=c.id),0) AS fnet,
        COALESCE((SELECT SUM(amount) FROM supervise_flow WHERE contract_id=c.id AND type=1),0) AS stin
    FROM contract c LEFT JOIN student s ON s.id = c.student_id
    WHERE c.status IN (1,2) AND c.deleted_at=''
    ORDER BY c.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
// 分两档计数（2026-12-18 起）：
//   红「不一致」= 台账多于财务已收 —— 真账务差异，必须核对（记错合同/重复记账）；
//   橙「待补记」= 台账少于财务已收 —— 多为缴费自动入账上线前的历史流水，补记即可，不是错误。
$reconBad = 0; $reconTodo = 0;
foreach ($recon as $rc) {
    $d = (float)$rc['stin'] - (float)$rc['fnet'];
    if ($d > 0.01) $reconBad++;
    elseif ($d < -0.01) $reconTodo++;
}
?>
<div class="card">
    <h2>预收费监管台账</h2>
<?= msg_html('admin.supervise') ?>
    <div class="msg info">
        口径（四川·成都）：单次收费不超过 <b><?= (int)$cfg['month_max'] ?> 个月</b>或 <b><?= (int)$cfg['lesson_max'] ?> 课时</b>、
        金额不超过 <b>¥<?= number_format($cfg['amount_max'], 2) ?></b>；合同发起时会自动拦截超限，并提示改为分期或缩短周期。<br>
        本台账只记「钱在哪」：<b>存入</b>（合同款进监管账户）、<b>核销支出</b>（按已消课时拨付）、<b>退款划出</b>（退还给学员）。金额一律填正数，方向由类型决定。
    </div>

    <div class="stat-row">
        <div class="stat-cell" style="width:25%"><div class="stat-box green"><div class="num">¥<?= number_format($ov['balance'], 2) ?></div><div class="lbl">监管账户余额</div></div>
            <div class="stat-foot">存入 ¥<?= number_format($ov['in'], 2) ?> − 支出/退款 ¥<?= number_format($ov['out'], 2) ?></div></div>
        <div class="stat-cell" style="width:25%"><div class="stat-box"><div class="num">¥<?= number_format($ov['in'], 2) ?></div><div class="lbl">累计存入</div></div></div>
        <div class="stat-cell" style="width:25%"><div class="stat-box"><div class="num">¥<?= number_format($ov['out'], 2) ?></div><div class="lbl">累计支出 / 退款</div></div></div>
        <div class="stat-cell" style="width:25%"><div class="stat-box orange"><div class="num"><?= (int)$ov['pending_lesson'] ?></div><div class="lbl">生效合同未消课时</div></div>
            <div class="stat-foot">这些课时对应的钱应仍在监管账户内</div></div>
    </div>

    <h3>记一笔</h3>
    <form action="<?= site_url('admin/supervise_do.php') ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="add">
        <div class="form-row">
            <label>关联合同</label>
            <div class="ctrl"><select name="contract_id">
                <option value="0">— 不关联合同（仅记账） —</option>
                <?php foreach ($contracts as $c): ?>
                    <option value="<?= (int)$c['id'] ?>"><?= xclean((string)$c['no']) ?> · <?= xclean((string)$c['stu_name']) ?>
                        · ¥<?= number_format((float)$c['amount'], 2) ?> / <?= (int)$c['total_lesson'] ?> 课时</option>
                <?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row">
            <label>类型</label>
            <div class="ctrl"><select name="type">
                <?php foreach ($typeMap as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row">
            <label>金额 / 日期</label>
            <div class="ctrl">¥<input type="number" step="0.01" min="0.01" name="amount" required style="width:120px;display:inline-block">
                　<input type="date" name="happen_at" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></div>
        </div>
        <div class="form-row">
            <label>账户 / 凭证</label>
            <div class="ctrl"><input type="text" name="account" maxlength="60" placeholder="如：成都银行监管专户 6221****" style="width:240px;display:inline-block">
                　<input type="text" name="voucher" maxlength="60" placeholder="凭证号 / 流水号" style="width:180px;display:inline-block"></div>
        </div>
        <div class="form-row">
            <label>备注</label>
            <div class="ctrl"><input type="text" name="remark" maxlength="200" placeholder="如：3 月核销 / 学员转学退款"></div>
        </div>
        <div class="form-row"><label></label><div class="ctrl"><button type="submit">记账</button></div></div>
    </form>
</div>

<div class="card">
    <h2>合同监管余额</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>合同号</th><th>学员</th><th>合同金额</th><th>已存入</th><th>已支出/退款</th><th>监管余额</th><th>课时（已用/总）</th><th>状态</th></tr>
        <?php if (!$byContract): ?><tr><td colspan="8" style="color:#999;text-align:center">暂无合同</td></tr>
        <?php else: foreach ($byContract as $c):
            $bal = (float)$c['tin'] - (float)$c['tout'] - (float)$c['trefund']; ?>
        <tr>
            <td><?= xclean((string)$c['no']) ?></td>
            <td><?= xclean((string)$c['stu_name']) ?></td>
            <td>¥<?= number_format((float)$c['amount'], 2) ?></td>
            <td>¥<?= number_format((float)$c['tin'], 2) ?></td>
            <td>¥<?= number_format((float)$c['tout'] + (float)$c['trefund'], 2) ?></td>
            <td class="<?= $bal < 0 ? 'hl-red' : 'hl-green' ?>"><b>¥<?= number_format($bal, 2) ?></b></td>
            <td><?= (int)$c['used'] ?> / <?= (int)$c['total_lesson'] ?></td>
            <td><?= [0 => '待签', 1 => '待确认', 2 => '已生效', 3 => '已作废'][(int)$c['status']] ?? '—' ?></td>
        </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>台账与财务对账<?php
        if ($reconBad > 0)   echo ' <span class="badge red">' . $reconBad . ' 份不一致</span>';
        if ($reconTodo > 0)  echo ' <span class="badge orange">' . $reconTodo . ' 份待补记</span>';
        if (!$reconBad && !$reconTodo) echo ' <span class="badge green">全部一致</span>';
    ?></h2>
    <div class="msg info">
        口径：<b>台账已存入</b>（「存入」流水合计）应当等于 <b>合同已收净额</b>（财务里的缴费 − 退费）。
        缴费录入时已<b>自动记入台账</b>、退费自动冲减（2026-12-18 起），正常业务下两者自动相等。<br>
        <b style="color:#e65100">橙色「待补记」</b>：台账少于财务已收 —— 多为自动入账上线前的历史缴费，到下方「记一笔」补记即可，不是账务错误。<br>
        <b style="color:#c62828">红色「不一致」</b>：台账多于财务已收 —— 真账务差异，需核对是否记错合同或重复记账。
    </div>
    <div class="table-wrap"><table class="grid">
        <tr><th>合同号</th><th>学员</th><th>合同金额</th><th>合同已收净额</th><th>台账已存入</th><th>差额</th><th>状态</th><th>结论</th></tr>
        <?php if (!$recon): ?><tr><td colspan="8" style="color:#999;text-align:center">暂无生效合同</td></tr>
        <?php else: foreach ($recon as $rc):
            $fnet = (float)$rc['fnet'];
            $stin = (float)$rc['stin'];
            $diff = $stin - $fnet;
            // 三档状态：一致 / 待补记（未记账·记账不全）/ 不一致（台账多记）
            if (abs($diff) <= 0.01) {
                $stKey = 'ok'; $stTxt = '一致'; $concl = '一致';
            } elseif ($stin <= 0.01) {
                $stKey = 'todo'; $stTxt = '未记账'; $concl = '缴费未入台账（多为自动入账上线前的历史流水），请补记';
            } elseif ($diff < -0.01) {
                $stKey = 'todo'; $stTxt = '记账不全'; $concl = '台账少于财务已收，请补记差额 ¥' . number_format(-$diff, 2);
            } else {
                $stKey = 'bad'; $stTxt = '台账多记'; $concl = '台账多于财务已收，需核对是否记错合同或重复记账';
            }
            $rowBg = $stKey === 'bad' ? ' style="background:#fff5f5"' : ($stKey === 'todo' ? ' style="background:#fffaf0"' : '');
            $badge = $stKey === 'ok' ? 'green' : ($stKey === 'todo' ? 'orange' : 'red');
        ?>
        <tr<?= $rowBg ?>>
            <td><a href="<?= site_url('admin/contract_view.php?id=' . (int)$rc['id']) ?>"><?= xclean((string)$rc['no']) ?></a></td>
            <td><?= xclean((string)$rc['stu_name']) ?></td>
            <td>¥<?= number_format((float)$rc['amount'], 2) ?></td>
            <td>¥<?= number_format($fnet, 2) ?></td>
            <td>¥<?= number_format($stin, 2) ?></td>
            <td class="<?= abs($diff) > 0.01 ? 'hl-red' : 'hl-green' ?>"><b><?= ($diff > 0 ? '+' : '') . number_format($diff, 2) ?></b></td>
            <td><span class="badge <?= $badge ?>"><?= $stTxt ?></span></td>
            <td><?= xclean($concl) ?></td>
        </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>流水明细（最近 200 条）</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th>发生日</th><th>类型</th><th>学员</th><th>合同</th><th>金额</th><th>账户</th><th>凭证</th><th>备注</th><th>记账人</th></tr>
        <?php if (!$rows): ?><tr><td colspan="9" style="color:#999;text-align:center">暂无流水</td></tr>
        <?php else: foreach ($rows as $r): ?>
        <tr>
            <td><?= xclean((string)$r['happen_at']) ?></td>
            <td><?php $t = (int)$r['type']; echo $t === 1 ? '<span class="badge green">存入</span>' : ($t === 2 ? '<span class="badge blue">核销支出</span>' : '<span class="badge orange">退款划出</span>'); ?></td>
            <td><?= xclean((string)($r['stu_name'] ?? '')) ?: '—' ?></td>
            <td><?= xclean((string)($r['ct_no'] ?? '')) ?: '—' ?></td>
            <td class="<?= $t === 1 ? 'hl-green' : 'hl-red' ?>">¥<?= number_format((float)$r['amount'], 2) ?></td>
            <td><?= xclean((string)$r['account']) ?: '—' ?></td>
            <td><?= xclean((string)$r['voucher']) ?: '—' ?></td>
            <td><?= xclean((string)$r['remark']) ?: '—' ?></td>
            <td><?= xclean((string)$r['created_by']) ?></td>
        </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<div class="card">
    <h2>监管上限（政策口径）</h2>
    <form action="<?= site_url('admin/supervise_do.php') ?>" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="cfg">
        <div class="form-row"><label>单次课时上限</label><div class="ctrl">
            <input type="number" name="sup_lesson_max" min="1" max="500" value="<?= (int)$cfg['lesson_max'] ?>" style="width:100px"> 课时</div></div>
        <div class="form-row"><label>单次期限上限</label><div class="ctrl">
            <input type="number" name="sup_month_max" min="1" max="36" value="<?= (int)$cfg['month_max'] ?>" style="width:100px"> 个月</div></div>
        <div class="form-row"><label>单次金额上限</label><div class="ctrl">
            <input type="number" name="sup_amount_max" step="1" min="100" max="1000000" value="<?= (int)$cfg['amount_max'] ?>" style="width:120px"> 元</div></div>
        <div class="form-row"><label>监管账户</label><div class="ctrl">
            <input type="text" name="sup_account" maxlength="100" value="<?= xclean($cfg['account']) ?>" placeholder="开户行 + 账号后四位，公示页会用到"></div></div>
        <div class="form-row"><label></label><div class="ctrl"><button type="submit">保存上限</button></div></div>
    </form>
</div>
<?php require __DIR__ . '/footer.php'; ?>