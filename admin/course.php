<?php
// 管理员课程管理 - 新增/编辑/删除（用户清单未列，但课程需可管理，作为合理扩展）
require_once __DIR__ . '/header.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';

if ($act === 'add' || $act === 'edit') {
    $id = (int)($_GET['id'] ?? 0);
    $c = ['name'=>'','type'=>'私教','price'=>0,'desc'=>''];
    if ($act === 'edit' && $id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM course WHERE id=?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row) $c = $row;
    }
    ?>
    <div class="card">
        <h2><?= $act === 'add' ? '新增课程' : '编辑课程' ?></h2>
<?= msg_html('admin.course') ?>
        <form action="<?= site_url('admin/course_do.php') ?>" method="post" onsubmit="return checkCourse()">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="<?= $act ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="form-row">
                <label>课程名称</label>
                <div class="ctrl"><input type="text" name="name" id="name" maxlength="30" required value="<?= xclean($c['name']) ?>"></div>
            </div>
            <div class="form-row">
                <label>课程类型</label>
                <div class="ctrl"><select name="type" id="type">
                    <?php foreach (['私教','小班','大班'] as $t): ?>
                        <option value="<?= $t ?>" <?= $c['type']===$t?'selected':'' ?>><?= $t ?></option>
                    <?php endforeach; ?>
                </select></div>
            </div>
            <div class="form-row">
                <label>价格(元)</label>
                <div class="ctrl"><input type="number" step="0.01" min="0" name="price" id="price" required value="<?= xclean($c['price']) ?>"></div>
            </div>
            <div class="form-row">
                <label>课程介绍</label>
                <div class="ctrl"><textarea name="desc" id="desc" maxlength="500" required><?= xclean($c['desc']) ?></textarea></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <a href="<?= site_url('admin/course.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <script>
    function checkCourse() {
        var n = document.getElementById('name').value.trim();
        var p = parseFloat(document.getElementById('price').value);
        var d = document.getElementById('desc').value.trim();
        if (n.length < 2) { alert('课程名称至少2字'); return false; }
        if (isNaN(p) || p < 0) { alert('价格不合法'); return false; }
        if (d.length < 5) { alert('介绍至少5字'); return false; }
        return true;
    }
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

$courses = $pdo->query("SELECT * FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY id ASC")->fetchAll();
?>
<div class="card">
    <h2>课程管理</h2>
<?= msg_html('admin.course') ?>
    <div class="btnbar"><a href="<?= site_url('admin/course.php?act=add') ?>" class="btn">新增课程</a></div>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>名称</th><th>类型</th><th>价格</th><th>介绍</th><th>操作</th></tr>
        <?php if (!$courses): ?><tr><td colspan="6" style="color:#999;text-align:center">暂无</td></tr>
        <?php else: foreach ($courses as $c): ?>
            <tr>
                <td><?= (int)$c['id'] ?></td>
                <td><?= xclean($c['name']) ?></td>
                <td><span class="badge blue"><?= xclean($c['type']) ?></span></td>
                <td class="hl-green">¥<?= number_format($c['price'],2) ?></td>
                <td><?= xclean(mb_substr($c['desc'],0,30,'UTF-8')) ?>…</td>
                <td>
                    <a href="<?= site_url('admin/schedule.php?course_id=' . $c['id']) ?>" title="查看使用该课程的排课记录" class="btn small gray">相关排课</a>
                    <a href="<?= site_url('admin/course.php?act=edit&id=' . $c['id']) ?>" class="btn small">编辑</a>
                    <a href="<?= site_url('admin/course_do.php?act=del&id=' . $c['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认删除该课程？')" class="btn small red">删除</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
