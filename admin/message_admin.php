<?php
// 管理员在线留言管理 - 标记已读/回复
require_once __DIR__ . '/header.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';

// 回复表单
if ($act === 'reply' && (int)($_GET['id'] ?? 0) > 0) {
    $id = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT * FROM message WHERE id=?");
    $stmt->execute([$id]);
    $m = $stmt->fetch();
    if (!$m) { echo msg_raw('留言不存在', 'err'); require __DIR__ . '/footer.php'; exit; }
    ?>
    <div class="card">
        <h2>回复留言</h2>
        <table class="grid">
            <tr><th style="width:100px">留言人</th><td><?= xclean($m['name']) ?></td></tr>
            <tr><th>手机号</th><td><?= xclean($m['phone']) ?></td></tr>
            <tr><th>留言内容</th><td><?= nl2br(xclean($m['content'])) ?></td></tr>
            <tr><th>留言时间</th><td><?= xclean($m['created_at']) ?></td></tr>
        </table>
<?= msg_html('admin.message_admin') ?>
        <form action="<?= site_url('admin/message_admin_do.php') ?>" method="post" onsubmit="return checkReply()">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="form-row">
                <label>回复内容</label>
                <div class="ctrl"><textarea name="reply" id="reply" maxlength="500" required><?= xclean($m['reply']) ?></textarea></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存回复</button>
                <a href="<?= site_url('admin/message_admin.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <script>
    function checkReply() {
        var r = document.getElementById('reply').value.trim();
        if (r.length < 2) { alert('回复内容至少2字'); return false; }
        return true;
    }
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 列表
$list = $pdo->query("SELECT * FROM message ORDER BY is_read ASC, id DESC")->fetchAll();
?>
<div class="card">
    <h2>在线留言管理</h2>
<?= msg_html('admin.message_admin') ?>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>留言人</th><th>手机号</th><th>内容</th><th>时间</th><th>状态</th><th>回复</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="8" style="color:#999;text-align:center">暂无留言</td></tr>
        <?php else: foreach ($list as $m): ?>
            <tr class="<?= $m['is_read']==0?'hl-yellow':'' ?>">
                <td><?= (int)$m['id'] ?></td>
                <td><?= xclean($m['name']) ?></td>
                <td><?= xclean($m['phone']) ?></td>
                <td><?= xclean(mb_substr($m['content'],0,30,'UTF-8')) ?>…</td>
                <td><?= xclean($m['created_at']) ?></td>
                <td><?= $m['is_read']==1?'<span class="badge green">已处理</span>':'<span class="badge orange">未处理</span>' ?></td>
                <td><?= $m['reply'] ? xclean(mb_substr($m['reply'],0,20,'UTF-8')) . '…' : '<span style="color:#999">无</span>' ?></td>
                <td>
                    <a href="<?= site_url('admin/message_admin.php?act=reply&id=' . $m['id']) ?>" class="btn small">回复</a>
                    <a href="<?= site_url('admin/message_admin_do.php?act=read&id=' . $m['id'] . '&csrf_token=' . csrf_token()) ?>" class="btn small gray">标记已读</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
