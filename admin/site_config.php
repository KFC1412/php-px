<?php
// 网站基础信息配置 - 站点名称、联系方式、SEO、备案号等
$pageTitle = '网站基础信息';
require __DIR__ . '/header.php';
$pdo = db();

// 取所有配置项
$rows = $pdo->query("SELECT skey, sval, remark FROM web_setting ORDER BY id ASC")->fetchAll();
$cfg = [];
foreach ($rows as $r) $cfg[$r['skey']] = $r;
?>
<div class="card">
    <h2>网站基础信息配置</h2>
<?= msg_html('admin.site_config') ?>
    <div class="msg info">配置项保存后立即生效，前台所有页面将自动使用此处配置的内容。</div>
    <form action="<?= site_url('admin/site_config_do.php') ?>" method="post">
        <?= csrf_field() ?>
        <table class="grid">
            <tr><th style="width:160px">网站名称<span class="red">*</span></th>
                <td><input type="text" name="site_name" value="<?= xclean($cfg['site_name']['sval'] ?? '') ?>" maxlength="50" style="width:80%">
                    <div class="hint"><?= xclean($cfg['site_name']['remark'] ?? '前台标题/Logo文字') ?></div></td></tr>
            <tr><th>网站标语</th>
                <td><input type="text" name="site_slogan" value="<?= xclean($cfg['site_slogan']['sval'] ?? '') ?>" maxlength="100" style="width:80%">
                    <div class="hint"><?= xclean($cfg['site_slogan']['remark'] ?? '') ?></div></td></tr>
            <tr><th>SEO关键词</th>
                <td><input type="text" name="site_keywords" value="<?= xclean($cfg['site_keywords']['sval'] ?? '') ?>" maxlength="200" style="width:80%">
                    <div class="hint"><?= xclean($cfg['site_keywords']['remark'] ?? '') ?></div></td></tr>
            <tr><th>SEO描述</th>
                <td><textarea name="site_description" rows="2" style="width:80%"><?= xclean($cfg['site_description']['sval'] ?? '') ?></textarea>
                    <div class="hint"><?= xclean($cfg['site_description']['remark'] ?? '') ?></div></td></tr>
            <tr><th>Logo图片URL</th>
                <td><input type="text" name="logo_url" value="<?= xclean($cfg['logo_url']['sval'] ?? '') ?>" maxlength="255" style="width:80%" placeholder="留空则使用文字Logo">
                    <div class="hint"><?= xclean($cfg['logo_url']['remark'] ?? '') ?></div></td></tr>
            <tr><th>咨询电话</th>
                <td><input type="text" name="contact_phone" value="<?= xclean($cfg['contact_phone']['sval'] ?? '') ?>" maxlength="30" style="width:50%">
                    <div class="hint"><?= xclean($cfg['contact_phone']['remark'] ?? '') ?></div></td></tr>
            <tr><th>联系邮箱</th>
                <td><input type="email" name="contact_email" value="<?= xclean($cfg['contact_email']['sval'] ?? '') ?>" maxlength="50" style="width:50%">
                    <div class="hint"><?= xclean($cfg['contact_email']['remark'] ?? '') ?></div></td></tr>
            <tr><th>客服QQ</th>
                <td><input type="text" name="contact_qq" value="<?= xclean($cfg['contact_qq']['sval'] ?? '') ?>" maxlength="20" style="width:50%">
                    <div class="hint"><?= xclean($cfg['contact_qq']['remark'] ?? '') ?></div></td></tr>
            <tr><th>客服微信</th>
                <td><input type="text" name="contact_wechat" value="<?= xclean($cfg['contact_wechat']['sval'] ?? '') ?>" maxlength="30" style="width:50%">
                    <div class="hint"><?= xclean($cfg['contact_wechat']['remark'] ?? '') ?></div></td></tr>
            <tr><th>机构地址</th>
                <td><input type="text" name="contact_address" value="<?= xclean($cfg['contact_address']['sval'] ?? '') ?>" maxlength="200" style="width:80%">
                    <div class="hint"><?= xclean($cfg['contact_address']['remark'] ?? '') ?></div></td></tr>
            <tr><th>营业时间</th>
                <td><input type="text" name="business_hours" value="<?= xclean($cfg['business_hours']['sval'] ?? '') ?>" maxlength="100" style="width:50%">
                    <div class="hint"><?= xclean($cfg['business_hours']['remark'] ?? '') ?></div></td></tr>
            <tr><th>备案号</th>
                <td><input type="text" name="icp" value="<?= xclean($cfg['icp']['sval'] ?? '') ?>" maxlength="50" style="width:50%" placeholder="如 沪ICP备XXXX号">
                    <div class="hint"><?= xclean($cfg['icp']['remark'] ?? '') ?></div></td></tr>
            <tr><th>页脚版权</th>
                <td><textarea name="copyright" rows="2" style="width:80%"><?= xclean($cfg['copyright']['sval'] ?? '') ?></textarea>
                    <div class="hint"><?= xclean($cfg['copyright']['remark'] ?? '') ?></div></td></tr>
        </table>
        <div class="btnbar">
            <button type="submit">保存配置</button>
            <a href="<?= site_url('admin/site_config.php') ?>" class="btn gray">重置</a>
        </div>
    </form>
</div>

<div class="card" id="legal">
    <h2>资质与合规公示（四川·成都）</h2>
    <div class="msg info">
        这几项会同时出现在<strong>合同正文、用户服务协议、收费与退费公示、页脚公示</strong>四处，改这里就行，不必再逐个页面改。
        未填写的项在页面上显示为「未公示」——监管检查时缺项一目了然，请务必填全。
    </div>
    <form action="<?= site_url('admin/site_config_do.php') ?>" method="post">
        <?= csrf_field() ?>
        <table class="grid">
            <tr><th style="width:200px">办学许可证编号</th>
                <td><input type="text" name="legal_license" value="<?= xclean($cfg['legal_license']['sval'] ?? '') ?>" maxlength="60" style="width:60%" placeholder="如 教民151010470000xxx 号">
                    <div class="hint">体育类非学科培训须取得县级体育部门同意设立意见并办理办学许可</div></td></tr>
            <tr><th>统一社会信用代码</th>
                <td><input type="text" name="legal_credit_code" value="<?= xclean($cfg['legal_credit_code']['sval'] ?? '') ?>" maxlength="30" style="width:40%" placeholder="18 位">
                    <div class="hint">营业执照或民办非企业单位登记证书上的代码</div></td></tr>
            <tr><th>法定代表人</th>
                <td><input type="text" name="legal_rep" value="<?= xclean($cfg['legal_rep']['sval'] ?? '') ?>" maxlength="30" style="width:30%"></td></tr>
            <tr><th>主管部门</th>
                <td><input type="text" name="legal_supervisor" value="<?= xclean($cfg['legal_supervisor']['sval'] ?? '') ?>" maxlength="80" style="width:60%" placeholder="如 成都市××区文化体育和旅游局">
                    <div class="hint">体育类培训机构由体育行政部门主管（属地以区/县为单位）</div></td></tr>
            <tr><th>监督电话</th>
                <td><input type="text" name="legal_supervisor_phone" value="<?= xclean($cfg['legal_supervisor_phone']['sval'] ?? '') ?>" maxlength="40" style="width:40%"></td></tr>
            <tr><th>投诉电话</th>
                <td><input type="text" name="legal_complaint_phone" value="<?= xclean($cfg['legal_complaint_phone']['sval'] ?? '') ?>" maxlength="40" style="width:40%" placeholder="留空则使用咨询电话">
                    <div class="hint">建议同时公示 12315（市场监管）与 12345（政务服务）</div></td></tr>
            <tr><th>预收费监管账户</th>
                <td><input type="text" name="legal_account" value="<?= xclean($cfg['legal_account']['sval'] ?? '') ?>" maxlength="60" style="width:60%" placeholder="监管专用账户账号">
                    <div class="hint">培训费必须进入该账户；微信/支付宝/现金私下收款属违规收费</div></td></tr>
            <tr><th>开户银行</th>
                <td><input type="text" name="legal_bank" value="<?= xclean($cfg['legal_bank']['sval'] ?? '') ?>" maxlength="80" style="width:60%"></td></tr>
            <tr><th>机构责任保险</th>
                <td><input type="text" name="legal_insurance" value="<?= xclean($cfg['legal_insurance']['sval'] ?? '') ?>" maxlength="80" style="width:60%" placeholder="如 中国××财产保险 场所责任险 保单号××">
                    <div class="hint">未成年学员集中培训场所，建议投保场所责任险并公示</div></td></tr>
            <tr><th>协议版本号</th>
                <td><input type="text" name="legal_terms_ver" value="<?= xclean($cfg['legal_terms_ver']['sval'] ?? '') ?>" maxlength="20" style="width:20%" placeholder="v1.0">
                    <div class="hint">协议有实质修改时与生效日期一起更新</div></td></tr>
            <tr><th>协议生效日期</th>
                <td><input type="date" name="legal_terms_date" value="<?= xclean($cfg['legal_terms_date']['sval'] ?? '') ?>" style="width:20%"></td></tr>
        </table>
        <div class="btnbar">
            <button type="submit">保存配置</button>
            <a href="<?= site_url('terms.php') ?>" target="_blank" class="btn gray">预览服务协议</a>
            <a href="<?= site_url('refund.php') ?>" target="_blank" class="btn gray">预览收费公示</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/footer.php'; ?>
