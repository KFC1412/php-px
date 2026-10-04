<?php
// ============================================================
// 数据库管理 - 操作快照与回滚 / SQL 历史与收藏 / 外键翻译
// 被 admin/db_admin.php、admin/db_admin_do.php 引用（本文件本身不可直接访问）
//
// 关键设计说明 —— 为什么这些记录存 JSON 文件而不是数据库表：
//   回滚会把整个 db/badminton.db 文件替换掉。若把「操作记录」存在数据库里，
//   回滚之后这段历史也随之消失（甚至指向不存在的自己），完全无法审计。
//   因此操作记录 / SQL 历史一律落在 db/ 下的独立 JSON 文件（该目录已 deny all）。
// ============================================================

require_once __DIR__ . '/db_admin_lib.php';

define('DBM_OPS_FILE',    dirname(DB_FILE) . '/dbm_ops.json');   // 操作快照记录
define('DBM_SQL_FILE',    dirname(DB_FILE) . '/dbm_sql.json');   // SQL 历史与收藏
define('DBM_OPS_MAX',     200);   // 操作记录最多保留条数
define('DBM_SQL_HIST_MAX', 60);   // SQL 历史最多保留条数

// ============================================================
// JSON 文件读写（统一加锁，避免并发写坏文件）
// ============================================================
function dbm_json_read(string $file): array {
    if (!is_file($file)) return [];
    $raw = (string)@file_get_contents($file);
    if ($raw === '') return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

function dbm_json_write(string $file, array $data): bool {
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0744, true);
    return @file_put_contents(
        $file,
        json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        LOCK_EX
    ) !== false;
}

// ============================================================
// 一、操作快照与回滚
// ============================================================
function dbm_ops_all(): array {
    $d = dbm_json_read(DBM_OPS_FILE);
    return (isset($d['ops']) && is_array($d['ops'])) ? array_values($d['ops']) : [];
}

function dbm_ops_save(array $ops): void {
    dbm_json_write(DBM_OPS_FILE, ['ops' => array_values($ops)]);
}

// 记录一次操作（应在写操作执行前调用，$backup 为「操作前快照」文件名）
function dbm_ops_add(string $table, string $act, string $label, string $backup, int $rows = 0, string $detail = ''): string {
    $ops = dbm_ops_all();
    $id  = date('YmdHis') . '_' . bin2hex(random_bytes(3));
    $adm = isset($_SESSION['admin_username']) ? (string)$_SESSION['admin_username'] : '';
    array_unshift($ops, [
        'id'     => $id,
        'ts'     => time(),
        'time'   => date('Y-m-d H:i:s'),
        'admin'  => $adm,
        'table'  => $table,
        'act'    => $act,
        'label'  => $label,
        'rows'   => $rows,
        'backup' => $backup,
        'detail' => $detail,
        'undone' => 0,       // 1 = 该操作的数据变化已被某次回滚抹掉
    ]);
    if (count($ops) > DBM_OPS_MAX) $ops = array_slice($ops, 0, DBM_OPS_MAX);
    dbm_ops_save($ops);
    return $id;
}

// 被操作记录引用的快照文件名 —— 清理旧备份时必须保护，否则回滚失去依据
function dbm_ops_keep(): array {
    $out = [];
    foreach (dbm_ops_all() as $o) {
        if (!empty($o['backup'])) $out[] = (string)$o['backup'];
    }
    return array_values(array_unique($out));
}

// 校验快照名并返回绝对路径。
// 防目录穿越：只接受 db_xxx.db 形式，且 realpath 必须确实落在 db/bak/ 内。
function dbm_snap_path(string $name): string {
    $name = basename(trim($name));
    if (!preg_match('/^db_[A-Za-z0-9_]+\.db$/', $name)) {
        throw new RuntimeException('非法的快照文件名');
    }
    $dir  = dirname(DB_FILE) . '/bak';
    $real = realpath($dir . '/' . $name);
    $base = realpath($dir);
    if ($real === false || $base === false || strpos($real, $base) !== 0) {
        throw new RuntimeException('快照文件不存在或已被清理：' . $name);
    }
    return $real;
}

// 快照是否仍可回滚（列表里标记「快照已过期」用）
function dbm_snap_exists(string $name): bool {
    try { dbm_snap_path($name); return true; } catch (Throwable $e) { return false; }
}

// 用快照文件整体替换当前数据库。
// 语义：把整个库恢复到「该快照生成的那一刻」，该时刻之后的所有改动都会消失。
// 注意：本函数会关闭并重开数据库连接，调用方必须已先对当前状态做过备份。
function dbm_restore_from(string $name): void {
    $src = dbm_snap_path($name);       // 先校验，避免清掉 WAL 才发现快照不在

    $pdo = db();
    try { $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (Throwable $e) { /* 忽略 */ }

    // 关键一步：先断开连接。否则文件句柄仍指向旧库，
    // 覆盖文件后写入的仍是旧 inode，表现为「回滚了但数据没变 / 库损坏」。
    db_release();

    // WAL / SHM 是相对「当前主库」的增量日志，替换主库后必须一并清除，
    // 否则新库会被旧 WAL 重新叠加，产生混合状态（数据错乱的经典成因）。
    foreach ([DB_FILE . '-wal', DB_FILE . '-shm'] as $f) {
        if (is_file($f)) @unlink($f);
    }

    if (!@copy($src, DB_FILE)) {
        throw new RuntimeException('写入数据库文件失败，请检查 db/ 目录权限');
    }
    @chmod(DB_FILE, 0644);

    db();   // 重开连接，使后续操作（写日志等）基于恢复后的数据
}

// 把 $sinceTs（含）之后的操作记录标记为「已被回滚」
function dbm_ops_mark_undone(int $sinceTs): int {
    $ops = dbm_ops_all();
    $n   = 0;
    foreach ($ops as $k => $o) {
        if ((int)($o['ts'] ?? 0) >= $sinceTs && empty($o['undone'])) {
            $ops[$k]['undone'] = 1;
            $n++;
        }
    }
    if ($n > 0) dbm_ops_save($ops);
    return $n;
}

// 操作类型的中文标签（列表展示用）
function dbm_act_label(string $act): string {
    $map = [
        'new'         => '新增记录',
        'edit'        => '编辑记录',
        'del'         => '删除记录',
        'sql'         => '执行 SQL',
        'rollback'    => '回滚',
        'import'      => '导入数据',
        'manual'      => '手动备份',
        'prerollback' => '回滚前备份',
    ];
    return $map[$act] ?? $act;
}

// ============================================================
// 二、外键翻译：把 student_id=12 显示成「张三 #12」
// ============================================================
function dbm_fk_map(PDO $pdo, string $t): array {
    static $cache = [];
    if (isset($cache[$t])) return $cache[$t];
    $out = [];
    foreach ($pdo->query('PRAGMA foreign_key_list(' . dbm_q($t) . ')')->fetchAll() as $fk) {
        $from = (string)($fk['from'] ?? '');
        if ($from === '') continue;
        $out[$from] = ['table' => (string)$fk['table'], 'to' => (string)$fk['to']];
    }
    return $cache[$t] = $out;
}

// 关联表的「显示名」候选字段（按优先级取第一个非空的）
function dbm_title_cols(PDO $pdo, string $tb): array {
    static $cache = [];
    if (isset($cache[$tb])) return $cache[$tb];
    $cols = dbm_col_names($pdo, $tb);
    $prio = ['name', 'realname', 'title', 'username', 'stitle', 'nickname', 'phone', 'id'];
    $out  = [];
    foreach ($prio as $c) {
        if (in_array($c, $cols, true)) $out[] = $c;
    }
    return $cache[$tb] = $out;
}

// 批量翻译当前页数据里的外键值。
// 返回 [本表列名 => [被引用ID(字符串) => ['text'=>显示文本,'table'=>关联表,'rowid'=>int]]]
// 支持 CSV 多值列（如 schedule.student_ids = "12,15"）
function dbm_fk_labels(PDO $pdo, string $t, array $fkMap, array $rows): array {
    $result = [];
    foreach ($fkMap as $col => $fk) {
        $rt = $fk['table'];
        $to = $fk['to'];
        if (!in_array($rt, dbm_tables($pdo), true)) continue;

        // 收集本页该列出现过的全部被引用 ID
        $ids = [];
        foreach ($rows as $r) {
            $v = (string)($r[$col] ?? '');
            if ($v === '') continue;
            foreach ((strpos($v, ',') !== false) ? explode(',', $v) : [$v] as $p) {
                $p = (int)trim($p);
                if ($p > 0) $ids[$p] = true;
            }
        }
        if (!$ids) continue;

        $idCols = array_column(dbm_cols($pdo, $rt), 'name');
        if (!in_array($to, $idCols, true)) continue;

        $titleCols = dbm_title_cols($pdo, $rt);
        $sel = array_merge([dbm_q($to)], array_map('dbm_q', $titleCols));
        $ph  = implode(', ', array_fill(0, count($ids), '?'));
        $sql = 'SELECT ' . implode(', ', $sel) . ' FROM ' . dbm_q($rt)
             . ' WHERE ' . dbm_q($to) . ' IN (' . $ph . ')';
        $st = $pdo->prepare($sql);
        $st->execute(array_keys($ids));

        $map = [];
        foreach ($st->fetchAll() as $row) {
            $k     = (string)$row[$to];
            $parts = [];
            foreach ($titleCols as $tc) {
                if ($tc === $to) continue;
                $val = trim((string)($row[$tc] ?? ''));
                if ($val !== '' && !in_array($val, $parts, true)) $parts[] = dbm_short($val, 20);
            }
            $label = $parts ? implode(' ', $parts) : '';
            $map[$k] = [
                'text'  => ($label !== '' ? $label . ' ' : '') . '#' . $k,
                'table' => $rt,
                'rowid' => (int)$row[$to],
            ];
        }
        $result[$col] = $map;
    }
    return $result;
}

// 查单值翻译结果（找不到返回 null，表示该外键指向的记录已不存在）
function dbm_fk_one(array $labels, string $col, $v): ?array {
    $key = (string)(int)$v;
    if ($key === '0') return null;
    return $labels[$col][$key] ?? null;
}

// 渲染外键单元格：把 ID 显示成「姓名 #ID」并链到对应记录。
// 返回空串表示「这列不是可翻译的外键（或值已无法翻译）」，由调用方按原样渲染。
function dbm_fk_render(array $labels, string $col, $val): string {
    if (!isset($labels[$col]) || !$labels[$col]) return '';
    $s     = (string)$val;
    $parts = (strpos($s, ',') !== false) ? array_map('trim', explode(',', $s)) : [$s];
    $multi = count($parts) > 1;

    $out = [];
    foreach ($parts as $p) {
        $info = dbm_fk_one($labels, $col, $p);
        if ($info === null) {
            if ($multi) { $out[] = '<span class="dbm-null">' . xclean($p) . '（已删除）</span>'; continue; }
            return '';
        }
        $url = dbm_url(['act' => 'edit', 'table' => $info['table'], 'rowid' => $info['rowid']]);
        $out[] = '<a href="' . xclean($url) . '" title="' . xclean($col . ' → ' . $info['table'] . ' rowid=' . $info['rowid']) . '">'
               . xclean($info['text']) . '</a>';
    }
    return $out ? implode('<span class="dbm-note"> 、</span>', $out) : '';
}

// ============================================================
// 三、SQL 历史与收藏
// ============================================================
function dbm_sql_store(): array {
    $d = dbm_json_read(DBM_SQL_FILE);
    return [
        'history' => (isset($d['history']) && is_array($d['history'])) ? array_values($d['history']) : [],
        'favs'    => (isset($d['favs']) && is_array($d['favs'])) ? array_values($d['favs']) : [],
    ];
}

function dbm_sql_store_save(array $d): void {
    dbm_json_write(DBM_SQL_FILE, $d);
}

// 记一条执行历史（同一条语句重复执行时提到最前，不产生重复条目）
function dbm_sql_add(string $sql, string $status, $rows = null, float $ms = 0.0): void {
    $sql = trim($sql);
    if ($sql === '') return;
    $d = dbm_sql_store();
    $d['history'] = array_values(array_filter($d['history'], function ($h) use ($sql) {
        return (string)($h['sql'] ?? '') !== $sql;
    }));
    array_unshift($d['history'], [
        'sql'    => $sql,
        'status' => $status,
        'rows'   => $rows,
        'ms'     => round($ms, 1),
        't'      => time(),
        'time'   => date('Y-m-d H:i:s'),
    ]);
    if (count($d['history']) > DBM_SQL_HIST_MAX) {
        $d['history'] = array_slice($d['history'], 0, DBM_SQL_HIST_MAX);
    }
    dbm_sql_store_save($d);
}

// 收藏 / 取消收藏，返回 true 表示「现在是已收藏状态」
function dbm_sql_fav_toggle(string $sql, string $name = ''): bool {
    $sql = trim($sql);
    if ($sql === '') return false;
    $d = dbm_sql_store();
    foreach ($d['favs'] as $k => $f) {
        if ((string)($f['sql'] ?? '') === $sql) {
            unset($d['favs'][$k]);
            $d['favs'] = array_values($d['favs']);
            dbm_sql_store_save($d);
            return false;
        }
    }
    array_unshift($d['favs'], [
        'sql'  => $sql,
        'name' => $name !== '' ? $name : dbm_short(preg_replace('/\s+/', ' ', $sql), 40),
        't'    => time(),
    ]);
    dbm_sql_store_save($d);
    return true;
}

function dbm_sql_fav_del(string $sql): void {
    $d = dbm_sql_store();
    $d['favs'] = array_values(array_filter($d['favs'], function ($f) use ($sql) {
        return (string)($f['sql'] ?? '') !== $sql;
    }));
    dbm_sql_store_save($d);
}

function dbm_sql_is_fav(array $store, string $sql): bool {
    $sql = trim($sql);
    foreach ($store['favs'] as $f) {
        if ((string)($f['sql'] ?? '') === $sql) return true;
    }
    return false;
}

// 预设查询：都是按本项目真实字段写的，可直接点开执行
function dbm_sql_presets(): array {
    return [
        '本月各类型收退款' =>
            "SELECT substr(created_at, 1, 7) AS 月份, type AS 类型, COUNT(*) AS 笔数, ROUND(SUM(amount), 2) AS 合计金额\n" .
            "FROM finance GROUP BY 月份, 类型 ORDER BY 月份 DESC LIMIT 24;",

        '学员剩余课时排行' =>
            "SELECT id AS 学员ID, name AS 姓名, phone AS 手机号, remain_lesson AS 剩余课时\n" .
            "FROM student ORDER BY remain_lesson DESC LIMIT 20;",

        '待上课 / 上课中的排课' =>
            "SELECT id, start_time AS 开始时间, end_time AS 结束时间, course_id AS 课程, court_id AS 场地,\n" .
            "       student_ids AS 学员ID, coach_ids AS 教练ID,\n" .
            "       CASE status WHEN 0 THEN '待上课' WHEN 4 THEN '上课中' WHEN 2 THEN '请假待审' ELSE '其他' END AS 状态\n" .
            "FROM schedule WHERE status IN (0, 2, 4) ORDER BY start_time LIMIT 30;",

        '最近课时流水' =>
            "SELECT id, student_id AS 学员ID, schedule_id AS 排课ID, change_num AS 课时增减,\n" .
            "       type AS 类型, remark AS 备注, created_at AS 时间\n" .
            "FROM lesson_log ORDER BY id DESC LIMIT 30;",

        '待审核的请假申请' =>
            "SELECT a.id, a.student_id AS 学员ID, s.name AS 学员姓名, a.schedule_id AS 排课ID,\n" .
            "       a.reason AS 事由, a.created_at AS 申请时间\n" .
            "FROM leave_apply a LEFT JOIN student s ON s.id = a.student_id\n" .
            "WHERE a.audit_status = 0 ORDER BY a.id DESC;",

        '未读的在线留言' =>
            "SELECT id, name AS 姓名, phone AS 电话, content AS 留言内容, created_at AS 时间\n" .
            "FROM message WHERE is_read = 0 ORDER BY id DESC;",

        '各表记录数一览' =>
            "SELECT 'student' AS 表名, COUNT(*) AS 记录数 FROM student\n" .
            "UNION ALL SELECT 'coach', COUNT(*) FROM coach\n" .
            "UNION ALL SELECT 'course', COUNT(*) FROM course\n" .
            "UNION ALL SELECT 'court', COUNT(*) FROM court\n" .
            "UNION ALL SELECT 'schedule', COUNT(*) FROM schedule\n" .
            "UNION ALL SELECT 'lesson_log', COUNT(*) FROM lesson_log\n" .
            "UNION ALL SELECT 'finance', COUNT(*) FROM finance\n" .
            "UNION ALL SELECT 'leave_apply', COUNT(*) FROM leave_apply\n" .
            "UNION ALL SELECT 'notice_user', COUNT(*) FROM notice_user\n" .
            "UNION ALL SELECT 'trial_book', COUNT(*) FROM trial_book\n" .
            "UNION ALL SELECT 'message', COUNT(*) FROM message\n" .
            "UNION ALL SELECT 'operation_log', COUNT(*) FROM operation_log\n" .
            "UNION ALL SELECT 'web_content', COUNT(*) FROM web_content\n" .
            "UNION ALL SELECT 'web_setting', COUNT(*) FROM web_setting\n" .
            "UNION ALL SELECT 'users', COUNT(*) FROM users;",

        '完整性检查' => "PRAGMA integrity_check;",
        '外键一致性检查' => "PRAGMA foreign_key_check;",
    ];
}
