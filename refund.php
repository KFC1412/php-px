<?php
/**
 * 收费与退费公示（公开页）
 * 明码标价 + 监管账户 + 退费时限 + 投诉渠道，一页说清。
 * 价目从 course 表实时取，后台改价这里自动跟着变，不会出现「墙上价格和系统不一致」。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/legal.php';
$pageTitle = '收费与退费公示 - ' . (site_config('site_name') ?: '羽毛球培训中心');
require __DIR__ . '/header.php';
$L = legal_info();
$courses = [];
try {
    $courses = db()->query("SELECT name, type, price, desc FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY price ASC, id ASC")->fetchAll();
} catch (Throwable $e) { $courses = []; }
?>
<div class="card">
    <h2>收费与退费公示</h2>
    <div class="rel" style="line-height:1.9">
        <?= legal_meta_line() ?><br>
        依据国家体育总局《青少年体育培训行为规范》第十九条、《成都市非学科类校外培训机构预收费监管工作实施细则（试行）》（成文广旅发〔2023〕15号）及《成都市体育发展条例》，本机构实行明码标价，收费项目、标准、监管账户与退费规则公示如下。
    </div>

    <h3>一、收费项目与标准</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:200px">课程</th><th style="width:110px">班型</th><th style="width:120px">单价</th><th>说明</th></tr>
        <?php if ($courses): foreach ($courses as $c): ?>
        <tr>
            <td><?= xclean($c['name']) ?></td>
            <td><?= xclean((string)$c['type']) ?></td>
            <td><?= $c['price'] !== null && (float)$c['price'] > 0 ? xclean(number_format((float)$c['price'], 2)) . ' 元/课时' : '面议' ?></td>
            <td><?= xclean((string)$c['desc']) ?></td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="4" style="color:#999">暂未上架课程，收费标准以现场公示为准。</td></tr>
        <?php endif; ?>
    </table></div>
    <p>上述单价已包含课时费、场地使用费和基础教学器材使用费。<strong>教材、服装、球拍等个人用品由学员自行购置，本机构不强制搭售、不指定购买渠道。</strong></p>
    <p>本机构不在公示项目和标准之外收取资料费、器材费、考级费等任何费用；不向学员及家长售卖资料、书籍、器材等商品，也不强制或变相强制购买。</p>

    <h3>二、一次性收费上限（强制规定）</h3>
    <p>一次性收取的费用<strong>时间跨度不超过 3 个月或 60 课时，且金额不超过人民币 5000 元</strong>。不得以充值、次卡、代管、代存、赠送课时等方式变相突破上述限额。</p>
    <p>按课时收费的，不得早于本课程剩余 20 课时或新课开始前 1 个月收取费用；不得跨学期预收。</p>

    <h3>三、缴费渠道与资金监管</h3>
    <p>培训费须全额缴入预收费监管专用账户，本机构不得使用其他账户或个人账户收款：</p>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:180px">监管账户</th><td><?= xclean(legal_val('account')) ?></td></tr>
        <tr><th>开户银行</th><td><?= xclean(legal_val('bank')) ?></td></tr>
        <tr><th>推荐缴费方式</th><td>"天府通·先学后付"小程序、全国校外教育培训监管与服务综合平台家长端 APP，或直接转入上述监管账户</td></tr>
    </table></div>
    <p><strong>凡是工作人员通过微信、支付宝、现金等个人方式收取培训费，或要求转入非监管账户的，均属违规收费。</strong>请拒绝支付并拨打下方监督电话举报。</p>
    <p>本机构<strong>不使用"培训贷"</strong>，不强制、不诱导学员使用消费贷款，不在收取培训费时捆绑贷款、保险等金融产品或服务。</p>

    <h3>四、票据</h3>
    <p>收款后依法开具发票，发票内容按实际销售情况如实开具。不以收款收据等"白条"代替发票，不以举办者或其他个人名义开具收付款凭证。需要发票的，请在缴费时提供开票信息，本机构在 5 个工作日内开具。</p>

    <h3>五、退费规则与时限</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:200px">情形</th><th style="width:260px">退费计算</th><th style="width:150px">时限</th></tr>
        <tr><td>课程开始前申请退费</td><td>扣除已订购且无法退订的必需费用（器材、住宿、交通等）后，其余全额退还</td><td>5 个工作日内</td></tr>
        <tr><td>课程开始后申请退费</td><td>按已完成课时比例扣除相应费用及上述必需费用，其余退还</td><td>15 个工作日内</td></tr>
        <tr><td>机构原因不能履约（停课、终止经营、迁址致明显不便、擅自转由第三方提供）</td><td>提前一个月告知，剩余费用全额退还</td><td>解除合同后 15 个工作日内</td></tr>
        <tr><td>学员因伤病、残疾不能继续培训</td><td>凭二级以上医疗机构诊断证明，按剩余课时全额退还</td><td>15 个工作日内</td></tr>
        <tr><td>自愿承诺：缴费 7 日内且未消耗课时</td><td>全额退还，不扣任何手续费</td><td>5 个工作日内</td></tr>
    </table></div>
    <p>剩余课时费用 ＝ 课程单价 × 剩余课时。考勤记录是核算依据；本机构无正当理由拒不提供考勤记录的，以学员（家长）主张的课时数为准。</p>
    <p>退费一律<strong>按原支付渠道</strong>退回，不以"转课时""换课程""赠品抵扣"等方式替代退款，不设置不合理的退费门槛。</p>

    <h3>六、退费办理流程</h3>
    <p>① 提出申请：在学员端「我的财务」提交，或到前台填写《退费申请表》，也可电话申请并补交书面材料。</p>
    <p>② 课时核对：本机构在 3 个工作日内完成考勤与剩余课时核对，并向申请人书面告知退费金额与计算方式。</p>
    <p>③ 确认与退款：双方确认金额后，按上表时限退回原支付账户。</p>
    <p>④ 票据处理：已开具发票的，按税务规定办理红冲或退回。</p>
    <p>需要材料：申请人身份证明、缴费凭证、退费申请表（未成年人由监护人办理）。</p>

    <h3>七、价格调整</h3>
    <p>调整收费标准应提前 7 日在本站及办学场所公示，公示期满后执行。<strong>调价不影响已缴费学员已购买的课时</strong>，已购课时按原价格执行至消耗完毕。</p>

    <h3>八、监督与投诉</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:200px">渠道</th><th>联系方式</th></tr>
        <tr><td>本机构投诉电话</td><td><?= xclean(legal_val('complaint')) ?></td></tr>
        <tr><td>主管部门（<?= xclean(legal_val('supervisor', '属地体育行政部门')) ?>）</td><td><?= xclean(legal_val('sv_phone', '12345')) ?></td></tr>
        <tr><td>市场监管投诉举报</td><td>12315</td></tr>
        <tr><td>政务服务热线</td><td>12345</td></tr>
        <tr><td>全国校外教育培训监管与服务综合平台</td><td>可通过"家长端"APP 查询本机构资质、课程与资金监管情况</td></tr>
    </table></div>

    <h3>附：制定依据</h3>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:280px">法律法规 / 政策文件</th><th>对应内容</th></tr>
        <?php foreach (legal_basis() as $b): ?>
        <tr><td><?= xclean($b[0]) ?></td><td><?= xclean($b[1]) ?></td></tr>
        <?php endforeach; ?>
    </table></div>
    <div class="rel" style="margin-top:12px;color:#888;line-height:1.8">
        说明：<?= legal_basis_note() ?>
    </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>