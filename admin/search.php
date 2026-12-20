<?php
// 全局搜索：一次搜学员/教练/管理员/合同/排课/课程/场地，按权限过滤结果
require_once __DIR__ . '/../auth.php';
require_admin_login();
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '全局搜索';

$q = trim(v_get('q', '', false));
$q = mb_substr($q, 0, 40);

/**
 * 搜索结果分组定义。
 * perm：访问该模块所需权限；null=登录即可。
 * link：详情链接生成（用 id）。
 * where：LIKE 搜索的字段（SQL 片段，字段名来自本文件硬编码白名单）。
 */
$groups = [
    '学员' => ['perm' => 'people', 'table' => 'student', 'fields' => ['name', 'phone'],
        'link' => fn($r) => site_url('admin/student.php?act=edit&id=' . (int)$r['id']),
        'label' => fn($r) => xclean($r['name']) . ' <span style="color:#999">· ' . xclean($r['phone']) . '</span>'],
    '教练' => ['perm' => 'people', 'table' => 'coach', 'fields' => ['name', 'phone'],
        'link' => fn($r) => site_url('admin/coach.php?act=edit&id=' . (int)$r['id']),
        'label' => fn($r) => xclean($r['name']) . ' <span style="color:#999">· ' . xclean($r['phone']) . '</span>'],
    '管理员' => ['perm' => 'admins', 'table' => 'users', 'fields' => ['username', 'realname'],
        'link' => fn($r) => site_url('admin/user.php?act=edit&id=' . (int)$r['id']),
        'label' => fn($r) => xclean($r['realname']) . ' <span style="color:#999">@' . xclean($r['username']) . '</span>'],
    '合同' => ['perm' => 'contract', 'table' => 'contract', 'fields' => ['no', 'title'],
        'link' => fn($r) => site_url('admin/contract_view.php?id=' . (int)$r['id']),
        'label' => fn($r) => xclean($r['no']) . ' <span style="color:#999">· ' . xclean($r['title'] ?? '') . '</span>'],
    '课程' => ['perm' => 'course', 'table' => 'course', 'fields' => ['name', 'type'],
        'link' => fn($r) => site_url('admin/course.php?act=edit&id=' . (int)$r['id']),
        'label' => fn($r) => xclean($r['name'])],
    '场地' => ['perm' => 'course', 'table' => 'court', 'fields' => ['name', 'type'],
        'link' => fn($r) => site_url('admin/court.php?act=edit&id=' . (int)$r['id']),
        'label' => fn($r) => xclean($r['name'])],
];

// 排课单独处理：按 ID 或备注/学员姓名搜
$scheduleHits = [];
if ($q !== '' && admin_can('schedule')) {
    $like = '%' . $q . '%';
    if (ctype_digit($q)) {
        $st = $pdo->prepare('SELECT id,start_time,status,remark FROM schedule WHERE id=? LIMIT 20');
        $st->execute([(int)$q]);
    } else {
        $st = $pdo->prepare('SELECT id,start_time,status,remark FROM schedule WHERE remark LIKE ? ORDER BY start_time DESC LIMIT 20');
        $st->execute([$like]);
    }
    $scheduleHits = $st->fetchAll(PDO::FETCH_ASSOC);
}

$results = [];
$total = 0;
if ($q !== '') {
    $like = '%' . $q . '%';
    foreach ($groups as $gname => $g) {
        if ($g['perm'] !== null && !admin_can($g['perm'])) continue;   // 无权限的分组不搜
        $where = implode(' OR ', array_map(fn($f) => "$f LIKE ?", $g['fields']));
        $st = $pdo->prepare("SELECT id," . implode(',', $g['fields']) . " FROM {$g['table']} WHERE $where ORDER BY id DESC LIMIT 20");
        $st->execute(array_fill(0, count($g['fields']), $like));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) { $results[$gname] = ['cfg' => $g, 'rows' => $rows]; $total += count($rows); }
    }
    if ($scheduleHits) { $total += count($scheduleHits); }
}
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>全局搜索</h2>
  <p style="color:#646a73;font-size:13px;margin:0 0 14px">输入姓名、手机号、合同号、课程名或排课编号，一次搜遍常用模块。仅显示你有权限查看的结果。</p>
  <form method="get" action="<?= site_url('admin/search.php') ?>" style="display:flex;gap:8px;max-width:640px;margin-bottom:18px">
    <input type="text" name="q" value="<?= xclean($q) ?>" placeholder="搜索学员 / 教练 / 合同 / 排课…" style="flex:1" autofocus>
    <button type="submit">搜索</button>
  </form>

  <?php if ($q === ''): ?>
    <div class="msg">请输入关键词开始搜索。</div>
  <?php elseif ($total === 0): ?>
    <div class="msg">没有找到与「<?= xclean($q) ?>」相关的结果。</div>
  <?php else: ?>
    <p style="color:#646a73;font-size:13px">共找到 <b><?= (int)$total ?></b> 条结果（每组最多 20 条）</p>
    <?php foreach ($results as $gname => $r): ?>
      <h3 style="font-size:14px;margin:18px 0 6px"><?= xclean($gname) ?> <span style="color:#999;font-weight:400">(<?= count($r['rows']) ?>)</span></h3>
      <div class="table-wrap"><table class="grid">
        <tbody>
        <?php foreach ($r['rows'] as $row): ?>
          <tr><td><a href="<?= $r['cfg']['link']($row) ?>"><?= $r['cfg']['label']($row) ?></a></td>
              <td style="width:70px;color:#999">#<?= (int)$row['id'] ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endforeach; ?>

    <?php if ($scheduleHits): ?>
      <h3 style="font-size:14px;margin:18px 0 6px">排课 <span style="color:#999;font-weight:400">(<?= count($scheduleHits) ?>)</span></h3>
      <div class="table-wrap"><table class="grid"><tbody>
      <?php foreach ($scheduleHits as $r): ?>
        <tr><td><a href="<?= site_url('admin/schedule.php?act=edit&id=' . (int)$r['id']) ?>">
          <?= xclean($r['start_time']) ?> · <?= xclean($r['remark'] ?: '排课#' . $r['id']) ?></a></td>
          <td style="width:70px;color:#999">#<?= (int)$r['id'] ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
