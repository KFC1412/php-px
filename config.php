<?php
// ============ 版本号（全站唯一真源）============
// 改版本号**只改下面这一行**；前台 / 后台 / 学员端 / 教练端的所有页脚都读这个常量。
// ⚠️ 必须定义在任何 require / 函数调用之前 —— 各端 footer.php 直接输出它，页面不重复定义。
// ⚠️ 命名用 APP_VER 而不是 VERSION：VERSION 太宽泛，容易与后续引入的组件/库撞名。
// ⚠️ 页面里统一用短输出标签包住 xclean(app_ver_text())，**不要在某个页脚里手拼 'v' 或硬编码版本号**：
//    硬编码会在下次升版本时漏改，各端页脚显示不一致（测试按「页面值 == 常量值」比对，会直接红）。
// ⚠️⚠️ 本注释块里**绝不能写出 PHP 的「结束标签」那两个字符**：单行注释遇到它会**提前结束 PHP 模式**，
//    本文件后面的全部代码会被当成 HTML 原样吐给浏览器（整站变源码），而 `php -l` 仍报「无语法错误」。
//    本轮实测踩过：页面输出的正是本文件正文、APP_VER 从未被定义 ⇒ 守卫见 tests「单行注释扫描 + require 无输出」。
if (!defined('APP_VER')) { define('APP_VER', '1.0.0'); }

// 版本号展示文本（统一出口）：统一带 'v' 前缀，避免各页面各写一种格式。
if (!function_exists('app_ver_text')) {
    function app_ver_text() { return 'v' . APP_VER; }
}

// 项目全局配置文件 - 羽毛球培训管理系统
// 技术栈：原生PHP8.3 + SQLite，禁止任何前端框架/CDN

// 时区统一设置为上海
date_default_timezone_set('Asia/Shanghai');

// 生产环境屏蔽PHP错误详情，仅记录日志
ini_set('display_errors', '0');
ini_set('log_errors', '1');
// PHP 运行错误日志也归到 logs/（与发信、定时任务日志同目录，便于一处排查）
// 按日期分文件：php_error_YYYY-MM-DD.log，避免单个文件无限膨胀；跨天自动切换。
if (!is_dir(__DIR__ . '/logs')) @mkdir(__DIR__ . '/logs', 0775, true);
ini_set('error_log', __DIR__ . '/logs/php_error_' . date('Y-m-d') . '.log');
error_reporting(E_ALL);

// 关闭页面缓存（防止后退看到已登出页面）
header('Cache-Control: no-store, no-cache, must-revalidate, post-check=0, pre-check=0');
header('Pragma: no-cache');
header('Expires: 0');

// 基础安全响应头（与缓存无关，纯防浏览器误判）
//   nosniff：禁止浏览器猜 MIME（防上传文件被当成 HTML/JS 执行）
//   SAMEORIGIN：禁止被第三方站点 iframe 套壳（防点击劫持）
//   Referrer-Policy：跨站跳转不泄露站内路径（签署短链带着 token，泄露即等于拿到签署权限）
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
// HSTS：强制浏览器在 max-age 期内只用 HTTPS 访问（防 SSL 剥离中间人攻击）。
// 仅在 HTTPS 请求时发送 —— 站点已由 .htaccess 强制 301 到 HTTPS，这里只补响应头。
// ⚠️ max-age=31536000（1年）+ includeSubDomains：上线前确认全站 HTTPS 稳定，
//    因为浏览器缓存期间无法回退 HTTP。本地 http 测试不会发此头。
if (function_exists('req_is_https') && req_is_https()) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// ============ 会话初始化（全站唯一入口）============
// 以前这里直接 ini_set，而 config.php 末尾又自启了一次 session_start()：只要某条路径先开了会话，
// 这几行就会被 PHP 判成「会话已激活、设置无效」静默丢弃（历史日志里 197 条
// "Session ini settings cannot be changed" 就是这么来的）——等于 httponly / samesite
// 在部分请求上形同虚设。现统一收敛：先设参数，再启动，全站只走这一个入口。
function session_boot(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.cookie_httponly', '1');    // cookie禁止JS读取
    ini_set('session.cookie_samesite', 'Lax');  // 防御CSRF
    ini_set('session.use_strict_mode', '1');    // 严格模式防会话固定
    ini_set('session.gc_maxlifetime', 14400);   // 会话超时4小时自动登出
    // ============ 三端 session 隔离 ============
    // 默认 PHP 用同一个 PHPSESSID，导致同浏览器同域下「同时登录管理员和学员」会互相挤掉。
    // 这里按请求脚本路径区分 cookie 名：
    //   /admin/*  → PXADMIN    /coach/*  → PXCOACH
    //   /student/* → PXSTU      /parent/* → PXPARENT
    // 顶层入口文件（admin_login.php / coach_login.php / student_login.php / parent_login.php / *_do.php）
    // 也归到对应端；公开签署页 contract_sign.php、API 入口 api.php 等保持 PHPSESSID 不动。
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $sessName = 'PHPSESSID';
    if (strpos($script, '/admin/') !== false || preg_match('#/(admin_login|admin_login_do)\.php$#', $script)) {
        $sessName = 'PXADMIN';
    } elseif (strpos($script, '/coach/') !== false || preg_match('#/(coach_login|coach_login_do)\.php$#', $script)) {
        $sessName = 'PXCOACH';
    } elseif (strpos($script, '/student/') !== false || preg_match('#/(student_login|student_login_do)\.php$#', $script)) {
        $sessName = 'PXSTU';
    } elseif (strpos($script, '/parent/') !== false || preg_match('#/(parent_login|parent_login_do)\.php$#', $script)) {
        $sessName = 'PXPARENT';
    }
    session_name($sessName);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => req_is_https(),
        'samesite' => 'Lax',
    ]);
    session_start();
    // CSRF token 在会话打开时一次生成，并缓存到常量：页面渲染阶段就不必为了取 token
    // 再把会话锁住（session_release 之后 csrf_token() 仍能返回同一个值）。
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $GLOBALS['__csrf_token'] = (string)$_SESSION['csrf_token'];
}

// 提前放掉会话文件锁：身份与权限读完就写回，后面的查库/渲染不再独占会话。
// 同一账号开多个标签页、或扫码页在轮询时，请求不会再互相排队（这是「点了半天才出来」的主因）。
function session_release(): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

// 需要在会话里写东西时用它：自动补一次 session_boot（已释放则重新打开），避免裸写 $_SESSION 落空。
function sess_set(string $key, $val): void {
    session_boot();
    $_SESSION[$key] = $val;
}

// ============ 输出压缩（gzip，纯传输层，与「缓存」无关）============
// 宿主未开 mod_deflate 时由 PHP 兜底：只压文本类响应，跳过图片/文件下载、302 与已带编码的响应。
// 11~50KB 的页面压到约 1/4，弱网与手机端首屏差异明显。
function app_gzip_buffer(string $buf): string {
    if ($buf === '' || strlen($buf) < 1024 || headers_sent()) return $buf;
    $ctype = ''; $hasEnc = false; $hasLen = false;
    foreach (headers_list() as $h) {
        $lh = strtolower($h);
        if (strpos($lh, 'content-type:') === 0)       $ctype = trim(substr($h, 13));
        elseif (strpos($lh, 'content-encoding:') === 0) $hasEnc = true;
        elseif (strpos($lh, 'content-length:') === 0)   $hasLen = true;
    }
    if ($hasEnc || $hasLen) return $buf;
    if ($ctype !== '' && !preg_match('#^(text/|application/(json|javascript|xml)|image/svg)#i', $ctype)) return $buf;
    if (function_exists('gzencode') === false) return $buf;
    header('Content-Encoding: gzip');
    header('Vary: Accept-Encoding');
    return gzencode($buf, 6);
}
// 注意：只排除 CLI（命令行脚本），php -S 也照常压缩，本地就能验证效果。
if (PHP_SAPI !== 'cli'
    && strpos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
    ob_start('app_gzip_buffer');
}

// ============ 协议判定 / 强制 HTTPS ============
// 本请求是否经 HTTPS 到达。判定顺序：
//   ① $_SERVER['HTTPS']：Apache mod_ssl 直接部署时为 'on'
//   ② X-Forwarded-Proto：反向代理 / CDN 卸载 TLS 时 Apache 看不到 HTTPS，只有这个头
// ⚠️ 只判 ① 会在反代场景把 https 站点判成 http：教练出示的二维码内容变成 http://，
//    学员在 https 页面扫到 http 地址 → 页面退回「非安全上下文」→ 浏览器**硬禁摄像头**
//    → 「扫一扫点了没反应」复发。这是手机端扫码最隐蔽的一条复发路径。
function req_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    $fwd = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
    if ($fwd !== '') {
        $first = strtolower(trim(explode(',', $fwd)[0]));   // 多级代理可能是 "https,http"
        if ($first === 'https') return true;
    }
    return false;
}

// 强制 HTTPS：站点已在 Apache 上启用 HTTPS 后把它设为 true，http 请求一律 301 到 https。
// 手机用 http:// 打开本站时浏览器**硬性禁止**网页调摄像头（与任何代码无关），
// 开了这个开关即从根上避免学员拿到 http 地址。
// ⚠️ 默认 false —— 本地调试常用 http://127.0.0.1，开了会直接打不开。
// ⚠️ cli / cli-server（命令行与 php -S）永不跳转，避免把本地测试与脚本全部 301 掉。
// ⚠️ 直接 Apache 部署更推荐在 .htaccess 里跳（见该文件内的注释块）；本开关是替代手段。
if (!defined('FORCE_HTTPS')) { define('FORCE_HTTPS', false); }
if (FORCE_HTTPS && !in_array(PHP_SAPI, array('cli', 'cli-server'), true) && !req_is_https()) {
    $__host = $_SERVER['HTTP_HOST'] ?? '';
    $__uri  = $_SERVER['REQUEST_URI'] ?? '/';
    if ($__host !== '' && !headers_sent()) {
        header('Location: https://' . $__host . $__uri, true, 301);
        exit;
    }
}

// 数据库文件路径
// 加 defined 保护：命令行脚本 / 自检工具可以先 define 一份临时库再 require 本文件，
// 避免为了跑测试去碰线上库（Web 请求里没人预先定义，行为完全一致）。
if (!defined('DB_FILE')) define('DB_FILE', __DIR__ . '/db/badminton.db');

// ============ 库结构版本（schema 版本号，唯一真源）============
// db() 每次请求只用 1 条 PRAGMA user_version 判断库结构是否需要升级，
// 不再做 8~9 条 sqlite_master / PRAGMA 体检。
// ⚠️ 改动表结构（加表 / 加列 / 加索引 / 改触发器）时：改 lib/schema.php，并把这里 +1，
//    然后执行 php db/upgrade.php（它会补结构并把 user_version 写回）。
// ⚠️ 2026-12-15：库里的 user_version 曾虚高到 6，而结构实际停在「补课字段之前」，
//    导致自动升级永远不触发。本次同时新增 refund_apply 表与 leave_apply 两个补课列，
//    版本直接跳到 7，让升级实实在在地跑一次（升级后 user_version 与结构重新对齐）。
define('SCHEMA_VER', 9);   // v9：contract 落库 start_date/end_date（续签要按原周期顺延）
// 上传目录路径
define('UPLOAD_DIR', __DIR__ . '/upload/');
// 上传图片最大尺寸（字节）20KB
define('UPLOAD_IMG_MAX_BYTES', 20480);

// 统一输入校验器（v_* 纯函数）。放在这里而不是各 _do.php 里逐个 require：
// auth.php 会 require config.php，所以后台/学员/教练三端与所有 _do.php 天然可用。
require_once __DIR__ . '/lib/validator.php';

// 统一消息 / 错误出口（msg_sites() 注册表 + msg_html() + err_page()）。
// 与 validator 同理放在这里：auth.php 会 require config.php，
// 因此后台/学员/教练三端与所有 _do.php 天然可用。
require_once __DIR__ . '/lib/error.php';

// 人员档案公共函数（性别 / 出生日期与年龄 / 级别 / 教练专职兼职）。
// ⚠️ 必须排在 validator 之后：年龄计算依赖 v_date()。同样放在这里供三端共用。
require_once __DIR__ . '/lib/profile.php';

// 通用分页（page_ctx / pager_html）：后台列表页共用，放在这里三端都能直接调。
require_once __DIR__ . '/lib/paginate.php';

// 统一发信层（SMTP Hub API 优先，本地 SMTP 容灾兜底）。
// 供后台告警邮件与后续通知类功能共用，零第三方依赖。
require_once __DIR__ . '/lib/mail.php';

// PDO连接SQLite，开启异常模式与外键约束
function db() {
    // 连接缓存放在 $GLOBALS（而非 static）：备份还原需要先用 db_release() 显式关闭旧连接，
    // 否则替换 .db 文件后仍读写旧文件句柄，会出现「恢复了但读到的还是旧数据」。
    if (isset($GLOBALS['__pdo']) && $GLOBALS['__pdo'] instanceof PDO) return $GLOBALS['__pdo'];
    $pdo = null;
    {
        // 数据库自修复：无 db 文件时先创建空文件
        if (!is_file(DB_FILE)) {
            $dir = dirname(DB_FILE);
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            // 先建空文件，PDO 才能打开
            @touch(DB_FILE);
        }
        $pdo = new PDO('sqlite:' . DB_FILE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // 启用外键约束
        $pdo->exec('PRAGMA foreign_keys = ON');
        // 开启WAL模式提升并发读写
        $pdo->exec('PRAGMA journal_mode = WAL');
        // 性能参数（每次连接按需设置，不改库文件）：
        //   cache_size=-16000 → 16MB 页缓存（默认 2MB，几千条流水后报表明显吃紧）
        //   mmap_size        → 256MB 内存映射读，整库 520KB 可全驻内存
        //   temp_store       → 排序/临时表放内存（报表分组统计受益）
        //   synchronous      → WAL 下用 NORMAL：断电最多丢最后一个事务，不会损库
        $pdo->exec('PRAGMA cache_size = -16000');
        $pdo->exec('PRAGMA mmap_size = 268435456');
        $pdo->exec('PRAGMA temp_store = MEMORY');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA busy_timeout = 60000');
        // ── 库结构版本检查（请求路径只做这一件事）──────────────────────────────
        // 以前这里每次请求都跑 8~9 条 sqlite_master / PRAGMA 体检，缺表还要在请求里跑整套建表
        // DDL（WAL 下与业务写入抢锁，是 database is locked 的来源之一）。现改为 user_version
        // 版本号：正常请求只多 1 条 PRAGMA（约 0.01ms）；建表 / 补列 / 补索引统一在
        // lib/schema.php 里，由 db/upgrade.php 主动执行，或库版本落后时按需加载一次。
        // ⚠️ 改表结构时：改 lib/schema.php 的 DDL，并把下面的 SCHEMA_VER 加 1，然后跑 db/upgrade.php。
        $ver = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($ver < SCHEMA_VER) {
            require_once __DIR__ . '/lib/schema.php';
            ensure_schema($pdo);
            $pdo->exec('PRAGMA user_version = ' . SCHEMA_VER);
        }    }
    $GLOBALS['__pdo'] = $pdo;
    return $pdo;
}

// 释放数据库连接：下次 db() 调用会重新打开。
// 用途：数据库备份还原 / 回滚时需要替换 db/badminton.db 文件，
//       必须先把旧连接（以及它持有的文件句柄与页缓存）丢掉，否则写的是旧文件。
function db_release(): void {
    $GLOBALS['__pdo'] = null;
    unset($GLOBALS['__pdo']);
}

// 【已移出】schema_split_sql / sync_queue_* / schema_core_ddl / ensure_schema
// 全部搬到 lib/schema.php，请求路径不再加载；db() 只在版本落后时按需 require 一次。

// 生成CSRF token并存入session，返回token
// ⚠️ 不再直接 session_start()：统一走 session_boot()，避免与 httponly/samesite 设置抢跑。
//    token 在会话打开时就已生成并缓存在 $GLOBALS['__csrf_token']，
//    所以页面渲染阶段（会话锁已释放）取 token 也不会重新打开会话。
function csrf_token() {
    if (!empty($GLOBALS['__csrf_token'])) return (string)$GLOBALS['__csrf_token'];
    if (session_status() !== PHP_SESSION_ACTIVE) session_boot();
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $GLOBALS['__csrf_token'] = (string)$_SESSION['csrf_token'];
    return $GLOBALS['__csrf_token'];
}

// 输出隐藏的CSRF input字段
function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

// 校验POST请求中的CSRF token
// ⚠️ 2026-12-13：此前这里是「空实现直接放行」（历史遗留），等于全站写操作没有 CSRF 防护，
//    任何第三方页面都能替已登录管理员提交表单（增删学员、改合同、改配置）。
//    现恢复真实校验：token 从 POST 字段或 X-CSRF-Token 头取，用 hash_equals 防时序侧信道。
//    校验失败统一 403 + 提示页，不回显任何内部信息。
function csrf_check() {
    $expect = (string)csrf_token();
    $got    = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($expect !== '' && $got !== '' && hash_equals($expect, $got)) return;
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>请求已过期</title></head>'
       . '<body style="font:14px/1.8 system-ui;padding:40px;color:#333">'
       . '<h3 style="color:#c00">请求已过期或来源不可信</h3>'
       . '<p>页面停留时间过长（超过 4 小时）或从其他站点提交都会出现这个提示。</p>'
       . '<p>请返回上一页刷新后重新提交；若反复出现，请退出重新登录。</p>'
       . '</body></html>';
    exit;
}

// 安全过滤输入：去除前后空格与控制字符，转义HTML
function xclean($v) {
    return htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
}

// 解析 php.ini 的容量写法（"8M" / "512K" / "1048576"）→ 字节数
function ini_bytes($v) {
    $v = trim((string)$v);
    if ($v === '') return 0;
    $unit = strtolower(substr($v, -1));
    $num  = (int)$v;
    if ($unit === 'g') return $num * 1024 * 1024 * 1024;
    if ($unit === 'm') return $num * 1024 * 1024;
    if ($unit === 'k') return $num * 1024;
    return $num;
}

// 附件单文件上限：取「2MB」与 php.ini upload_max_filesize 的**较小值**。
// ⚠️ 不要硬编码 2MB：若 ini 被调小（如 1M），硬编码值就形同虚设 —— PHP 会先抛
//    UPLOAD_ERR_INI_SIZE，用户拿到的是笼统的"上传失败"，而不是我们这句能看懂的提示。
function upload_attach_max() {
    $ini = ini_bytes(ini_get('upload_max_filesize'));
    $cap = 2 * 1024 * 1024;
    return ($ini > 0 && $ini < $cap) ? $ini : $cap;
}

// 富文本 HTML 净化：管理员在「内容配置」录入的 HTML（介绍/公告正文/轮播弹窗正文），
// 前台渲染时**必须**统一走本出口，绝不能直接 echo 库里的原文。
// ------------------------------------------------------------------
// ⚠️ 老实现是「黑名单」（逐条剥 script/on*/javascript:），实测被绕过：
//    `<img/src=x/onerror=alert(1)>` 与 `<svg/onload=alert(1)>` —— 只把**空白**当属性
//    分隔符，而浏览器把 `/` 也当分隔符 ⇒ 事件属性原样留在页面上，**真的会执行**。
//    黑名单永远追不上 HTML 解析器，故改为**白名单**：只放行已知安全的标签与属性，
//    其余（含一切未知标签、一切 on* 属性）一律丢弃。
// 注意：不做「剥标签留文本」以外的文本改写，管理员要的排版标签（p/b/img/a/table…）原样保留。
function safe_html($html) {
    $h = (string)$html;
    // 危险标签：带内容时整块剥除（只剥标签会留下正文执行不了，但显示很乱）
    $bilk = 'script|style|iframe|object|embed|form|link|meta|base|svg|math|template|noscript'
          . '|marquee|applet|frame|frameset|portal|plaintext|xmp';
    // 1) 成对出现的整块剥除
    $h = preg_replace('#<\s*(?:' . $bilk . ')\b[^>]*>.*?<\s*/\s*(?:' . $bilk . ')\s*>#is', '', $h);
    // 2) 残留的自闭合 / 未闭合危险标签（含 `<svg/onload=…>` 这种根本没有闭合的写法）
    $h = preg_replace('#<\s*/?\s*(?:' . $bilk . ')\b[^>]*>#is', '', $h);
    // 3) HTML 注释（含条件注释；注释里的标签同样不该进页面）
    $h = preg_replace('#<!--.*?-->#s', '', $h);
    // 4) 逐标签白名单化：属性段允许引号内含 `>`，故用交替分支而不是简单的 [^>]*
    // ⚠️ `<` 后**必须紧跟** `/` 或字母才算标签（HTML 规范如此）：写成 `<\s*` 会把
    //    正文里的 `a < b > c` 误判成 `<b>` 标签，把用户想显示的尖括号吃掉（实测踩过）。
    return preg_replace_callback(
        '#<(/?)([a-zA-Z][a-zA-Z0-9]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>#s',
        function ($m) { return safe_html_tag($m[1] === '/', strtolower($m[2]), $m[3]); },
        $h
    );
}

// 单个标签的白名单化：标签名不在白名单 → 整块丢弃；属性只留白名单内的
function safe_html_tag($close, $name, $raw) {
    static $allow = [
        'p'=>1,'br'=>1,'hr'=>1,'b'=>1,'strong'=>1,'i'=>1,'em'=>1,'u'=>1,'s'=>1,'del'=>1,'ins'=>1,
        'h1'=>1,'h2'=>1,'h3'=>1,'h4'=>1,'h5'=>1,'h6'=>1,
        'ul'=>1,'ol'=>1,'li'=>1,'dl'=>1,'dt'=>1,'dd'=>1,
        'blockquote'=>1,'pre'=>1,'code'=>1,'a'=>1,'img'=>1,
        'table'=>1,'thead'=>1,'tbody'=>1,'tfoot'=>1,'tr'=>1,'th'=>1,'td'=>1,'caption'=>1,
        'div'=>1,'span'=>1,'sup'=>1,'sub'=>1,'figure'=>1,'figcaption'=>1,'small'=>1,'mark'=>1,'abbr'=>1,
        'video'=>1,'audio'=>1,'source'=>1,
    ];
    if (!isset($allow[$name])) return '';
    if ($close) return '</' . $name . '>';
    static $per = [
        'a'      => ['href'=>1,'target'=>1,'rel'=>1],
        'img'    => ['src'=>1,'alt'=>1,'width'=>1,'height'=>1,'loading'=>1],
        'table'  => ['border'=>1,'cellpadding'=>1,'cellspacing'=>1,'width'=>1],
        'th'     => ['colspan'=>1,'rowspan'=>1,'align'=>1,'valign'=>1,'width'=>1,'height'=>1],
        'td'     => ['colspan'=>1,'rowspan'=>1,'align'=>1,'valign'=>1,'width'=>1,'height'=>1],
        'ol'     => ['start'=>1,'type'=>1],
        'li'     => ['value'=>1],
        'video'  => ['src'=>1,'poster'=>1,'width'=>1,'height'=>1,'controls'=>1,'autoplay'=>1,
                     'loop'=>1,'muted'=>1,'playsinline'=>1,'preload'=>1],
        'audio'  => ['src'=>1,'controls'=>1,'autoplay'=>1,'loop'=>1,'muted'=>1,'preload'=>1],
        'source' => ['src'=>1,'type'=>1],
    ];
    static $global = ['class'=>1,'id'=>1,'title'=>1,'dir'=>1,'lang'=>1,'style'=>1];
    $out = '<' . $name;
    if (preg_match_all('#([a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>"\']+))?#',
                       $raw, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $a) {
            $an = strtolower($a[1]);
            if (substr($an, 0, 2) === 'on') continue;                 // 事件属性：永不放行
            if (!isset($global[$an]) && !(isset($per[$name]) && isset($per[$name][$an]))) continue;
            $hasVal = isset($a[2]) && $a[2] !== '';
            if (!$hasVal) { $out .= ' ' . $an; continue; }            // 布尔属性（controls 等）
            $v = trim($a[2], "\"'");
            if ($an === 'style') {
                $s = safe_style($v);
                if ($s !== '') $out .= ' style="' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '"';
            } elseif ($an === 'href' || $an === 'src' || $an === 'poster') {
                if (safe_url($v, $an !== 'href')) {
                    $out .= ' ' . $an . '="' . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '"';
                }
            } elseif ($an === 'target') {
                if ($v !== '_blank' && $v !== '_self') continue;
                $out .= ' target="' . $v . '"';
                if ($v === '_blank') $out .= ' rel="noopener noreferrer"';   // 防 tabnabbing
            } elseif ($an === 'class' || $an === 'id') {
                $c = preg_replace('#[^A-Za-z0-9_\- ]#', '', $v);
                if ($c !== '') $out .= ' ' . $an . '="' . htmlspecialchars($c, ENT_QUOTES, 'UTF-8') . '"';
            } else {
                $out .= ' ' . $an . '="' . htmlspecialchars($v, ENT_QUOTES, 'UTF-8') . '"';
            }
        }
    }
    return $out . '>';
}

// URL 白名单：相对路径放行；有 scheme 的只放行 http/https/mailto/tel；
// 图片 src 额外放行 data:image/*（**排除 svg** —— svg 能内嵌脚本）。
// 判断前先解实体 + 抹掉控制字符/空白，防 `java&#115;cript:` 与 `java\nscript:` 变体。
function safe_url($v, $isSrc = false) {
    $v = trim((string)$v);
    if ($v === '') return false;
    $probe = preg_replace('#[\x00-\x20]+#', '', strtolower(html_entity_decode($v, ENT_QUOTES, 'UTF-8')));
    if (preg_match('#^(javascript|vbscript)\s*:#', $probe)) return false;
    if (strpos($probe, 'data:') === 0) {
        return $isSrc && (bool)preg_match('#^data:image/(png|jpe?g|gif|webp|bmp);base64,#', $probe);
    }
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#', $probe)) {
        return (bool)preg_match('#^(https?|mailto|tel):#', $probe);
    }
    return true;   // 相对路径 / 锚点 / 绝对路径
}

// style 属性白名单：逐条 `prop:value` 过滤，只留安全属性；
// 值里出现 url(/expression/javascript:/@import/-moz-binding 一律丢；
// `position` **不在**白名单 ⇒ 挡掉 `position:fixed` 全屏遮罩钓鱼。
function safe_style($v) {
    static $prop = [
        'color'=>1,'background'=>1,'background-color'=>1,'background-image'=>1,
        'text-align'=>1,'font-weight'=>1,'font-style'=>1,'font-size'=>1,'font-family'=>1,
        'line-height'=>1,'letter-spacing'=>1,'text-decoration'=>1,'text-indent'=>1,
        'margin'=>1,'margin-top'=>1,'margin-bottom'=>1,'margin-left'=>1,'margin-right'=>1,
        'padding'=>1,'padding-top'=>1,'padding-bottom'=>1,'padding-left'=>1,'padding-right'=>1,
        'border'=>1,'border-color'=>1,'border-width'=>1,'border-style'=>1,'border-radius'=>1,
        'border-collapse'=>1,'width'=>1,'height'=>1,'max-width'=>1,'max-height'=>1,
        'min-width'=>1,'min-height'=>1,'list-style'=>1,'list-style-type'=>1,'vertical-align'=>1,
        'display'=>1,'float'=>1,'opacity'=>1,'white-space'=>1,'word-break'=>1,'overflow'=>1,
    ];
    // ⚠️ 刻意**不含 `none`**：正文里没有「合理需要隐藏内容」的场景，
    //    而 `display:none` 可用来把正文/陷阱藏起来（内容操纵）。
    static $display = ['block'=>1,'inline'=>1,'inline-block'=>1,'table'=>1,
                       'table-cell'=>1,'table-row'=>1,'flex'=>1];
    $keep = [];
    foreach (explode(';', (string)$v) as $one) {
        $one = trim($one);
        if ($one === '' || strpos($one, ':') === false) continue;
        [$p, $val] = explode(':', $one, 2);
        $p = strtolower(trim($p));
        $val = trim($val);
        if ($val === '' || !isset($prop[$p])) continue;
        $low = strtolower($val);
        if (preg_match('#url\s*\(|expression|javascript|@import|behavior|-moz-binding#', $low)) continue;
        if ($p === 'display' && !isset($display[$low])) continue;
        $keep[] = $p . ':' . $val;
    }
    return implode(';', $keep);
}

// JSON输出（统一响应格式）
function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// 图片上传处理：校验类型大小并压缩到20KB以内
// 返回保存后的相对路径，失败抛异常
function save_image($field) {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('图片上传失败');
    }
    $tmp = $_FILES[$field]['tmp_name'];
    $size = $_FILES[$field]['size'];
    if ($size > 5 * 1024 * 1024) {
        throw new RuntimeException('原图过大');
    }
    // 校验MIME类型，仅允许jpg/png/webp/gif
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $tmp);
    finfo_close($finfo);
    $allow = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    if (!isset($allow[$mime])) {
        throw new RuntimeException('图片格式不支持');
    }
    // GD压缩到20KB以内
    // 关键：下面统一用 imagejpeg() 输出，所以扩展名必须固定为 .jpg。
    // 若沿用源文件扩展名（webp/png/gif），就会出现「.webp 文件内实际是 JPEG 数据」，
    // 服务器按扩展名返回 Content-Type: image/webp，浏览器按 WebP 解码失败 → 图片无法显示。
    $newName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.jpg';
    $dst = UPLOAD_DIR . $newName;
    // 创建原图资源
    switch ($mime) {
        case 'image/jpeg': $im = imagecreatefromjpeg($tmp); break;
        case 'image/png':  $im = imagecreatefrompng($tmp); break;
        case 'image/webp': $im = imagecreatefromwebp($tmp); break;
        case 'image/gif':  $im = imagecreatefromgif($tmp); break;
        default: throw new RuntimeException('不支持的图片');
    }
    if (!$im) throw new RuntimeException('图片解码失败');

    // 透明图（PNG/WebP/GIF）转 JPEG 前先铺白底，否则透明区域会被填充成黑色
    $cw = imagesx($im); $ch = imagesy($im);
    $canvas = imagecreatetruecolor($cw, $ch);
    $white  = imagecolorallocate($canvas, 255, 255, 255);
    imagefilledrectangle($canvas, 0, 0, $cw - 1, $ch - 1, $white);
    imagecopy($canvas, $im, 0, 0, 0, 0, $cw, $ch);
    imagedestroy($im);
    $im = $canvas;

    // ---- 压缩到 UPLOAD_IMG_MAX_BYTES（默认 20KB）以内 ----
    // 只靠「降质量」并不足以保证达标：高频细节图（树叶、噪点、文字截图）在 800px + 最低质量下
    // 仍可能超出限额（实测 3000x2000 噪点图 800px/q15 为 41.5KB）。所以做成双循环：
    //   ①先在当前宽度上限下从高质量往低试，取第一个达标的（体积最小前提下画质最好）；
    //   ②该宽度下最低质量仍超标，就把宽度乘 0.8 重来，直到达标或触到最小宽度兜底。
    // 这样无论输入多"难压"，写盘的图片都不会超过限额。
    $limit  = UPLOAD_IMG_MAX_BYTES;
    $maxW   = 800;   // 首轮宽度上限（头像等展示位远小于此，够用）
    $floorW = 160;   // 最小宽度兜底，避免极小图被无限缩小
    $data   = null;
    while (true) {
        $w = imagesx($im); $h = imagesy($im);
        $cur = $im;
        if ($w > $maxW) {
            $newH = max(1, (int)round($h * $maxW / $w));
            $cur  = imagecreatetruecolor($maxW, $newH);
            imagecopyresampled($cur, $im, 0, 0, 0, 0, $maxW, $newH, $w, $h);
        }
        $ok = null; $last = null;
        for ($q = 85; $q >= 20; $q -= 5) {
            ob_start();
            imagejpeg($cur, null, $q);
            $d = ob_get_clean();
            $last = $d;                       // 本尺寸下体积最小的结果，作兜底
            if (strlen($d) <= $limit) { $ok = $d; break; }
        }
        if ($cur !== $im) imagedestroy($cur);
        if ($ok !== null)            { $data = $ok;   break; }   // 达标
        if ($maxW <= $floorW)        { $data = $last; break; }   // 已到最小尺寸，取最小结果
        $maxW = (int)round($maxW * 0.8);
    }
    imagedestroy($im);
    file_put_contents($dst, $data);

    // 兜底校验：万一仍超出（理论上不会），宁可报错也不要落一个超大文件进站
    if (strlen($data) > $limit) {
        @unlink($dst);
        throw new RuntimeException('图片压缩后仍超过 ' . round($limit / 1024) . 'KB');
    }
    return 'upload/' . $newName;
}

// 站点根URL（用于生成绝对路径，避免相对地址错误）
// 关键：base 必须是【项目根目录】对应的 URL 路径，不能随当前脚本所在子目录变化
// 否则在 admin/ 下访问时 base 会变成 /admin，再拼 admin/xxx 就成了 /admin/admin/xxx
function site_url($path = '') {
    static $base = null;   // 静态缓存：单次请求内只计算一次
    if ($base === null) {
        // 用 config.php 所在目录（即项目根）与 DOCUMENT_ROOT 比对，推算项目根的 URL 路径
        $docRoot  = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
        $projRoot = str_replace('\\', '/', dirname(__FILE__));   // config.php 所在目录 = 项目根
        if ($docRoot !== '' && strpos($projRoot, $docRoot) === 0) {
            // 项目根在 DOCUMENT_ROOT 下：取相对部分作为 URL base
            $base = substr($projRoot, strlen($docRoot));
        } else {
            // 兜底：DOCUMENT_ROOT 不可用或路径不匹配时，使用 SCRIPT_NAME 反推项目根
            // 例如 SCRIPT_NAME=/subdir/admin/index.php → 项目根=/subdir
            $script = $_SERVER['SCRIPT_NAME'] ?? '/';
            $script = str_replace('\\', '/', $script);
            $segs = explode('/', trim($script, '/'));
            // 当前脚本路径至少包含文件名，向上查找直到找到项目根（含 config.php）
            $acc = '';
            $base = '';
            foreach ($segs as $i => $seg) {
                if ($i === count($segs) - 1) break;   // 最后一段是文件名，跳过
                $acc .= '/' . $seg;
                // 检测该层是否为项目根（包含 config.php）
                $checkPath = $docRoot . $acc . '/config.php';
                if (is_file($checkPath)) { $base = $acc; break; }
            }
        }
        $base = ($base === '/' || $base === '\\') ? '' : $base;
    }
    // 协议必须走 req_is_https()（同时认 $_SERVER['HTTPS'] 与 X-Forwarded-Proto）：
    // 只认前者的话，反向代理 / CDN 后的站点会把 https 判成 http，
    // 于是教练端二维码内容退化成 http://，学员扫码后摄像头又被浏览器禁掉。
    $scheme = req_is_https() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . $base . '/' . ltrim($path, '/');
}

// 静态资源地址 + 文件修改时间戳（?v=）
// 用途：改了 CSS/JS 后浏览器一定会重新拉取，不必让用户手动 Ctrl+F5 才看到新样式
// （曾出现「样式已修好、页面上还是旧的」，就是浏览器缓存了 common.css 造成的）。
// 文件不存在时退回 site_url，不影响页面正常输出。
function asset_url(string $path): string {
    $rel = ltrim(str_replace('\\', '/', $path), '/');
    $abs = __DIR__ . '/' . $rel;
    $v   = is_file($abs) ? (int)@filemtime($abs) : 0;
    return site_url($rel) . ($v > 0 ? '?v=' . $v : '');
}

// 图片地址归一化：用于站点 Logo 等「可能是完整URL、也可能是相对路径」的字段
// - 完整URL（http:// https:// // data:）原样返回
// - 相对路径（如 upload/xx.jpg）补全为站点绝对路径，避免在子目录页面下取不到图
function img_url($v) {
    $v = trim((string)$v);
    if ($v === '') return '';
    if (preg_match('#^(https?:)?//#i', $v) || strncasecmp($v, 'data:', 5) === 0) return $v;
    return site_url($v);
}

// ============ 网站基础信息配置读取（带静态缓存） ============
// 传键名返回单值，不传键名返回全部配置关联数组
// 调用方式：site_config('site_name') 或 site_config()['site_name']
function site_config(string $key = '') {
    static $cache = null;       // 静态缓存，单次请求只查一次库
    if ($cache === null) {
        $cache = [];
        try {
            $pdo = db();
            $rows = $pdo->query("SELECT skey, sval FROM web_setting")->fetchAll();
            foreach ($rows as $r) {
                $cache[$r['skey']] = $r['sval'];
            }
        } catch (Throwable $e) {
            // 表未初始化或不可用时返回空数组，避免首页崩溃
            $cache = [];
        }
    }
    if ($key === '') return $cache;
    return $cache[$key] ?? '';
}

// ============ 排课多教练/多学员辅助函数 ============
// 从排课行取教练/学员ID列表：优先取CSV列(coach_ids/student_ids)，为空(旧数据)回退单ID列
function sched_id_list(array $row, string $csvField, string $singleField): array {
    $csv = trim((string)($row[$csvField] ?? ''));
    if ($csv !== '') {
        $ids = array_values(array_filter(array_map('intval', explode(',', $csv)), function ($v) { return $v > 0; }));
        if ($ids) return $ids;
    }
    $one = (int)($row[$singleField] ?? 0);
    return $one > 0 ? [$one] : [];
}

// 按ID列表批量取名称（保持传入顺序），失败返回 ['—']
function sched_names(PDO $pdo, array $ids, string $table): array {
    if (!$ids) return ['—'];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, name FROM {$table} WHERE id IN ({$ph})");
    $st->execute($ids);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $map[(int)$r['id']] = $r['name']; }
    $out = [];
    foreach ($ids as $i) { $out[] = $map[$i] ?? '已删除'; }
    return $out ?: ['—'];
}

// 渲染"多名称"单元格：1人显示本人，多人显示"甲、乙、丙"
function sched_names_text(array $names): string {
    return xclean(implode('、', $names));
}

// 渲染"多名称"并把每个人链到对应档案/筛选页（仅后台使用）
// 学员 → 学员档案页；教练 → 该教练的排课列表。已删除的人只显示文字不带链接。
function sched_names_links(PDO $pdo, array $ids, string $table): string {
    if (!$ids) return '—';
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, name FROM {$table} WHERE id IN ({$ph})");
    $st->execute($ids);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $map[(int)$r['id']] = $r['name']; }

    $out = [];
    foreach ($ids as $i) {
        $i = (int)$i;
        if ($i <= 0 || !isset($map[$i])) { $out[] = xclean($map[$i] ?? '已删除'); continue; }
        $name = xclean($map[$i]);
        if ($table === 'student') {
            $url = site_url('admin/student.php?act=view&id=' . $i);
            $tip = '打开该学员档案（课表/课时/财务）';
        } elseif ($table === 'coach') {
            $url = site_url('admin/schedule.php?coach_id=' . $i);
            $tip = '查看该教练的排课记录';
        } else {
            $out[] = $name;
            continue;
        }
        $out[] = '<a href="' . $url . '" title="' . $tip . '">' . $name . '</a>';
    }
    return implode('、', $out);
}

// 取该排课中"已获准请假"的学员ID列表（学员级请假：这些人本次课不消耗课时）
function sched_leave_approved_ids(PDO $pdo, int $scheduleId): array {
    $st = $pdo->prepare("SELECT student_id FROM leave_apply WHERE schedule_id=? AND audit_status=1");
    $st->execute([$scheduleId]);
    return array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
}

// 取"当前学员"在指定排课列表中的请假状态：schedule_id => audit_status(0待审/1通过/2驳回)
function sched_leave_map(PDO $pdo, array $scheduleIds, int $studentId): array {
    if (!$scheduleIds) return [];
    $ph = implode(',', array_fill(0, count($scheduleIds), '?'));
    $st = $pdo->prepare("SELECT schedule_id, audit_status FROM leave_apply WHERE student_id=? AND schedule_id IN ({$ph}) ORDER BY id ASC");
    $st->execute(array_merge([$studentId], array_map('intval', $scheduleIds)));
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $map[(int)$r['schedule_id']] = (int)$r['audit_status']; }
    return $map;
}

// 审核状态 → [中文, 徽章样式类]，统一后台/教练端/学员端三处口径
function leave_audit_meta(int $status): array {
    $m = [0 => ['待审核', 'orange'], 1 => ['已通过', 'green'], 2 => ['已驳回', 'red']];
    return $m[$status] ?? ['未知', 'gray'];
}

// 批量取一组排课的全部请假记录：schedule_id => [ student_id => 记录 ]（同一学员取最新一条）
// 供教练端展示"本班哪些学员请假了、审核到哪一步"（学员级请假：多人班级中某人请假不影响其他学员）
function sched_leave_all(PDO $pdo, array $scheduleIds): array {
    if (!$scheduleIds) return [];
    $ph = implode(',', array_fill(0, count($scheduleIds), '?'));
    $st = $pdo->prepare("SELECT * FROM leave_apply WHERE schedule_id IN ({$ph}) ORDER BY id ASC");
    $st->execute(array_map('intval', $scheduleIds));
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(int)$r['schedule_id']][(int)$r['student_id']] = $r;   // 后写的覆盖先写的 → 留最新
    }
    return $map;
}

// 一组排课的请假申请条数（可按审核状态过滤），用于列表页角标/统计卡
function sched_leave_count(PDO $pdo, array $scheduleIds, ?int $auditStatus = null): int {
    if (!$scheduleIds) return 0;
    $ph = implode(',', array_fill(0, count($scheduleIds), '?'));
    $sql = "SELECT COUNT(*) FROM leave_apply WHERE schedule_id IN ({$ph})";
    $args = array_map('intval', $scheduleIds);
    if ($auditStatus !== null) { $sql .= " AND audit_status=?"; $args[] = $auditStatus; }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return (int)$st->fetchColumn();
}

// 渲染成对联系方式：有号码则输出可拨号链接（手机端点击直接呼叫）
function contact_link(string $phone): string {
    $phone = trim($phone);
    if ($phone === '') return '<span style="color:#999">未填写</span>';
    return '<a href="tel:' . xclean(rawurlencode($phone)) . '" title="点击拨号">' . xclean($phone) . '</a>';
}

// ---------------------------------------------------------------------------
// 差异实时推送：请求收尾时，把本次产生的数据变更自动推送到 Supabase。
//
// 2026-12-15 起**默认关闭**（SYNC_AUTOPUSH_REQ = false）：
//   本项目云端通道长期不可用（apis.gt.tc 前置 WAF 拦截、宿主缺 CA 根证书），
//   每次收尾都要白等一次网络超时，还不断往 sync_queue 里堆「注定失败」的项。
//   关掉后每个请求少一次外呼判断，页面更快；同步仍可由后台手动触发或 cron.php?job=sync 执行。
//
// 以后云端可用、想恢复「改完即同步」时，只需把下面这一行改成 true（或入口先 define）。
if (!defined('SYNC_AUTOPUSH_REQ')) define('SYNC_AUTOPUSH_REQ', false);
if (!defined('SYNC_AUTOPUSH_OFF') && SYNC_AUTOPUSH_REQ) {
    register_shutdown_function('sync_shutdown_hook');
}

// 连续失败超过这个次数的队列项，不再参与「请求收尾自动推送」。
// 原因：推送失败（如证书校验不过、云端不可达）时，重试毫无意义，
// 反而让每个页面请求都白等一次网络超时（实测 2~5 秒）；这些项留给
// 后台手动推送或 cron/sync_flush.php 处理。
const SYNC_AUTO_MAX_TRIES = 5;

function sync_shutdown_hook(): void {
    try {
        // 同步流程自身正在跑（sync_run 等）时不再叠加一次，避免无谓的重复推送
        if (defined('SYNC_IN_PROGRESS')) return;
        $pdo = $GLOBALS['__pdo'] ?? null;
        if (!$pdo instanceof PDO) return;                       // 本次请求压根没碰数据库
        // 只统计「还值得重试」的项：失败过多次的（多半是云端不可达/证书错）不再拖慢页面
        $n = (int)$pdo->query("SELECT COUNT(*) FROM sync_queue WHERE tries < " . (int)SYNC_AUTO_MAX_TRIES)->fetchColumn();
        if ($n <= 0) return;                                    // 无待推送项 —— 最常见的路径

        // 会话数据已写完就赶紧放开锁，否则同一用户的后续请求会被这轮推送堵住
        if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }
        // FPM 下先把响应发给客户端，再去做网络请求
        if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }

        require_once __DIR__ . '/lib/sync.php';
        sync_autopush();
    } catch (Throwable $e) {
        // 老库尚未自愈出 sync_queue 表等情况一律静默：收尾逻辑绝不能影响业务响应
    }
}

// ============ 维护模式全局守卫（必须放在文件末尾，所有入口都会经过）============
// CLI 脚本（cron / 命令行）不受维护模式影响，保证定时任务照常运行
if (PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/lib/maintenance.php';
    maintenance_guard();
    // 全站顶部维护倒计时横幅（仅定时计划启用时注入，HTML 响应才输出）
    maintenance_banner_register();
}
