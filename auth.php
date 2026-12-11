<?php
// 登录态与权限校验公共函数库
// 区分管理员session与学员session两套独立命名空间，互不污染
// 包含：会话启动、登录态判定、强制登录跳转、当前用户信息、登录失败次数限制

require_once __DIR__ . '/config.php';

// 启动session（仅在未启动时启动）
function start_session() {
    if (session_status() === PHP_SESSION_NONE) {
        // 设置session cookie参数（仅HTTPS下才设secure）
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'secure'   => $https,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

// ============ 管理员登录态 ============
function is_admin_logged_in(): bool {
    start_session();
    // 校验session存在且未超时（4小时）
    if (empty($_SESSION['admin_id'])) return false;
    if (!empty($_SESSION['admin_last_active']) && (time() - $_SESSION['admin_last_active']) > 14400) {
        // 超时自动登出
        unset($_SESSION['admin_id'], $_SESSION['admin_name']);
        return false;
    }
    $_SESSION['admin_last_active'] = time();
    return true;
}

// 管理员未登录强制跳转登录页
function require_admin_login() {
    if (!is_admin_logged_in()) {
        header('Location: ' . site_url('admin/login.php'));
        exit;
    }
}

// 获取当前管理员信息 ['id'=>, 'username'=>, 'realname'=>]
function current_admin(): array {
    if (!is_admin_logged_in()) return [];
    return [
        'id'       => $_SESSION['admin_id'],
        'username' => $_SESSION['admin_username'] ?? '',
        'realname' => $_SESSION['admin_realname'] ?? '',
    ];
}

// 管理员登录成功调用：session_regenerate_id 防会话固定
function admin_login_ok(array $user) {
    session_regenerate_id(true);       // 重新生成session id，丢弃旧session
    $_SESSION['admin_id']         = $user['id'];
    $_SESSION['admin_username']   = $user['username'];
    $_SESSION['admin_realname']   = $user['realname'];
    $_SESSION['admin_last_active']= time();
}

// 管理员登出
function admin_logout() {
    start_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

// ============ 学员登录态 ============
function is_student_logged_in(): bool {
    start_session();
    if (empty($_SESSION['student_id'])) return false;
    if (!empty($_SESSION['student_last_active']) && (time() - $_SESSION['student_last_active']) > 14400) {
        unset($_SESSION['student_id'], $_SESSION['student_name']);
        return false;
    }
    $_SESSION['student_last_active'] = time();
    return true;
}

// 登录后回跳地址白名单校验：只接受站内相对路径，避免被当成开放重定向跳走
function safe_back_path(string $back): string {
    $back = str_replace(["\r", "\n", "\0"], '', trim($back));
    if ($back === '') return '';
    if ($back[0] !== '/') return '';                 // 必须是站内绝对路径
    if (strpos($back, '//') === 0) return '';        // 协议相对地址 //evil.com
    if (strpos($back, '\\') !== false) return '';    // 反斜杠伪装
    if (preg_match('#^/[^?]*:#', $back)) return '';  // /x:/... 之类
    return $back;
}

/**
 * 站内相对路径 → 完整 URL。
 * 注意子目录部署：REQUEST_URI 里已经含有项目根前缀（如 /sub/student/x.php），
 * 而 site_url() 自己也会带上该前缀，直接拼接会变成 /sub/sub/...，故先剥掉一层。
 */
function back_to_url(string $back): string {
    $back = safe_back_path($back);
    if ($back === '') return '';
    $base = rtrim((string)parse_url(site_url(''), PHP_URL_PATH), '/');
    if ($base !== '' && strpos($back, $base . '/') === 0) $back = substr($back, strlen($base));
    return site_url(ltrim($back, '/'));
}

function require_student_login() {
    if (!is_student_logged_in()) {
        // 带上当前地址，登录后回到原页面（扫码签到就靠这个回跳）
        $back = safe_back_path((string)($_SERVER['REQUEST_URI'] ?? ''));
        header('Location: ' . site_url('student_login.php' . ($back !== '' ? '?back=' . urlencode($back) : '')));
        exit;
    }
}

function current_student(): array {
    if (!is_student_logged_in()) return [];
    return [
        'id'    => $_SESSION['student_id'],
        'name'  => $_SESSION['student_name'] ?? '',
        'phone' => $_SESSION['student_phone'] ?? '',
    ];
}

function student_login_ok(array $stu) {
    session_regenerate_id(true);
    $_SESSION['student_id']          = $stu['id'];
    $_SESSION['student_name']        = $stu['name'];
    $_SESSION['student_phone']       = $stu['phone'];
    $_SESSION['student_last_active'] = time();
}

function student_logout() {
    start_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

// ============ 家长登录态（2026-12-10 新增，独立第四套 session 命名空间） ============
// 家长端的身份 = 「某位监护人名下的某个学员」。家长本来就是通过监护人手机号与孩子手机号
// 这两条信息关联的，所以登录凭据就用这两个号码：不需要短信通道，也不会被陌生人猜到。
function is_parent_logged_in(): bool {
    start_session();
    if (empty($_SESSION['parent_student_id'])) return false;
    if (!empty($_SESSION['parent_last_active']) && (time() - $_SESSION['parent_last_active']) > 7200) {
        unset($_SESSION['parent_student_id'], $_SESSION['parent_name'], $_SESSION['parent_student_name']);
        return false;
    }
    $_SESSION['parent_last_active'] = time();
    return true;
}

function require_parent_login() {
    if (!is_parent_logged_in()) {
        $back = safe_back_path((string)($_SERVER['REQUEST_URI'] ?? ''));
        header('Location: ' . site_url('parent_login.php' . ($back !== '' ? '?back=' . urlencode($back) : '')));
        exit;
    }
}

function current_parent(): array {
    if (!is_parent_logged_in()) return [];
    return [
        'student_id'   => (int)$_SESSION['parent_student_id'],
        'name'         => (string)($_SESSION['parent_name'] ?? ''),          // 监护人姓名
        'student_name' => (string)($_SESSION['parent_student_name'] ?? ''),
    ];
}

function parent_login_ok(array $stu, string $guardianName) {
    session_regenerate_id(true);
    $_SESSION['parent_student_id']   = (int)$stu['id'];
    $_SESSION['parent_student_name'] = (string)$stu['name'];
    $_SESSION['parent_name']         = $guardianName;
    $_SESSION['parent_last_active']  = time();
}

function parent_logout() {
    start_session();
    unset($_SESSION['parent_student_id'], $_SESSION['parent_name'], $_SESSION['parent_student_name'], $_SESSION['parent_last_active']);
}

// ============ 教练登录态（独立第三套session命名空间） ============
function is_coach_logged_in(): bool {
    start_session();
    if (empty($_SESSION['coach_id'])) return false;
    if (!empty($_SESSION['coach_last_active']) && (time() - $_SESSION['coach_last_active']) > 14400) {
        unset($_SESSION['coach_id'], $_SESSION['coach_name']);
        return false;
    }
    $_SESSION['coach_last_active'] = time();
    return true;
}

function require_coach_login() {
    if (!is_coach_logged_in()) {
        header('Location: ' . site_url('coach_login.php'));
        exit;
    }
}

function current_coach(): array {
    if (!is_coach_logged_in()) return [];
    return [
        'id'    => $_SESSION['coach_id'],
        'name'  => $_SESSION['coach_name'] ?? '',
        'phone' => $_SESSION['coach_phone'] ?? '',
    ];
}

function coach_login_ok(array $c) {
    session_regenerate_id(true);
    $_SESSION['coach_id']          = $c['id'];
    $_SESSION['coach_name']        = $c['name'];
    $_SESSION['coach_phone']       = $c['phone'];
    $_SESSION['coach_last_active'] = time();
}

function coach_logout() {
    start_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

// ============ 登录失败次数限制（防暴力破解） ============
// 基于session+IP：5分钟内连续失败5次则锁定15分钟
function check_login_limit(string $key): array {
    start_session();
    $now  = time();
    $fail = $_SESSION['login_fail_' . $key] ?? ['count' => 0, 'lock_until' => 0];
    if ($fail['lock_until'] > $now) {
        $wait = intval(($fail['lock_until'] - $now) / 60) + 1;
        return ['ok' => false, 'msg' => "登录失败次数过多，请 {$wait} 分钟后再试"];
    }
    return ['ok' => true, 'msg' => ''];
}

// 记录一次失败：累计5次锁定15分钟
function record_login_fail(string $key) {
    start_session();
    $now  = time();
    $fail = $_SESSION['login_fail_' . $key] ?? ['count' => 0, 'lock_until' => 0, 'first' => $now];
    // 超过5分钟窗口重置
    if ($now - $fail['first'] > 300) {
        $fail = ['count' => 1, 'lock_until' => 0, 'first' => $now];
    } else {
        $fail['count']++;
    }
    if ($fail['count'] >= 5) {
        $fail['lock_until'] = $now + 900;  // 锁定15分钟
    }
    $_SESSION['login_fail_' . $key] = $fail;
}

// 登录成功清空失败计数
function clear_login_fail(string $key) {
    start_session();
    unset($_SESSION['login_fail_' . $key]);
}

// ============ 账号维度登录防护（2026-12-10 新增） ============
// 原来的计数只存在 session 里：攻击者清掉 Cookie 就是一个全新的计数，等于没防。
// 这里按「scope + 账号」落库，换浏览器、换 IP 也绕不过；
// 规则：10 分钟内错 5 次锁 15 分钟，错满 10 次锁 60 分钟。
// scope：admin / student / coach / parent

function login_guard_check(string $scope, string $account): array {
    if ($account === '') return ['ok' => true, 'msg' => '', 'left' => 0];
    try {
        $pdo = db();
        $st = $pdo->prepare("SELECT fail_count, first_at, lock_until FROM login_guard WHERE scope=? AND account=?");
        $st->execute([$scope, $account]);
        $r = $st->fetch();
    } catch (PDOException $e) {
        return ['ok' => true, 'msg' => '', 'left' => 0];   // 表还没建好时不拦人，宁可放过也不误锁
    }
    if (!$r) return ['ok' => true, 'msg' => '', 'left' => 0];
    $now = time();
    if ((int)$r['lock_until'] > $now) {
        $wait = (int)ceil(((int)$r['lock_until'] - $now) / 60);
        return ['ok' => false, 'msg' => "该账号登录失败次数过多，请 {$wait} 分钟后再试", 'left' => $wait];
    }
    // 10 分钟窗口早已过去的旧计数，当作已失效
    if ($now - (int)$r['first_at'] > 600 && (int)$r['lock_until'] <= $now) {
        return ['ok' => true, 'msg' => '', 'left' => 0];
    }
    return ['ok' => true, 'msg' => '', 'left' => max(0, 5 - (int)$r['fail_count'])];
}

/** 记一次失败；返回剩余可试次数（0 表示本次已触发锁定） */
function login_guard_fail(string $scope, string $account): int {
    if ($account === '') return 5;
    try {
        $pdo = db();
        $now = time();
        $st = $pdo->prepare("SELECT fail_count, first_at FROM login_guard WHERE scope=? AND account=?");
        $st->execute([$scope, $account]);
        $r = $st->fetch();
        if (!$r || $now - (int)$r['first_at'] > 600) {
            $cnt = 1; $first = $now;
        } else {
            $cnt = (int)$r['fail_count'] + 1; $first = (int)$r['first_at'];
        }
        $lock = 0;
        if ($cnt >= 10)      $lock = $now + 3600;
        elseif ($cnt >= 5)   $lock = $now + 900;
        $pdo->prepare("INSERT INTO login_guard(scope,account,fail_count,first_at,lock_until) VALUES(?,?,?,?,?)
                       ON CONFLICT(scope,account) DO UPDATE SET fail_count=excluded.fail_count,
                           first_at=excluded.first_at, lock_until=excluded.lock_until")
            ->execute([$scope, $account, $cnt, $first, $lock]);
        return $lock > 0 ? 0 : max(0, 5 - $cnt);
    } catch (PDOException $e) {
        return 5;   // 写不进去就不影响登录主流程
    }
}

/** 登录成功：清掉该账号的失败记录 */
function login_guard_clear(string $scope, string $account): void {
    if ($account === '') return;
    try {
        db()->prepare("DELETE FROM login_guard WHERE scope=? AND account=?")->execute([$scope, $account]);
    } catch (PDOException $e) { }
}

// ============ 站内消息通知写入（业务联动核心） ============
// 任意业务模块需要给学员发消息时统一调用此函数
// $mail=true 表示同时发一封通知邮件（仅当学员登记了邮箱且后台开启「通知邮件」时生效；
// 邮件失败绝不影响站内通知与主流程，内部已 try/catch）
function notice_to_student(int $studentId, string $title, string $content, bool $mail = false) {
    $pdo = db();
    $stmt = $pdo->prepare("INSERT INTO notice_user(student_id,title,content,is_read,created_at) VALUES(?,?,?,0,?)");
    $stmt->execute([$studentId, $title, $content, date('Y-m-d H:i:s')]);
    if ($mail && function_exists('mail_notify_student')) {
        mail_notify_student($studentId, $title, $content);
    }
}

// ============ 操作日志写入（业务联动核心） ============
// 管理员操作、以及学员/教练端触发的关键动作统一调用此函数
// 注意：operation_log.admin_id 有外键 REFERENCES users(id)，非管理员上下文（学员/教练端）
//       必须写 NULL，不能写 0 —— 否则外键约束失败会抛 PDOException（表现为整站 500）。
function log_operation(string $operateType, string $content) {
    $pdo = db();
    $admin = current_admin();
    $aid = isset($admin['id']) && (int)$admin['id'] > 0 ? (int)$admin['id'] : null;
    // 非管理员上下文记录来源角色，便于审计
    if ($aid === null) {
        $role = 'system';
        if (function_exists('current_student') && current_student()) $role = '学员:' . current_student()['name'];
        elseif (function_exists('current_coach') && current_coach()) $role = '教练:' . current_coach()['name'];
        $content = '[来源 ' . $role . '] ' . $content;
    }
    $stmt = $pdo->prepare("INSERT INTO operation_log(admin_id,operate_type,content,created_at) VALUES(?,?,?,?)");
    $stmt->execute([$aid, $operateType, $content, date('Y-m-d H:i:s')]);
}

// ============ CSRF token 校验（AJAX接口统一调用） ============
// 用于POST/JSON接口校验请求来源合法性
function ajax_csrf_check() {
    start_session();
    // 优先从X-CSRF-Token头读取，其次从POST字段读取
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        json_out(['code' => 403, 'msg' => 'CSRF校验失败'], 403);
    }
}

// ============ GET 快速操作 CSRF 校验（统一入口） ============
// 所有 _do.php 文件 GET 类操作（删除/状态切换/审核/下载等）必须先调用此函数
// 强校验：必须携带与当前 session csrf_token 一致的 query token，否则直接 403
function csrf_check_get() {
    start_session();
    $token = $_GET['csrf_token'] ?? '';
    if ($token === '' || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        // ⚠️ 保留 403（原样保留原文案，便于排查时按老关键字搜索）
        err_page(403, 'CSRF校验失败：非法请求', '该操作链接已失效或来源不合法，请返回上一页重新操作。');
    }
}
