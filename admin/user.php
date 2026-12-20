<?php
// 管理员账号管理（仅超级管理员）——新增/编辑/改密/启停/删除
require_once __DIR__ . '/../auth.php';
require_admin_perm('admins');
$pdo = db();
$act = $_GET['act'] ?? 'list';
$me  = current_admin();
$cur = basename($_SERVER['SCRIPT_NAME']);
$_siteName = site_config('site_name') ?: '羽毛球培训管理系统';
$pageTitle = '管理员管理';
require_once __DIR__ . '/header.php';

if ($act === 'del'):
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT username,realname FROM users WHERE id=?');
    $st->execute([$id]);
    $target = $st->fetch(PDO::FETCH_ASSOC);
    if (!$target) { echo msg_raw('管理员不存在', 'err'); require __DIR__ . '/footer.php'; exit; }
?>
<div class="card">
  <h2>确认删除管理员</h2>
  <div class="msg err" style="margin-bottom:14px">
    即将删除 <b><?= xclean($target['username']) ?></b>（<?= xclean($target['realname']) ?>），此操作不可撤销。
  </div>
  <?php if (($_GET['msg'] ?? '') === 'badpwd'): ?><div class="msg err">操作密码错误，未删除。</div><?php endif; ?>
  <form method="post" action="<?= site_url('admin/user_do.php') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="del">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="form-row">
      <label>操作密码</label>
      <div class="ctrl">
        <input type="password" name="confirm_pwd" maxlength="40" required autocomplete="current-password" placeholder="输入你自己的登录密码">
        <div style="color:#8a9099;font-size:12px;margin-top:4px">请输入<b>当前登录账号</b>的密码以确认删除</div>
      </div>
    </div>
    <div class="form-row">
      <label></label>
      <div class="ctrl"><button type="submit" style="background:#c62828">确认删除</button>
        <a href="<?= site_url('admin/user.php') ?>" class="btn gray">取消</a></div>
    </div>
  </form>
</div>
<?php elseif ($act === 'add' || $act === 'edit'):
    $id = (int)($_GET['id'] ?? 0);
    $u = ['username'=>'','realname'=>'','status'=>1,'role'=>'custom','perms'=>''];
    if ($act === 'edit' && $id > 0) {
        $st = $pdo->prepare('SELECT id,username,realname,status,role,perms FROM users WHERE id=?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo msg_raw('管理员不存在', 'err'); require __DIR__ . '/footer.php'; exit; }
        $u = $row;
    }
    $uPerms = admin_perms_array($u['perms'] ?? '');
    $isSuper = ($u['role'] ?? '') === 'super';
    $msg = $_GET['msg'] ?? '';
?>
<div class="card">
  <h2><?= $act === 'add' ? '新增管理员' : '编辑管理员：' . xclean($u['username']) ?></h2>
  <?php if ($msg === 'dup'): ?><div class="msg err">该登录账号已被占用</div><?php endif; ?>
  <?php if ($msg === 'err'): ?><div class="msg err">保存失败，请检查输入（用户名2-30字、密码6-20位、姓名不能为空）</div><?php endif; ?>
  <?php if ($msg === 'badpwd'): ?><div class="msg err">操作密码错误，未做任何更改。请输入<b>你自己的</b>登录密码确认本次敏感操作。</div><?php endif; ?>
  <form method="post" action="<?= site_url('admin/user_do.php') ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="<?= $act ?>">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="form-row">
      <label>登录账号</label>
      <div class="ctrl"><input type="text" name="username" maxlength="30" required value="<?= xclean($u['username']) ?>" <?= $act === 'edit' ? 'readonly' : '' ?>></div>
    </div>
    <div class="form-row">
      <label>姓名</label>
      <div class="ctrl"><input type="text" name="realname" maxlength="40" required value="<?= xclean($u['realname']) ?>"></div>
    </div>
    <div class="form-row">
      <label>账号类型</label>
      <div class="ctrl">
        <select name="role" id="roleSel" onchange="togglePerms()">
          <option value="custom" <?= !$isSuper ? 'selected' : '' ?>>自定义权限（可勾选下方模块）</option>
          <option value="super" <?= $isSuper ? 'selected' : '' ?>>超级管理员（全部权限，不可勾选）</option>
        </select>
      </div>
    </div>
    <div class="form-row" id="permsRow" <?= $isSuper ? 'style="display:none"' : '' ?>>
      <label style="vertical-align:top;padding-top:2px">详细权限</label>
      <div class="ctrl">
        <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:8px 14px;padding:12px;background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px">
          <?php foreach (ADMIN_PERMS as $k => $label): ?>
            <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;white-space:nowrap">
              <input type="checkbox" name="perms[]" value="<?= $k ?>" <?= in_array($k, $uPerms, true) ? 'checked' : '' ?>
                     style="width:auto"> <?= xclean($label) ?>
            </label>
          <?php endforeach; ?>
        </div>
        <div style="margin-top:8px">
          <button type="button" class="btn small gray" onclick="checkAll(true)">全选</button>
          <button type="button" class="btn small gray" onclick="checkAll(false)">全不选</button>
          <span style="color:#8a9099;font-size:12px;margin-left:8px">仅勾选的模块可见可访问；未勾选的模块手输URL也会被拒绝。</span>
        </div>
      </div>
    </div>
    <script>
    function togglePerms() {
      var r = document.getElementById('permsRow');
      if (r) r.style.display = document.getElementById('roleSel').value === 'super' ? 'none' : '';
    }
    function checkAll(on) {
      var boxes = document.querySelectorAll('input[name="perms[]"]');
      for (var i = 0; i < boxes.length; i++) boxes[i].checked = on;
    }
    </script>
    <div class="form-row">
      <label>登录密码</label>
      <div class="ctrl">
        <input type="password" name="password" maxlength="20" <?= $act === 'add' ? 'required' : '' ?> placeholder="<?= $act === 'edit' ? '留空表示不修改' : '6-20位' ?>">
        <div style="color:#8a9099;font-size:12px;margin-top:4px"><?= $act === 'edit' ? '留空则不改密码' : '密码仅存哈希，无法查看明文' ?></div>
      </div>
    </div>
    <div class="form-row">
      <label>状态</label>
      <div class="ctrl"><select name="status">
        <option value="1" <?= (int)$u['status'] === 1 ? 'selected' : '' ?>>启用</option>
        <option value="0" <?= (int)$u['status'] === 0 ? 'selected' : '' ?>>停用</option>
      </select></div>
    </div>
    <div class="form-row">
      <label>操作密码</label>
      <div class="ctrl">
        <input type="password" name="confirm_pwd" maxlength="40" required autocomplete="current-password" placeholder="输入你自己的登录密码">
        <div style="color:#8a9099;font-size:12px;margin-top:4px">敏感操作二次确认：请输入<b>当前登录账号</b>的密码（不是新管理员的密码）</div>
      </div>
    </div>
    <div class="form-row">
      <label></label>
      <div class="ctrl"><button type="submit">保存</button>
        <a href="<?= site_url('admin/user.php') ?>" class="btn gray">返回</a></div>
    </div>
  </form>
</div>
<?php else: ?>
<div class="card">
  <h2>管理员账号</h2>
  <?php $m = $_GET['msg'] ?? ''; ?>
  <?php if ($m === 'ok'): ?><div class="msg ok">已保存</div><?php endif; ?>
  <?php if ($m === 'delok'): ?><div class="msg ok">已删除</div><?php endif; ?>
  <?php if ($m === 'nodelete'): ?><div class="msg err">不能删除自己，也不能删除/停用最后一个超级管理员</div><?php endif; ?>
  <?php if ($m === 'lastsuper'): ?><div class="msg err">必须保留至少一名启用的超级管理员</div><?php endif; ?>
  <?php if ($m === 'badpwd'): ?><div class="msg err">操作密码错误，未做任何更改</div><?php endif; ?>
  <p style="color:#646a73;font-size:13px;margin:0 0 12px">
    共 <?= (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() ?> 个账号。角色调整后，对方下次请求立即生效，无需重新登录。
  </p>
  <div style="background:#f7f8fa;border:1px solid #e5e8eb;border-radius:8px;padding:10px 14px;margin-bottom:14px;font-size:12px;color:#646a73;line-height:1.9">
    <b style="color:#1f2329">权限说明</b><br>
    超级管理员拥有全部权限；自定义账号仅能访问勾选的模块（<?= count(ADMIN_PERMS) ?> 个可选模块）。权限调整后对方下次请求立即生效。
  </div>
  <p style="margin:0 0 12px"><a href="<?= site_url('admin/user.php?act=add') ?>" class="btn">＋ 新增管理员</a></p>
  <div class="table-wrap"><table class="grid">
    <thead><tr><th>ID</th><th>登录账号</th><th>姓名</th><th>类型</th><th>已授权模块</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead>
    <tbody>
    <?php foreach ($pdo->query('SELECT id,username,realname,role,perms,status,created_at FROM users ORDER BY id') as $r): ?>
      <?php
      $isSuper = ($r['role'] ?? '') === 'super';
      $rc = $isSuper ? '#c62828' : '#1565c0';
      $perms = admin_perms_array($r['perms'] ?? '');
      $permLabels = [];
      foreach ($perms as $pk) if (isset(ADMIN_PERMS[$pk])) $permLabels[] = ADMIN_PERMS[$pk];
      ?>
      <tr>
        <td><?= (int)$r['id'] ?></td>
        <td><?= xclean($r['username']) ?><?= (int)$r['id'] === (int)$me['id'] ? ' <span style="color:#8a9099;font-size:11px">(我)</span>' : '' ?></td>
        <td><?= xclean($r['realname']) ?></td>
        <td><span style="display:inline-block;padding:2px 9px;border-radius:10px;color:#fff;background:<?= $rc ?>;font-size:12px"><?= $isSuper ? '超级管理员' : '自定义权限' ?></span></td>
        <td style="font-size:12px;color:#646a73;max-width:320px">
          <?php if ($isSuper): ?>
            <span style="color:#d93026">全部权限</span>
          <?php elseif (!$permLabels): ?>
            <span style="color:#c62828">未授权任何模块</span>
          <?php else: ?>
            <?= xclean(implode('、', array_slice($permLabels, 0, 4))) ?><?= count($permLabels) > 4 ? ' 等 ' . count($permLabels) . ' 项' : '' ?>
          <?php endif; ?>
        </td>
        <td><?= (int)$r['status'] === 1 ? '<span style="color:#0a8f2a">启用</span>' : '<span style="color:#d93026">停用</span>' ?></td>
        <td><?= xclean($r['created_at']) ?></td>
        <td>
          <a href="<?= site_url('admin/user.php?act=edit&id=' . (int)$r['id']) ?>">编辑</a>
          <?php if ((int)$r['id'] !== (int)$me['id']): ?>
            · <a href="<?= site_url('admin/user.php?act=del&id=' . (int)$r['id']) ?>"
                 onclick="return confirm('确认删除管理员 <?= xclean($r['username']) ?>？此操作不可撤销。')">删除</a>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>
