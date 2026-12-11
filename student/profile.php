<?php
// 学员个人资料 + 修改密码
require_once __DIR__ . '/header.php';
$stu = current_student();
$pdo = db();

// 读取学员完整资料
$stmt = $pdo->prepare("SELECT name, phone, email, remain_lesson, created_at, gender, birthday, level, guardian_name, guardian_relation, guardian_phone FROM student WHERE id=?");
$stmt->execute([$stu['id']]);
$info = $stmt->fetch();
// ⚠️ 会话里的学员 id 可能已不存在（账号被删/被清理）：fetch() 返回 false。
//    此处必须收敛成空数组 —— 否则 $info['x'] 取到 null，传给带类型的档案函数会
//    **致命 TypeError → 整页 500**（本项目实测踩过），而本应只是「资料读不到」。
//    profile_fields_html() / 各 *_html() 对缺键均已按「未设置」处理。
if (!is_array($info)) $info = [];
$info += ['name'=>'', 'phone'=>'', 'email'=>'', 'remain_lesson'=>0, 'created_at'=>'',
          'gender'=>GENDER_UNKNOWN, 'birthday'=>'', 'level'=>'',
          'guardian_name'=>'', 'guardian_relation'=>'', 'guardian_phone'=>''];

?>
<div class="card">
    <h2>个人资料</h2>
<?php /* ⚠️ 本页有两个表单，必须各自只渲染自己的码：见 lib/error.php:msg_html_only() */ ?>
<?= msg_html_only('student.profile', ['infook', 'infoerr', 'infoemail']) ?>
    <table class="grid">
        <tr><th style="width:120px">姓名</th><td><?= xclean($info['name']) ?></td></tr>
        <tr><th>手机号</th><td><?= xclean($info['phone']) ?></td></tr>
        <tr><th>电子邮箱</th><td><?php if (trim((string)$info['email']) !== ''): ?><?= xclean($info['email']) ?>
                <span style="color:#999;font-size:12px;margin-left:8px">用于接收合同、课时与排课通知</span>
            <?php else: ?><span style="color:#999">未登记（暂不接收邮件通知，可在下方填写）</span><?php endif; ?></td></tr>
        <tr><th>性别</th><td><?= gender_html($info['gender']) ?></td></tr>
        <tr><th>出生日期</th><td><?= xclean(birthday_age_text($info['birthday'])) ?><?php if (student_is_minor($info)): ?> <span class="badge orange" style="font-size:12px">未成年</span><?php endif; ?></td></tr>
        <tr><th>级别</th><td><?= level_html($info['level']) ?></td></tr>
        <?php if (student_is_minor($info)): ?>
        <tr><th>监护人</th><td><?php $gTx = guardian_text($info); ?>
                <?= $gTx !== '' ? xclean($gTx) : '<span style="color:#e65100">未登记</span>' ?>
                <span style="color:#999;font-size:12px;margin-left:8px">未成年人签署合同需监护人代签，信息由机构登记，如需修改请联系机构</span></td></tr>
        <?php endif; ?>
        <tr><th>剩余课时</th><td class="hl-green"><?= (int)$info['remain_lesson'] ?></td></tr>
        <tr><th>注册时间</th><td><?= xclean($info['created_at']) ?></td></tr>
    </table>
    <form action="<?= site_url('student/profile_do.php?act=info') ?>" method="post" style="margin-top:12px">
        <?= csrf_field() ?>
        <div class="msg info">姓名与手机号由机构维护，如需修改请联系教练或管理员。</div>
<?= profile_fields_html($info) ?>
<?= email_field_html($info, true) ?>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">保存资料</button></div>
        </div>
    </form>
</div>

<div class="card">
    <h2>修改密码</h2>
<?= msg_html_only('student.profile', ['ok', 'err', 'csrf']) ?>
    <form action="<?= site_url('student/profile_do.php') ?>" method="post" onsubmit="return checkPwd()">
        <?= csrf_field() ?>
        <div class="form-row">
            <label>原密码</label>
            <div class="ctrl"><input type="password" name="old_pwd" id="old_pwd" maxlength="32" required></div>
        </div>
        <div class="form-row">
            <label>新密码</label>
            <div class="ctrl"><input type="password" name="new_pwd" id="new_pwd" maxlength="32" required></div>
        </div>
        <div class="form-row">
            <label>确认新密码</label>
            <div class="ctrl"><input type="password" name="new_pwd2" id="new_pwd2" maxlength="32" required></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">保存</button></div>
        </div>
    </form>
</div>
<script src="<?= site_url('static/js/profile.js') ?>"></script>
<script>
function checkPwd() {
    var o = document.getElementById('old_pwd').value;
    var n = document.getElementById('new_pwd').value;
    var n2 = document.getElementById('new_pwd2').value;
    if (o.length < 6) { alert('原密码至少6位'); return false; }
    if (n.length < 6) { alert('新密码至少6位'); return false; }
    if (n !== n2) { alert('两次新密码不一致'); return false; }
    if (n === o) { alert('新密码不能与原密码相同'); return false; }
    return true;
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
