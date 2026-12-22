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
- [合规与法律文件（四川·成都口径）](#合规与法律文件四川成都口径)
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

### 管理员后台（25+ 模块）
- **仪表盘**：今日排课、本月新增学员、本月收入、待审请假、流失预警、收入趋势图、新功能快捷入口
- **教练管理**：档案（性别/生日/级别/任职类型）、课时费单价、登录账号、状态
- **学员管理**：档案、剩余课时、缴费/课时/排课明细、成长档案与点评入口、结业证明、健康告知（监护人确认）、异常记录与材料归档入口
- **课程管理** / **场地管理**（含维护时段）
- **排课管理**：单节排课、批量排课模板、多教练/多学员、冲突检测（教练 / 场地 / **同一学员同时段**）、批量顺延预览与执行
- **教练可排时段**：每周可排时段 + 特定日期不可排，排课弹窗内速查、新建排课时提醒
- **请假审核**：学员级请假（多人班级中某人请假不影响他人）
- **补课候补**：请假配额规则 + 候补队列 + 未来 14 天找空位
- **补课申请**：学员端自助选位提交 → 后台一键通过占位 / 驳回（事务内重查班额与学员冲突）
- **课后点评**：完成上课自动生成待填点评、代填、低分自动提醒、教练满意度排行
- **成长档案**：五项体测 + 8 项技术评级 + 趋势曲线
- **异常记录**：上课伤病/不适留痕（等级 + 处置），写入即通知家长，可代为确认
- **材料归档**：体检表/保险单/免责声明/证件按学员归档，目录禁直链、下载走鉴权网关
- **财务管理**：缴费/退费录入、按月份/学员筛选、打印缴费凭证
- **退费申请**：申请 → 审批 → 自动出账，全程留痕（`admin/refund.php`）；带流失原因标签，大额退费可设阈值强制双人复核
- **预收费监管台账**：按合同记存入/消课/退费，余额与未消课时一目了然
- **课酬结算**：按教练按月结算，课时数 × 单价
- **课时流水**：所有课时变动的唯一凭证（增/扣明细）
- **经营报表**：收入趋势、出勤率、教练课时量、课程热度、收款方式 + 经营看板五项指标
- **流失预警**：课时不足 / 长期未到课学员自动预警
- **内容配置**：轮播图、公告、机构简介（支持 HTML 富文本）
- **基础信息**：站点名称、联系方式、备案号、资质与合规公示
- **留言管理** / **体验预约（含渠道转化漏斗）** / **操作日志（字段级变更对照）**
- **回收站**：13 张表软删除后可还原，删除前预检
- **数据库备份** / **备份可恢复性校验** / **数据库管理**

### 教练端
- 我的排课、我的学员、签到点名、课后点评、学员请假审核、个人资料
- 点名台：扫码签到二维码、6 位签到码、逐人标记出勤/迟到/缺席、一键全员出勤
- 按每节课设定签到方式（二维码 / 签到码 / 两者均可）和是否允许一键签到
- 课后点评：课程结束后自动出现待填点评，填写后家长可见

### 学员端
- 扫一扫签到（摄像头实时取景 / 拍照识别 / 相册选图，三条链路互为兜底）
- 手动输入签到码
- 我的课表、缴费记录、站内通知（未读红点）、个人资料
- 请假申请（受每月配额与提前时长限制）
- **申请补课**：自己挑未来 14 天可补时段提交申请，可撤销待确认申请
- 成长档案（体测与技术评级只读）+ 点评打分/已阅
- 首页三级课时预警（≤5 / ≤3 / ≤0，用完时直接给「申请补课」入口）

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
├── .htaccess                  # 根目录伪静态 + HTTPS + 传输压缩 + 敏感文件拦截
├── config.php                 # 全局配置（版本号、会话入口、PDO、CSRF、响应头、gzip、工具函数）
├── auth.php                   # 四端登录态与权限校验（鉴权后释放会话锁）
├── qr.php                     # 公共二维码图片端点（白名单：名片/预约/客服/合同签署码）
├── index.php                  # 前台首页
├── header.php / footer.php    # 前台公共头尾
├── course.php                 # 课程中心
├── coach.php                  # 教练团队
├── court.php                  # 场地介绍
├── news.php                   # 新闻公告
├── contact.php                # 联系我们
├── message.php                # 在线咨询
├── trial_book.php             # 体验课预约
├── terms.php                  # 用户服务协议（公开页，合规公示）
├── privacy.php                # 个人信息保护政策（公开页）
├── refund.php                 # 收费与退费公示（公开页，价目取自 course 表）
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
│   ├── index.php              # 孩子概览（课时/待签合同/近期课表/未读通知 + 课时预警条）
│   ├── schedule.php           # 按月课表 + 出勤
│   ├── contract.php           # 全部合同 + 待签二维码
│   ├── notice.php             # 站内通知
│   ├── switch.php             # 多孩切换（按监护人手机号归集）
│   ├── review.php / review_do.php  # 点评回执/打分 + 孩子成长档案（只读）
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
│   ├── schedule.php           # 排课管理（含学员同时段冲突校验）
│   ├── schedule_shift.php / schedule_shift_do.php  # 批量顺延（预览 + 执行，逐条预检冲突）
│   ├── coach_avail.php / coach_avail_do.php        # 教练可排时段（每周时段 + 特定日期不可排）
│   ├── schedule_template.php  # 排课模板（批量排课）
│   ├── leave.php              # 请假审核
│   ├── makeup.php / makeup_do.php   # 学员自助补课申请（通过=占位 / 驳回）
│   ├── injury.php / injury_do.php   # 上课异常记录（等级/处置/家长确认）
│   ├── student_file.php / student_file_do.php       # 学员材料归档（上传/删除）
│   ├── student_file_get.php   # 材料下载网关（登录 + realpath + 日志，目录禁直链）
│   ├── contract.php           # 合同管理（列表/筛选/复制签署链接）
│   ├── contract_edit.php      # 发起签约（选学员+模板+金额联动+正文预览）
│   ├── contract_do.php        # 合同操作（发起/确认生效/作废）
│   ├── contract_agency_sign.php # 甲方经办人签名（姓名 + 手写笔迹存档 + 重生成存证快照）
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
│   ├── trial_admin.php        # 体验预约管理（含渠道转化漏斗）
│   ├── review.php / review_do.php        # 课后点评（统计/代填/教练满意度排行）
│   ├── student_eval.php / student_eval_do.php  # 学员成长档案（体测+技术评级+趋势）
│   ├── waitlist.php / waitlist_do.php    # 请假规则 + 补课候补池（找空位/通知/标记）
│   ├── supervise.php / supervise_do.php  # 预收费监管台账（存入/消课/退费流水）
│   ├── recycle.php / recycle_do.php      # 回收站（软删列表/还原/清理 + 通用软删入口）
│   ├── print.php              # 打印凭证 / 结业证明（A4，@media print）
│   ├── backup.php             # 数据库备份（含备份可恢复性校验）
│   ├── mail.php               # 邮件通知（发信通道 / 业务通知 / 发信日志 三个页签）
│   ├── mail_do.php            # 邮件通知的保存、测试发信、开关、清空日志
│   └── db_admin.php           # 数据库管理（表结构/数据/备份还原/安全设置）
│       ├── db_admin_lib.php   # 表清单/字典解析/校验等底层
│       ├── db_admin_qr.php    # 动态口令绑定二维码（按需生成，需管理员 + 第二重验证）
│       └── db_admin_meta.php  # 表与字段中文备注的人工覆盖（表字典）
│
├── coach/                     # 教练端
│   ├── header.php / footer.php
│   ├── index.php              # 中心首页
│   ├── my_schedule.php        # 我的排课
│   ├── attendance.php         # 签到点名台
│   ├── my_students.php        # 我的学员
│   ├── leave.php              # 学员请假审核
│   ├── review.php / review_do.php  # 课后点评（待填写 / 已发布 / 家长回执与评分）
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
│   ├── makeup.php / makeup_do.php  # 申请补课（挑时段提交 / 撤销待确认）
│   ├── my_eval.php / my_eval_do.php  # 成长档案 + 点评打分/已阅
│   └── profile.php            # 个人资料
│
├── db/                        # 数据库目录（禁止 HTTP 访问）
│   ├── .htaccess              # Require all denied
│   ├── badminton.db           # SQLite 数据库文件
│   ├── init.sql               # 建表脚本（含中文注释）
│   ├── init.php               # 初始化脚本（空库首次建库用）
│   └── upgrade.php            # 结构升级脚本：补表/列/索引 → 写 user_version → ANALYZE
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
│   ├── refund.php             # 退费申请与审批（校验/通过/驳回，一个事务内写完）
│   ├── export.php             # CSV 导出（BOM + 公式注入防护 + 缓冲清理）
│   ├── schema.php             # 建表/迁移函数（**只在升级或库版本落后时加载**，不进请求路径）
│   ├── legal.php              # 法律合规真源（机构公示字段/依据清单/同意勾选组件）
│   ├── review.php             # 课后点评（占位生成/提交/打分/回执/统计/教练排行）
│   ├── eval.php               # 学员成长档案（体测五项 + 8 项技术评级 + 趋势）
│   ├── leave_policy.php       # 请假规则 + 补课候补池（配额校验/入池/撮合/过期）
│   ├── supervise.php          # 预收费监管（上限校验/防拆单/余额/未消课时）
│   ├── trash.php              # 软删除与回收站（预检/删除/还原/清理）
│   ├── makeup.php             # 学员自助补课（申请/撤销/通过占位/驳回，三条边界写在文件头）
│   ├── coach_avail.php        # 教练可排时段（每周时段 + 特定日期不可排 + 校验 ok/off/outside/unset）
│   ├── injury.php             # 上课异常记录（登记即通知家长 / 确认留痕 / 待确认计数）
│   ├── student_file.php       # 学员材料归档（白名单 + 随机重命名 + 软删时物理删文件）
│   ├── backup_verify.php      # 备份可恢复性校验（临时目录只读打开 + 逐表行数比对）
│   └── qrcode/                # 二维码底层库（Kazuhiko Arase, MIT）
│
├── static/                    # 静态资源
│   ├── css/common.css         # 全局样式
│   └── js/
│       ├── qrcode.js          # 二维码生成（前端）
│       ├── jsQR.js            # 二维码解码（前端）
│       ├── qr.js              # 二维码弹窗封装
│       ├── qr-pack.js         # qrcode.js + qr.js 合并包（减少 1 次请求，6 个页面在用）
│       ├── scan.js            # 摄像头扫码 + 拍照识别
│       └── profile.js         # 个人资料交互
│
└── upload/                    # 上传目录（禁止执行 PHP）
    ├── .htaccess              # 仅允许图片，拒绝所有脚本
    ├── files/                 # 附件文件
    ├── sign/                  # 合同手写签名图（JPEG ≤ 20KB，按需创建；sign_* 乙方、agency_* 甲方经办人）
    ├── contract/              # 签署存证快照（只读 HTML，按需创建）
    └── students/              # 学员敏感材料（体检表/保险单/免责声明/证件）
        └── .htaccess          # Require all denied：任何扩展名都禁直链，只能走 admin/student_file_get.php
```

---

## 数据库设计

### 概览
- **数据库类型**：SQLite
- **连接方式**：PDO 预编译
- **关键 PRAGMA**：`journal_mode = WAL`、`foreign_keys = ON`
- **数据库文件**：`db/badminton.db`
- **建表脚本**：`db/init.sql`（PHP 层 `config.php` 内置 `schema_core_ddl()` 自修复副本）

### 数据表清单（42 张业务表 + `sqlite_sequence`）

| 表名 | 说明 |
|------|------|
| `users` | 管理员账号（username / password_hash / realname / status） |
| `student` | 学员（name / phone / password / remain_lesson / gender / birthday / level / guardian_name + guardian_relation + guardian_phone 仅未成年用；`health_note` 健康告知 + `health_ack_at/health_ack_by` 监护人确认） |
| `coach` | 教练（name / avatar / intro / skill / phone / password / hour_rate / job_type） |
| `court` | 场地（name / type / status / 维护时段；`cost_hour` 每小时成本，用于课程毛利） |
| `course` | 课程（name / type / price / desc） |
| `schedule` | 排课（学员/教练/场地/课程/时段/状态/签到方式） |
| `lesson_log` | 课时流水（课时变动唯一凭证，触发器同步 remain_lesson；`contract_id` 标明归属哪份合同，0=未归属） |
| `finance` | 财务流水（缴费/退费/金额/支付方式 / contract_id 关联合同 / lessons 抵扣课时） |
| `leave_apply` | 请假申请（学员/排课/原因/审核状态；`makeup_schedule_id` + `makeup_at` 记录补课排课与补课上课时间，0=未安排） |
| `refund_apply` | 退费申请（金额/课时/方式/原因/状态 0待审 1已退款 2已驳回 3已撤销/申请人/审批人/审批意见/`finance_id`；`cause` 流失原因标签；`second_by`/`second_at` 大额退费第二复核人；`contract_id=0` 表示散单退费，**不加外键**） |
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
| `contract` | 培训合同（no / token 双唯一；正文快照；is_minor + 监护人三项；签名图 / IP / UA / 正文指纹 / 存证快照；甲方经办人姓名 / 签名图 / 时间 / IP；`template_ver` 发起时模板版本；`lesson_minutes` 单课时长；`start_date`/`end_date` 培训期限（续签按此顺延）；状态 0-3，「已到期」由 `expire_at` 现算） |
| `login_guard` | 登录失败计数（scope+账号唯一，四端共用，账号维度限流） |
| `sync_meta` | 云端同步元数据（每张参与同步的表一行：推送/拉取时间、行数、校验和） |
| `sync_log` | 同步执行日志（方向 / 结果 / 行数 / 冲突数 / 失败原因） |
| `sync_conflict` | 同步冲突记录（本地与云端两侧快照 + 裁决结果，表+行唯一） |
| `sync_queue` | 实时变更队列（触发器写入，按表批量推送；表+行唯一只留最新一条） |
| `sync_suppress` | 同步抑制标记（云端回写本地时阻止再次入队，必须是常驻表） |
| `student_eval` | 学员成长档案（体测五项 + 8 项技术评级 JSON + 教练评语 + 照片；`deleted_at` 软删） |
| `lesson_review` | 课后点评（排课+学员唯一；正文 / 标签 / 状态 0待填 1已发布 / 家长评分 / 回执；`deleted_at` 软删） |
| `leave_policy` | 请假规则（单行表 `id=1` 约束：每月次数、提前小时数、补课有效期、是否自动进候补池） |
| `lesson_waitlist` | 补课候补队列（学员 / 关联请假 / 意向课程与教练 / 状态 / 已安排的排课） |
| `supervise_flow` | 预收费监管流水（合同 / 学员 / 类型 1存入 2消课 3退费 / 金额 / 账户 / 凭证） |
| `scan_diag` | 扫码签到诊断（程序运行时自建，记录取景分辨率/帧率/解码耗时，非业务数据） |
| `coach_avail` | 教练可排时段（v13：`kind=1` 每周可排 weekday+起止，`kind=2` 特定日期不可排） |
| `makeup_book` | 学员自助补课申请（v13：学员 / 关联请假 / 目标排课 / 状态 0待确认 1已通过 2已驳回 3已取消 / 审核人） |
| `student_file` | 学员材料归档（v13：体检表/保险单/免责声明/证件；落 `upload/students/`，只能经 `admin/student_file_get.php` 鉴权下载；`deleted_at` 软删） |
| `injury_log` | 上课异常记录（v13：学员 / 排课 / 教练 / 发生时间 / 等级 1轻微 2需就医 3较严重 / 描述 / 处置 / 家长确认） |
| `expense` | 支出登记（v14：分类 / 金额 / 日期 / 支付方式 / 备注 / 登记人；idx_expense_date） |
| `month_close` | 月结锁定快照（v14：月份 ymonth 主键 / 收款 / 退费 / 净收 / 支出 / 课酬 / 利润 / 耗课 / 结账人 / 时间） |
| `print_log` | 凭证打印留痕（v14：doc_type / doc_id / 单号 / 操作人 / 时间 / IP；idx_print_doc） |

> `sync_*` 五张是**同步状态表**，不是业务数据；`contract` / `contract_template` 含签名图与个人信息，**刻意不参与云端同步**。

### 表字典（后台「数据库管理 → 表清单」的中文备注）

- **双数据源**：表的中文名、业务说明、字段备注默认**自动解析 `db/init.sql`** 的注释，只有需要覆盖或补充时才写 `admin/db_admin_meta.php`（字段级备注优先取这里）。
- **写注释的硬规则**：每张表必须独享一个分块头 `-- ============ N. 表名 中文名 ============`，且一个分块里**只放一张 `CREATE TABLE`**——解析器按分块取第一条建表语句，两表挤在一个分块里，后一张就会显示「未登记中文名」（`web_file` 曾因此漏登记）。
- **字段备注**：写在列定义行尾 `-- 说明`，解析到建表语句的 `);` 为止；表说明写在分块头之后、`CREATE TABLE` 之前，只认 `--` 开头的行且会跳过含 `=` 的分隔线。
- **缺什么页面直接告诉你**：表清单页会统计「未登记中文名的表」和字段备注覆盖率，按提示补注释即可，不用逐个点开核对。
- **联动提示**：`admin/db_admin_lib.php::dbm_tbl_modules()` 维护「这张表被改了去哪里核对」的映射，合同、登录防护、同步队列表都已挂到对应后台页面。
- **建表顺序**：`init.sql` 的索引段**必须放在全部 `CREATE TABLE` 之后**（早期 `idx_contract_*` 写在 `contract` 建表之前，全新部署时会静默失败，现已修正并验证：空库执行 116 条语句、0 失败、28 表 36 索引 52 触发器）。

### 核心设计约束

1. **课时只能通过 `lesson_log` 流水计算**：`student.remain_lesson` 是缓存值，由 6 个触发器（`tr_lesson_log_insert/delete/update`、`tr_student_update`、排课双写 `tr_schedule_first_ins/upd`）自动回算，**禁止直接 UPDATE**。
2. **考勤不影响课时**：`attendance` 只记录到课状态，课时扣减由「标记已上完」触发 `lesson_log`。
3. **外键启用**：所有关联表均设 `FOREIGN KEY`，`PRAGMA foreign_keys = ON`。
4. **唯一约束**：`coach_settle(coach_id, month)`、`attendance(schedule_id, student_id)`、`att_code_try(schedule_id, student_id)`、`contract(no)`、`contract(token)`、`login_guard(scope, account)`、`sync_queue(tbl, rid)`、`sync_conflict(tbl, rid)`、`sync_suppress(tbl)`。
5. **合同不进云端同步**：`contract` / `contract_template` 含签名图与个人信息，刻意不纳入 `sync_queue_table_list()`，也未挂变更捕获触发器，只留本地库。
6. **两份真源必须同步**：`db/init.sql`（给人看、给全新安装用）与 `lib/schema.php::schema_core_ddl()`（运行期唯一执行源）是同一份结构的两个真源，加表/加列/加索引两边都要改；`CREATE TABLE IF NOT EXISTS` **不会给老库补列**，新列还必须同时加进 `lib/schema.php::ensure_schema()` 的 `$addCol` 清单。改完把 `config.php` 的 `SCHEMA_VER` +1，再执行 `php db/upgrade.php`。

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
| 合同管理 | 发起签约（选学员+模板，金额与课时自动带入正文）、状态流转（待签/待确认/已生效/已作废）、复制签署链接、甲方经办人签名、确认生效（须经办人已签）、作废、合同详情打印 |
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
- 每笔流水同时记 `contract_id`（哪份合同），排课消耗按合同先进先出自动归属，见下节「数据联动」。

### 排课
- 支持多教练、多学员（CSV 字段 `coach_ids` / `student_ids`）。
- 冲突检测：同一教练、同一场地同一时段不可重复排课。
- 场地维护时段自动拦截。
- 批量排课模板按星期生成，模板+日期幂等去重。

### 数据联动（2026-12-14 修复，`SCHEMA_VER=4`）
一次完整性审查发现「字段各自为政」的断点，现已全部对齐，规则如下：

| 联动点 | 规则 | 落点 |
|---|---|---|
| 课时 ↔ 合同 | `lesson_log.contract_id` 记录这笔课时属于哪份合同；扣课时按**有效合同先进先出**自动归属，一份都归不上就记 `0`（未归属），绝不硬塞 | `lib/contract.php::contract_pick_for_lesson()`；写入端 `admin/schedule_do.php`、`coach/schedule_do.php`、`admin/finance_do.php` |
| 合同课时台账 | 约定 / 已消耗（负向流水绝对值）/ 剩余（实缴课时 − 已消耗）**按单份合同**计算，不再用学员全局余额顶替 | `contract_lesson_used()` / `contract_lesson_left()`；合同详情页「本合同课时」行 |
| 课时不足提醒 | 按单合同算，剩 0 标红、≤ 阈值标橙 | `contract_alert_scan()` |
| 合同到期 | 不改 `status`，按 `expire_at` 现算展示态「已到期」（课时仍需履约），避免依赖计划任务翻状态 | `contract_state()`；后台列表、合同详情、学员端、家长端统一用该函数 |
| 价格口径 | 合同「总额」必须 = 单价 × 课时（容差 1 元），要优惠就改单价 | `admin/contract_do.php`（`msg=price`） |
| 退费上限 | 挂合同的退费，金额不得超过该合同「已收净额」 | `admin/finance_do.php`（`msg=over`） |
| 排课双写字段 | `student_id`/`coach_id` 由触发器 `tr_schedule_first_ins/upd` 按 CSV 首值纠正，页面漏写也不会脏 | `lib/schema.php` |
| 会话 ↔ 账号状态 | 学员/家长/教练每次请求回查 `status`（主键查询，微秒级、无缓存），停用即刻失效并清会话 | `auth.php::auth_account_alive()` |
| 考勤 ↔ 报表 | 报表新增「实际签到率」= 出勤+迟到签到数 ÷ 已上完排课的应到人次，与「课程出勤率」并列不互相替代 | `admin/report.php` |
| 教练课时口径 | 教练首页「本月已完成」= `status=1`，与结算 `coach_settle_lib.php` 完全一致；另列「本月计划排课」仅供参考 | `coach/index.php` |
| 同步断链 | 任一表重试达 `SYNC_AUTO_MAX_TRIES` 或通道不可用时，同步页顶部红框提示「同步已中断」并给出处理顺序 | `admin/supabase.php` |

历史数据说明：升级前的 `lesson_log` 没有合同归属，统一保持 `contract_id=0`（不猜测归属）；这些课时仍计入学员余额，只是不计入任何单份合同的「已消耗」。合同表新增的 `template_ver`（发起时模板版本）与 `lesson_minutes`（单课时长）同样对旧记录留空/0。

### 财务
- 缴费/退费均记录到 `finance` 表，缴费时同步 `lesson_log` 增加课时。
- 课酬结算：`coach_settle` 按月统计教练课时数 × `hour_rate` 单价。
- **价格口径只有一个**：成交价以合同 `unit_price × total_lesson` 为准（发起时强制校验）；`course.price` 仅用于官网/前台展示，不参与任何结算与对账。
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
- **甲方经办人签名**：合同是双方行为，只有乙方签名 + 管理员点「确认生效」并不等于甲方签署。乙方签完后，后台合同详情页出现「甲方经办人签名」区（姓名 + 手写 canvas），签完落 `agency_sign_name/agency_sign_image/agency_sign_time/agency_sign_ip`，写入 `upload/sign/agency_*.jpg`，并**立即重生成存证快照**（快照里同时含双方签名要素）。未签经办人时：合同列表显示「甲方未签」红标、「确认生效」按钮替换为「签经办人」；`admin/contract_do.php?act=confirm` 也会拦下并回到详情页提示（防止直接拼 URL 绕过）。已生效合同允许重签（笔迹写坏/换经办人），覆盖旧签名图但保留操作日志，并通知学员。处理端：`admin/contract_agency_sign.php`。
- **到期 / 课时 / 待签提醒**：`lib/contract.php:contract_alert_scan()` 统一判定三类风险——生效合同 30 天内到期（含已逾期）、学员剩余课时 ≤ 2、合同发出 3 天仍未签署。后台仪表盘「合同 / 课时提醒」卡片直接展示并给续签入口；`cron/contract_alert.php` 每天把同样的结论写进学员站内通知（同一天同类型只发一次，可重复跑）。
- **模板版本**：内置默认模板当前为 v1.5（版本号见 `CONTRACT_TPL_VER`）；老库启动时自动升级——v1.0 旧稿（未经人工修改）整篇替换、v1.1 只替换旧统一句、v1.2 且退费条款仍是旧默认稿的整篇替换、v1.3 因引用已失效规范而整篇换成 v1.4、v1.4 缺《成都市体育发展条例》的整篇补齐、v1.4 的生效条件句换为「乙方在线签名 + 甲方经办人签名并盖章」（v1.5），人工改过并升过版本的一律保留。
- **合规口径**（内置默认模板 v1.4）：甲方证照与预收费监管账户入正文；线下培训结束不晚于 20:30；班次 ≤ 35 人、超 10 人配 2 名执教人员、高危项目 ≤ 20 人并配持证救护人员、人均 ≥ 5 ㎡；执教人员 5 类证书 + 背景审查（禁聘中小学、幼儿园在职教师）；单次收费不超过 3 个月或 60 课时且不超过 5000 元，禁培训贷、禁个人账户收款；退费按成都市口径——开课前 5 个工作日内按原渠道退还、开课后按已完成课时比例扣除并在 15 个工作日内退还、甲方原因须提前一个月告知并全额退剩余；另含 7 日无理由自愿加码、视频留存 90 日、极端天气熔断、保险与不免责、不满 14 周岁单独同意、电子签名效力与 SHA-256 存证、投诉渠道。

### 业务闭环（2026-12-15，`SCHEMA_VER=9`）

把「退费、补课、续签、导出」四件原本靠口头/微信在系统外走的事，全部收回系统内，每一步都留痕。

**退费审批流（`refund_apply` 新表 + `lib/refund.php`）**
- 口径区别：`admin/finance.php?act=refund` 是「已经决定、去执行」的直接记账；`admin/refund.php` 是「先申请、再审批、批完才出钱」。
- 状态机：`0 待审 → 1 已退款（生成 finance 退费流水 + lesson_log「退费返还」负数）→ 2 已驳回 / 3 已撤销`。
- 双重校验：申请时校验一次，审批通过前再校验一次（两次之间可能已经消课或退过钱）。共用 `refund_check()`：学员存在、金额 > 0、合同属于该学员且已签署/生效、课时不超学员余额也不超该合同剩余可退课时、金额不超该合同已收净额（`contract_paid()` 的 缴费−退费）。
- 通过时全程一个事务：写 `finance` + 写 `lesson_log` + 改申请单状态 + 记 `operation_log` + 通知学员（含邮件），任一步失败全部回滚。
- 学员端 `student/my_finance.php` 新增「退费申请进度」卡片，能看到待审/已退/驳回与审批意见。
- `refund_apply.contract_id` **故意不加外键**：0 表示「散单退费（没挂合同）」，SQLite 外键会把 0 当非法引用而拦住，等于让人再也退不了没合同的课时。

**补课闭环（`leave_apply.makeup_schedule_id / makeup_at`）**
- 请假通过 → 请假列表出现「安排补课」→ 跳到排课表单（学员/教练/场地/课程已按原课预填）→ 建好排课后自动把 `leave_apply` 与新排课绑定，并给学员发「补课已安排，补课当天照常计 1 课时」。
- 课时口径不变：请假当天不扣课时，补课当天照常扣 1 课时 —— 等于把这节课挪到补课那天上。
- `makeup_at` 存的是**补课上课时间**（不是安排时刻），列表「已补课 + 时间」直接读它。
- 一次请假原则上补一次：已有补课且那节课没被取消时，重复提交返回「已安排」（幂等，不重复发通知）；原补课被取消（`status=3`）才允许重排。
- 状态文案统一由 `lib/leave_audit.php:leave_makeup_meta()` 给出，避免列表和别处各写一套判断。

**合同一键续签（`contract_do.php?act=renew`）**
- 入口：合同列表「已生效」行的「续签」按钮、合同详情页按钮区。仅 `status` 为 1/2 的合同可续（待签的先签掉）。
- 行为：**不动原合同**，复制出一份新合同——新编号、新令牌、`status=0`（待签署）、`expire_at=+7 天`、周期按原合同「结束日次日」起顺延同样天数、正文用**当前模板**重渲染（条款升过版，续签不该套旧条款）、`template_ver` 记当前版本、备注写「续签自 原编号」。编号唯一冲突自动换号重试 5 次。
- 为此 `contract` 表新增 `start_date / end_date`：此前培训期限只渲染进正文、库里不留，续签拿不到原周期只能退化成「从今天起 365 天」。历史合同用 `php db/backfill_contract_term.php`（支持 `--dry`）从正文里把期限补回字段，取不到的保持为空并逐条打印，绝不猜。

**CSV 导出（`lib/export.php` + `admin/export.php`）**
- 六个出口：学员名册、财务流水（按月）、课时流水（按月）、合同台账、签到明细（按月）、退费申请；入口分别挂在对应列表页的按钮区，课酬结算沿用 `admin/coach_settle.php?act=export`（带教练手机号与实时课时，避免两套口径）。
- 两个必须处理的坑：加 UTF-8 BOM（否则 Excel 打开中文列名乱码）；单元格以 `= + - @` 开头时前置单引号（否则学员姓名写成 `=1+1` 会被 Excel 当公式执行）。
- 只读操作，但仍要求管理员登录；`type` 走白名单，不会被用来「导出任意表」。

**其他**
- `config.php` 新增 `SYNC_AUTOPUSH_REQ = false`：云端同步长期不可用，请求收尾再等一次网络超时只是拖慢响应、还往队列里堆注定失败的项。需要恢复时改成 `true` 即可，收尾钩子仍是原来的 `sync_shutdown_function`。
- `SCHEMA_VER` 本轮 7 → 8 → 9：v7 建 `refund_apply` 与补课两列；v8 去掉 `refund_apply.contract_id` 外键；v9 给 `contract` 加 `start_date/end_date`。升级后记得跑一次 `php db/upgrade.php`。

### 教学服务与运营（2026-12-16，`SCHEMA_VER=11`）

一次性补齐 14 项：教学侧（点评、成长档案、请假配额）、运营侧（候补、监管台账、看板、体验课漏斗）、数据侧（软删回收站、日志变更对照、备份校验、打印凭证）。**全部零新增依赖**，仍然原生 PHP + SQLite。

**课后点评 `lib/review.php`**
- 生成时机：`admin/schedule_do.php` / `coach/schedule_do.php` 的「完成上课」分支，在扣完课时后调用 `review_ensure_for_schedule()` 为每位到场学员生成占位记录；`UNIQUE(schedule_id, student_id)` 保证重复完成不会重复生成，返回值为本次新增条数。
- 状态与动作：`0 待填 → 1 已发布`；家长 `review_score()` / `review_ack()` 只写评分与回执，不改教练正文；`score ≤ 3` 时往 `message` 表写一条站内消息并记日志（`message` 表的已读列是 `is_read`，不是 `status`）。
- 三端入口：`admin/review.php`（统计 + 代填 + 教练满意度排行）、`coach/review.php`（待填 / 已发布）、`parent/review.php`（点评 + 回执）、`student/my_eval.php`（打分 + 已阅），四处的越权校验都要求 `student_id` 与登录身份一致。

**成长档案 `lib/eval.php`**
- `student_eval` 存五项体测 + `tech` JSON（8 项 A~D）；`eval_save()` 带 before/after 写日志；`eval_trend()` / `eval_tech_delta()` 输出趋势与升降，页面用内联 SVG 画 sparkline，不引第三方图表库。

**请假配额与候补 `lib/leave_policy.php`**
- `leave_policy` 单行表（`CHECK(id=1)`）存每月次数、提前小时数、补课有效期、是否自动进池；`leave_can_apply()` 在 `student/leave_apply_do.php` 提交前校验，不通过直接拦下并记日志。
- 审核通过后按开关 `wait_add()` 自动入池；`wait_slots()` 列出未来 14 天未满班排课供人工撮合；`wait_mark()` 绑定到具体排课后进入已安排状态。

**预收费监管 `lib/supervise.php`**
- `supervise_flow` 三类流水：`1 存入 / 2 消课 / 3 退费`；`sup_check_new()` 三重校验：单次金额不超过 `sup_amount_max`（默认 5000，可后台覆盖）、同一学员 90 天累计不超过上限 ×2（防拆单）、存入总额不超过合同金额。
- `sup_overview()` 的「未消课时」= 生效合同课时 − 归属到该合同的已消耗课时，口径与 `lesson_log.contract_id` 一致。

**看板与漏斗**
- `admin/report.php` 页首「经营看板」五项：续费率（近 90 天到期生效合同中后续又签新合同的比例）、满班率（已上完节数实排人次 ÷ 节数 ÷ `class_size_max`）、教练人均课节、客单价、点评满意度；每项下方印口径说明。
- `admin/trial_admin.php` 重写：`trial_book` 增 `source / visit_at / convert_at / student_id / follow_note / owner`，`convert` 必须选中学员才能成交，顶部按渠道统计预约→到访→成交转化率。

**软删除与回收站 `lib/trash.php`**
- 白名单 13 张表加 `deleted_at / deleted_by`；`trash_delete()` 前 `trash_precheck()`：学员有未完成排课或未结合同、教练有未完成排课直接拒绝。
- **口径统一**：列是 `TEXT NOT NULL DEFAULT ''`，软删写时间串、恢复写 `''`，所以全站过滤条件统一为 `IFNULL(deleted_at,'') = ''` —— 用 `IS NULL` 会让「删除后不可见」完全失效（恢复后记录写回 `''`，等值判断才算对）。
- `trash_purge()` 按天数清理，`admin/recycle.php` 提供列表、还原、清理；`admin/recycle_do.php` 另有通用 `act=del` 软删入口（`back` 参数白名单校验）。

**日志变更对照 / 备份校验 / 打印**
- `log_operation(type, content, target='', before=null, after=null)` 扩展后写 `before_json / after_json / target / ip`，数组自动 `json_encode` 并截断 4000 字；旧调用点无需改动。`admin/operation_log.php` 用 `<details>` 展开字段级差异，只列真正变化的字段。
- `lib/backup_verify.php`：把备份复制到临时目录，`query_only` 打开，跑 `integrity_check` + `foreign_key_check` + 逐表行数比对，`finally` 清理 `-wal/-shm`，全程不碰生产库。
- `admin/print.php`：`receipt`（缴费凭证）/ `cert`（结业证明）两种 A4 版式，`@media print` 适配，右下留盖章位；结业证明的合同取「该学员最近一份生效合同」，不是随便一条。

**迁移**
- `SCHEMA_VER` 10 → 11：新增 5 表 + 13 张表的软删列 + `trial_book` 6 列 + `operation_log` 4 列；`db/init.sql` 同步并在末尾写 `PRAGMA user_version = 11;`（空库建库直接就是 v11，不用再跑升级）。
- 升级后执行 `php db/upgrade.php`；本期实测：40 表 / 75 索引 / 54 触发器 / `integrity_check=ok` / `foreign_key_check` 0 行。

### 闭环补强（2026-12-16 第二批，`SCHEMA_VER=12`）

这一批只做「把已有的两个模块接起来」，不新增页面。

**退费 → 监管台账（`sup_auto_refund()`）**
- 问题是账目虚高：退款只写 `finance` 与 `lesson_log`，`supervise_flow` 一条不写，台账余额会一直显示「钱还在监管账户」。
- 现在 `lib/refund.php::refund_approve()` 与 `admin/finance_do.php` 的退费分支都在同一事务里调 `sup_auto_refund()`：只冲减台账里还存在的钱（`min(退款额, 当前余额)`），**绝不产生负余额**；该合同本来没纳入监管就静默跳过。
- 幂等靠备注去重：同一句备注已有 `type=3` 流水就跳过，重复点审批不会扣两次。
- `sup_add()` 的 `type=3` 增加「不超当前余额」校验，把负余额拦在入口。

**候补撮合 → 学员通知（`wait_mark()`）**
- 原来标记「已安排」只改库+写日志，学员毫不知情，等于白排。
- 现在标记成功后查排课的时间/课程/教练/场地，直接 `notice_to_student()` + 邮件：「你的补课已安排好……这节课照常计 1 课时」。通知失败只记日志，不影响落位。

**体验课成交 → 建学员 → 发起合同**
- 列表新增「新学员成交」按钮 → `admin/student.php?act=add&trial=<id>`（姓名手机预填）→ 保存后回写 `trial_book.student_id / convert_at / visit_at` → 自动跳 `admin/contract_edit.php?student_id=<new>`。
- 也就是说：一条线索从「成交」到「合同待签」不再需要手工重录两遍。

**定时备份 → 可恢复性（`cron/maintain.php`）**
- 备份后立刻调 `backup_verify()`，结果写 `logs/maintain.log`；失败时把告警写进 `web_setting.backup_alert`，后台首页顶部显示红条，人工校验成功后自动清除。
- 退出码把校验失败也算失败（`1`），crontab 那边能直接发现。

**低分点评 → 跟进闭环**
- `lesson_review` 增 `follow_status / follow_note / follow_at / follow_by`：家长打 1~3 分时自动置 `1 待跟进`，后台点评页多一列「跟进」，填结论（必填）后置 `2 已跟进`，可回退到待跟进。
- 点评页统计卡与筛选条都加了「待跟进 N 条」，排序把待跟进顶到最前 —— 待办跟着分走，低分不再沉底。

**顺手补的三个小闭环**
- 后台首页「可办结业」卡片：课时用完 + 有生效合同 + 没有待上课程，三条同时满足才列出，直接给「打印结业证明 / 续签新合同」。
- 监管台账「台账与财务对账」表：逐合同比 `supervise_flow(type=1)` 与 `finance` 净额，差额标红并给出判断（少记 / 记错合同）。
- 成长档案新增记录时可关联一条已发布点评（`student_eval.source_review_id`），对应「点评说了什么、体测有没有印证」。

**迁移与本轮修复**
- `SCHEMA_VER` 11 → 12；`db/init.sql` 同步（含 `PRAGMA user_version = 12`）。
- 顺带修掉一处历史脏数据：早期端到端测试创建又删除的管理员账号，在 `operation_log` 留下 3 条 `admin_id` 指向不存在用户的记录（`foreign_key_check` 报 3 处违规，自动备份校验因此一直标红）。已把这三条的 `admin_id` 置 `NULL`（`log_operation` 本身写的就是 `NULL`，不会再生），现在 `foreign_key_check` 为 0 行。

### 教学闭环与风险留痕（2026-12-16 第三批，`SCHEMA_VER=13`）

本批一共 12 项，全部围绕「少跑一趟、少一个电话、出事拿得出证据」。

**① 学员自助补课选位（`lib/makeup.php` + `student/makeup*.php` + `admin/makeup*.php`）**
- 过去补课靠后台点「找空位」再打电话问家长，沟通过程不进系统。现在学员端「申请补课」自己挑未来 14 天的可补时段提交申请，后台「补课申请」一键通过或驳回。
- 三条刻意的边界：**不自动通过**（班额有限，先到先得仍要人确认一次，否则两个学员能抢到一个位子）、**不在这里扣课时**（统一在「标记已上完」扣，避免补课生走另一套记账）、**不新建排课**（补课是加入已有的一节课）。
- 通过的判定：事务内重查班额、课程状态（仅 0/4）、该学员同时段是否已有别的课（撞了就拦，否则会重复扣课时）；已被人手工加进名单的直接置「通过」。通过后 `notice_to_student()` 通知，没邮箱也不会卡住流程。
- 状态机 `makeup_book.status`：0 待确认 → 1 已通过 / 2 已驳回 / 3 已取消。学员可撤销自己的待确认申请。

**② 课时预警前置到学员/家长端**
- 学员端首页按三级提示：≤0 红条（课时已用完，带「查看课时明细 / 申请补课」）、≤3 橙条（快用完了）、≤5 橙条。家长端概览表下方同样两档，并带机构咨询电话。

**③ 家长多孩切换（`parent/switch.php` + `auth.php::parent_kids()`）**
- 一个家长两个孩子是常态，以前只能退出再用另一个手机号登。现在按「同一 `guardian_phone` 下的在册学员」归集，多孩时 topbar 出现下拉切换器。
- 切换只接受当场重查出来的 id（防越权），每次切换写操作日志。登录仍要求知道其中一个孩子的手机号，等于第二道凭据。

**④ 流失与退费归因**
- `refund_apply.cause` 存原因标签（搬家/距离远、伤病停训、时间冲突、价格原因、换机构、课程不满意、孩子兴趣转移、其他）。后台退费页申请表单可直接选，列表显示徽章。
- 经营报表新增「8.6 退费原因分布」（近 12 个月已退款申请按原因归集笔数与金额）；提醒页新增「停课学员」卡片：已退款 + 退费后没有任何待上/已上排课 = 事实流失，列出原因分布、最后上课日和「挽回：录缴费」入口。

**⑤ 课程毛利（`admin/report.php` 8.5）**
- 按课程聚合：收入 = 人次 × `course.price`；教练成本 = 课时长 × 该课全部教练 `hour_rate` 之和；场地成本 = 课时长 × `court.cost_hour`（本版新增列，默认 0 = 未登记）。
- 时长异常（跨天/漏填）按 8 小时封顶，避免一条脏数据把整表算崩。「指标口径说明」表同步补了两行。

**⑥ 批量顺延排课（`admin/schedule_shift.php`）**
- 场馆维修、临时放假时，过去要一节课一节课改时间。现在填「原日期范围 / 顺延天数（或小时）/ 教练 / 课程」先出**预览**：逐条算新时间、预检维护期 + 教练冲突 + 场地冲突 + 学员冲突，撞了的标红并写原因，跳过不动。
- 执行时重新预检一遍（预览到执行之间可能有人抢位），事务内统一 UPDATE，只移动 `status=0` 的课，按实际移动的学员与教练发通知。

**⑦ 教练可排时段表（`lib/coach_avail.php` + `admin/coach_avail.php`）**
- `coach_avail` 两类记录：`kind=1` 每周可排时段（weekday+起止），`kind=2` 特定日期不可排。
- 用途两处：排课弹窗里「教练可排时段速查」（列各教练每周时段 + 近期不可排）；新增/编辑排课时用 `coach_avail_check()` 生成**提醒**写进日志 —— 只提醒不拦截，因为现实中总有临时调课。

**⑧ 伤病与知情记录（`lib/injury.php` + `admin/injury.php`）**
- `injury_log` 记学员、关联排课、教练、发生时间、等级（1 轻微 / 2 需就医 / 3 较严重）、情况描述、现场处置；写入后立刻通知家长，家长端/后台确认时记确认人、时间、意见。
- 这是运动培训最主要的纠纷来源：「我们不知道孩子受伤了」和「当天就通知并留了确认记录」在责任上是两件事。
- 学员档案里显示「异常记录 N 条（待确认 M）」并可直接跳转。

**⑨ 证件材料归档（`lib/student_file.php` + `admin/student_file*.php`）**
- 体检表、保险单、免责声明、证件扫描件按学员归档，扩展名白名单（pdf/jpg/jpeg/png/webp/doc/docx/xls/xlsx），随机重命名落 `upload/students/`。
- 该目录自带 `.htaccess` 的 `Require all denied`：**任何扩展名都无法直链访问**，只能走 `admin/student_file_get.php`（管理员登录 + realpath 必须落在该目录内 + 每次下载写日志）。
- 下载响应头的 MIME 只按扩展名判定（不信任入库时客户端报的 type，否则伪造 `text/html` 就是一个同源 XSS 口子），文件名用 `filename*=UTF-8''` 编码。删除 = 记录软删 + 文件当场物理删除（敏感材料留在盘上没意义）。
- **图片在弹窗内预览**（`admin/footer.php` 的通用 `openModal(title, html, wide)`，宽屏 900px）：列表里图片行给「查看」按钮，点开是 `<img src="student_file_get.php?id=x">`（同源请求自动带会话 Cookie，仍走鉴权），弹窗底部带「下载原图 / 新窗口打开」；非图片类型只给「下载」。`student_file_get.php` 对图片默认 `Content-Disposition: inline`，带 `dl=1` 时强制 `attachment` —— 这样"看"和"存"是两条明确路径，不会点一下就把文件存到下载文件夹。

**⑩ 大额退费双人复核（`refund_threshold()` / `refund_threshold_save()`）**
- 阈值存 `web_setting.refund_second_threshold`，0 = 关闭（小机构只有一个账号时也能正常退费）。
- 达到阈值时 `refund_approve()` 必须传第二复核人，且**不能等于审批人**、必须是启用中的管理员，否则返回 `needsecond` / `samesec`；通过后写 `second_by / second_at` 并进日志。

**⑪ 合同模板变量体检（`contract_template_lint()`）**
- 病根：`contract_render()` 对「不认识的变量」是静默替换成空串的。模板里把 `{{student_name}}` 打成 `{{student_nmae}}`，合同正文那一行就空白 —— 而合同已经发给家长签了。
- 现在用「成年」「未成年」两套示例数据各跑一次：两次都不认识的 → `unknown`（**保存时直接拒绝**，草稿回填不丢内容）；两次都渲染成空的 → `empty`（多为「资质与合规公示」没填，只提醒）；合同关键项没出现在正文里 → `required_missing`。
- 编辑页下方给完整的「可用变量一览」（31 个占位符 + 中文含义 + 示例值），不用再猜变量名。

**⑫ 学员同段冲突校验（`sched_student_conflicts()`）**
- 原来只校验教练与场地，漏了最要命的一项：**同一学员同一时段被排了两节课**（多人班 + 补课极易撞，撞了一次课扣两课时）。
- 现在新增/编辑排课、批量顺延、补课通过四处都会校验学员冲突；编辑时直接拦截（`msg=stuconf`），批量新增时跳过该条并计入失败数。

**本批对既有代码的修正**
- `site_config()` 的缓存从函数 `static` 移到 `$GLOBALS`，并新增 `site_config_forget()`：保存配置后同一请求内能立刻读到新值（此前「刚存完阈值、紧接着校验」会拿到旧值）。
- `lib/makeup.php` 补 `require_once lib/leave_policy.php`（`class_size_max()` 在那边定义，缺了会在提交补课时 500）。
- `auth.php::admin_page_perm()` 补登记本批 4 个新模块的权限：`makeup*` → `leave`、`injury*`/`student_file*` → `people`、`coach_avail*`/`schedule_shift*` → `schedule`。**该函数的兜底是 `@deny`，漏登记就是登录后 403（连超管也进不去）。**
- `admin/student.php` 健康告知行补了三处取数（异常记录条数、待确认条数、归档材料份数），否则页面会出 Notice。
- 修 3 处「返回地址拼 `&msg=`」的坏链接（`student_file_do.php`、`injury_do.php`）：`$back` 不带 `?` 时会拼成 `xxx.php&msg=err`。
- `db/init.sql` 补齐 `scan_diag` 表（一直只写在运行期建表里，用 init.sql 建空库时后台扫码诊断页会直接报错）。
- `_e2e.php` / `admin/user_do.php` 删管理员前先把 `operation_log.admin_id` 置 NULL（修外键孤儿的来源）；历史 5 条孤儿已清理，`foreign_key_check` 归 0。

**迁移与自检**
- `SCHEMA_VER` 12 → 13：新增 `coach_avail` / `makeup_book` / `student_file` / `injury_log` 四表；`student` 加 `health_note/health_ack_at/health_ack_by`，`court` 加 `cost_hour`，`refund_apply` 加 `cause/second_by/second_at`。执行 `php db/upgrade.php`。
- `db/init.sql` 同步到 v13（末尾 `PRAGMA user_version = 13`），已用「建空库 → 对比表清单」验证：与生产库业务表完全一致（42 张 + `sqlite_sequence`），`integrity_check=ok`、`foreign_key_check` 0 行。
- 新增两个自检入口（**仅 127.0.0.1 可访问，上线后可删**）：
  - `_selftest_login.php?as=admin|coach|student|parent` —— 一次性置登录态。注意三端会话按路径隔离（`PXADMIN/PXCOACH/PXSTU/PXPARENT`），脚本里必须手动 `session_name()`，直接用 `session_boot()` 拿到的是 `PHPSESSID`，写了也白写。
  - `_selftest_v13.php` —— 用 `VACUUM INTO` 复制一份库快照，在快照上跑 24 项功能断言（补课申请→通过→占位→防重、学员冲突、教练时段、异常记录→确认、退费双人复核、模板变量体检），生产库零影响。
- 本轮验证：236 个 PHP 文件 `php -l` 全通过；后台 44 页 / 教练 9 页 / 学员 10 页 / 家长 6 页 / 前台 14 页逐页请求，除 4 个设计内的守卫跳转（`db_admin/mail/backup` → 二次验证、`debug_tools` → 需开调试模式）与「单孩家长无切换目标」外全部 200 直出、无 Warning/Notice。

### 教学体验与经营闭环（2026-12-17，`SCHEMA_VER=14`）
本轮一次补齐 11 项高频实用功能（不含「管理员权限预设包」）：

| 编号 | 功能 | 入口 | 说明 |
| --- | --- | --- | --- |
| F1 | 学员批量导入 | 后台「学员管理 → 批量导入（CSV）」`admin/student_import.php` | 粘贴或上传 CSV（≤512KB、≤500 行，自动识别 UTF-8/GBK 与 BOM、首行表头可省），固定 11 列：姓名,手机号,性别,出生日期,级别,监护人姓名,监护人关系,监护人电话,电子邮箱,来源渠道,初始密码。先「校验并预览」逐行标红原因，再「确认导入」；校验复用 `lib/profile.php` 的 `v_name/v_phone/v_email/guardian_relations/profile_birthday_ok`，已存在手机号/同批次重复自动跳过；页内可下载示例 CSV（`?dl=sample`，走统一 `csv_out()`）。 |
| F2 | 教练自助登记可排时段 | 教练端「可排时段」`coach/avail.php` | 教练本人维护自己的每周可排 / 特定日期不可排（复用 `lib/coach_avail.php`），教练 id 只取会话、不信表单。 |
| F3 | 课前提醒 | `cron.php?job=remind` → `cron/remind.php` | 扫描「明天」状态 0 待上课 / 4 上课中 的未删排课，按学员（单人 + 多人班 `student_ids` 拆分）去重发站内通知，正文带「（课节#ID）」标记，同一天用 `notice_user` 内容 LIKE 去重；支持 `--dry` 干跑、`--day=N` 偏移；写 `logs/remind.log`。 |
| F4 | 课表导出 .ics | 学员端/教练端「我的课表」、家长端「课表」的「导出到日历（.ics）」`student/ics.php`、`coach/ics.php`、`parent/ics.php` | `lib/ics.php` 生成 RFC 5545 日历（UTC 时间、75 字节折行、已取消排课写 CANCELLED 事件），含课程/场馆/教练/时间，导出即导入手机日历。 |
| F5 | 支出登记 + 月度损益 | 后台「财务 → 支出登记」`admin/expense.php`、`admin/expense_do.php` | 按月份登记/删除支出（分类、金额、日期、支付方式、备注），页内给本月合计、分类汇总与近 6 个月趋势；月度损益并入报表 8.7（净收款 − 支出 − 课酬 = 当月利润）。 |
| F6 | 月结锁定 | 后台「财务 → 月结锁定」`admin/month_close.php`、`admin/month_close_do.php`、`lib/month_close.php` | 对已过完的月份「结账」并留存快照（收款/退费/净收/支出/课酬/利润/耗课）；锁定后该月的财务收款、课时调整、退费申请/审批、支出登记全部被拦截（`msg=locked`）；只有超管可「反结账」且必须填原因，写操作日志。 |
| F7 | 凭证打印留痕 | `admin/print.php` + 后台「财务 → 打印留痕」`admin/print_log.php` | 打印页三类凭证（缴费/退费凭证 `receipt`、结业证明 `cert`、学期成长报告 `report`）每次打开都记一条 `print_log`（doc_type、doc_id、单号、操作人、时间、IP）；同凭证第二次起页面顶部显示红色「重打提示」并注明首次打印时间，同时写 `operation_log`；退费凭证若对应退费申请不是「已退款」状态则盖「作废」斜水印。 |
| F8 | 学员来源渠道 | 后台学员档案/新增/编辑表单 + 列表筛选「来源」，报表 8.8 | `lib/profile.php::stu_sources()` 枚举 8 项（老生转介绍/朋友推荐/地推活动/线上广告/公众号·朋友圈/路过到店/体验课成交/其他），`student.source` 保存；列表可按来源筛选（含「未登记」）；报表 8.8 按来源统计累计人数、占比与本期新增。 |
| F9 | 请假通过自动推补课位 | `lib/leave_audit.php`（act=pass） | 审批通过时用 `makeup_slots($pdo,$sid,14,$courseId)` 取该课程近 14 天最多 3 个可补位时段，拼进发给学员的请假结果站内通知正文，学员可在「申请补课」直接选位。 |
| F10 | 学期成长报告打印 | 后台学员档案「成长报告」→ `admin/print.php?type=report&id=` | 汇总学员基本档案、合同与累计购课/耗课、出勤统计、教练点评（最近 5 条与平均分）、成长档案（身高体重握力立定跳远等最近 4 条），可打印/另存 PDF，同样计入打印留痕。 |
| F11 | 健康告知「教练已确认」留痕 | 教练端「我的学员」`coach/my_student.php` → `coach/health_ack_do.php` | 在监护人已确认的基础上，教练可点「我已阅读并确认」（校验该学员身体告知非空、且该教练与该学员存在排课关联），写 `student.health_coach_by/health_coach_at` 与操作日志，页面显示绿色「教练已确认」徽章。 |

**迁移与权限**
- `SCHEMA_VER` 13 → 14：新增 `expense`（支出登记）、`month_close`（月结快照）、`print_log`（凭证打印留痕）三表及索引 `idx_expense_date`、`idx_print_doc`；`student` 加 `source`（来源渠道）、`health_coach_by`、`health_coach_at` 三列及索引 `idx_student_source`。`lib/schema.php` 与 `db/init.sql` 同步（`PRAGMA user_version = 14`）。
- 菜单与权限：`admin/header.php` 在「人员」组加「批量导入学员」、在「财务」组加「支出登记 / 月结锁定 / 打印留痕」；`auth.php::admin_page_perm()` 的 `$exact` 登记 `expense.php/expense_do.php/month_close.php/month_close_do.php/print_log.php => finance`（`student_import.php` 由 `student` 前缀归入 `people`）。
- 错误文案 `lib/error_messages.php` 新增 `admin.expense`、`admin.month_close`、`admin.student.import`、`coach.avail` 四个站点，并给 `admin.finance`、`admin.student.view`、`admin.refund` 补 `locked` 文案。

**本轮验证**
- 全部新增/修改 PHP 文件 `php -l` 通过；本地起 `php -S` 自测：`admin/expense.php`、`admin/month_close.php`、`admin/print_log.php`、`admin/student_import.php`（含 `?dl=sample` 返回 `text/csv` 200）、`admin/report.php`、`coach/avail.php`、`coach/ics.php`、`student/ics.php`、`parent/ics.php` 全部 200 直出、无 Warning/Notice；`admin/print.php?type=report&id=1` 连续两次打开，`print_log` 正确记 2 条且第二次出现重打提示（测试记录已清理）；`cron/remind.php --dry` 干跑输出正常；`mc_snapshot()` 返回完整快照字段。自测用的 `zz_selftest_login.php`、`logs/_t.*`、`logs/_srv.*` 已删除。
- 注意：`admin/student_import.php` 的示例下载分支必须放在 `require header.php` 之前处理，否则页面 HTML 已输出、响应头无法改写，浏览器/`Invoke-WebRequest` 会拿到被污染的内容。

### 家长端
- 入口 `parent_login.php`（前台页脚也有「家长入口」）：用**监护人手机号 + 学员手机号**登录，不需要短信或验证码；只有档案里登记了监护人的学员可进入，登录同样受账号维度限流。
- 页面：`parent/index.php`（孩子概览、待签合同、未来 7 天课表、未读通知）、`parent/schedule.php`（按月只读课表 + 出勤）、`parent/contract.php`（全部合同 + 待签合同二维码/签署链接）、`parent/notice.php`（站内通知，打开即标已读）、`parent/switch.php`（多孩切换）、`parent/logout.php`。
- **多孩切换**：按「同一监护人手机号下的在册学员」归集，多孩时 topbar 出下拉；只接受当场重查出的 id（防越权），每次切换写日志。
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

## 性能与运维（2026-12-10 新增，2026-12-13 重构）

### 请求路径瘦身（2026-12-13）
- **建表逻辑移出请求**：`schema_split_sql()` / `schema_core_ddl()` / `ensure_schema()` 全部搬到 `lib/schema.php`，请求不再加载。`db()` 每次只查一条 `PRAGMA user_version`，落后于 `config.php:SCHEMA_VER` 才按需加载并补结构。
- **升级脚本 `db/upgrade.php`**：`php db/upgrade.php` 一次做完「补表/补列/补索引 → 写 user_version → ANALYZE → 打印完整性检查」。**改表结构时改 `lib/schema.php` 并把 `SCHEMA_VER` 加 1，然后跑一次本脚本。**
- 实测：`config.php` 从 84KB 降到 41KB，单次加载 8.9ms → 5.2ms。

### 会话不再全程占用
- 统一入口 `session_boot()`（`config.php`）：先设 `httponly/samesite/secure` 再 `session_start()`，全站唯一的启动点。此前 `config.php` 末尾另有一次自启，导致顶部 4 条 `ini_set` 被判无效（历史日志 197 条告警），等于安全参数在部分请求上没生效。
- 鉴权完成后 `require_*_login()` 在 GET 请求上调用 `session_release()` 提前放锁，身份读进 `$GLOBALS['__auth_*']` 复用；页面确需写会话时用 `sess_set()`。同一账号多标签页不再互相排队。
- `_last_active` 写库改成 60 秒最多一次，避免每个请求都把会话写脏。

### 传输压缩（gzip，不是缓存）
- 根 `.htaccess` 加 `mod_deflate`（文本类才压，图片/字体/压缩包不压）。
- PHP 兜底 `app_gzip_buffer()`（`config.php`）：宿主没开 mod_deflate 时按 `Content-Type` 白名单压缩，跳过图片、下载、302 与已带 `Content-Encoding` 的响应。
- 实测首页 22.1KB → 6.99KB（-68%）。

### 二维码改为按需生成
- 一张 160px 二维码约 70ms（纯 PHP 算矩阵）。原来 contact.php 页内同步生成 3 张 ≈ 200ms、安全设置页的折叠二维码每页白算 145ms。
- 现在统一走图片端点：公开页 `qr.php`（白名单：`vcard/book/share/wechat/contract`，不接受任意文本，合同 token 必须真实存在）、后台 `admin/db_admin_qr.php`（需管理员 + 第二重验证，`pending=1` 取待绑定密钥）。
- 实测：contact.php 165ms → 16ms，安全设置页 145ms → 24ms。

### 分页
- `lib/paginate.php` 提供 `page_ctx()` / `pager_html()`：`?page=N`、`?per=50`（限制 10~200），翻页链接自动继承当前全部筛选参数。
- 已接入：学员列表（20/页）、合同列表（20/页）、课时流水（50/页）、财务明细（30/页）、操作日志（50/页）。
- 列表页总数与当页数据合并成一条 SQL（`COUNT(*) OVER()`，SQLite 3.28+），省掉一次全表统计。

### 索引
- 组合索引按「筛选 + 排序」的实际用法补：`contract(student_id,status)`、`finance(contract_id)`、`finance(created_at)`、`notice_user(student_id,is_read)`、`lesson_log(created_at)`。
- 2026-12-13 补齐外键列索引：`trial_book(course_id)`、`schedule_template(course_id/court_id/student_id/coach_id)`、`contract(status,expire_at)`（合同到期提醒走范围扫描）。
- 索引写在 `lib/schema.php` 与 `db/init.sql` 两处（新建库 / 升级库各走一条路，两处必须同步），由 `db/upgrade.php` 或 `ensure_schema()` 补齐。

### SQLite 连接参数
- `cache_size=-16000`（16MB 页缓存）、`mmap_size=256MB`、`temp_store=MEMORY`、`synchronous=NORMAL`（WAL 下断电最多丢最后一个事务，不损库）、`busy_timeout=60000`。

### 维护脚本 `cron/maintain.php`
- 每次执行：`ANALYZE`（刷新优化器统计，索引才不会白建）→ 用 `VACUUM INTO` 生成一致性快照到 `db/backup/db_YYYYmmdd_His.db`（WAL 模式下别直接复制 .db 文件）→ 轮转清理（保留最近 14 份 + 每月 1 份，最多 6 个月）。
- 需要时加 `--vacuum` 回收空洞（会短时锁库，建议每周一次）。
- crontab 示例：`10 3 * * * /usr/bin/php /站点路径/cron/maintain.php >> /站点路径/db/maintain.log 2>&1`
- 合同提醒脚本同理：`0 8 * * * /usr/bin/php /站点路径/cron/contract_alert.php`（支持 `--dry` 只预览不写库）。

---

## 合规与法律文件（四川·成都口径）

### 单一真源 `lib/legal.php`
机构名称、办学许可证号、统一社会信用代码、法定代表人、办学地址、主管部门与监督电话、投诉电话、预收费监管账户、开户银行、机构责任保险 —— 这 11 项在**合同、服务协议、隐私政策、收费公示、页脚公示**五处都要出现。全部集中在 `lib/legal.php`，取值来自 `web_setting` 表的 `legal_*` 键，后台「网站基础信息 → 资质与合规公示」一处维护。

| 函数 | 用途 |
| --- | --- |
| `legal_info()` | 返回全部合规字段（含协议版本/生效日期） |
| `legal_val($key, $empty)` | 取单项，空值显示「未公示」而不是空白 |
| `legal_public_table()` | 11 行机构公示表 |
| `legal_basis()` | 制定依据清单（12 条法规） |
| `legal_consent_field($ctx, $needMinor)` | 表单同意勾选（可选择附带监护人确认） |
| `legal_consent_ok()` / `legal_guardian_ok()` | 服务端校验，前端 `required` 只防手滑 |

> `legal_*` 字段默认为空，页面显示「未公示 / 未投保」—— 这是自查清单，不是 bug。上线前必须在后台填实，否则合同甲方主体信息不完整。

### 三个公开页
- `terms.php` 用户服务协议（14 章）：资质公示、服务内容与班额、收费与资金监管、电子签名效力、考勤请假、退费、转课延期、安全与风险、个人信息与肖像、知识产权、禁止行为与监督、违约、争议解决。
- `privacy.php` 个人信息保护政策（10 章）：8 类信息收集表（类别/字段/目的/是否必需）、合法性基础、不满十四周岁专章、委托处理与共享、存储期限、安全措施、权利与答复时限、Cookie、政策更新。
- `refund.php` 收费与退费公示（8 章）：收费项目**从 `course` 表实时读取**、5000 元与 3 个月/60 课时上限、监管账户与缴费渠道、票据、五类退费情形与时限、办理流程、调价规则、投诉渠道。

三者页脚都挂「制定依据」表，页脚 `footer.php` 另有 `.footer-legal` 公示行与三个入口链接。

### 合同模板 v1.5（`lib/contract.php`）
相对 v1.2 的实质修正：把「剩余课时费用的 90% / 80% 阶梯退费」改成成都市口径的**按已完成课时比例扣除**（旧写法低于监管要求，属对消费者不利的格式条款，有被认定无效的风险）。
v1.3 → v1.4 的修正是**依据换版**：原《课外体育培训行为规范》已于 2024-12-14 失效，现行为国家体育总局《青少年体育培训行为规范》（2026-11-01 施行、有效期 5 年），合同依据、执教人员 6 类证书表述（社会体育指导员技术等级证书、人社部备案人才评价机构的职业技能等级证书等）随之更新；同时补齐背景审查（含禁聘中小学、幼儿园在职教师）、高危项目每班次 ≤20 人且配持证救护人员、视频留存 ≥90 日、急救与安保人员、极端天气熔断、年度应急演练、场所责任险等条款，并点名《成都市体育发展条例》。
v1.4 → v1.5 的修正只动一处但很关键：生效条件由「乙方在线签名 + 甲方确认」改为「**乙方在线签名 + 甲方经办人签名并加盖公章**」——「管理员点了确认按钮」不能代表甲方签约主体的意思表示，经办人笔迹 + 姓名 + 时间 + IP 才构成可核验的甲方签署。

`contract_ensure_seed()` 升级策略（六步，均不覆盖人工改过的正文）：
1. `version='v1.0'` 且正文不含 `{{guardian_clause}}` → 判定为旧系统稿，整篇替换为当前默认稿；
2. 正文仍含旧统一句「乙方本人或者其法定代理人代为在线签名」→ 只替换该句；
3. `version='v1.2'` 且仍含「按剩余课时费用的百分之九十退还」→ 整篇替换为当前默认稿；
4. `version='v1.3'` 且仍含「课外体育培训行为规范」→ 依据已失效，整篇替换为 v1.4；
5. `version='v1.4'` 但正文未列《成都市体育发展条例》→ 同期补齐；
6. `version='v1.4'` 且仍含旧的生效条件句 → 只替换该句并升版本号为 v1.5。

模板版本号统一由 `CONTRACT_TPL_VER` 常量提供，改模板只改这一处。

**模板变量体检（v13 新增，`contract_template_lint()`）**：`contract_render()` 对未定义变量是静默替换为空串，写错一个字母，合同正文就少一句话而没人察觉。现在保存前跑一次体检 —— 用「成年 / 未成年」两套示例数据各渲染一次，两次都不认识的占位符直接拒绝保存（草稿回填，正文不丢），两次都取不到值的只提醒（多为「资质与合规公示」未填），合同关键项缺失也提醒。编辑页另附 31 个可用变量的中文含义与示例值。

### 同意勾选已接入的表单
`trial_book.php`（含监护人确认）、`message.php` 均渲染 `legal_consent_field()`，对应 POST 端 `trial_book_do.php` / `message_do.php` 调用 `legal_consent_ok()`（预约另判 `legal_guardian_ok()`），未勾选直接回跳并提示「请先阅读并勾选同意…」。

### 教练合作协议
`admin/coach_agreement.php` 的默认正文已扩到 12 条：执教资质（5 类证书）、未保法第 62 条与行为规范第 16 条背景审查、教学职责与禁止体罚/私收费用、安全与急救（含熔断建议）、个人信息与保密、肖像与作品、课时费结算、继续教育与 90 学时、排他合作与商业秘密、违约责任、期限与解除、争议解决。

### 依据清单（页面「制定依据」同源，只收现行有效文件）
民法典（496 / 1019 / 1198–1201）、体育法（2022 修订）、未成年人保护法（第 62 条）、个人信息保护法（第 31 条）、电子签名法（13 / 14 条）、民办教育促进法、校外培训行政处罚暂行办法（教育部令第 53 号）、教监管〔2022〕4 号非学科类意见、教监管函〔2021〕2 号预收费监管通知、国家体育总局《青少年体育培训行为规范》（2026-11-01 施行）、教育部与市场监管总局《中小学生校外培训服务合同（示范文本）》（2021 修订版）、儿童个人信息网络保护规定、成都市体育发展条例（2025-06-01 施行）、成都市非学科类校外培训机构预收费监管工作实施细则（试行）（成文广旅发〔2023〕15 号）、四川省双减实施方案。

> 维护提醒：法律依据清单写在 `lib/legal.php:legal_basis()`，页脚三张「制定依据」表共用，**改一处即可**。收录标准是「现行有效」，失效文件不要留在表里 —— 原《课外体育培训行为规范》（2024-12-14 失效）与川教函〔2022〕709 号（有效期届满）都已按此原则移除；省级体育类审批与场所设置标准按属地体育行政部门现行细则执行。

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
- 校验失败返回 HTTP 403（`csrf_check()` 用 `hash_equals()` 比对，防时序侧信道）。
- ⚠️ 2026-12-13 之前 `csrf_check()` 是**空实现直接放行**（历史遗留），等于全站写操作没有防护；现已恢复真实校验，`admin/tax_do.php` 是当时唯一漏加 token 的端口，已补齐。

### 安全响应头
- `X-Content-Type-Options: nosniff`、`X-Frame-Options: SAMEORIGIN`、`Referrer-Policy: same-origin`（`config.php` 顶部统一输出）。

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
- **学员材料（v13）另走一道门**：落 `upload/students/`，该子目录 `.htaccess` 是 `Require all denied`（连图片也不给直链），下载只能经 `admin/student_file_get.php`（管理员登录 + realpath 校验 + 下载日志）；响应头 MIME 只按扩展名判定，不信任入库的客户端 `type`。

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
db/               读写（PHP 进程可写，用于创建/更新数据库）
upload/           读写（图片上传）
upload/students/  读写（学员材料；目录内需可写，且必须保留其 .htaccess）
其余目录           只读
```

### Apache 模块要求
- `mod_rewrite`（伪静态）
- `mod_authz_core`（访问控制，Apache 2.4）
- `mod_dir`（DirectoryIndex）
- `mod_deflate`（传输压缩；未加载时由 `config.php` 的 PHP 端兜底，不影响功能）
- `AllowOverride All`（至少 `AuthConfig`）—— `upload/.htaccess` 与 `upload/students/.htaccess` 依赖它；主机未放开时这两份规则**静默失效**，学员材料会被直链下载。

### 非 Apache 部署（nginx / Caddy / php -S）
`.htaccess` 在这些环境里不生效，学员材料目录必须自行加拒绝规则，否则拿到文件名就能下载体检表与证件扫描：
```nginx
location ^~ /upload/students/ { deny all; return 403; }
location ^~ /backup/          { deny all; return 403; }
```

### 部署后必须执行一次：结构升级
```bash
php db/upgrade.php
```
补表 / 补列 / 补索引 → 写入 `user_version` → `ANALYZE`。看不清升级结果时它会把表/索引/触发器数量与完整性检查一并打印出来。
**以后每次改表结构**：改 `lib/schema.php`，把 `config.php` 里的 `SCHEMA_VER` 加 1，再跑一次本脚本。请求路径不再做结构体检，漏跑会表现为「新字段读不到」。

历史数据一次性维护脚本（跑一次即可，可重复跑）：

```bash
php db/backfill_contract_term.php --dry   # 先看会改什么
php db/backfill_contract_term.php         # 从合同正文回填 start_date / end_date
```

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
| `SCHEMA_VER` | `config.php` | `18` | 库结构版本，与 `PRAGMA user_version` 比对，落后才提示升级 |
| `SYNC_AUTOPUSH_REQ` | `config.php` | `false` | 请求收尾是否推送云端同步。云端长期不可用时关闭，避免每个请求白等一次网络超时 |
| `SYNC_AUTO_MAX_TRIES` | `config.php` | `5` | 同步队列项最大重试次数，达到后后台显示「同步已中断」 |
| 时区 | `config.php` | `Asia/Shanghai` | `date_default_timezone_set` |

### 站点配置
所有站点信息（名称、联系方式、备案号等）存储在 `web_setting` 表，通过后台「基础信息」页管理，无需改代码。

---

### 课后点评照片（2026-12-22，`SCHEMA_VER=18`）

- **流程**：教练提交点评 / 管理员代填 / 已发布点评补传时，可选 1~3 张照片（单条点评最多 9 张，原图 ≤5MB，jpg/png/webp/gif）。共享主机 `post_max_size=8M` / `upload_max_filesize=2M`，因此 `static/js/review_photo.js` 从源片原样复制从 SOI 到 SOS 的整个 JPEG 头（含 APP1 Exif / APP1 XMP / DQT / DHT / SOF，丢弃像素数据，通常几十 KB）作为 `meta_file[]`，并用 canvas 把图片压到 ≤20KB / ≤800px 替换上传。服务端以 `meta_file[]` 为权威源，用 `exif_read_data()` 解析**全部段全部字段**（不裁剪白名单），再解析 XMP 全部属性（含 DJI `drone-dji:*`），按 `RV{排课ID}_{学员ID}_{两位序号}.jpg` 编号落 `upload/`，**一张照片一个 jpg + 一个同名 .json** 保存完整 Exif/XMP 数据。旧版 `exif_json[]` 与压缩图本身只作兜底。
- **GPS 决策**：EXIF GPS 有效则直接用；若为全零占位（DJI 未记录定位时常见）则自动采用 XMP 的 `drone-dji:GPSLatitude/Longitude`（标注来源）；两者都无则明确显示「GPS 未记录（源片全零占位）」，不再显示误导性的 `0, 0`。页面提供「全部 Exif 详情」折叠区，可逐项核对全部字段。
- **超限提示**：`config.php::csrf_check()` 会识别 POST 体超过 `post_max_size` 导致 `$_POST` 被 PHP 丢弃的情况，返回 413「上传内容过大」而不是误报「请求已过期或来源不可信」。
- **存储**：`lesson_review_photo` 只存文件名、Exif 文件名、尺寸、字节、归属与软删状态，不存图片二进制；`db/init.sql` 与 `lib/schema.php` 双源同步。
- **鉴权**：`upload/.htaccess` 禁止直访 `.json`，原始 Exif 通过 `review_exif.php?photo=<id>` 鉴权读取（教练仅自己点评、家长/学员仅自己孩子、管理员需 `people` 权限）；页面直接展示缩略图与 Exif 摘要（含 GPS），家长/学员端只读无上传入口。
- **联动与删除**：点评移入回收站/恢复/彻底删除时，照片与同名 JSON 同步软删、恢复或清理；单张照片的「删除」是**硬删除**（`review_photo_delete()` 物理删除 `lesson_review_photo` 行 + jpg + 同名 Exif JSON，不可恢复，操作日志记录文件删除结果）。`config.php` 抽出 `image_compress_jpeg()` 供 `save_image()` 与本功能共用。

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
