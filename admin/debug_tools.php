<?php
// 调试工具 - 单表完全重置（需调试模式开启）
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/debug_lib.php';

// 服务端强制：调试模式未开启时禁止访问
if (!debug_mode_enabled()) {
    header('Location: ' . site_url('admin/system_mode.php?msg=err'));
    exit;
}

$pdo = db();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '调试工具';
require_once __DIR__ . '/header.php';

$whitelist = debug_reset_whitelist();
$msg = $_GET['msg'] ?? '';
$done = $_GET['done'] ?? '';
?>
<style>
  .dbg-card { background:#fff; border:1px solid #e5e8eb; border-radius:14px; padding:24px 28px; margin-bottom:20px; }
  .dbg-card h3 { margin:0 0 8px; font-size:18px; }
  .dbg-table { width:100%; border-collapse:collapse; font-size:13px; }
  .dbg-table th { text-align:left; padding:12px 10px; border-bottom:2px solid #e5e8eb; color:#646a73; font-weight:600; }
  .dbg-table td { padding:12px 10px; border-bottom:1px solid #f0f1f2; }
  .dbg-table tr:hover td { background:#fafbfc; }
  .dbg-code { font-family:Consolas,Monaco,monospace; color:#1769e0; }
  .dbg-count { color:#8a9099; }
  .dbg-lock { display:inline-block; padding:3px 10px; border-radius:16px; background:#f2f3f5; color:#8a9099; font-size:12px; }
  .danger-box { background:#fff1f0; border:1px solid #ffccc7; color:#a8071a; padding:14px 18px; border-radius:10px; font-size:13px; line-height:1.7; margin-bottom:20px; }
  .btn-reset { background:#d93026; color:#fff; border:none; padding:6px 14px; border-radius:6px; font-size:12px; cursor:pointer; }
  .btn-reset:hover { background:#b8231b; }
</style>

<?php if ($msg === 'reset_ok'): ?>
  <div class="alert alert-success">
    <?php
      $t = preg_replace('/[^a-zA-Z0-9_]/', '', $done);
      echo '已完全重置数据表：' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '（数据清空，ID 从 1 重新开始）';
    ?>
  </div>
<?php elseif ($msg === 'reset_err'): ?>
  <div class="alert alert-danger">重置失败，请检查表名或查看操作日志</div>
<?php elseif ($msg === 'confirm_err'): ?>
  <div class="alert alert-danger">二次确认未通过，请输入完整的表名</div>
<?php endif; ?>

<div class="danger-box">
  <b>危险操作说明</b><br>
  重置将<b>永久清空</b>该表的全部数据，并把自增 ID 重置为从 1 开始，<b>无法撤销</b>。<br>
  执行前请确认已备份数据库。核心系统表（用户、配置、同步队列等）已被明确禁止重置。<br>
  <b>「被引用」列</b>列出了引用该表的其它表；若这些表还有数据，重置后会残留指向已删除记录的引用，建议按依赖顺序一并重置。<br>
  每次重置都会记录到操作日志（含操作人、时间、表名）。
</div>

<div class="dbg-card">
  <h3>可选数据表（白名单）</h3>
  <p class="desc" style="color:#646a73;font-size:13px;line-height:1.7;margin:0 0 16px">
    点击"重置"后需再次输入完整表名确认。仅这些表允许重置，其余系统表一律禁止。
  </p>
  <table class="dbg-table">
    <thead>
      <tr><th>表名</th><th>说明</th><th>当前行数</th><th>被引用</th><th style="width:120px">操作</th></tr>
    </thead>
    <tbody>
      <?php foreach ($whitelist as $table => $label): ?>
        <?php
          try { $cnt = (int)$pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn(); }
          catch (Throwable $e) { $cnt = -1; }
        ?>
        <tr>
          <td class="dbg-code"><?= htmlspecialchars($table, ENT_QUOTES, 'UTF-8') ?></td>
          <td><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></td>
          <td class="dbg-count"><?= $cnt >= 0 ? $cnt . ' 行' : '—' ?></td>
          <td class="dbg-count">
            <?php
              $refs = debug_referenced_by($pdo, $table);
              if ($refs):
                foreach ($refs as $rf): ?>
                  <span class="dbg-lock" title="重置本表后该表可能残留旧引用"><?= htmlspecialchars($rf, ENT_QUOTES, 'UTF-8') ?></span>
                <?php endforeach;
              else:
                echo '—';
              endif;
            ?>
          </td>
          <td>
            <button type="button" class="btn-reset"
                    onclick="askReset('<?= htmlspecialchars($table, ENT_QUOTES, 'UTF-8') ?>','<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>')">
              重置
            </button>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="dbg-card">
  <h3>禁止重置的核心表</h3>
  <p class="desc" style="color:#646a73;font-size:13px;line-height:1.8;margin:0">
    <span class="dbg-lock">users</span> 管理员账号 &nbsp;
    <span class="dbg-lock">web_setting</span> 全站配置 &nbsp;
    <span class="dbg-lock">lesson_log</span> 课时流水（触发器单一数据源） &nbsp;
    <span class="dbg-lock">operation_log</span> 操作日志 &nbsp;
    <span class="dbg-lock">login_guard</span> 登录限流 &nbsp;
    <span class="dbg-lock">sync_*</span> 云端同步 &nbsp;
    <span class="dbg-lock">sqlite_*</span> SQLite 内部表
  </p>
</div>

<script>
function askReset(table, label) {
  var input = prompt(
    '即将完全重置「' + label + '」(' + table + ')\n' +
    '这会清空全部数据并使 ID 从 1 重新开始，且无法撤销。\n\n' +
    '请输入表名 ' + table + ' 以确认（区分大小写）：'
  );
  if (input === null) return;
  if (input.trim() !== table) {
    alert('输入的表名不正确，已取消');
    return;
  }
  // 用表单提交，携带 CSRF token
  var f = document.createElement('form');
  f.method = 'POST';
  f.action = <?= json_encode(site_url('admin/debug_tools_do.php'), JSON_UNESCAPED_SLASHES) ?>;
  var a = document.createElement('input'); a.type='hidden'; a.name='csrf_token';
  a.value=<?= json_encode(csrf_token(), JSON_UNESCAPED_SLASHES) ?>; f.appendChild(a);
  var b = document.createElement('input'); b.type='hidden'; b.name='table'; b.value=table; f.appendChild(b);
  var c = document.createElement('input'); c.type='hidden'; c.name='confirm_table'; c.value=input.trim(); f.appendChild(c);
  document.body.appendChild(f);
  f.submit();
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
