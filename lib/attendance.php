<?php
/**
 * 上课考勤 / 扫码签到
 * ------------------------------------------------------------------
 * 数据模型（attendance 表，schedule_id + student_id 唯一）：
 *   一条 = 某次排课中某位学员的到场状态；重复签到/点名只更新不新增。
 *   status：1 出勤 / 2 迟到 / 0 缺席
 *
 * 三条入口（签到方式由教练在点名台按【每节课】设定 schedule.sign_mode）：
 *   1) 学员扫教练展示的二维码 → student/sign_in.php → att_student_sign(…, '学员扫码', 'qr')
 *      签到链接形如 student/sign_in.php?sid=12&t=<HMAC>，没有 HMAC 就无法伪造签到。
 *   2) 学员手输教练出示的 6 位签到码 → student/sign_in.php（POST）→ att_student_sign_code()
 *      签到码由 att_code() 用同一把密钥 HMAC 派生，整节课固定；错了连续 N 次锁定 M 分钟。
 *   3) 教练端点名 → coach/attendance.php → att_mark()
 *
 * sign_mode：0 二维码（默认，与原行为一致）｜1 只允许签到码｜2 两种都可以。
 *
 * 与课时的关系：考勤**不**影响课时扣减（仍由「标记已上完」决定），
 * 只作为到课记录，避免引入第二条课时真源。
 */

if (!function_exists('sched_id_list')) {
    require_once __DIR__ . '/../config.php';
}

// 签到时间窗：上课前 2 小时 ~ 下课后 2 小时（窗口外不允许自助签到，教练仍可点名补录）
if (!defined('ATT_BEFORE_MIN')) define('ATT_BEFORE_MIN', 120);
if (!defined('ATT_AFTER_MIN'))  define('ATT_AFTER_MIN', 120);
// 超过开课时间多少分钟算迟到
if (!defined('ATT_LATE_MIN'))   define('ATT_LATE_MIN', 10);

// ---------------- 签到方式（schedule.sign_mode，教练在点名台设定） ----------------
if (!defined('ATT_MODE_QR'))    define('ATT_MODE_QR', 0);      // 只出示二维码
if (!defined('ATT_MODE_CODE'))  define('ATT_MODE_CODE', 1);    // 只出示 6 位签到码
if (!defined('ATT_MODE_BOTH'))  define('ATT_MODE_BOTH', 2);    // 两种都可以
// ---------------- 「一键签到」（schedule.direct_sign，教练在点名台设定） ----------------
// 学员在学员端点一下即完成签到，既不用扫二维码、也不用输签到码。
// ⚠️ 默认必须是「不允许」：这个开关一开，本节课的二维码与签到码就形同虚设
//    （学员根本不需要看教练出示什么，教练也无从确认学员本人是否到场）。
//    所以它是教练对本节课的**显式授权**，且服务端每次签到都重新判一次
//    —— 只在页面上不显示按钮不算设防（旧链接/收藏仍会留着）。
if (!defined('ATT_DIRECT_OFF')) define('ATT_DIRECT_OFF', 0);   // 不允许（默认）
if (!defined('ATT_DIRECT_ON'))  define('ATT_DIRECT_ON', 1);    // 允许
// 签到码：位数、连续失败上限、锁定时长（窗口＝锁定时长，过期自动清零）
if (!defined('ATT_CODE_LEN'))      define('ATT_CODE_LEN', 6);
if (!defined('ATT_CODE_MAX_TRY'))  define('ATT_CODE_MAX_TRY', 5);
if (!defined('ATT_CODE_LOCK_MIN')) define('ATT_CODE_LOCK_MIN', 10);

/** 签到签名密钥（首次自动生成并落库，轮换后所有旧二维码失效） */
function att_secret(): string {
    $pdo = db();
    $st = $pdo->prepare("SELECT sval FROM web_setting WHERE skey='att_secret'");
    $st->execute();
    $v = (string)$st->fetchColumn();
    if ($v !== '') return $v;

    $v   = bin2hex(random_bytes(32));
    $now = date('Y-m-d H:i:s');
    // web_setting.updated_at 是 NOT NULL，INSERT 必须带上，否则约束失败
    $pdo->prepare("INSERT OR IGNORE INTO web_setting(skey,sval,remark,updated_at) VALUES('att_secret',?,?,?)")
        ->execute([$v, '扫码签到签名密钥（自动生成，勿泄露/勿删）', $now]);
    // 并发下可能已被别的请求写入，以库内值为准
    $st->execute();
    return (string)$st->fetchColumn();
}

/** 取排课的「签到盐日期」（排课开始日的 Y-m-d），让二维码/一键签到令牌跨天失效 */
function att_salt_date(int $scheduleId): string {
    // 同一请求内多次生成/校验时缓存，避免反复查库
    if (!isset($GLOBALS['__att_salt'])) $GLOBALS['__att_salt'] = [];
    if (isset($GLOBALS['__att_salt'][$scheduleId])) return $GLOBALS['__att_salt'][$scheduleId];
    try {
        $st = db()->prepare("SELECT start_time FROM schedule WHERE id=?");
        $st->execute([$scheduleId]);
        $t = (string)$st->fetchColumn();
        // 取排课开始日的日期部分；解析失败返回空串（让令牌校验必然失败，不放开）
        $d = $t !== '' ? substr($t, 0, 10) : '';
        $GLOBALS['__att_salt'][$scheduleId] = $d;
        return $d;
    } catch (PDOException $e) {
        return '';
    }
}

/** 某次排课的签到令牌（HMAC，防伪造；盐含排课日期，跨天即失效）
 *  长度 12 位十六进制 = 48bit 熵：暴力猜中概率 ~1/2.8e14，配合登录失败锁定足够安全。
 *  从 24 位缩到 12 位是为了把签到 URL 压到 ~58 字符，降低二维码密度、提升屏幕→摄像头识别率。
 *  ⚠️ 改长度会让旧二维码当天失效（跨天本就失效），低峰期上线即可。 */
const ATT_TOKEN_LEN = 12;
function att_token(int $scheduleId): string {
    return substr(hash_hmac('sha256', 'att|' . $scheduleId . '|' . att_salt_date($scheduleId), att_secret()), 0, ATT_TOKEN_LEN);
}

/** 校验签名令牌 */
function att_token_ok(int $scheduleId, string $token): bool {
    if ($scheduleId <= 0 || $token === '') return false;
    return hash_equals(att_token($scheduleId), $token);
}

/** 学员扫码签到地址（二维码内容） */
function att_sign_url(int $scheduleId): string {
    return site_url('student/sign_in.php?sid=' . $scheduleId . '&t=' . att_token($scheduleId));
}

// ============================================================
//  「一键签到」直达令牌（与二维码令牌刻意分开，见下方说明）
// ============================================================

/**
 * 一键签到直达令牌。
 * ⚠️ **必须与 att_token()（二维码令牌）分开**，两个原因：
 *   ① 二维码令牌的含义是「学员当场看到了教练出示的码」，它本身就是签到凭据；
 *      如果一键签到复用它，学员在学员端点一下就能签，二维码与签到码同时失去意义。
 *   ② 更要命的是开关失效：若复用同一个令牌，教练把 direct_sign 关掉之后，
 *      学员此前拿到/收藏的那个地址**依然有效**（服务端无从区分它是"扫到的"还是"点来的"）。
 *      用独立令牌后，服务端拿到 `d` 参数就知道「这是走一键签到的」，
 *      于是每次都能按 direct_sign 现判，教练关掉即刻失效。
 */
function att_direct_token(int $scheduleId): string {
    if ($scheduleId <= 0) return '';
    // 与二维码令牌同源：盐含排课日期，跨天即失效（避免截图/转发的旧链接被长期使用）
    return substr(hash_hmac('sha256', 'attdirect|' . $scheduleId . '|' . att_salt_date($scheduleId), att_secret()), 0, ATT_TOKEN_LEN);
}

/** 校验一键签到直达令牌 */
function att_direct_token_ok(int $scheduleId, string $token): bool {
    if ($scheduleId <= 0 || $token === '') return false;
    return hash_equals(att_direct_token($scheduleId), $token);
}

/** 学员端「一键签到」直达地址（仅当教练允许时才该被渲染/放行） */
function att_direct_url(int $scheduleId): string {
    return site_url('student/sign_in.php?sid=' . $scheduleId . '&d=' . att_direct_token($scheduleId));
}

/** 本节课是否允许学员「一键签到」（教练在点名台设定，默认不允许） */
function att_direct_allows($sc): bool {
    $v = is_array($sc) ? (int)($sc['direct_sign'] ?? 0) : (int)$sc;
    return $v === ATT_DIRECT_ON;
}

/** 一键签到状态的中文名 */
function att_direct_label($sc): string {
    return att_direct_allows($sc) ? '允许' : '不允许';
}

// ============================================================
//  签到方式（每节课可设：二维码 / 签到码 / 两者都可以）
// ============================================================

/** 签到方式选项：值 => 名称（页面下拉/按钮用同一份文案） */
function att_mode_options(): array {
    return [
        ATT_MODE_QR   => '二维码',
        ATT_MODE_CODE => '签到码',
        ATT_MODE_BOTH => '二维码或签到码',
    ];
}

/** 取签到方式并归一化：非法值一律当作「二维码」（＝老库/老数据的原行为） */
function att_sign_mode($sc): int {
    $m = is_array($sc) ? (int)($sc['sign_mode'] ?? 0) : (int)$sc;
    return in_array($m, [ATT_MODE_QR, ATT_MODE_CODE, ATT_MODE_BOTH], true) ? $m : ATT_MODE_QR;
}

/** 签到方式中文名 */
function att_mode_label($sc): string {
    $o = att_mode_options();
    return $o[att_sign_mode($sc)] ?? '二维码';
}

/** 该课是否允许扫二维码签到 */
function att_mode_allows_qr($sc): bool {
    $m = att_sign_mode($sc);
    return $m === ATT_MODE_QR || $m === ATT_MODE_BOTH;
}

/** 该课是否允许输入签到码签到 */
function att_mode_allows_code($sc): bool {
    $m = att_sign_mode($sc);
    return $m === ATT_MODE_CODE || $m === ATT_MODE_BOTH;
}

/**
 * 本节课的 6 位签到码。
 * 与二维码令牌同源（att_secret()），但**整节课固定**：教练在点名台读一次即可，
 * 不需要页面轮询刷新（若按时间轮换，教练读到旧码反而会让学员必然签不上）。
 * 防穷举不靠轮换，靠 att_code_try_* 的失败锁定。
 */
function att_code(int $scheduleId): string {
    if ($scheduleId <= 0) return '';
    $mod = (int)pow(10, ATT_CODE_LEN);
    $n   = hexdec(substr(hash_hmac('sha256', 'attcode|' . $scheduleId, att_secret()), 0, 8)) % $mod;
    return str_pad((string)$n, ATT_CODE_LEN, '0', STR_PAD_LEFT);
}

/** 归一化学员输入：去掉空格/连字符等非数字字符 */
function att_code_norm($in): string {
    $s = preg_replace('/\D/', '', (string)$in);
    return $s === null ? '' : $s;
}

/** 校验签到码（长度必须正好 ATT_CODE_LEN 位，常数时间比较） */
function att_code_ok(int $scheduleId, $input): bool {
    if ($scheduleId <= 0) return false;
    $c = att_code_norm($input);
    return strlen($c) === ATT_CODE_LEN && hash_equals(att_code($scheduleId), $c);
}

/**
 * 签到码尝试状态：是否已锁定、还能试几次。
 * 窗口＝ATT_CODE_LOCK_MIN 分钟（同时是锁定时长）；窗口过期即自动清零，不需要清理任务。
 * @return array ['locked'=>bool, 'fails'=>int, 'left'=>int]
 */
function att_code_try_state(PDO $pdo, int $scheduleId, int $studentId): array {
    $fresh = ['locked' => false, 'fails' => 0, 'left' => ATT_CODE_MAX_TRY];
    if ($scheduleId <= 0 || $studentId <= 0) return $fresh;
    $st = $pdo->prepare("SELECT fail_count, last_at FROM att_code_try WHERE schedule_id=? AND student_id=?");
    $st->execute([$scheduleId, $studentId]);
    $r = $st->fetch();
    if (!$r) return $fresh;
    $last = strtotime((string)$r['last_at']);
    if ($last === false || time() - $last > ATT_CODE_LOCK_MIN * 60) return $fresh;
    $f = (int)$r['fail_count'];
    return ['locked' => $f >= ATT_CODE_MAX_TRY, 'fails' => $f, 'left' => max(0, ATT_CODE_MAX_TRY - $f)];
}

/** 记一次失败，返回剩余可尝试次数（0 表示已锁定） */
function att_code_try_fail(PDO $pdo, int $scheduleId, int $studentId): int {
    if ($scheduleId <= 0 || $studentId <= 0) return 0;
    $now = date('Y-m-d H:i:s');
    // 窗口起点：早于该时刻的旧记录视为过期，应重置为 1
    $windowStart = date('Y-m-d H:i:s', time() - ATT_CODE_LOCK_MIN * 60);
    try {
        // 原子 UPSERT：用 CASE 表达式在 SQL 内部完成「窗口内+1 / 窗口外重置为 1」，
        // 避免「读-改-写」三步在并发下相互覆盖（多个请求读到相同旧值 → 锁定计数被低估）
        $pdo->prepare("INSERT INTO att_code_try(schedule_id,student_id,fail_count,first_at,last_at)
                       VALUES(?,?,1,?,?)
                       ON CONFLICT(schedule_id,student_id) DO UPDATE SET
                           fail_count = CASE
                               WHEN att_code_try.last_at < ? THEN 1
                               ELSE att_code_try.fail_count + 1
                           END,
                           last_at = excluded.last_at")
            ->execute([$scheduleId, $studentId, $now, $now, $windowStart]);
        // 读回最新计数（此刻已原子写入）
        $st = $pdo->prepare("SELECT fail_count FROM att_code_try WHERE schedule_id=? AND student_id=?");
        $st->execute([$scheduleId, $studentId]);
        $f = (int)$st->fetchColumn();
        return max(0, ATT_CODE_MAX_TRY - $f);
    } catch (PDOException $e) {
        return 0;   // 写入失败按已锁定处理，宁可误锁也不放开穷举
    }
}

/** 清空失败计数（签到成功后调用） */
function att_code_try_clear(PDO $pdo, int $scheduleId, int $studentId): void {
    if ($scheduleId <= 0 || $studentId <= 0) return;
    try {
        $pdo->prepare("DELETE FROM att_code_try WHERE schedule_id=? AND student_id=?")
            ->execute([$scheduleId, $studentId]);
    } catch (PDOException $e) { /* 清不掉不影响本次签到 */ }
}

/**
 * 学员端「去签到」入口的形态 —— 三种取值，页面据此渲染不同按钮：
 *   'direct' 教练已允许「一键签到」→ 带直达令牌，点一下即签到
 *   'code'   只给「输签到码」页（能不用摄像头就完成，且必须知道教练出示的码）
 *   'scan'   只能扫码 → 指到学员端「扫一扫」页（教练未开一键签到，也没有签到码可用）
 * ⚠️ 顺序即优先级：教练显式开了「一键签到」才走直达；否则优先给签到码（不依赖摄像头）。
 */
function att_enter_kind(array $sc): string {
    if (att_direct_allows($sc)) return 'direct';
    if (att_mode_allows_code($sc)) return 'code';
    return 'scan';
}

/** 学员端「去签到」入口地址（与 att_enter_label() 配套，形态见 att_enter_kind()） */
function att_enter_url(array $sc): string {
    switch (att_enter_kind($sc)) {
        case 'direct': return att_direct_url((int)$sc['id']);
        case 'code':   return site_url('student/sign_in.php?sid=' . (int)$sc['id']);
        default:       return site_url('student/scan.php');
    }
}

/** 与 att_enter_url() 配套的按钮文案 */
function att_enter_label(array $sc): string {
    switch (att_enter_kind($sc)) {
        case 'direct': return '我要签到';
        case 'code':   return '输签到码';
        default:       return '去扫码';
    }
}

/** 只能扫码时的说明文案（学员端「当前可签到课程」表里用） */
function att_enter_hint(array $sc): string {
    if (att_direct_allows($sc)) return '';
    if (att_mode_allows_code($sc)) return '输入教练出示的 ' . ATT_CODE_LEN . ' 位签到码';
    return '扫教练出示的二维码';
}

/** 取排课（附带课程名/场地名，找不到返回 null） */
function att_schedule(PDO $pdo, int $scheduleId): ?array {
    $st = $pdo->prepare("SELECT s.*, c.name AS course_name, ct.name AS court_name
                         FROM schedule s
                         LEFT JOIN course c  ON s.course_id = c.id
                         LEFT JOIN court  ct ON s.court_id  = ct.id
                         WHERE s.id=?");
    $st->execute([$scheduleId]);
    $r = $st->fetch();
    return $r ?: null;
}

/** 该排课的学员ID列表 */
function att_members(array $sc): array {
    return sched_id_list($sc, 'student_ids', 'student_id');
}

/** 考勤状态元信息：[中文, 徽章类] */
function att_status_meta(int $status): array {
    static $m = [
        1 => ['出勤', 'green'],
        2 => ['迟到', 'orange'],
        0 => ['缺席', 'red'],
    ];
    return $m[$status] ?? ['未知', 'gray'];
}

/** 一次取回某排课的全部考勤记录：student_id => row */
function att_rows(PDO $pdo, int $scheduleId): array {
    $st = $pdo->prepare("SELECT * FROM attendance WHERE schedule_id=?");
    $st->execute([$scheduleId]);
    $out = [];
    foreach ($st->fetchAll() as $r) { $out[(int)$r['student_id']] = $r; }
    return $out;
}

/**
 * 批量取多场排课的签到计数：schedule_id => ['signed','attend','late','absent']
 * 用于列表页一次性展示「已签到 x / 共 y」，避免逐行查库。
 */
function att_counts(PDO $pdo, array $scheduleIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $scheduleIds), function ($v) { return $v > 0; })));
    if (!$ids) return [];
    $q = $pdo->query("SELECT schedule_id, status, COUNT(*) c FROM attendance
                      WHERE schedule_id IN (" . implode(',', $ids) . ") GROUP BY schedule_id, status");
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $sid = (int)$r['schedule_id'];
        if (!isset($out[$sid])) $out[$sid] = ['signed' => 0, 'attend' => 0, 'late' => 0, 'absent' => 0];
        $out[$sid][(int)$r['status'] === 1 ? 'attend' : ((int)$r['status'] === 2 ? 'late' : 'absent')] += (int)$r['c'];
    }
    foreach ($out as $sid => $c) { $out[$sid]['signed'] = $c['attend'] + $c['late']; }
    return $out;
}

/** 计数 → 简短的展示文本，如「已签 2/3（迟到1）」；无课时返回 — */
function att_count_text(array $c, int $total): string {
    if ($total <= 0) return '—';
    if (empty($c['signed']) && empty($c['absent'])) return '未签 0/' . $total;
    $t = '已签 ' . (int)($c['signed'] ?? 0) . '/' . $total;
    if (!empty($c['late']))   $t .= '（迟到' . (int)$c['late'] . '）';
    if (!empty($c['absent'])) $t .= '（缺席' . (int)$c['absent'] . '）';
    return $t;
}

/**
 * 自助签到时间窗校验。
 * @return array ['ok'=>bool, 'msg'=>string, 'code'=>string]
 *         code ∈ ''(通过) | cancel | badtime | early | late —— 供调用方映射成 msg= 码
 */
function att_window(PDO $pdo, array $sc, ?int $nowTs = null): array {
    if ((int)$sc['status'] === 3) return ['ok' => false, 'msg' => '该排课已被取消，无需签到', 'code' => 'cancel'];
    $now = $nowTs ?? time();
    $s = strtotime((string)$sc['start_time']);
    $e = strtotime((string)$sc['end_time']);
    if ($s === false || $e === false) return ['ok' => false, 'msg' => '排课时间异常，无法签到', 'code' => 'badtime'];
    if ($now < $s - ATT_BEFORE_MIN * 60) {
        return ['ok' => false, 'code' => 'early',
                'msg' => '还未到签到时间（上课前 ' . ATT_BEFORE_MIN . ' 分钟开放签到）'];
    }
    if ($now > $e + ATT_AFTER_MIN * 60) {
        return ['ok' => false, 'code' => 'late',
                'msg' => '签到已结束（下课后 ' . ATT_AFTER_MIN . ' 分钟内可签到），请联系教练补录'];
    }
    return ['ok' => true, 'msg' => '', 'code' => ''];
}

/** 统一的失败结果（kind 供页面映射成 msg= 码或内联文案） */
function att_fail(string $kind, string $msg): array {
    return ['ok' => false, 'status' => 0, 'msg' => $msg, 'dup' => false, 'kind' => $kind];
}

/**
 * 自助签到前置校验（两种签到方式共用）。
 * 顺序与原实现一致：方式 → 名单 → 时间窗 → 请假 → 重复。
 * 通过返回 null；不通过返回 att_fail() 结果（重复签到时 ok=true、dup=true）。
 */
function att_sign_precheck(PDO $pdo, array $sc, int $studentId, string $via): ?array {
    $sid      = (int)$sc['id'];
    $isCode   = ($via === 'code');
    $isDirect = ($via === 'direct');

    // 「一键签到」＝免凭据签到，必须由教练对本节课显式授权（schedule.direct_sign）。
    // ⚠️ 这里是**服务端**判定：页面上不渲染按钮只是体验，不是设防 ——
    //    学员保存过的直达地址会在开关关掉后继续被请求，必须在这里拦住。
    if ($isDirect && !att_direct_allows($sc)) {
        return att_fail('direct', '本节课未开放「一键签到」，请扫教练出示的二维码或输入签到码');
    }
    // 签到方式：教练设了签到码就不认二维码，反之亦然（否则「设定」形同虚设）
    if ($isCode && !att_mode_allows_code($sc)) {
        return att_fail('mode', '本节课使用扫码签到，请对准教练出示的二维码');
    }
    if (!$isCode && !$isDirect && !att_mode_allows_qr($sc)) {
        return att_fail('mode', '本节课使用签到码签到，请在签到页输入教练出示的签到码');
    }
    if (!in_array($studentId, att_members($sc), true)) {
        return att_fail('roster', '您不在这节课的名单中');
    }
    $w = att_window($pdo, $sc);
    // kind 直接沿用 att_window 的 code（early/late/cancel/badtime），方便调用方映射成 msg= 码
    if (!$w['ok']) return att_fail(($w['code'] ?? '') !== '' ? (string)$w['code'] : 'window', (string)$w['msg']);

    // 已获准请假：本次课不扣课时，也不需要签到
    if (in_array($studentId, sched_leave_approved_ids($pdo, $sid), true)) {
        return att_fail('leave', '您已获准请假，本次课无需签到');
    }

    $rows = att_rows($pdo, $sid);
    if (isset($rows[$studentId])) {
        [$label] = att_status_meta((int)$rows[$studentId]['status']);
        $r = att_fail('dup', '您已签到（' . $label . '），无需重复签到');
        $r['ok']     = true;
        $r['dup']    = true;
        $r['status'] = (int)$rows[$studentId]['status'];
        return $r;
    }
    return null;
}

/**
 * 学员自助签到（扫码 / 一键签到 / 签到码，三条路共用一个写入口）。
 * @param string $source 来源说明，落库到 sign_by，如「学员扫码」/「学员一键签到」
 * @param string $via    'qr' 扫二维码 / 'direct' 一键签到 / 'code' 输入签到码
 *                       （决定签到方式校验与失败计数处理）
 * @return array ['ok','status','msg','dup','kind']
 */
function att_student_sign(PDO $pdo, array $sc, int $studentId, string $source = '学员扫码', string $via = 'qr'): array {
    $bad = att_sign_precheck($pdo, $sc, $studentId, $via);
    if ($bad !== null) return $bad;

    $sid = (int)$sc['id'];
    // 迟到判定：签到时刻晚于「开课时间 + ATT_LATE_MIN 分钟」
    $status = (time() > (int)strtotime((string)$sc['start_time']) + ATT_LATE_MIN * 60) ? 2 : 1;

    if (!att_mark($pdo, $sid, $studentId, $status, $source)) {
        return att_fail('fail', '签到失败，请重试或联系教练');
    }
    if ($via === 'code') att_code_try_clear($pdo, $sid, $studentId);

    [$label] = att_status_meta($status);
    $opName = $via === 'code' ? '学员签到码签到' : ($via === 'direct' ? '学员一键签到' : '学员扫码签到');
    log_operation($opName, '排课ID=' . $sid . ' 学员ID=' . $studentId . ' 结果=' . $label);
    return ['ok' => true, 'status' => $status, 'msg' => '签到成功：' . $label, 'dup' => false, 'kind' => 'ok'];
}

/**
 * 学员用「6 位签到码」自助签到（含签到方式校验与防穷举锁定）。
 * @return array ['ok','status','msg','dup','kind','left']  kind ∈ ok|dup|mode|roster|window|leave|lock|coderr|fail
 */
function att_student_sign_code(PDO $pdo, array $sc, int $studentId, string $code): array {
    $sid = (int)$sc['id'];
    $bad = att_sign_precheck($pdo, $sc, $studentId, 'code');
    if ($bad !== null) return $bad;

    // 先看锁定，再看码本身 —— 锁定时不泄露「码是否猜对」
    if (att_code_try_state($pdo, $sid, $studentId)['locked']) {
        return att_fail('lock', '签到码错误次数过多，请 ' . ATT_CODE_LOCK_MIN . ' 分钟后再试');
    }
    if (!att_code_ok($sid, $code)) {
        $left = att_code_try_fail($pdo, $sid, $studentId);
        log_operation('学员签到码校验失败', '排课ID=' . $sid . ' 学员ID=' . $studentId . ' 剩余可试' . $left . '次');
        $r = att_fail('coderr', '签到码不正确，请核对教练出示的 ' . ATT_CODE_LEN . ' 位签到码');
        $r['left'] = $left;
        return $r;
    }
    $r = att_student_sign($pdo, $sc, $studentId, '学员输入签到码', 'code');
    $r['left'] = ATT_CODE_MAX_TRY;
    return $r;
}

/**
 * 写入/更新考勤（点名与签到共用）。status 只能是 1/2/0。
 * attendance 有 UNIQUE(schedule_id, student_id)，用 UPSERT 保证「重复只更新不新增」。
 */
function att_mark(PDO $pdo, int $scheduleId, int $studentId, int $status, string $by, string $remark = ''): bool {
    if ($scheduleId <= 0 || $studentId <= 0) return false;
    if (!in_array($status, [0, 1, 2], true)) return false;
    try {
        $pdo->prepare("INSERT INTO attendance(schedule_id,student_id,status,sign_at,sign_by,remark,created_at)
                       VALUES(?,?,?,?,?,?,?)
                       ON CONFLICT(schedule_id,student_id) DO UPDATE SET
                           status=excluded.status, sign_at=excluded.sign_at,
                           sign_by=excluded.sign_by, remark=excluded.remark")
            ->execute([$scheduleId, $studentId, $status, date('Y-m-d H:i:s'), mb_substr($by, 0, 50), mb_substr($remark, 0, 200), date('Y-m-d H:i:s')]);
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** 撤销某学员的考勤记录 */
function att_unmark(PDO $pdo, int $scheduleId, int $studentId): bool {
    $st = $pdo->prepare("DELETE FROM attendance WHERE schedule_id=? AND student_id=?");
    $st->execute([$scheduleId, $studentId]);
    return $st->rowCount() > 0;
}
