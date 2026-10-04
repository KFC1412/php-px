<?php
// 管理员网站内容配置 - 轮播/机构介绍/公告管理
// ------------------------------------------------------------------
// 轮播（banner）：图片上传（save_image 压缩）+ 弹窗正文 + 弹窗内「查看详情」链接。
//   ⚠️ 点击轮播本身【只弹窗不跳转】（用户明确要求）；link_url 只是弹窗里的详情入口。
// 介绍（intro）/公告（notice）：正文支持 HTML（前台经 safe_html() 净化后输出）；
//   公告另支持多附件上传（存 upload/files/，直链被 upload/.htaccess 拒绝，
//   只能经 web_file.php 按可见范围鉴权下载）。
require_once __DIR__ . '/header.php';
$pdo = db();
$act = $_GET['act'] ?? 'list';

// 新增/编辑表单（支持 banner/intro/notice）
if ($act === 'add' || $act === 'edit') {
    $id = (int)($_GET['id'] ?? 0);
    $type = $_GET['type'] ?? 'notice';
    $w = ['id'=>0,'type'=>$type,'title'=>'','content'=>'','image'=>'','link_url'=>'',
          'sort'=>1,'is_top'=>0,'visible'=>'all','expire_at'=>'','status'=>1];
    if ($act === 'edit' && $id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM web_content WHERE id=?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row) $w = $row;
    }
    // 已上传的附件（仅编辑态；公告类型展示）
    $files = [];
    if ($act === 'edit' && $id > 0) {
        $st = $pdo->prepare("SELECT * FROM web_file WHERE content_id=? ORDER BY id ASC");
        $st->execute([$id]);
        $files = $st->fetchAll();
    }
    ?>
    <div class="card">
        <h2><?= $act === 'add' ? '新增内容' : '编辑内容' ?></h2>
<?= msg_html('admin.web_config') ?>
        <form action="<?= site_url('admin/web_config_do.php') ?>" method="post" enctype="multipart/form-data" onsubmit="return checkC()">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="<?= $act ?>">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="form-row">
                <label>类型</label>
                <div class="ctrl"><select name="type" id="type" onchange="syncType()">
                    <option value="banner"  <?= $w['type']==='banner'?'selected':'' ?>>轮播图</option>
                    <option value="intro"   <?= $w['type']==='intro'?'selected':'' ?>>机构介绍</option>
                    <option value="notice"  <?= $w['type']==='notice'?'selected':'' ?>>新闻公告</option>
                </select></div>
            </div>
            <div class="form-row">
                <label>标题</label>
                <div class="ctrl"><input type="text" name="title" id="title" maxlength="100" required value="<?= xclean($w['title']) ?>"></div>
            </div>
            <div class="form-row" id="rowBannerImg">
                <label>轮播图片</label>
                <div class="ctrl">
                    <?php if ($w['image'] !== ''): ?>
                        <div style="margin-bottom:6px"><img src="<?= img_url($w['image']) ?>" alt="当前图片" style="max-width:280px;max-height:110px;border:1px solid #ddd;border-radius:4px"></div>
                        <label style="display:block;font-size:13px"><input type="checkbox" name="delimg" value="1"> 移除现有图片</label>
                    <?php endif; ?>
                    <input type="file" name="image" id="image" accept="image/*">
                    <div style="color:#999;font-size:12px">jpg/png/webp/gif，自动压缩到 20KB 内；建议横图。点击轮播时在弹窗中展示大图。</div>
                </div>
            </div>
            <div class="form-row" id="rowLink">
                <label>详情链接</label>
                <div class="ctrl"><input type="text" name="link_url" id="link_url" maxlength="300" value="<?= xclean($w['link_url']) ?>" placeholder="https://… 或站内路径 /course.php">
                <div style="color:#999;font-size:12px">可留空。点击轮播本身只弹窗不跳转；填了链接时，弹窗内会出现「查看详情」按钮。</div></div>
            </div>
            <div class="form-row">
                <label>正文</label>
                <div class="ctrl">
                    <textarea name="content" id="content" maxlength="20000" rows="8"><?= xclean($w['content']) ?></textarea>
                    <div style="color:#999;font-size:12px">
                        介绍/公告正文支持 HTML（&lt;p&gt; &lt;b&gt; &lt;img&gt; &lt;table&gt; 等；脚本类标签前台会自动剥除）；
                        轮播为弹窗正文（可留空）。
                        <button type="button" class="small" id="btnInsertImg" style="margin-left:6px">上传并插入图片</button>
                        <input type="file" id="imgPick" accept="image/*" style="display:none">
                    </div>
                </div>
            </div>
            <div class="form-row" id="rowAttach">
                <label>附件</label>
                <div class="ctrl">
                    <input type="file" name="attachs[]" id="attachs" multiple>
                    <div style="color:#999;font-size:12px">pdf/doc/docx/xls/xlsx/ppt/pptx/txt/zip/rar/图片，单个 ≤2MB，可多选；下载链接随公告展示。</div>
                    <?php if ($files): ?>
                    <div id="fileList" style="margin-top:6px;border:1px solid #eee;border-radius:4px;padding:6px 10px">
                        <div style="font-weight:bold;font-size:13px;margin-bottom:4px">已上传 <?= count($files) ?> 个附件</div>
                        <?php foreach ($files as $fr): ?>
                            <div style="font-size:13px;line-height:1.9">
                                <a href="<?= site_url('web_file.php?id=' . (int)$fr['id']) ?>" target="_blank"><?= xclean($fr['name']) ?></a>
                                <span style="color:#999">（<?= max(1, (int)ceil($fr['size'] / 1024)) ?>KB）</span>
                                <a href="<?= site_url('admin/web_config_do.php?act=delfile&fid=' . (int)$fr['id'] . '&id=' . $id . '&csrf_token=' . csrf_token()) ?>"
                                   onclick="return confirm('删除该附件？')" class="btn small red" style="margin-left:8px">删除</a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="form-row">
                <label>排序</label>
                <div class="ctrl"><input type="number" name="sort" min="0" max="999" value="<?= (int)$w['sort'] ?>"></div>
            </div>
            <div class="form-row">
                <label>置顶</label>
                <div class="ctrl"><label><input type="checkbox" name="is_top" value="1" <?= (int)$w['is_top']===1?'checked':'' ?>> 置顶显示</label></div>
            </div>
            <div class="form-row">
                <label>可见范围</label>
                <div class="ctrl"><select name="visible" id="visible">
                    <option value="all"     <?= $w['visible']==='all'?'selected':'' ?>>全部访客可见</option>
                    <option value="student" <?= $w['visible']==='student'?'selected':'' ?>>仅学员可见</option>
                </select>
                <div style="color:#999;font-size:12px">选「仅学员」时，公告附件下载也要求学员登录。</div></div>
            </div>
            <div class="form-row">
                <label>到期时间</label>
                <div class="ctrl"><input type="datetime-local" name="expire_at" value="<?= $w['expire_at']?date('Y-m-d\TH:i', strtotime($w['expire_at'])):'' ?>">
                <div style="color:#999;font-size:12px">留空表示永久有效</div></div>
            </div>
            <div class="form-row">
                <label>状态</label>
                <div class="ctrl"><select name="status" id="status">
                    <option value="1" <?= (int)$w['status']===1?'selected':'' ?>>启用</option>
                    <option value="0" <?= (int)$w['status']===0?'selected':'' ?>>禁用</option>
                </select></div>
            </div>
            <div class="form-row">
                <label></label>
                <div class="ctrl"><button type="submit">保存</button>
                <a href="<?= site_url('admin/web_config.php') ?>" class="btn gray">返回</a></div>
            </div>
        </form>
    </div>
    <script>
    var HAS_IMG = <?= $w['image'] !== '' ? 'true' : 'false' ?>;
    var UPLOAD_URL = <?= json_encode(site_url('admin/web_config_do.php?act=uploadimg')) ?>;
    var CSRF_TOKEN = document.querySelector('form input[name=csrf_token]').value;

    function syncType() {
        var t = document.getElementById('type').value;
        document.getElementById('rowBannerImg').style.display = t === 'banner' ? '' : 'none';
        document.getElementById('rowLink').style.display      = t === 'banner' ? '' : 'none';
        document.getElementById('rowAttach').style.display    = t === 'notice' ? '' : 'none';
        document.getElementById('btnInsertImg').style.display = (t === 'intro' || t === 'notice') ? '' : 'none';
    }
    syncType();

    function checkC() {
        var t = document.getElementById('type').value;
        var c = document.getElementById('content').value.trim();
        if (t === 'banner') {
            var pick = document.getElementById('image').value;
            if (!HAS_IMG && !pick && c.length < 2) { alert('轮播至少上传一张图片，或填写文字标语'); return false; }
            return true;
        }
        var ti = document.getElementById('title').value.trim();
        if (ti.length < 2) { alert('标题至少2字'); return false; }
        if (c.length < 2) { alert('内容至少2字'); return false; }
        return true;
    }

    // 在光标处插入文本（介绍/公告的正文插图）
    function insertAtCursor(el, text) {
        var st = el.selectionStart || 0, en = el.selectionEnd || 0;
        el.value = el.value.slice(0, st) + text + el.value.slice(en);
        el.selectionStart = el.selectionEnd = st + text.length;
        el.focus();
    }
    document.getElementById('btnInsertImg').addEventListener('click', function () {
        document.getElementById('imgPick').click();
    });
    document.getElementById('imgPick').addEventListener('change', function () {
        var f = this.files[0];
        this.value = '';
        if (!f) return;
        var fd = new FormData();
        fd.append('file', f);
        fd.append('csrf_token', CSRF_TOKEN);
        var btn = document.getElementById('btnInsertImg');
        btn.disabled = true; var old = btn.textContent; btn.textContent = '上传中…';
        fetch(UPLOAD_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                btn.disabled = false; btn.textContent = old;
                if (j.ok) {
                    insertAtCursor(document.getElementById('content'), '<img src="' + j.url + '" style="max-width:100%">');
                } else {
                    alert(j.msg || '图片上传失败');
                }
            })
            .catch(function () { btn.disabled = false; btn.textContent = old; alert('图片上传失败，请重试'); });
    });
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 列表
$list = $pdo->query("SELECT * FROM web_content ORDER BY type ASC, sort ASC, id ASC")->fetchAll();
$today = date('Y-m-d H:i:s');
// 各内容的附件数（列表里提示）
$fcount = [];
foreach ($pdo->query("SELECT content_id, COUNT(*) c FROM web_file GROUP BY content_id")->fetchAll() as $fr) {
    $fcount[(int)$fr['content_id']] = (int)$fr['c'];
}
?>
<div class="card">
    <h2>网站内容配置</h2>
<?= msg_html('admin.web_config') ?>
    <div class="btnbar">
        <a href="<?= site_url('admin/web_config.php?act=add&type=banner') ?>" class="btn small">新增轮播</a>
        <a href="<?= site_url('admin/web_config.php?act=add&type=intro') ?>" class="btn small">新增介绍</a>
        <a href="<?= site_url('admin/web_config.php?act=add&type=notice') ?>" class="btn small">新增公告</a>
    </div>
    <div class="table-wrap"><table class="grid">
        <tr><th>ID</th><th>类型</th><th>标题</th><th>图片/附件</th><th>排序</th><th>置顶</th><th>可见</th><th>到期</th><th>状态</th><th>操作</th></tr>
        <?php if (!$list): ?>
            <tr><td colspan="10" style="color:#999;text-align:center">暂无</td></tr>
        <?php else: foreach ($list as $r):
            $typeText = ['banner'=>'轮播','intro'=>'介绍','notice'=>'公告'][$r['type']] ?? $r['type'];
            $expired = ($r['expire_at'] !== '' && $r['expire_at'] < $today);
        ?>
            <tr class="<?= $expired?'hl-yellow':'' ?>">
                <td><?= (int)$r['id'] ?></td>
                <td><span class="badge blue"><?= $typeText ?></span></td>
                <td><?= xclean($r['title']) ?></td>
                <td><?php
                    $bits = [];
                    if ($r['type'] === 'banner') $bits[] = $r['image'] !== '' ? '<span class="badge green">有图</span>' : '<span class="badge gray">无图</span>';
                    if ((int)($fcount[(int)$r['id']] ?? 0) > 0) $bits[] = '<span class="badge blue">附件' . (int)$fcount[(int)$r['id']] . '</span>';
                    echo $bits ? implode(' ', $bits) : '<span style="color:#999">-</span>';
                ?></td>
                <td><?= (int)$r['sort'] ?></td>
                <td><?= (int)$r['is_top']===1?'<span class="badge red">置顶</span>':'-' ?></td>
                <td><?= $r['visible']==='all'?'全部':'仅学员' ?></td>
                <td><?= $r['expire_at'] ? xclean($r['expire_at']) . ($expired?' <span class="hl-red">已过期</span>':'') : '永久' ?></td>
                <td><?= (int)$r['status']===1?'<span class="badge green">启用</span>':'<span class="badge gray">禁用</span>' ?></td>
                <td>
                    <a href="<?= site_url('admin/web_config.php?act=edit&id=' . $r['id']) ?>" class="btn small">编辑</a>
                    <a href="<?= site_url('admin/web_config_do.php?act=del&id=' . $r['id'] . '&csrf_token=' . csrf_token()) ?>" onclick="return confirm('确认删除？删除时会一并清理其附件文件。')" class="btn small red">删除</a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
    </table></div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
