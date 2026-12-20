<?php
// 体验课预约表单 - 访客提交体验课预约
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/qr.php';   // 本地二维码（离线生成）
$pdo = db();
$courses = $pdo->query("SELECT id,name FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY id ASC")->fetchAll();
// 从课程页/首页点「预约体验」进来时预选该课程
$preCourse = (int)($_GET['course_id'] ?? 0);

// 分享二维码：地址由 qr.php?t=share&cid=N 按同一规则生成（带课程时扫码后自动选中该课程）
$qrShareName = '';
foreach ($courses as $c) {
    if ((int)$c['id'] === $preCourse) { $qrShareName = (string)$c['name']; break; }
}
require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>体验课预约</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('course.php') ?>">课程中心</a>
        <a href="<?= site_url('coach.php') ?>">教练团队</a>
        <a href="<?= site_url('court.php') ?>">场地介绍</a>
        <a href="<?= site_url('message.php') ?>">在线咨询</a>
    </div>
<?= msg_html('public.trial_book') ?>
    <form action="<?= site_url('trial_book_do.php') ?>" method="post" onsubmit="return checkForm()">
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
            <label>意向课程</label>
            <div class="ctrl">
                <select name="course_id">
                    <option value="">不限</option>
                    <?php foreach ($courses as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= $preCourse===(int)$c['id']?'selected':'' ?>><?= xclean($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="form-row">
            <label>期望时间</label>
            <div class="ctrl"><input type="text" name="book_time" id="book_time" maxlength="50" required placeholder="如：周末上午"></div>
        </div>
        <div class="form-row">
            <label>备注</label>
            <div class="ctrl"><textarea name="remark" id="remark" maxlength="200"></textarea></div>
        </div>
        <?php require_once __DIR__ . '/lib/legal.php'; ?>
        <?= legal_consent_field('体验课预约仅用于联系与安排试听，不会用于营销推送', true) ?>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">提交预约</button></div>
        </div>
    </form>
</div>

<!-- 分享二维码：本地生成（lib/qr.php），可印在海报/宣传单上，家长扫码直接填表 -->
<div class="card">
    <h2>分享预约<?= $qrShareName !== '' ? ' · ' . xclean($qrShareName) : '' ?></h2>
    <div class="qr-row">
        <div class="qr-cell">
            <?php /* 二维码改为按需图片（qr.php），页面不再等二维码计算 */ ?>
            <img class="qr-img" src="<?= site_url('qr.php?t=share' . ($preCourse > 0 ? '&cid=' . (int)$preCourse : '')) ?>"
                 width="170" height="170" alt="体验课预约二维码">
            <div class="qr-cap">
                扫码打开预约表单<br>
                <span style="color:#aaa"><?= $qrShareName !== '' ? '（已预选「' . xclean($qrShareName) . '」）' : '（可自选课程）' ?></span>
            </div>
        </div>
    </div>
    <div class="rel">
        <b>用途：</b>把此二维码印在海报、宣传单或张贴在前台，家长/学员扫码即可填写预约，无需手动输入网址。
    </div>
</div>
<script>
function checkForm() {
    var n = document.getElementById('name').value.trim();
    var p = document.getElementById('phone').value.trim();
    var t = document.getElementById('book_time').value.trim();
    if (n.length < 2) { alert('请填写姓名'); return false; }
    if (!/^1[3-9]\d{9}$/.test(p)) { alert('请填写正确的11位手机号'); return false; }
    if (t.length < 2) { alert('请填写期望时间'); return false; }
    return true;
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
