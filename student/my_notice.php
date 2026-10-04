<?php
// 学员站内通知列表 - 支持标记已读
require_once __DIR__ . '/../auth.php';
require_student_login();
$stu = current_student();
$pdo = db();

// ---------- GET 快速操作 ----------
// 必须在 require header.php（会立即输出 HTML）之前完成跳转，
// 否则 header() 会报「Cannot modify header information - headers already sent」。
if (($_GET['act'] ?? '') === 'read' && isset($_GET['id'])) {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $nid = (int)$_GET['id'];
    // 严格校验归属：必须属于当前学员
    $stmt = $pdo->prepare("UPDATE notice_user SET is_read=1 WHERE id=? AND student_id=?");
    $stmt->execute([$nid, $stu['id']]);
    header('Location: ' . site_url('student/my_notice.php'));
    exit;
}
if (($_GET['act'] ?? '') === 'readall') {
    csrf_check_get();   // 统一 GET CSRF 强校验
    $stmt = $pdo->prepare("UPDATE notice_user SET is_read=1 WHERE student_id=? AND is_read=0");
    $stmt->execute([$stu['id']]);
    header('Location: ' . site_url('student/my_notice.php'));
    exit;
}

require __DIR__ . '/header.php';

// 取通知列表，最新在前
$stmt = $pdo->prepare("SELECT * FROM notice_user WHERE student_id=? ORDER BY is_read ASC, created_at DESC");
$stmt->execute([$stu['id']]);
$list = $stmt->fetchAll();

$unread = $pdo->prepare("SELECT COUNT(*) FROM notice_user WHERE student_id=? AND is_read=0");
$unread->execute([$stu['id']]);
$unreadCnt = (int)$unread->fetchColumn();

// 弹窗数据：通知内容 + 标记已读地址
$noticeData = [];
foreach ($list as $n) {
    $noticeData[(int)$n['id']] = [
        'title'   => $n['title'],
        'content' => $n['content'],
        'time'    => $n['created_at'],
        'read'    => (int)$n['is_read'] === 1,
        'readUrl' => site_url('student/my_notice.php?act=read&id=' . (int)$n['id'] . '&csrf_token=' . csrf_token()),
    ];
}
?>
<div class="card">
    <h2>站内通知（未读 <?= $unreadCnt ?>）</h2>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('student/index.php') ?>">首页</a>
        <a href="<?= site_url('student/my_schedule.php') ?>">我的课表</a>
        <a href="<?= site_url('student/my_finance.php') ?>">缴费/课时记录</a>
    </div>
    <?php if ($unreadCnt > 0): ?>
    <div class="btnbar"><a href="<?= site_url('student/my_notice.php?act=readall&csrf_token=' . csrf_token()) ?>" class="btn small gray">全部标记已读</a></div>
    <?php endif; ?>
    <div class="table-wrap"><table class="grid">
        <tr><th style="width:50px">状态</th><th>标题</th><th>内容摘要</th><th style="width:160px">时间</th><th style="width:80px">操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="5" style="color:#999;text-align:center">暂无通知</td></tr>
        <?php else: foreach ($list as $n): ?>
            <tr class="<?= $n['is_read']==0?'hl-yellow':'' ?>">
                <td class="text-center"><?= $n['is_read']==0?'<span class="badge red">未读</span>':'<span class="badge gray">已读</span>' ?></td>
                <td><a href="javascript:void(0)" onclick="openNotice(<?= (int)$n['id'] ?>)"><strong><?= xclean($n['title']) ?></strong></a></td>
                <td><?= xclean(mb_substr($n['content'],0,40,'UTF-8')) ?>…</td>
                <td><?= xclean($n['created_at']) ?></td>
                <td><button class="small" onclick="openNotice(<?= (int)$n['id'] ?>)">查看</button></td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>

<!-- 通知详情弹窗 -->
<div class="modal-mask" id="noticeModal" onclick="if(event.target===this)closeNotice()">
    <div class="modal-box">
        <span class="close" onclick="closeNotice()">×</span>
        <h3 id="noticeTitle"></h3>
        <div id="noticeTime" style="color:#999;font-size:12px;margin-bottom:8px;"></div>
        <div id="noticeContent" style="word-break:break-all;line-height:1.8"></div>
        <div class="btnbar" id="noticeActions" style="border-top:1px solid #eee;padding-top:8px;margin-top:12px">
            <button class="gray" onclick="closeNotice()">关闭</button>
        </div>
    </div>
</div>
<script>
var noticeData = <?= json_encode($noticeData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function esc(s) {
    if (s == null) s = '';
    return String(s).replace(/[&<>"']/g, function(c) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
}
function openNotice(id) {
    var d = noticeData[id];
    if (!d) { alert('通知不存在'); return; }
    document.getElementById('noticeTitle').innerText = d.title;
    document.getElementById('noticeTime').innerText = '时间：' + d.time;
    document.getElementById('noticeContent').innerHTML = esc(d.content).replace(/\n/g, '<br>');
    // 未读时在弹窗内提供"标记已读"
    var acts = document.getElementById('noticeActions');
    acts.innerHTML = '<button class="gray" onclick="closeNotice()">关闭</button>';
    if (!d.read) {
        var a = document.createElement('a');
        a.href = d.readUrl;
        a.innerHTML = '<button>标记已读</button>';
        acts.appendChild(a);
    }
    document.getElementById('noticeModal').classList.add('show');
}
function closeNotice() {
    document.getElementById('noticeModal').classList.remove('show');
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
