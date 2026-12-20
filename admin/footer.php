</div></div>
</div>
</div>
<div class="footer">羽毛球培训管理系统 · 后台 &copy; <?= date('Y') ?> · <?= xclean(app_ver_text()) ?></div>

<!-- ============ 后台通用模态弹窗 ============ -->
<!-- 与前台 footer.php 的弹窗同一套交互（Esc 关闭 / Tab 焦点圈闭 / 关闭后焦点归位），
     但后台多一个大尺寸模式：看材料扫描件时 480px 宽根本看不清字。
     ♿ role=dialog + aria-modal + aria-labelledby：读屏软件读成「对话框，标题为…」 -->
<div id="modal-mask" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:1000;" onclick="closeModal()"></div>
<div id="modal-box" role="dialog" aria-modal="true" aria-labelledby="modal-title" tabindex="-1" style="display:none;position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;padding:16px;border:1px solid #ddd;max-width:480px;width:92%;max-height:80vh;overflow:auto;z-index:1001;box-shadow:0 4px 16px rgba(0,0,0,0.2);outline:none;">
    <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #eee;padding-bottom:8px;margin-bottom:12px;">
        <h3 id="modal-title" style="margin:0;font-size:16px;"></h3>
        <button type="button" aria-label="关闭" onclick="closeModal()" style="cursor:pointer;color:#999;font-size:20px;background:none;border:0;padding:0;line-height:1;font-family:inherit;">×</button>
    </div>
    <div id="modal-body"></div>
</div>

<script>
// 通用模态弹窗（原生 JS，无框架、无第三方库）
var __modalLastFocus = null;
var __modalWide = false;

function __modalFocusable() {
    return document.getElementById('modal-box')
        .querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])');
}

/**
 * @param {string} title 标题（纯文本，走 innerText）
 * @param {string} html  正文 HTML（调用方负责转义，勿拼未转义的用户输入）
 * @param {boolean} wide 是否宽屏模式（看图/看长表格时用）
 */
function openModal(title, html, wide) {
    var box = document.getElementById('modal-box');
    if (box.style.display !== 'block') __modalLastFocus = document.activeElement;
    __modalWide = !!wide;
    if (wide) {
        box.style.maxWidth = '900px';
        box.style.width = '94%';
    } else {
        box.style.maxWidth = '480px';
        box.style.width = '92%';
    }
    document.getElementById('modal-title').innerText = title;
    document.getElementById('modal-body').innerHTML = html;
    document.getElementById('modal-mask').style.display = 'block';
    box.style.display = 'block';
    document.body.style.overflow = 'hidden';
    box.focus();
}

function closeModal() {
    var box = document.getElementById('modal-box');
    if (box.style.display !== 'block') return;
    document.getElementById('modal-mask').style.display = 'none';
    box.style.display = 'none';
    document.getElementById('modal-title').innerText = '';
    document.getElementById('modal-body').innerHTML = '';
    document.body.style.overflow = '';
    var f = __modalLastFocus;
    __modalLastFocus = null;
    if (f && typeof f.focus === 'function') { try { f.focus(); } catch (e) {} }
}

// Esc 关闭 + Tab 焦点圈闭（只在弹窗打开时生效）
document.addEventListener('keydown', function (e) {
    var box = document.getElementById('modal-box');
    if (!box || box.style.display !== 'block') return;
    if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); closeModal(); return; }
    if (e.key !== 'Tab') return;
    var f = __modalFocusable();
    if (!f.length) { e.preventDefault(); box.focus(); return; }
    var first = f[0], last = f[f.length - 1], act = document.activeElement;
    if (e.shiftKey && (act === first || act === box)) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && act === last) { e.preventDefault(); first.focus(); }
});

function escapeHtml(s) {
    if (s == null) s = '';
    return String(s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}
</script>
<!-- 表单草稿暂存：只对带 data-draft 属性的表单生效（合同/排课/学员建档） -->
<script src="<?= site_url('static/js/form_draft.js') ?>"></script>
<script src="<?= site_url('static/js/protect.js') ?>"></script>
</body>
</html>