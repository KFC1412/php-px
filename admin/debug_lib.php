<?php
// ============================================================
// 调试模式 · 数据表重置 共享库
// ------------------------------------------------------------------
// 安全设计（全部服务端强制，不依赖前端是否渲染按钮）：
//   1. 调试模式开关必须在 web_setting.debug_mode = '1'
//   2. 调用方必须先 require_admin_login()
//   3. 所有写操作必须 csrf_check()
//   4. 只能重置白名单内的表
//   5. 重置 = DELETE 全部行 + 清 sqlite_sequence（自增从 1 重新开始）
//   6. 每次重置写 operation_log，可追溯
// ============================================================

/**
 * 调试模式是否开启
 * 安全联动：调试模式依附于有效的二次验证。
 *    只要 dbm_guard_state() 判定凭证无效（过期/换浏览器/换账号/从未验证），
 *    就强制关闭调试模式并返回 false —— 即"2FA 失效则调试模式必关"。
 */
function debug_mode_enabled(): bool {
    static $on = null;
    if ($on !== null) return $on;

    // 二次验证闸门（软依赖，避免加载顺序问题）
    if (function_exists('dbm_guard_state')) {
        $st = dbm_guard_state();
        if (empty($st['ok'])) {
            if (function_exists('debug_mode_force_off')) {
                debug_mode_force_off((string)($st['reason'] ?? 'invalid'));
            }
            $on = false;
            return $on;
        }
    }

    try {
        $v = db()->query("SELECT sval FROM web_setting WHERE skey='debug_mode'")->fetchColumn();
        $on = (string)$v === '1';
    } catch (Throwable $e) {
        $on = false;
    }
    return $on;
}

/**
 * 允许重置的业务表白名单
 * 禁止重置的系统表（不在本列表）：
 *   users（管理员账号，重置会锁死系统）、web_setting（全站配置）、
 *   sync_*（云端同步队列）、login_guard（登录限流）、
 *   operation_log（操作审计）、lesson_log（课时唯一数据源，由触发器维护）、
 *   sqlite_sequence / sqlite_stat1（SQLite 内部表）
 */
function debug_reset_whitelist(): array {
    return [
        'student'           => '学员档案',
        'coach'             => '教练档案',
        'course'            => '课程',
        'court'             => '场地',
        'schedule'          => '排课',
        'schedule_template' => '排课模板',
        'finance'           => '财务记录',
        'contract'          => '合同',
        'contract_template' => '合同模板',
        'coach_settle'      => '课酬结算',
        'leave_apply'       => '请假申请',
        'attendance'        => '考勤记录',
        'att_code_try'      => '签到码尝试记录',
        'message'           => '站内消息',
        'notice_user'       => '用户通知',
        'tax_return'        => '税务申报',
        'tax_setting'       => '税务设置',
        'trial_book'        => '体验预约',
        'web_content'       => '网站内容',
        'web_file'          => '网站文件',
    ];
}

/** 校验表名是否在白名单（服务端强制） */
function debug_is_resettable(string $table): bool {
    return array_key_exists($table, debug_reset_whitelist());
}

/**
 * 返回"哪些表引用了本表"（用于重置前提示用户一并处理）
 * @return array 引用方表名列表
 */
function debug_referenced_by(PDO $pdo, string $table): array {
    $refs = [];
    try {
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $row) {
            $t = $row['name'];
            foreach ($pdo->query('PRAGMA foreign_key_list("' . $t . '")') as $fk) {
                if ($fk['table'] === $table) { $refs[$t] = true; break; }
            }
        }
    } catch (Throwable $e) { }
    return array_keys($refs);
}

/**
 * 完全重置一张表：清空所有行 + 自增 ID 从 1 重新开始
 * @return array{ok:bool, msg:string, deleted:int}
 */
function debug_reset_table(PDO $pdo, string $table, string $label): array {
    if (!debug_is_resettable($table)) {
        return ['ok' => false, 'msg' => '该表不允许重置', 'deleted' => 0];
    }

    // ⚠️ 关键：config.php 的连接开启了 PRAGMA foreign_keys=ON，
    //    而 student/course/coach 等表被多张表用 RESTRICT 外键引用，
    //    直接 DELETE 会报 "FOREIGN KEY constraint violation"（用户实测(student)已复现）。
    //    完全重置必须临时关闭外键检查。SQLite 要求该 PRAGMA 在事务外设置，
    //    因此这里：事务外 OFF → 事务内清空 → 事务外 ON（finally 保证一定恢复）。
    $isSqlite = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    $fkWasOn = false;
    if ($isSqlite) {
        try { $fkWasOn = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1; } catch (Throwable $e) { }
        if ($fkWasOn) $pdo->exec('PRAGMA foreign_keys = OFF');
    }

    try {
        $pdo->beginTransaction();

        // 1) 统计将要删除的行数
        $deleted = (int)$pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn();

        // 2) 清空数据
        $pdo->exec('DELETE FROM "' . $table . '"');

        // 3) 重置自增序列，使下一条记录从 ID=1 开始
        $pdo->exec("DELETE FROM sqlite_sequence WHERE name = '" . $table . "'");

        $pdo->commit();

        // 4) 恢复外键检查，并找出哪些表还残留着对本表数据的引用
        //    （这些表需一并重置，否则业务上会出现指向不存在记录的孤儿数据）
        $orphanTables = [];
        if ($isSqlite && $fkWasOn) {
            $pdo->exec('PRAGMA foreign_keys = ON');
            try {
                foreach ($pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_ASSOC) as $bad) {
                    // 只关心"引用了刚被清空的表"的那些表
                    if (isset($bad['parent']) && $bad['parent'] === $table) {
                        $orphanTables[$bad['table']] = true;
                    }
                }
            } catch (Throwable $e) { }
        }
        $orphanTables = array_keys($orphanTables);

        $msg = '已重置 ' . $label;
        if (!empty($orphanTables)) {
            $msg .= '；注意：' . implode('、', $orphanTables)
                  . ' 仍引用旧数据，建议一并重置';
        }
        return [
            'ok' => true,
            'msg' => $msg,
            'deleted' => $deleted,
            'orphans' => count($orphanTables),
            'orphan_tables' => $orphanTables,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'msg' => '重置失败：' . $e->getMessage(), 'deleted' => 0];
    } finally {
        // 无论成功失败都要恢复外键，避免后续业务请求失去约束保护
        if ($isSqlite && $fkWasOn && $pdo->inTransaction() === false) {
            try { $pdo->exec('PRAGMA foreign_keys = ON'); } catch (Throwable $e) { }
        }
    }
}
