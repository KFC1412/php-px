<?php
// 操作回放：按人/按日/按类型查询 operation_log，时间线展示变更
require_once __DIR__ . '/../auth.php';
require_admin_perm('db');
$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '操作回放';

$adminId = v_get_int('admin_id');
$date    = (string)($_GET['date'] ?? '');
$type    = (string)($_GET['type'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = '';
$type = mb_substr($type, 0, 30);

$cond = []; $args = [];
if ($adminId > 0) { $cond[] = 'admin_id=?'; $args[] = $adminId; }
if ($date !== '') { $cond[] = 'created_at>=? AND created_at<?'; $args[] = $date . ' 00:00:00'; $args[] = $date . ' 23:59:59'; }
if ($type !== '') { $cond[] = 'operate_type LIKE ?'; $args[] = '%' . $type . '%'; }
$sql = 'SELECT * FROM operation_log' . ($cond ? ' WHERE ' . implode(' AND ', $cond) : '') . ' ORDER BY id DESC LIMIT 200';
$st = $pdo->prepare($sql);
$st->execute($args);
$list = $st->fetchAll(PDO::FETCH_ASSOC);

// FETCH_KEY_PAIR 要求恰好两列：取 id + realname（空则显示 username）
$admins = $pdo->query('SELECT id, COALESCE(NULLIF(realname,""),username) FROM users ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$types  = $pdo->query('SELECT DISTINCT operate_type FROM operation_log WHERE operate_type<>"" ORDER BY operate_type LIMIT 30')->fetchAll(PDO::FETCH_COLUMN);
require_once __DIR__ . '/header.php';
?>
<div class="card">
  <h2>操作回放</h2>
  <p style="color:#646a73;font-size:13px;margin:0 0 14px">查询"谁在何时改了什么"。保留最近 200 条匹配记录；点条目可展开变更前后对照。</p>
  <form method="get" action="<?= site_url('admin/timeline.php') ?>" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;align-items:center">
    <select name="admin_id" aria-label="操作人">
      <option value="0">全部操作人</option>
      <?php foreach ($admins as $id => $name): ?>
        <option value="<?= (int)$id ?>" <?= $adminId === (int)$id ? 'selected' : '' ?>><?= xclean($name) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="date" name="date" value="<?= xclean($date) ?>" aria-label="日期">
    <input type="text" name="type" value="<?= xclean($type) ?>" placeholder="操作类型" style="width:140px">
    <button type="submit">查询</button>
    <a href="<?= site_url('admin/timeline.php') ?>" class="btn gray">重置</a>
  </form>

  <?php if (!$list): ?>
    <div class="msg">没有符合条件的记录。</div>
  <?php else: ?>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th style="width:150px">时间</th><th style="width:110px">操作人</th><th style="width:110px">类型</th><th>内容</th><th style="width:120px">目标</th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr>
        <td><?= xclean($r['created_at']) ?></td>
        <td><?= xclean($admins[(int)$r['admin_id']] ?? ('#' . (int)$r['admin_id'])) ?></td>
        <td><span class="badge gray"><?= xclean($r['operate_type']) ?></span></td>
        <td>
          <?= xclean($r['content']) ?>
          <?php if (($r['before_json'] ?? '') !== '' || ($r['after_json'] ?? '') !== ''): ?>
            <details style="margin-top:4px">
              <summary style="cursor:pointer;color:#1565c0;font-size:12px">查看变更前后</summary>
              <pre style="white-space:pre-wrap;word-break:break-all;font-size:11px;background:#f7f8fa;padding:8px;border-radius:4px;margin:4px 0">
前：<?= xclean(mb_substr((string)$r['before_json'], 0, 600)) ?>
后：<?= xclean(mb_substr((string)$r['after_json'], 0, 600)) ?></pre>
            </details>
          <?php endif; ?>
        </td>
        <td style="color:#999"><?= xclean($r['target'] ?? '') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/footer.php'; ?>
