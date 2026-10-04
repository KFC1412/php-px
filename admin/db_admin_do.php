<?php
// ============================================================
// 管理员 - 数据库管理「写操作」处理
// 所有写操作统一：CSRF 校验 → 自动全库备份 → 执行 → 写操作日志 → 跳转(PRG)
// ============================================================
require_once __DIR__ . '/../auth.php';
require_admin_login();
require_once __DIR__ . '/db_admin_lib.php';
require_once __DIR__ . '/db_admin_guard.php';
require_once __DIR__ . '/db_admin_ops.php';
require_once __DIR__ . '/db_admin_secure.php';

// 二次验证关卡：未通过验证时任何写操作都不执行，直接跳转验证页
dbm_guard_require();

$pdo = db();
$act = (string)($_POST['act'] ?? $_GET['act'] ?? '');

// 跳转带回提示信息（避免刷新重复提交）
function dbm_redirect(string $url, string $msg, string $type = 'ok'): void {
    $sep = (strpos($url, '?') === false) ? '?' : '&';
    header('Location: ' . $url . $sep . 'msg=' . urlencode($msg) . '&t=' . urlencode($type));
    exit;
}

// CSV 单元格防公式注入（Excel 中 = + - @ 开头的值会被当公式执行）
function dbm_csv_safe($v): string {
    $s = (string)$v;
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true)) return "'" . $s;
    return $s;
}

// ==================== 导出表数据为 CSV（GET，文件流） ====================
if ($act === 'export') {
    csrf_check_get();
    $t    = dbm_table($pdo, (string)($_GET['table'] ?? ''));
    $rows = $pdo->query('SELECT rowid AS __rid__, * FROM ' . dbm_q($t))->fetchAll();

    if (function_exists('log_operation')) {
        log_operation('数据库管理', "导出表 {$t} 为 CSV，共 " . count($rows) . " 行");
    }

    $fname = $t . '_' . date('Ymd_His') . '.csv';
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Cache-Control: no-cache');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // UTF-8 BOM，Excel 打开中文不乱码
    if ($rows) {
        fputcsv($out, array_keys($rows[0]));
        foreach ($rows as $r) {
            fputcsv($out, array_map('dbm_csv_safe', array_map(function ($v) {
                return $v === null ? '' : $v;
            }, $r)));
        }
    } else {
        // 空表也导出表头，方便用户看清字段
        fputcsv($out, array_merge(['__rid__'], dbm_col_names($pdo, $t)));
    }
    fclose($out);
    exit;
}

// ==================== 以下均为 POST 写操作 ====================
csrf_check();

// ---------- 手动备份（无需表名） ----------
if ($act === 'backup') {
    $back = site_url('admin/db_admin.php?act=sql');
    try {
        $name = dbm_backup($pdo, 'manual');
        log_operation('数据库管理', '手动备份数据库：' . $name);
        dbm_redirect($back, '手动备份成功：db/bak/' . $name);
    } catch (Throwable $e) {
        dbm_redirect($back, '备份失败：' . $e->getMessage(), 'err');
    }
}

// ---------- 数据回滚：整库还原到某次操作之前（无需表名） ----------
if ($act === 'rollback') {
    $backH = site_url('admin/db_admin.php?act=history');

    // 敏感操作：要求 5 分钟内真实验证过（信任设备不满足，会被引导去验证）
    dbm_guard_require(true, $backH);

    $snap = (string)($_POST['snap'] ?? '');
    $goal = (string)($_POST['goal'] ?? '');

    // 找到被回滚的那条记录的时间点，用于标记「该时刻之后的改动已失效」
    $targetTs = 0;
    foreach (dbm_ops_all() as $o) {
        if ((string)($o['backup'] ?? '') === $snap) { $targetTs = (int)($o['ts'] ?? 0); break; }
    }
    if ($targetTs <= 0) $targetTs = time();

    // 先备份当前状态：这样「回滚」这件事本身也能再回滚回来
    try {
        $pre = dbm_backup($pdo, 'prerollback');
    } catch (Throwable $e) {
        dbm_redirect($backH, '回滚中止：无法备份当前数据库 - ' . $e->getMessage(), 'err');
    }

    // 注意顺序：先标记、后写入回滚记录，否则回滚记录自己会被标成「已回滚」
    $marked = dbm_ops_mark_undone($targetTs);

    try {
        dbm_restore_from($snap);   // 内部会释放并重开数据库连接
    } catch (Throwable $e) {
        // 回滚失败时尽力恢复到回滚前状态，避免停在半路
        try { dbm_restore_from($pre); } catch (Throwable $e2) { /* 已无能为力 */ }
        log_operation('数据库管理', '数据回滚失败：' . $e->getMessage());
        dbm_redirect($backH, '回滚失败：' . $e->getMessage() . '（已尝试恢复到回滚前状态，请检查 db/ 目录权限）', 'err');
    }

    dbm_ops_add('', 'rollback', '回滚到「' . ($goal !== '' ? $goal : $snap) . '」之前', $pre, $marked, '目标快照 ' . $snap);
    log_operation('数据库管理', '数据回滚：已恢复到快照 ' . $snap . '，标记 ' . $marked . ' 条操作记录为已回滚'
        . '（回滚前状态备份为 ' . $pre . '）');
    dbm_alert('执行数据回滚', '数据库已回滚到快照 ' . $snap . '，' . $marked . ' 条操作记录被标记为已回滚');

    dbm_redirect($backH, '回滚完成：数据库已恢复到该操作之前的状态（回滚前状态已备份为 ' . $pre . '，如需反悔可回滚它）');
}

// ---------- 以下动作必须指定合法表名 ----------
$t    = dbm_table($pdo, (string)($_POST['table'] ?? ''));
$back = site_url('admin/db_admin.php?act=view&table=' . urlencode($t));

// ==================== 保存记录（新增 / 编辑） ====================
if ($act === 'save') {
    $rowid = (int)($_POST['rowid'] ?? 0);
    $cols  = dbm_cols($pdo, $t);
    $errs  = [];

    try {
        $bak = dbm_backup($pdo, $rowid > 0 ? 'edit' : 'new');

        if ($rowid > 0) {
            // ---------- 编辑：主键列不可修改，其余列整体覆盖 ----------
            $sets = []; $vals = [];
            foreach ($cols as $c) {
                if ((int)$c['pk'] === 1) continue;
                $n     = $c['name'];
                $force = !empty($_POST['nul'][$n]);
                $raw   = (string)($_POST['f'][$n] ?? '');
                [$ok, $v] = dbm_cast($c, $raw, $force);
                if (!$ok) { $errs[] = (string)$v; continue; }
                $sets[] = dbm_q($n) . ' = ?';
                $vals[] = $v;
            }
            if ($errs) {
                dbm_redirect($back, '保存失败：' . implode('；', $errs), 'err');
            }
            if (!$sets) {
                dbm_redirect($back, '没有可修改的字段', 'err');
            }
            $vals[] = $rowid;
            $st = $pdo->prepare('UPDATE ' . dbm_q($t) . ' SET ' . implode(', ', $sets) . ' WHERE rowid = ?');
            $st->execute($vals);
            $n = $st->rowCount();
            dbm_ops_add($t, 'edit', "编辑记录 rowid={$rowid}", $bak, (int)$n);
            log_operation('数据库管理', "编辑表 {$t} rowid={$rowid}，影响 {$n} 行（已自动备份）");
            $aff = dbm_tbl_modules_text($t);
            dbm_redirect($back, "保存成功：{$t} rowid={$rowid}，影响 {$n} 行（已自动备份，可在「操作记录与回滚」中撤销）"
                . ($aff !== '' ? '；受影响模块：' . $aff : ''));
        }

        // ---------- 新增 ----------
        $useCols = []; $ph = []; $vals = [];
        foreach ($cols as $c) {
            $n     = $c['name'];
            $force = !empty($_POST['nul'][$n]);
            $raw   = (string)($_POST['f'][$n] ?? '');
            // 自增主键留空 → 交给 SQLite 自动编号
            if ((int)$c['pk'] === 1 && !$force && trim($raw) === '') continue;
            // 可空列留空且未勾选 NULL → 跳过，让列默认值生效
            if (!$force && trim($raw) === '' && (int)$c['notnull'] === 0) continue;
            [$ok, $v] = dbm_cast($c, $raw, $force);
            if (!$ok) { $errs[] = (string)$v; continue; }
            $useCols[] = $n; $ph[] = '?'; $vals[] = $v;
        }
        if ($errs) {
            dbm_redirect($back, '新增失败：' . implode('；', $errs), 'err');
        }

        if (!$useCols) {
            $st = $pdo->prepare('INSERT INTO ' . dbm_q($t) . ' DEFAULT VALUES');
            $st->execute();
        } else {
            $sql = 'INSERT INTO ' . dbm_q($t) . ' (' . implode(', ', array_map('dbm_q', $useCols)) . ') VALUES (' . implode(', ', $ph) . ')';
            $st  = $pdo->prepare($sql);
            $st->execute($vals);
        }
        $newId = (int)$pdo->lastInsertId();
        dbm_ops_add($t, 'new', "新增记录 rowid={$newId}", $bak, 1);
        log_operation('数据库管理', "新增表 {$t} 记录 rowid={$newId}（已自动备份）");
        $aff = dbm_tbl_modules_text($t);
        dbm_redirect($back, "新增成功：{$t} 新记录 rowid={$newId}（已自动备份，可在「操作记录与回滚」中撤销）"
            . ($aff !== '' ? '；受影响模块：' . $aff : ''));
    } catch (Throwable $e) {
        dbm_redirect($back, '保存失败：' . $e->getMessage(), 'err');
    }
}

// ==================== 删除记录（支持批量） ====================
if ($act === 'delete') {
    $rids = $_POST['rids'] ?? [];
    if (!is_array($rids)) $rids = [$rids];
    $rids = array_values(array_unique(array_filter(array_map('intval', $rids), function ($v) { return $v > 0; })));
    if (!$rids) {
        dbm_redirect($back, '请先勾选要删除的记录', 'err');
    }
    // 关键操作：要求 5 分钟内重新验证过（验证通过后需再点一次删除）
    dbm_guard_require(true, $back);
    try {
        $bak = dbm_backup($pdo, 'del');
        $ph = implode(', ', array_fill(0, count($rids), '?'));
        $st = $pdo->prepare('DELETE FROM ' . dbm_q($t) . ' WHERE rowid IN (' . $ph . ')');
        $st->execute($rids);
        $n = $st->rowCount();
        dbm_ops_add($t, 'del', '删除 ' . count($rids) . ' 条记录（rowid: ' . implode(',', $rids) . '）', $bak, (int)$n);
        log_operation('数据库管理', "删除表 {$t} 的 " . count($rids) . " 条记录（rowid: " . implode(',', $rids) . "），实际删除 {$n} 行（已自动备份）");
        $aff = dbm_tbl_modules_text($t);
        dbm_redirect($back, "删除成功：实际删除 {$n} 行（已自动备份，可在「操作记录与回滚」中撤销）"
            . ($aff !== '' ? '；受影响模块：' . $aff : ''));
    } catch (Throwable $e) {
        dbm_redirect($back, '删除失败：' . $e->getMessage() . '（可能被其他表外键引用，请先处理关联数据）', 'err');
    }
}

// 未识别的动作
dbm_redirect(site_url('admin/db_admin.php'), '未识别的操作', 'err');
