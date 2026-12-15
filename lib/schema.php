<?php
// ============ 建表 / 迁移（只在需要时加载）============
// 这些函数体积大、每次请求都用不到：请求路径只在「库版本落后」时 require 本文件，
// 部署升级由 db/upgrade.php 主动调用，避免每个请求都做一遍 sqlite_master 体检。
// 由 config.php 的 db() 在 SCHEMA_VER 落后时按需加载，页面里不要直接 require。
// 只允许被站内代码引用：直接 HTTP 访问一律 404（lib/.htaccess 之外的第二道保险）。
if (!defined('APP_VER') && PHP_SAPI !== 'cli') { http_response_code(404); exit; }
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
            role        TEXT    NOT NULL DEFAULT 'super',
            perms       TEXT    NOT NULL DEFAULT '',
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
            can_sign_agreement INTEGER NOT NULL DEFAULT 0,
            created_at  TEXT    NOT NULL,
            updated_at  TEXT    NOT NULL DEFAULT ''
        )",
        "CREATE TABLE IF NOT EXISTS coach_agreement (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            coach_id      INTEGER NOT NULL,
            no            TEXT    NOT NULL,
            title         TEXT    NOT NULL,
            content       TEXT    NOT NULL,
            status        INTEGER NOT NULL DEFAULT 0,
            token         TEXT    NOT NULL UNIQUE,
            expire_at     TEXT,
            sign_name     TEXT,
            sign_image    TEXT,
            sign_ip       TEXT,
            sign_time     TEXT,
            sign_ua       TEXT,
            sign_snapshot TEXT,
            content_hash  TEXT,
            remark        TEXT,
            created_by    TEXT,
            created_at    TEXT    NOT NULL,
            updated_at    TEXT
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
            -- 课时归属的合同（0=未归属/散单）。扣课时按「先进先出」落到最先购买且仍有余额的有效合同，
            -- 这样「某份合同用了多少课时」才算得出来（student.remain_lesson 是跨合同的总池）。
            contract_id INTEGER NOT NULL DEFAULT 0,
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
            contract_id INTEGER NOT NULL DEFAULT 0,
            lessons     INTEGER NOT NULL DEFAULT 0,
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
            makeup_schedule_id INTEGER NOT NULL DEFAULT 0,
            makeup_at   TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (schedule_id) REFERENCES schedule(id),
            FOREIGN KEY (student_id) REFERENCES student(id)
        )",
        // 退费申请：把「谁申请、谁审批、退了多少钱、对应哪笔财务」留成一条可追溯的链。
        // 以前管理员在财务页直接退费，事后只有一条 finance 记录，查不出审批人。
        "CREATE TABLE IF NOT EXISTS refund_apply (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            student_id  INTEGER NOT NULL,
            contract_id INTEGER NOT NULL DEFAULT 0,
            amount      REAL    NOT NULL,
            lessons     INTEGER NOT NULL DEFAULT 0,
            pay_type    TEXT    NOT NULL DEFAULT '微信',
            reason      TEXT    NOT NULL DEFAULT '',
            status      INTEGER NOT NULL DEFAULT 0,          -- 0待审 1已退款 2已驳回 3已撤销
            apply_by    TEXT    NOT NULL DEFAULT '',
            apply_at    TEXT    NOT NULL,
            audit_by    TEXT    NOT NULL DEFAULT '',
            audit_at    TEXT    NOT NULL DEFAULT '',
            audit_note  TEXT    NOT NULL DEFAULT '',
            finance_id  INTEGER NOT NULL DEFAULT 0,          -- 通过后生成的 finance 记录ID
            created_at  TEXT    NOT NULL,
            FOREIGN KEY (student_id) REFERENCES student(id)
            -- 注意：contract_id 故意不加外键。0 表示「未挂合同（散单退费）」，
            -- SQLite 外键不支持「0 视为空」，加了外键就再也退不了没合同的课时。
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
        "CREATE INDEX IF NOT EXISTS idx_refund_status ON refund_apply(status, created_at)",
        "CREATE INDEX IF NOT EXISTS idx_refund_student ON refund_apply(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_refund_contract ON refund_apply(contract_id)",
        "CREATE INDEX IF NOT EXISTS idx_notice_student ON notice_user(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_notice_read ON notice_user(is_read)",
        "CREATE INDEX IF NOT EXISTS idx_oplog_admin ON operation_log(admin_id)",
        "CREATE INDEX IF NOT EXISTS idx_oplog_type ON operation_log(operate_type)",
        "CREATE INDEX IF NOT EXISTS idx_web_type ON web_content(type)",
        "CREATE INDEX IF NOT EXISTS idx_web_status ON web_content(status)",
        "CREATE INDEX IF NOT EXISTS idx_msg_read ON message(is_read)",
        "CREATE INDEX IF NOT EXISTS idx_trial_status ON trial_book(status)",
        "CREATE INDEX IF NOT EXISTS idx_settle_coach ON coach_settle(coach_id)",
        "CREATE INDEX IF NOT EXISTS idx_ca_coach ON coach_agreement(coach_id)",
        "CREATE INDEX IF NOT EXISTS idx_ca_token ON coach_agreement(token)",
        "CREATE INDEX IF NOT EXISTS idx_settle_month ON coach_settle(month)",
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_settle_uniq ON coach_settle(coach_id, month)",
        "CREATE INDEX IF NOT EXISTS idx_tpl_status ON schedule_template(status)",
        "CREATE INDEX IF NOT EXISTS idx_att_schedule ON attendance(schedule_id)",
        "CREATE INDEX IF NOT EXISTS idx_att_student ON attendance(student_id)",
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_att_uniq ON attendance(schedule_id, student_id)",
        "CREATE INDEX IF NOT EXISTS idx_schedule_tpl ON schedule(template_id)",
        // 课时流水的合同归属：合同页要按 contract_id 汇总「本合同已消耗课时」
        "CREATE INDEX IF NOT EXISTS idx_lesson_contract ON lesson_log(contract_id)",
        // 排课表的双写字段（student_id/coach_id 存 CSV 首值，兼容旧的单值关联查询）：
        // 以前只靠页面代码自觉写对，一旦哪条路径漏写，就出现「student_ids 里有他、student_id 却是别人」。
        // 这里用触发器在写入后统一按 CSV 首值纠正，页面代码写错也不会留下脏数据。
        "CREATE TRIGGER IF NOT EXISTS tr_schedule_first_ins
AFTER INSERT ON schedule
BEGIN
    UPDATE schedule
       SET student_id = CASE WHEN NEW.student_ids <> ''
                             THEN CAST(substr(NEW.student_ids, 1, instr(NEW.student_ids || ',', ',') - 1) AS INTEGER)
                             ELSE NEW.student_id END,
           coach_id   = CASE WHEN NEW.coach_ids <> ''
                             THEN CAST(substr(NEW.coach_ids, 1, instr(NEW.coach_ids || ',', ',') - 1) AS INTEGER)
                             ELSE NEW.coach_id END
     WHERE id = NEW.id;
END;",
        "CREATE TRIGGER IF NOT EXISTS tr_schedule_first_upd
AFTER UPDATE OF student_ids, coach_ids ON schedule
BEGIN
    UPDATE schedule
       SET student_id = CASE WHEN NEW.student_ids <> ''
                             THEN CAST(substr(NEW.student_ids, 1, instr(NEW.student_ids || ',', ',') - 1) AS INTEGER)
                             ELSE NEW.student_id END,
           coach_id   = CASE WHEN NEW.coach_ids <> ''
                             THEN CAST(substr(NEW.coach_ids, 1, instr(NEW.coach_ids || ',', ',') - 1) AS INTEGER)
                             ELSE NEW.coach_id END
     WHERE id = NEW.id;
END;",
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
            -- 甲方经办人签名（合同双方都要签，只有乙方签名+管理员点“确认”不算签署完成）
            agency_sign_name  TEXT    NOT NULL DEFAULT '',
            agency_sign_image TEXT    NOT NULL DEFAULT '',
            agency_sign_time  TEXT    NOT NULL DEFAULT '',
            agency_sign_ip    TEXT    NOT NULL DEFAULT '',
            -- 发起时套用的模板版本与约定的单课时长（v1.5 起落库，便于事后核对条款依据与课时口径）
            template_ver  TEXT    NOT NULL DEFAULT '',
            lesson_minutes INTEGER NOT NULL DEFAULT 0,
            -- 培训期限：正文里渲染 {{start_date}}/{{end_date}}，同时落库供续签与报表直接引用
            start_date    TEXT    NOT NULL DEFAULT '',
            end_date      TEXT    NOT NULL DEFAULT '',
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
        // 税务参数表：键值对，政策调整时只改数据不改代码
        "CREATE TABLE IF NOT EXISTS tax_setting (
            skey       TEXT PRIMARY KEY,
            sval       TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT ''
        )",
        // 纳税申报台账：(period_type, period) 唯一，重复保存即更新
        "CREATE TABLE IF NOT EXISTS tax_return (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            period_type     TEXT    NOT NULL DEFAULT 'month',
            period          TEXT    NOT NULL,
            taxpayer_type   TEXT    NOT NULL DEFAULT 'small',
            pay_total       REAL    NOT NULL DEFAULT 0,
            refund_total    REAL    NOT NULL DEFAULT 0,
            net_revenue     REAL    NOT NULL DEFAULT 0,
            sales_ex_tax    REAL    NOT NULL DEFAULT 0,
            vat_rate        REAL    NOT NULL DEFAULT 0,
            vat_output      REAL    NOT NULL DEFAULT 0,
            input_tax       REAL    NOT NULL DEFAULT 0,
            carry_in        REAL    NOT NULL DEFAULT 0,
            vat_payable     REAL    NOT NULL DEFAULT 0,
            carry_out       REAL    NOT NULL DEFAULT 0,
            vat_exempt      INTEGER NOT NULL DEFAULT 0,
            city_tax        REAL    NOT NULL DEFAULT 0,
            edu_tax         REAL    NOT NULL DEFAULT 0,
            local_edu_tax   REAL    NOT NULL DEFAULT 0,
            surtax_amount   REAL    NOT NULL DEFAULT 0,
            surtax_halve    INTEGER NOT NULL DEFAULT 0,
            cit_mode        TEXT    NOT NULL DEFAULT 'revenue',
            cit_taxable     REAL    NOT NULL DEFAULT 0,
            cit_rate        REAL    NOT NULL DEFAULT 0,
            cit_amount      REAL    NOT NULL DEFAULT 0,
            total_tax       REAL    NOT NULL DEFAULT 0,
            status          INTEGER NOT NULL DEFAULT 0,
            declare_no      TEXT    NOT NULL DEFAULT '',
            paid_at         TEXT    NOT NULL DEFAULT '',
            remark          TEXT    NOT NULL DEFAULT '',
            created_by      TEXT    NOT NULL DEFAULT '',
            created_at      TEXT    NOT NULL DEFAULT '',
            updated_at      TEXT    NOT NULL DEFAULT ''
        )",
        "CREATE UNIQUE INDEX IF NOT EXISTS idx_tax_return_uniq ON tax_return(period_type, period)",
        "CREATE INDEX IF NOT EXISTS idx_tax_return_period ON tax_return(period)",
        "CREATE INDEX IF NOT EXISTS idx_tax_return_status ON tax_return(status)",
        // ── 2026-12-13 补的外键列索引（SCHEMA_VER=1）────────────────────────────
        // 这几列都有外键声明但没索引：删课程/场地/学员/教练时 SQLite 要全表扫子表做引用检查，
        // 数据量小时看不出，涨到几万行后删除操作会明显卡顿。
        "CREATE INDEX IF NOT EXISTS idx_trial_course ON trial_book(course_id)",
        "CREATE INDEX IF NOT EXISTS idx_tpl_course ON schedule_template(course_id)",
        "CREATE INDEX IF NOT EXISTS idx_tpl_court ON schedule_template(court_id)",
        "CREATE INDEX IF NOT EXISTS idx_tpl_student ON schedule_template(student_id)",
        "CREATE INDEX IF NOT EXISTS idx_tpl_coach ON schedule_template(coach_id)",
        // 合同到期提醒（仪表盘 + cron/contract_alert.php）按「状态 + 到期时间」筛，
        // 单列 idx_contract_status 只能筛状态，到期时间还得逐行比；合成索引可整段走索引范围扫描。
        "CREATE INDEX IF NOT EXISTS idx_contract_status_expire ON contract(status, expire_at)",
    ], sync_queue_ddl());
}

// 数据库自修复函数：建表 + 补列 + 补索引 + 补触发器，并插入默认管理员与配置
// 幂等设计，重复执行不会重复插入；不能调用 db()，避免循环依赖
function ensure_schema(PDO $pdo): void {
    // ---------- 1) 执行 db/init.sql：逐条执行，单条失败不影响后续 ----------
    // （原因见 schema_split_sql() 的注释：多语句 exec 一条报错就静默中断后面的全部语句）
    // ⚠️ 本文件在 lib/ 下，init.sql 在上一级 db/ 下 —— 必须带 ..，
    //    否则路径指向 lib/db/init.sql（不存在），init.sql 会永远静默不执行。
    $sqlFile = __DIR__ . '/../db/init.sql';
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
        // 账号权限：是否可签署合作协议（默认 0，需管理员显式授权）
        'can_sign_agreement' => "INTEGER NOT NULL DEFAULT 0",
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
    // 管理员角色与细粒度权限：老库管理员默认 super，避免升级后把自己锁在门外
    $addCol('users', [
        'role'  => "TEXT NOT NULL DEFAULT 'super'",
        'perms' => "TEXT NOT NULL DEFAULT ''",
    ]);
    // 请假审核三项（老库的 leave_apply 只有申请信息，没有审核结果字段）
    $addCol('leave_apply', [
        'audit_status' => "INTEGER NOT NULL DEFAULT 0",
        'audit_by'     => "TEXT NOT NULL DEFAULT ''",
        'audit_time'   => "TEXT NOT NULL DEFAULT ''",
        // 补课闭环：请假通过后安排的补课排课ID（0=尚未安排），以及安排时间。
        // 有了它，才回答得了「这次请假到底补没补、补在哪天」。
        'makeup_schedule_id' => "INTEGER NOT NULL DEFAULT 0",
        'makeup_at'          => "TEXT NOT NULL DEFAULT ''",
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
        // 甲方经办人签名（v1.5 起）：姓名 / 手写签名图 / 时间 / IP，缺一不可视为甲方未签署
        'agency_sign_name'  => "TEXT NOT NULL DEFAULT ''",
        'agency_sign_image' => "TEXT NOT NULL DEFAULT ''",
        'agency_sign_time'  => "TEXT NOT NULL DEFAULT ''",
        'agency_sign_ip'    => "TEXT NOT NULL DEFAULT ''",
        // 模板版本 / 单课时长：合同正文里写了「单课时长 X 分钟」，落库后才能被排课与结算核对
        'template_ver'      => "TEXT NOT NULL DEFAULT ''",
        'lesson_minutes'    => "INTEGER NOT NULL DEFAULT 0",
        // 培训期限（v9）：以前只在正文里渲染，库中不留存，导致「一键续签」拿不到原周期，
        // 只能退化成「从今天起 365 天」。落库后周期才可被续签、预警、报表直接引用。
        'start_date'        => "TEXT NOT NULL DEFAULT ''",
        'end_date'          => "TEXT NOT NULL DEFAULT ''",
    ]);

    // 课时流水：加「归属合同」。老库补列后 contract_id 全为 0（历史流水无法可靠回溯到合同，
    // 一律按「未归属」处理，绝不猜；新流水由写入端按 FIFO 归属）。
    $addCol('lesson_log', [
        'contract_id' => "INTEGER NOT NULL DEFAULT 0",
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

