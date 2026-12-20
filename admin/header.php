<?php
// 管理员后台公共头部 - 强制登录校验+左侧菜单+顶部导航
require_once __DIR__ . '/../auth.php';
require_admin_login();
// 无 cron 环境（如 InfinityFree 免费版）的兜底：请求收尾时每天触发一次预警扫描
if (!defined('CRON_TRIGGER_OFF')) {
    require_once __DIR__ . '/../lib/cron_trigger.php';
    cron_trigger_register();
}
$admin = current_admin();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
// 分组导航：key=分组 id，title=组名，icon=组图标，open=默认是否展开，items=菜单项
// 说明：只改展示结构，菜单项一个不少，业务文件不受影响。
$navGroups = [
    'overview' => [
        'title' => '概览', 'open' => true,
        'items' => [
            'index.php' => '仪表盘',
            'search.php' => '全局搜索',
            'inbox.php' => '消息中心',
            'calendar.php' => '预约看板',
        ],
    ],
    'people' => [
        'title' => '人员与教学', 'open' => true,
        'items' => [
            // 学员/教练/管理员整合为统一入口（内部标签切换）
            'people.php'   => '人员管理',
            'course.php'   => '课程管理',
            'court.php'    => '场地管理',
            // 排课模板已并入排课管理（内部标签切换）
            'schedule_hub.php' => '排课管理',
            'classes.php'  => '班级编排',
            'leave.php'    => '请假审核',
            'makeup.php'   => '补课申请',   // v13：学员自助提交的补课申请确认
            'review.php'   => '课后点评',
            'student_eval.php' => '成长档案',
            'injury.php'   => '异常记录',      // v13：上课伤病/异常留痕 + 家长确认
            'student_file.php' => '材料归档',  // v13：体检表/保险单等敏感材料
            'student_import.php' => '批量导入学员', // v14：CSV 批量开通学员账号
        ],
    ],
    'finance' => [
        'title' => '财务与合同', 'open' => true,
        'items' => [
            // 合同/合同模板/教练协议整合为统一入口（内部标签切换）
            'contract_hub.php' => '合同与协议',
            'finance.php'      => '财务管理',
            'refund.php'       => '退费申请',
            'tax.php'          => '税务申报',
            'coach_settle.php' => '课酬结算',
            'expense.php'      => '支出登记',      // v14：房租/水电/器材等非课酬支出
            'month_close.php'  => '月结锁定',      // v14：封账，锁定后该月流水不可再改
            'print_log.php'    => '打印留痕',      // v14：收据/证明/成长报告的打印记录
            'lesson_log.php'   => '课时流水',
            'supervise.php'    => '监管台账',
            'report.php'       => '经营报表',
            'export_hub.php'   => '导出中心',
        ],
    ],
    'ops' => [
        'title' => '运营与提醒', 'open' => false,
        'items' => [
            'alert.php'         => '流失预警',
            'mail.php'          => '邮件通知',
            'message_admin.php' => '留言管理',
            'trial_admin.php'   => '体验预约',
            'scan_diag.php'     => '扫码诊断',
        ],
    ],
    'system' => [
        'title' => '系统与数据', 'open' => false,
        'items' => [
            'site_config.php'  => '基础信息',
            'web_config.php'   => '内容配置',
            'operation_log.php'=> '操作日志',
            'timeline.php'     => '操作回放',
            'health_check.php' => '数据体检',
            'host_check.php'   => '环境自检',
            'recycle.php'      => '回收站',
            'backup.php'       => '数据库备份',
            'supabase.php'     => '云端同步',
            'db_admin.php'     => '数据库管理',
            'system_mode.php'  => '系统模式',
        ],
    ],
];

// 当前页所在分组（用于自动展开 + 高亮）
$curGroup = '';
foreach ($navGroups as $gid => $g) {
    if (isset($g['items'][$cur])) { $curGroup = $gid; break; }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
<title><?= isset($pageTitle) ? xclean($pageTitle) : '后台管理' ?> - <?= xclean($_siteName) ?></title>
<link rel="stylesheet" href="<?= asset_url('static/css/common.css') ?>">
<link rel="icon" href="<?= site_url('static/img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" href="<?= site_url('static/img/favicon-32.png') ?>" sizes="32x32">
<link rel="apple-touch-icon" href="<?= site_url('static/img/apple-touch-icon.png') ?>" sizes="180x180">
<style>
/* 后台布局：左侧分组菜单+右侧内容 */
.admin-layout { display: table; width: 100%; table-layout: fixed; }
.admin-side  { display: table-cell; width: 160px; vertical-align: top; background: #1a1a1a; }
.admin-main  { display: table-cell; vertical-align: top; padding: 0 12px; }

/* 分组标题：可点击折叠 */
.nav-group-title {
    display: block; width: 100%; text-align: left;
    background: #242424; color: #e8e8e8;
    border: none; border-bottom: 1px solid #333;
    padding: 11px 12px; font-size: 13px; font-weight: 600;
    cursor: pointer; user-select: none;
}
.nav-group-title:hover { background: #2e2e2e; }
.nav-group-title .g-name { flex: 1; }
.nav-group-title .g-arrow { float: right; font-size: 10px; color: #888; transition: transform .15s; }
.nav-group.open .nav-group-title .g-arrow { transform: rotate(90deg); }
.nav-group-title .g-count {
    float: right; margin-right: 8px; font-size: 10px; font-weight: 400;
    color: #999; background: #3a3a3a; padding: 1px 6px; border-radius: 10px;
}

/* 分组内的菜单项 */
.admin-side a.nav-item {
    display: block; color: #cfcfcf; padding: 9px 12px 9px 24px;
    border-bottom: 1px solid #2a2a2a; font-size: 13px; text-decoration: none;
}
.admin-side a.nav-item:hover { background: #2b2b2b; color: #fff; text-decoration: none; }
.admin-side a.nav-item.active { background: #1565c0; color: #fff; font-weight: 600; }
.nav-group:not(.open) .nav-items { display: none; }
/* 搜索命中时强制显示（优先级高于上面的折叠规则） */
.nav-group.search-hit .nav-items { display: block; }

/* 小屏菜单项缩进取消 */
.nav-search { display: none; }

/* 菜单开关：仅小屏出现 */
.nav-toggle { display: none; }

/* ---------- 移动端：侧边菜单收进抽屉 ----------
   原先小屏是把 16 个菜单项横排成好几行，既占屏幕又容易误点，
   改为「一条按钮 + 展开/收起」，默认收起，点开才是完整菜单。 */
@media (max-width: 768px) {
    .admin-layout { display: block; }
    .admin-main { display: block; width: 100%; padding: 0; }
    .admin-main .wrap { padding: 8px; }

    .nav-toggle {
        display: block;
        width: 100%;
        text-align: left;
        background: #2b2b2b;
        color: #fff;
        border: none;
        border-bottom: 1px solid #444;
        padding: 11px 14px;
        font-size: 14px;
        cursor: pointer;
    }
    .nav-toggle:active { background: #1565c0; }

    .admin-side { display: none; width: 100%; }
    .admin-side.open { display: block; }

    /* 抽屉里的菜单搜索框 */
    .nav-search {
        display: block; width: calc(100% - 20px); margin: 10px;
        padding: 9px 10px; border: 1px solid #444; border-radius: 6px;
        background: #2b2b2b; color: #fff; font-size: 14px; box-sizing: border-box;
    }
    .nav-search::placeholder { color: #888; }

    .admin-side a.nav-item { padding: 12px 14px 12px 26px; font-size: 14px; }
    /* 搜索命中时强制展开对应分组并显示命中项 */
    .nav-group.search-hit .nav-items { display: block; }

    /* 顶部条：账号与退出按钮在小屏上也排一行 */
    .topbar { padding: 0 10px; }
    .topbar .logo { font-size: 14px; }
}
</style>
</head>
<body>
<div class="topbar">
    <div class="wrap" style="display:table;width:100%;table-layout:fixed">
        <span class="logo">后台管理 · <?= xclean($admin['realname'] ?: $admin['username']) ?></span>
        <span class="menu">
            <form method="get" action="<?= site_url('admin/search.php') ?>" style="display:inline-block;margin:0 8px 0 0">
                <input type="text" name="q" id="globalSearch" placeholder="搜索… /" style="width:150px;padding:4px 8px;border:1px solid #555;border-radius:4px;background:#333;color:#fff;font-size:12px" aria-label="全局搜索">
            </form>
            <a href="<?= site_url('index.php') ?>" target="_blank">查看前台</a>
            <a href="<?= site_url('admin/logout.php') ?>" style="color:#ffd54f">退出</a>
        </span>
    </div>
</div>
<div class="wrap" style="padding:0;">
<div class="admin-layout">
<button type="button" class="nav-toggle" id="navToggle" aria-controls="adminSide" aria-expanded="false">展开菜单</button>
<div class="admin-side" id="adminSide">
    <input type="text" class="nav-search" id="navSearch" placeholder="搜索菜单…" aria-label="搜索菜单">
    <?php foreach ($navGroups as $gid => $g): ?>
        <?php
        // 默认展开 + 当前页所在组强制展开
        $groupOpen = $g['open'] || $gid === $curGroup;
        ?>
        <div class="nav-group <?= $groupOpen ? 'open' : '' ?>" data-group="<?= $gid ?>">
            <?php
            // 按细粒度权限过滤菜单：无权限的项不显示、计数同步、空组不渲染
            $visible = [];
            foreach ($g['items'] as $f => $label) {
                $np = admin_page_perm($f);
                if ($np === '@deny') continue;                    // 未登记权限的页面不显示
                if ($np !== '@public' && !admin_can($np)) continue;
                $visible[$f] = $label;
            }
            if (!$visible) continue;
            ?>
            <button type="button" class="nav-group-title" aria-expanded="<?= $groupOpen ? 'true' : 'false' ?>">
                <span class="g-arrow">▶</span>
                <span class="g-count"><?= count($visible) ?></span>
                <span class="g-name"><?= $g['title'] ?></span>
            </button>
            <div class="nav-items">
                <?php foreach ($visible as $f => $label): ?>
                    <a href="<?= site_url('admin/' . $f) ?>"
                       class="nav-item <?= $f === $cur ? 'active' : '' ?>"
                       data-label="<?= xclean($label) ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<script>
(function () {
    var btn   = document.getElementById('navToggle');
    var side  = document.getElementById('adminSide');
    var search= document.getElementById('navSearch');
    if (!side) return;

    function isNarrow() { return window.matchMedia('(max-width: 768px)').matches; }

    /* ---------- 小屏抽屉开关 ---------- */
    function setOpen(open) {
        side.classList.toggle('open', open);
        if (btn) {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            btn.textContent = open ? '收起菜单' : '展开菜单';
        }
    }
    if (btn) btn.addEventListener('click', function () { setOpen(!side.classList.contains('open')); });

    /* ---------- 分组折叠：点击组标题切换，并记住状态 ----------
       localStorage 存 {组id: true/false} 作为对默认状态的显式覆盖；
       当前页所在组始终展开（PHP 已加 .open，这里不覆盖）。 */
    var STORE_KEY = 'adminNavGroups';
    function loadState() {
        try {
            var v = JSON.parse(localStorage.getItem(STORE_KEY) || '{}');
            return (v && typeof v === 'object') ? v : {};
        } catch (e) { return {}; }
    }
    function saveState(s) {
        try { localStorage.setItem(STORE_KEY, JSON.stringify(s)); } catch (e) {}
    }
    var saved = loadState();
    side.querySelectorAll('.nav-group').forEach(function (g) {
        var title = g.querySelector('.nav-group-title');
        if (!title) return;
        var gid = g.dataset.group;
        var isCurrent = !!g.querySelector('.nav-item.active');
        // 默认由 PHP 的 .open 决定；localStorage 有显式值则用之；当前页组强制展开
        var shouldOpen = isCurrent
            ? true
            : (Object.prototype.hasOwnProperty.call(saved, gid)
                ? !!saved[gid]
                : g.classList.contains('open'));
        g.classList.toggle('open', shouldOpen);
        title.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');

        title.addEventListener('click', function () {
            var nowOpen = g.classList.toggle('open');
            title.setAttribute('aria-expanded', nowOpen ? 'true' : 'false');
            var s = loadState();
            s[gid] = nowOpen;
            saveState(s);
        });
    });

    /* ---------- 菜单搜索（小屏抽屉）----------
       输入关键词：命中项显示，所在组强制展开；无命中的组隐藏。 */
    if (search) {
        search.addEventListener('input', function () {
            var kw = search.value.trim().toLowerCase();
            side.querySelectorAll('.nav-group').forEach(function (g) {
                var hit = 0;
                g.querySelectorAll('.nav-item').forEach(function (a) {
                    var text = (a.dataset.label || a.textContent).toLowerCase();
                    var show = !kw || text.indexOf(kw) >= 0;
                    a.style.display = show ? '' : 'none';
                    if (show) hit++;
                });
                g.style.display = (!kw || hit > 0) ? '' : 'none';
                // 用 search-hit 强制展开命中组，不改 .open（避免污染用户折叠记忆）
                g.classList.toggle('search-hit', !!(kw && hit > 0));
            });
        });
    }

    /* ---------- 点击菜单项后收起抽屉 ---------- */
    side.addEventListener('click', function (e) {
        if (isNarrow() && e.target && e.target.classList && e.target.classList.contains('nav-item')) setOpen(false);
    });

    /* 从窄屏放大到宽屏时清掉抽屉状态 */
    window.addEventListener('resize', function () { if (!isNarrow()) setOpen(false); });
})();
</script>
<style>
/* 内嵌模式（统一入口的 iframe）：仅在 <html class="embed-mode"> 时隐藏侧栏。
   ⚠️ 规则必须带 .embed-mode 前缀：无条件的 .admin-side{display:none} 会让外层导航也消失。 */
html.embed-mode .admin-side { display: none !important; }
/* iframe 内不再重复显示顶栏（外层统一页已有顶栏），否则视觉上像「只有顶栏没有正文」 */
html.embed-mode .topbar { display: none !important; }
html.embed-mode .admin-main { display: block !important; width: 100% !important; padding: 0 !important; }
html.embed-mode .admin-main .wrap { padding: 0 !important; }
html.embed-mode .footer { margin-top: 20px; padding-top: 12px; border-top: 1px solid #eef0f2; }
</style>
<script>
// 仅当本页运行在 iframe 内时给 <html> 加 embed-mode —— 不依赖 URL 参数，
// 因此 iframe 内的任何跳转（含 header('Location:')）都不会冒出第二套侧栏。
try {
  if (window.self !== window.top) document.documentElement.className += ' embed-mode';
} catch (e) { }
// 全局快捷键：按 / 聚焦顶部搜索框（在输入框内时不拦截，避免影响正常打字）
document.addEventListener('keydown', function (e) {
  if (e.key !== '/' || e.ctrlKey || e.altKey || e.metaKey) return;
  var t = e.target;
  if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.isContentEditable)) return;
  var box = document.getElementById('globalSearch');
  if (box) { e.preventDefault(); box.focus(); box.select(); }
});
</script>
<div class="admin-main">
<div class="wrap">
