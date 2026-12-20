<?php
// 前台官网首页 - 轮播+机构简介+课程预览+教练预览+场地预览+联系信息
require_once __DIR__ . '/config.php';
$pageTitle = '首页 - ' . (site_config('site_name') ?: '阳光羽毛球培训中心');
$pdo = db();

// 统一时间基准：轮播 / 介绍 / 公告判断「是否过期」必须同一口径
$today = date('Y-m-d H:i:s');

// 取启用轮播，按sort升序（含图片与弹窗详情链接）
// ⚠️ 必须同时判「未过期」与「全部访客可见」：只按 status 取会让后台给轮播设的到期时间
//    形同虚设，也会把 visible='student' 的轮播推给未登录访客（与公告口径不一致）。
$stmtB = $pdo->prepare("SELECT id,title,content,image,link_url FROM web_content
                        WHERE type='banner' AND status=1 AND IFNULL(deleted_at,'') = '' AND visible='all' AND (expire_at='' OR expire_at >= ?)
                        ORDER BY sort ASC, id ASC");
$stmtB->execute([$today]);
$banners = $stmtB->fetchAll();
// 轮播弹窗数据：img 绝对地址；html 经 safe_html 净化；link 只出现在弹窗内（点击轮播本身不跳转）
$bannerData = [];
foreach ($banners as $b) {
    $bannerData[(int)$b['id']] = [
        'title' => (string)$b['title'],
        'img'   => trim((string)$b['image']) !== '' ? img_url((string)$b['image']) : '',
        'html'  => safe_html((string)$b['content']),
        'link'  => (string)$b['link_url'],
    ];
}

// 取机构简介（支持 HTML，前台经 safe_html() 净化）—— 同样要判过期与可见范围
$stmtI = $pdo->prepare("SELECT content FROM web_content
                        WHERE type='intro' AND status=1 AND IFNULL(deleted_at,'') = '' AND visible='all' AND (expire_at='' OR expire_at >= ?)
                        ORDER BY sort ASC LIMIT 1");
$stmtI->execute([$today]);
$intro = $stmtI->fetchColumn() ?: '机构简介待补充';

// 取置顶公告（全部访客可见，未过期）
$notice = $pdo->prepare("SELECT id,title,content,created_at FROM web_content WHERE type='notice' AND status=1 AND IFNULL(deleted_at,'') = '' AND visible='all' AND (expire_at='' OR expire_at >= ?) ORDER BY is_top DESC, sort ASC, id DESC LIMIT 5");
$notice->execute([$today]);
$notices = $notice->fetchAll();
// 公告附件（弹窗里给下载链接；web_file.php 按 visible 鉴权）
$noticeFiles = [];
if ($notices) {
    $ids = array_map($fn = function ($n) { return (int)$n['id']; }, $notices);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stf = $pdo->prepare("SELECT id,content_id,name FROM web_file WHERE content_id IN ($ph) ORDER BY sort ASC, id ASC");
    $stf->execute($ids);
    foreach ($stf->fetchAll() as $fr) {
        $noticeFiles[(int)$fr['content_id']][] = ['id' => (int)$fr['id'], 'name' => (string)$fr['name']];
    }
}

// 课程预览
$courses = $pdo->query("SELECT id,name,type,price,`desc` FROM course WHERE IFNULL(deleted_at,'') = '' ORDER BY id ASC LIMIT 4")->fetchAll();

// 教练预览
$coaches = $pdo->query("SELECT id,name,avatar,intro,skill FROM coach WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY id ASC LIMIT 4")->fetchAll();

// 场地预览
$courts = $pdo->query("SELECT id,name,type FROM court WHERE status=1 AND IFNULL(deleted_at,'') = '' ORDER BY id ASC")->fetchAll();

require __DIR__ . '/header.php';
?>
<?php if ($banners): $bnCount = count($banners); ?>
<!-- 轮播图：原生JS实现，无框架；点击轮播【只弹窗不跳转】（弹窗内才给「查看详情」）
     ♿ 无障碍：自动轮播必须能被暂停（WCAG 2.2.2）→ 右下角暂停键；
        另有指示点 / 左右箭头 / 方向键；鼠标悬停或键盘聚焦时自动暂停。 -->
<style>
#banner{position:relative;height:220px}
#banner .slide{position:absolute;top:0;left:0;width:100%;height:100%;background:#1565c0;color:#fff;text-align:center;align-items:center;justify-content:center;font-size:22px;font-weight:bold;padding:0 16px}
#bnPrev,#bnNext{position:absolute;top:50%;transform:translateY(-50%);background:rgba(0,0,0,.35);color:#fff;border:0;width:30px;height:48px;font-size:22px;line-height:1;cursor:pointer;z-index:3}
#bnPrev{left:0}#bnNext{right:0}
#bnDots{position:absolute;left:0;right:0;bottom:8px;text-align:center;z-index:3}
#bnDots .bn-dot{width:9px;height:9px;border-radius:50%;border:0;padding:0;margin:0 3px;background:rgba(255,255,255,.45);cursor:pointer}
#bnDots .bn-dot.on{background:#fff}
#bnPause{position:absolute;right:8px;bottom:8px;z-index:3;background:rgba(0,0,0,.35);color:#fff;border:0;width:26px;height:26px;font-size:11px;line-height:1;cursor:pointer;border-radius:4px}
</style>
<div class="card" style="padding:0;overflow:hidden;background:#000;position:relative;">
    <div id="banner" role="region" aria-label="首页轮播图">
        <?php foreach ($banners as $i => $b): $bimg = trim((string)$b['image']); ?>
            <div class="slide" style="display:<?= $i === 0 ? 'flex' : 'none' ?>;"
                 aria-hidden="<?= $i === 0 ? 'false' : 'true' ?>"
                 aria-label="第 <?= $i + 1 ?> 张，共 <?= $bnCount ?> 张">
                <?php if ($bimg !== ''): ?>
                    <img src="<?= img_url($bimg) ?>" alt="<?= xclean($b['title']) ?>"
                         style="width:100%;height:100%;object-fit:cover;cursor:pointer"
                         onclick="showBanner(<?= (int)$b['id'] ?>)">
                <?php else: ?>
                    <span style="cursor:pointer" onclick="showBanner(<?= (int)$b['id'] ?>)"><?= xclean($b['content']) ?></span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($bnCount > 1): ?>
    <button type="button" id="bnPrev" aria-label="上一张" onclick="bnStep(-1)">‹</button>
    <button type="button" id="bnNext" aria-label="下一张" onclick="bnStep(1)">›</button>
    <div id="bnDots">
        <?php for ($i = 0; $i < $bnCount; $i++): ?>
            <button type="button" class="bn-dot<?= $i === 0 ? ' on' : '' ?>" aria-label="第 <?= $i + 1 ?> 张" onclick="bnGo(<?= $i ?>)"></button>
        <?php endfor; ?>
    </div>
    <button type="button" id="bnPause" aria-label="暂停轮播" aria-pressed="false" onclick="bnToggle()">❚❚</button>
    <?php endif; ?>
</div>
<script>
// 原生JS轮播：每 3 秒切换；带指示点 / 左右箭头 / 方向键 / 暂停键
(function () {
    var slides = document.querySelectorAll('#banner .slide');
    var dots = document.querySelectorAll('#bnDots .bn-dot');
    if (slides.length < 2) return;
    var idx = 0, timer = null, paused = false, DELAY = 3000;

    function show(n) {
        idx = (n + slides.length) % slides.length;
        for (var i = 0; i < slides.length; i++) {
            slides[i].style.display = (i === idx) ? 'flex' : 'none';
            slides[i].setAttribute('aria-hidden', i === idx ? 'false' : 'true');
            if (dots[i]) {
                if (i === idx) { dots[i].className = 'bn-dot on'; dots[i].setAttribute('aria-current', 'true'); }
                else { dots[i].className = 'bn-dot'; dots[i].removeAttribute('aria-current'); }
            }
        }
    }
    function next() { show(idx + 1); }
    function stop() { if (timer) { clearInterval(timer); timer = null; } }
    function start() { stop(); if (paused) return; timer = setInterval(next, DELAY); }

    // 暴露给按钮的 onclick（避免在 HTML 属性里拼 JS 字符串）
    window.bnGo   = function (n) { show(n); start(); };
    window.bnStep = function (d) { show(idx + d); start(); };
    window.bnToggle = function () {
        paused = !paused;
        var b = document.getElementById('bnPause');
        if (paused) { stop(); b.innerText = '▶'; b.setAttribute('aria-label', '播放轮播'); b.setAttribute('aria-pressed', 'true'); }
        else { start(); b.innerText = '❚❚'; b.setAttribute('aria-label', '暂停轮播'); b.setAttribute('aria-pressed', 'false'); }
    };

    var wrap = document.getElementById('banner').parentNode;
    wrap.addEventListener('mouseenter', stop);
    wrap.addEventListener('mouseleave', start);
    wrap.addEventListener('focusin', stop);
    wrap.addEventListener('focusout', start);
    wrap.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowLeft') { window.bnStep(-1); }
        else if (e.key === 'ArrowRight') { window.bnStep(1); }
    });
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) stop(); else start();   // 后台标签页不必空转
    });
    show(0);
    start();
})();
// 轮播点击 → 弹窗展示（大图 + 正文 + 可选「查看详情」；不直接跳转）
var bannerData = <?= json_encode($bannerData ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function showBanner(id) {
    var b = bannerData[id];
    if (!b) return;
    var h = '';
    if (b.img) h += '<img src="' + b.img + '" style="max-width:100%;border-radius:6px;margin-bottom:10px">';
    if (b.html) h += '<div style="word-break:break-all;">' + b.html + '</div>';
    if (b.link) h += '<div style="margin-top:12px"><a class="btn small" href="' + b.link + '" target="_blank" rel="noopener">查看详情</a></div>';
    openModal(b.title || '详情', h);
}
</script>
<?php endif; ?>

<!-- 机构简介 -->
<div class="card">
    <h2>机构简介</h2>
    <div style="line-height:1.8"><?= safe_html($intro) ?></div>
</div>

<!-- 公告栏：点击标题弹出公告详情（不再跳转独立页面） -->
<div class="card">
    <h2>最新公告 <a class="more" href="<?= site_url('news.php') ?>">更多公告 ›</a></h2>
    <?php if (!$notices): ?>
        <p style="color:#999">暂无公告</p>
    <?php else:
        $noticeData = [];
        foreach ($notices as $n) {
            $nid = (int)$n['id'];
            $noticeData[$nid] = [
                'title' => (string)$n['title'],
                'html'  => safe_html((string)$n['content']),   // 正文支持 HTML，弹窗直接按净化后的 HTML 渲染
                'time'  => (string)$n['created_at'],
                'files' => $noticeFiles[$nid] ?? [],
            ];
        }
        foreach ($notices as $n): ?>
        <div style="border-bottom:1px dashed #eee;padding:6px 0;">
            <a href="javascript:void(0)" onclick="showNotice(<?= (int)$n['id'] ?>)" style="font-weight:bold"><?= xclean($n['title']) ?></a>
            <span style="color:#666;margin-left:8px;font-size:12px;"><?= xclean(mb_substr(trim(strip_tags((string)$n['content'])),0,40,'UTF-8')) ?>…</span>
        </div>
    <?php endforeach; endif; ?>
</div>
<script>
// 首页公告弹窗数据（服务端注入并净化，前端点击弹出；files 为附件下载链接）
var noticeData = <?= json_encode($noticeData ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function showNotice(id) {
    var d = noticeData[id];
    if (!d) { return; }
    var h = '<div style="color:#999;font-size:12px;margin-bottom:8px;">发布时间：' + escapeHtml(d.time) + '</div>' +
        '<div style="word-break:break-all;line-height:1.8;">' + d.html + '</div>';
    if (d.files && d.files.length) {
        h += '<div style="margin-top:12px;border-top:1px dashed #eee;padding-top:8px;"><b style="font-size:13px">附件：</b>';
        for (var i = 0; i < d.files.length; i++) {
            h += '<div style="font-size:13px;line-height:2"><a href="<?= site_url('web_file.php') ?>?id=' + d.files[i].id + '" target="_blank">📎 ' + escapeHtml(d.files[i].name) + '</a></div>';
        }
        h += '</div>';
    }
    openModal(d.title, h);
}
</script>

<!-- 课程预览 -->
<div class="card">
    <h2>课程预览 <a class="more" href="<?= site_url('course.php') ?>">全部课程 ›</a></h2>
    <div class="stat-row">
        <?php foreach ($courses as $c): ?>
            <div class="stat-cell" style="width:25%">
                <div class="stat-box" style="text-align:left;border-left-color:#43a047">
                    <div style="font-weight:bold;font-size:16px;color:#222"><?= xclean($c['name']) ?></div>
                    <div class="lbl">类型：<?= xclean($c['type']) ?></div>
                    <div class="lbl">价格：¥<?= number_format($c['price'],2) ?></div>
                    <div class="lbl" style="margin-top:6px"><?= nl2br(xclean(mb_substr($c['desc'],0,60,'UTF-8'))) ?>…</div>
                    <button class="small" onclick="showCourseDetail(<?= (int)$c['id'] ?>)">查看详情</button>
                    <a href="<?= site_url('trial_book.php?course_id=' . (int)$c['id']) ?>" class="btn small gray">预约体验</a>
                    <button class="small gray" title="生成这门课的预约二维码"
                            onclick="qrCourse(<?= (int)$c['id'] ?>, <?= htmlspecialchars(json_encode($c['name'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>)">二维码</button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- 教练预览 -->
<div class="card">
    <h2>教练预览 <a class="more" href="<?= site_url('coach.php') ?>">全部教练 ›</a></h2>
    <div class="stat-row">
        <?php foreach ($coaches as $k): ?>
            <div class="stat-cell" style="width:25%">
                <div class="stat-box">
                    <?php if ($k['avatar']): ?>
                        <img src="<?= site_url($k['avatar']) ?>" alt="" style="width:80px;height:80px;border:1px solid #ddd;">
                    <?php else: ?>
                        <div style="width:80px;height:80px;background:#eee;line-height:80px;display:inline-block;color:#999;">无图</div>
                    <?php endif; ?>
                    <div style="font-weight:bold;margin-top:6px;"><?= xclean($k['name']) ?></div>
                    <div class="lbl"><?= xclean($k['skill']) ?></div>
                    <button class="small" onclick="showCoachDetail(<?= (int)$k['id'] ?>)">查看详情</button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- 场地预览 -->
<div class="card">
    <h2>场地介绍</h2>
    <table class="grid">
        <tr><th>场地名称</th><th>类型</th></tr>
        <?php foreach ($courts as $ct): ?>
            <tr><td><?= xclean($ct['name']) ?></td><td><?= xclean($ct['type']) ?></td></tr>
        <?php endforeach; ?>
    </table>
</div>

<div class="card" style="text-align:center;">
    <a href="<?= site_url('trial_book.php') ?>">预约体验课</a>
    &nbsp;
    <a href="<?= site_url('message.php') ?>" class="btn gray">在线咨询</a>
</div>

<!-- 二维码：前端本地生成（static/js/qr-pack.js，合并包），不请求任何在线接口 -->
<script src="<?= site_url('static/js/qr-pack.js') ?>"></script>
<script>
function qrCourse(id, name) {
    var url = '<?= site_url('trial_book.php?course_id=') ?>' + id;
    qrCode.modal(name + ' · 预约二维码', url, {
        tip: '扫码打开预约表单，课程已自动选中',
        filename: '预约二维码-' + name,
        alt: name + ' 预约二维码'
    });
}
</script>
<?php require __DIR__ . '/footer.php'; ?>
