# 羽毛球培训管理系统 php-px

> 一套面向羽毛球培训机构的全栈管理系统，覆盖官网展示、学员管理、排课签到、课时流水、财务结算、经营报表等完整业务链路。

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
│   └── db_admin.php           # 数据库管理（表结构/数据/备份还原）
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
│   ├── my_notice.php          # 站内通知
│   └── profile.php            # 个人资料
│
├── db/                        # 数据库目录（禁止 HTTP 访问）
│   ├── .htaccess              # Require all denied
│   ├── badminton.db           # SQLite 数据库文件
│   ├── init.sql               # 建表脚本（含中文注释）
│   └── init.php               # 初始化脚本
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
    └── files/                 # 附件文件
```

---

## 数据库设计

### 概览
- **数据库类型**：SQLite
- **连接方式**：PDO 预编译
- **关键 PRAGMA**：`journal_mode = WAL`、`foreign_keys = ON`
- **数据库文件**：`db/badminton.db`
- **建表脚本**：`db/init.sql`（PHP 层 `config.php` 内置 `schema_core_ddl()` 自修复副本）

### 数据表清单（20 张）

| 表名 | 说明 |
|------|------|
| `users` | 管理员账号（username / password_hash / realname / status） |
| `student` | 学员（name / phone / password / remain_lesson / gender / birthday / level） |
| `coach` | 教练（name / avatar / intro / skill / phone / password / hour_rate / job_type） |
| `court` | 场地（name / type / status / 维护时段） |
| `course` | 课程（name / type / price / desc） |
| `schedule` | 排课（学员/教练/场地/课程/时段/状态/签到方式） |
| `lesson_log` | 课时流水（课时变动唯一凭证，触发器同步 remain_lesson） |
| `finance` | 财务流水（缴费/退费/金额/支付方式） |
| `leave_apply` | 请假申请（学员/排课/原因/审核状态） |
| `notice_user` | 学员站内通知 |
| `operation_log` | 操作日志（管理员操作审计） |
| `web_content` | 官网内容（轮播/公告/简介，支持 HTML） |
| `web_file` | 内容附件（归属 web_content） |
| `message` | 访客留言 |
| `trial_book` | 体验课预约 |
| `web_setting` | 站点配置键值对 |
| `coach_settle` | 教练课酬结算单（教练+月唯一） |
| `schedule_template` | 排课模板（批量排课用） |
| `attendance` | 考勤记录（排课+学员唯一） |
| `att_code_try` | 签到码失败计数（防爆破） |

### 核心设计约束

1. **课时只能通过 `lesson_log` 流水计算**：`student.remain_lesson` 是缓存值，由 4 个触发器（`tr_lesson_log_insert/delete/update`、`tr_student_update`）自动回算，**禁止直接 UPDATE**。
2. **考勤不影响课时**：`attendance` 只记录到课状态，课时扣减由「标记已上完」触发 `lesson_log`。
3. **外键启用**：所有关联表均设 `FOREIGN KEY`，`PRAGMA foreign_keys = ON`。
4. **唯一约束**：`coach_settle(coach_id, month)`、`attendance(schedule_id, student_id)`。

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

---

## 安全设计

### 认证与会话
- **三端独立 session 命名空间**：`admin_*` / `student_*` / `coach_*`，互不污染。
- 密码使用 `password_hash()`（bcrypt）存储，`password_verify()` 校验。
- Session cookie：`HttpOnly`、`SameSite=Lax`、HTTPS 下自动 `Secure`。
- 会话超时：4 小时无活动自动登出。
- 登录失败限制：5 分钟内连续失败 5 次锁定 15 分钟。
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

### Q: 如何重置管理员密码？
直接修改 `users` 表的 `password` 字段为 `password_hash('新密码', PASSWORD_DEFAULT)` 的结果。

---

## 许可证

本项目为内部使用项目，未经授权请勿商用。
