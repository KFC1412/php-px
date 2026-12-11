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
if (!is_dir(__DIR__ . '/logs')) @mkdir(__DIR__ . '/logs', 0775, true);
ini_set('error_log', __DIR__ . '/logs/php_error.log');
error_reporting(E_ALL);

// 关闭页面缓存（防止后退看到已登出页面）
header('Cache-Control: no-store, no-cache, must-revalidate, post-check=0, pre-check=0');
header('Pragma: no-cache');
header('Expires: 0');

// session安全配置
ini_set('session.cookie_httponly', '1');     // cookie禁止JS读取
ini_set('session.cookie_samesite', 'Lax');   // 防御CSRF
ini_set('session.use_strict_mode', '1');      // 严格模式防会话固定
ini_set('session.gc_maxlifetime', 14400);     // 会话超时4小时自动登出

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
define('DB_FILE', __DIR__ . '/db/badminton.db');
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
        // 注意：sync_suppress（同步抑制标记）是**主库常驻表**，不能建在 TEMP——
        // SQLite 禁止触发器引用 temp 库的对象，建在 TEMP 会让 48 个变更捕获触发器全部报错。
        // 它由 schema_core_ddl() 建出，并已纳入下面的 need 自检清单。
        // 自检：关键表 + 必需增量列是否齐全；不满足则跑 ensure_schema 修复
        // 注意1：避免循环 require，使用独立的 ensure_schema 函数
        // 注意2：PRAGMA table_info 的列顺序是 (cid, name, type, notnull, dflt_value, pk)，
        //        取列名必须用 array_column(..., 'name')。
        //        这里曾经写成 fetchAll(PDO::FETCH_COLUMN)，拿到的是 cid(0,1,2…)，
        //        于是 in_array('student_ids', $cols) 永远为假 —— 既让「缺列检测」形同虚设，
        //        又导致每次请求都白跑一遍 ensure_schema（整份 init.sql 反复 exec）。
        $need = [
            // coach 的三列都是「后来才有」的：password/updated_at 让教练能登录（老库没有），
            // hour_rate 是课酬结算用的课时费单价。老库缺任意一列都算「需要自修复」。
            // student/coach 的 gender/birthday/level（教练另有 job_type）同样是后加的档案字段。
            'users' => [], 'student' => ['gender', 'birthday', 'level', 'guardian_name', 'guardian_relation', 'guardian_phone', 'email'],
            'coach' => ['password', 'updated_at', 'hour_rate', 'gender', 'birthday', 'level', 'job_type', 'email'],
            'court' => [], 'course' => [],
            'schedule' => ['student_ids', 'coach_ids', 'template_id', 'sign_mode', 'direct_sign'],
            // finance 的两列是「合同↔缴费」联动新增的：contract_id 归属合同、lessons 记本次课时数。
            // 不列入自检，老库会一直缺列，缴费写入直接报 "no such column"。
            'lesson_log' => [], 'finance' => ['contract_id', 'lessons'],
            'leave_apply' => ['audit_status', 'audit_by', 'audit_time'], 'notice_user' => [], 'operation_log' => [],
            'web_content' => ['image', 'link_url'], 'web_file' => ['sort'],
            'trial_book' => [], 'web_setting' => [], 'message' => [],
            'coach_settle' => [], 'schedule_template' => [], 'attendance' => [], 'att_code_try' => [],
            // Supabase 同步辅助表（lib/sync.php）：老库缺这几张会让后台同步页打不开，纳入自愈。
            // ⚠️ sync_suppress 尤其不能缺：48 个变更捕获触发器的 WHEN 子句都引用它，
            //    一旦缺失，任何一次业务写入都会因触发器求值失败而报错回滚。
            'sync_meta' => [], 'sync_log' => [], 'sync_conflict' => [], 'sync_queue' => [],
            'sync_suppress' => [],
            // 合同签约（2026-12-10 新增）：合同模板 + 合同记录。
            // 两表都不进 lib/sync.php 的逐行同步清单（含签名与个人信息，只留本地）。
            'contract_template' => [],
            // 2026-12-11：未成年人合同新增「是否需监护人代签 + 监护人姓名/关系/电话」四列，
            // 老库缺列时靠这里的列自检触发 ensure_schema 补列（CREATE TABLE IF NOT EXISTS 不会补列）。
            'contract' => ['is_minor', 'guardian_name', 'guardian_relation', 'guardian_phone',
                          'content_hash', 'sign_ua', 'sign_snapshot'],
            // 登录防护（账号维度失败计数，落库防止清 Cookie 绕过）
            'login_guard' => [],
        ];
        $tbls = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $needFix = (bool)array_diff(array_keys($need), $tbls);
        if (!$needFix) {
            foreach ($need as $t => $cols) {
                if (!$cols) continue;
                $have = array_column($pdo->query("PRAGMA table_info(\"{$t}\")")->fetchAll(), 'name');
                if (array_diff($cols, $have)) { $needFix = true; break; }
            }
        }
        // 依赖「后加列」的索引也要自检：老库缺列时 init.sql 里那句 CREATE INDEX 会失败，
        // 只能由 ensure_schema 在补列后补建，因此这里把索引存在性一并纳入判定。
        // idx_settle_uniq / idx_att_uniq 是「同一教练同月只能有一张结算单」「同一节课同一学员
        // 只能有一条考勤」的唯一约束，缺了会出现重复数据，属于必须自愈的对象。
        if (!$needFix) {
            $idxs = $pdo->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff(['idx_schedule_tpl', 'idx_settle_uniq', 'idx_att_uniq'], $idxs)) $needFix = true;
        }
        // 触发器自检：student.remain_lesson 完全依赖这 4 个触发器回算，
        // 少任何一个都会让课时静默算错（页面上看不出任何报错），必须纳入自愈范围。
        // 另外还要确认「实时差异推送」的变更捕获触发器在（16 张表 × 增/改/删 = 48 个）：
        // 缺了会让本地改动静默同步不上云端，同样看不出异常。抽首尾两个表名 + 总数下限来判。
        if (!$needFix) {
            $trs = $pdo->query("SELECT name FROM sqlite_master WHERE type='trigger'")->fetchAll(PDO::FETCH_COLUMN);
            $needTr = ['tr_lesson_log_insert', 'tr_lesson_log_delete', 'tr_lesson_log_update', 'tr_student_update',
                       'tr_syncq_student_ins', 'tr_syncq_student_upd', 'tr_syncq_student_del',
                       'tr_syncq_message_ins', 'tr_syncq_message_del'];
            if (array_diff($needTr, $trs) || count($trs) < 52) $needFix = true;
        }
        if ($needFix) {
            // 关键表缺失，调用建表修复函数（不再 require init.php，避免循环依赖）
            ensure_schema($pdo);
        }
    }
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

/**
 * 把整份建表脚本切成「可单独执行」的语句数组。
 *
 * 为什么需要它：SQLite 的 PDO::exec() 执行多语句时，只要有一条报错就 **静默中断**，
 * 后面的语句一条都不执行（实测：`CREATE TABLE a; CREATE INDEX bad ON a(zzz); CREATE TABLE c;`
 * 跑完只有 a 建出来，c 被整条跳过）。老库上很容易踩到 —— 例如缺某一列让某条 CREATE INDEX
 * 报错，于是「后面所有建表与触发器统统建不出来」，而外层 try/catch 又把原因吞掉，
 * 最终表现为某些页面莫名打不开/一片空白，排查极难。逐条执行 + 单条容错可彻底消除这种连带故障。
 *
 * ⚠️ CREATE TRIGGER ... BEGIN ... END; 的函数体内部含分号，必须整段取出，不能按分号硬切。
 */
function schema_split_sql(string $sql): array {
    if (trim($sql) === '') return [];
    $out = []; $buf = ''; $inTrigger = false;
    // ⚠️ 不能用 \R：非 UTF-8 模式下它会把汉字「内」(E5 86 85) 的 0x85 当换行，从中间切断文本
    foreach (preg_split('/\r\n|\r|\n/', $sql) as $line) {
        $t = trim($line);
        if (!$inTrigger && ($t === '' || strpos($t, '--') === 0)) continue;   // 丢弃空行与注释
        $buf .= $line . "\n";
        if (!$inTrigger && preg_match('/^\s*CREATE\s+TRIGGER\b/i', $buf)) { $inTrigger = true; }
        if ($inTrigger) {
            // 触发器体到独占一行的 END; 结束
            if (preg_match('/^\s*END\s*;\s*$/i', $line)) { $out[] = trim($buf); $buf = ''; $inTrigger = false; }
            continue;
        }
        if (preg_match('/;\s*$/', $line)) { $out[] = trim($buf); $buf = ''; }
    }
    if (trim($buf) !== '') $out[] = trim($buf);
    return $out;
}


/**
 * 「实时差异推送」的变更队列表 + 变更捕获触发器（每表 INSERT / UPDATE / DELETE 各一个）。
 *
 * 【为什么需要】
 *   全量/定时同步天生有延迟。要做到「本地一改，云端立刻可见」，就必须在写入发生的那一刻
 *   把「哪张表、哪一行、发生了什么」记下来。触发器是唯一「零业务侵入」的捕获方式：
 *   不改任何业务代码，只要往表里写一行，SQLite 就自动入队，再由
 *   lib/sync.php::sync_flush_queue() 按表批量推送到 Supabase。
 *
 * 【为什么用 TEMP 表做抑制开关】
 *   同步把云端的行写回本地时，同样会触发这些触发器。若不抑制，就会「把刚从云端拉下来的
 *   数据立刻又推回云端」，甚至来回覆盖。TEMP 表是「连接级」的（每个 PHP 连接各一份），
 *   于是 A 请求在做同步时，B 请求的正常业务写入不会被误抑制 —— 这是常驻表做不到的。
 *   ⚠️ sync_suppress 必须由 db() 在建立连接时就创建（见 db() 内的 CREATE TEMP TABLE）。
 *      实测：TEMP 表不存在时触发器会直接抛 `no such table: main.sync_suppress`，
 *      连带整个写操作失败回滚 —— 所以那句看似不起眼的建表语句是「不可省略」的。
 *
 * 【同一行改多次为什么只留一条】
 *   sync_queue 上有 UNIQUE(tbl, rid)，触发器用 UPSERT 覆盖：一秒钟改十次也只留一条，
 *   推送时按 id 读本地最新值，天然去重、天然合并。
 *
 * 【删除为什么记 op='del'】
 *   云端行不能物理删（否则无法区分「真的删了」和「还没推上去」），
 *   所以推送时只把云端对应行置 _deleted=true 墓碑，桌面端按 _deleted=false 过滤即可。
 */
function sync_queue_table_list(): array
{
    // ⚠️ 必须与 lib/sync.php::sync_table_modes() 里 'row' 模式的表保持一致。
    //    只捕获「逐行同步」的表：count 模式的日志/流水表（lesson_log / finance /
    //    operation_log / att_code_try）只做总量校验、不做行搬运，入队没有意义。
    //    注意 lesson_log 虽不在列表里，但它回算 student.remain_lesson 时会触发
    //    student 上的触发器（实测：SQLite 默认 recursive_triggers=0 只禁止触发器自我递归，
    //    跨表级联是正常激活的），所以「上课扣课时」也会实时同步到云端。
    return [
        'student', 'coach', 'court', 'course', 'schedule', 'leave_apply',
        'notice_user', 'trial_book', 'web_content', 'web_file', 'web_setting',
        'coach_settle', 'schedule_template', 'attendance', 'users', 'message',
    ];
}

function sync_queue_ddl(): array
{
    $out = [
        // ---- 变更队列 ----
        "CREATE TABLE IF NOT EXISTS sync_queue (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            tbl        TEXT    NOT NULL,
            rid        INTEGER NOT NULL,
            op         TEXT    NOT NULL DEFAULT 'set',
            created_at TEXT    NOT NULL DEFAULT '',
            tries      INTEGER NOT NULL DEFAULT 0,
            last_err   TEXT    NOT NULL DEFAULT '',
            UNIQUE (tbl, rid)
        )",
        "CREATE INDEX IF NOT EXISTS idx_sync_queue_tbl ON sync_queue(tbl)",
        // ---- 同步抑制标记（常驻表，**不是** TEMP 表）----
        // ⚠️ 为什么不能用 TEMP 表：实测 SQLite 明确禁止触发器引用 temp 库的对象
        //    （报错 "trigger xxx cannot reference objects in database temp"），
        //    而 TEMP 表的元数据 sqlite_temp_master 也在 temp 库、同样引用不到。
        //    所以这张表只能落在主库，并纳入 schema 自愈（缺了会让每次写操作都报错回滚）。
        // ⚠️ 那跨连接会不会互相误抑制？不会。同步回写时开着事务、持有写锁，
        //    别的请求的写会阻塞等待；等它拿到锁时，本表已随事务提交而清空。
        //    这正是「SQLite 单写者」带来的天然隔离。
        "CREATE TABLE IF NOT EXISTS sync_suppress (
            tbl  TEXT PRIMARY KEY,
            ts   TEXT NOT NULL DEFAULT ''
        )",
    ];

    // 三个触发器共用同一段 WHEN 抑制条件与 UPSERT 语义，故程序化生成而非手抄 48 遍。
    foreach (sync_queue_table_list() as $t) {
        $out[] = "CREATE TRIGGER IF NOT EXISTS tr_syncq_{$t}_ins
AFTER INSERT ON {$t}
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = '{$t}')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('{$t}', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;";
        $out[] = "CREATE TRIGGER IF NOT EXISTS tr_syncq_{$t}_upd
AFTER UPDATE ON {$t}
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = '{$t}')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('{$t}', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;";
        $out[] = "CREATE TRIGGER IF NOT EXISTS tr_syncq_{$t}_del
AFTER DELETE ON {$t}
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = '{$t}')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('{$t}', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;";
    }
    return $out;
}


/**
 * 完整 schema 的「可执行真源」（PHP 版）。
 *
 * ⚠️ 铁律：**每次改动数据库结构（db/init.sql），必须同步这里的自修复副本。**
 *    原因：部署到虚拟主机时，「代码全换新了、db/init.sql 还是旧版本（或 db/ 整个没上传）」是极常见的情况，
 *    此时只有 PHP 里的这份副本能把表建起来；全靠 init.sql 的话，用到新表的页面直接白屏。
 *    `.workbuddy/tests/schema_selfheal_e2e.py` 会做「空库自愈 vs 空库跑 init.sql」的结构一致性比对，
 *    两边不一致（漏表/漏列/漏索引/漏触发器）会直接测试失败，所以忘了同步会立刻被发现。
 *
 * db/init.sql 仍是「给人看的版本」（含逐列中文备注，后台「数据库管理」靠它展示字段说明），
 * 这里刻意不带备注，保持紧凑。
 *
 * 关键表 / 索引 / 触发器：
 *   表 20 张（users…attendance，另含 2026-12-10 新增的 contract_template / contract）｜
 *   索引 31 个（含唯一约束 idx_settle_uniq、idx_att_uniq、contract.no / contract.token）｜触发器 4 个（remain_lesson 回算）
 *   ＋ 实时同步的 sync_queue 表与 48 个变更捕获触发器（由 sync_queue_ddl() 生成）
 */
function schema_core_ddl(): array {
    return array_merge([
        "CREATE TABLE IF NOT EXISTS users (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            username    TEXT    NOT NULL UNIQUE,
            password    TEXT    NOT NULL,
            realname    TEXT    NOT NULL DEFAULT '',
            status      INTEGER NOT NULL DEFAULT 1,
            created_at  TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS student (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            name          TEXT    NOT NULL,
            phone         TEXT    NOT NULL UNIQUE,
            email         TEXT    NOT NULL DEFAULT '',
            password      TEXT    NOT NULL,
            remain_lesson INTEGER NOT NULL DEFAULT 0,
            status        INTEGER NOT NULL DEFAULT 1,
            gender        INTEGER NOT NULL DEFAULT 0,
            birthday      TEXT    NOT NULL DEFAULT '',
            level         TEXT    NOT NULL DEFAULT '',
            guardian_name     TEXT NOT NULL DEFAULT '',
            guardian_relation TEXT NOT NULL DEFAULT '',
            guardian_phone    TEXT NOT NULL DEFAULT '',
            created_at    TEXT    NOT NULL,
            updated_at    TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS coach (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        TEXT    NOT NULL,
            avatar      TEXT    NOT NULL DEFAULT '',
            intro       TEXT    NOT NULL DEFAULT '',
            skill       TEXT    NOT NULL DEFAULT '',
            phone       TEXT    NOT NULL DEFAULT '',
            email       TEXT    NOT NULL DEFAULT '',
            password    TEXT    NOT NULL DEFAULT '',
            hour_rate   REAL    NOT NULL DEFAULT 0,
            status       INTEGER NOT NULL DEFAULT 1,
            gender      INTEGER NOT NULL DEFAULT 0,
            birthday    TEXT    NOT NULL DEFAULT '',
            level       TEXT    NOT NULL DEFAULT '',
            job_type    INTEGER NOT NULL DEFAULT 0,
            created_at  TEXT    NOT NULL,
            updated_at  TEXT    NOT NULL DEFAULT ''
        )",
        "CREATE TABLE IF NOT EXISTS court (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            name           TEXT    NOT NULL,
            type           TEXT    NOT NULL DEFAULT '室内',
            status         INTEGER NOT NULL DEFAULT 1,
            maintain_start TEXT    NOT NULL DEFAULT '',
            maintain_end   TEXT    NOT NULL DEFAULT '',
            created_at     TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS course (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT    NOT NULL,
            type       TEXT    NOT NULL,
            price      REAL    NOT NULL DEFAULT 0,
            `desc`     TEXT    NOT NULL DEFAULT '',
            created_at TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS schedule (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id  INTEGER NOT NULL,
            coach_id    INTEGER NOT NULL,
            student_ids TEXT    NOT NULL DEFAULT '',
            coach_ids   TEXT    NOT NULL DEFAULT '',
            template_id INTEGER NOT NULL DEFAULT 0,
            court_id    INTEGER NOT NULL,
            course_id   INTEGER NOT NULL,
            start_time  TEXT    NOT NULL,
            end_time    TEXT    NOT NULL,
            status      INTEGER NOT NULL DEFAULT 0,
            sign_mode   INTEGER NOT NULL DEFAULT 0,
            direct_sign INTEGER NOT NULL DEFAULT 0,
            remark      TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL,
            updated_at  TEXT    NOT NULL,
            FOREIGN KEY (student_id) REFERENCES student(id),
            FOREIGN KEY (coach_id)   REFERENCES coach(id),
            FOREIGN KEY (court_id)   REFERENCES court(id),
            FOREIGN KEY (course_id)  REFERENCES course(id)
        )",
        "CREATE TABLE IF NOT EXISTS lesson_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id  INTEGER NOT NULL,
            schedule_id INTEGER,
            change_num  INTEGER NOT NULL,
            type        TEXT    NOT NULL,
            remark      TEXT    NOT NULL DEFAULT '',
            created_by  TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (student_id)  REFERENCES student(id),
            FOREIGN KEY (schedule_id) REFERENCES schedule(id)
        )",
        "CREATE TABLE IF NOT EXISTS finance (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id  INTEGER NOT NULL,
            amount      REAL    NOT NULL,
            type        TEXT    NOT NULL,
            pay_type    TEXT    NOT NULL DEFAULT '现金',
            remark      TEXT    NOT NULL DEFAULT '',
            created_by  TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (student_id) REFERENCES student(id)
        )",
        "CREATE TABLE IF NOT EXISTS leave_apply (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            schedule_id INTEGER NOT NULL,
            student_id  INTEGER NOT NULL,
            reason      TEXT    NOT NULL,
            audit_status INTEGER NOT NULL DEFAULT 0,
            audit_by    TEXT    NOT NULL DEFAULT '',
            audit_time  TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (schedule_id) REFERENCES schedule(id),
            FOREIGN KEY (student_id) REFERENCES student(id)
        )",
        "CREATE TABLE IF NOT EXISTS notice_user (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id  INTEGER NOT NULL,
            title       TEXT    NOT NULL,
            content     TEXT    NOT NULL,
            is_read     INTEGER NOT NULL DEFAULT 0,
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (student_id) REFERENCES student(id)
        )",
        "CREATE TABLE IF NOT EXISTS operation_log (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            admin_id     INTEGER,
            operate_type TEXT    NOT NULL,
            content      TEXT    NOT NULL,
            created_at   TEXT    NOT NULL,
            FOREIGN KEY (admin_id) REFERENCES users(id)
        )",
        "CREATE TABLE IF NOT EXISTS web_content (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            type       TEXT    NOT NULL,
            title      TEXT    NOT NULL DEFAULT '',
            content    TEXT    NOT NULL DEFAULT '',
            image      TEXT    NOT NULL DEFAULT '',   -- banner 主图（upload/xxx.jpg）；点击轮播弹窗展示
            link_url   TEXT    NOT NULL DEFAULT '',   -- banner 附属链接（弹窗内「查看详情」用；点击轮播本身只弹窗不跳转）
            sort       INTEGER NOT NULL DEFAULT 0,
            is_top     INTEGER NOT NULL DEFAULT 0,
            visible    TEXT    NOT NULL DEFAULT 'all',
            expire_at  TEXT    NOT NULL DEFAULT '',
            status     INTEGER NOT NULL DEFAULT 1,
            created_at TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS web_file (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            content_id INTEGER NOT NULL,               -- 所属 web_content.id（删除内容时一并清理）
            name       TEXT    NOT NULL DEFAULT '',    -- 原始文件名（下载时还原）
            path       TEXT    NOT NULL DEFAULT '',    -- 存储相对路径 upload/files/xxx.ext（直链被 upload/.htaccess 拒绝，只走 web_file.php）
            size       INTEGER NOT NULL DEFAULT 0,     -- 字节数
            sort       INTEGER NOT NULL DEFAULT 0,     -- 展示排序（越小越靠前；相同时按 id）
            created_at TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS message (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT    NOT NULL,
            phone      TEXT    NOT NULL,
            content    TEXT    NOT NULL,
            reply      TEXT    NOT NULL DEFAULT '',
            is_read    INTEGER NOT NULL DEFAULT 0,
            created_at TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS trial_book (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT    NOT NULL,
            phone      TEXT    NOT NULL,
            course_id  INTEGER,
            book_time  TEXT    NOT NULL,
            remark     TEXT    NOT NULL DEFAULT '',
            status     INTEGER NOT NULL DEFAULT 0,
            created_at TEXT    NOT NULL,
            FOREIGN KEY (course_id) REFERENCES course(id)
        )",
        "CREATE TABLE IF NOT EXISTS web_setting (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            skey        TEXT    NOT NULL UNIQUE,
            sval        TEXT    NOT NULL DEFAULT '',
            remark      TEXT    NOT NULL DEFAULT '',
            updated_at  TEXT    NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS coach_settle (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            coach_id    INTEGER NOT NULL,
            month       TEXT    NOT NULL,
            lesson_cnt  INTEGER NOT NULL DEFAULT 0,
            hour_rate   REAL    NOT NULL DEFAULT 0,
            amount      REAL    NOT NULL DEFAULT 0,
            status      INTEGER NOT NULL DEFAULT 0,
            pay_note    TEXT    NOT NULL DEFAULT '',
            settle_by   TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL,
            updated_at  TEXT    NOT NULL,
            FOREIGN KEY (coach_id) REFERENCES coach(id)
        )",
        "CREATE TABLE IF NOT EXISTS schedule_template (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        TEXT    NOT NULL,
            weekdays    TEXT    NOT NULL DEFAULT '',
            start_hm    TEXT    NOT NULL,
            end_hm      TEXT    NOT NULL,
            coach_id    INTEGER NOT NULL,
            coach_ids   TEXT    NOT NULL DEFAULT '',
            student_id  INTEGER NOT NULL,
            student_ids TEXT    NOT NULL DEFAULT '',
            court_id    INTEGER NOT NULL,
            course_id   INTEGER NOT NULL,
            remark      TEXT    NOT NULL DEFAULT '',
            status      INTEGER NOT NULL DEFAULT 1,
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (coach_id)   REFERENCES coach(id),
            FOREIGN KEY (student_id) REFERENCES student(id),
            FOREIGN KEY (court_id)   REFERENCES court(id),
            FOREIGN KEY (course_id)  REFERENCES course(id)
        )",
        "CREATE TABLE IF NOT EXISTS attendance (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            schedule_id INTEGER NOT NULL,
            student_id  INTEGER NOT NULL,
            status      INTEGER NOT NULL DEFAULT 1,
            sign_at     TEXT    NOT NULL DEFAULT '',
            sign_by     TEXT    NOT NULL DEFAULT '',
            remark      TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (schedule_id) REFERENCES schedule(id),
            FOREIGN KEY (student_id)  REFERENCES student(id)
        )",
        "CREATE TABLE IF NOT EXISTS att_code_try (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            schedule_id INTEGER NOT NULL,
            student_id  INTEGER NOT NULL,
            fail_count  INTEGER NOT NULL DEFAULT 0,
            first_at    TEXT    NOT NULL,
            last_at     TEXT    NOT NULL,
            UNIQUE (schedule_id, student_id)
        )",
        // ====================================================================
        // Supabase 远程同步（lib/sync.php）用的 3 张辅助表。
        //
        // ⚠️ 这三张表是「同步状态」而不是业务数据，所以刻意保持独立：
        //    现有 20 张业务表一列都不加，双向同步靠「行哈希 + 集合差」实现，
        //    这样线上库升级时零风险（不改既有表结构，就不存在迁移失败）。
        //    对应云端结构见 db/supabase_schema.sql。
        // ====================================================================
        "CREATE TABLE IF NOT EXISTS sync_meta (
            tbl          TEXT PRIMARY KEY,
            sync_mode    TEXT    NOT NULL DEFAULT 'row',
            last_push_at TEXT    NOT NULL DEFAULT '',
            last_pull_at TEXT    NOT NULL DEFAULT '',
            pushed_rows  INTEGER NOT NULL DEFAULT 0,
            pulled_rows  INTEGER NOT NULL DEFAULT 0,
            cloud_cnt    INTEGER NOT NULL DEFAULT 0,
            local_cnt    INTEGER NOT NULL DEFAULT 0,
            checksum     TEXT    NOT NULL DEFAULT '',
            updated_at   TEXT    NOT NULL DEFAULT ''
        )",
        "CREATE TABLE IF NOT EXISTS sync_log (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            direction  TEXT    NOT NULL,
            started_at TEXT    NOT NULL,
            ended_at   TEXT    NOT NULL DEFAULT '',
            ok         INTEGER NOT NULL DEFAULT 0,
            pushed     INTEGER NOT NULL DEFAULT 0,
            pulled     INTEGER NOT NULL DEFAULT 0,
            conflicts  INTEGER NOT NULL DEFAULT 0,
            detail     TEXT    NOT NULL DEFAULT ''
        )",
        "CREATE TABLE IF NOT EXISTS sync_conflict (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            tbl        TEXT    NOT NULL,
            rid        INTEGER NOT NULL,
            uid        TEXT    NOT NULL DEFAULT '',
            local_json TEXT    NOT NULL DEFAULT '',
            cloud_json TEXT    NOT NULL DEFAULT '',
            local_time TEXT    NOT NULL DEFAULT '',
            cloud_time TEXT    NOT NULL DEFAULT '',
            resolution TEXT    NOT NULL DEFAULT 'pending',
            created_at TEXT    NOT NULL,
            UNIQUE (tbl, rid)
        )",
        "CREATE INDEX IF NOT EXISTS idx_sync_log_time ON sync_log(started_at)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_student ON schedule(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_coach ON schedule(coach_id)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_court ON schedule(court_id)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_course ON schedule(course_id)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_start ON schedule(start_time)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_status ON schedule(status)",
        "CREATE INDEX IF NOT EXISTS idx_log_student ON lesson_log(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_log_schedule ON lesson_log(schedule_id)",
        "CREATE INDEX IF NOT EXISTS idx_finance_student ON finance(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_finance_type ON finance(type)",
        "CREATE INDEX IF NOT EXISTS idx_leave_schedule ON leave_apply(schedule_id)",
        "CREATE INDEX IF NOT EXISTS idx_leave_student ON leave_apply(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_leave_audit ON leave_apply(audit_status)",
        "CREATE INDEX IF NOT EXISTS idx_notice_student ON notice_user(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_notice_read ON notice_user(is_read)",
        "CREATE INDEX IF NOT EXISTS idx_oplog_admin ON operation_log(admin_id)",
        "CREATE INDEX IF NOT EXISTS idx_oplog_type ON operation_log(operate_type)",
        "CREATE INDEX IF NOT EXISTS idx_web_type ON web_content(type)",
        "CREATE INDEX IF NOT EXISTS idx_web_status ON web_content(status)",
        "CREATE INDEX IF NOT EXISTS idx_msg_read ON message(is_read)",
        "CREATE INDEX IF NOT EXISTS idx_trial_status ON trial_book(status)",
        "CREATE INDEX IF NOT EXISTS idx_settle_coach ON coach_settle(coach_id)",
        "CREATE INDEX IF NOT EXISTS idx_settle_month ON coach_settle(month)",
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_settle_uniq ON coach_settle(coach_id, month)",
        "CREATE INDEX IF NOT EXISTS idx_tpl_status ON schedule_template(status)",
        "CREATE INDEX IF NOT EXISTS idx_att_schedule ON attendance(schedule_id)",
        "CREATE INDEX IF NOT EXISTS idx_att_student ON attendance(student_id)",
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_att_uniq ON attendance(schedule_id, student_id)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_tpl ON schedule(template_id)",
        "CREATE TRIGGER IF NOT EXISTS tr_lesson_log_insert
AFTER INSERT ON lesson_log
BEGIN
    UPDATE student
       SET remain_lesson = (SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id = NEW.student_id),
           updated_at    = datetime('now', '+8 hours')
     WHERE id = NEW.student_id;
END;",
        "CREATE TRIGGER IF NOT EXISTS tr_lesson_log_delete
AFTER DELETE ON lesson_log
BEGIN
    UPDATE student
       SET remain_lesson = (SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id = OLD.student_id),
           updated_at    = datetime('now', '+8 hours')
     WHERE id = OLD.student_id;
END;",
        "CREATE TRIGGER IF NOT EXISTS tr_lesson_log_update
AFTER UPDATE OF change_num, student_id ON lesson_log
BEGIN
    -- 处理原学员（变更学员ID时回算原学员余额）
    UPDATE student
       SET remain_lesson = (SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id = OLD.student_id),
           updated_at    = datetime('now', '+8 hours')
     WHERE id = OLD.student_id;
    -- 处理新学员
    UPDATE student
       SET remain_lesson = (SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id = NEW.student_id),
           updated_at    = datetime('now', '+8 hours')
     WHERE id = NEW.student_id;
END;",
        "CREATE TRIGGER IF NOT EXISTS tr_student_update
AFTER UPDATE OF name, phone, password, status ON student
BEGIN
    UPDATE student SET updated_at = datetime('now', '+8 hours') WHERE id = OLD.id;
END;",
        // ---- 合同签约（2026-12-10 新增）----
        // 与 db/init.sql 第 21、22 节严格一一对应：漏一句就会让新部署的库缺表/缺索引。
        "CREATE TABLE IF NOT EXISTS contract_template (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT    NOT NULL,
            version    TEXT    NOT NULL DEFAULT 'v1',
            content    TEXT    NOT NULL,
            status     INTEGER NOT NULL DEFAULT 1,
            created_at TEXT    NOT NULL,
            updated_at TEXT    NOT NULL DEFAULT ''
        )",
        "CREATE TABLE IF NOT EXISTS contract (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            no            TEXT    NOT NULL UNIQUE,
            student_id    INTEGER NOT NULL,
            template_id   INTEGER NOT NULL DEFAULT 0,
            title         TEXT    NOT NULL,
            content       TEXT    NOT NULL,
            amount        REAL    NOT NULL DEFAULT 0,
            total_lesson  INTEGER NOT NULL DEFAULT 0,
            unit_price    REAL    NOT NULL DEFAULT 0,
            status        INTEGER NOT NULL DEFAULT 0,
            is_minor      INTEGER NOT NULL DEFAULT 0,
            guardian_name     TEXT NOT NULL DEFAULT '',
            guardian_relation TEXT NOT NULL DEFAULT '',
            guardian_phone    TEXT NOT NULL DEFAULT '',
            token         TEXT    NOT NULL UNIQUE,
            expire_at     TEXT    NOT NULL DEFAULT '',
            sign_name     TEXT    NOT NULL DEFAULT '',
            sign_image    TEXT    NOT NULL DEFAULT '',
            sign_ip       TEXT    NOT NULL DEFAULT '',
            sign_time     TEXT    NOT NULL DEFAULT '',
            -- 签署存证加强：正文冻结哈希（sha256）、签署设备 UA、签署后生成的快照文件
            content_hash  TEXT    NOT NULL DEFAULT '',
            sign_ua       TEXT    NOT NULL DEFAULT '',
            sign_snapshot TEXT    NOT NULL DEFAULT '',
            confirm_by    TEXT    NOT NULL DEFAULT '',
            confirm_time  TEXT    NOT NULL DEFAULT '',
            void_reason   TEXT    NOT NULL DEFAULT '',
            remark        TEXT    NOT NULL DEFAULT '',
            created_by    TEXT    NOT NULL DEFAULT '',
            created_at    TEXT    NOT NULL,
            updated_at    TEXT    NOT NULL,
            FOREIGN KEY (student_id) REFERENCES student(id)
        )",
        "CREATE INDEX IF NOT EXISTS idx_contract_student ON contract(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_contract_status  ON contract(status)",
        // 合同 ↔ 缴费：finance.contract_id 让合同能算出「已收 / 待收」，退费也挂在原合同上
        "CREATE INDEX IF NOT EXISTS idx_contract_stu_status ON contract(student_id, status)",
        "CREATE INDEX IF NOT EXISTS idx_finance_contract ON finance(contract_id)",
        "CREATE INDEX IF NOT EXISTS idx_notice_stu_read ON notice_user(student_id, is_read)",
        "CREATE INDEX IF NOT EXISTS idx_log_created ON lesson_log(created_at)",
        "CREATE INDEX IF NOT EXISTS idx_finance_created ON finance(created_at)",
        "CREATE TABLE IF NOT EXISTS login_guard (
            scope      TEXT    NOT NULL,
            account    TEXT    NOT NULL,
            fail_count INTEGER NOT NULL DEFAULT 0,
            first_at   INTEGER NOT NULL DEFAULT 0,
            lock_until INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (scope, account)
        )",
    ], sync_queue_ddl());
}

// 数据库自修复函数：建表 + 补列 + 补索引 + 补触发器，并插入默认管理员与配置
// 幂等设计，重复执行不会重复插入；不能调用 db()，避免循环依赖
function ensure_schema(PDO $pdo): void {
    // ---------- 1) 执行 db/init.sql：逐条执行，单条失败不影响后续 ----------
    // （原因见 schema_split_sql() 的注释：多语句 exec 一条报错就静默中断后面的全部语句）
    $sqlFile = __DIR__ . '/db/init.sql';
    $raw = is_file($sqlFile) ? (string)file_get_contents($sqlFile) : '';
    foreach (schema_split_sql($raw) as $stmt) {
        try { $pdo->exec($stmt); } catch (PDOException $e) { /* 已存在 / 依赖未就绪，忽略 */ }
    }

    // ---------- 2) 增量迁移：老库补齐后来新增的列 ----------
    // 每列单独 try：某一列补不上（例如表根本不存在）不能连累其它列。
    $addCol = function (string $table, array $want) use ($pdo) {
        try { $have = array_column($pdo->query("PRAGMA table_info(\"{$table}\")")->fetchAll(), 'name'); }
        catch (PDOException $e) { return; }
        if (!$have) return;                       // 表还不存在，交给第 3 步的建表语句
        foreach ($want as $col => $ddl) {
            if (!in_array($col, $have, true)) {
                try { $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$ddl}"); } catch (PDOException $e) { }
            }
        }
    };
    $addCol('schedule', [
        'coach_ids'   => "TEXT NOT NULL DEFAULT ''",
        'student_ids' => "TEXT NOT NULL DEFAULT ''",
        // 来源模板ID：批量排课模板生成的行记下模板ID，用于「模板+日期」幂等跳过
        'template_id' => "INTEGER NOT NULL DEFAULT 0",
        // 签到方式：0二维码 1签到码 2两者均可（教练在点名台设定；老库默认二维码＝原行为）
        'sign_mode'   => "INTEGER NOT NULL DEFAULT 0",
        // 允许学员「一键签到」：0不允许 1允许（教练在点名台按每节课设定）
        // ⚠️ 默认必须是 0：这个开关一旦默认开着，学员在学员端点一下就签到，
        //    教练出示的二维码与签到码就完全失去意义（教练也就无从确认学员是否到场）。
        'direct_sign' => "INTEGER NOT NULL DEFAULT 0",
    ]);
    // 教练表：password/updated_at 是「教练可登录」时新增的（老库完全没有这两列），
    // hour_rate 是课酬结算用的课时费单价快照来源。
    // ⚠️ 原先这两列只在 db/init.php 里各自 ALTER 一次 —— 那就是「改库要改两个地方」的典型，
    //    现统一收敛到本函数，init.php 不再重复迁移。
    $addCol('coach', [
        'password'   => "TEXT NOT NULL DEFAULT ''",
        'updated_at' => "TEXT NOT NULL DEFAULT ''",
        'hour_rate'  => "REAL NOT NULL DEFAULT 0",
    ]);
    // 人员档案字段（学员 / 教练通用）：性别、出生日期、级别。
    // ⚠️ birthday 只存「出生日期」，**不存年龄**：年龄按当前日期现算（lib/profile.php）。
    //    存年龄必然过期，而且到点还得写个定时任务去修正，不如不存。
    $addCol('student', [
        'gender'   => "INTEGER NOT NULL DEFAULT 0",   // 0未设置 1男 2女
        'birthday' => "TEXT NOT NULL DEFAULT ''",     // 出生日期 YYYY-MM-DD
        'level'    => "TEXT NOT NULL DEFAULT ''",     // 级别（自由文本）
        // 监护人（法定代理人）：只给未成年学员存，成年学员一律留空。
        // 合同发起时若未单独填写，会自动从这里带出（见 admin/contract_edit.php）。
        'guardian_name'     => "TEXT NOT NULL DEFAULT ''",
        'guardian_relation' => "TEXT NOT NULL DEFAULT ''",
        'guardian_phone'    => "TEXT NOT NULL DEFAULT ''",
        // 电子邮箱：只用于系统通知（合同/课时/排课等），可留空表示不接收邮件。
        // 不做唯一约束——一家人共用邮箱是常态，强制唯一反而让人填不进去。
        'email'             => "TEXT NOT NULL DEFAULT ''",
    ]);
    $addCol('coach', [
        'gender'   => "INTEGER NOT NULL DEFAULT 0",   // 0未设置 1男 2女
        'birthday' => "TEXT NOT NULL DEFAULT ''",     // 出生日期 YYYY-MM-DD
        'level'    => "TEXT NOT NULL DEFAULT ''",     // 级别（自由文本）
        // 任职类型：0未设置 1专职 2兼职。⚠️ 老教练一律落「未设置」而不是「专职」——
        // 默认成专职等于替用户瞎填了一个他不一定是的事实，列表上还看不出是"默认值"。
        'job_type' => "INTEGER NOT NULL DEFAULT 0",
        // 电子邮箱：排课变更 / 月度结算等通知用，可留空
        'email'    => "TEXT NOT NULL DEFAULT ''",
    ]);
    // 请假审核三项（老库的 leave_apply 只有申请信息，没有审核结果字段）
    $addCol('leave_apply', [
        'audit_status' => "INTEGER NOT NULL DEFAULT 0",
        'audit_by'     => "TEXT NOT NULL DEFAULT ''",
        'audit_time'   => "TEXT NOT NULL DEFAULT ''",
    ]);
    // 官网内容表：banner 主图与弹窗内「查看详情」链接。
    // ⚠️ 点击轮播本身**只弹窗不跳转**（用户明确要求），link_url 只作为弹窗内的详情入口。
    $addCol('web_content', [
        'image'    => "TEXT NOT NULL DEFAULT ''",
        'link_url' => "TEXT NOT NULL DEFAULT ''",
    ]);

    // 官网内容附件：展示排序（越小越靠前）。老库 web_file 只能按 id 排，补一列以便后台手工调整顺序。
    $addCol('web_file', [
        'sort' => "INTEGER NOT NULL DEFAULT 0",
    ]);

    // 合同表：未成年人签约需监护人（法定代理人）信息。
    // is_minor=1 时签署页要求填写监护人姓名/关系/电话，正文里也会多出一条「未成年人特别约定」。
    $addCol('contract', [
        'is_minor'          => "INTEGER NOT NULL DEFAULT 0",
        'guardian_name'     => "TEXT NOT NULL DEFAULT ''",
        'guardian_relation' => "TEXT NOT NULL DEFAULT ''",
        'guardian_phone'    => "TEXT NOT NULL DEFAULT ''",
        // 签署存证三件套：发起/签署时正文的 sha256、签署设备 UA、签署后 HTML 快照文件名
        'content_hash'      => "TEXT NOT NULL DEFAULT ''",
        'sign_ua'           => "TEXT NOT NULL DEFAULT ''",
        'sign_snapshot'     => "TEXT NOT NULL DEFAULT ''",
    ]);

    // 缴费表：与合同挂钩（contract_id=0 表示散单缴费，不归属任何合同）。
    // lessons 存本次购买/退还的课时数，合同页据此算「已缴课时 vs 合同课时」，
    // 不用再去 lesson_log 的备注文本里猜数字。
    $addCol('finance', [
        'contract_id' => "INTEGER NOT NULL DEFAULT 0",
        'lessons'     => "INTEGER NOT NULL DEFAULT 0",
    ]);

    // ---------- 3) 完整 DDL 自愈（不依赖 db/init.sql 是否为最新版本） ----------
    // schema_core_ddl() 是 schema 的 PHP 版真源：表 + 索引 + 触发器一次补齐。
    foreach (schema_core_ddl() as $stmt) {
        try { $pdo->exec($stmt); } catch (PDOException $e) { }
    }

    // ---------- 4) 自愈后仍然缺关键表时，写一条明确日志（避免再次变成"页面莫名白屏"） ----------
    try {
        $must = ['coach_settle' => '课酬结算页', 'schedule_template' => '排课模板页', 'attendance' => '扫码/点名考勤', 'contract' => '合同签约页'];
        $have = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $miss = [];
        foreach ($must as $t => $where) { if (!in_array($t, $have, true)) $miss[] = "{$t}（{$where}）"; }
        if ($miss) {
            error_log('[ensure_schema] 关键数据表仍缺失：' . implode('、', $miss)
                . '。请确认 db/ 目录可写、且 db/init.sql 已上传为最新版本。');
        }
    } catch (PDOException $e) { /* 自检失败不影响主流程 */ }


    // 默认管理员账号（仅当 users 表无记录时）
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($cnt === 0) {
        $hash = password_hash('admin123', PASSWORD_DEFAULT);
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO users(username,password,realname,status,created_at) VALUES(?,?,?,1,?)")
            ->execute(['admin', $hash, '系统管理员', $now]);
    }

    // 默认网站配置（仅当 web_setting 表无记录时）
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM web_setting")->fetchColumn();
    if ($cnt === 0) {
        $defaults = [
            'site_name'        => '阳光羽毛球培训中心',
            'site_slogan'      => '专业羽毛球教学 · 让运动更精彩',
            'site_keywords'    => '羽毛球培训,羽毛球教练,少儿羽毛球',
            'site_description' => '十年专业羽毛球教学，国家级教练执教。',
            'contact_phone'    => '021-XXXX-XXXX',
            'contact_email'    => 'service@example.com',
            'contact_qq'       => '',
            'contact_wechat'   => '',
            'contact_address'  => '上海市XX区XX路XX号 阳光羽毛球馆',
            'business_hours'   => '每日 09:00 - 22:00',
            'icp'              => '',
            'copyright'        => '阳光羽毛球培训中心 · 上海 · 专业羽毛球教学十年',
            'logo_url'         => '',
        ];
        $now = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)");
        foreach ($defaults as $k => $v) {
            $stmt->execute([$k, $v, '', $now]);
        }
    }
}

// 生成CSRF token并存入session，返回token
function csrf_token() {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

// 输出隐藏的CSRF input字段
function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

// 校验POST请求中的CSRF token
function csrf_check() {
    if (session_status() === PHP_SESSION_NONE) session_start();
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        // ⚠️ 必须保留 403：对外是一个「拒绝」而不是「页面出错」，
        //    测试与调用方都在按状态码判断（见 lib/error.php:err_page）
        err_page(403, 'CSRF校验失败', '页面停留时间过久或请求来源不合法，请返回上一页刷新后重试。');
    }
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
// 为什么挂在这里，而不是每个业务文件里各写一遍：
//   · 变更由 SQLite 触发器捕获进 sync_queue（见 sync_queue_ddl()），任何写入路径都覆盖得到，
//     业务代码一行都不用改；
//   · 绝大多数请求没有任何数据变更，此时连 lib/sync.php 都不会被加载 —— 开销接近于零；
//   · 真有变更时，先在 PHP-FPM 下把响应发给浏览器再慢慢推，用户感觉不到等待。
//
// 需要临时关掉（比如批量导入时不想每插一条就推一次）：
//   在入口处先 define('SYNC_AUTOPUSH_OFF', 1) 即可。
if (!defined('SYNC_AUTOPUSH_OFF')) {
    register_shutdown_function('sync_shutdown_hook');
}

function sync_shutdown_hook(): void {
    try {
        // 同步流程自身正在跑（sync_run 等）时不再叠加一次，避免无谓的重复推送
        if (defined('SYNC_IN_PROGRESS')) return;
        $pdo = $GLOBALS['__pdo'] ?? null;
        if (!$pdo instanceof PDO) return;                       // 本次请求压根没碰数据库
        $n = (int)$pdo->query("SELECT COUNT(*) FROM sync_queue")->fetchColumn();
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
