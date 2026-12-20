# InfinityFree 部署清单

> 环境确认：PHP **8.4.28**、db/ 与 upload/ 可写、SMTP 双通道正常。
> 系统已按此环境做过适配（PHP 8.4 兼容修复 + 无 cron 兜底 + 长任务时限守卫）。

## 一、部署前（本地已完成）

- [x] PHP 8.4 兼容性：修复 `sync.php` 两处隐式 nullable 参数
- [x] 无 cron 兜底：后台访问时每天触发一次预警扫描（`lib/cron_trigger.php`）
- [x] 长任务时限守卫：批量导入每 20 行检查时间，接近 8 秒优雅停止（`lib/batch_guard.php`）
- [x] 邮件不依赖 `mail()`：SMTP API + 纯 Socket 本地 SMTP 双通道（已实测正常）
- [x] 环境自检页：`admin/host_check.php`

## 二、FTP 上传（关键！）

### ⚠️ 必须用「二进制模式」上传

InfinityFree 官方论坛有真实案例：**SQLite 数据库用文本模式上传会损坏**，报 `database disk image is malformed`。

| 文件 | 上传方式 |
|---|---|
| `db/badminton.db` | **二进制（Binary）**，上传后核对大小约 812KB |
| 所有 `.php` / `.js` / `.css` / `.htaccess` | 二进制 |
| `upload/` 下已有图片/合同快照 | 二进制 |

### 目录权限

- **不要手动 chmod**！InfinityFree 官方明确说改权限可能永久损坏账户
- 默认 FTP 上传的目录已可写（你已确认 db/ 和 upload/ 可写）
- 上传后跑 `admin/host_check.php` 确认"目录可写"全部正常

### 必须上传的关键文件

- 根目录 8 个 `.htaccess`（含 `db/.htaccess` 防数据库下载、`upload/.htaccess` 防脚本执行）
- `db/badminton.db`（二进制）
- `static/js/qr-pack.js`（唯一二维码库；qr.js/qrcode.js 已移到 backup/，不用传）
- 全部 PHP 文件（用 `_deploy_list.php` 生成清单核对，防漏传/0 字节）

## 三、部署后验证（按顺序）

1. 访问 `admin/host_check.php` —— 全部绿色（PHP 8.4.28、pdo_sqlite、目录可写、SMTP 配置）
2. 访问 `_lint.php`（Web 端）—— 无 0 字节文件、无语法损坏
3. 登录后台 → 检查左侧菜单完整、无 403（权限登记自检已内置在 `_health.php`）
4. 跑一次学员扫码签到（真机）—— 确认二维码生成与签到链路
5. 发一封测试邮件 —— 确认 SMTP 双通道在主机端也通
6. 访问 `admin/health_check.php` —— 看数据体检结果

## 四、InfinityFree 已知限制（已适配或可接受）

| 限制 | 影响 | 状态 |
|---|---|---|
| 无 cron | 预警/同步定时不跑 | ✅ 已加访问触发兜底；同步本身有请求收尾自动推送 |
| 禁用 `mail()` | 邮件发不了 | ✅ 系统不用 `mail()`，走 SMTP（已确认正常） |
| 单文件 10MB | 数据库上限 | ✅ 当前 812KB，远低于上限；host_check 页会监控余量 |
| PHP 执行 10 秒 | 长任务被掐断 | ✅ 批量导入已加时间守卫；导出当前数据量小 |
| CPU 受限、并发高峰暂停 | 多人同时操作变慢 | ⚠️ 小流量场景可接受 |
| 50,000 hits/日 | 超量临时停站 | ⚠️ 内部系统流量远低于此 |

## 五、长期建议

- 数据增长到 **接近 10MB** 或并发用户明显增多时，迁 MySQL（InfinityFree 免费提供，且不计 SQLite 的 I/O 配额）——但当前 2 个学员的场景完全不需要
- 定期从后台「数据库备份」下载 .db 到本地留存（InfinityFree 不保证免费账户的数据备份）
- 每次改代码后用 `php _run_all.php` 六层回归，部署后用 `_manifest.json` 比对文件一致性
