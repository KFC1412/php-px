<?php
// 联系我们
require_once __DIR__ . '/config.php';   // 先加载公共函数库，才能使用 site_config()/site_url()
require_once __DIR__ . '/lib/qr.php';   // 本地二维码（离线生成，不依赖任何在线接口）
$pageTitle = '联系我们 - ' . (site_config('site_name') ?: '阳光羽毛球培训中心');
require __DIR__ . '/header.php';
$_name     = site_config('site_name') ?: '阳光羽毛球培训中心';
$_addr     = site_config('contact_address');
$_phone    = site_config('contact_phone');
$_email    = site_config('contact_email');
$_qq       = site_config('contact_qq');
$_wechat   = site_config('contact_wechat');
$_hours    = site_config('business_hours');
$_slogan   = site_config('site_slogan');

// 机构名片（vCard 3.0）：扫码即可把联系方式存进手机通讯录
// 说明：刻意精简到「扫码后真正有用的字段」，每少一行二维码就少一档版本、更容易扫得出来
// vCard 规范要求 CRLF 换行；文本里的 , 和 ; 属于分隔符，需转义
$vcEsc = function ($v) { return str_replace([',', ';', '\\'], ['\\,', '\\;', '\\\\'], (string)$v); };
$vc = ['BEGIN:VCARD', 'VERSION:3.0', 'FN:' . $vcEsc($_name), 'ORG:' . $vcEsc($_name)];
if ($_phone !== '') { $vc[] = 'TEL;TYPE=VOICE:' . $vcEsc($_phone); }
if ($_email !== '') { $vc[] = 'EMAIL:' . $vcEsc($_email); }
if ($_addr  !== '') { $vc[] = 'ADR;TYPE=WORK:;;' . $vcEsc($_addr) . ';;;;'; }
$vc[] = 'URL:' . site_url('index.php');
$vc[] = 'END:VCARD';
$vcardText = implode("\r\n", $vc) . "\r\n";

$qrBookUrl = site_url('trial_book.php');   // 扫码直达体验课预约
?>
<div class="card">
    <h2>联系我们</h2>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:120px">机构名称</th><td><?= xclean($_name) ?></td></tr>
        <?php if ($_addr !== ''): ?><tr><th>地址</th><td><?= xclean($_addr) ?></td></tr><?php endif; ?>
        <?php if ($_phone !== ''): ?><tr><th>咨询电话</th><td><?= xclean($_phone) ?></td></tr><?php endif; ?>
        <?php if ($_hours !== ''): ?><tr><th>营业时间</th><td><?= xclean($_hours) ?></td></tr><?php endif; ?>
        <?php if ($_email !== ''): ?><tr><th>联系邮箱</th><td><a href="mailto:<?= xclean($_email) ?>"><?= xclean($_email) ?></a></td></tr><?php endif; ?>
        <?php if ($_qq !== ''): ?><tr><th>客服QQ</th><td><?= xclean($_qq) ?></td></tr><?php endif; ?>
        <?php if ($_wechat !== ''): ?><tr><th>客服微信</th><td><?= xclean($_wechat) ?></td></tr><?php endif; ?>
    </table></div>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('course.php') ?>">课程中心</a>
        <a href="<?= site_url('coach.php') ?>">教练团队</a>
        <a href="<?= site_url('court.php') ?>">场地介绍</a>
    </div>
    <div class="btnbar">
        <a href="<?= site_url('trial_book.php') ?>" class="btn">预约体验课</a>
        <a href="<?= site_url('message.php') ?>" class="btn gray">在线留言</a>
    </div>
</div>

<!-- 扫码联系：二维码全部本地生成（lib/qr.php 内嵌 SVG），无任何在线接口 -->
<div class="card">
    <h2>扫码联系我们</h2>
    <div class="contact-qr">
        <div class="qr-cell">
            <?= qr_svg($vcardText, ['size' => 160, 'margin' => 2, 'alt' => $_name . ' 联系方式二维码']) ?>
            <div class="qr-cap">扫码存名片<br><span style="color:#aaa">（含电话/地址/邮箱）</span></div>
        </div>
        <div class="qr-cell">
            <?= qr_svg($qrBookUrl, ['size' => 160, 'margin' => 2, 'alt' => '体验课预约二维码']) ?>
            <div class="qr-cap">扫码预约体验课<br><span style="color:#aaa">（直达预约表单）</span></div>
        </div>
        <?php if ($_wechat !== ''): ?>
        <div class="qr-cell">
            <?= qr_svg($_wechat, ['size' => 160, 'margin' => 2, 'alt' => '客服微信号二维码']) ?>
            <div class="qr-cap">扫码复制微信号<br><span style="color:#aaa"><?= xclean($_wechat) ?></span></div>
        </div>
        <?php endif; ?>
    </div>
    <div class="rel">
        <b>说明：</b>二维码由本站服务端本地生成（矢量图），可放大打印用于海报、宣传单；手机上长按/截图即可保存。
    </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
