<?php
// 管理员场地管理 - 新增/编辑/删除/维护时段
require_once __DIR__ . '/header.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';
$pageTitle = '场地管理';

// 新增/编辑表单
if ($act === 'add' || $act === 'edit') {
    $id = (int)($_GET['id'] ?? 0);
    $court = ['name'=>'','type'=>'室内','status'=>1,'maintain_start'=>'','maintain_end'=>''];
    if ($act === 'edit' && $id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM court WHERE id=?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row) $court = $row;
    }
    ?>
    <div class="card">
        <h2><?= $act === 'add' ? '新增场地' : '编辑场地' ?></h2>
<?= msg_html('admin.court') ?>
        <form action="<?= site_url('admin/court_do.php') ?>" method="post" onsubmit="return checkCourt()">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="<?= $act ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="form-row">
                <label>场地名称</label>
                <div class="ctrl"><input type="text" name="name" id="name" maxlength="20" required value="<?= xclean($court['name']) ?>"></div>
            </div>
            <div class="form-row">
                <label>场地类型</label>
                <div class="ctrl"><select name="type" id="type">
                    <option value="室内" <?= $court['type']==='室内'?'selected':'' ?>>室内</option>
                    <option value="室外" <?= $court['type']==='室外'?'selected':'' ?>>室外</option>
                </select></div>
            </div>
            <div class="form-row">
                <label>状态</label>
                <div class="ctrl"><select name="status" id="status">
                    <option value="1" <?= (int)$court['status']===1?'selected':'' ?>>可用</option>
                    <option value="0" <?= (int)$court['status']===0?'selected':'' ?>>停用</option>
                </select></div>
            </div>
            <div class="form-row">
                <label>维护开始</label>
                <div class="ctrl"><input type="datetime-local" name="maintain_start" value="<?= $court['maintain_start']?date('Y-m-d\TH:i', strtotime($court['maintain_start'])):'' ?>">
                <div style="color:#999;font-size:12px">设置后该时段内排课会被自动拦截</div></div>
            </div>
            <div class="form-row">
                <label>维护结束</label>
                <div class="ctrl"><input type="datetime-local" name="maintain_end" value="<?= $court['maintain_end']?date('Y-m-d\TH:i', strtotime($court['maintain_end'])):'' ?>"></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <a href="<?= site_url('admin/court.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <script>
    function checkCourt() {
        var n = document.getElementById('name').value.trim();
        if (n.length < 1) { alert('请填写场地名称'); return false; }
        return true;
    }
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 列表
$courts = $pdo->query("SELECT * FROM court WHERE IFNULL(deleted_at,'') = '' ORDER BY id ASC")->fetchAll();
?>
<div class="card">
    <h2>场地管理</h2>
<?= msg_html('admin.court') ?>
    <div class="btnbar"><a href="<?= site_url('admin/court.php?act=add') ?>" class="btn">新增场地</a></div>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>名称</th><th>类型</th><th>状态</th><th>维护时段</th><th>操作</th></tr>
        <?php if (!$courts): ?><tr><td colspan="6" style="color:#999;text-align:center">暂无</td></tr>
        <?php else: foreach ($courts as $c): ?>
            <tr>
                <td><?= (int)$c['id'] ?></td>
                <td><?= xclean($c['name']) ?></td>
                <td><?= xclean($c['type']) ?></td>
                <td><?= $c['status']==1?'<span class="badge green">可用</span>':'<span class="badge gray">停用</span>' ?></td>
                <td><?= $c['maintain_start'] ? xclean($c['maintain_start']) . ' ~ ' . xclean($c['maintain_end']) : '<span style="color:#999">无</span>' ?></td>
                <td>
                    <a href="<?= site_url('admin/schedule.php?court_id=' . $c['id']) ?>" title="查看使用该场地的排课记录" class="btn small gray">相关排课</a>
                    <a href="<?= site_url('admin/court.php?act=edit&id=' . $c['id']) ?>" class="btn small">编辑</a>
                    <a href="<?= site_url('admin/court_do.php?act=del&id=' . $c['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认删除该场地？')" class="btn small red">删除</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
