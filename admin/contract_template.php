<?php
// 合同模板管理：列表 + 新增/编辑表单
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/../lib/contract.php';
$pdo = db();
contract_ensure_seed($pdo);

$act = v_get('act', 'list');
$editId = v_get_int('id');
$row = null;
if (($act === 'edit' || $act === 'new') && $editId > 0) {
    $q = $pdo->prepare("SELECT * FROM contract_template WHERE id=?");
    $q->execute([$editId]);
    $row = $q->fetch();
    if (!$row) $act = 'list';
}

$list = $pdo->query("SELECT * FROM contract_template ORDER BY id DESC")->fetchAll();
$hasEnabled = false;
foreach ($list as $t) { if ((int)$t['status'] === 1) { $hasEnabled = true; break; } }

require __DIR__ . '/header.php';
?>
<div class="card">
    <h2>合同模板</h2>
    <?= msg_html('admin.contract') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/contract.php') ?>">合同列表</a>
        <a href="<?= site_url('admin/contract_edit.php') ?>">发起签约</a>
    </div>

    <?php if ($act === 'new' || $act === 'edit'): ?>
        <form method="post" action="<?= site_url('admin/contract_template_do.php') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)($row['id'] ?? 0) ?>">

            <div class="form-row">
                <label>模板名称</label>
                <div class="ctrl"><input type="text" name="name" maxlength="50" required
                    value="<?= xclean($row['name'] ?? '羽毛球培训服务合同（标准版）') ?>"></div>
            </div>
            <div class="form-row">
                <label>版本号</label>
                <div class="ctrl"><input type="text" name="version" maxlength="20"
                    value="<?= xclean($row['version'] ?? 'v1.0') ?>"></div>
            </div>
            <div class="form-row">
                <label>状态</label>
                <div class="ctrl">
                    <select name="status">
                        <option value="1" <?= (int)($row['status'] ?? 1) === 1 ? 'selected' : '' ?>>启用（可在发起签约时选择）</option>
                        <option value="0" <?= (int)($row['status'] ?? 1) === 0 ? 'selected' : '' ?>>停用</option>
                    </select>
                </div>
            </div>
            <div class="form-row">
                <label>正文</label>
                <div class="ctrl">
                    <textarea name="content" style="min-height:460px" required><?= xclean($row['content'] ?? contract_default_template()) ?></textarea>
                    <div style="color:#888;font-size:12px;margin-top:6px">
                        支持 {{变量}} 占位：{{contract_no}} {{party_a}} {{party_a_addr}} {{party_a_phone}} {{student_name}} {{student_phone}}
                        {{total_lesson}} {{unit_price}} {{lesson_minutes}} {{amount}} {{amount_cn}} {{start_date}} {{end_date}} {{coach_name}} {{court_name}} {{sign_date}}
                    </div>
                </div>
            </div>
            <div class="btnbar">
                <button type="submit">保存模板</button>
                <a class="btn gray" href="<?= site_url('admin/contract_template.php') ?>">取消</a>
            </div>
        </form>
    <?php else: ?>
        <div class="btnbar">
            <a class="btn" href="<?= site_url('admin/contract_template.php?act=new') ?>">＋ 新增模板</a>
        </div>
        <?php if (!$hasEnabled): ?>
            <div class="msg warn">当前没有启用中的模板，发起签约前请先把其中一份设为启用。</div>
        <?php endif; ?>
        <div class="table-wrap"><table class="grid">
            <tr><th style="width:60px">ID</th><th>模板名称</th><th style="width:90px">版本</th><th style="width:90px">状态</th><th style="width:150px">更新时间</th><th style="width:150px">操作</th></tr>
            <?php if (!$list): ?>
                <tr><td colspan="6" style="color:#999;text-align:center">暂无模板</td></tr>
            <?php else: foreach ($list as $t): ?>
                <tr>
                    <td><?= (int)$t['id'] ?></td>
                    <td><?= xclean($t['name']) ?></td>
                    <td><?= xclean($t['version']) ?></td>
                    <td><span class="badge <?= (int)$t['status'] === 1 ? 'green' : 'gray' ?>"><?= (int)$t['status'] === 1 ? '启用' : '停用' ?></span></td>
                    <td><?= xclean($t['updated_at'] ?: $t['created_at']) ?></td>
                    <td class="nowrap">
                        <a class="btn small gray" href="<?= site_url('admin/contract_template.php?act=edit&id=' . (int)$t['id']) ?>">编辑</a>
                        <a class="btn small gray" href="<?= site_url('admin/contract_template_do.php?act=toggle&id=' . (int)$t['id'] . '&csrf_token=' . csrf_token()) ?>">
                            <?= (int)$t['status'] === 1 ? '停用' : '启用' ?>
                        </a>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
        </table></div>
        <p style="color:#888;font-size:12px;margin-top:10px">
            修改模板只影响之后发起的合同；已发起的合同正文在生成时就已冻结为快照。
        </p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>