<?php
// ============================================================
// 数据库管理模块 - 公共函数库
// 仅被 admin/db_admin.php 与 admin/db_admin_do.php 引用（本文件本身不可直接访问）
//
// 安全设计原则：
//   1. 表名/列名一律「白名单校验 + 双引号包裹」，杜绝 SQL 注入；
//   2. 任何写操作（增/删/改/SQL控制台）执行前自动全库备份，可回滚；
//   3. 全部动作写 operation_log，可审计；
//   4. 备份文件统一落在 db/bak/（该目录沿袭 db/.htaccess 的 deny all 策略）。
// ============================================================

// SQLite 标识符加双引号（内部双引号翻倍转义）
function dbm_q(string $ident): string {
    return '"' . str_replace('"', '""', $ident) . '"';
}

// 取全部用户表名（排除 sqlite_ 系统表），按名称排序
function dbm_tables(PDO $pdo): array {
    $rows = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
                ->fetchAll(PDO::FETCH_COLUMN);
    return $rows ?: [];
}

// 表名安全校验：必须符合标识符规范，且真实存在于当前库中；否则直接终止请求
function dbm_table(PDO $pdo, string $t): string {
    if ($t === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $t) || !in_array($t, dbm_tables($pdo), true)) {
        // 由 400 裸文本改为统一错误页（err_page 内部会对标题做 HTML 转义）
        err_page(400, '非法表名：' . $t);
    }
    return $t;
}

// 列信息（PRAGMA table_info：name/type/notnull/dflt_value/pk）
function dbm_cols(PDO $pdo, string $t): array {
    return $pdo->query('PRAGMA table_info(' . dbm_q($t) . ')')->fetchAll();
}

// 列名数组
function dbm_col_names(PDO $pdo, string $t): array {
    return array_column(dbm_cols($pdo, $t), 'name');
}

// 记录数统计（可带 WHERE）
function dbm_count(PDO $pdo, string $t, string $where = '', array $params = []): int {
    $sql = 'SELECT COUNT(*) FROM ' . dbm_q($t) . ($where !== '' ? ' WHERE ' . $where : '');
    $st  = $pdo->prepare($sql);
    $st->execute($params);
    return (int)$st->fetchColumn();
}

// 单元格值截断显示（换行/制表符折叠为空格）
function dbm_short($v, int $len = 100): string {
    $s = str_replace(["\r\n", "\r", "\n", "\t"], ' ', (string)$v);
    return ($len > 0 && mb_strlen($s) > $len) ? mb_substr($s, 0, $len) . '…' : $s;
}

// URL 构造（保持当前查询参数的常用字段）
function dbm_url(array $params): string {
    return site_url('admin/db_admin.php?' . http_build_query($params));
}

// ============================================================
// 自动备份：写操作前的安全网
// 返回备份文件名；失败抛异常（调用方应中止写操作）
// ============================================================
function dbm_backup(PDO $pdo, string $tag = 'auto'): string {
    $dir = dirname(DB_FILE) . '/bak';
    if (!is_dir($dir)) @mkdir($dir, 0744, true);
    // 备份目录独立声明拒绝外部访问（防止子目录未继承父级规则）
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht,
            "# 备份目录：一律禁止 HTTP 访问\n" .
            "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    // WAL 检查点，确保内存中数据落盘到主库文件
    try { $pdo->exec('PRAGMA wal_checkpoint(FULL)'); } catch (Throwable $e) { /* 忽略 */ }

    $name = 'db_' . preg_replace('/[^A-Za-z0-9_]/', '', $tag) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.db';
    $dst  = $dir . '/' . $name;
    if (!@copy(DB_FILE, $dst)) {
        throw new RuntimeException('自动备份失败，已中止本次写操作（请检查 db/bak 目录写入权限）');
    }
    // 清理旧备份：保留最近 40 份，且**绝不删除被操作记录引用的快照**。
    // 后者是「一键回滚」的依据 —— 若被清掉，界面上仍显示可回滚但文件已不存在。
    $keep  = function_exists('dbm_ops_keep') ? dbm_ops_keep() : [];
    $files = glob($dir . '/db_*.db') ?: [];
    usort($files, function ($a, $b) { return filemtime($a) <=> filemtime($b); });   // 最老的在前
    $deletable = [];
    foreach ($files as $f) {
        if (in_array(basename($f), $keep, true)) continue;
        $deletable[] = $f;
    }
    $over = count($files) - 40;
    if ($over > 0) {
        foreach (array_slice($deletable, 0, $over) as $f) @unlink($f);
    }
    return $name;
}

// 最近备份列表
function dbm_backups(int $limit = 5): array {
    $dir   = dirname(DB_FILE) . '/bak';
    $files = glob($dir . '/db_*.db') ?: [];
    usort($files, function ($a, $b) { return filemtime($b) <=> filemtime($a); });
    $out = [];
    foreach (array_slice($files, 0, $limit) as $f) {
        $out[] = ['name' => basename($f), 'size' => (int)filesize($f), 'time' => date('Y-m-d H:i:s', filemtime($f))];
    }
    return $out;
}

// 备份总数
function dbm_backup_count(): int {
    return count(glob(dirname(DB_FILE) . '/bak/db_*.db') ?: []);
}

// 判断 SQL 是否为「返回结果集」的语句
function dbm_is_query(string $sql): bool {
    return (bool)preg_match('/^\s*[\(\s]*(SELECT|PRAGMA|EXPLAIN|VALUES)\b/i', $sql);
}

// 危险 SQL 判定：返回警告文本（安全返回空串）
function dbm_danger(string $sql): string {
    $s = preg_replace('/\s+/', ' ', trim($sql));
    if ($s === '') return '';
    // 忽略字符串字面量中的关键字（粗略处理：去掉单引号内的内容）
    $probe = preg_replace("/'[^']*'/", "''", $s);
    if (preg_match('/\bDROP\b/i', $probe))   return '包含 DROP：将删除数据库对象（表/索引/触发器/视图），数据不可恢复！';
    if (preg_match('/\bTRUNCATE\b/i', $probe)) return '包含 TRUNCATE：将清空整表数据！';
    if (preg_match('/\bDELETE\s+FROM\b/i', $probe) && !preg_match('/\bWHERE\b/i', $probe)) return 'DELETE 语句没有 WHERE 条件：将清空整表数据！';
    if (preg_match('/\bUPDATE\b/i', $probe) && preg_match('/\bSET\b/i', $probe) && !preg_match('/\bWHERE\b/i', $probe)) return 'UPDATE 语句没有 WHERE 条件：将修改全表数据！';
    if (preg_match('/\bREPLACE\s+INTO\b/i', $probe)) return 'REPLACE INTO：会先删除冲突行再插入，可能丢失原有数据。';
    if (preg_match('/\bALTER\s+TABLE\b/i', $probe))  return '包含 ALTER TABLE：将修改表结构。';
    return '';
}

// 值类型归一化：数字列空值转 NULL，可空文本列空值转 NULL
// 返回 [是否成功, 值或错误信息]
function dbm_cast(array $col, string $raw, bool $forceNull): array {
    $name = $col['name'];
    if ($forceNull) {
        if ((int)$col['notnull'] === 1) return [false, "字段 {$name} 为 NOT NULL，不能设为 NULL"];
        return [true, null];
    }
    $ty = strtoupper((string)$col['type']);
    $isNum = (strpos($ty, 'INT') !== false || strpos($ty, 'REAL') !== false ||
              strpos($ty, 'NUM') !== false || strpos($ty, 'DEC') !== false || strpos($ty, 'DOUB') !== false);
    if ($isNum) {
        if (trim($raw) === '') {
            if ((int)$col['notnull'] === 1) {
                // 数字列不允许空字符串（SQLite 会存成脏数据），给默认值 0
                return [true, 0];
            }
            return [true, null];
        }
        if (is_numeric(trim($raw))) {
            return [true, (strpos($raw, '.') !== false) ? (float)$raw : (int)$raw];
        }
        return [false, "字段 {$name} 需要数字类型，当前值「" . dbm_short($raw, 30) . "」不是合法数字"];
    }
    return [true, $raw];
}

// ============================================================
// 表 / 字段 中文备注（元数据）
//   数据来源优先级：db/init.sql 注释（自动解析） ← db_admin_meta.php（人工覆盖补充）
//   这样 init.sql 里新增字段时写上 `-- 中文说明`，本模块自动就能显示，不必两处维护。
// ============================================================
function dbm_meta(): array {
    static $meta = null;
    if ($meta !== null) return $meta;
    $meta = [];

    // ---------- 1) 自动解析 db/init.sql ----------
    $file = dirname(__DIR__) . '/db/init.sql';
    if (is_file($file)) {
        $sql   = (string)@file_get_contents($file);
        // 以 "-- ============ N. 表名 中文名 ============" 为分块标记
        $parts = preg_split('/--\s*=+\s*\d+\./', $sql);
        foreach ((array)$parts as $i => $block) {
            if ($i === 0) continue;   // 第 0 块是文件头
            if (!preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*([^=]*?)\s*=/s', $block, $mh)) continue;
            $tb    = $mh[1];
            $label = trim($mh[2]);
            $pos   = stripos($block, 'CREATE TABLE IF NOT EXISTS ' . $tb);
            if ($pos === false) continue;

            // 表说明：CREATE TABLE 之前的注释行（如 lesson_log 上方的用途说明）
            // 注意：这里必须用 /\r\n|\r|\n/ 而不能用 \R —— PCRE 非 UTF 模式下 \R 会把字节 0x85
            //       当作换行符，而汉字「内」等字符的 UTF-8 编码末字节正是 0x85，会把中文注释切碎。
            $desc = '';
            foreach (preg_split('/\r\n|\r|\n/', substr($block, 0, $pos)) as $line) {
                $line = trim($line);
                if ($line === '' || strpos($line, '--') !== 0) continue;
                $txt = trim(ltrim($line, '- '));
                if ($txt === '' || strpos($txt, '=') !== false) continue;
                $desc = ($desc === '') ? $txt : ($desc . ' ' . $txt);
            }

            // 字段备注：列定义行尾的 `-- 说明`
            $fields = [];
            $body   = substr($block, $pos);
            // 截取到建表语句结束的 ");"（用正则定位，兼容 LF / CRLF 换行）
            $inner  = $body;
            if (preg_match('/^\);/m', $body, $mEnd, PREG_OFFSET_CAPTURE)) {
                $inner = substr($body, 0, $mEnd[0][1]);
            }
            foreach (preg_split('/\r\n|\r|\n/', $inner) as $line) {
                if (!preg_match('/^\s+`?([A-Za-z_][A-Za-z0-9_]*)`?\s+\S/', $line, $mf)) continue;
                $name = $mf[1];
                if (in_array(strtoupper($name), ['FOREIGN', 'PRIMARY', 'UNIQUE', 'CHECK', 'CONSTRAINT'], true)) continue;
                $c = '';
                if (preg_match('/--\s*(.+)$/', $line, $mc)) $c = trim($mc[1]);
                $fields[$name] = $c;
            }
            $meta[$tb] = ['label' => $label, 'desc' => $desc, 'fields' => $fields];
        }
    }

    // ---------- 2) 人工补充 / 覆盖 ----------
    $ovFile = __DIR__ . '/db_admin_meta.php';
    if (is_file($ovFile)) {
        $ov = @include $ovFile;
        if (is_array($ov)) {
            foreach ($ov as $tb => $o) {
                if (!is_array($o)) continue;
                if (!isset($meta[$tb])) $meta[$tb] = ['label' => '', 'desc' => '', 'fields' => []];
                if (!empty($o['label'])) $meta[$tb]['label'] = (string)$o['label'];
                if (!empty($o['desc']))  $meta[$tb]['desc']  = (string)$o['desc'];
                if (!empty($o['fields']) && is_array($o['fields'])) {
                    foreach ($o['fields'] as $f => $c) { $meta[$tb]['fields'][$f] = (string)$c; }
                }
            }
        }
    }
    return $meta;
}

// 单表中文名（无则返回空串）
function dbm_tbl_label(string $t): string {
    $m = dbm_meta();
    return (string)($m[$t]['label'] ?? '');
}

// 单表业务说明
function dbm_tbl_desc(string $t): string {
    $m = dbm_meta();
    return (string)($m[$t]['desc'] ?? '');
}

// 表 → 受影响的业务模块（用于「改完数据后去哪里核对」的联动提示）
// 返回 [ ['label'=>'学员管理', 'url'=>..., 'note'=>'...'], ... ]
function dbm_tbl_modules(string $t): array {
    static $map = [
        'student'       => [['label' => '学员管理', 'url' => 'admin/student.php',            'note' => '列表/档案页的姓名、手机、剩余课时、状态']],
        'coach'         => [['label' => '教练管理', 'url' => 'admin/coach.php',              'note' => '教练列表与授课统计']],
        'course'        => [['label' => '课程管理', 'url' => 'admin/course.php',             'note' => '课程价格与类型（前台课程页同步）']],
        'court'         => [['label' => '场地管理', 'url' => 'admin/court.php',              'note' => '场地可用状态与维护时段（影响排课校验）']],
        'schedule'      => [['label' => '排课管理', 'url' => 'admin/schedule.php',           'note' => '课表、状态与课时扣减依据']],
        'lesson_log'    => [['label' => '课时流水', 'url' => 'admin/lesson_log.php',         'note' => '课时唯一事实来源；改这里会触发学员剩余课时重算']],
        'finance'       => [['label' => '财务管理', 'url' => 'admin/finance.php',            'note' => '月度收支统计与欠费预警']],
        'leave_apply'   => [['label' => '请假审核', 'url' => 'admin/leave.php',              'note' => '待审数量与排课状态联动']],
        'notice_user'   => [['label' => '学员通知', 'url' => 'admin/web_config.php',         'note' => '学员中心的通知列表']],
        'message'       => [['label' => '留言管理', 'url' => 'admin/message_admin.php',      'note' => '前台留言与回复']],
        'trial_book'    => [['label' => '体验预约', 'url' => 'admin/trial_admin.php',        'note' => '前台体验课预约单']],
        'users'         => [['label' => '管理员账号', 'url' => 'admin/index.php',            'note' => '后台登录凭据与操作日志归属']],
        'operation_log' => [['label' => '操作日志', 'url' => 'admin/operation_log.php',      'note' => '后台操作留痕']],
        'web_content'   => [['label' => '内容配置', 'url' => 'admin/web_config.php',         'note' => '前台各栏目文案']],
        'web_setting'   => [['label' => '基础信息', 'url' => 'admin/site_config.php',        'note' => '站点名称、联系方式等']],
        'coach_settle'  => [['label' => '课酬结算', 'url' => 'admin/coach_settle.php',        'note' => '教练月度应发/已发放金额；改金额会直接改变结算单']],
        'schedule_template' => [
            ['label' => '排课模板', 'url' => 'admin/schedule_template.php', 'note' => '按月批量生成排课的固定班次定义'],
            ['label' => '排课管理', 'url' => 'admin/schedule.php',          'note' => '由模板生成的排课记录'],
        ],
        'attendance'    => [
            ['label' => '排课管理', 'url' => 'admin/schedule.php', 'note' => '考勤签到与课时扣减的核对依据'],
            ['label' => '学员管理', 'url' => 'admin/student.php',  'note' => '学员档案中的出勤记录'],
        ],
        'contract'      => [
            ['label' => '合同管理', 'url' => 'admin/contract.php',    'note' => '合同列表、状态与签署进度'],
            ['label' => '财务管理', 'url' => 'admin/finance.php',     'note' => '按 contract_id 汇总的已收 / 待收金额'],
            ['label' => '学员端',   'url' => 'student/my_contract.php', 'note' => '学员「我的合同」'],
            ['label' => '家长端',   'url' => 'parent/contract.php',   'note' => '家长查看与签署合同'],
        ],
        'contract_template' => [
            ['label' => '合同模板', 'url' => 'admin/contract_template.php', 'note' => '模板正文与启用状态（只影响新发起的合同）'],
            ['label' => '合同管理', 'url' => 'admin/contract.php',          'note' => '发起签约时的模板下拉'],
        ],
        'login_guard'   => [
            ['label' => '登录页', 'url' => 'admin/login.php', 'note' => '被锁定的账号会提示剩余锁定时间；删掉对应行即可手工解锁'],
        ],
        'sync_meta'     => [
            ['label' => '同步设置', 'url' => 'admin/supabase.php', 'note' => '云端同步状态与最近一次同步时间'],
        ],
        'sync_log'      => [
            ['label' => '同步设置', 'url' => 'admin/supabase.php', 'note' => '同步历史与失败原因'],
        ],
        'sync_conflict' => [
            ['label' => '同步设置', 'url' => 'admin/supabase.php', 'note' => '冲突列表与人工裁决'],
        ],
        'sync_queue'    => [
            ['label' => '同步设置', 'url' => 'admin/supabase.php', 'note' => '待推送队列；积压说明同步没跑或推送失败'],
        ],
        'sync_suppress' => [
            ['label' => '同步设置', 'url' => 'admin/supabase.php', 'note' => '同步回写时的临时抑制标记（正常应为空）'],
        ],
        'att_code_try'  => [
            ['label' => '学员端签到', 'url' => 'student/schedule.php', 'note' => '签到码输错次数与临时锁定'],
        ],
    ];
    $rows = $map[$t] ?? [];
    foreach ($rows as &$r) { $r['url'] = site_url($r['url']); }
    unset($r);
    return $rows;
}

// 受影响模块的中文名，拼成一行文本（用于写操作后的提示语）
function dbm_tbl_modules_text(string $t): string {
    $labels = [];
    foreach (dbm_tbl_modules($t) as $m) { $labels[] = $m['label']; }
    return $labels ? implode('、', $labels) : '';
}

// 单字段中文备注（未登记返回空串，页面显示「未登记」并提示去 db_admin_meta.php 补充）
function dbm_field_note(string $t, string $f): string {
    $m = dbm_meta();
    return (string)($m[$t]['fields'][$f] ?? '');
}

// 备注覆盖率统计（用于表清单页提示，便于发现没写注释的新字段）
function dbm_meta_stats(PDO $pdo): array {
    $meta = dbm_meta();
    $st = ['tbl_total' => 0, 'tbl_has' => 0, 'f_total' => 0, 'f_has' => 0, 'missing' => []];
    foreach (dbm_tables($pdo) as $t) {
        $st['tbl_total']++;
        if (dbm_tbl_label($t) !== '') $st['tbl_has']++;
        foreach (dbm_col_names($pdo, $t) as $f) {
            $st['f_total']++;
            if (dbm_field_note($t, $f) !== '') {
                $st['f_has']++;
            } else {
                $st['missing'][] = $t . '.' . $f;
            }
        }
    }
    return $st;
}
