<?php
/**
 * 各角色使用说明手册（由 2.html 重构，2026-12-18）
 * CSS 与正文片段都收在 doc/ 目录内。
 */
$pageTitle = '各角色使用说明手册';
require_once __DIR__ . '/../config.php';
// [样式类, 锚点, 标题]
$toc = [
    ['', 'overview', '系统概述'],
    ['', 'roles', '角色总览与入口'],
    ['', 'admin', '管理员使用说明'],
    ['sub', 'admin-login', '登录与安全'],
    ['sub', 'admin-dashboard', '仪表盘'],
    ['sub', 'admin-student', '人员管理（学员/教练）'],
    ['sub', 'admin-schedule', '排课考勤与请假补课'],
    ['sub', 'admin-finance', '财务与退费审批'],
    ['sub', 'admin-contract', '合同与协议'],
    ['sub', 'admin-report', '导出与经营报表'],
    ['sub', 'admin-notice', '通知内容与预约'],
    ['sub', 'admin-mail', '邮件通知'],
    ['sub', 'admin-legal', '合规公示（四川·成都）'],
    ['sub', 'admin-tax', '税务申报'],
    ['sub', 'admin-loop-fourth', 'v14 教学体验与经营闭环'],
    ['sub', 'admin-system', '系统设置与运维'],
    ['', 'coach', '教练使用说明'],
    ['', 'student', '学员使用说明'],
    ['', 'parent', '家长使用说明'],
    ['', 'guest', '访客使用说明（前台官网）'],
    ['', 'faq', '常见问题 FAQ'],
    ['', 'matrix', '角色权限矩阵'],
    ['', 'security', '安全须知'],
    ['', 'newfeatures', '近期新增功能（v15-v17）'],
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= xclean($pageTitle) ?></title>
<link rel="stylesheet" href="<?= site_url('doc/manual-roles.css') ?>">
</head>
<body>
<div class="shell">
<nav class="toc">
  <div class="toc-title">目录</div>
  <?php foreach ($toc as [$cls, $anchor, $label]): ?>
  <a <?= $cls !== '' ? 'class="' . xclean($cls) . '" ' : '' ?>href="#<?= xclean($anchor) ?>"><?= xclean($label) ?></a>
  <?php endforeach; ?>
</nav>
<main class="main">
<header class="cover">
  <div class="eyebrow">USER MANUAL · 使用说明手册</div>
  <h1>羽毛球培训管理系统<br>各角色使用说明</h1>
  <p class="sub">面向管理员、教练、学员、家长与访客五类用户的完整操作指南。按角色查找你的章节，即可快速上手系统。</p>
  <div class="meta">
    <span>系统 v1.0.0 · 更新 2026-12-18</span>
    <span>适用部署：Apache 虚拟主机 / PHP 8.4 / SQLite</span>
  </div>
</header>
<?php require __DIR__ . '/_content.php'; ?>
</main>
</div>

<!-- 全文搜索：按 section 分块过滤 + 命中高亮，纯前端无外部依赖 -->
<div class="doc-search-bar" id="docSearchBar">
  <input type="search" id="docSearch" placeholder="搜索手册内容（如：签到、退费、二维码）" autocomplete="off" aria-label="搜索手册">
  <span class="doc-search-count" id="docSearchCount"></span>
  <button type="button" class="doc-search-clear" id="docSearchClear" title="清空（Esc）">清空</button>
</div>
<script>
(function () {
  var input = document.getElementById('docSearch');
  var count = document.getElementById('docSearchCount');
  var clear = document.getElementById('docSearchClear');
  var main  = document.querySelector('main.main');
  if (!input || !main) return;
  var sections = Array.prototype.slice.call(main.querySelectorAll('section'));
  // 预建索引：每个 section 的纯文本（小写），避免每次输入都重复取 textContent
  var index = sections.map(function (s) { return s.textContent.toLowerCase(); });
  var timer = null;

  function clearMarks() {
    // 先快照再替换：querySelectorAll 是实时列表，边遍历边替换会跳过节点
    var marks = Array.prototype.slice.call(main.querySelectorAll('mark.doc-hit'));
    marks.forEach(function (m) {
      if (m.parentNode) m.parentNode.replaceChild(document.createTextNode(m.textContent), m);
    });
    main.normalize();
  }

  function highlightIn(node, kw) {
    if (!kw) return 0;
    var walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT, null, false);
    var texts = [], t, n = 0;
    while ((t = walker.nextNode())) {
      if (t.nodeValue.toLowerCase().indexOf(kw) !== -1 && t.parentNode.tagName !== 'SCRIPT') texts.push(t);
    }
    texts.forEach(function (txt) {
      var low = txt.nodeValue.toLowerCase(), parts = [], pos = 0, at;
      while ((at = low.indexOf(kw, pos)) !== -1) {
        if (at > pos) parts.push(document.createTextNode(txt.nodeValue.slice(pos, at)));
        var mark = document.createElement('mark');
        mark.className = 'doc-hit';
        mark.textContent = txt.nodeValue.slice(at, at + kw.length);
        parts.push(mark); n++;
        pos = at + kw.length;
      }
      if (pos < txt.nodeValue.length) parts.push(document.createTextNode(txt.nodeValue.slice(pos)));
      parts.forEach(function (p) { txt.parentNode.insertBefore(p, txt); });
      txt.parentNode.removeChild(txt);
    });
    return n;
  }

  function run() {
    var kw = input.value.trim().toLowerCase();
    clearMarks();
    if (!kw) {
      sections.forEach(function (s) { s.style.display = ''; });
      count.textContent = '';
      return;
    }
    var hits = 0, marked = 0;
    sections.forEach(function (s, i) {
      var match = index[i].indexOf(kw) !== -1;
      s.style.display = match ? '' : 'none';
      if (match) { hits++; marked += highlightIn(s, kw); }
    });
    count.textContent = hits ? ('找到 ' + hits + ' 个章节 · ' + marked + ' 处高亮') : '未找到匹配内容';
  }

  input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 120); });
  input.addEventListener('keydown', function (e) { if (e.key === 'Escape') { input.value = ''; run(); input.blur(); } });
  clear.addEventListener('click', function () { input.value = ''; run(); input.focus(); });
})();
</script>
</body>
</html>
