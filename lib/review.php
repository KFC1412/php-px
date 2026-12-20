<?php
/**
 * 课后点评 + 家长回执 + 满意度评分
 * ============================================================================
 * 设计要点：
 *   ① 点评是「课」产生的，不是「人」产生的 —— 一节多人课 = 一条 schedule + N 条 lesson_review，
 *      所以 (schedule_id, student_id) 建唯一索引：重复「标记已上完 / 撤销后再完成」不会刷出重复点评。
 *   ② 点评一定先有「待填写」占位，教练才有地方填。占位在课程完成时由 review_ensure_for_schedule() 生成，
 *      而不是教练打开页面时才建 —— 否则教练不打开就永远看不到「我欠了几条点评」。
 *   ③ 家长回执（ack）与评分（score）分开：回执是「我看到了」，评分是「我满意不满意」，
 *      两者混成一个字段就再也回答不了「发出去的点评有多少家长真的看了」。
 *   ④ 低分（≤3）不拦截，只落一条操作日志并在点评列表标红 —— 满意度是经营信号，不是审批门槛。
 */

/** 课程完成时生成点评占位（幂等） */
function review_ensure_for_schedule(PDO $pdo, int $scheduleId, array $studentIds, int $coachId, string $operator = ''): int {
    if ($scheduleId <= 0 || !$studentIds) return 0;
    $now = date('Y-m-d H:i:s');
    $ins = $pdo->prepare("INSERT OR IGNORE INTO lesson_review(schedule_id,student_id,coach_id,status,created_at,updated_at)
                          VALUES(?,?,?,0,?,?)");
    $n = 0;
    foreach ($studentIds as $sid) {
        $sid = (int)$sid;
        if ($sid <= 0) continue;
        $ins->execute([$scheduleId, $sid, $coachId, $now, $now]);
        if ($ins->rowCount() > 0) $n++;
    }
    if ($n > 0 && $operator !== '') {
        log_operation('课后点评待填写', '排课ID=' . $scheduleId . ' 生成待点评 ' . $n . ' 条（操作人 ' . $operator . '）');
    }
    return $n;
}

/** 教练提交点评：status 0→1，同时通知学员（家长端同源可见） */
function review_submit(PDO $pdo, int $id, string $content, string $tags, int $coachId, string $operator = ''): array {
    $content = trim($content);
    if ($id <= 0) return [false, '点评不存在'];
    if ($content === '') return [false, '点评内容不能为空'];
    if (mb_strlen($content) > 1000) return [false, '点评内容不超过 1000 字'];
    $st = $pdo->prepare("SELECT r.*, s.name AS stu_name, sc.start_time FROM lesson_review r
                         LEFT JOIN student s ON r.student_id = s.id
                         LEFT JOIN schedule sc ON r.schedule_id = sc.id WHERE r.id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return [false, '点评不存在'];
    // 教练只能填自己的；管理员（coachId=0 且 operator 非空）可代填
    if ($coachId > 0 && (int)$r['coach_id'] !== $coachId) return [false, '只能填写自己的点评'];
    if ((int)$r['status'] === 1) return [false, '该点评已提交，如需修改请联系管理员'];

    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE lesson_review SET content=?, tags=?, status=1, updated_at=? WHERE id=?")
        ->execute([$content, trim($tags), $now, $id]);
    log_operation('课后点评提交', '点评ID=' . $id . ' 学员=' . ($r['stu_name'] ?? '') . ' 排课ID=' . (int)$r['schedule_id']);
    notice_to_student((int)$r['student_id'], '教练课后点评已发布',
        '课程（' . (string)($r['start_time'] ?? '') . '）的课后点评已发布：' . mb_substr($content, 0, 80)
        . (mb_strlen($content) > 80 ? '…' : '') . '（登录学员端或家长端可查看全文并回执）', true);
    return [true, '点评已提交'];
}

/** 学员/家长打分（1~5）。score_by 记 parent / student，便于分开统计 */
function review_score(PDO $pdo, int $id, int $score, string $by): array {
    if ($score < 1 || $score > 5) return [false, '评分必须是 1~5'];
    if (!in_array($by, ['parent', 'student'], true)) $by = 'student';
    $st = $pdo->prepare("SELECT r.*, s.name AS stu_name, c.name AS coach_name FROM lesson_review r
                         LEFT JOIN student s ON r.student_id = s.id
                         LEFT JOIN coach c ON r.coach_id = c.id WHERE r.id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return [false, '点评不存在'];
    if ((int)$r['status'] !== 1) return [false, '点评尚未发布，暂不能评分'];
    if ((int)$r['score'] > 0) return [false, '已经评过分了，不能重复评分'];

    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE lesson_review SET score=?, score_by=?, score_at=?, updated_at=? WHERE id=?")
        ->execute([$score, $by, $now, $now, $id]);
    log_operation('课后评分', '点评ID=' . $id . ' 学员=' . ($r['stu_name'] ?? '') . ' 教练=' . ($r['coach_name'] ?? '')
        . ' 评分=' . $score . ' 打分方=' . $by);
    // 低分只做信号：写日志（经营查看）＋ 通知教练本人，不阻塞任何流程
    if ($score <= 3) {
        $pdo->prepare("INSERT INTO message(name,phone,content,is_read,created_at) VALUES(?,?,?,0,?)")
            ->execute(['满意度提醒', '', '学员 ' . ($r['stu_name'] ?? '') . ' 对 ' . (string)($r['created_at'] ?? '')
                . ' 的课程打分 ' . $score . ' 分（点评ID=' . $id . '），建议回访。', $now]);
        // 接着进入「待跟进」：低分必须有结论，不能只留一条没人看的消息
        $pdo->prepare("UPDATE lesson_review SET follow_status=1 WHERE id=? AND follow_status=0")->execute([$id]);
        if ((int)$r['coach_id'] > 0) {
            log_operation('满意度低分', '点评ID=' . $id . ' 教练=' . ($r['coach_name'] ?? '') . ' 分数=' . $score . ' 已进入待跟进');
        }
    }
    return [true, '评分已记录'];
}

/**
 * 低分跟进登记（管理员在点评页填写）
 * status: 1 待跟进（放回队列）/ 2 已跟进（默认，需带结论）
 */
function review_follow(PDO $pdo, int $id, string $note, string $by, int $status = 2): array {
    if (!in_array($status, [1, 2], true)) return [false, '状态无效'];
    $note = mb_substr(trim($note), 0, 300);
    if ($status === 2 && $note === '') return [false, '已跟进必须写一句结论（联系了谁、结果如何）'];
    $st = $pdo->prepare("SELECT r.id, r.score, r.follow_status, s.name AS stu_name FROM lesson_review r
                         LEFT JOIN student s ON r.student_id = s.id WHERE r.id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return [false, '点评不存在'];
    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE lesson_review SET follow_status=?, follow_note=?, follow_at=?, follow_by=?, updated_at=? WHERE id=?")
        ->execute([$status, $note, $status === 2 ? $now : '', $status === 2 ? $by : '', $now, $id]);
    log_operation('点评跟进', '点评ID=' . $id . ' 学员=' . ($r['stu_name'] ?? '') . ' 分数=' . (int)$r['score']
        . ' 结果=' . ($status === 2 ? '已跟进' : '放回待跟进') . ($note !== '' ? ' 结论=' . $note : ''));
    return [true, $status === 2 ? '已记录跟进结论' : '已放回待跟进'];
}

/** 家长「已阅 + 留言」回执 */
function review_ack(PDO $pdo, int $id, string $by, string $msg = ''): array {
    $st = $pdo->prepare("SELECT r.*, s.name AS stu_name FROM lesson_review r
                         LEFT JOIN student s ON r.student_id = s.id WHERE r.id=?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return [false, '点评不存在'];
    if ((int)$r['status'] !== 1) return [false, '点评尚未发布'];
    $now = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE lesson_review SET ack_at=?, ack_by=?, parent_msg=?, updated_at=? WHERE id=?")
        ->execute([$r['ack_at'] !== '' ? $r['ack_at'] : $now, $by, trim($msg), $now, $id]);
    log_operation('家长回执', '点评ID=' . $id . ' 学员=' . ($r['stu_name'] ?? '') . ' 家长=' . $by
        . ($msg !== '' ? ' 留言=' . mb_substr($msg, 0, 50) : ''));
    if ((int)$r['coach_id'] > 0) {
        $pdo->prepare("INSERT INTO message(name,phone,content,is_read,created_at) VALUES(?,?,?,0,?)")
            ->execute(['家长回执·' . $by, '', '学员 ' . ($r['stu_name'] ?? '') . ' 的家长已回执点评（点评ID=' . $id . '）'
                . ($msg !== '' ? '，留言：' . $msg : '') . '。', $now]);
    }
    return [true, '已回执'];
}

/** 某学员的点评列表（学员端/家长端/详情页共用） */
function review_of_student(PDO $pdo, int $studentId, int $limit = 30, bool $onlyPublished = true): array {
    $sql = "SELECT r.*, sc.start_time, c.name AS coach_name, co.name AS course_name
            FROM lesson_review r
            LEFT JOIN schedule sc ON r.schedule_id = sc.id
            LEFT JOIN coach c ON r.coach_id = c.id
            LEFT JOIN course co ON sc.course_id = co.id
            WHERE r.student_id=? AND r.deleted_at=''";
    if ($onlyPublished) $sql .= " AND r.status=1";
    $sql .= " ORDER BY r.id DESC LIMIT " . max(1, min(200, $limit));
    $st = $pdo->prepare($sql);
    $st->execute([$studentId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 教练待填写点评 */
function review_pending_coach(PDO $pdo, int $coachId, int $limit = 50): array {
    $st = $pdo->prepare("SELECT r.*, s.name AS stu_name, sc.start_time, co.name AS course_name
                         FROM lesson_review r
                         LEFT JOIN student s ON r.student_id = s.id
                         LEFT JOIN schedule sc ON r.schedule_id = sc.id
                         LEFT JOIN course co ON sc.course_id = co.id
                         WHERE r.coach_id=? AND r.status=0 AND r.deleted_at=''
                         ORDER BY sc.start_time DESC LIMIT " . max(1, min(200, $limit)));
    $st->execute([$coachId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** 满意度与回执率统计（$from/$to 为 Y-m-d） */
function review_stats(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare("SELECT COUNT(*) cnt,
                                SUM(CASE WHEN status=1 THEN 1 ELSE 0 END) pub,
                                SUM(CASE WHEN ack_at<>'' THEN 1 ELSE 0 END) ack,
                                SUM(CASE WHEN score>0 THEN 1 ELSE 0 END) scored,
                                AVG(CASE WHEN score>0 THEN score END) avg_score,
                                SUM(CASE WHEN score>0 AND score<=3 THEN 1 ELSE 0 END) low,
                                SUM(CASE WHEN follow_status=1 THEN 1 ELSE 0 END) todo
                         FROM lesson_review
                         WHERE deleted_at='' AND created_at BETWEEN ? AND ?");
    $st->execute([$from . ' 00:00:00', $to . ' 23:59:59']);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $pub = (int)($r['pub'] ?? 0);
    return [
        'total'     => (int)($r['cnt'] ?? 0),
        'published' => $pub,
        'ack'       => (int)($r['ack'] ?? 0),
        'scored'    => (int)($r['scored'] ?? 0),
        'follow_todo' => (int)($r['todo'] ?? 0),
        'avg'       => round((float)($r['avg_score'] ?? 0), 2),
        'low'       => (int)($r['low'] ?? 0),
        'ack_rate'  => $pub > 0 ? round((int)($r['ack'] ?? 0) / $pub * 100, 1) : 0.0,
    ];
}

/** 教练满意度排行（按已打分点评，近 N 天） */
function review_coach_rank(PDO $pdo, int $days = 90): array {
    $from = date('Y-m-d 00:00:00', strtotime('-' . max(1, $days) . ' days'));
    $st = $pdo->prepare("SELECT c.id, c.name, COUNT(r.id) cnt, ROUND(AVG(r.score),2) avg_score,
                                SUM(CASE WHEN r.score<=3 THEN 1 ELSE 0 END) low
                         FROM lesson_review r JOIN coach c ON r.coach_id = c.id
                         WHERE r.score>0 AND r.deleted_at='' AND r.score_at>=?
                         GROUP BY c.id, c.name ORDER BY avg_score DESC, cnt DESC");
    $st->execute([$from]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}