# 培训管理系统 php-px

> 一套面向培训机构的全栈管理系统，覆盖官网展示、学员管理、排课签到、课时流水、财务结算、经营报表等完整业务链路。

- **版本**：v1.0.0
- **技术栈**：原生 PHP 8.3 + SQLite（PDO）+ 原生 HTML/CSS/JS
- **部署环境**：Apache 虚拟主机（兼容 2.2 / 2.4 + PHP-FPM）
- **时区**：Asia/Shanghai
- **设计原则**：零前端框架、零第三方 CDN、零图标库，纯手写代码

---

## 目录

- [功能特性](#功能特性)
- [技术架构](#技术架构)
- [目录结构](#目录结构)
- [数据库设计](#数据库设计)
- [快速开始](#快速开始)
- [三端功能说明](#三端功能说明)
- [核心业务规则](#核心业务规则)
- [安全设计](#安全设计)
- [部署与配置](#部署与配置)
- [常见问题](#常见问题)
- [许可证](#许可证)

---

## 功能特性

### 前台官网
- 轮播图（点击弹窗展示详情，不直接跳转）、机构简介、最新公告（弹窗+附件下载）
- 课程中心、教练团队、场地介绍、新闻公告
- 体验课预约、在线咨询留言
- 课程/教练详情弹窗（AJAX 加载）、预约二维码本地生成

### 管理员后台（18+ 模块）
- **仪表盘**：今日排课、本月新增学员、本月收入、待审请假、流失预警、收入趋势图
- **教练管理**：档案（性别/生日/级别/任职类型）、课时费单价、登录账号、状态
- **学员管理**：档案、剩余课时、缴费/课时/排课明细、增删改查
- **课程管理** / **场地管理**（含维护时段）
- **排课管理**：单节排课、批量排课模板、多教练/多学员、冲突检测
- **请假审核**：学员级请假（多人班级中某人请假不影响他人）
- **财务管理**：缴费/退费录入、按月份/学员筛选
- **课酬结算**：按教练按月结算，课时数 × 单价
- **课时流水**：所有课时变动的唯一凭证（增/扣明细）
- **经营报表**：收入趋势、出勤率、教练课时量、课程热度、收款方式
- **流失预警**：课时不足 / 长期未到课学员自动预警
- **内容配置**：轮播图、公告、机构简介（支持 HTML 富文本）
- **基础信息**：站点名称、联系方式、备案号等
- **留言管理** / **体验预约** / **操作日志** / **数据库备份** / **数据库管理**

### 教练端
- 我的排课、我的学员、签到点名、学员请假审核、个人资料
- 点名台：扫码签到二维码、6 位签到码、逐人标记出勤/迟到/缺席、一键全员出勤
- 按每节课设定签到方式（二维码 / 签到码 / 两者均可）和是否允许一键签到

### 学员端
- 扫一扫签到（摄像头实时取景 / 拍照识别 / 相册选图，三条链路互为兜底）
- 手动输入签到码
- 我的课表、缴费记录、站内通知（未读红点）、个人资料
- 请假申请

---

## 技术架构

```
┌─────────────────────────────────────────────────────┐
│                    浏览器（原生 HTML/CSS/JS）          │
│   QR 本地生成(qrcode.js) · 本地解码(jsQR.js)          │
└─────────────────────────────────────────────────────┘
                         │ HTTP
┌─────────────────────────────────────────────────────┐
│              Apache 虚拟主机 + PHP 8.3                │
│  .htaccess（伪静态/HTTPS/敏感文件拦截）                │
├─────────────────────────────────────────────────────┤
│  config.php（全局配置/PDO 连接/CSRF/自修复）           │
│  auth.php（三端会话 + 权限校验）                       │
│  lib/（validator / error / attendance / chart …）    │
├─────────────────────────────────────────────────────┤
│              SQLite（WAL + 外键 + 触发器）             │
│              db/badminton.db                          │
└─────────────────────────────────────────────────────┘
```

**核心设计决策**：

| 维度 | 选择 | 说明 |
|------|------|------|
| 后端 | 原生 PHP 8.3 | 不依赖 Composer / 框架，单文件部署 |
| 数据库 | SQLite + PDO | 单文件数据库，虚拟主机免运维 |
| 前端 | 原生 HTML/CSS/JS | 零框架、零 CDN、零图标库 |
| 布局 | Table 方形极简 | `display:table` 实现左右分栏，移动端自适应 |
| 时区 | Asia/Shanghai | PHP 层统一设置，数据库存本地时间 |
| 二维码 | 本地生成 + 本地解码 | `qrcode.js` 生成、`jsQR.js` 解码，全程离线 |
| 图片 | GD 压缩 ≤ 20KB | 上传自动压缩，统一转 JPEG |

---

## 目录结构

```
php-px/
├── .htaccess                  # 根目录伪静态 + HTTPS + 敏感文件拦截
├── config.php                 # 全局配置（版本号、PDO、CSRF、自修复、工具函数）
├── auth.php                   # 三端登录态与权限校验
├── index.php                  # 前台首页
├── header.php / footer.php    # 前台公共头尾
├── course.php                 # 课程中心
├── coach.php                  # 教练团队
├── court.php                  # 场地介绍
├── news.php                   # 新闻公告
├── contact.php                # 联系我们
├── message.php                # 在线咨询
├── trial_book.php             # 体验课预约
├── student_login.php          # 学员登录
├── coach_login.php            # 教练登录
├── ajax_get_course.php        # 课程详情 AJAX
├── ajax_get_coach.php         # 教练详情 AJAX
├── web_file.php               # 附件下载（鉴权）
├── contract_sign.php          # 合同在线签署页（凭令牌，免登录）
├── contract_sign_do.php       # 合同签署提交（手写签名 + 状态流转 + 存证快照）
├── parent_login.php           # 家长端登录（监护人手机 + 学员手机）
├── parent_login_do.php        # 家长端登录处理
│
├── parent/                    # 家长端（只读 + 可签合同）
│   ├── header.php / footer.php
│   ├── index.php              # 孩子概览（课时/待签合同/近期课表/未读通知）
│   ├── schedule.php           # 按月课表 + 出勤
│   ├── contract.php           # 全部合同 + 待签二维码
│   ├── notice.php             # 站内通知
│   └── logout.php
│
├── admin/                     # 管理员后台
│   ├── header.php / footer.php
│   ├── login.php              # 登录
│   ├── index.php              # 仪表盘
│   ├── coach.php              # 教练管理
│   ├── student.php            # 学员管理
│   ├── course.php             # 课程管理
│   ├── court.php              # 场地管理
│   ├── schedule.php           # 排课管理
│   ├── schedule_template.php  # 排课模板（批量排课）
│   ├── leave.php              # 请假审核
│   ├── contract.php           # 合同管理（列表/筛选/复制签署链接）
│   ├── contract_edit.php      # 发起签约（选学员+模板+金额联动+正文预览）
│   ├── contract_do.php        # 合同操作（发起/确认生效/作废）
│   ├── contract_view.php      # 合同详情与打印
│   ├── contract_snapshot.php  # 签署存证快照查看（鉴权，替代直接访问 upload）
│   ├── contract_template.php  # 合同模板列表/编辑
│   ├── contract_template_do.php # 模板保存/启停
│   ├── finance.php            # 财务管理
│   ├── coach_settle.php       # 课酬结算
│   ├── lesson_log.php         # 课时流水
│   ├── report.php             # 经营报表
│   ├── alert.php              # 流失预警
│   ├── operation_log.php      # 操作日志
│   ├── site_config.php        # 基础信息配置
│   ├── web_config.php         # 内容配置（轮播/公告/简介）
│   ├── message_admin.php      # 留言管理
│   ├── trial_admin.php        # 体验预约管理
│   ├── backup.php             # 数据库备份
│   ├── mail.php               # 邮件通知（发信通道 / 业务通知 / 发信日志 三个页签）
│   ├── mail_do.php            # 邮件通知的保存、测试发信、开关、清空日志
│   └── db_admin.php           # 数据库管理（表结构/数据/备份还原/安全设置）
│       ├── db_admin_lib.php   # 表清单/字典解析/校验等底层
│       └── db_admin_meta.php  # 表与字段中文备注的人工覆盖（表字典）
│
├── coach/                     # 教练端
│   ├── header.php / footer.php
│   ├── index.php              # 中心首页
│   ├── my_schedule.php        # 我的排课
│   ├── attendance.php         # 签到点名台
│   ├── my_students.php        # 我的学员
│   ├── leave.php              # 学员请假审核
│   └── profile.php            # 个人资料
│
├── student/                   # 学员端
│   ├── header.php / footer.php
│   ├── index.php              # 中心首页
│   ├── scan.php               # 扫一扫签到
│   ├── sign_in.php            # 签到处理
│   ├── my_schedule.php        # 我的课表
│   ├── my_finance.php         # 缴费记录
│   ├── my_contract.php        # 我的合同（在线查看/签署）
│   ├── my_notice.php          # 站内通知
│   └── profile.php            # 个人资料
│
├── db/                        # 数据库目录（禁止 HTTP 访问）
│   ├── .htaccess              # Require all denied
│   ├── badminton.db           # SQLite 数据库文件
│   ├── init.sql               # 建表脚本（含中文注释）
│   └── init.php               # 初始化脚本
│
├── logs/                      # 运行日志目录（禁止 HTTP 访问，与 db/ 分开）
│   ├── .htaccess              # Require all denied（另拦 *.log）
│   ├── mail.log               # 发信记录（JSON 行，收件人/主题/通道/失败原因）
│   ├── maintain.log           # 定时维护（ANALYZE / 备份轮转）日志
│   ├── contract_alert.log     # 合同到期 / 课时不足提醒扫描日志
│   └── php_error.log          # PHP 运行错误日志（config.php 里 ini_set('error_log')）
│
├── lib/                       # PHP 库（禁止 HTTP 访问）
│   ├── .htaccess              # Require all denied
│   ├── validator.php          # 统一输入校验器（v_* 纯函数）
│   ├── error.php              # 统一消息/错误出口
│   ├── attendance.php         # 签到考勤业务
│   ├── chart.php              # SVG 图表（折线/柱状）
│   ├── profile.php            # 人员档案函数（性别/年龄/级别）
│   ├── qr.php                 # 二维码生成封装
│   ├── leave_audit.php        # 请假审核逻辑
│   ├── schedule_guard.php     # 排课冲突检测
│   ├── contract.php           # 合同业务（编号/大写金额/模板渲染/签名图压缩/存证/提醒扫描）
│   ├── paginate.php           # 通用分页（page_ctx / pager_html）
│   ├── mail.php               # 统一发信层（SMTP Hub API 优先 + 本地 SMTP 容灾）
│   └── qrcode/                # 二维码底层库（Kazuhiko Arase, MIT）
│
├── static/                    # 静态资源
│   ├── css/common.css         # 全局样式
│   └── js/
│       ├── qrcode.js          # 二维码生成（前端）
│       ├── jsQR.js            # 二维码解码（前端）
│       ├── qr.js              # 二维码弹窗封装
│       ├── scan.js            # 摄像头扫码 + 拍照识别
│       └── profile.js         # 个人资料交互
│
└── upload/                    # 上传目录（禁止执行 PHP）
    ├── .htaccess              # 仅允许图片，拒绝所有脚本
    ├── files/                 # 附件文件
    ├── sign/                  # 合同手写签名图（JPEG ≤ 20KB，按需创建）
    └── contract/              # 签署存证快照（只读 HTML，按需创建）
```

---

## 数据库设计

### 概览
- **数据库类型**：SQLite
- **连接方式**：PDO 预编译
- **关键 PRAGMA**：`journal_mode = WAL`、`foreign_keys = ON`
- **数据库文件**：`db/badminton.db`
- **建表脚本**：`db/init.sql`（PHP 层 `config.php` 内置 `schema_core_ddl()` 自修复副本）

### 数据表清单（28 张）

| 表名 | 说明 |
|------|------|
| `users` | 管理员账号（username / password_hash / realname / status） |
| `student` | 学员（name / phone / password / remain_lesson / gender / birthday / level / guardian_name + guardian_relation + guardian_phone 仅未成年用） |
| `coach` | 教练（name / avatar / intro / skill / phone / password / hour_rate / job_type） |
| `court` | 场地（name / type / status / 维护时段） |
| `course` | 课程（name / type / price / desc） |
| `schedule` | 排课（学员/教练/场地/课程/时段/状态/签到方式） |
| `lesson_log` | 课时流水（课时变动唯一凭证，触发器同步 remain_lesson） |
| `finance` | 财务流水（缴费/退费/金额/支付方式 / contract_id 关联合同 / lessons 抵扣课时） |
| `leave_apply` | 请假申请（学员/排课/原因/审核状态） |
| `notice_user` | 学员站内通知 |
| `operation_log` | 操作日志（管理员操作审计） |
| `web_content` | 官网内容（轮播/公告/简介，支持 HTML） |
| `web_file` | 内容附件（归属 web_content，只能经 `web_file.php` 鉴权下载） |
| `message` | 访客留言 |
| `trial_book` | 体验课预约 |
| `web_setting` | 站点配置键值对 |
| `coach_settle` | 教练课酬结算单（教练+月唯一） |
| `schedule_template` | 排课模板（批量排课用） |
| `attendance` | 考勤记录（排课+学员唯一） |
| `att_code_try` | 签到码失败计数（防爆破，排课+学员唯一） |
| `contract_template` | 合同模板（name / version / content / status，默认 v1.2） |
| `contract` | 培训合同（no / token 双唯一；正文快照；is_minor + 监护人三项；签名图 / IP / UA / 正文指纹 / 存证快照；状态 0-3） |
| `login_guard` | 登录失败计数（scope+账号唯一，四端共用，账号维度限流） |
| `sync_meta` | 云端同步元数据（每张参与同步的表一行：推送/拉取时间、行数、校验和） |
| `sync_log` | 同步执行日志（方向 / 结果 / 行数 / 冲突数 / 失败原因） |
| `sync_conflict` | 同步冲突记录（本地与云端两侧快照 + 裁决结果，表+行唯一） |
| `sync_queue` | 实时变更队列（触发器写入，按表批量推送；表+行唯一只留最新一条） |
| `sync_suppress` | 同步抑制标记（云端回写本地时阻止再次入队，必须是常驻表） |

> `sync_*` 五张是**同步状态表**，不是业务数据；`contract` / `contract_template` 含签名图与个人信息，**刻意不参与云端同步**。

### 表字典（后台「数据库管理 → 表清单」的中文备注）

- **双数据源**：表的中文名、业务说明、字段备注默认**自动解析 `db/init.sql`** 的注释，只有需要覆盖或补充时才写 `admin/db_admin_meta.php`（字段级备注优先取这里）。
- **写注释的硬规则**：每张表必须独享一个分块头 `-- ============ N. 表名 中文名 ============`，且一个分块里**只放一张 `CREATE TABLE`**——解析器按分块取第一条建表语句，两表挤在一个分块里，后一张就会显示「未登记中文名」（`web_file` 曾因此漏登记）。
- **字段备注**：写在列定义行尾 `-- 说明`，解析到建表语句的 `);` 为止；表说明写在分块头之后、`CREATE TABLE` 之前，只认 `--` 开头的行且会跳过含 `=` 的分隔线。
- **缺什么页面直接告诉你**：表清单页会统计「未登记中文名的表」和字段备注覆盖率，按提示补注释即可，不用逐个点开核对。
- **联动提示**：`admin/db_admin_lib.php::dbm_tbl_modules()` 维护「这张表被改了去哪里核对」的映射，合同、登录防护、同步队列表都已挂到对应后台页面。
- **建表顺序**：`init.sql` 的索引段**必须放在全部 `CREATE TABLE` 之后**（早期 `idx_contract_*` 写在 `contract` 建表之前，全新部署时会静默失败，现已修正并验证：空库执行 116 条语句、0 失败、28 表 36 索引 52 触发器）。

### 核心设计约束

1. **课时只能通过 `lesson_log` 流水计算**：`student.remain_lesson` 是缓存值，由 4 个触发器（`tr_lesson_log_insert/delete/update`、`tr_student_update`）自动回算，**禁止直接 UPDATE**。
2. **考勤不影响课时**：`attendance` 只记录到课状态，课时扣减由「标记已上完」触发 `lesson_log`。
3. **外键启用**：所有关联表均设 `FOREIGN KEY`，`PRAGMA foreign_keys = ON`。
4. **唯一约束**：`coach_settle(coach_id, month)`、`attendance(schedule_id, student_id)`、`att_code_try(schedule_id, student_id)`、`contract(no)`、`contract(token)`、`login_guard(scope, account)`、`sync_queue(tbl, rid)`、`sync_conflict(tbl, rid)`、`sync_suppress(tbl)`。
5. **合同不进云端同步**：`contract` / `contract_template` 含签名图与个人信息，刻意不纳入 `sync_queue_table_list()`，也未挂变更捕获触发器，只留本地库。
6. **两份真源必须同步**：`db/init.sql` 与 `config.php::schema_core_ddl()`（另有 `sync_queue_ddl()`）是同一份结构的两个真源，加表/加列/加索引两边都要改；`CREATE TABLE IF NOT EXISTS` **不会给老库补列**，新列还必须同时加进 `config.php` 的 `$need` 数组才会触发 `ensure_schema()` 自动补列。

---

## 快速开始

### 环境要求
- PHP ≥ 8.3（需开启 `pdo_sqlite`、`gd`、`fileinfo` 扩展）
- Apache 2.2 / 2.4（需启用 `mod_rewrite`、`mod_authz_core`）
- 浏览器：Chrome / Edge / Safari / 微信内置浏览器

### 本地运行

```bash
# 克隆项目
git clone https://gitee.com/BD8EFG/php-px.git
cd php-px

# 方式一：PHP 内置服务器（仅本地调试，不支持 .htaccess）
php -S 127.0.0.1:8000
```

### 部署到 Apache 虚拟主机

1. 将项目文件上传到虚拟主机网站根目录（或子目录）。
2. 确保 `db/`、`upload/` 目录对 PHP 进程可写。
3. 确认 Apache 已启用 `mod_rewrite`（`.htaccess` 伪静态依赖）。
4. 浏览器访问站点首页，系统会自动：
   - 创建 `db/badminton.db`
   - 执行建表脚本 `db/init.sql`
   - 插入默认管理员和站点配置

### 默认账号

| 角色 | 账号 | 密码 |
|------|------|------|
| 管理员 | `admin` | `admin123` |
| 学员 | 由管理员在「学员管理」中创建（手机号为账号） | 管理员设置初始密码 |
| 教练 | 由管理员在「教练管理」中创建（手机号为账号） | 管理员设置初始密码 |

> ⚠️ 部署后请立即修改管理员默认密码。

---

## 三端功能说明

### 管理员后台 `admin/`

| 模块 | 核心功能 |
|------|----------|
| 仪表盘 | 统计卡片（可点击跳转明细）、收入趋势 SVG 图、最近动态 |
| 教练管理 | 增删改查、课时费单价、登录账号密码、任职类型（专职/兼职） |
| 学员管理 | 增删改查、档案（性别/生日/级别）、剩余课时自动计算 |
| 课程管理 | 课程类型（私教/小班/大班）、价格、介绍 |
| 场地管理 | 场地类型、维护时段（冲突检测） |
| 排课管理 | 单节排课、批量模板排课、多教练/多学员、冲突检测、签到方式设定 |
| 排课模板 | 按星期批量生成排课，模板+日期幂等去重 |
| 请假审核 | 待审/通过/驳回，学员级请假不影响同班其他学员 |
| 合同管理 | 发起签约（选学员+模板，金额与课时自动带入正文）、状态流转（待签/待确认/已生效/已作废）、复制签署链接、确认生效、作废、合同详情打印 |
| 合同模板 | 模板增改与启停，正文支持 `{{变量}}` 占位，内置合规默认模板 |
| 财务管理 | 缴费/退费、支付方式、按月/学员筛选 |
| 课酬结算 | 按月生成结算单（课时数 × 单价），状态管理 |
| 课时流水 | 所有课时增/扣明细，可按学员/类型筛选 |
| 经营报表 | 收入趋势、出勤率、教练课时量、课程热度、收款方式占比 |
| 流失预警 | 剩余课时 ≤ 阈值 / 长期未到课学员清单 |
| 内容配置 | 轮播图（主图+弹窗详情链接）、公告（附件）、机构简介 |
| 基础信息 | 站点名称、slogan、联系方式、备案号、营业时间 |
| 数据库管理 | 表结构查看、数据浏览、备份还原、SQL 执行（受限） |

### 教练端 `coach/`

| 模块 | 核心功能 |
|------|----------|
| 我的排课 | 按月份查看本人授课安排 |
| 签到点名 | 点名台：出示签到二维码、6 位签到码、逐人点名、一键全员出勤 |
| 我的学员 | 查看所教学员列表与课时 |
| 学员请假 | 审核学员请假申请 |
| 个人资料 | 修改头像、简介、擅长项目、登录密码 |

### 学员端 `student/`

| 模块 | 核心功能 |
|------|----------|
| 扫一扫 | 摄像头实时扫码 / 拍照识别 / 相册选图，识别二维码自动签到 |
| 签到码 | 输入教练出示的 6 位签到码签到 |
| 我的课表 | 查看已排课程（含签到入口） |
| 缴费记录 | 查看本人缴费/退费记录 |
| 我的合同 | 查看机构发起的培训合同，待签署的可直接进入签署页，已生效的可查看/打印 |
| 站内通知 | 接收系统通知，未读红点提示 |
| 个人资料 | 修改性别、生日、级别、登录密码 |

---

## 核心业务规则

### 签到考勤
- **签到方式**（教练在点名台按每节课设定）：
  - `0` 仅二维码（默认）
  - `1` 仅 6 位签到码
  - `2` 两者均可
- **一键签到**：默认关闭，需教练显式开启（开启后学员在学员端点一下即签到，二维码与签到码失效）。
- **签到时间窗**：上课前 2 小时 ~ 下课后 2 小时（窗口外仅教练可补录）。
- **迟到判定**：超过开课时间 10 分钟记为迟到。
- **签到码安全**：整节课固定，连续输错 5 次锁定 10 分钟。
- **签到链接防伪造**：二维码内容含 HMAC 签名，无签名无法伪造签到。

### 课时管理
- 课时变动**唯一凭证**是 `lesson_log` 表（`change_num` 正数加、负数扣）。
- `student.remain_lesson` 由触发器自动回算，**禁止直接修改**。
- 课时变动类型：缴费充值、上课消耗、请假返还、管理员调整等。

### 排课
- 支持多教练、多学员（CSV 字段 `coach_ids` / `student_ids`）。
- 冲突检测：同一教练、同一场地同一时段不可重复排课。
- 场地维护时段自动拦截。
- 批量排课模板按星期生成，模板+日期幂等去重。

### 财务
- 缴费/退费均记录到 `finance` 表，缴费时同步 `lesson_log` 增加课时。
- 课酬结算：`coach_settle` 按月统计教练课时数 × `hour_rate` 单价。
- **合同 ↔ 缴费联动**：缴费/退费表单新增「关联合同」下拉（只列出已签署/已生效、且属于所选学员的合同）。选中后自动带出「待收金额 / 未缴课时」，写入时把 `finance.contract_id` 与 `finance.lessons` 一起落库，`lesson_log` 备注自动带上合同编号。
- **履约视图**：合同详情页新增「收款与课时」区——合同金额 / 已收（缴费−退费）/ 待收 / 合同课时 / 学员剩余课时，并列出本合同的所有收款流水；合同列表新增「收款」列（未收款 / 部分收款 / 已结清 / 超收），财务明细新增「课时」「关联合同」两列。

### 合同签约
- **状态机**：`0 待签署 → 1 已签署待确认 → 2 已生效`，任一阶段可 `→ 3 已作废`；全程只改状态、不物理删除。
- **未成年人判定**：按 `student.birthday` 现算年龄，未满 18 岁按未成年人合同处理；**生日为空或非法也按未成年处理**（保守兜底，管理员可在发起页手动取消勾选改为本人签署）。口径统一由 `lib/profile.php:student_is_minor()` 提供，学员列表、档案、合同三处共用一套判断。
- **监护人（学员档案）**：学员管理「开通/编辑资料」里有监护人姓名、与学员关系、11 位手机号三项，**只有未成年学员需要填**（生日为空也显示），填了生日自动显隐；成年学员保存时自动清空，不存「成年了还挂着监护人」的脏数据。列表与档案页直接显示监护人，未登记的未成年学员标红提示「待补登记」。
- **成年自动切换**：学员满 18 岁后，学员列表里该行显示「已成年」并给出「归档监护人」按钮，一键清空档案里的监护人三项（同时写操作日志、发站内通知）；`student_do.php` 会二次校验年龄，未满 18 岁（或生日未填）一律拒绝归档，防止手滑抹掉未成年学员的监护人信息。
- **未成年人合同**：发起时必须填监护人姓名、与学员关系、手机号；**发起页选中学员会自动从档案带出监护人**（现场可改，只影响本合同），档案为空时也可现场填，并在合同发起/监护人签署成功后**自动回写档案**（只补空、不覆盖）。正文自动多出「法定代理人」身份行与「第十一条 未成年人特别约定」，签署页改为**监护人（法定代理人）代签**，签署人记为监护人并要求留监护人电话。
- **成年合同**：由学员本人签署，不落监护人字段（避免「成年了还写着监护人」的脏数据）。
- **签署页预填**：合同未带监护人（老合同）时，签署页自动回落到学员档案里登记的监护人姓名/关系/电话，家长不必重新手打。
- **发起**：后台选学员 + 模板，填课时/单价/总额/期限/教练/场地，正文按 `{{变量}}` 渲染成**快照**落库，此后模板改动不影响已发起合同。
- **签署**：生成 32 位十六进制令牌，打开 `contract_sign.php?token=` **无需登录**，手写签名（canvas）＋实名＋勾选同意后提交；签名图压成 JPEG ≤ 20KB，失败则降级为「实名 + 时间 + IP」签署。
- **签署二维码**：合同详情页与家长端合同页用 `lib/qr.php` 在**本机生成 SVG 二维码**（不联网、不依赖外部二维码服务），家长用手机扫码即可打开签署页。
- **签署存证**：发起时把正文 + 编号 + 学员 + 金额 + 课时的组合算成 SHA-256 指纹落 `content_hash`；签署时记录 `sign_ip`、`sign_ua`（设备 UA，截 300 字），签署完成后把正文与全部签署要素固化成只读 HTML 快照（`upload/contract/ct_*.html`，路径记 `sign_snapshot`）。合同详情页显示指纹与「校验一致 / 正文已变动」结论，快照经 `admin/contract_snapshot.php` **鉴权读取**（`upload/.htaccess` 已禁止 `.html` 等文本文件被直接访问，快照不会被匿名抓走）。
- **防重复**：更新条件带 `WHERE id=? AND status=0`，并发/重复提交只有一次生效。
- **过期**：`expire_at` 当天 23:59 前有效，留空不限；过期后签署页明确提示，需重新发起。
- **确认与归档**：管理员确认生效后写入 `confirm_by/confirm_time`，详情页可直接打印或另存 PDF。
- **到期 / 课时 / 待签提醒**：`lib/contract.php:contract_alert_scan()` 统一判定三类风险——生效合同 30 天内到期（含已逾期）、学员剩余课时 ≤ 2、合同发出 3 天仍未签署。后台仪表盘「合同 / 课时提醒」卡片直接展示并给续签入口；`cron/contract_alert.php` 每天把同样的结论写进学员站内通知（同一天同类型只发一次，可重复跑）。
- **模板版本**：内置默认模板当前为 v1.2；老库启动时自动升级——v1.0 旧稿（未经人工修改）整篇替换为 v1.2，v1.1 只替换第十条（一）那一句表述，人工改过的条款一律保留。
- **合规口径**（内置默认模板 v1.2）：单次收费不超过 3 个月或 60 课时、单次不超过 5000 元；开课前 7 日内可无理由退款；开课后按剩余课时阶梯退款（课时过半退 90%、不足半数退 80%）。

### 家长端
- 入口 `parent_login.php`（前台页脚也有「家长入口」）：用**监护人手机号 + 学员手机号**登录，不需要短信或验证码；只有档案里登记了监护人的学员可进入，登录同样受账号维度限流。
- 页面：`parent/index.php`（孩子概览、待签合同、未来 7 天课表、未读通知）、`parent/schedule.php`（按月只读课表 + 出勤）、`parent/contract.php`（全部合同 + 待签合同二维码/签署链接）、`parent/notice.php`（站内通知，打开即标已读）、`parent/logout.php`。
- 家长端是**只读视角**：能看课表、课时、合同、通知，能直接签署合同，但不能改档案数据；登录态独立（`parent_*`），2 小时无活动自动失效。

### 邮件通知（SMTP Hub API 优先 + 本地 SMTP 容灾）
- 全站发信统一走 `lib/mail.php`，两级投递：**① SMTP Hub HTTP API**（`POST https://apis.gt.tc/api/send.php`，`X-API-Key` 头鉴权）→ 失败（网络错误、非 200、`ok:false`、返回不是 JSON）自动回退 **② 本地 SMTP**（SSL / STARTTLS / 免加密，纯 Socket 实现）。
- 调用方式只有一个：`mail_send($to, $subject, $text, $html = '')`，返回 `['ok'=>bool,'via'=>'api|smtp|none','error'=>string,'tried'=>[...]]`；`tried` 里逐条记录每个通道的失败原因，排障看它即可。
- 配置只有一份，存在 `web_setting` 的 `dbm_mail_config`（JSON），后台入口：**邮件通知 → 发信通道**（已从「数据库管理 → 安全设置」独立出来）。API 密钥与 SMTP 密码都不回显，留空表示不修改；接口地址只接受 `http(s)://`。
- 两路都留空也不影响系统运行，只是在没有通道时不发信。`dbm_alert()`（安全告警）内部就是调 `mail_send()`，所以告警天然享受「API 优先、SMTP 兜底」，并额外带 HTML 版正文。
- 发信记录落盘 `logs/mail.log`（JSON 行，带 `tag`：notify 业务通知 / alert 安全告警 / test 测试；超过 200KB 自动只留最近 400 条）；后台「邮件通知 → 发信日志」可分页查看、按失败/业务通知筛选、一键清空。全部运行日志集中在 `logs/`（发信、定时维护、合同提醒、PHP 错误），与数据库目录 `db/` 分开，两个目录各自用 `.htaccess` 整目录拒绝 Web 访问。
- **坑一：接口被 WAF 拦成人机验证页**。若 `apis.gt.tc` 前面挂了会下发 `<script>` 挑战页的防火墙，服务器端请求会拿到 `HTTP 200 + HTML`，`mail_send()` 会判定失败并回退 SMTP，提示为「接口返回的不是 JSON……可能被 WAF 人机验证/防火墙拦截」。此时应在防火墙里对 `/api/send.php` 放行、或给本站出口 IP 加白、或改用不经过该防护的直连域名/IP。
- **坑二：HTTPS 证书校验**。Windows 版 PHP 默认没有 CA 证书包，`curl` 会报 `unable to get local issuer certificate`。稳妥做法是给 php.ini 配 `curl.cainfo` / `openssl.cafile` 指向 `cacert.pem`；做不到时取消「校验 HTTPS 证书」勾选（内网或自签证书同理）。
- **坑三：`allow_url_fopen` 与扩展**。优先用 `curl`；没有 curl 时退回 `stream_context`，此时需要启用 `openssl` 且 `allow_url_fopen=On`，否则提示「无法调用邮件 API」，只能走本地 SMTP。
- **坑四：IPv6 出口被邮件商拒收**。`smtp.qq.com` 等对来自 IPv6 地址的会话会回 `502 Invalid input from 2409:...`，而 PHP 默认先解析 AAAA 记录。`mail_smtp_send()` 已改为先取 A 记录、用 IPv4 连接（取不到才回退原域名），SNI 仍用原主机名。
- 测试：后台「发送测试邮件」会走完整链路，成功时提示里写明实际通道（如「已通过 SMTP Hub API 发出（通道：腾讯企业邮）」），失败时把两段真实报错都贴出来。

### 业务通知邮件（学员 / 教练邮箱）
- 学员、教练档案各有一列 `email`（`TEXT NOT NULL DEFAULT ''`，最长 60 字符，中文注释写在 `db/init.sql`）。**留空 = 不接收邮件**，不强制填写；老库由 `config.php::ensure_schema()` 自动补列，无需手工 ALTER。
- 三处入口：后台学员/教练「新增/编辑」表单（`email_field_html()`）、学员端「我的资料」、教练端「我的资料」。自助端只允许改自己的邮箱，校验不通过回 `msg=infoemail`，后台回 `msg=emailbad`。
- 规范化 `email_norm()` 只做「去空白 + 转小写」，**不截断**：超长直接判不合格并提示，避免把域名切掉后成为一个永远收不到信的地址。
- 开关：**邮件通知 → 业务通知**（`web_setting.mail_notify_on`，默认关闭）。关闭时所有 `mail_notify*()` 静默跳过，站内消息照常。
- 已接入邮件的事件：账号开通、合同发起待签署、合同在线签署、合同确认生效、合同作废、合同到期/课时不足提醒（`cron/contract_alert.php`）、缴费录入、课时手动调整、请假审核结果、排课新增/修改/取消/批量生成（学员与教练各一份）。
- **不发**邮件的事件：课程开始/完成、考勤迟到缺席、密码重置 —— 频次高或含敏感口令，只发站内消息。
- `mail_notify()` 的跳过规则（都不报错、不重试）：开关关闭、对象不存在、邮箱为空或不合法、账号状态不是「启用」、同一请求内同收件人同标题重复。

### 邮件模块的边界（2026-12-10 拆分）
- 界面集中在 **`admin/mail.php`** 一个页面三个页签：`tab=channel`（发信通道）、`tab=notify`（业务通知）、`tab=logs`（发信日志）；写操作全部走 **`admin/mail_do.php`**（`save` / `test` / `notify_save` / `log_clear`）。
- 实现与配置唯一真源仍是 `lib/mail.php`：`mail_config()/mail_config_save()` 读写 `web_setting.dbm_mail_config`，`mail_send()` 是唯一投递入口，`mail_notify*()` 是唯一的业务通知入口。任何页面都不该自己拼 SMTP/HTTP 发信。
- 日志独立成目录 `logs/`（`MAIL_LOG_FILE` / `MAIL_LOG_DIR` 常量），与数据库文件分开；`mail_log_page()` / `mail_log_stat()` / `mail_log_clear()` 供后台查询。
- 「数据库管理 → 安全设置」只保留数据库本身的安全项（动态口令、信任设备、告警触发条件），原发信区块改为一条跳转提示，避免两处都能改配置造成口径不一致。

---

## 性能与运维（2026-12-10 新增）

### 分页
- `lib/paginate.php` 提供 `page_ctx()` / `pager_html()`：`?page=N`、`?per=50`（限制 10~200），翻页链接自动继承当前全部筛选参数。
- 已接入：学员列表（20/页）、合同列表（20/页）、课时流水（50/页）、财务明细（30/页）。改法固定三步：先用同一套 WHERE 查总数，再给主查询加 `LIMIT/OFFSET`，最后输出 `pager_html()`。

### 索引
- 组合索引按「筛选 + 排序」的实际用法补：`contract(student_id,status)`、`finance(contract_id)`、`finance(created_at)`、`notice_user(student_id,is_read)`、`lesson_log(created_at)`。
- 这些索引与新增表（`login_guard`）同时写在 `config.php:schema_core_ddl()` 与 `db/init.sql` 两处，`ensure_schema()` 启动自愈会自动补齐，老库不必手工迁移。

### 维护脚本 `cron/maintain.php`
- 每次执行：`ANALYZE`（刷新优化器统计，索引才不会白建）→ 用 `VACUUM INTO` 生成一致性快照到 `db/backup/db_YYYYmmdd_His.db`（WAL 模式下别直接复制 .db 文件）→ 轮转清理（保留最近 14 份 + 每月 1 份，最多 6 个月）。
- 需要时加 `--vacuum` 回收空洞（会短时锁库，建议每周一次）。
- crontab 示例：`10 3 * * * /usr/bin/php /站点路径/cron/maintain.php >> /站点路径/db/maintain.log 2>&1`
- 合同提醒脚本同理：`0 8 * * * /usr/bin/php /站点路径/cron/contract_alert.php`（支持 `--dry` 只预览不写库）。

---

## 安全设计

### 认证与会话
- **四端独立 session 命名空间**：`admin_*` / `student_*` / `coach_*` / `parent_*`，互不污染。
- 密码使用 `password_hash()`（bcrypt）存储，`password_verify()` 校验。
- Session cookie：`HttpOnly`、`SameSite=Lax`、HTTPS 下自动 `Secure`。
- 会话超时：4 小时无活动自动登出（家长端 2 小时）。
- 登录失败限制：5 分钟内连续失败 5 次锁定 15 分钟（session + IP 维度）。
- **账号维度限流**：`login_guard` 表按 `scope(admin/student/coach/parent) + 账号` 记失败次数——10 分钟内错 5 次锁 15 分钟、错满 10 次锁 60 分钟。这一层落库，清 Cookie、换 IP 都绕不过；后台登录失败还会写 `operation_log` 留痕。
- 登录成功调用 `session_regenerate_id(true)` 防会话固定。

### CSRF 防护
- 所有 POST 表单包含 `csrf_field()` 隐藏字段。
- GET 类操作（删除/审核/状态切换）携带 `csrf_token` query 参数。
- AJAX 接口通过 `X-CSRF-Token` 请求头校验。
- 校验失败返回 HTTP 403。

### 输入校验与输出净化
- `lib/validator.php` 统一校验：手机号、姓名、密码、日期、金额、枚举值等。
- `xclean()` 统一 HTML 转义（`ENT_QUOTES`）。
- `safe_html()` 富文本净化：剥离 `<script>/<style>/<iframe>` 等危险标签、`on*` 事件属性、`javascript:` 协议。
- 前后端双重校验。

### 数据库安全
- PDO 预编译，杜绝 SQL 注入。
- SQLite 外键约束启用。
- `db/` 目录 `.htaccess` 拒绝所有 HTTP 访问。
- `.db` / `.sql` / `.log` / `.bak` 等敏感文件扩展名全局拦截。

### 文件上传
- 图片上传自动压缩 ≤ 20KB（GD 双循环：降质量 + 缩尺寸）。
- 统一转 JPEG 输出（避免扩展名与实际格式不一致）。
- MIME 类型白名单（jpg/png/webp/gif）。
- `upload/` 目录 `.htaccess` 拒绝所有脚本执行，仅允许图片访问。

### 权限隔离
- 学员只能读取自己的数据（排课/财务/通知均按 `student_id` 过滤）。
- 教练只能操作自己授课的排课与学员。
- 管理员操作统一记录到 `operation_log`。

### HTTPS 强制
- 根目录 `.htaccess` 自动将 HTTP 301 重定向到 HTTPS（豁免 localhost/127.0.0.1）。
- 配置项 `FORCE_HTTPS` 可在 PHP 层强制跳转。
- 反向代理场景通过 `X-Forwarded-Proto` 头识别真实协议。

---

## 部署与配置

### 目录权限
```
db/          读写（PHP 进程可写，用于创建/更新数据库）
upload/      读写（图片上传）
其余目录      只读
```

### Apache 模块要求
- `mod_rewrite`（伪静态）
- `mod_authz_core`（访问控制，Apache 2.4）
- `mod_dir`（DirectoryIndex）

### 伪静态规则（根 `.htaccess`）

规则顺序是刻意排的，改的时候别打乱：**强制 HTTPS → 放行真实文件/目录 → 合并重复斜杠 → 别名 → 兜底 404**。真实文件先放行，静态资源与 `admin/`、`student/`、`coach/`、`parent/`、`upload/` 根本不会进正则；兜底放最后，没命中的请求才交给 404 页。

| 访问地址 | 实际执行 | 说明 |
|---|---|---|
| `/news.html`、`/news/` | `news.php` | 公告列表 |
| `/news-12.html`、`/news/12`、`/news/12.html` | `news.php?id=12` | 公告详情，三种写法等价 |
| `/course.html` | `course.php` | 课程中心 |
| `/coach.html` | `coach.php` | 教练团队 |
| `/court.html` | `court.php` | 场地介绍 |
| `/contact.html` | `contact.php` | 联系我们 |
| `/trial.html` | `trial_book.php` | 体验预约 |
| `/message.html` | `message.php` | 在线留言 |
| `/s/<16~64位令牌>` | `contract_sign.php?token=<令牌>` | 合同签署短链（二维码更稀、更好扫） |
| 其他未命中路径 | `404.php` | 内部转发，地址栏不变，返回真 404 状态码 |

几个容易踩的细节：

- **别名不取代原生地址**：`course.php`、`news.php?id=3` 一直有效。所以主机 `AllowOverride` 没放开 Rewrite 时，站内链接不会断，只是伪静态地址打不开。
- **不写 `RewriteBase`**：项目装在子目录也能正确解析，别图省事把它写死成 `/`。
- **404 用内部转发，不用 `ErrorDocument`**：`ErrorDocument 404 404.php`（不带头斜杠）会被 Apache 当普通文字原样输出；`ErrorDocument 404 /404.php` 又写死站点根，子目录部署必错。
- **重复斜杠只纠正一次**：`/a//b` → 301 到 `/a/b`，避免 `//`、`///` 被当成不同页面重复收录。
- **本地 `php -S` 不读 `.htaccess`**：`php -S` 下伪静态全部不生效，测试要直连 `*.php`；规则本身只能在 Apache 上验。

### 关键配置项

| 配置 | 位置 | 默认值 | 说明 |
|------|------|--------|------|
| `APP_VER` | `config.php` | `1.0.0` | 版本号（全站唯一真源） |
| `DB_FILE` | `config.php` | `db/badminton.db` | 数据库文件路径 |
| `UPLOAD_DIR` | `config.php` | `upload/` | 上传目录 |
| `UPLOAD_IMG_MAX_BYTES` | `config.php` | `20480` | 图片最大 20KB |
| `FORCE_HTTPS` | `config.php` | `false` | 是否强制 HTTPS |
| 时区 | `config.php` | `Asia/Shanghai` | `date_default_timezone_set` |

### 站点配置
所有站点信息（名称、联系方式、备案号等）存储在 `web_setting` 表，通过后台「基础信息」页管理，无需改代码。

---

## 常见问题

### Q: 学员端「扫一扫」点了没反应？
手机用 `http://` 访问时，浏览器硬性禁止网页调用摄像头（安全上下文限制）。必须用 `https://` 访问。可改用「拍照识别」或输入签到码兜底。

### Q: 图片上传后显示不出来？
`upload/.htaccess` 依赖 `mod_authz_core`，若该模块未加载可能导致图片被拒。确认 Apache 已启用该模块。

### Q: 数据库表创建失败？
系统内置自修复机制（`ensure_schema`），首次访问会自动建表。若失败请检查 `db/` 目录是否可写。

### Q: 如何修改版本号？
仅修改 `config.php` 中的 `define('APP_VER', '1.0.0')`，所有页脚自动读取。

### Q: 测试邮件提示「接口返回的不是 JSON」？
`apis.gt.tc` 前面有会下发 JS 挑战页的防火墙，服务器端请求过不去。到防火墙里给 `/api/send.php` 放行或给本站出口 IP 加白；期间本地 SMTP 会自动兜底，不影响告警送达（后台「邮件通知 → 发信日志」可看每次走的哪条通道）。

### Q: 如何重置管理员密码？
直接修改 `users` 表的 `password` 字段为 `password_hash('新密码', PASSWORD_DEFAULT)` 的结果。

---

## 许可证

本项目为内部使用项目，未经授权请勿商用。
