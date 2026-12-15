<?php
// 数据库自动初始化脚本 - 仅需执行一次，重复执行幂等
// 执行方式：浏览器访问 db/init.php 或命令行 php db/init.php
// 功能：建表+索引+触发器+默认管理员账号+官网默认内容

require __DIR__ . '/../config.php';
// schema_split_sql() 已搬到 lib/schema.php（请求路径不再加载它），这里显式引入
require_once __DIR__ . '/../lib/schema.php';

$pdo = db();

echo "开始初始化数据库...\n";

// 读取建表SQL
$sql = file_get_contents(__DIR__ . '/init.sql');

// ⚠️ 分句逻辑**不要在本文件里另写一份**：config.php 已有 schema_split_sql()，
//    它同样保护 CREATE TRIGGER … BEGIN … END; 内的分号。
//    以前这里有一套独立的状态机副本 —— 那就是「改一处漏一处」的隐患（用户铁律：
//    每次改数据库结构都要同步适配自修复程序），现在统一复用同一份实现。
$statements = schema_split_sql($sql);

$ok = 0;
foreach ($statements as $stmt) {
    $stmt = rtrim($stmt, ';');
    if ($stmt === '') continue;
    try {
        $pdo->exec($stmt);
        $ok++;
    } catch (PDOException $e) {
        echo "SQL执行失败: " . $e->getMessage() . "\nSQL前80字符: " . substr($stmt, 0, 80) . "\n";
    }
}
echo "SQL语句执行完成，共 {$ok} 条\n";

// 创建默认管理员账号（若不存在）
try {
    $admin = $pdo->query("SELECT COUNT(*) FROM users WHERE username='admin'")->fetchColumn();
    if ($admin == 0) {
        $hash = password_hash('admin123', PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users(username,password,realname,status,created_at) VALUES(?,?,?,1,?)");
        $stmt->execute(['admin', $hash, '系统管理员', date('Y-m-d H:i:s')]);
        echo "默认管理员已创建：账号 admin / 密码 admin123 （请登录后立即修改）\n";
    } else {
        echo "管理员账号已存在，跳过\n";
    }
} catch (PDOException $e) { echo "管理员插入失败: " . $e->getMessage() . "\n"; }

// 创建默认教练数据（若表为空）
try {
    if ($pdo->query("SELECT COUNT(*) FROM coach")->fetchColumn() == 0) {
        $pdo->prepare("INSERT INTO coach(name,avatar,intro,skill,phone,status,created_at) VALUES
            ('王教练','','国家级运动员退役，专注少儿启蒙','发球、网前小球','13800000001',1,?)")->execute([date('Y-m-d H:i:s')]);
        $pdo->prepare("INSERT INTO coach(name,avatar,intro,skill,phone,status,created_at) VALUES
            ('李教练','','十年教学经验，擅长战术提升','杀球、战术','13800000002',1,?)")->execute([date('Y-m-d H:i:s')]);
        echo "默认教练数据已插入：2名\n";
    } else { echo "教练数据已存在\n"; }
} catch (PDOException $e) { echo "教练插入失败: " . $e->getMessage() . "\n"; }

// 创建默认场地
try {
    if ($pdo->query("SELECT COUNT(*) FROM court")->fetchColumn() == 0) {
        $pdo->prepare("INSERT INTO court(name,type,status,maintain_start,maintain_end,created_at) VALUES
            ('1号场','室内',1,'','',?)")->execute([date('Y-m-d H:i:s')]);
        $pdo->prepare("INSERT INTO court(name,type,status,maintain_start,maintain_end,created_at) VALUES
            ('2号场','室内',1,'','',?)")->execute([date('Y-m-d H:i:s')]);
        echo "默认场地已插入：2块\n";
    } else { echo "场地数据已存在\n"; }
} catch (PDOException $e) { echo "场地插入失败: " . $e->getMessage() . "\n"; }

// 创建默认课程
try {
    if ($pdo->query("SELECT COUNT(*) FROM course")->fetchColumn() == 0) {
        $pdo->prepare("INSERT INTO course(name,type,price,`desc`,created_at) VALUES('少儿启蒙班','小班',1500,'6-12岁零基础入门',?)")->execute([date('Y-m-d H:i:s')]);
        $pdo->prepare("INSERT INTO course(name,type,price,`desc`,created_at) VALUES('成人私教课','私教',300,'一对一针对性训练',?)")->execute([date('Y-m-d H:i:s')]);
        $pdo->prepare("INSERT INTO course(name,type,price,`desc`,created_at) VALUES('青少年大班','大班',800,'限招12人',?)")->execute([date('Y-m-d H:i:s')]);
        echo "默认课程已插入：3门\n";
    } else { echo "课程数据已存在\n"; }
} catch (PDOException $e) { echo "课程插入失败: " . $e->getMessage() . "\n"; }

// 创建官网默认内容
try {
    if ($pdo->query("SELECT COUNT(*) FROM web_content WHERE type='intro'")->fetchColumn() == 0) {
        $pdo->prepare("INSERT INTO web_content(type,title,content,sort,is_top,visible,expire_at,status,created_at) VALUES
            ('intro','机构简介','阳光羽毛球培训中心，专业青少儿与成人羽毛球教学十年，国家级教练坐镇。',1,1,'all','',1,?)")->execute([date('Y-m-d H:i:s')]);
    }
    if ($pdo->query("SELECT COUNT(*) FROM web_content WHERE type='banner'")->fetchColumn() == 0) {
        $pdo->prepare("INSERT INTO web_content(type,title,content,sort,is_top,visible,expire_at,status,created_at) VALUES
            ('banner','阳光羽毛球培训中心','10年专注羽毛球教学',1,1,'all','',1,?)")->execute([date('Y-m-d H:i:s')]);
        $pdo->prepare("INSERT INTO web_content(type,title,content,sort,is_top,visible,expire_at,status,created_at) VALUES
            ('banner','专业教练团队','国家级运动员执教',2,0,'all','',1,?)")->execute([date('Y-m-d H:i:s')]);
    }
    if ($pdo->query("SELECT COUNT(*) FROM web_content WHERE type='notice'")->fetchColumn() == 0) {
        // 先在 PHP 端拼好到期时间字符串，再传入 SQL（避免在双引号SQL内 date() 不被解析）
        $expireAt = date('Y-m-d', strtotime('+30 days')) . ' 23:59:59';
        $pdo->prepare("INSERT INTO web_content(type,title,content,sort,is_top,visible,expire_at,status,created_at) VALUES
            ('notice','开课通知','2026年春季班火热报名中，欢迎试听！',1,1,'all',?,1,?)")
            ->execute([$expireAt, date('Y-m-d H:i:s')]);
    }
    echo "官网默认内容已插入\n";
} catch (PDOException $e) { echo "官网内容插入失败: " . $e->getMessage() . "\n"; }

// 创建网站基础信息默认配置（键值对，支持后台动态修改）
try {
    $defaults = [
        'site_name'        => ['阳光羽毛球培训中心', '网站名称（前台标题/Logo文字）'],
        'site_slogan'      => ['专业羽毛球教学 · 让运动更精彩', '网站副标题/标语'],
        'site_keywords'    => ['羽毛球培训,羽毛球教练,少儿羽毛球,成人羽毛球,羽毛球俱乐部', 'SEO关键词（meta keywords）'],
        'site_description' => ['十年专业羽毛球教学，国家级教练执教，提供少儿启蒙、成人私教、小班大班课程。', 'SEO描述（meta description）'],
        'contact_phone'    => ['021-XXXX-XXXX', '咨询电话'],
        'contact_email'    => ['service@example.com', '联系邮箱'],
        'contact_qq'       => ['', '客服QQ号'],
        'contact_wechat'   => ['', '客服微信号'],
        'contact_address'  => ['上海市XX区XX路XX号 阳光羽毛球馆', '机构地址'],
        'business_hours'    => ['每日 09:00 - 22:00', '营业时间'],
        'icp'              => ['', '备案号（如 沪ICP备XXXX号）'],
        'copyright'        => ['阳光羽毛球培训中心 · 上海 · 专业羽毛球教学十年', '页脚版权信息'],
        'logo_url'         => ['', '网站Logo图片URL（留空则使用文字Logo）'],
    ];
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM web_setting")->fetchColumn();
    if ($cnt === 0) {
        $now = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("INSERT INTO web_setting(skey,sval,remark,updated_at) VALUES(?,?,?,?)");
        foreach ($defaults as $k => $v) {
            $stmt->execute([$k, $v[0], $v[1], $now]);
        }
        echo "网站基础信息默认配置已插入：" . count($defaults) . " 项\n";
    } else {
        echo "网站基础配置已存在，跳过\n";
    }
} catch (PDOException $e) { echo "网站配置插入失败: " . $e->getMessage() . "\n"; }

// ============ 数据库迁移 ============
// ⚠️ 字段迁移**不在这里做**：coach.password / updated_at / hour_rate 等「后加列」
//    已统一收敛到 config.php 的 ensure_schema()（由上面的 db() 调用自动执行）。
//    以前这里有一份重复的 ALTER 逻辑，正是「改一处漏一处」的来源，现已移除。

// 设置数据库文件权限提示
echo "\n初始化完成！\n";
echo "数据库路径: " . DB_FILE . "\n";
echo "请修改 db/badminton.db 目录与文件权限为可读写\n";
echo "请登录后台 admin/login.php 账号 admin / 密码 admin123\n";
