<?php
/**
 * 软删除 + 回收站
 * ============================================================================
 * 为什么只给「主数据 + 内容」做软删：
 *   lesson_log / finance / attendance 是**流水**。remain_lesson 由 lesson_log 的 DELETE 触发器回算，
 *   软删一条扣课流水不会触发回算 → 学员余额与流水立刻对不上，而且账面上看不出错在哪。
 *   所以流水类表继续走真删（且都有各自的撤销/冲正路径），不做软删。
 *
 * 表白名单同时承担三个职责：允许删什么、回收站展示什么、恢复时回到哪张表。
 * 不在白名单里的表名一律拒绝 —— SQL 表名不能参数化，白名单是唯一安全的做法。
 */

function trash_tables(): array {
    return [
        'student'      => ['label' => '学员', 'name' => 'name',  'link' => 'admin/student.php'],
        'coach'        => ['label' => '教练', 'name' => 'name',  'link' => 'admin/coach.php'],
        'course'       => ['label' => '课程', 'name' => 'name',  'link' => 'admin/course.php'],
        'court'        => ['label' => '场地', 'name' => 'name',  'link' => 'admin/court.php'],
        'schedule'     => ['label' => '排课', 'name' => 'start_time', 'link' => 'admin/schedule.php'],
        'contract'     => ['label' => '合同', 'name' => 'no',    'link' => 'admin/contract.php'],
        'message'      => ['label' => '留言', 'name' => 'name',  'link' => 'admin/message_admin.php'],
        'web_content'  => ['label' => '官网内容', 'name' => 'title', 'link' => 'admin/web_config.php'],
        'web_file'     => ['label' => '官网附件', 'name' => 'name', 'link' => 'admin/web_config.php'],
        'trial_book'   => ['label' => '体验预约', 'name' => 'name', 'link' => 'admin/trial_admin.php'],
        'notice_user'  => ['label' => '站内通知', 'name' => 'title', 'link' => 'admin/message_admin.php'],
        'student_eval' => ['label' => '成长档案', 'name' => 'eval_date', 'link' => 'admin/student_eval.php'],
        'lesson_review'=> ['label' => '课后点评', 'name' => 'content', 'link' => 'admin/review.php'],
    ];
}

/** 软删前置检查：返回 [是否允许, 说明] */
function trash_precheck(PDO $pdo, string $table, int $id): array {
    if ($table === 'student') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM contract WHERE student_id=? AND status IN (0,1) AND deleted_at=''");
        $st->execute([$id]);
        $n = (int)$st->fetchColumn();
        if ($n > 0) return [false, '该学员还有 ' . $n . ' 份未完成签署的合同，请先作废或完成签署'];
        $st = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE status IN (0,4) AND deleted_at='' AND start_time > ? AND (
                                student_id=? OR (','||student_ids||',') LIKE ?)");
        $st->execute([date('Y-m-d H:i:s'), $id, '%,' . $id . ',%']);
        $n = (int)$st->fetchColumn();
        if ($n > 0) return [false, '该学员还有 ' . $n . ' 节未完成的排课，请先取消或上完'];
    }
    if ($table === 'coach') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM schedule WHERE coach_id=? AND status IN (0,4) AND deleted_at='' AND start_time > ?");
        $st->execute([$id, date('Y-m-d H:i:s')]);
        $n = (int)$st->fetchColumn();
        if ($n > 0) return [false, '该教练还有 ' . $n . ' 节未完成的排课，请先调整教练'];
    }
    return [true, ''];
}

/** 软删一条记录（$table 必须来自白名单） */
function trash_delete(PDO $pdo, string $table, int $id, string $by = ''): array {
    $map = trash_tables();
    if (!isset($map[$table])) return [false, '不支持的表'];
    $nameCol = $map[$table]['name'];
    $st = $pdo->prepare("SELECT * FROM {$table} WHERE id=?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return [false, '记录不存在'];
    if ((string)($row['deleted_at'] ?? '') !== '') return [false, '记录已在回收站'];
    [$ok, $why] = trash_precheck($pdo, $table, $id);
    if (!$ok) return [false, $why];

    $pdo->prepare("UPDATE {$table} SET deleted_at=?, deleted_by=? WHERE id=?")
        ->execute([date('Y-m-d H:i:s'), $by, $id]);
    log_operation('移入回收站', $map[$table]['label'] . ' ID=' . $id . ' 名称=' . mb_substr((string)($row[$nameCol] ?? ''), 0, 40),
        $table . ':' . $id, ['deleted_at' => ''], ['deleted_at' => date('Y-m-d H:i:s')]);
    // v18：点评移入回收站时，其照片同步软删（文件保留，恢复时可一并回来）
    if ($table === 'lesson_review') {
        require_once __DIR__ . '/review_photo.php';
        review_photos_soft_delete_for_review($pdo, $id, $by);
    }
    return [true, '已移入回收站'];
}

/** 从回收站恢复 */
function trash_restore(PDO $pdo, string $table, int $id, string $by = ''): array {
    $map = trash_tables();
    if (!isset($map[$table])) return [false, '不支持的表'];
    $st = $pdo->prepare("SELECT deleted_at FROM {$table} WHERE id=?");
    $st->execute([$id]);
    $d = $st->fetchColumn();
    if ($d === false) return [false, '记录不存在'];
    if ((string)$d === '') return [false, '记录不在回收站'];
    $pdo->prepare("UPDATE {$table} SET deleted_at='', deleted_by='' WHERE id=?")->execute([$id]);
    if ($table === 'lesson_review') {
        require_once __DIR__ . '/review_photo.php';
        review_photos_restore_for_review($pdo, $id);
    }
    log_operation('回收站恢复', $map[$table]['label'] . ' ID=' . $id . ($by !== '' ? ' 操作人=' . $by : ''), $table . ':' . $id);
    return [true, '已恢复'];
}

/** 回收站列表 */
function trash_list(PDO $pdo, string $table = '', int $limit = 300): array {
    $map = trash_tables();
    $tables = $table !== '' && isset($map[$table]) ? [$table => $map[$table]] : $map;
    $out = [];
    foreach ($tables as $t => $meta) {
        if ($limit <= 0) break;
        $nameCol = $meta['name'];
        // safe: 表名 $t 与列名 $nameCol 都来自 trash_tables() 白名单（非用户输入）；
        //       SQL 占位符不能替换标识符，只能拼接；$limit 已强制 (int)。
        try {
            $rows = $pdo->query("SELECT id, deleted_at, deleted_by, {$nameCol} AS shown FROM {$t}
                                 WHERE deleted_at<>'' ORDER BY deleted_at DESC LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            continue;
        }
        foreach ($rows as $r) {
            $out[] = [
                'table' => $t, 'label' => $meta['label'], 'id' => (int)$r['id'],
                'shown' => (string)$r['shown'], 'deleted_at' => $r['deleted_at'], 'deleted_by' => $r['deleted_by'],
            ];
        }
    }
    usort($out, function ($a, $b) { return strcmp($b['deleted_at'], $a['deleted_at']); });
    return $out;
}

/** 回收站统计 */
function trash_counts(PDO $pdo): array {
    $out = [];
    foreach (trash_tables() as $t => $meta) {
        try { $out[$t] = (int)$pdo->query("SELECT COUNT(*) FROM {$t} WHERE deleted_at<>''")->fetchColumn(); }
        catch (PDOException $e) { $out[$t] = 0; }
    }
    return $out;
}

/**
 * 彻底删除超过 N 天的回收站记录（真 DELETE）。
 * 外键失败时只记日志不中断 —— 例如学员被排课引用，真删就过不去，这种情况应保留软删状态人工处理。
 */
function trash_purge(PDO $pdo, int $days = 30, string $by = ''): array {
    $days = max(1, min(3650, $days));
    $deadline = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));
    $done = 0; $fail = [];
    // v18：点评彻底删除前先清理其照片文件与索引行，避免外键残留
    require_once __DIR__ . '/review_photo.php';
    foreach ($pdo->query("SELECT id FROM lesson_review WHERE deleted_at<>'' AND deleted_at < " . $pdo->quote($deadline))->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        review_photos_purge_for_review($pdo, (int)$rid);
    }
    foreach (array_keys(trash_tables()) as $t) {
        try {
            $st = $pdo->prepare("DELETE FROM {$t} WHERE deleted_at<>'' AND deleted_at < ?");
            $st->execute([$deadline]);
            $done += $st->rowCount();
        } catch (PDOException $e) {
            $fail[] = $t . '：' . substr($e->getMessage(), 0, 80);
        }
    }
    // 单独软删的点评照片：超期后清理文件与索引行
    foreach ($pdo->query("SELECT id,filename,exif_file FROM lesson_review_photo WHERE deleted_at<>'' AND deleted_at < " . $pdo->quote($deadline))->fetchAll(PDO::FETCH_ASSOC) as $pr) {
        @unlink(UPLOAD_DIR . basename((string)$pr['filename']));
        @unlink(UPLOAD_DIR . basename((string)$pr['exif_file']));
        $pdo->prepare("DELETE FROM lesson_review_photo WHERE id=?")->execute([(int)$pr['id']]);
    }
    log_operation('回收站清理', '清理 ' . $days . ' 天前记录 共 ' . $done . ' 条'
        . ($fail ? '；未能删除：' . implode('；', $fail) : '') . ($by !== '' ? ' 操作人=' . $by : ''));
    return [$done, $fail];
}