</div>
<div class="footer">
    <?php
        require_once __DIR__ . '/lib/legal.php';
        $_L    = legal_info();
        $_copy = site_config('copyright') ?: (site_config('site_name') . ' &copy; ' . date('Y'));
        $_icp  = site_config('icp');
    ?>
    <!-- 机构合规信息公示（证照/地址/监督渠道）：与合同、服务协议同源，见 lib/legal.php -->
    <div class="footer-legal" style="color:#999;font-size:12px;line-height:1.9;margin-bottom:6px">
        <?= xclean($_L['name']) ?>
        · 办学许可证：<?= xclean(legal_val('license')) ?>
        · 统一社会信用代码：<?= xclean(legal_val('credit_code')) ?>
        <?php if ($_L['address'] !== ''): ?><br>地址：<?= xclean($_L['address']) ?><?php endif; ?>
        · 投诉电话：<?= xclean(legal_val('complaint')) ?>
        · 主管部门监督：<?= xclean(legal_val('sv_phone', '12345')) ?>
    </div>
    <?= xclean($_copy) ?>
    <?php if ($_icp !== ''): ?>
        · <a href="https://beian.miit.gov.cn/" target="_blank" style="color:#999"><?= xclean($_icp) ?></a>
    <?php endif; ?>
    · <a href="<?= site_url('terms.php') ?>" style="color:#999">服务协议</a>
    · <a href="<?= site_url('privacy.php') ?>" style="color:#999">隐私政策</a>
    · <a href="<?= site_url('refund.php') ?>" style="color:#999">收费与退费</a>
    · <a href="<?= site_url('doc/docs.php') ?>" style="color:#999">使用文档</a>
    · <a href="<?= site_url('student_login.php') ?>" style="color:#999">学员登录</a>
    · <a href="<?= site_url('parent_login.php') ?>" style="color:#999">家长入口</a>
    · <span style="color:#999"><?= xclean(app_ver_text()) ?></span>
</div>

<!-- ============ 前台通用模态弹窗（课程/教练详情 AJAX） ============ -->
<!-- ♿ role=dialog + aria-modal + aria-labelledby：读屏软件会读成「对话框，标题为…」；
     tabindex="-1" 让 JS 能把焦点移进来（焦点陷阱的落点）。 -->
<div id="modal-mask" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:1000;" onclick="closeModal()"></div>
<div id="modal-box" role="dialog" aria-modal="true" aria-labelledby="modal-title" tabindex="-1" style="display:none;position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;padding:16px;border:1px solid #ddd;max-width:480px;width:92%;max-height:80vh;overflow:auto;z-index:1001;box-shadow:0 4px 16px rgba(0,0,0,0.2);outline:none;">
    <div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #eee;padding-bottom:8px;margin-bottom:12px;">
        <h3 id="modal-title" style="margin:0;font-size:16px;"></h3>
        <button type="button" aria-label="关闭" onclick="closeModal()" style="cursor:pointer;color:#999;font-size:20px;background:none;border:0;padding:0;line-height:1;font-family:inherit;">×</button>
    </div>
    <div id="modal-body"></div>
</div>

<script src="<?= site_url('static/js/protect.js') ?>"></script>
<script>
// 通用模态弹窗函数（原生 JS，不依赖任何框架）
// ♿ 无障碍四件套：① 打开时记住来源元素、焦点移入弹窗、关闭后焦点还回去（键盘用户不丢位置）；
//    ② Esc 关闭；③ Tab 焦点圈在弹窗内（不会 Tab 到背后的页面）；④ 打开期间锁背景滚动。
var __modalLastFocus = null;

function __modalFocusable() {
    var box = document.getElementById('modal-box');
    return box.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])');
}

function openModal(title, html) {
    var box = document.getElementById('modal-box');
    // 只在「从关闭态打开」时记录来源焦点 —— 否则弹窗内二次调用（如先"加载中"再填内容）会把来源覆盖掉
    if (box.style.display !== 'block') __modalLastFocus = document.activeElement;
    document.getElementById('modal-title').innerText = title;
    document.getElementById('modal-body').innerHTML = html;
    document.getElementById('modal-mask').style.display = 'block';
    box.style.display = 'block';
    document.body.style.overflow = 'hidden';
    box.focus();
}
function closeModal() {
    var box = document.getElementById('modal-box');
    if (box.style.display !== 'block') return;   // 已是关闭态就不重复处理（避免清掉来源焦点）
    document.getElementById('modal-mask').style.display = 'none';
    box.style.display = 'none';
    document.getElementById('modal-title').innerText = '';
    document.getElementById('modal-body').innerHTML = '';
    document.body.style.overflow = '';
    var f = __modalLastFocus;
    __modalLastFocus = null;
    if (f && typeof f.focus === 'function') { try { f.focus(); } catch (e) {} }
}

// Esc 关闭 + Tab 焦点圈闭（仅在弹窗打开时生效）
document.addEventListener('keydown', function (e) {
    var box = document.getElementById('modal-box');
    if (box.style.display !== 'block') return;
    if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); closeModal(); return; }
    if (e.key !== 'Tab') return;
    var f = __modalFocusable();
    if (!f.length) { e.preventDefault(); box.focus(); return; }
    var first = f[0], last = f[f.length - 1], act = document.activeElement;
    if (e.shiftKey && (act === first || act === box)) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && act === last) { e.preventDefault(); first.focus(); }
});

// 课程详情 AJAX
function showCourseDetail(id) {
    openModal('课程详情', '<div style="text-align:center;color:#999;padding:20px;">加载中…</div>');
    var x = new XMLHttpRequest();
    x.open('GET', '<?= site_url('ajax_get_course.php') ?>?id=' + id, true);
    x.onreadystatechange = function() {
        if (x.readyState !== 4) return;
        try {
            var r = JSON.parse(x.responseText);
            if (r.code !== 0) { openModal('提示', '<div style="color:#c62828">' + (r.msg || '加载失败') + '</div>'); return; }
            var d = r.data;
            var html = '<table class="grid" style="width:100%">'
                + '<tr><th style="width:90px">课程名称</th><td>' + escapeHtml(d.name) + '</td></tr>'
                + '<tr><th>课程类型</th><td><span class="badge blue">' + escapeHtml(d.type) + '</span></td></tr>'
                + '<tr><th>课程价格</th><td class="hl-green" style="font-weight:bold">¥' + d.price.toFixed(2) + '</td></tr>'
                + '<tr><th>课程介绍</th><td>' + nl2br(escapeHtml(d.desc)) + '</td></tr>'
                + '</table>'
                + '<div class="btnbar"><a href="<?= site_url('trial_book.php') ?>?course_id=' + id + '" class="btn">预约体验课</a><button class="gray" onclick="closeModal()">关闭</button></div>';
            openModal(d.name + ' - 课程详情', html);
        } catch (e) {
            openModal('提示', '<div style="color:#c62828">解析失败</div>');
        }
    };
    x.send();
}

// 教练详情 AJAX
function showCoachDetail(id) {
    openModal('教练详情', '<div style="text-align:center;color:#999;padding:20px;">加载中…</div>');
    var x = new XMLHttpRequest();
    x.open('GET', '<?= site_url('ajax_get_coach.php') ?>?id=' + id, true);
    x.onreadystatechange = function() {
        if (x.readyState !== 4) return;
        try {
            var r = JSON.parse(x.responseText);
            if (r.code !== 0) { openModal('提示', '<div style="color:#c62828">' + (r.msg || '加载失败') + '</div>'); return; }
            var d = r.data;
            // 任职类型/级别：未设置时（后端统一给「未设置」/「—」）不渲染空行，避免公开页面出现无信息量的行
            var extra = '';
            if (d.job && d.job !== '未设置') extra += '<tr><th>任职类型</th><td>' + escapeHtml(d.job) + '</td></tr>';
            if (d.level && d.level !== '—') extra += '<tr><th>级别</th><td>' + escapeHtml(d.level) + '</td></tr>';
            var html = '<table class="grid" style="width:100%">'
                + '<tr><th style="width:90px">头像</th><td>' + (d.avatar ? '<img src="' + d.avatar + '" alt="" style="max-width:160px;max-height:160px;border:1px solid #ddd;">' : '<div style="width:120px;height:120px;background:#eee;line-height:120px;text-align:center;color:#999;">无图</div>') + '</td></tr>'
                + '<tr><th>姓名</th><td>' + escapeHtml(d.name) + '</td></tr>'
                + '<tr><th>擅长项目</th><td>' + escapeHtml(d.skill) + '</td></tr>'
                + extra
                + '<tr><th>个人简介</th><td>' + nl2br(escapeHtml(d.intro)) + '</td></tr>'
                + '<tr><th>状态</th><td><span class="badge ' + (d.status === '在职' ? 'green' : 'gray') + '">' + escapeHtml(d.status) + '</span></td></tr>'
                + '</table>'
                + '<div class="btnbar"><button class="gray" onclick="closeModal()">关闭</button></div>';
            openModal(d.name + ' - 教练详情', html);
        } catch (e) {
            openModal('提示', '<div style="color:#c62828">解析失败</div>');
        }
    };
    x.send();
}

// HTML 转义（防 XSS）
function escapeHtml(s) {
    if (s == null) s = '';
    return String(s).replace(/[&<>"']/g, function(c) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
}
// \n 转 <br>
function nl2br(s) {
    return String(s).replace(/\n/g, '<br>');
}
</script>
</body>
</html>
