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
<?php require __DIR__ . '/footer.php'; ?>
