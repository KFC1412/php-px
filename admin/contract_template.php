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

// 保存被拦下的草稿（模板里出现不认识的变量）：回填到编辑框并当场展示问题，
// 否则用户点「保存」被打回后，刚写的一大段正文就丢了。
$draft = $_SESSION['tpl_draft'] ?? null;
if (is_array($draft) && ($act === 'edit' || $act === 'new')) {
    unset($_SESSION['tpl_draft']);
} else {
    $draft = null;
}
// 编辑区当前正文：草稿优先，其次数据库，最后默认模板
$curTpl = $draft['content'] ?? ($row['content'] ?? contract_default_template());
$lint = ($act === 'edit' || $act === 'new') ? contract_template_lint((string)$curTpl) : null;
$vLabels = contract_var_labels();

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
                    value="<?= xclean($draft['name'] ?? ($row['name'] ?? '羽毛球培训服务合同（标准版）')) ?>"></div>
            </div>
            <div class="form-row">
                <label>版本号</label>
                <div class="ctrl"><input type="text" name="version" maxlength="20"
                    value="<?= xclean($draft['version'] ?? ($row['version'] ?? 'v1.0')) ?>"></div>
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
                    <textarea name="content" style="min-height:460px" required><?= xclean($curTpl) ?></textarea>
                    <div style="color:#888;font-size:12px;margin-top:6px">
                        支持 {{变量}} 占位，可用变量见下方「变量体检」，写错名字会导致合同正文出现空白（保存前会被拦下）。
                    </div>
                </div>
            </div>

            <?php // 变量体检：保存前把「打错字」和「资质没填」提前暴露，别等家长签完才发现 ?>
            <?php if ($lint): ?>
            <div class="form-row">
                <label>变量体检</label>
                <div class="ctrl">
                    <?php if ($lint['unknown']): ?>
                        <div class="msg err" style="margin:0 0 8px">
                            发现 <b><?= count($lint['unknown']) ?></b> 个不认识的占位符（保存会被拒绝，请改成下表里的变量名）：
                            <?php foreach ($lint['unknown'] as $u): ?><code><?= xclean($u['raw']) ?></code> <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="msg ok" style="margin:0 0 8px">占位符全部可识别，共使用 <?= count($lint['used']) ?> 个变量。</div>
                    <?php endif; ?>

                    <?php if ($lint['empty']): ?>
                        <div class="msg warn" style="margin:0 0 8px">
                            下列变量当前<b>取不到值</b>（多因「资质与合规公示」未填），合同里会显示空白：
                            <?php foreach ($lint['empty'] as $e): ?><span class="badge orange"><?= xclean($e['label']) ?> {{<?= xclean($e['key']) ?>}}</span> <?php endforeach; ?>
                            <a href="<?= site_url('admin/site_config.php#legal') ?>" style="font-size:12px">去补公示信息 ›</a>
                        </div>
                    <?php endif; ?>

                    <?php if ($lint['required_missing']): ?>
                        <div class="msg warn" style="margin:0 0 8px">
                            合同关键项未出现在正文里：
                            <?php foreach ($lint['required_missing'] as $e): ?><span class="badge red"><?= xclean($e['label']) ?></span> <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <details>
                        <summary style="cursor:pointer;font-size:13px;color:#1565c0">可用变量一览（共 <?= count($vLabels) ?> 个，点击展开）</summary>
                        <table class="grid" style="margin-top:6px">
                            <tr><th style="width:220px">占位符</th><th style="width:150px">含义</th><th>示例值</th></tr>
                            <?php
                            // 示例值用与体检相同的满值样例，让人一眼知道这里最终会填什么
                            $demoC = ['no' => 'HT-DEMO-0001', 'title' => '羽毛球培训服务合同', 'amount' => 3980,
                                      'total_lesson' => 40, 'unit_price' => 99.5, 'lesson_minutes' => 60,
                                      'start_date' => '2026-01-01', 'end_date' => '2026-06-30',
                                      'coach_name' => '张教练', 'court_name' => '一号场地',
                                      'is_minor' => 1, 'guardian_name' => '李某某', 'guardian_relation' => '母亲', 'guardian_phone' => '13800000000'];
                            $demoV = contract_vars($demoC, ['name' => '示例学员', 'phone' => '13900000000', 'birthday' => '2012-05-01']);
                            foreach ($vLabels as $vk => $vl):
                                $sample = (string)($demoV[$vk] ?? '');
                                $sample = trim(preg_replace('/\s+/u', ' ', $sample));
                                if (mb_strlen($sample) > 40) $sample = mb_substr($sample, 0, 40) . '…';
                            ?>
                            <tr>
                                <td><code>{{<?= xclean($vk) ?>}}</code></td>
                                <td><?= xclean($vl) ?></td>
                                <td style="color:#666"><?= $sample === '' ? '<span style="color:#c62828">（当前取不到值）</span>' : xclean($sample) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                    </details>
                </div>
            </div>
            <?php endif; ?>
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