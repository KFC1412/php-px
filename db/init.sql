-- 羽毛球培训管理系统 - 完整建表SQL脚本
-- 数据库：SQLite，启用WAL模式与外键约束
-- 时区：Asia/Shanghai（由PHP层date_default_timezone_set控制）

-- ============ 1. users 管理员表 ============
CREATE TABLE IF NOT EXISTS users (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    username    TEXT    NOT NULL UNIQUE,                     -- 登录账号（唯一）
    password    TEXT    NOT NULL,                            -- 密码哈希（password_hash）
    realname    TEXT    NOT NULL DEFAULT '',                  -- 真实姓名
    status      INTEGER NOT NULL DEFAULT 1,                  -- 状态：1启用 0禁用
    created_at  TEXT    NOT NULL                            -- 创建时间
);

-- ============ 2. student 学员表 ============
-- remain_lesson字段为缓存值，由lesson_log触发器自动同步，禁止直接UPDATE
CREATE TABLE IF NOT EXISTS student (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,         -- 主键
    name          TEXT    NOT NULL,                          -- 学员姓名
    phone         TEXT    NOT NULL UNIQUE,                   -- 手机号（唯一，作为登录账号）
    password      TEXT    NOT NULL,                          -- 密码哈希
    remain_lesson INTEGER NOT NULL DEFAULT 0,                -- 剩余课时（由触发器同步）
    status        INTEGER NOT NULL DEFAULT 1,                -- 状态：1启用 0禁用
    gender        INTEGER NOT NULL DEFAULT 0,                -- 性别：0未设置 1男 2女（学员可在个人资料自助填写）
    birthday      TEXT    NOT NULL DEFAULT '',               -- 出生日期 YYYY-MM-DD；⚠️ 年龄由它现算，不落库
    level         TEXT    NOT NULL DEFAULT '',               -- 级别（自由文本，如「初级」「提高班」）
    created_at    TEXT    NOT NULL,                          -- 创建时间
    updated_at    TEXT    NOT NULL                           -- 更新时间（由触发器维护）
);

-- ============ 3. coach 教练表 ============
CREATE TABLE IF NOT EXISTS coach (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    name        TEXT    NOT NULL,                            -- 教练姓名
    avatar      TEXT    NOT NULL DEFAULT '',                 -- 头像路径
    intro       TEXT    NOT NULL DEFAULT '',                 -- 个人简介
    skill       TEXT    NOT NULL DEFAULT '',                 -- 擅长项目
    phone       TEXT    NOT NULL DEFAULT '',                 -- 联系电话（登录账号）
    password    TEXT    NOT NULL DEFAULT '',                 -- 登录密码（password_hash 哈希）
    hour_rate   REAL    NOT NULL DEFAULT 0,                  -- 课时费单价（元/课时，0=未设置，用于课酬结算）
    status       INTEGER NOT NULL DEFAULT 1,                 -- 状态：1在职 2休假 0停用
    gender      INTEGER NOT NULL DEFAULT 0,                  -- 性别：0未设置 1男 2女
    birthday    TEXT    NOT NULL DEFAULT '',                 -- 出生日期 YYYY-MM-DD；⚠️ 年龄由它现算，不落库
    level       TEXT    NOT NULL DEFAULT '',                 -- 级别（自由文本）
    job_type    INTEGER NOT NULL DEFAULT 0,                  -- 任职类型：0未设置 1专职 2兼职（仅管理员可设）
    created_at  TEXT    NOT NULL,                            -- 创建时间
    updated_at  TEXT    NOT NULL DEFAULT ''                   -- 更新时间
);

-- ============ 4. court 场地表 ============
CREATE TABLE IF NOT EXISTS court (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,        -- 主键
    name           TEXT    NOT NULL,                         -- 场地名称
    type           TEXT    NOT NULL DEFAULT '室内',           -- 场地类型（室内/室外）
    status         INTEGER NOT NULL DEFAULT 1,               -- 状态：1可用 0停用
    maintain_start TEXT    NOT NULL DEFAULT '',              -- 维护开始时间（Y-m-d H:i）
    maintain_end   TEXT    NOT NULL DEFAULT '',              -- 维护结束时间
    created_at     TEXT    NOT NULL                          -- 创建时间
);

-- ============ 5. course 课程表 ============
CREATE TABLE IF NOT EXISTS course (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    name       TEXT    NOT NULL,                             -- 课程名称
    type       TEXT    NOT NULL,                             -- 类型：私教/小班/大班
    price      REAL    NOT NULL DEFAULT 0,                   -- 课程价格
    `desc`     TEXT    NOT NULL DEFAULT '',                  -- 课程介绍
    created_at TEXT    NOT NULL                              -- 创建时间
);

-- ============ 6. schedule 排课核心表 ============
CREATE TABLE IF NOT EXISTS schedule (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    student_id  INTEGER NOT NULL,                            -- 首要学员ID（多学员时为第一个）
    coach_id    INTEGER NOT NULL,                            -- 首要教练ID（多教练时为第一个）
    student_ids TEXT    NOT NULL DEFAULT '',                  -- 全部学员ID（逗号分隔，兼容旧数据为空）
    coach_ids   TEXT    NOT NULL DEFAULT '',                  -- 全部教练ID（逗号分隔，兼容旧数据为空）
    template_id INTEGER NOT NULL DEFAULT 0,                  -- 来源排课模板ID（0=手工创建，>0=由批量排课模板生成）
    court_id    INTEGER NOT NULL,                            -- 场地ID
    course_id   INTEGER NOT NULL,                            -- 课程ID
    start_time  TEXT    NOT NULL,                            -- 上课开始时间
    end_time    TEXT    NOT NULL,                            -- 下课结束时间
    status      INTEGER NOT NULL DEFAULT 0,                  -- 状态：0待上课 1已上完 2请假待审 3已取消 4上课中
    sign_mode   INTEGER NOT NULL DEFAULT 0,                  -- 签到方式：0二维码 1签到码 2二维码或签到码均可（由教练在点名台设定）
    direct_sign INTEGER NOT NULL DEFAULT 0,                  -- 允许学员「一键签到」：0不允许(默认) 1允许。关闭时学员必须扫二维码或输签到码（由教练在点名台设定）
    remark      TEXT    NOT NULL DEFAULT '',                  -- 备注
    created_at  TEXT    NOT NULL,                            -- 创建时间
    updated_at  TEXT    NOT NULL,                            -- 更新时间
    FOREIGN KEY (student_id) REFERENCES student(id),
    FOREIGN KEY (coach_id)   REFERENCES coach(id),
    FOREIGN KEY (court_id)   REFERENCES court(id),
    FOREIGN KEY (course_id)  REFERENCES course(id)
);

-- ============ 7. lesson_log 课时流水表 ============
-- 课时变动唯一凭证：change_num正数加、负数扣；type区分变动类型
CREATE TABLE IF NOT EXISTS lesson_log (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    student_id  INTEGER NOT NULL,                            -- 学员ID
    schedule_id INTEGER,                                     -- 关联排课ID（上课消耗/请假返还时填写）
    change_num  INTEGER NOT NULL,                            -- 课时变动数（正加负扣）
    type        TEXT    NOT NULL,                             -- 类型：续费/上课消耗/退费返还/管理员调整
    remark      TEXT    NOT NULL DEFAULT '',                  -- 备注
    created_by  TEXT    NOT NULL DEFAULT '',                 -- 操作人（管理员账号/系统）
    created_at  TEXT    NOT NULL,                             -- 创建时间
    FOREIGN KEY (student_id)  REFERENCES student(id),
    FOREIGN KEY (schedule_id) REFERENCES schedule(id)
);

-- ============ 8. finance 财务记录表 ============
CREATE TABLE IF NOT EXISTS finance (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    student_id  INTEGER NOT NULL,                            -- 学员ID
    amount      REAL    NOT NULL,                            -- 金额
    type        TEXT    NOT NULL,                             -- 类型：缴费/退费
    pay_type    TEXT    NOT NULL DEFAULT '现金',             -- 支付方式：微信/现金
    remark      TEXT    NOT NULL DEFAULT '',                 -- 备注
    created_by  TEXT    NOT NULL DEFAULT '',                 -- 操作人
    created_at  TEXT    NOT NULL,                            -- 创建时间
    FOREIGN KEY (student_id) REFERENCES student(id)
);

-- ============ 9. leave_apply 请假申请表 ============
CREATE TABLE IF NOT EXISTS leave_apply (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    schedule_id INTEGER NOT NULL,                            -- 排课ID
    student_id  INTEGER NOT NULL,                            -- 学员ID
    reason      TEXT    NOT NULL,                             -- 请假原因
    audit_status INTEGER NOT NULL DEFAULT 0,                 -- 审核：0待审 1通过 2驳回
    audit_by    TEXT    NOT NULL DEFAULT '',                 -- 审核人
    audit_time  TEXT    NOT NULL DEFAULT '',                 -- 审核时间
    created_at  TEXT    NOT NULL,                            -- 创建时间
    FOREIGN KEY (schedule_id) REFERENCES schedule(id),
    FOREIGN KEY (student_id) REFERENCES student(id)
);

-- ============ 10. notice_user 站内消息表 ============
CREATE TABLE IF NOT EXISTS notice_user (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    student_id  INTEGER NOT NULL,                            -- 接收学员ID
    title       TEXT    NOT NULL,                             -- 消息标题
    content     TEXT    NOT NULL,                             -- 消息正文
    is_read     INTEGER NOT NULL DEFAULT 0,                  -- 是否已读：0未读 1已读
    created_at  TEXT    NOT NULL,                            -- 创建时间
    FOREIGN KEY (student_id) REFERENCES student(id)
);

-- ============ 11. operation_log 系统操作日志表 ============
CREATE TABLE IF NOT EXISTS operation_log (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    admin_id     INTEGER,                                    -- 操作管理员ID
    operate_type TEXT    NOT NULL,                           -- 操作类型（新增学员/排课/缴费等）
    content      TEXT    NOT NULL,                           -- 操作内容详情
    created_at   TEXT    NOT NULL,                           -- 操作时间
    FOREIGN KEY (admin_id) REFERENCES users(id)
);

-- ============ 12. web_content 官网内容表 ============
-- type区分内容类型：banner轮播/intro机构介绍/notice公告
CREATE TABLE IF NOT EXISTS web_content (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    type       TEXT    NOT NULL,                             -- 内容类型
    title      TEXT    NOT NULL DEFAULT '',                  -- 标题
    content    TEXT    NOT NULL DEFAULT '',                  -- 正文（intro/notice 支持 HTML，输出经 safe_html() 净化）
    image      TEXT    NOT NULL DEFAULT '',                  -- banner 主图路径（upload/xxx.jpg）；点击轮播弹窗展示
    link_url   TEXT    NOT NULL DEFAULT '',                  -- banner 附属链接（弹窗内「查看详情」用；点击轮播本身只弹窗不跳转）
    sort       INTEGER NOT NULL DEFAULT 0,                  -- 排序（越小越靠前）
    is_top     INTEGER NOT NULL DEFAULT 0,                  -- 是否置顶：0否 1是
    visible    TEXT    NOT NULL DEFAULT 'all',              -- 可见范围：all全部访客可见 / student仅学员可见
    expire_at  TEXT    NOT NULL DEFAULT '',                 -- 到期时间（空=永久）
    status     INTEGER NOT NULL DEFAULT 1,                  -- 状态：1启用 0禁用
    created_at TEXT    NOT NULL                             -- 创建时间
);

-- ============ 12b. web_file 官网内容附件表 ============
-- 公告等内容的附件。⚠️ 文件存 upload/files/：upload/.htaccess 只放行图片扩展名，
-- 因此附件**无法被直链访问**，只能经 web_file.php 按 visible 鉴权后下载。
CREATE TABLE IF NOT EXISTS web_file (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    content_id INTEGER NOT NULL,                             -- 所属 web_content.id（删除内容时一并清理）
    name       TEXT    NOT NULL DEFAULT '',                  -- 原始文件名（下载时还原）
    path       TEXT    NOT NULL DEFAULT '',                  -- 存储相对路径 upload/files/xxx.ext
    size       INTEGER NOT NULL DEFAULT 0,                   -- 字节数
    sort       INTEGER NOT NULL DEFAULT 0,                   -- 展示排序（越小越靠前；相同时按 id）
    created_at TEXT    NOT NULL                              -- 上传时间
);

-- ============ 13. message 在线留言表 ============
CREATE TABLE IF NOT EXISTS message (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    name       TEXT    NOT NULL,                             -- 留言人姓名
    phone      TEXT    NOT NULL,                             -- 联系电话
    content    TEXT    NOT NULL,                             -- 留言内容
    reply      TEXT    NOT NULL DEFAULT '',                 -- 后台回复
    is_read    INTEGER NOT NULL DEFAULT 0,                  -- 是否已处理：0未处理 1已处理
    created_at TEXT    NOT NULL                              -- 创建时间
);

-- ============ 14. trial_book 体验课预约表 ============
CREATE TABLE IF NOT EXISTS trial_book (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    name       TEXT    NOT NULL,                             -- 预约人姓名
    phone      TEXT    NOT NULL,                             -- 联系电话
    course_id  INTEGER,                                      -- 意向课程
    book_time  TEXT    NOT NULL,                             -- 期望体验时间
    remark     TEXT    NOT NULL DEFAULT '',                 -- 备注
    status     INTEGER NOT NULL DEFAULT 0,                  -- 状态：0未联系 1已联系 2已转化
    created_at TEXT    NOT NULL,                            -- 创建时间
    FOREIGN KEY (course_id) REFERENCES course(id)
);

-- ============ 15. web_setting 网站基础信息配置表（键值对存储） ============
-- 存储站点名称、联系方式、SEO、备案号等可配置项
CREATE TABLE IF NOT EXISTS web_setting (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,          -- 主键
    skey        TEXT    NOT NULL UNIQUE,                    -- 配置键名
    sval        TEXT    NOT NULL DEFAULT '',                -- 配置值
    remark      TEXT    NOT NULL DEFAULT '',                 -- 字段说明
    updated_at  TEXT    NOT NULL                            -- 最后修改时间
);

-- ============ 16. coach_settle 教练课酬结算表 ============
-- 结算单是【快照】：生成时把当期课时数与单价一起存下来，
-- 之后即使教练改单价、或排课被撤销，历史结算单金额也不变（重算需显式重新生成）。
CREATE TABLE IF NOT EXISTS coach_settle (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    coach_id    INTEGER NOT NULL,                            -- 教练ID
    month       TEXT    NOT NULL,                            -- 结算月份（YYYY-MM）
    lesson_cnt  INTEGER NOT NULL DEFAULT 0,                  -- 结算课时数（已完成课程的参与次数）
    hour_rate   REAL    NOT NULL DEFAULT 0,                  -- 结算单价（元/课时，生成时的快照）
    amount      REAL    NOT NULL DEFAULT 0,                  -- 应发金额（课时数 × 单价）
    status      INTEGER NOT NULL DEFAULT 0,                  -- 状态：0待发放 1已发放
    pay_note    TEXT    NOT NULL DEFAULT '',                 -- 发放说明（转账流水号/备注）
    settle_by   TEXT    NOT NULL DEFAULT '',                 -- 结算操作人（管理员账号）
    created_at  TEXT    NOT NULL,                            -- 生成时间
    updated_at  TEXT    NOT NULL,                            -- 更新时间
    FOREIGN KEY (coach_id) REFERENCES coach(id)
);

-- ============ 17. schedule_template 批量排课模板表 ============
-- 描述「每周几、几点、谁上、在哪上」的固定班次；按月一键展开生成 schedule 记录。
-- weekdays 存 1~7（1=周一，7=周日）逗号分隔，如 '2,4,6' 表示周二/四/六。
CREATE TABLE IF NOT EXISTS schedule_template (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    name        TEXT    NOT NULL,                            -- 模板名称（如「周二四六晚班」）
    weekdays    TEXT    NOT NULL DEFAULT '',                 -- 上课星期（1~7 逗号分隔，1=周一）
    start_hm    TEXT    NOT NULL,                            -- 上课时刻（HH:MM）
    end_hm      TEXT    NOT NULL,                            -- 下课时刻（HH:MM）
    coach_id    INTEGER NOT NULL,                            -- 首要教练ID（多教练时为第一个）
    coach_ids   TEXT    NOT NULL DEFAULT '',                 -- 全部教练ID（逗号分隔）
    student_id  INTEGER NOT NULL,                            -- 首要学员ID（多学员时为第一个）
    student_ids TEXT    NOT NULL DEFAULT '',                 -- 全部学员ID（逗号分隔）
    court_id    INTEGER NOT NULL,                            -- 场地ID
    course_id   INTEGER NOT NULL,                            -- 课程ID
    remark      TEXT    NOT NULL DEFAULT '',                 -- 备注
    status      INTEGER NOT NULL DEFAULT 1,                  -- 状态：1启用 0停用
    created_at  TEXT    NOT NULL,                            -- 创建时间
    FOREIGN KEY (coach_id)   REFERENCES coach(id),
    FOREIGN KEY (student_id) REFERENCES student(id),
    FOREIGN KEY (court_id)   REFERENCES court(id),
    FOREIGN KEY (course_id)  REFERENCES course(id)
);

-- ============ 18. attendance 上课考勤签到表 ============
-- 一条 = 某次排课中某位学员的到场状态。schedule_id+student_id 唯一，重复签到只更新不新增。
CREATE TABLE IF NOT EXISTS attendance (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    schedule_id INTEGER NOT NULL,                            -- 排课ID
    student_id  INTEGER NOT NULL,                            -- 学员ID
    status      INTEGER NOT NULL DEFAULT 1,                  -- 状态：1出勤 2迟到 0缺席
    sign_at     TEXT    NOT NULL DEFAULT '',                 -- 签到时间（Y-m-d H:i:s）
    sign_by     TEXT    NOT NULL DEFAULT '',                 -- 签到来源（学员扫码/教练点名）
    remark      TEXT    NOT NULL DEFAULT '',                 -- 备注
    created_at  TEXT    NOT NULL,                            -- 创建时间
    FOREIGN KEY (schedule_id) REFERENCES schedule(id),
    FOREIGN KEY (student_id)  REFERENCES student(id)
);

-- ============ 19. att_code_try 签到码尝试记录表 ============
-- 学员用「6 位签到码」自助签到时的失败计数：同一节课同一学员一条，
-- 连续错满 N 次即锁定一段时间，防止用脚本穷举 6 位数字。
-- 签到成功或锁定窗口过期后清空。
CREATE TABLE IF NOT EXISTS att_code_try (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    schedule_id INTEGER NOT NULL,                            -- 排课ID
    student_id  INTEGER NOT NULL,                            -- 学员ID
    fail_count  INTEGER NOT NULL DEFAULT 0,                  -- 锁定窗口内的连续失败次数
    first_at    TEXT    NOT NULL,                            -- 本次窗口的首次失败时间
    last_at     TEXT    NOT NULL,                            -- 最近一次失败时间
    UNIQUE (schedule_id, student_id)
);

-- ============ 索引（关联字段建立索引） ============
CREATE INDEX IF NOT EXISTS idx_schedule_student  ON schedule(student_id);
CREATE INDEX IF NOT EXISTS idx_schedule_coach    ON schedule(coach_id);
CREATE INDEX IF NOT EXISTS idx_schedule_court    ON schedule(court_id);
CREATE INDEX IF NOT EXISTS idx_schedule_course   ON schedule(course_id);
CREATE INDEX IF NOT EXISTS idx_schedule_start    ON schedule(start_time);
CREATE INDEX IF NOT EXISTS idx_schedule_status   ON schedule(status);
CREATE INDEX IF NOT EXISTS idx_log_student      ON lesson_log(student_id);
CREATE INDEX IF NOT EXISTS idx_log_schedule      ON lesson_log(schedule_id);
CREATE INDEX IF NOT EXISTS idx_finance_student   ON finance(student_id);
CREATE INDEX IF NOT EXISTS idx_finance_type      ON finance(type);
CREATE INDEX IF NOT EXISTS idx_leave_schedule    ON leave_apply(schedule_id);
CREATE INDEX IF NOT EXISTS idx_leave_student     ON leave_apply(student_id);
CREATE INDEX IF NOT EXISTS idx_leave_audit       ON leave_apply(audit_status);
CREATE INDEX IF NOT EXISTS idx_notice_student    ON notice_user(student_id);
CREATE INDEX IF NOT EXISTS idx_notice_read       ON notice_user(is_read);
CREATE INDEX IF NOT EXISTS idx_oplog_admin       ON operation_log(admin_id);
CREATE INDEX IF NOT EXISTS idx_oplog_type        ON operation_log(operate_type);
CREATE INDEX IF NOT EXISTS idx_web_type          ON web_content(type);
CREATE INDEX IF NOT EXISTS idx_web_status       ON web_content(status);
CREATE INDEX IF NOT EXISTS idx_msg_read         ON message(is_read);
CREATE INDEX IF NOT EXISTS idx_trial_status     ON trial_book(status);
CREATE INDEX IF NOT EXISTS idx_settle_coach     ON coach_settle(coach_id);
CREATE INDEX IF NOT EXISTS idx_settle_month     ON coach_settle(month);
CREATE UNIQUE INDEX IF NOT EXISTS idx_settle_uniq ON coach_settle(coach_id, month);
CREATE INDEX IF NOT EXISTS idx_tpl_status       ON schedule_template(status);
CREATE INDEX IF NOT EXISTS idx_att_schedule     ON attendance(schedule_id);
CREATE INDEX IF NOT EXISTS idx_att_student      ON attendance(student_id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_att_uniq  ON attendance(schedule_id, student_id);

-- ============ 触发器：lesson_log变动自动同步student.remain_lesson ============
-- 学员剩余课时 = 该学员所有流水change_num求和
-- 保证remain_lesson永远等于流水求和，禁止任何直接UPDATE绕过流水
CREATE TRIGGER IF NOT EXISTS tr_lesson_log_insert
AFTER INSERT ON lesson_log
BEGIN
    UPDATE student
       SET remain_lesson = (SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id = NEW.student_id),
           updated_at    = datetime('now', '+8 hours')
     WHERE id = NEW.student_id;
END;

CREATE TRIGGER IF NOT EXISTS tr_lesson_log_delete
AFTER DELETE ON lesson_log
BEGIN
    UPDATE student
       SET remain_lesson = (SELECT COALESCE(SUM(change_num),0) FROM lesson_log WHERE student_id = OLD.student_id),
           updated_at    = datetime('now', '+8 hours')
     WHERE id = OLD.student_id;
END;

CREATE TRIGGER IF NOT EXISTS tr_lesson_log_update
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
END;

-- ============ 触发器：student更新时间维护 ============
CREATE TRIGGER IF NOT EXISTS tr_student_update
AFTER UPDATE OF name, phone, password, status ON student
BEGIN
    UPDATE student SET updated_at = datetime('now', '+8 hours') WHERE id = OLD.id;
END;

-- ============ 依赖「后加列」的索引（务必放在文件最后） ============
-- 老库执行本文件时，schedule.template_id 这一步还不存在（列由 config.php 的
-- ensure_schema 在 exec 之后 ALTER 补上）。若把该索引写在中间，多语句 exec 会在
-- 这一句报错并中断，导致后面的触发器全部建不出来。放在最后可把影响限制在索引本身，
-- 且 ensure_schema 会在补列后重新补建该索引。
CREATE INDEX IF NOT EXISTS idx_schedule_tpl      ON schedule(template_id);
