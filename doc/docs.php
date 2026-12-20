<?php
/**
 * 文档中心（2026-12-18 建立）
 * 统一入口：把散落的手册、说明按读者分类，避免「文档藏在哪都不知道」。
 * 独立页面，不引入前台 header/footer（避免嵌套），只引 config.php 取 site_url/xclean。
 */
$pageTitle = '使用文档中心';
require_once __DIR__ . '/../config.php';

// 面向用户的文档：[图标字, 标题, 面向谁, 一句话说明, 链接, 链接文字, 标签, 标签色]
// ⚠️ 技术文档（README / 部署清单等）不部署到主机，不在这里出现，避免死链。
$docs = [
    ['01', '学员端图文手册', '学员 / 家长',
     '25 步截图教学，从登录、查看课表到扫码签到，跟着点就能用。',
     'doc/manual_student.php', '打开图文手册 ›', '最简单', 'green'],
    ['02', '各角色使用说明', '管理员 / 教练 / 学员 / 家长 / 访客',
     '五类角色的完整操作指南，含业务规则、常见问题、权限矩阵与安全须知。支持关键词搜索。',
     'doc/manual_roles.php', '打开角色手册 ›', '最全面', 'blue'],
];

// 按角色的推荐入口
$recommend = [
    ['学员', 'doc/manual_student.php', '图文手册（跟着截图点）'],
    ['家长', 'doc/manual_student.php', '图文手册（跟着截图点）'],
    ['教练', 'doc/manual_roles.php', '角色手册 · 教练章节'],
    ['管理员', 'doc/manual_roles.php', '角色手册 · 管理员章节'],
    ['访客', 'doc/manual_roles.php', '角色手册 · 访客章节'],
];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= xclean($pageTitle) ?></title>
<style>
:root { --accent:#1f6feb; --ink:#1c2733; --muted:#5b6b7c; --line:#e5e8eb; }
* { box-sizing:border-box; }
body { font-family:"Microsoft YaHei","PingFang SC",sans-serif; color:var(--ink); background:#f6f8fb; margin:0; line-height:1.7; }
.wrap { max-width:920px; margin:0 auto; padding:40px 24px 64px; }
a { color:var(--accent); }
.top { margin-bottom:28px; font-size:13px; }
.top a { text-decoration:none; }
h1 { font-size:28px; margin:0 0 6px; color:var(--accent); }
.sub { color:var(--muted); margin:0 0 28px; font-size:14px; }
.ver { display:inline-block; background:#eef4ff; color:#2c5aa0; border-radius:14px; padding:3px 12px; font-size:12px; margin-bottom:26px; }
.card { display:block; background:#fff; border:1px solid var(--line); border-radius:12px; padding:20px 22px; margin-bottom:14px; text-decoration:none; color:inherit; transition:border-color .15s,transform .15s; }
.card:hover { border-color:var(--accent); transform:translateY(-2px); }
.card-hd { display:flex; align-items:center; gap:12px; margin-bottom:8px; }
.card-no { font-size:12px; color:#fff; background:var(--accent); border-radius:6px; padding:2px 8px; }
.card h2 { font-size:18px; margin:0; }
.badge { font-size:11px; padding:2px 9px; border-radius:10px; background:#eef4ff; color:#2c5aa0; margin-left:auto; }
.badge.green { background:#e8f7ee; color:#2e7d32; }
.badge.gray { background:#f0f1f3; color:#666; }
.who { color:var(--muted); font-size:12px; margin-bottom:6px; }
.desc { font-size:14px; margin:0 0 10px; }
.go { font-size:14px; font-weight:600; }
.rec { background:#fff; border:1px solid var(--line); border-radius:12px; padding:18px 22px; margin-top:28px; }
.rec h3 { font-size:15px; margin:0 0 10px; }
.rec table { width:100%; border-collapse:collapse; font-size:13px; }
.rec td { padding:6px 8px; border-bottom:1px solid #f0f1f3; }
.rec tr:last-child td { border-bottom:none; }
.foot { text-align:center; color:#aaa; font-size:12px; margin-top:32px; }
</style>
</head>
<body>
<div class="wrap">
  <div class="top"><a href="<?= site_url('index.php') ?>">‹ 返回首页</a></div>
  <h1>使用文档中心</h1>
  <p class="sub">按你的身份选一份文档，不用在文件堆里找。</p>
  <div class="ver">系统 v1.0.0 · 库结构 v17 · 更新 2026-12-18</div>

  <?php foreach ($docs as $d): ?>
    <?php [$no, $title, $who, $desc, $url, $linkText, $badge, $badgeCls] = $d; ?>
  <a class="card" href="<?= site_url($url) ?>">
    <div class="card-hd">
      <span class="card-no"><?= $no ?></span>
      <h2><?= xclean($title) ?></h2>
      <span class="badge <?= xclean($badgeCls) ?>"><?= xclean($badge) ?></span>
    </div>
    <div class="who">面向：<?= xclean($who) ?></div>
    <p class="desc"><?= xclean($desc) ?></p>
    <span class="go"><?= xclean($linkText) ?></span>
  </a>
  <?php endforeach; ?>

  <div class="rec">
    <h3>按角色快速选</h3>
    <table>
      <?php foreach ($recommend as $r): ?>
      <tr>
        <td style="width:90px"><b><?= xclean($r[0]) ?></b></td>
        <td><a href="<?= site_url($r[1]) ?>"><?= xclean($r[2]) ?></a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <div class="foot">培训系统 · 文档中心 · 三份文档各司其职，内容只在一处维护</div>
</div>
</body>
</html>
