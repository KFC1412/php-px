<?php
// 教练个人资料 - 查看本人信息 + 自助修改性别/出生日期/级别 + 修改密码
// ⚠️ 任职类型（专职/兼职）属于机构内部属性：本页只读展示，只能由管理员在后台设定。
require_once __DIR__ . '/header.php';
$cch = current_coach();
$pdo = db();

$stmt = $pdo->prepare("SELECT name, phone, email, avatar, skill, hour_rate, gender, birthday, level, job_type, status, created_at FROM coach WHERE id=?");
$stmt->execute([$cch['id']]);
$info = $stmt->fetch();
// ⚠️ 会话里的教练 id 可能已不存在（账号被删）：fetch() 返回 false。
//    必须收敛成空数组 —— 否则把 null 传给带类型的档案函数会致命 TypeError → 整页 500。
if (!is_array($info)) $info = [];
$info += ['name'=>'', 'phone'=>'', 'email'=>'', 'avatar'=>'', 'skill'=>'', 'hour_rate'=>0,
          'gender'=>GENDER_UNKNOWN, 'birthday'=>'', 'level'=>'', 'job_type'=>JOB_UNSET,
          'status'=>1, 'created_at'=>''];

$statusMap = [1 => '在职', 2 => '休假', 0 => '停用'];
?>
<div class="card">
    <h2>我的资料</h2>
<?php /* 本页有两个表单，各自只渲染属于自己那几个码：见 lib/error.php:msg_html_only() */ ?>
<?= msg_html_only('coach.profile', ['infook', 'infoerr', 'infoemail']) ?>
    <div style="display:table;width:100%;table-layout:fixed">
        <div style="display:table-cell;width:90px;vertical-align:top">
            <?php if ($info['avatar']): ?>
                <img src="<?= site_url($info['avatar']) ?>" style="width:80px;height:80px;border:1px solid #ddd">
            <?php else: ?>
                <div style="width:80px;height:80px;background:#eee;line-height:80px;text-align:center;color:#999">无图</div>
            <?php endif; ?>
        </div>
        <div style="display:table-cell;vertical-align:top">
            <table class="grid">
                <tr><th style="width:110px">姓名</th><td><?= xclean($info['name']) ?></td>
                    <th style="width:110px">联系电话</th><td><?= xclean($info['phone']) ?></td></tr>
                <tr><th>性别</th><td><?= gender_html($info['gender']) ?></td>
                    <th>出生日期</th><td><?= xclean(birthday_age_text($info['birthday'])) ?></td></tr>
                <tr><th>级别</th><td><?= level_html($info['level']) ?></td>
                    <th>任职类型</th><td><?= coach_job_html($info['job_type']) ?>
                        <span style="color:#999;font-size:12px">（由管理员设定）</span></td></tr>
                <tr><th>擅长项目</th><td><?= xclean($info['skill']) ?></td>
                    <th>课时费单价</th><td><?= (float)$info['hour_rate'] > 0 ? '¥' . number_format((float)$info['hour_rate'], 2) . ' / 课时' : '<span style="color:#999">未设置</span>' ?></td></tr>
                <tr><th>在职状态</th><td><span class="badge <?= [1=>'green',2=>'orange',0=>'gray'][(int)$info['status']] ?? 'gray' ?>"><?= xclean($statusMap[(int)$info['status']] ?? '未知') ?></span></td>
                    <th>加入时间</th><td><?= xclean($info['created_at']) ?></td></tr>
                <tr><th>电子邮箱</th><td colspan="3"><?php if (trim((string)$info['email']) !== ''): ?><?= xclean($info['email']) ?>
                        <span style="color:#999;font-size:12px;margin-left:8px">用于接收排课调整、请假审核等通知</span>
                    <?php else: ?><span style="color:#999">未登记（暂不接收邮件通知，可在下方填写）</span><?php endif; ?></td></tr>
            </table>
        </div>
    </div>
    <form action="<?= site_url('coach/profile_do.php?act=info') ?>" method="post" style="margin-top:12px">
        <?= csrf_field() ?>
        <div class="msg info">姓名、电话、擅长项目、课时费与任职类型由机构维护，如需修改请联系管理员。</div>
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
<?= msg_html_only('coach.profile', ['ok', 'err']) ?>
    <form action="<?= site_url('coach/profile_do.php') ?>" method="post" onsubmit="return checkPwd()">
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
            <div class="ctrl"><button type="submit">保存</button>
            <span style="color:#999;font-size:12px;margin-left:8px">忘记原密码请联系管理员在后台重置</span></div>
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
