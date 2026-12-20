<?php
/**
 * 学员成长档案（体测 + 技术等级 + 评语 + 附件）
 * ============================================================================
 * 设计要点：
 *   ① 一次评估存一行，不做「每个指标一行」的窄表 —— 一次体测是同时发生的，
 *      拆开存会让「同一批次的 5 个指标」在时间上各有微小差异，画曲线时对不齐。
 *   ② 技术等级存 JSON（tech），项目清单由 eval_tech_items() 固定，
 *      新增考核项只改这个函数，不动表结构、不跑迁移。
 *   ③ 曲线一律现算（eval_trend），不落地中间结果 —— 与全站「不采用任何缓存」的约定一致。
 *   ④ 附件只收图片且单张 ≤ UPLOAD_IMG_MAX_BYTES（20KB），文件名随机，防猜测遍历。
 */

/** 技术考核项（等级 A 优秀 / B 良好 / C 合格 / D 待加强） */
function eval_tech_items(): array {
    return ['正手高远球', '反手高远球', '正手杀球', '劈吊球', '网前搓放', '发球', '步法移动', '比赛意识'];
}

/** 等级 → 展示文字 */
function eval_grade_label(string $g): string {
    $map = ['A' => 'A 优秀', 'B' => 'B 良好', 'C' => 'C 合格', 'D' => 'D 待加强'];
    return $map[$g] ?? '—';
}

/** 解析 tech JSON（容错：坏数据当空数组，不抛异常） */
function eval_tech(?string $json): array {
    if (!$json) return [];
    $a = json_decode($json, true);
    return is_array($a) ? $a : [];
}

/** 保存一条评估（$id>0 为修改） */
function eval_save(PDO $pdo, array $d, string $operator): array {
    $sid = (int)($d['student_id'] ?? 0);
    if ($sid <= 0) return [false, '请选择学员'];
    $date = trim((string)($d['eval_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return [false, '评估日期格式应为 YYYY-MM-DD'];
    if ($date > date('Y-m-d')) return [false, '评估日期不能晚于今天'];

    $num = function ($k, float $max) use ($d) {
        $v = (float)($d[$k] ?? 0);
        if ($v < 0) return 0.0;
        return $v > $max ? $max : $v;
    };
    $height  = $num('height', 250);
    $weight  = $num('weight', 200);
    $grip    = $num('grip', 120);
    $jump    = $num('jump', 400);
    $shuttle = $num('shuttle', 120);

    // 技术等级：只接受清单内的项与 A~D 等级，其余丢弃（避免脏键写进 JSON）
    $techIn = is_array($d['tech'] ?? null) ? $d['tech'] : [];
    $tech = [];
    foreach (eval_tech_items() as $item) {
        $g = strtoupper(trim((string)($techIn[$item] ?? '')));
        if (in_array($g, ['A', 'B', 'C', 'D'], true)) $tech[$item] = $g;
    }
    $comment = mb_substr(trim((string)($d['comment'] ?? '')), 0, 1000);
    $photos  = trim((string)($d['photos'] ?? ''));
    $coachId = (int)($d['coach_id'] ?? 0);
    $now = date('Y-m-d H:i:s');
    $id  = (int)($d['id'] ?? 0);

    if ($id > 0) {
        $old = $pdo->prepare("SELECT * FROM student_eval WHERE id=?");
        $old->execute([$id]);
        $o = $old->fetch(PDO::FETCH_ASSOC);
        if (!$o) return [false, '记录不存在'];
        $pdo->prepare("UPDATE student_eval SET eval_date=?,height=?,weight=?,grip=?,jump=?,shuttle=?,tech=?,comment=?,coach_id=?,photos=? WHERE id=?")
            ->execute([$date, $height, $weight, $grip, $jump, $shuttle, json_encode($tech, JSON_UNESCAPED_UNICODE),
                $comment, $coachId, $photos, $id]);
        log_operation('成长档案修改', '学员ID=' . $sid . ' 评估ID=' . $id . ' 日期=' . $date, 'student_eval:' . $id, $o, [
            'eval_date' => $date, 'height' => $height, 'weight' => $weight, 'grip' => $grip,
            'jump' => $jump, 'shuttle' => $shuttle, 'tech' => $tech, 'comment' => $comment,
        ]);
        return [true, '已保存修改'];
    }

    // 可选：这次评估来自哪条课后点评（点评已经写过课堂观察，不必重录一遍）
    $srcReview = (int)($d['source_review_id'] ?? 0);
    if ($srcReview > 0) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM lesson_review WHERE id=? AND student_id=? AND deleted_at=''");
        $chk->execute([$srcReview, $sid]);
        if ((int)$chk->fetchColumn() === 0) $srcReview = 0;   // 不是这个学员的点评就丢掉，避免挂错
    }

    $pdo->prepare("INSERT INTO student_eval(student_id,eval_date,height,weight,grip,jump,shuttle,tech,comment,coach_id,photos,created_by,source_review_id,created_at)
                   VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$sid, $date, $height, $weight, $grip, $jump, $shuttle, json_encode($tech, JSON_UNESCAPED_UNICODE),
            $comment, $coachId, $photos, $operator, $srcReview, $now]);
    $newId = (int)$pdo->lastInsertId();
    log_operation('成长档案新增', '学员ID=' . $sid . ' 评估ID=' . $newId . ' 日期=' . $date, 'student_eval:' . $newId, null, [
        'eval_date' => $date, 'height' => $height, 'weight' => $weight,
    ]);
    // 有评估就通知学员/家长：成长档案更新（家长最关心的就是「孩子有没有进步」）
    notice_to_student($sid, '成长档案已更新', '教练为您登记了 ' . $date . ' 的体测与技术评估，登录可查看进步曲线。');
    return [true, '已新增评估'];
}

/** 某学员的全部评估（按日期升序，便于画曲线） */
function eval_list(PDO $pdo, int $studentId, bool $asc = true): array {
    $st = $pdo->prepare("SELECT e.*, c.name AS coach_name FROM student_eval e
                         LEFT JOIN coach c ON e.coach_id = c.id
                         WHERE e.student_id=? AND e.deleted_at='' ORDER BY e.eval_date " . ($asc ? 'ASC' : 'DESC') . ", e.id " . ($asc ? 'ASC' : 'DESC'));
    $st->execute([$studentId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 最近一次评估 */
function eval_latest(PDO $pdo, int $studentId): ?array {
    $rows = eval_list($pdo, $studentId, false);
    return $rows[0] ?? null;
}

/** 曲线数据：返回 [ ['label'=>'身高','unit'=>'cm','points'=>[[date,val],...]], ... ] */
function eval_trend(PDO $pdo, int $studentId): array {
    $rows = eval_list($pdo, $studentId, true);
    $defs = [
        ['height', '身高', 'cm'], ['weight', '体重', 'kg'], ['grip', '握力', 'kg'],
        ['jump', '立定跳远', 'cm'], ['shuttle', '往返跑', 's'],
    ];
    $out = [];
    foreach ($defs as [$k, $label, $unit]) {
        $pts = [];
        foreach ($rows as $r) {
            $v = (float)$r[$k];
            if ($v > 0) $pts[] = [$r['eval_date'], $v];
        }
        if (count($pts) >= 1) $out[] = ['key' => $k, 'label' => $label, 'unit' => $unit, 'points' => $pts];
    }
    return $out;
}

/** 技术等级变化：返回 [ '正手高远球' => [['2026-01-01','C'],['2026-03-01','B']] ] */
function eval_tech_trend(PDO $pdo, int $studentId): array {
    $rows = eval_list($pdo, $studentId, true);
    $out = [];
    foreach ($rows as $r) {
        foreach (eval_tech($r['tech']) as $item => $g) {
            $out[$item][] = [$r['eval_date'], $g];
        }
    }
    return $out;
}

/** 等级箭头：比较最后一次与上一次 */
function eval_tech_delta(array $hist): string {
    $n = count($hist);
    if ($n < 2) return '';
    $a = $hist[$n - 2][1];
    $b = $hist[$n - 1][1];
    if ($a === $b) return '持平';
    return strcmp($b, $a) < 0 ? '↑ 提升' : '↓ 回落';   // A < B < C < D，字母越小越好
}