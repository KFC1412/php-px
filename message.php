<?php
// 在线留言表单 - 访客提交咨询
require_once __DIR__ . '/config.php';
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>在线留言</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('trial_book.php') ?>">预约体验课</a>
        <a href="<?= site_url('contact.php') ?>">联系方式</a>
        <a href="<?= site_url('course.php') ?>">课程中心</a>
    </div>
<?= msg_html('public.message') ?>
    <form action="<?= site_url('message_do.php') ?>" method="post" onsubmit="return checkForm()">
        <?= csrf_field() ?>
        <div class="form-row">
            <label>姓名</label>
            <div class="ctrl"><input type="text" name="name" id="name" maxlength="20" required></div>
        </div>
        <div class="form-row">
            <label>手机号</label>
            <div class="ctrl"><input type="tel" name="phone" id="phone" maxlength="11" required placeholder="11位手机号"></div>
        </div>
        <div class="form-row">
            <label>留言内容</label>
            <div class="ctrl"><textarea name="content" id="content" maxlength="500" required></textarea></div>
        </div>
        <?php require_once __DIR__ . '/lib/legal.php'; ?>
        <?= legal_consent_field('留言信息仅用于回复本次咨询，处理完毕后按公示期限保存', false) ?>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">提交留言</button></div>
        </div>
    </form>
</div>
<script>
// 前端校验
function checkForm() {
    var n = document.getElementById('name').value.trim();
    var p = document.getElementById('phone').value.trim();
    var c = document.getElementById('content').value.trim();
    if (n.length < 2) { alert('请填写姓名'); return false; }
    if (!/^1[3-9]\d{9}$/.test(p)) { alert('请填写正确的11位手机号'); return false; }
    if (c.length < 5) { alert('留言内容至少5个字'); return false; }
    return true;
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
