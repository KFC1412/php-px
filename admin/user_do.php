<?php
// 管理员账号管理处理（仅超级管理员）
require_once __DIR__ . '/../auth.php';
require_admin_perm('admins');
$pdo = db();
$me  = current_admin();
$myId = (int)$me['id'];

// 统计仍启用的超级管理员数（用于防止把系统锁死）
$superAlive = function () use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='super' AND status=1")->fetchColumn();
};
$back = function (string $msg = '', string $act = '', int $id = 0) {
    $u = site_url('admin/user.php') . ($msg !== '' ? '?msg=' . $msg : '');
    if ($act !== '') $u .= ($msg !== '' ? '&' : '?') . 'act=' . $act . '&id=' . $id;
    header('Location: ' . $u);
    exit;
};

// ---------- 删除（GET + CSRF） ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    csrf_check_get();
    if (v_get('act', '', false) !== 'del') $back();
    $id = v_get_int('id');
    if ($id <= 0) $back();
    if ($id === $myId) $back('nodelete');
    $target = $pdo->prepare('SELECT role FROM users WHERE id=?');
    $target->execute([$id]);
    $role = (string)$target->fetchColumn();
    if ($role === 'super' && $superAlive() <= 1) $back('nodelete');
    $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    log_operation('管理员删除', '删除管理员ID=' . $id . ' 角色=' . $role);
    $back('delok');
}

// ---------- 新增 / 编辑（POST） ----------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $back();
csrf_check();

$act      = v_post('act', '', false);
$id       = v_post_int('id');
$username = trim(v_post('username', '', false));
$realname = trim(v_post('realname', '', false));
$role     = v_post('role', 'custom', false);
if (!in_array($role, ['super', 'custom'], true)) $role = 'custom';
$status   = v_post_int('status', 1) === 1 ? 1 : 0;
$pwd      = (string)($_POST['password'] ?? '');
// 细粒度权限：只接受已定义的权限 key，super 不需要勾选（存空）
$permsIn  = $_POST['perms'] ?? [];
$permsArr = ($role === 'super') ? [] : array_values(array_filter(
    is_array($permsIn) ? $permsIn : [],
    fn($x) => is_string($x) && array_key_exists($x, ADMIN_PERMS)
));
$permsJson = json_encode($permsArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

if (!v_len($username, 2, 30) || !v_len($realname, 1, 40)) $back('err', $act, $id);
if (!preg_match('/^[A-Za-z0-9_.-]+$/', $username)) $back('err', $act, $id);

if ($act === 'add') {
    if (!v_blen($pwd, 6, 20)) $back('err', $act, $id);
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username=?');
    $cnt->execute([$username]);
    if ((int)$cnt->fetchColumn() > 0) $back('dup', $act, $id);
    $pdo->prepare('INSERT INTO users(username,password,realname,role,perms,status,created_at) VALUES(?,?,?,?,?,?,?)')
        ->execute([$username, password_hash($pwd, PASSWORD_DEFAULT), $realname, $role, $permsJson, $status, date('Y-m-d H:i:s')]);
    log_operation('管理员新增', '新增管理员 ' . $username . ' 类型=' . $role . ' 权限=' . ($role === 'super' ? '全部' : implode(',', $permsArr)));
    $back('ok');
}

if ($act === 'edit') {
    if ($id <= 0) $back();
    $st = $pdo->prepare('SELECT username,role,status FROM users WHERE id=?');
    $st->execute([$id]);
    $old = $st->fetch(PDO::FETCH_ASSOC);
    if (!$old) $back();
    // 防锁死：不能把自己降级或停用
    if ($id === $myId && ($role !== 'super' || $status !== 1)) $back('lastsuper');
    // 防锁死：不能把最后一个启用的超管降级/停用
    if ($old['role'] === 'super' && ($role !== 'super' || $status !== 1) && $superAlive() <= 1) $back('lastsuper');
    // 用户名改名需保证唯一
    if ($username !== $old['username']) {
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username=? AND id<>?');
        $cnt->execute([$username, $id]);
        if ((int)$cnt->fetchColumn() > 0) $back('dup', $act, $id);
    }
    if ($pwd !== '') {
        if (!v_blen($pwd, 6, 20)) $back('err', $act, $id);
        $pdo->prepare('UPDATE users SET username=?,realname=?,role=?,perms=?,status=?,password=?,created_at=created_at WHERE id=?')
            ->execute([$username, $realname, $role, $permsJson, $status, password_hash($pwd, PASSWORD_DEFAULT), $id]);
    } else {
        $pdo->prepare('UPDATE users SET username=?,realname=?,role=?,perms=?,status=? WHERE id=?')
            ->execute([$username, $realname, $role, $permsJson, $status, $id]);
    }
    log_operation('管理员编辑', '管理员ID=' . $id . ' 类型=' . $role . ' 权限=' . ($role === 'super' ? '全部' : implode(',', $permsArr)) . ($pwd !== '' ? '（含改密）' : ''));
    $back('ok');
}
$back();
