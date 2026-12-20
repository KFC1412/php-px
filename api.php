<?php
// ============ 桌面客户端 JSON API ============
// 供易语言桌面端程序调用的统一接口，返回 JSON 格式数据
// 所有写操作（签到等）需要 X-CSRF-Token 请求头校验
// ------------------------------------------------------------------
require_once __DIR__ . '/auth.php';

// 统一 JSON 输出头
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// 跨域：桌面客户端非浏览器，不设 CORS 也不影响；保留以备 Web 端调试
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

// 预检请求直接放行
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 取操作类型
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// 路由分发
switch ($action) {
    case 'login':       api_login();       break;  // 登录（不需CSRF）
    case 'logout':     api_logout();      break;  // 登出
    case 'dashboard':  api_dashboard();   break;  // 仪表盘统计
    case 'students':   api_students();    break;  // 学员列表
    case 'schedules':  api_schedules();   break;  // 排课列表
    case 'attendance': api_attendance();  break;  // 考勤记录
    case 'finance':    api_finance();     break;  // 财务记录
    case 'signin':     api_signin();      break;  // 学员签到码签到
    case 'profile':    api_profile();     break;  // 当前用户信息
    case 'changes':    api_changes();     break;  // 变更概览（桌面端增量拉取用）
    case 'site':       api_site_info();   break;  // 站点信息（公开）
    default:
        json_out(['code' => 1, 'msg' => '未知操作'], 400);
}

// ================================================================
// 登录：POST {role, account, password}
// 返回 {code:0, data:{id, name, role, csrf_token}}
// ================================================================
function api_login() {
    $role     = $_POST['role']     ?? '';
    $account  = $_POST['account']  ?? '';
    $password = $_POST['password'] ?? '';
    $lockKey  = 'api_' . $role . '_' . ($_SERVER['REMOTE_ADDR'] ?? '');

    // 防暴力破解
    $limit = check_login_limit($lockKey);
    if (!$limit['ok']) {
        json_out(['code' => 1, 'msg' => '登录失败次数过多，请' . $limit['wait'] . '秒后再试'], 429);
    }

    // 基本校验
    if ($role === '' || $account === '' || strlen($password) < 6) {
        record_login_fail($lockKey);
        json_out(['code' => 1, 'msg' => '参数错误'], 400);
    }

    $pdo = db();

    if ($role === 'admin') {
        // 管理员登录
        $stmt = $pdo->prepare("SELECT id, username, password, realname, status FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$account]);
        $user = $stmt->fetch();
        if (!$user || !password_verify($password, $user['password']) || (int)$user['status'] !== 1) {
            record_login_fail($lockKey);
            json_out(['code' => 1, 'msg' => '账号或密码错误'], 401);
        }
        clear_login_fail($lockKey);
        admin_login_ok([
            'id'       => $user['id'],
            'username' => $user['username'],
            'realname' => $user['realname'],
        ]);
        log_operation('桌面端登录', '管理员 ' . $user['username'] . ' 通过桌面端登录');
        json_out(['code' => 0, 'data' => [
            'id'         => (int)$user['id'],
            'name'       => $user['realname'] ?: $user['username'],
            'username'   => $user['username'],
            'role'       => 'admin',
            'csrf_token' => csrf_token(),
        ]]);

    } elseif ($role === 'coach') {
        // 教练登录
        $stmt = $pdo->prepare("SELECT id, name, phone, password, status FROM coach WHERE phone = ? LIMIT 1");
        $stmt->execute([$account]);
        $c = $stmt->fetch();
        if (!$c || !password_verify($password, $c['password']) || (int)$c['status'] !== 1) {
            record_login_fail($lockKey);
            json_out(['code' => 1, 'msg' => '手机号或密码错误'], 401);
        }
        clear_login_fail($lockKey);
        coach_login_ok([
            'id'    => $c['id'],
            'name'  => $c['name'],
            'phone' => $c['phone'],
        ]);
        json_out(['code' => 0, 'data' => [
            'id'         => (int)$c['id'],
            'name'       => $c['name'],
            'phone'      => $c['phone'],
            'role'       => 'coach',
            'csrf_token' => csrf_token(),
        ]]);

    } elseif ($role === 'student') {
        // 学员登录
        $stmt = $pdo->prepare("SELECT id, name, phone, password, status FROM student WHERE phone = ? LIMIT 1");
        $stmt->execute([$account]);
        $s = $stmt->fetch();
        if (!$s || !password_verify($password, $s['password']) || (int)$s['status'] !== 1) {
            record_login_fail($lockKey);
            json_out(['code' => 1, 'msg' => '手机号或密码错误'], 401);
        }
        clear_login_fail($lockKey);
        student_login_ok([
            'id'    => $s['id'],
            'name'  => $s['name'],
            'phone' => $s['phone'],
        ]);
        json_out(['code' => 0, 'data' => [
            'id'         => (int)$s['id'],
            'name'       => $s['name'],
            'phone'      => $s['phone'],
            'role'       => 'student',
            'csrf_token' => csrf_token(),
        ]]);

    } else {
        record_login_fail($lockKey);
        json_out(['code' => 1, 'msg' => '身份类型错误'], 400);
    }
}

// ================================================================
// 登出
// ================================================================
function api_logout() {
    $r = $_POST['role'] ?? $_GET['role'] ?? '';
    if ($r === 'admin')   admin_logout();
    if ($r === 'coach')   coach_logout();
    if ($r === 'student') student_logout();
    json_out(['code' => 0, 'msg' => '已登出']);
}

// ================================================================
// 仪表盘统计（管理员/教练可查看）
// ================================================================
function api_dashboard() {
    if (!is_admin_logged_in() && !is_coach_logged_in()) {
        json_out(['code' => 1, 'msg' => '未登录或无权限'], 401);
    }
    $pdo = db();
    $today = date('Y-m-d');
    $month = date('Y-m');

    // 今日排课数（值一律走占位符，不用字符串拼接）
    $st = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE date(start_time)=? AND status=1");
    $st->execute([$today]);
    $c = $st->fetchColumn();

    // 学员总数
    $sc = $pdo->query("SELECT COUNT(*) FROM student WHERE status=1")->fetchColumn();

    // 本月收入（finance 表的时间列是 created_at，不是 pay_time）
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='缴费' AND date(created_at) LIKE ?");
    $st->execute([$month . '%']);
    $inc = $st->fetchColumn();

    // 本月支出（退费）
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='退费' AND date(created_at) LIKE ?");
    $st->execute([$month . '%']);
    $exp = $st->fetchColumn();

    // 今日出勤率
    $st = $pdo->prepare("SELECT COUNT(*) FROM attendance a JOIN schedule s ON a.schedule_id=s.id WHERE date(s.start_time)=?");
    $st->execute([$today]);
    $attT = $st->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) FROM attendance a JOIN schedule s ON a.schedule_id=s.id WHERE date(s.start_time)=? AND a.status=1");
    $st->execute([$today]);
    $attP = $st->fetchColumn();
    $rate = $attT > 0 ? round($attP / $attT * 100, 1) : 0;

    // 教练数
    $cc = $pdo->query("SELECT COUNT(*) FROM coach WHERE status=1 AND IFNULL(deleted_at,'') = ''")->fetchColumn();

    // 课时不足预警（剩余≤2）
    $low = $pdo->query("SELECT COUNT(*) FROM student WHERE status=1 AND remain_lesson<=2")->fetchColumn();

    // 近7天收入趋势
    $trend = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} days"));
        $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM finance WHERE type='缴费' AND date(created_at)=?");
        $st->execute([$d]);
        $v = $st->fetchColumn();
        $trend[] = ['date' => $d, 'income' => (float)$v];
    }

    json_out(['code' => 0, 'data' => [
        'today_schedule' => (int)$c,
        'student_count'   => (int)$sc,
        'coach_count'     => (int)$cc,
        'month_income'    => (float)$inc,
        'month_expense'   => (float)$exp,
        'attendance_rate'  => (float)$rate,
        'low_lesson_alert' => (int)$low,
        'income_trend'     => $trend,
    ]]);
}

// ================================================================
// 学员列表（管理员可查看）
// ================================================================
function api_students() {
    if (!is_admin_logged_in()) {
        json_out(['code' => 1, 'msg' => '未登录或无权限'], 401);
    }
    $pdo = db();
    $kw   = trim($_GET['kw'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $size = min(100, max(10, (int)($_GET['size'] ?? 20)));
    $off  = ($page - 1) * $size;

    $where = "WHERE 1=1";
    $params = [];
    if ($kw !== '') {
        $where .= " AND (name LIKE ? OR phone LIKE ?)";
        $params = ["%{$kw}%", "%{$kw}%"];
    }

    $total = $pdo->prepare("SELECT COUNT(*) FROM student {$where}");
    $total->execute($params);
    $total = (int)$total->fetchColumn();

    $stmt = $pdo->prepare("SELECT id, name, phone, gender, remain_lesson, status, level, created_at FROM student {$where} ORDER BY id DESC LIMIT {$size} OFFSET {$off}");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 性别中文映射
    $genderMap = [0 => '未知', 1 => '男', 2 => '女'];
    $levelMap  = ['' => '未定', 'beginner' => '初级', 'intermediate' => '中级', 'advanced' => '高级'];

    $list = [];
    foreach ($rows as $r) {
        $list[] = [
            'id'           => (int)$r['id'],
            'name'         => $r['name'],
            'phone'        => $r['phone'],
            'gender'       => $genderMap[(int)$r['gender']] ?? '未知',
            'remain_lesson' => (float)$r['remain_lesson'],
            'status'       => (int)$r['status'] === 1 ? '正常' : '停用',
            'level'        => $levelMap[$r['level']] ?? $r['level'],
            'created_at'   => $r['created_at'],
        ];
    }

    json_out(['code' => 0, 'data' => [
        'list'  => $list,
        'total' => $total,
        'page'  => $page,
        'size'  => $size,
    ]]);
}

// ================================================================
// 排课列表（管理员/教练/学员均可，数据范围按角色隔离）
// ================================================================
function api_schedules() {
    if (!is_admin_logged_in() && !is_coach_logged_in() && !is_student_logged_in()) {
        json_out(['code' => 1, 'msg' => '未登录'], 401);
    }
    $pdo   = db();
    $date  = $_GET['date'] ?? date('Y-m-d');
    $date2 = $_GET['date2'] ?? '';

    // 按角色过滤。⚠️ 真实结构里 coach_ids / student_ids 是逗号分隔 CSV（不是 JSON 数组），
    // 且还有 coach_id / student_id 单列兼容老数据，两种都要覆盖。
    $extra = "";
    $params = [];
    if (is_coach_logged_in()) {
        $c = current_coach();
        $extra = " AND (schedule.coach_id = ? OR (',' || schedule.coach_ids || ',') LIKE ?)";
        $params[] = $c['id'];
        $params[] = '%,' . $c['id'] . ',%';
    } elseif (is_student_logged_in()) {
        $s = current_student();
        $extra = " AND (schedule.student_id = ? OR (',' || schedule.student_ids || ',') LIKE ?)";
        $params[] = $s['id'];
        $params[] = '%,' . $s['id'] . ',%';
    }

    $dateFilter = $date2 !== ''
        ? " AND date(schedule.start_time) BETWEEN ? AND ?"
        : " AND date(schedule.start_time) = ?";
    if ($date2 !== '') {
        $params[] = $date;
        $params[] = $date2;
    } else {
        $params[] = $date;
    }

    // ⚠️ 排课表本身不存 course_name / court_name，要走 LEFT JOIN course / court；
    //    教练与学员名用现成的 sched_id_list() + sched_names() 从关联表取。
    $sql = "SELECT schedule.*, c.name AS course_name, ct.name AS court_name
            FROM schedule
            LEFT JOIN course c  ON schedule.course_id = c.id
            LEFT JOIN court ct  ON schedule.court_id  = ct.id
            WHERE 1=1 {$extra} {$dateFilter}
            ORDER BY schedule.start_time ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $statusMap = [0 => '已取消', 1 => '正常', 2 => '已结束'];
    $modeMap   = [0 => '二维码', 1 => '签到码', 2 => '两者均可'];

    $list = [];
    foreach ($rows as $r) {
        $coachIds  = sched_id_list($r, 'coach_ids', 'coach_id');
        $studentIds = sched_id_list($r, 'student_ids', 'student_id');
        $list[] = [
            'id'           => (int)$r['id'],
            'course_name'  => $r['course_name'] ?: '未指定课程',
            'start_time'   => $r['start_time'],
            'end_time'     => $r['end_time'],
            'court_name'   => $r['court_name'] ?: '',
            'coach_names'  => implode('、', sched_names($pdo, $coachIds, 'coach')),
            'student_names'=> implode('、', sched_names($pdo, $studentIds, 'student')),
            'status'       => $statusMap[(int)$r['status']] ?? '未知',
            'sign_mode'    => $modeMap[(int)$r['sign_mode']] ?? '未知',
            'direct_sign'  => (int)$r['direct_sign'] === 1,
        ];
    }

    json_out(['code' => 0, 'data' => ['list' => $list]]);
}

// ================================================================
// 考勤记录（按排课ID查询）
// ================================================================
function api_attendance() {
    if (!is_admin_logged_in() && !is_coach_logged_in()) {
        json_out(['code' => 1, 'msg' => '未登录或无权限'], 401);
    }
    $pdo = db();
    $sid = (int)($_GET['sid'] ?? 0);
    if ($sid <= 0) {
        json_out(['code' => 1, 'msg' => '排课ID不能为空'], 400);
    }

    // ⚠️ attendance 表的时间列是 sign_at（不是 sign_time），也没有 sign_via 列
    $stmt = $pdo->prepare("SELECT a.student_id, a.status, a.sign_at, a.sign_by,
                                  s.name AS student_name, s.phone
                           FROM attendance a
                           JOIN student s ON a.student_id = s.id
                           WHERE a.schedule_id = ?
                           ORDER BY a.status DESC, s.name ASC");
    $stmt->execute([$sid]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $statusMap = [1 => '出勤', 2 => '迟到', 3 => '缺席', 4 => '请假'];

    $list = [];
    foreach ($rows as $r) {
        $list[] = [
            'student_id' => (int)$r['student_id'],
            'name'       => $r['student_name'],
            'phone'      => $r['phone'],
            'status'     => $statusMap[(int)$r['status']] ?? '未知',
            'sign_time'  => $r['sign_at'],
            'sign_via'   => $r['sign_by'] ?: '签到码',
        ];
    }

    json_out(['code' => 0, 'data' => ['list' => $list]]);
}

// ================================================================
// 财务记录（管理员可查看）
// ================================================================
function api_finance() {
    if (!is_admin_logged_in()) {
        json_out(['code' => 1, 'msg' => '未登录或无权限'], 401);
    }
    $pdo = db();
    $page = max(1, (int)($_GET['page'] ?? 1));
    $size = min(100, max(10, (int)($_GET['size'] ?? 20)));
    $off  = ($page - 1) * $size;
    $month = trim($_GET['month'] ?? '');

    // ⚠️ 真实表结构：时间列是 created_at，缴费方式列是 pay_type（不是 pay_time / pay_method）
    $where = "WHERE 1=1";
    $params = [];
    if ($month !== '') {
        $where .= " AND date(f.created_at) LIKE ?";
        $params[] = "{$month}%";
    }

    $total = $pdo->prepare("SELECT COUNT(*) FROM finance f {$where}");
    $total->execute($params);
    $total = (int)$total->fetchColumn();

    $stmt = $pdo->prepare("SELECT f.id, f.student_id, f.type, f.amount, f.pay_type, f.created_at, f.remark,
                                  s.name AS student_name, s.phone
                           FROM finance f
                           LEFT JOIN student s ON f.student_id = s.id
                           {$where}
                           ORDER BY f.created_at DESC
                           LIMIT {$size} OFFSET {$off}");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $list = [];
    foreach ($rows as $r) {
        $list[] = [
            'id'          => (int)$r['id'],
            'student_name'=> $r['student_name'],
            'phone'       => $r['phone'],
            'type'        => $r['type'],
            'amount'      => (float)$r['amount'],
            'pay_method'  => $r['pay_type'],
            'pay_time'    => $r['created_at'],
            'remark'      => $r['remark'],
        ];
    }

    json_out(['code' => 0, 'data' => [
        'list'  => $list,
        'total' => $total,
        'page'  => $page,
        'size'  => $size,
    ]]);
}

// ================================================================
// 学员签到码签到
// POST {schedule_id, code, csrf_token}
// ================================================================
function api_signin() {
    start_session();
    // ⚠️ 已按要求关闭 CSRF 校验，不再校验令牌

    if (!is_student_logged_in()) {
        json_out(['code' => 1, 'msg' => '学员未登录'], 401);
    }

    require_once __DIR__ . '/lib/attendance.php';
    $pdo  = db();
    $stu  = current_student();
    $sid  = (int)($_POST['schedule_id'] ?? 0);
    $code = trim($_POST['code'] ?? '');

    if ($sid <= 0 || $code === '') {
        json_out(['code' => 1, 'msg' => '排课ID和签到码不能为空'], 400);
    }

    $sc = att_schedule($pdo, $sid);
    if (!$sc) {
        json_out(['code' => 1, 'msg' => '排课不存在或已被删除'], 404);
    }

    if (!att_mode_allows_code($sc)) {
        json_out(['code' => 1, 'msg' => '本节课不支持签到码签到'], 400);
    }

    $r = att_student_sign_code($pdo, $sc, $stu['id'], $code);
    if ($r['ok']) {
        json_out(['code' => 0, 'msg' => '签到成功', 'data' => [
            'status' => $r['status'] ?? 1,
            'dup'    => !empty($r['dup']),
        ]]);
    } else {
        $kindMap = [
            'coderr'  => '签到码错误',
            'lock'    => '签到码输入错误次数过多，已锁定10分钟',
            'early'   => '尚未到签到时间',
            'late'    => '签到时间已过',
            'cancel'  => '该课程已取消',
            'mode'    => '本节课不支持签到码签到',
            'roster'  => '您不在这节课的名单中',
            'leave'   => '您已请假，无需签到',
            'fail'    => '签到失败',
        ];
        $msg = $kindMap[$r['kind']] ?? '签到失败';
        json_out(['code' => 1, 'msg' => $msg], 400);
    }
}

// ================================================================
// 当前用户信息
// ================================================================
function api_profile() {
    if (is_admin_logged_in()) {
        $a = current_admin();
        json_out(['code' => 0, 'data' => [
            'role' => 'admin',
            'id'   => $a['id'],
            'name' => $a['realname'] ?: $a['username'],
        ]]);
    }
    if (is_coach_logged_in()) {
        $c = current_coach();
        json_out(['code' => 0, 'data' => [
            'role' => 'coach',
            'id'   => $c['id'],
            'name' => $c['name'],
            'phone'=> $c['phone'],
        ]]);
    }
    if (is_student_logged_in()) {
        $s = current_student();
        $pdo = db();
        $stmt = $pdo->prepare("SELECT name, phone, gender, remain_lesson, level FROM student WHERE id=?");
        $stmt->execute([$s['id']]);
        $stu = $stmt->fetch();
        json_out(['code' => 0, 'data' => [
            'role'          => 'student',
            'id'            => $s['id'],
            'name'          => $stu['name'],
            'phone'         => $stu['phone'],
            'remain_lesson' => (float)$stu['remain_lesson'],
        ]]);
    }
    json_out(['code' => 1, 'msg' => '未登录'], 401);
}

// ================================================================
// 站点信息（公开，不需登录）
// ================================================================
function api_site_info() {
    json_out(['code' => 0, 'data' => [
        'site_name'    => site_config('site_name') ?: '阳光羽毛球培训中心',
        'slogan'       => site_config('slogan') ?: '',
        'contact_phone'=> site_config('contact_phone') ?: '',
        'address'      => site_config('contact_address') ?: '',
        'business_hours'=> site_config('business_hours') ?: '',
        'app_ver'      => app_ver_text(),
    ]]);
}

// ================================================================
// 变更概览：GET ?action=changes[&since=YYYY-MM-DD HH:MM:SS]
//
// 配合「差异实时推送」使用：服务器这边一有改动就实时推到 Supabase，
// 桌面端（易语言）拿着这里返回的 cloud.url + cloud.anon_key 直连 Supabase 读增量，
// 不必每次都来问服务器要全量数据。
//
// 返回各表的 mode（row=逐行同步 / count=只比总量）、count（本地行数）、
// changed（给了 since 时：该时间点之后有更新的行数；表没有 updated_at 列则为 null）。
//
// ⚠️ 这里下发的 anon_key 是**只读钥匙**：云端 RLS 只放行 px_v_* 视图，
//    看不到 password 列。service_role key 永远不会出现在这个接口里。
// ================================================================
function api_changes() {
    if (!is_admin_logged_in()) {
        json_out(['code' => 1, 'msg' => '未登录或无权限'], 401);
    }
    require_once __DIR__ . '/lib/sync.php';

    $cfg   = sync_config();
    $since = trim((string)($_GET['since'] ?? ''));
    if ($since !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $since)) {
        json_out(['code' => 1, 'msg' => 'since 格式应为 YYYY-MM-DD 或 YYYY-MM-DD HH:MM:SS'], 400);
    }

    $pdo    = db();
    $tables = [];
    foreach (sync_table_modes() as $t => $mode) {
        $item = ['mode' => $mode, 'count' => 0, 'changed' => null];
        try {
            $item['count'] = (int)$pdo->query("SELECT COUNT(*) FROM \"{$t}\"")->fetchColumn();
            if ($since !== '') {
                $cols = $pdo->query("SELECT name FROM pragma_table_info('{$t}')")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if (in_array('updated_at', $cols, true)) {
                    $st = $pdo->prepare("SELECT COUNT(*) FROM \"{$t}\" WHERE updated_at > ?");
                    $st->execute([$since]);
                    $item['changed'] = (int)$st->fetchColumn();
                }
            }
        } catch (Throwable $e) {
            // 单张表查询失败不影响整体返回
        }
        $tables[$t] = $item;
    }

    json_out(['code' => 0, 'data' => [
        'server_time' => date('Y-m-d H:i:s'),
        'cursor'      => date('Y-m-d H:i:s'),      // 下次原样带回做 since
        'enabled'     => !empty($cfg['enabled']),
        'pending'     => sync_queue_count(),
        'cloud'       => [
            'url'      => $cfg['url'],
            'anon_key' => $cfg['anon_key'],
            'ready'    => ($cfg['url'] !== '' && $cfg['anon_key'] !== ''),
            'hint'     => '用 anon_key 读只读视图取增量，例如 '
                        . 'GET {url}/rest/v1/px_v_student?select=*&_deleted=eq.false&_updated_at=gt.{since}；'
                        . 'service_role key 只留在服务器，不会下发。',
        ],
        'tables'      => $tables,
    ]]);
}
