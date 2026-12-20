<?php
// 导出中心：选择数据类型 + 月份 → 预览条数 → 下载（复用 admin/export.php 的导出实现）
require_once __DIR__ . '/../auth.php';
require_admin_perm('report');
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '导出中心';

$month = (string)($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$mStart = $month . '-01 00:00:00';
$mEnd   = date('Y-m-t 23:59:59', strtotime($mStart));

/** 可导出类型（键与 admin/export.php 的 case 一致） */
$defs = [
    'student'    => ['学员名册', 'people', '全量学员档案（含监护人）', 'student', ''],
    'finance'    => ['财务流水', 'finance', '当月缴费/退费明细', 'finance', 'created_at'],
    'lesson'     => ['课时流水', 'finance', '当月课时增减明细', 'lesson_log', 'created_at'],
    'contract'   => ['合同台账', 'contract', '全部合同', 'contract', ''],
    'attendance' => ['签到记录', 'people', '当月考勤', 'attendance', 'sign_at'],
    'refund'     => ['退费申请', 'finance', '当月退费申请', 'refund_apply', 'created_at'],
];

$preview = [];
foreach ($defs as $key => $d) {
    if (!admin_can($d[1])) continue;
    $table = $d[3]; $col = $d[4];
    try {
        if ($col !== '') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $col BETWEEN ? AND ?");
            $st->execute([$mStart, $mEnd]);
            $preview[$key] = (int)$st->fetchColumn();
        } else {
            $preview[$key] = (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        }
    } catch (Throwable $e) { $preview[$key] = -1; }
}
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>导出中心</h2>
  <p style="color:#646a73;font-size:13px;margin:0 0 14px">
    选择数据类型与月份，核对条数后下载 CSV（UTF-8 BOM，Excel 可直接打开）。导出逻辑与既有导出一致。
  </p>
  <form method="get" action="<?= site_url('admin/export_hub.php') ?>" style="display:flex;gap:8px;align-items:center;margin-bottom:16px">
    <label for="month">月份：</label>
    <input type="month" id="month" name="month" value="<?= xclean($month) ?>">
    <button type="submit">查看条数</button>
  </form>

  <div class="table-wrap"><table class="grid">
    <thead><tr><th>数据类型</th><th>说明</th><th style="width:100px"><?= xclean($month) ?> 条数</th><th style="width:110px">操作</th></tr></thead>
    <tbody>
    <?php foreach ($defs as $key => $d): ?>
      <?php if (!admin_can($d[1])) continue; ?>
      <tr>
        <td><b><?= xclean($d[0]) ?></b></td>
        <td style="color:#666"><?= xclean($d[2]) ?></td>
        <td><?= isset($preview[$key]) ? ($preview[$key] < 0 ? '—' : (int)$preview[$key]) : '—' ?></td>
        <td><a href="<?= site_url('admin/export.php?type=' . $key . '&month=' . $month) ?>" class="btn small">下载 CSV</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p style="color:#999;font-size:12px;margin-top:12px">
    提示：财务/课时/签到/退费按所选月份过滤；学员名册与合同台账为全量导出。数据量大时导出可能需要几秒。
  </p>
</div>
<?php require __DIR__ . '/footer.php'; ?>
