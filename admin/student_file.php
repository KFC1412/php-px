<?php
// 学员材料归档（v13 新增）：上传 / 列表 / 删除
// 敏感资料：文件存 upload/students/（不可直链），下载走 admin/student_file_get.php
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../lib/student_file.php';
$pdo = db();
$admin = current_admin();

$studentId = (int)($_GET['student_id'] ?? 0);
$students = $pdo->query("SELECT id,name,phone FROM student ORDER BY status DESC, name ASC")->fetchAll();
if ($studentId <= 0 && $students) $studentId = (int)$students[0]['id'];

$stu = null;
if ($studentId > 0) {
    $st = $pdo->prepare("SELECT * FROM student WHERE id=?");
    $st->execute([$studentId]);
    $stu = $st->fetch() ?: null;
}
$files = $stu ? stu_file_list($pdo, $studentId) : [];
$maxMb = round(upload_attach_max() / 1048576, 1);
?>
<div class="card">
    <h2>学员材料归档</h2>
    <?= msg_html('admin.student_file') ?>
    <div class="rel">
        <b>相关页面：</b>
        <a href="<?= site_url('admin/student.php') ?>">学员管理</a>
        <a href="<?= site_url('admin/injury.php') ?>">异常记录</a>
    </div>

    <form method="get" style="margin-bottom:12px">
        选择学员
        <select name="student_id" onchange="this.form.submit()" style="width:auto">
            <?php foreach ($students as $s): ?>
                <option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === $studentId ? 'selected' : '' ?>>
                    <?= xclean($s['name']) ?>（<?= xclean($s['phone']) ?>）
                </option>
            <?php endforeach; ?>
        </select>
    </form>

    <?php if (!$stu): ?>
        <div class="msg err">还没有学员档案。</div>
    <?php else: ?>

    <form method="post" action="<?= site_url('admin/student_file_do.php') ?>" enctype="multipart/form-data"
          style="border:1px solid #ddd;padding:10px;background:#fafafa;margin-bottom:14px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="upload">
        <input type="hidden" name="student_id" value="<?= $studentId ?>">
        <div class="form-row">
            <label>材料类型</label>
            <div class="ctrl"><select name="category">
                <?php foreach (['体检表','保险单','免责声明','证件','其他'] as $cg): ?><option><?= $cg ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="form-row">
            <label>材料名称</label>
            <div class="ctrl"><input type="text" name="title" maxlength="60" placeholder="留空则用文件名，如：2026年度体检报告"></div>
        </div>
        <div class="form-row">
            <label>选择文件 *</label>
            <div class="ctrl"><input type="file" name="file" required>
                <span style="color:#999;font-size:12px">支持 pdf / jpg / png / webp / doc / docx / xls / xlsx，单个 ≤ <?= $maxMb ?>MB</span></div>
        </div>
        <div class="form-row">
            <label></label>
            <div class="ctrl"><button type="submit">上传归档</button></div>
        </div>
    </form>

    <div class="table-wrap"><table class="grid">
        <tr><th>类型</th><th>名称</th><th>大小</th><th>上传人</th><th>上传时间</th><th>操作</th></tr>
        <?php if (!$files): ?>
            <tr><td colspan="6" style="color:#999;text-align:center">该学员还没有归档材料</td></tr>
        <?php else: foreach ($files as $f): ?>
            <tr>
                <td><span class="badge gray"><?= xclean((string)$f['category']) ?></span></td>
                <td><?= xclean((string)$f['title']) ?></td>
                <td><?= stu_file_size_text((int)$f['size']) ?></td>
                <td><?= xclean((string)$f['created_by']) ?></td>
                <td><?= xclean(mb_substr((string)$f['created_at'], 0, 16)) ?></td>
                <td class="nowrap">
                    <?php
                    // 图片走弹窗预览（不再跳新标签）；其余类型只能下载 —— 浏览器内联渲染 pdf/doc 既慢又不像原样
                    $isImg = in_array(strtolower(pathinfo((string)$f['path'], PATHINFO_EXTENSION)), ['jpg','jpeg','png','webp'], true);
                    $url   = site_url('admin/student_file_get.php?id=' . (int)$f['id']);
                    ?>
                    <?php if ($isImg): ?>
                        <button type="button" class="small" onclick="sfPreview(<?= (int)$f['id'] ?>, <?= xclean(json_encode((string)$f['title'], JSON_UNESCAPED_UNICODE)) ?>)">查看</button>
                        <a class="btn small gray" href="<?= $url ?>&dl=1">下载</a>
                    <?php else: ?>
                        <a class="btn small" href="<?= $url ?>&dl=1">下载</a>
                    <?php endif; ?>
                    <form method="post" action="<?= site_url('admin/student_file_do.php') ?>" style="display:inline" onsubmit="return confirm('删除后文件将被物理删除，不可恢复。确定？')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="del">
                        <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                        <input type="hidden" name="student_id" value="<?= $studentId ?>">
                        <button class="small gray" type="submit">删除</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
    <div style="color:#888;font-size:12px;margin-top:6px">
        安全说明：这些文件存放在 <code>upload/students/</code>，该目录禁止任何形式的直接访问（含图片），
        只能经后台鉴权读取；图片点「查看」在弹窗内预览，不跳新标签页；删除时记录留痕、文件物理删除 —— 敏感材料不在服务器上留副本。
    </div>
    <?php endif; ?>
</div>
<script>
// 图片弹窗预览：img 的 src 仍走鉴权网关（同源请求自动带会话 Cookie），
// 不存在把 upload/students 暴露成静态目录的问题。
function sfPreview(id, title) {
    var url = '<?= site_url('admin/student_file_get.php') ?>?id=' + encodeURIComponent(id);
    var html = '<div style="text-align:center;background:#f4f4f4;padding:8px;border:1px solid #eee">'
        + '<img src="' + url + '" alt="' + escapeHtml(title) + '" style="max-width:100%;max-height:66vh;height:auto">'
        + '</div>'
        + '<div class="btnbar" style="margin-top:10px">'
        + '<a class="btn small gray" href="' + url + '&dl=1">下载原图</a>'
        + '<a class="btn small gray" href="' + url + '" target="_blank" rel="noopener">新窗口打开</a>'
        + '<button class="small gray" type="button" onclick="closeModal()">关闭</button>'
        + '</div>';
    openModal(title || '材料预览', html, true);
}
</script>
<?php require __DIR__ . '/footer.php'; ?>