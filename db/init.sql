-- 培训管理系统 - 完整建表SQL脚本
-- 数据库：SQLite，启用WAL模式与外键约束
-- 时区：Asia/Shanghai（由PHP层date_default_timezone_set控制）

-- ============ 1. users 管理员表 ============
CREATE TABLE IF NOT EXISTS users (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    username    TEXT    NOT NULL UNIQUE,                     -- 登录账号（唯一）
    password    TEXT    NOT NULL,                            -- 密码哈希（password_hash）
    realname    TEXT    NOT NULL DEFAULT '',                  -- 真实姓名
    status      INTEGER NOT NULL DEFAULT 1,                  -- 状态：1启用 0禁用
    role        TEXT    NOT NULL DEFAULT 'super',            -- 角色：super超管 / custom自定义
    perms       TEXT    NOT NULL DEFAULT '',                  -- 细粒度权限JSON数组（role=custom时生效）
    created_at  TEXT    NOT NULL                            -- 创建时间
);

-- ============ 2. student 学员表 ============
-- remain_lesson字段为缓存值，由lesson_log触发器自动同步，禁止直接UPDATE
CREATE TABLE IF NOT EXISTS student (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,         -- 主键
    name          TEXT    NOT NULL,                          -- 学员姓名
    phone         TEXT    NOT NULL UNIQUE,                   -- 手机号（唯一，作为登录账号）
    email         TEXT    NOT NULL DEFAULT '',               -- 电子邮箱（接收通知邮件；空=不接收，不唯一）
    password      TEXT    NOT NULL,                          -- 密码哈希
    remain_lesson INTEGER NOT NULL DEFAULT 0,                -- 剩余课时（由触发器同步）
    status        INTEGER NOT NULL DEFAULT 1,                -- 状态：1启用 0禁用
    gender        INTEGER NOT NULL DEFAULT 0,                -- 性别：0未设置 1男 2女（学员可在个人资料自助填写）
    birthday      TEXT    NOT NULL DEFAULT '',               -- 出生日期 YYYY-MM-DD；⚠️ 年龄由它现算，不落库
    level         TEXT    NOT NULL DEFAULT '',               -- 级别（自由文本，如「初级」「提高班」）
    guardian_name     TEXT NOT NULL DEFAULT '',              -- 监护人姓名（仅未成年学员填写，成年后自动清空）
    guardian_relation TEXT NOT NULL DEFAULT '',              -- 与学员关系（父亲/母亲/祖父母等，仅未成年）
    guardian_phone    TEXT NOT NULL DEFAULT '',              -- 监护人手机号（11 位，家长端登录用其一）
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
    email       TEXT    NOT NULL DEFAULT '',                 -- 电子邮箱（接收排课/结算通知；空=不接收，不唯一）
    password    TEXT    NOT NULL DEFAULT '',                 -- 登录密码（password_hash 哈希）
    hour_rate   REAL    NOT NULL DEFAULT 0,                  -- 课时费单价（元/课时，0=未设置，用于课酬结算）
    status       INTEGER NOT NULL DEFAULT 1,                 -- 状态：1在职 2休假 0停用
    gender      INTEGER NOT NULL DEFAULT 0,                  -- 性别：0未设置 1男 2女
    birthday    TEXT    NOT NULL DEFAULT '',                 -- 出生日期 YYYY-MM-DD；⚠️ 年龄由它现算，不落库
    level       TEXT    NOT NULL DEFAULT '',                 -- 级别（自由文本）
    job_type    INTEGER NOT NULL DEFAULT 0,                  -- 任职类型：0未设置 1专职 2兼职（仅管理员可设）
    can_sign_agreement INTEGER NOT NULL DEFAULT 0,           -- 账号权限：是否可签署合作协议（管理员勾选授权，默认否）
    created_at  TEXT    NOT NULL,                            -- 创建时间
    updated_at  TEXT    NOT NULL DEFAULT ''                   -- 更新时间
);

-- ============ 3.5 coach_agreement 教练合作协议表 ============
CREATE TABLE IF NOT EXISTS coach_agreement (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    coach_id      INTEGER NOT NULL,                          -- 教练ID
    no            TEXT    NOT NULL,                          -- 协议编号
    title         TEXT    NOT NULL,
    content       TEXT    NOT NULL,
    status        INTEGER NOT NULL DEFAULT 0,                -- 0待签 1已签 3作废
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
);
CREATE INDEX IF NOT EXISTS idx_ca_coach ON coach_agreement(coach_id);
CREATE INDEX IF NOT EXISTS idx_ca_token ON coach_agreement(token);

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
    contract_id INTEGER NOT NULL DEFAULT 0,                   -- 归属合同ID（0=未归属/散单；扣课时按先进先出落到有效合同）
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
    contract_id INTEGER NOT NULL DEFAULT 0,                  -- 关联合同ID（0=散单，不归属合同）
    lessons     INTEGER NOT NULL DEFAULT 0,                  -- 本次课时数（缴费为正、退费为负的绝对值）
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
    makeup_schedule_id INTEGER NOT NULL DEFAULT 0,           -- 补课排课ID（0=未安排）
    makeup_at   TEXT    NOT NULL DEFAULT '',                 -- 补课安排时间
    created_at  TEXT    NOT NULL,                            -- 创建时间
    FOREIGN KEY (schedule_id) REFERENCES schedule(id),
    FOREIGN KEY (student_id) REFERENCES student(id)
);

-- ============ 退费申请（审批流） ============
-- 一条 = 一次退费请求，从「申请」走到「通过/驳回」，通过后才会生成 finance 退费记录。
-- 为什么单独立表：财务页的退费是「已决定，去执行」，这里留的是「谁提的、谁批的、批了什么」。
CREATE TABLE IF NOT EXISTS refund_apply (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    student_id  INTEGER NOT NULL,                            -- 学员ID
    contract_id INTEGER NOT NULL DEFAULT 0,                   -- 关联合同ID（0=散单退费）
    amount      REAL    NOT NULL,                             -- 申请退费金额
    lessons     INTEGER NOT NULL DEFAULT 0,                   -- 同时扣减的课时数
    pay_type    TEXT    NOT NULL DEFAULT '微信',              -- 退款方式
    reason      TEXT    NOT NULL DEFAULT '',                  -- 退费原因
    status      INTEGER NOT NULL DEFAULT 0,                   -- 0待审 1已退款 2已驳回 3已撤销
    apply_by    TEXT    NOT NULL DEFAULT '',                  -- 申请人
    apply_at    TEXT    NOT NULL,                             -- 申请时间
    audit_by    TEXT    NOT NULL DEFAULT '',                  -- 审批人
    audit_at    TEXT    NOT NULL DEFAULT '',                  -- 审批时间
    audit_note  TEXT    NOT NULL DEFAULT '',                  -- 审批意见
    finance_id  INTEGER NOT NULL DEFAULT 0,                   -- 通过后生成的财务记录ID
    created_at  TEXT    NOT NULL,                             -- 创建时间
    FOREIGN KEY (student_id) REFERENCES student(id)
    -- contract_id 不加外键：0 = 散单退费，SQLite 外键无法把 0 当空值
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

-- ============ 13. web_file 官网内容附件表 ============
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

-- ============ 14. message 在线留言表 ============
CREATE TABLE IF NOT EXISTS message (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,            -- 主键
    name       TEXT    NOT NULL,                             -- 留言人姓名
    phone      TEXT    NOT NULL,                             -- 联系电话
    content    TEXT    NOT NULL,                             -- 留言内容
    reply      TEXT    NOT NULL DEFAULT '',                 -- 后台回复
    is_read    INTEGER NOT NULL DEFAULT 0,                  -- 是否已处理：0未处理 1已处理
    created_at TEXT    NOT NULL                              -- 创建时间
);

-- ============ 15. trial_book 体验课预约表 ============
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

-- ============ 16. web_setting 网站基础信息配置表（键值对存储） ============
-- 存储站点名称、联系方式、SEO、备案号等可配置项
CREATE TABLE IF NOT EXISTS web_setting (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,          -- 主键
    skey        TEXT    NOT NULL UNIQUE,                    -- 配置键名
    sval        TEXT    NOT NULL DEFAULT '',                -- 配置值
    remark      TEXT    NOT NULL DEFAULT '',                 -- 字段说明
    updated_at  TEXT    NOT NULL                            -- 最后修改时间
);

-- ============ 17. coach_settle 教练课酬结算表 ============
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

-- ============ 18. schedule_template 批量排课模板表 ============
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

-- ============ 19. attendance 上课考勤签到表 ============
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

-- ============ 20. att_code_try 签到码尝试记录表 ============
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

-- ============ 21. contract_template 合同模板表 ============
-- 合同正文模板：正文用 {{变量}} 占位，发起合同时渲染成快照落 contract.content，此后改模板不影响已发起合同。
-- version 记录模板版本，老库启动时 lib/contract.php::contract_ensure_seed() 会自动升级内置模板。
CREATE TABLE IF NOT EXISTS contract_template (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    name       TEXT    NOT NULL,                            -- 模板名称（后台选择时显示）
    version    TEXT    NOT NULL DEFAULT 'v1',               -- 模板版本号（如 v1.2；自动升级时比对）
    content    TEXT    NOT NULL,                            -- 模板正文（支持 {{变量}} 占位）
    status     INTEGER NOT NULL DEFAULT 1,                  -- 状态：1启用 0停用
    created_at TEXT    NOT NULL,                            -- 创建时间
    updated_at TEXT    NOT NULL DEFAULT ''                  -- 最后修改时间
);

-- ============ 22. contract 培训合同表 ============
-- 一份合同一行：正文在发起时渲染成快照存 content；状态机 0待签署 → 1已签署待确认 → 2已生效，
-- 任一阶段可 → 3已作废，全程只改状态、不物理删除。含签名图与个人信息，
-- 刻意不纳入云端同步（sync_queue_table_list() 不含本表、也未挂变更捕获触发器）。
CREATE TABLE IF NOT EXISTS contract (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,        -- 主键
    no            TEXT    NOT NULL UNIQUE,                  -- 合同编号（HT+日期+序号，唯一）
    student_id    INTEGER NOT NULL,                         -- 签约学员ID
    template_id   INTEGER NOT NULL DEFAULT 0,               -- 使用的模板ID（0=模板已删，正文快照仍可查）
    title         TEXT    NOT NULL,                         -- 合同标题
    content       TEXT    NOT NULL,                         -- 正文快照（{{变量}} 渲染后的完整文本）
    amount        REAL    NOT NULL DEFAULT 0,               -- 合同总额（元）
    total_lesson  INTEGER NOT NULL DEFAULT 0,               -- 合同课时数
    unit_price    REAL    NOT NULL DEFAULT 0,               -- 课时单价（元/课时）
    status        INTEGER NOT NULL DEFAULT 0,               -- 状态：0待签署 1已签署待确认 2已生效 3已作废
    is_minor      INTEGER NOT NULL DEFAULT 0,               -- 是否未成年合同：1是（监护人代签）0否
    guardian_name     TEXT NOT NULL DEFAULT '',             -- 监护人姓名（仅未成年合同，成年合同留空）
    guardian_relation TEXT NOT NULL DEFAULT '',             -- 与学员关系（父亲/母亲等）
    guardian_phone    TEXT NOT NULL DEFAULT '',             -- 监护人手机号（签署时留档）
    token         TEXT    NOT NULL UNIQUE,                  -- 签署令牌（32位十六进制，签署页凭它免登录）
    expire_at     TEXT    NOT NULL DEFAULT '',              -- 签署截止日（当天23:59前有效，空=不限）
    sign_name     TEXT    NOT NULL DEFAULT '',              -- 签署人姓名（未成年合同记监护人）
    sign_image    TEXT    NOT NULL DEFAULT '',              -- 手写签名图路径 upload/sign/xxx.jpg（≤20KB）
    sign_ip       TEXT    NOT NULL DEFAULT '',              -- 签署来源IP
    sign_time     TEXT    NOT NULL DEFAULT '',              -- 签署时间
    content_hash  TEXT    NOT NULL DEFAULT '',              -- 正文指纹 sha256（存证：校验正文是否被改动）
    sign_ua       TEXT    NOT NULL DEFAULT '',              -- 签署设备 User-Agent（截 300 字）
    sign_snapshot TEXT    NOT NULL DEFAULT '',              -- 签署存证快照路径 upload/contract/ct_*.html
    confirm_by    TEXT    NOT NULL DEFAULT '',              -- 确认生效的操作人（管理员账号名）
    confirm_time  TEXT    NOT NULL DEFAULT '',              -- 确认生效时间
    agency_sign_name  TEXT NOT NULL DEFAULT '',             -- 甲方经办人姓名（合同须由经办人本人签名，非账号名）
    agency_sign_image TEXT NOT NULL DEFAULT '',             -- 甲方经办人手写签名图路径 upload/sign/agency_*.jpg（≤20KB）
    agency_sign_time  TEXT NOT NULL DEFAULT '',             -- 甲方经办人签名时间
    agency_sign_ip    TEXT NOT NULL DEFAULT '',             -- 甲方经办人签名来源IP（电子签名留痕）
    template_ver      TEXT NOT NULL DEFAULT '',             -- 发起时套用的模板版本（如 v1.5，便于核对条款依据）
    lesson_minutes    INTEGER NOT NULL DEFAULT 0,           -- 约定单课时长（分钟），排课与结算核对用
    start_date    TEXT    NOT NULL DEFAULT '',              -- 培训期限起（正文 {{start_date}}，续签按此顺延）
    end_date      TEXT    NOT NULL DEFAULT '',              -- 培训期限止
    void_reason   TEXT    NOT NULL DEFAULT '',              -- 作废原因
    remark        TEXT    NOT NULL DEFAULT '',              -- 备注（教练/场地等补充说明）
    created_by    TEXT    NOT NULL DEFAULT '',              -- 发起人（管理员账号名）
    created_at    TEXT    NOT NULL,                         -- 发起时间
    updated_at    TEXT    NOT NULL,                         -- 最后更新时间
    FOREIGN KEY (student_id) REFERENCES student(id)
);

-- ============ 23. login_guard 登录失败计数表 ============
-- 账号维度的登录限流：10 分钟内错 5 次锁 15 分钟、错满 10 次锁 60 分钟。
-- 落库而不是只写 session，清 Cookie / 换 IP 都绕不过；登录成功即清空。
CREATE TABLE IF NOT EXISTS login_guard (
    scope      TEXT    NOT NULL,                            -- 端：admin后台 / student学员 / coach教练 / parent家长
    account    TEXT    NOT NULL,                            -- 登录账号（后台用户名 / 手机号）
    fail_count INTEGER NOT NULL DEFAULT 0,                  -- 本窗口内的连续失败次数
    first_at   INTEGER NOT NULL DEFAULT 0,                  -- 本窗口首次失败时间（Unix 时间戳）
    lock_until INTEGER NOT NULL DEFAULT 0,                  -- 锁定到期时间（Unix 时间戳，0=未锁）
    PRIMARY KEY (scope, account)
);

-- ============ 24. sync_meta 同步元数据表 ============
-- ⚠️ 下列 sync_* 表存的是「同步状态」，不是业务数据。现有业务表一列都不加，
--    双向同步靠「行哈希 + 集合差」实现，线上库升级因此零风险。对应云端结构见 db/supabase_schema.sql。
-- 每张参与同步的表一行，记录最近一次推送/拉取时间与行数、云端与本地计数快照。
CREATE TABLE IF NOT EXISTS sync_meta (
    tbl          TEXT PRIMARY KEY,                          -- 本地表名
    sync_mode    TEXT    NOT NULL DEFAULT 'row',            -- row=逐行同步 count=只比总量
    last_push_at TEXT    NOT NULL DEFAULT '',               -- 最近一次成功推送时间
    last_pull_at TEXT    NOT NULL DEFAULT '',               -- 最近一次成功拉取时间
    pushed_rows  INTEGER NOT NULL DEFAULT 0,                -- 最近一次推送行数
    pulled_rows  INTEGER NOT NULL DEFAULT 0,                -- 最近一次拉取行数
    cloud_cnt    INTEGER NOT NULL DEFAULT 0,                -- 云端行数（快照）
    local_cnt    INTEGER NOT NULL DEFAULT 0,                -- 本地行数（快照）
    checksum     TEXT    NOT NULL DEFAULT '',               -- 本地整表校验和
    updated_at   TEXT    NOT NULL DEFAULT ''                -- 本行更新时间
);

-- ============ 25. sync_log 同步执行日志表 ============
-- 每次推送/拉取/快照/冲突处理一行，后台「同步设置」页据此展示历史与失败原因。
CREATE TABLE IF NOT EXISTS sync_log (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    direction  TEXT    NOT NULL,                            -- 方向：push/pull/bidirectional/snapshot/guard
    started_at TEXT    NOT NULL,                            -- 开始时间
    ended_at   TEXT    NOT NULL DEFAULT '',                 -- 结束时间
    ok         INTEGER NOT NULL DEFAULT 0,                  -- 结果：1成功 0失败
    pushed     INTEGER NOT NULL DEFAULT 0,                  -- 本次推送行数
    pulled     INTEGER NOT NULL DEFAULT 0,                  -- 本次拉取行数
    conflicts  INTEGER NOT NULL DEFAULT 0,                  -- 本次发现的冲突数
    detail     TEXT    NOT NULL DEFAULT ''                  -- 摘要（JSON 或人话说明，失败原因写这里）
);

-- ============ 26. sync_conflict 同步冲突记录表 ============
-- 同一行本地与云端都改过时落一行，保留两侧快照供人工裁决；tbl+rid 唯一，同一行只留最新一次冲突。
CREATE TABLE IF NOT EXISTS sync_conflict (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    tbl        TEXT    NOT NULL,                            -- 冲突所在表
    rid        INTEGER NOT NULL,                            -- 冲突行 id
    uid        TEXT    NOT NULL DEFAULT '',                 -- 云端 _uid（便于在云端定位）
    local_json TEXT    NOT NULL DEFAULT '',                 -- 本地侧行快照（JSON）
    cloud_json TEXT    NOT NULL DEFAULT '',                 -- 云端侧行快照（JSON）
    local_time TEXT    NOT NULL DEFAULT '',                 -- 本地侧最后修改时间
    cloud_time TEXT    NOT NULL DEFAULT '',                 -- 云端侧最后修改时间
    resolution TEXT    NOT NULL DEFAULT 'pending',           -- 裁决：pending待处理/local_win本地胜/cloud_win云端胜/manual人工
    created_at TEXT    NOT NULL,                            -- 发现冲突时间
    UNIQUE (tbl, rid)
);

-- ============ 27. sync_queue 实时变更队列表 ============
-- 与 config.php::sync_queue_ddl() 是同一份内容的两个真源，改一处必须同步另一处。
-- 业务表一写，SQLite 就把「哪张表哪一行发生了什么」记进本表，
-- 由 lib/sync.php::sync_flush_queue() 按表批量推到 Supabase，实现近实时同步。
CREATE TABLE IF NOT EXISTS sync_queue (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,           -- 主键
    tbl        TEXT    NOT NULL,                            -- 本地表名
    rid        INTEGER NOT NULL,                            -- 行 id
    op         TEXT    NOT NULL DEFAULT 'set',              -- 操作：set=新增或修改 del=已删除
    created_at TEXT    NOT NULL DEFAULT '',                 -- 入队时间（北京时间）
    tries      INTEGER NOT NULL DEFAULT 0,                  -- 推送失败重试次数
    last_err   TEXT    NOT NULL DEFAULT '',                 -- 最近一次失败原因
    UNIQUE (tbl, rid)                                        -- 同一行只留一条（UPSERT 覆盖）
);

-- ============ 28. sync_suppress 同步抑制标记表 ============
-- 同步把云端数据回写本地时，先往这里插一行（同一事务内），让捕获触发器闭嘴，
-- 避免「刚拉下来的数据立刻又推回云端」。tbl='*' 抑制所有表，也可只写具体表名。
-- ⚠️ 必须是主库常驻表，不能是 TEMP 表：SQLite 禁止触发器引用 temp 库的对象，
--    建在 TEMP 会让下面 48 个触发器全部求值失败、业务写入统统回滚。
CREATE TABLE IF NOT EXISTS sync_suppress (
    tbl  TEXT PRIMARY KEY,                                   -- 被抑制的表名（* = 全部）
    ts   TEXT NOT NULL DEFAULT ''                            -- 抑制写入时间
);

-- ============ 索引（关联字段建立索引） ============
-- 注意：本段位于全部 CREATE TABLE 之后，含 contract / sync_* 等后建表的索引。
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
CREATE INDEX IF NOT EXISTS idx_refund_status     ON refund_apply(status, created_at);
CREATE INDEX IF NOT EXISTS idx_refund_student    ON refund_apply(student_id);
CREATE INDEX IF NOT EXISTS idx_refund_contract   ON refund_apply(contract_id);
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
CREATE INDEX IF NOT EXISTS idx_sync_log_time  ON sync_log(started_at);
CREATE INDEX IF NOT EXISTS idx_sync_queue_tbl ON sync_queue(tbl);

-- ============ 性能/安全补充索引（2026-12-10 补）============
-- 组合索引按「最常见的筛选+排序」建，避免全表扫描；与 config.php::schema_core_ddl() 一一对应。
CREATE INDEX IF NOT EXISTS idx_contract_stu_status ON contract(student_id, status);
CREATE INDEX IF NOT EXISTS idx_finance_contract ON finance(contract_id);
CREATE INDEX IF NOT EXISTS idx_finance_created ON finance(created_at);
CREATE INDEX IF NOT EXISTS idx_notice_stu_read ON notice_user(student_id, is_read);
CREATE INDEX IF NOT EXISTS idx_log_created ON lesson_log(created_at);

-- ============ 触发器：实时同步变更捕获（写入 sync_queue） ============
CREATE TRIGGER IF NOT EXISTS tr_syncq_student_ins
AFTER INSERT ON student
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'student')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('student', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_student_upd
AFTER UPDATE ON student
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'student')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('student', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_student_del
AFTER DELETE ON student
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'student')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('student', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_coach_ins
AFTER INSERT ON coach
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'coach')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('coach', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_coach_upd
AFTER UPDATE ON coach
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'coach')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('coach', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_coach_del
AFTER DELETE ON coach
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'coach')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('coach', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_court_ins
AFTER INSERT ON court
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'court')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('court', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_court_upd
AFTER UPDATE ON court
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'court')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('court', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_court_del
AFTER DELETE ON court
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'court')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('court', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_course_ins
AFTER INSERT ON course
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'course')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('course', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_course_upd
AFTER UPDATE ON course
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'course')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('course', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_course_del
AFTER DELETE ON course
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'course')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('course', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_schedule_ins
AFTER INSERT ON schedule
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'schedule')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('schedule', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_schedule_upd
AFTER UPDATE ON schedule
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'schedule')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('schedule', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_schedule_del
AFTER DELETE ON schedule
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'schedule')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('schedule', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_leave_apply_ins
AFTER INSERT ON leave_apply
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'leave_apply')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('leave_apply', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_leave_apply_upd
AFTER UPDATE ON leave_apply
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'leave_apply')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('leave_apply', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_leave_apply_del
AFTER DELETE ON leave_apply
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'leave_apply')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('leave_apply', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_notice_user_ins
AFTER INSERT ON notice_user
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'notice_user')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('notice_user', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_notice_user_upd
AFTER UPDATE ON notice_user
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'notice_user')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('notice_user', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_notice_user_del
AFTER DELETE ON notice_user
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'notice_user')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('notice_user', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_trial_book_ins
AFTER INSERT ON trial_book
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'trial_book')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('trial_book', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_trial_book_upd
AFTER UPDATE ON trial_book
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'trial_book')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('trial_book', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_trial_book_del
AFTER DELETE ON trial_book
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'trial_book')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('trial_book', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_content_ins
AFTER INSERT ON web_content
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_content')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_content', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_content_upd
AFTER UPDATE ON web_content
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_content')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_content', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_content_del
AFTER DELETE ON web_content
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_content')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_content', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_file_ins
AFTER INSERT ON web_file
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_file')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_file', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_file_upd
AFTER UPDATE ON web_file
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_file')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_file', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_file_del
AFTER DELETE ON web_file
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_file')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_file', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_setting_ins
AFTER INSERT ON web_setting
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_setting')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_setting', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_setting_upd
AFTER UPDATE ON web_setting
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_setting')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_setting', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_web_setting_del
AFTER DELETE ON web_setting
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'web_setting')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('web_setting', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_coach_settle_ins
AFTER INSERT ON coach_settle
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'coach_settle')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('coach_settle', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_coach_settle_upd
AFTER UPDATE ON coach_settle
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'coach_settle')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('coach_settle', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_coach_settle_del
AFTER DELETE ON coach_settle
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'coach_settle')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('coach_settle', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_schedule_template_ins
AFTER INSERT ON schedule_template
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'schedule_template')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('schedule_template', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_schedule_template_upd
AFTER UPDATE ON schedule_template
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'schedule_template')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('schedule_template', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_schedule_template_del
AFTER DELETE ON schedule_template
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'schedule_template')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('schedule_template', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_attendance_ins
AFTER INSERT ON attendance
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'attendance')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('attendance', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_attendance_upd
AFTER UPDATE ON attendance
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'attendance')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('attendance', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_attendance_del
AFTER DELETE ON attendance
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'attendance')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('attendance', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_users_ins
AFTER INSERT ON users
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'users')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('users', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_users_upd
AFTER UPDATE ON users
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'users')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('users', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_users_del
AFTER DELETE ON users
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'users')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('users', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_message_ins
AFTER INSERT ON message
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'message')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('message', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_message_upd
AFTER UPDATE ON message
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'message')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('message', NEW.id, 'set', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

CREATE TRIGGER IF NOT EXISTS tr_syncq_message_del
AFTER DELETE ON message
WHEN NOT EXISTS (SELECT 1 FROM sync_suppress WHERE tbl = '*' OR tbl = 'message')
BEGIN
    INSERT INTO sync_queue(tbl, rid, op, created_at) VALUES ('message', OLD.id, 'del', datetime('now','+8 hours'))
    ON CONFLICT(tbl, rid) DO UPDATE SET op = excluded.op, created_at = excluded.created_at, tries = 0, last_err = '';
END;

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

-- ============ 触发器：排课双写字段（CSV 首值）自动对齐 ============
-- student_id / coach_id 只是 student_ids / coach_ids 的首值副本（兼容旧的单值关联查询）。
-- 页面代码一旦漏写就会与 CSV 不一致，这里在写入后统一按首值纠正。
CREATE TRIGGER IF NOT EXISTS tr_schedule_first_ins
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
END;

CREATE TRIGGER IF NOT EXISTS tr_schedule_first_upd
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
END;

-- ============ 依赖「后加列」的索引（务必放在文件最后） ============
-- 老库执行本文件时，schedule.template_id 这一步还不存在（列由 config.php 的
-- ensure_schema 在 exec 之后 ALTER 补上）。若把该索引写在中间，多语句 exec 会在
-- 这一句报错并中断，导致后面的触发器全部建不出来。放在最后可把影响限制在索引本身，
-- 且 ensure_schema 会在补列后重新补建该索引。
CREATE INDEX IF NOT EXISTS idx_schedule_tpl      ON schedule(template_id);
-- lesson_log.contract_id 同样是后加列：合同页按合同汇总「已消耗课时」要用
CREATE INDEX IF NOT EXISTS idx_lesson_contract   ON lesson_log(contract_id);

-- ============ 20. tax_setting 税务参数表 ============
-- 键值对存储，便于政策调整时只改参数、不改代码。
-- 所有税率均可在后台「税务申报」页面维护，默认值仅代表录入时的现行政策。
CREATE TABLE IF NOT EXISTS tax_setting (
    skey        TEXT PRIMARY KEY,                             -- 参数键名
    sval        TEXT NOT NULL DEFAULT '',                     -- 参数值（文本，读取时按类型转换）
    updated_at  TEXT NOT NULL DEFAULT ''                      -- 最后修改时间
);

-- ============ 21. tax_return 纳税申报台账表 ============
-- 每个申报期（月/季）一条记录；(period_type, period) 唯一，重复保存即更新。
-- 金额类字段全部保留 2 位小数；税率按百分数存储（如 6 表示 6%）。
CREATE TABLE IF NOT EXISTS tax_return (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,        -- 主键
    period_type     TEXT    NOT NULL DEFAULT 'month',         -- 申报周期：month=按月 / quarter=按季
    period          TEXT    NOT NULL,                         -- 所属期：2026-10 或 2026-Q4
    taxpayer_type   TEXT    NOT NULL DEFAULT 'small',         -- 纳税人类型快照：small=小规模 / general=一般
    pay_total       REAL    NOT NULL DEFAULT 0,               -- 当期缴费（含税）
    refund_total    REAL    NOT NULL DEFAULT 0,               -- 当期退费（含税，正数）
    net_revenue     REAL    NOT NULL DEFAULT 0,               -- 净收入（含税）= 缴费 - 退费
    sales_ex_tax    REAL    NOT NULL DEFAULT 0,               -- 不含税销售额
    vat_rate        REAL    NOT NULL DEFAULT 0,               -- 适用征收率/税率（%）
    vat_output      REAL    NOT NULL DEFAULT 0,               -- 销项税额/应纳税额（免税前）
    input_tax       REAL    NOT NULL DEFAULT 0,               -- 本期进项税额（一般纳税人手工录入）
    carry_in        REAL    NOT NULL DEFAULT 0,               -- 上期留抵税额
    vat_payable     REAL    NOT NULL DEFAULT 0,               -- 本期应纳增值税
    carry_out       REAL    NOT NULL DEFAULT 0,               -- 期末留抵结转下期
    vat_exempt      INTEGER NOT NULL DEFAULT 0,               -- 是否享受小规模免税：0否 1是
    city_tax        REAL    NOT NULL DEFAULT 0,               -- 城市维护建设税
    edu_tax         REAL    NOT NULL DEFAULT 0,               -- 教育费附加
    local_edu_tax   REAL    NOT NULL DEFAULT 0,               -- 地方教育附加
    surtax_amount   REAL    NOT NULL DEFAULT 0,               -- 附加税费合计（已含减半优惠）
    surtax_halve    INTEGER NOT NULL DEFAULT 0,               -- 是否适用「六税两费」减半：0否 1是
    cit_mode        TEXT    NOT NULL DEFAULT 'revenue',       -- 企业所得税方式：none/revenue/profit
    cit_taxable     REAL    NOT NULL DEFAULT 0,               -- 应纳税所得额（测算）
    cit_rate        REAL    NOT NULL DEFAULT 0,               -- 企业所得税实际税负（%）
    cit_amount      REAL    NOT NULL DEFAULT 0,               -- 企业所得税（季度预缴测算）
    total_tax       REAL    NOT NULL DEFAULT 0,               -- 本期税费合计
    status          INTEGER NOT NULL DEFAULT 0,               -- 状态：0未申报 1已申报 2已缴款
    declare_no      TEXT    NOT NULL DEFAULT '',              -- 申报流水号/税票号
    paid_at         TEXT    NOT NULL DEFAULT '',              -- 缴款日期
    remark          TEXT    NOT NULL DEFAULT '',              -- 备注
    created_by      TEXT    NOT NULL DEFAULT '',              -- 创建人
    created_at      TEXT    NOT NULL DEFAULT '',              -- 创建时间
    updated_at      TEXT    NOT NULL DEFAULT ''               -- 最后更新时间
);

-- 申报台账唯一约束：同一周期同一所属期只允许一条，重复保存走 UPSERT
CREATE UNIQUE INDEX IF NOT EXISTS idx_tax_return_uniq ON tax_return(period_type, period);
-- 按所属期倒序展示台账
CREATE INDEX IF NOT EXISTS idx_tax_return_period ON tax_return(period);
-- 按状态筛选（未申报/已申报/已缴款）
CREATE INDEX IF NOT EXISTS idx_tax_return_status ON tax_return(status);

-- ============ 外键列索引补齐（2026-12-13）============
-- 这几列有外键但没索引：删课程/场地/学员/教练时 SQLite 要全表扫子表做引用检查。
-- 与 lib/schema.php 中的同名索引保持一致（两处都要改，否则新建库与升级库结构不一致）。
CREATE INDEX IF NOT EXISTS idx_trial_course ON trial_book(course_id);
CREATE INDEX IF NOT EXISTS idx_tpl_course ON schedule_template(course_id);
CREATE INDEX IF NOT EXISTS idx_tpl_court ON schedule_template(court_id);
CREATE INDEX IF NOT EXISTS idx_tpl_student ON schedule_template(student_id);
CREATE INDEX IF NOT EXISTS idx_tpl_coach ON schedule_template(coach_id);
-- 合同到期提醒按「状态 + 到期时间」筛，合成索引可整段走范围扫描
CREATE INDEX IF NOT EXISTS idx_contract_status_expire ON contract(status, expire_at);
-- 合同列表的「按状态筛」「按学员查合同」，与线上库保持一致（否则新装站点会退化成全表扫描）
CREATE INDEX IF NOT EXISTS idx_contract_status  ON contract(status);
CREATE INDEX IF NOT EXISTS idx_contract_student ON contract(student_id);
