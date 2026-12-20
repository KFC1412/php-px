<?php
/**
 * 排课/请假/联系方式辅助函数（从 config.php 抽出，2026-12-16）
 * ---------------------------------------------------------------------------
 * 这些函数原本混在 812 行的 config.php 里，功能内聚（都是排课相关）、
 * 且无 __DIR__/路径依赖，抽出后 config.php 更聚焦初始化与安全。
 * ⚠️ 本文件由 config.php 在初始化阶段 require_once，不要单独直接访问。
 *    依赖：xclean()（config.php 定义）、db()/PDO。
 */
// 本文件被 config.php require，__DIR__ 指向 lib/ —— 这里没有任何路径常量，安全。

// ============ 排课多教练/多学员辅助函数 ============
// 从排课行取教练/学员ID列表：优先取CSV列(coach_ids/student_ids)，为空(旧数据)回退单ID列
function sched_id_list(array $row, string $csvField, string $singleField): array {
    $csv = trim((string)($row[$csvField] ?? ''));
    if ($csv !== '') {
        $ids = array_values(array_filter(array_map('intval', explode(',', $csv)), function ($v) { return $v > 0; }));
        if ($ids) return $ids;
    }
    $one = (int)($row[$singleField] ?? 0);
    return $one > 0 ? [$one] : [];
}

// 按ID列表批量取名称（保持传入顺序），失败返回 ['—']
function sched_names(PDO $pdo, array $ids, string $table): array {
    if (!$ids) return ['—'];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, name FROM {$table} WHERE id IN ({$ph})");
    $st->execute($ids);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $map[(int)$r['id']] = $r['name']; }
    $out = [];
    foreach ($ids as $i) { $out[] = $map[$i] ?? '已删除'; }
    return $out ?: ['—'];
}

// 渲染"多名称"单元格：1人显示本人，多人显示"甲、乙、丙"
function sched_names_text(array $names): string {
    return xclean(implode('、', $names));
}

// 渲染"多名称"并把每个人链到对应档案/筛选页（仅后台使用）
// 学员 → 学员档案页；教练 → 该教练的排课列表。已删除的人只显示文字不带链接。
function sched_names_links(PDO $pdo, array $ids, string $table): string {
    if (!$ids) return '—';
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, name FROM {$table} WHERE id IN ({$ph})");
    $st->execute($ids);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $map[(int)$r['id']] = $r['name']; }

    $out = [];
    foreach ($ids as $i) {
        $i = (int)$i;
        if ($i <= 0 || !isset($map[$i])) { $out[] = xclean($map[$i] ?? '已删除'); continue; }
        $name = xclean($map[$i]);
        if ($table === 'student') {
            $url = site_url('admin/student.php?act=view&id=' . $i);
            $tip = '打开该学员档案（课表/课时/财务）';
        } elseif ($table === 'coach') {
            $url = site_url('admin/schedule.php?coach_id=' . $i);
            $tip = '查看该教练的排课记录';
        } else {
            $out[] = $name;
            continue;
        }
        $out[] = '<a href="' . $url . '" title="' . $tip . '">' . $name . '</a>';
    }
    return implode('、', $out);
}

// 取该排课中"已获准请假"的学员ID列表（学员级请假：这些人本次课不消耗课时）
function sched_leave_approved_ids(PDO $pdo, int $scheduleId): array {
    $st = $pdo->prepare("SELECT student_id FROM leave_apply WHERE schedule_id=? AND audit_status=1");
    $st->execute([$scheduleId]);
    return array_values(array_unique(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
}

// 取"当前学员"在指定排课列表中的请假状态：schedule_id => audit_status(0待审/1通过/2驳回)
function sched_leave_map(PDO $pdo, array $scheduleIds, int $studentId): array {
    if (!$scheduleIds) return [];
    $ph = implode(',', array_fill(0, count($scheduleIds), '?'));
    $st = $pdo->prepare("SELECT schedule_id, audit_status FROM leave_apply WHERE student_id=? AND schedule_id IN ({$ph}) ORDER BY id ASC");
    $st->execute(array_merge([$studentId], array_map('intval', $scheduleIds)));
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $map[(int)$r['schedule_id']] = (int)$r['audit_status']; }
    return $map;
}

// 审核状态 → [中文, 徽章样式类]，统一后台/教练端/学员端三处口径
function leave_audit_meta(int $status): array {
    $m = [0 => ['待审核', 'orange'], 1 => ['已通过', 'green'], 2 => ['已驳回', 'red']];
    return $m[$status] ?? ['未知', 'gray'];
}

// 批量取一组排课的全部请假记录：schedule_id => [ student_id => 记录 ]（同一学员取最新一条）
// 供教练端展示"本班哪些学员请假了、审核到哪一步"（学员级请假：多人班级中某人请假不影响其他学员）
function sched_leave_all(PDO $pdo, array $scheduleIds): array {
    if (!$scheduleIds) return [];
    $ph = implode(',', array_fill(0, count($scheduleIds), '?'));
    $st = $pdo->prepare("SELECT * FROM leave_apply WHERE schedule_id IN ({$ph}) ORDER BY id ASC");
    $st->execute(array_map('intval', $scheduleIds));
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[(int)$r['schedule_id']][(int)$r['student_id']] = $r;   // 后写的覆盖先写的 → 留最新
    }
    return $map;
}

// 一组排课的请假申请条数（可按审核状态过滤），用于列表页角标/统计卡
function sched_leave_count(PDO $pdo, array $scheduleIds, ?int $auditStatus = null): int {
    if (!$scheduleIds) return 0;
    $ph = implode(',', array_fill(0, count($scheduleIds), '?'));
    $sql = "SELECT COUNT(*) FROM leave_apply WHERE schedule_id IN ({$ph})";
    $args = array_map('intval', $scheduleIds);
    if ($auditStatus !== null) { $sql .= " AND audit_status=?"; $args[] = $auditStatus; }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return (int)$st->fetchColumn();
}

// 渲染成对联系方式：有号码则输出可拨号链接（手机端点击直接呼叫）
function contact_link(string $phone): string {
    $phone = trim($phone);
    if ($phone === '') return '<span style="color:#999">未填写</span>';
    return '<a href="tel:' . xclean(rawurlencode($phone)) . '" title="点击拨号">' . xclean($phone) . '</a>';
}

