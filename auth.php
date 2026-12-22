<?php
// 登录态与权限校验公共函数库
// 区分管理员session与学员session两套独立命名空间，互不污染
// 包含：会话启动、登录态判定、强制登录跳转、当前用户信息、登录失败次数限制

require_once __DIR__ . '/config.php';

// 启动session（仅在未启动时启动）
// ⚠️ 2026-12-13：具体参数设置已统一到 config.php::session_boot()，
//    这里只保留同名入口给全站 20+ 处调用点用，避免改一大片。
//    两个入口共用同一套 httponly / samesite / secure 判定，不会再出现
//    「谁先启动谁说了算」导致的安全参数丢失。
function start_session() {
    if (function_exists('session_boot')) { session_boot(); return; }
    if (session_status() === PHP_SESSION_NONE) session_start();
}

// 登录态缓存 + 提前释放会话锁：
// 身份校验完成、把 $_SESSION 里的值读进 $GLOBALS 后立刻 session_write_close()，
// 之后的查库与模板渲染不再独占会话文件锁 —— 同一账号多标签页不再互相排队。
// 页面若确实要写会话，用 sess_set()（会自动重新打开会话）。
function auth_snapshot_admin(): void {
    $GLOBALS['__auth_admin'] = [
        'id'       => $_SESSION['admin_id'] ?? 0,
        'username' => $_SESSION['admin_username'] ?? '',
        'realname' => $_SESSION['admin_realname'] ?? '',
        'role'     => $_SESSION['admin_role'] ?? 'super',
        'perms'    => $_SESSION['admin_perms'] ?? [],
    ];
}

// ============ 管理员细粒度权限 ============
// 12 个可勾选权限项，管理员账号可任意组合；super 角色豁免（拥有全部权限）。
// ⚠️ 权限判定一律走服务端：无权限页面 403、导航不显示，两者都不能只靠前端。
const ADMIN_PERMS = [
    'dashboard' => '仪表盘',
    'people'    => '人员管理（学员/教练/管理员）',
    'course'    => '课程与场地',
    'schedule'  => '排课管理',
    'leave'     => '请假审核',
    'contract'  => '合同与协议',
    'finance'   => '财务与税务',
    'report'    => '经营报表',
    'ops'       => '运营与提醒',
    'system'    => '系统设置',
    'db'        => '数据库管理',
    'admins'    => '管理员管理',
];
const ADMIN_ROLES = [
    'super'   => '超级管理员',
    'custom'  => '自定义权限',
];
/** 当前账号是否拥有某项权限。super 通吃；否则看 perms（JSON数组）里是否勾选。 */
function admin_can(string $perm): bool {
    $me = current_admin();
    if (($me['role'] ?? '') === 'super') return true;        // 超管通吃
    if (!array_key_exists($perm, ADMIN_PERMS)) return false; // 未知权限一律拒绝
    $perms = $me['perms'] ?? [];
    if (!is_array($perms)) {
        $perms = is_string($perms) ? json_decode($perms, true) : [];
    }
    return is_array($perms) && in_array($perm, $perms, true);
}
/** 要求某权限，否则 403 退出。放在页面/处理端顶部（服务端强制）。 */
function require_admin_perm(string $perm): void {
    require_admin_login();
    if (!admin_can($perm)) {
        http_response_code(403);
        if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>无权限</title></head>' .
             '<body style="font-family:-apple-system,\'PingFang SC\',\'Microsoft YaHei\',sans-serif;' .
             'display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#f5f7fa">' .
             '<div style="max-width:460px;background:#fff;padding:32px;border-radius:12px;' .
             'box-shadow:0 8px 30px rgba(0,0,0,.08);border-top:4px solid #d93026">' .
             '<h2 style="font-size:19px;margin:0 0 12px;color:#1f2329">无权限访问</h2>' .
             '<p style="color:#646a73;font-size:14px;line-height:1.7;margin:0 0 20px">' .
             '当前账号未被授权访问此模块。如需权限，请联系超级管理员在「人员管理 → 管理员管理」中调整。</p>' .
             '<a href="javascript:history.back()" style="display:inline-block;padding:9px 20px;' .
             'background:#1565c0;color:#fff;border-radius:6px;text-decoration:none;font-size:14px">返回上页</a>' .
             '</div></body></html>';
        exit;
    }
}
/** 解析 perms 字段为权限数组（兼容 JSON 字符串 / 逗号串 / 数组） */
function admin_perms_array($v): array {
    if (is_array($v)) return array_values(array_filter($v, 'is_string'));
    if (!is_string($v) || $v === '') return [];
    $j = json_decode($v, true);
    if (is_array($j)) return array_values(array_filter($j, 'is_string'));
    return array_values(array_filter(explode(',', $v), 'strlen'));
}
function admin_role_label(string $role): string {
    return ADMIN_ROLES[$role] ?? $role;
}

// ============ 管理员登录态 ============
function is_admin_logged_in(): bool {
    if (!empty($GLOBALS['__auth_admin'])) return true;   // 本次请求已校验过，直接复用
    start_session();
    // 校验session存在且未超时（4小时）
    if (empty($_SESSION['admin_id'])) return false;
    if (!empty($_SESSION['admin_last_active']) && (time() - $_SESSION['admin_last_active']) > 14400) {
        // 超时自动登出
        unset($_SESSION['admin_id'], $_SESSION['admin_name']);
        return false;
    }
    // 账号停用/删除即时生效 + 角色/权限实时同步（改权限后对方下次请求立即生效）
    try {
        $st = db()->prepare('SELECT status, role, perms FROM users WHERE id=?');
        $st->execute([(int)$_SESSION['admin_id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['status'] !== 1) {
            unset($_SESSION['admin_id'], $_SESSION['admin_username'], $_SESSION['admin_realname'], $_SESSION['admin_role'], $_SESSION['admin_perms'], $_SESSION['admin_last_active']);
            return false;
        }
        $_SESSION['admin_role']  = (string)($row['role'] ?? 'super');
        $_SESSION['admin_perms'] = admin_perms_array($row['perms'] ?? '');
    } catch (Throwable $e) {
        // 查库失败不阻断登录（避免数据库瞬时故障把所有人踢下线）
    }
    // 活跃时间戳每 60 秒最多写一次：以前每个请求都写，等于每个请求都让会话「变脏」
    if (empty($_SESSION['admin_last_active']) || time() - (int)$_SESSION['admin_last_active'] >= 60) {
        $_SESSION['admin_last_active'] = time();
    }
    auth_snapshot_admin();
    return true;
}

// 管理员未登录强制跳转登录页
/**
 * 页面 → 权限映射（服务端强制：手输 URL 也拦得住）
 * 按文件名前缀匹配，_do.php 跟随主页面；未列出的页面默认放行（如 login/logout/index 特殊处理）。
 */
function admin_page_perm(string $script): string {
    $b = basename($script);
    // 特殊优先：管理员管理自身
    if (strpos($b, 'user') === 0) return 'admins';
    // 精确匹配表（优先）
    $exact = [
        'coach_settle.php' => 'finance', 'coach_settle_do.php' => 'finance', 'coach_settle_lib.php' => 'finance',
        'coach_agreement.php' => 'contract', 'coach_agreement_do.php' => 'contract', 'coach_agreement_view.php' => 'contract',
        'index.php' => 'dashboard',
        'scan_diag.php' => 'ops',
        // v14 新增独立功能：统一登记权限
        'search.php' => 'dashboard', 'inbox.php' => 'ops', 'calendar.php' => 'schedule',
        'export_hub.php' => 'report', 'timeline.php' => 'db',
        'health_check.php' => 'db', 'student_import.php' => 'people',
        'host_check.php' => 'system',
        // v15 新增：班级编排（归排课权限口径）
        'classes.php' => 'schedule', 'classes_do.php' => 'schedule',
        // v11 新增模块：必须显式登记权限，否则会「登录即可访问」形成越权
        'recycle.php' => 'db', 'recycle_do.php' => 'db',
        'refund.php' => 'finance', 'refund_do.php' => 'finance',
        'review.php' => 'people', 'review_do.php' => 'people', 'my_eval_do.php' => 'people',
        'review_photo_do.php' => 'people',   // v18：课后点评照片上传/删除
        'supervise.php' => 'finance', 'supervise_do.php' => 'finance',
        'export.php' => 'report',
        'debug_lib.php' => 'db',
        // v13 新增模块：同样必须显式登记，否则会被下面的 @deny 兜底拦成 403
        'makeup.php' => 'leave', 'makeup_do.php' => 'leave',            // 学员自助补课（审批权归请假/排课口径）
        'injury.php' => 'people', 'injury_do.php' => 'people',          // 上课异常记录（属学员档案）
        'student_file.php' => 'people', 'student_file_do.php' => 'people', 'student_file_get.php' => 'people', // 材料归档
        'coach_avail.php' => 'schedule', 'coach_avail_do.php' => 'schedule', // 教练可排时段
        'schedule_shift.php' => 'schedule', 'schedule_shift_do.php' => 'schedule', // 批量顺延
        // v14 新增：支出登记 / 月结锁定（财务口径，归 finance 权限）
        'expense.php' => 'finance', 'expense_do.php' => 'finance',
        'month_close.php' => 'finance', 'month_close_do.php' => 'finance',
        'print_log.php' => 'finance',
    ];
    if (isset($exact[$b])) return $exact[$b];
    // 显式公开页：登录后即可访问（无独立权限项）
    $public = ['print.php', 'login.php', 'logout.php'];
    if (in_array($b, $public, true)) return '@public';
    // 前缀匹配表
    $map = [
        'people'     => 'people', 'student' => 'people', 'coach' => 'people',
        'course'     => 'course', 'court' => 'course',
        'schedule'   => 'schedule',
        'leave'      => 'leave',
        'contract'   => 'contract',
        'finance'    => 'finance', 'tax' => 'finance', 'lesson_log' => 'finance',
        'report'     => 'report',
        'alert'      => 'ops', 'mail' => 'ops', 'message_admin' => 'ops', 'trial_admin' => 'ops',
        'site_config'=> 'system', 'web_config' => 'system', 'system_mode' => 'system',
        'backup'     => 'db', 'supabase' => 'db', 'db_admin' => 'db', 'operation_log' => 'db',
        'debug_tools'=> 'db',
    ];
    foreach ($map as $prefix => $perm) {
        if (strpos($b, $prefix) === 0) return $perm;
    }
    // 未显式登记的主页面一律拒绝：新增页面必须先在上面登记权限，杜绝「登录即可访问」的越权
    return '@deny';
}
/** 自动守卫：在 require_admin_login 成功后对当前脚本做权限校验（内联 403，避免递归） */
function admin_auto_guard(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $perm = admin_page_perm($_SERVER['SCRIPT_NAME'] ?? '');
    if ($perm === '@public') return;                    // 显式公开页
    if ($perm !== '@deny' && admin_can($perm)) return;  // 已授权
    // @deny = 未登记权限的主页面：拒绝并提示管理员补登记
    http_response_code(403);
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>无权限</title></head>' .
         '<body style="font-family:-apple-system,\'PingFang SC\',\'Microsoft YaHei\',sans-serif;' .
         'display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#f5f7fa">' .
         '<div style="max-width:460px;background:#fff;padding:32px;border-radius:12px;' .
         'box-shadow:0 8px 30px rgba(0,0,0,.08);border-top:4px solid #d93026">' .
         '<h2 style="font-size:19px;margin:0 0 12px;color:#1f2329">无权限访问</h2>' .
         '<p style="color:#646a73;font-size:14px;line-height:1.7;margin:0 0 20px">' .
         '当前账号未被授权访问此模块。如需权限，请联系超级管理员调整。</p>' .
         '<a href="javascript:history.back()" style="display:inline-block;padding:9px 20px;' .
         'background:#1565c0;color:#fff;border-radius:6px;text-decoration:none;font-size:14px">返回上页</a>' .
         '</div></body></html>';
    exit;
}
function require_admin_login() {
    if (!is_admin_logged_in()) {
        header('Location: ' . site_url('admin/login.php'));
        exit;
    }
    // 细粒度权限自动守卫（服务端强制，手输 URL 也拦得住）
    admin_auto_guard();
    // 只在 GET 上放锁：POST 处理端还要写 flash / 跳转，保持会话打开
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') session_release();
}

// 获取当前管理员信息 ['id'=>, 'username'=>, 'realname'=>]
function current_admin(): array {
    if (empty($GLOBALS['__auth_admin']) && !is_admin_logged_in()) return [];
    return $GLOBALS['__auth_admin'] ?? [
        'id'       => $_SESSION['admin_id'],
        'username' => $_SESSION['admin_username'] ?? '',
        'realname' => $_SESSION['admin_realname'] ?? '',
    ];
}

// 管理员登录成功调用：session_regenerate_id 防会话固定
function admin_login_ok(array $user) {
    session_regenerate_id(true);       // 重新生成session id，丢弃旧session
    // CSRF token 随登录轮换：防会话固定（攻击者预先埋下的 token 在登录后失效）。
    // ⚠️ 只在登录时轮换，不在每次敏感操作后轮换 —— 后者会让同时打开的多个标签页
    //    互相把对方的 token 弄失效（本项目曾因会话锁问题修过多标签页场景）。
    unset($_SESSION['csrf_token'], $GLOBALS['__csrf_token']);
    $_SESSION['admin_id']         = $user['id'];
    $_SESSION['admin_username']   = $user['username'];
    $_SESSION['admin_realname']   = $user['realname'];
    $_SESSION['admin_role']       = $user['role'] ?? 'super';
    $_SESSION['admin_perms']      = admin_perms_array($user['perms'] ?? '');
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
/**
 * 会话存活性回查：账号被后台停用/删除后，已登录的会话必须立刻失效。
 * 为什么每次请求都查：这里是一条主键命中查询（SQLite rowid 查找，微秒级），
 * 比"4 小时后才失效"的安全漏洞划算得多；也没有用缓存，符合本项目不使用缓存的约束。
 */
function auth_account_alive(string $table, int $id): bool {
    if ($id <= 0) return false;
    if (!in_array($table, ['student', 'coach', 'users'], true)) return false;
    try {
        $st = db()->prepare("SELECT status FROM {$table} WHERE id=?");
        $st->execute([$id]);
        $v = $st->fetchColumn();
        return $v !== false && (int)$v === 1;
    } catch (Throwable $e) {
        return false;   // 查不到就当作失效，宁可让用户重新登录
    }
}

function is_student_logged_in(): bool {
    if (!empty($GLOBALS['__auth_student'])) return true;
    start_session();
    if (empty($_SESSION['student_id'])) return false;
    if (!empty($_SESSION['student_last_active']) && (time() - $_SESSION['student_last_active']) > 14400) {
        unset($_SESSION['student_id'], $_SESSION['student_name']);
        return false;
    }
    // 存活判定 + 取完整学员行合并为一次主键查询：
    // 旧实现先 auth_account_alive() 查 status、再查完整行，同一请求查两次学员表。
    // 现在用这一条 SELECT * 同时完成两件事：查不到 / 停用 / 软删都立即失效会话。
    // 完整行还保证 remain_lesson / level 等业务字段可用（makeup.php 曾因缺字段显示课时 0）。
    $row = null;
    try {
        $st = db()->prepare('SELECT * FROM student WHERE id=? AND status=1 AND IFNULL(deleted_at,"")=""');
        $st->execute([(int)$_SESSION['student_id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $row = null; }
    if (!$row) {
        unset($_SESSION['student_id'], $_SESSION['student_name'], $_SESSION['student_phone'], $_SESSION['student_last_active']);
        return false;
    }
    if (empty($_SESSION['student_last_active']) || time() - (int)$_SESSION['student_last_active'] >= 60) {
        $_SESSION['student_last_active'] = time();
    }
    $GLOBALS['__auth_student'] = $row;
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
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') session_release();
}

function current_student(): array {
    if (empty($GLOBALS['__auth_student']) && !is_student_logged_in()) return [];
    return $GLOBALS['__auth_student'] ?? [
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
    if (!empty($GLOBALS['__auth_parent'])) return true;
    start_session();
    if (empty($_SESSION['parent_student_id'])) return false;
    if (!empty($_SESSION['parent_last_active']) && (time() - $_SESSION['parent_last_active']) > 7200) {
        unset($_SESSION['parent_student_id'], $_SESSION['parent_name'], $_SESSION['parent_student_name']);
        return false;
    }
    // 孩子被停用/删除后，家长会话同样立即失效（家长端看到的就是这个学员的数据）
    if (!auth_account_alive('student', (int)$_SESSION['parent_student_id'])) {
        unset($_SESSION['parent_student_id'], $_SESSION['parent_name'], $_SESSION['parent_student_name'], $_SESSION['parent_last_active']);
        return false;
    }
    if (empty($_SESSION['parent_last_active']) || time() - (int)$_SESSION['parent_last_active'] >= 60) {
        $_SESSION['parent_last_active'] = time();
    }
    $GLOBALS['__auth_parent'] = [
        'student_id'   => (int)$_SESSION['parent_student_id'],
        'name'         => (string)($_SESSION['parent_name'] ?? ''),
        'student_name' => (string)($_SESSION['parent_student_name'] ?? ''),
    ];
    return true;
}

function require_parent_login() {
    if (!is_parent_logged_in()) {
        $back = safe_back_path((string)($_SERVER['REQUEST_URI'] ?? ''));
        header('Location: ' . site_url('parent_login.php' . ($back !== '' ? '?back=' . urlencode($back) : '')));
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') session_release();
}

function current_parent(): array {
    if (empty($GLOBALS['__auth_parent']) && !is_parent_logged_in()) return [];
    return $GLOBALS['__auth_parent'] ?? [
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

/**
 * 家长名下的全部孩子（v13 多孩切换）
 * ------------------------------------------------------------------
 * 口径：同一「监护人手机」下、状态正常的学员，全部可切换。
 * 为什么这么定：孩子的 student.phone 是唯一的，一个家长不可能用同一个号码登记两个孩子，
 * 所以只能按 guardian_phone 归集；登录时仍要求知道其中一个孩子的手机号，
 * 不知道号码的人拿不到列表（等于二次凭据），不会因为猜中一个号码就看到别人家孩子。
 * @return array<int,array{id:int,name:string}>
 */
function parent_kids(PDO $pdo, int $studentId): array {
    $st = $pdo->prepare("SELECT guardian_phone FROM student WHERE id=?");
    $st->execute([$studentId]);
    $gp = (string)($st->fetchColumn() ?: '');
    if (trim($gp) === '') return [];
    $q = $pdo->prepare("SELECT id, name FROM student
                        WHERE guardian_phone=? AND status=1
                        ORDER BY id ASC");
    $q->execute([$gp]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function parent_logout() {
    start_session();
    unset($_SESSION['parent_student_id'], $_SESSION['parent_name'], $_SESSION['parent_student_name'], $_SESSION['parent_last_active']);
}

// ============ 教练登录态（独立第三套session命名空间） ============
function is_coach_logged_in(): bool {
    if (!empty($GLOBALS['__auth_coach'])) return true;
    start_session();
    if (empty($_SESSION['coach_id'])) return false;
    if (!empty($_SESSION['coach_last_active']) && (time() - $_SESSION['coach_last_active']) > 14400) {
        unset($_SESSION['coach_id'], $_SESSION['coach_name']);
        return false;
    }
    // 停用即时生效：教练被停用后不能再上课、不能再结算
    if (!auth_account_alive('coach', (int)$_SESSION['coach_id'])) {
        unset($_SESSION['coach_id'], $_SESSION['coach_name'], $_SESSION['coach_phone'], $_SESSION['coach_last_active']);
        return false;
    }
    if (empty($_SESSION['coach_last_active']) || time() - (int)$_SESSION['coach_last_active'] >= 60) {
        $_SESSION['coach_last_active'] = time();
    }
    $GLOBALS['__auth_coach'] = [
        'id'    => (int)$_SESSION['coach_id'],
        'name'  => (string)($_SESSION['coach_name'] ?? ''),
        'phone' => (string)($_SESSION['coach_phone'] ?? ''),
    ];
    return true;
}

function require_coach_login() {
    if (!is_coach_logged_in()) {
        header('Location: ' . site_url('coach_login.php'));
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') session_release();
}

function current_coach(): array {
    if (empty($GLOBALS['__auth_coach']) && !is_coach_logged_in()) return [];
    return $GLOBALS['__auth_coach'] ?? [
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
// ⚠️ 旧接口，现统一转发到 login_guard（落库，换 Cookie / 换 IP 都绕不过）。
// 保留这三个函数名只是为了不动各 _do.php 的调用点。
// 规则与 login_guard_check/fail/clear 一致：10 分钟内错 5 次锁 15 分钟，错满 10 次锁 60 分钟。
// $key 仅作为账号维度的区分键（IP 或公开端标识），不再依赖 session。
function check_login_limit(string $key): array {
    return login_guard_check('legacy', $key);
}

// 记录一次失败：累计 5 次锁 15 分钟、累计 10 次锁 60 分钟
function record_login_fail(string $key) {
    login_guard_fail('legacy', $key);
}

// 登录成功清空失败计数
function clear_login_fail(string $key) {
    login_guard_clear('legacy', $key);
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
//
// v11 扩展（可选参数，老调用点完全不受影响）：
//   $target  对象标识，如 'contract:12'，用于按对象翻查「这份合同被改过几次」
//   $before  修改前的关键字段（数组或 JSON 字符串），只放**会被审的字段**，不要把整行塞进来
//   $after   修改后的同名字段
// 只记「改成了什么」才有追责价值：光有「修改了合同」这句话，回查时仍然要人肉比对。
function log_operation(string $operateType, string $content, string $target = '', $before = null, $after = null) {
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
    $enc = function ($v) {
        if ($v === null) return '';
        if (is_string($v)) return mb_substr($v, 0, 4000);
        $j = json_encode($v, JSON_UNESCAPED_UNICODE);
        return $j === false ? '' : mb_substr($j, 0, 4000);
    };
    $ip = '';
    try { $ip = (string)($_SERVER['REMOTE_ADDR'] ?? ''); } catch (Throwable $e) { }
    $stmt = $pdo->prepare("INSERT INTO operation_log(admin_id,operate_type,content,created_at,before_json,after_json,target,ip)
                           VALUES(?,?,?,?,?,?,?,?)");
    $stmt->execute([$aid, $operateType, $content, date('Y-m-d H:i:s'), $enc($before), $enc($after), $target, $ip]);
}

// ============ CSRF token 校验（AJAX接口统一调用） ============
// ⚠️ 已按要求关闭 CSRF 校验：函数保留为空实现，确保已有调用点无需改动
function ajax_csrf_check() {
    // 不做任何校验，直接放行
    return;
}

// ============ GET 快速操作 CSRF 校验（统一入口） ============
// ⚠️ 已按要求关闭 CSRF 校验：函数保留为空实现，确保已有调用点无需改动
function csrf_check_get() {
    // 不做任何校验，直接放行
    return;
}
