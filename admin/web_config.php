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
        $st = $pdo->prepare("SELECT * FROM web_file WHERE content_id=? ORDER BY sort ASC, id ASC");
        $st->execute([$id]);
        $files = $st->fetchAll();
    }
    // 上移/下移链接（GET + CSRF 令牌，与项目既有惯例一致）
    $mvUrl = function (int $fid, string $dir) use ($id): string {
        return site_url('admin/web_config_do.php?act=movefile&fid=' . $fid . '&dir=' . $dir
            . '&id=' . $id . '&csrf_token=' . csrf_token());
    };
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
                    <div id="tb" style="margin-bottom:4px">
                        <button type="button" class="small" data-open="&lt;b&gt;" data-close="&lt;/b&gt;" title="加粗">B</button>
                        <button type="button" class="small" data-open="&lt;i&gt;" data-close="&lt;/i&gt;" title="斜体">I</button>
                        <button type="button" class="small" data-open="&lt;h3&gt;" data-close="&lt;/h3&gt;" title="小标题">标题</button>
                        <button type="button" class="small" data-open="&lt;p&gt;" data-close="&lt;/p&gt;" title="段落">段落</button>
                        <button type="button" class="small" data-open="&lt;blockquote&gt;" data-close="&lt;/blockquote&gt;" title="引用">引用</button>
                        <button type="button" class="small" data-open="&lt;ul&gt;&#10;&lt;li&gt;" data-close="&lt;/li&gt;&#10;&lt;/ul&gt;" title="无序列表">列表</button>
                        <button type="button" class="small" data-open="&lt;a href=&quot;https://&quot;&gt;" data-close="&lt;/a&gt;" title="链接">链接</button>
                        <button type="button" class="small" data-open="&lt;table&gt;&#10;&lt;tr&gt;&lt;th&gt;表头&lt;/th&gt;&lt;/tr&gt;&#10;&lt;tr&gt;&lt;td&gt;" data-close="&lt;/td&gt;&lt;/tr&gt;&#10;&lt;/table&gt;" title="表格">表格</button>
                    </div>
                    <textarea name="content" id="content" maxlength="20000" rows="10"><?= xclean($w['content']) ?></textarea>
                    <div style="color:#999;font-size:12px;margin-top:4px">
                        介绍/公告正文支持 HTML（&lt;p&gt; &lt;b&gt; &lt;img&gt; &lt;table&gt; 等；脚本类标签前台会自动剥除）；
                        轮播为弹窗正文（可留空）。
                        <button type="button" class="small" id="btnInsertImg">上传并插入图片</button>
                        <button type="button" class="small" id="btnPreview">预览前台效果</button>
                        <input type="file" id="imgPick" accept="image/*" style="display:none">
                    </div>
                </div>
            </div>
            <div class="form-row" id="rowAttach">
                <label>附件</label>
                <div class="ctrl">
                    <input type="file" name="attachs[]" id="attachs" multiple>
                    <div style="color:#999;font-size:12px">pdf/doc/docx/xls/xlsx/ppt/pptx/txt/zip/rar/图片，单个 ≤<?= round(upload_attach_max() / 1048576, 1) ?>MB，可多选；下载链接随公告展示。<br>
                    ⚠️ 一次提交的<b>附件总量</b>还受服务器 <?= xclean(ini_get('post_max_size')) ?> 限制，超了会整包被拒。</div>
                    <?php if ($files): ?>
                    <div id="fileList" style="margin-top:6px;border:1px solid #eee;border-radius:4px;padding:6px 10px">
                        <div style="font-weight:bold;font-size:13px;margin-bottom:6px">已上传 <?= count($files) ?> 个附件（此顺序即前台展示顺序）</div>
                        <?php foreach ($files as $fi => $fr): $fid = (int)$fr['id']; ?>
                            <div style="font-size:13px;padding:4px 0;border-bottom:1px dashed #f0f0f0">
                                <span style="color:#999;display:inline-block;width:1.8em"><?= $fi + 1 ?>.</span>
                                <a href="<?= site_url('web_file.php?id=' . $fid) ?>" target="_blank"><?= xclean($fr['name']) ?></a>
                                <span style="color:#999">（<?= max(1, (int)ceil($fr['size'] / 1024)) ?>KB）</span>
                                <?php // ⚠️ 这里**不能**再放 form 标签：外层已经是主表单，HTML 禁止表单嵌套（浏览器会丢弃内层），
                                      //    所以重命名走 JS 动态建独立表单提交，上移/下移走 GET + CSRF 令牌。 ?>
                                <a href="<?= $mvUrl($fid, 'up') ?>" class="btn small gray" title="上移" style="margin-left:6px">↑</a>
                                <a href="<?= $mvUrl($fid, 'down') ?>" class="btn small gray" title="下移">↓</a>
                                <a href="<?= site_url('admin/web_config_do.php?act=delfile&fid=' . $fid . '&id=' . $id . '&csrf_token=' . csrf_token()) ?>"
                                   onclick="return confirm('删除该附件？')" class="btn small red">删除</a>
                                <span style="white-space:nowrap;margin-left:6px">
                                    <input type="text" id="rn_<?= $fid ?>" value="<?= xclean($fr['name']) ?>" maxlength="200" style="width:230px">
                                    <button type="button" class="small" onclick="submitRename(<?= $fid ?>)">重命名</button>
                                </span>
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
                <div style="color:#999;font-size:12px">⚠️ 目前「仅学员」的内容在<b>官网首页与公告列表都不会显示</b>（学员端也还没有专属展示位），
                它只影响附件下载要不要登录。想公开可见请选「全部访客」。</div></div>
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

    <!-- 正文预览浮层：内容来自服务端 safe_html()，即前台真实渲染结果（不另写一套前端过滤，避免两边漂移） -->
    <div id="pvMask" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.5);z-index:2000" onclick="pvClose()"></div>
    <div id="pvBox" role="dialog" aria-modal="true" aria-labelledby="pvTitle" tabindex="-1" style="display:none;position:fixed;top:5%;left:50%;transform:translateX(-50%);width:92%;max-width:720px;max-height:86vh;overflow:auto;background:#fff;border-radius:8px;padding:16px;z-index:2001;box-shadow:0 8px 24px rgba(0,0,0,.25);outline:none">
        <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #eee;padding-bottom:8px;margin-bottom:12px">
            <h3 id="pvTitle" style="margin:0;font-size:16px">正文预览（前台实际效果）</h3>
            <button type="button" aria-label="关闭" onclick="pvClose()" style="cursor:pointer;color:#999;font-size:20px;background:none;border:0;padding:0;line-height:1">×</button>
        </div>
        <div id="pvBody" style="line-height:1.8"></div>
    </div>
    <script>
    var HAS_IMG = <?= $w['image'] !== '' ? 'true' : 'false' ?>;
    var UPLOAD_URL = <?= json_encode(site_url('admin/web_config_do.php?act=uploadimg')) ?>;
    var CSRF_TOKEN = document.querySelector('form input[name=csrf_token]').value;
    var WC_DO_URL = <?= json_encode(site_url('admin/web_config_do.php')) ?>;
    var WC_ID    = <?= (int)$id ?>;

    // 附件重命名：动态建一个独立表单提交。
    // ⚠️ 不要在页面上直接写 form 标签：附件区整个位于主表单内部，HTML 禁止表单嵌套，
    //    浏览器会丢弃内层 ⇒ 提交行为不可预期。
    //    另外，注释里也不要写标签字面量 —— JS 注释会原样发到浏览器，会污染静态检查。
    function submitRename(fid) {
        var inp = document.getElementById('rn_' + fid);
        var nm = (inp && inp.value ? inp.value : '').trim();
        if (nm === '') { alert('名称不能为空'); return; }
        var f = document.createElement('form');
        f.method = 'post'; f.action = WC_DO_URL; f.style.display = 'none';
        var kv = [['act', 'renamefile'], ['fid', fid], ['id', WC_ID], ['name', nm], ['csrf_token', CSRF_TOKEN]];
        for (var i = 0; i < kv.length; i++) {
            var el = document.createElement('input');
            el.type = 'hidden'; el.name = kv[i][0]; el.value = kv[i][1];
            f.appendChild(el);
        }
        document.body.appendChild(f);
        f.submit();
    }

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

    // ---------- 正文工具栏：把选区包进指定标签 ----------
    // 按钮的 data-open/data-close 里写的是转义实体（&lt;b&gt;），dataset 读出来会自动还原成 <b>
    var cEl = document.getElementById('content');
    function wrapSel(open, close) {
        var s = cEl.selectionStart, e = cEl.selectionEnd;
        var sel = cEl.value.slice(s, e) || '文本';
        cEl.value = cEl.value.slice(0, s) + open + sel + close + cEl.value.slice(e);
        cEl.selectionStart = s + open.length;
        cEl.selectionEnd   = s + open.length + sel.length;
        cEl.focus();
    }
    document.getElementById('tb').addEventListener('click', function (ev) {
        var b = ev.target.closest ? ev.target.closest('button[data-open]') : null;
        if (!b) return;
        wrapSel(b.dataset.open, b.dataset.close);
    });

    // ---------- 预览：调后端 safe_html，拿到的就是前台真实渲染的 HTML ----------
    var PREVIEW_URL = <?= json_encode(site_url('admin/web_config_do.php?act=preview')) ?>;
    function pvClose() {
        document.getElementById('pvMask').style.display = 'none';
        document.getElementById('pvBox').style.display = 'none';
        document.getElementById('pvBody').innerHTML = '';
    }
    document.getElementById('btnPreview').addEventListener('click', function () {
        var raw = cEl.value.trim();
        if (raw === '') { alert('正文为空，没有可预览的内容'); return; }
        var btn = this; btn.disabled = true; var old = btn.textContent; btn.textContent = '生成中…';
        var fd = new FormData();
        fd.append('content', cEl.value);
        fd.append('csrf_token', CSRF_TOKEN);
        fetch(PREVIEW_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                btn.disabled = false; btn.textContent = old;
                if (!j.ok) { alert(j.msg || '预览失败'); return; }
                // j.html 已在服务端经 safe_html 净化，可安全渲染
                document.getElementById('pvBody').innerHTML = j.html;
                document.getElementById('pvMask').style.display = 'block';
                var box = document.getElementById('pvBox');
                box.style.display = 'block';
                box.focus();
            })
            .catch(function () { btn.disabled = false; btn.textContent = old; alert('预览失败，请重试'); });
    });
    // ♿ 与前台弹窗一致：Esc 关闭
    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Escape' || e.key === 'Esc') && document.getElementById('pvBox').style.display === 'block') {
            e.preventDefault(); pvClose();
        }
    });
    </script>
    <?php require __DIR__ . '/footer.php'; exit;
}

// 列表
$list = $pdo->query("SELECT * FROM web_content WHERE IFNULL(deleted_at,'') = '' ORDER BY type ASC, sort ASC, id ASC")->fetchAll();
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
