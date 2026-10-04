<?php
// 学员课时 / 流失预警 - 公共函数库（页面、处理端、定时任务共用）
//
// 四类标签（一位学员可能同时命中多个）：
//   owe  课时亏空：剩余课时 < 0（已透支，需补缴）
//   low  课时将尽：0 <= 剩余课时 <= 阈值，且上过至少一节课（含「刚好用完」这种最典型的流失前兆）
//   lost 流失风险：上过课，但最后一次已完成课程距今 >= 阈值天数
//                  （不再要求还有剩余课时 ——「课时用完后再没来」正是最需要挽回的情况）
//   idle 长期未开课：从未完成过任何一节课，注册满一定天数且仍有剩余课时
//
// 通知优先级：owe > low > lost > idle（同一位学员一次只发一条最要紧的）

/** 统计每位学员的上课情况，返回 [student_id => ['cnt'=>累计上课节数, 'last'=>'最后上课日(Y-m-d)']] */
function alert_lesson_stats(PDO $pdo): array {
    $st = $pdo->query("SELECT student_id, student_ids, start_time FROM schedule WHERE status=1");
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $d = substr((string)$r['start_time'], 0, 10);
        foreach (sched_id_list($r, 'student_ids', 'student_id') as $sid) {
            if (!isset($out[$sid])) $out[$sid] = ['cnt' => 0, 'last' => ''];
            $out[$sid]['cnt']++;
            if ($d > $out[$sid]['last']) $out[$sid]['last'] = $d;
        }
    }
    return $out;
}

/**
 * 组装全部在读学员的预警指标。
 * @param int $lostDays 流失阈值（天）
 * @param int $lowTh    课时不足阈值
 * @return array<int,array> student_id => 指标行（含 tags 数组）
 */
function alert_build(PDO $pdo, int $lostDays = 14, int $lowTh = 5, int $idleDays = 30): array {
    $lostDays = max(1, min(365, $lostDays));
    $lowTh    = max(0, min(200, $lowTh));
    $idleDays = max(1, min(365, $idleDays));

    $stats   = alert_lesson_stats($pdo);
    $today   = strtotime(date('Y-m-d'));
    $students = $pdo->query("SELECT id,name,phone,remain_lesson,status,created_at FROM student WHERE status=1 ORDER BY name ASC")->fetchAll();

    $rows = [];
    foreach ($students as $s) {
        $sid  = (int)$s['id'];
        $st_  = $stats[$sid] ?? ['cnt' => 0, 'last' => ''];
        $rem  = (int)$s['remain_lesson'];
        $last = $st_['last'];
        // 距今天数：排课表里存在过非法日期（如 2026-09-31），strtotime 会顺延到下月，
        // 算出负数会让人困惑，这里统一钳到 0。
        $days = $last !== '' ? max(0, (int)floor(($today - strtotime($last)) / 86400)) : null;
        $regDays = (int)floor(($today - strtotime(substr((string)$s['created_at'], 0, 10))) / 86400);

        $tags = [];
        if ($rem < 0)                                                  $tags[] = 'owe';
        if ($rem >= 0 && $rem <= $lowTh && $st_['cnt'] > 0)            $tags[] = 'low';
        if ($st_['cnt'] > 0 && $last !== '' && $days >= $lostDays)     $tags[] = 'lost';
        if ($st_['cnt'] === 0 && $rem > 0 && $regDays >= $idleDays)    $tags[] = 'idle';

        if (!$tags) continue;   // 无预警的学员不进列表

        $rows[$sid] = [
            'id'       => $sid,
            'name'     => $s['name'],
            'phone'    => $s['phone'],
            'remain'   => $rem,
            'cnt'      => (int)$st_['cnt'],
            'last'     => $last,
            'days'     => $days,
            'reg_days' => $regDays,
            'tags'     => $tags,
            'created_at' => $s['created_at'],
        ];
    }
    // 排序：标签越多越靠前，其次剩余课时少、离开天数多
    uasort($rows, function ($a, $b) {
        if (count($a['tags']) !== count($b['tags'])) return count($b['tags']) <=> count($a['tags']);
        $ad = $a['days'] ?? -1;
        $bd = $b['days'] ?? -1;
        if ($ad !== $bd) return $bd <=> $ad;
        return $a['remain'] <=> $b['remain'];
    });
    return $rows;
}

/** 标签 → 中文名 + 徽章样式 */
function alert_tag_meta(string $tag): array {
    $map = [
        'owe'  => ['课时亏空', 'red'],
        'low'  => ['课时不足', 'orange'],
        'lost' => ['流失风险', 'red'],
        'idle' => ['长期未开课', 'blue'],
    ];
    return $map[$tag] ?? [$tag, 'gray'];
}

/** 标签 → 通知文案（标题, 正文）。同一个学员取优先级最高的那个标签。 */
function alert_notice_text(array $row, string $tag): array {
    $name = $row['name'];
    $rem  = (int)$row['remain'];
    switch ($tag) {
        case 'owe':
            return ['课时已透支提醒', $name . ' 您好，您的剩余课时已是 ' . $rem . ' 课时（已透支）。为保证后续课程正常安排，请尽快到前台补缴课时费用，谢谢配合。'];
        case 'low':
            return ['课时即将用完提醒', $name . ' 您好，您当前剩余 ' . $rem . ' 课时，已不足。为避免影响正常上课，建议提前续费锁定课程时间。'];
        case 'lost':
            $d = (int)($row['days'] ?? 0);
            return ['好久不见，欢迎回来', $name . ' 您好，您已有 ' . $d . ' 天没有参加训练了，账户中还有 ' . $rem . ' 课时未使用。教练和场地都为您保留着，欢迎回来继续训练！'];
        case 'idle':
            return ['开课提醒', $name . ' 您好，您账户中还有 ' . $rem . ' 课时尚未开始使用。建议尽早预约第一节课程，我们会根据您的时间安排合适的教练。'];
    }
    return ['课程提醒', $name . ' 您好，请关注您的课程与课时情况。'];
}

/** 取该学员的最高优先级标签 */
function alert_top_tag(array $tags): string {
    foreach (['owe', 'low', 'lost', 'idle'] as $t) {
        if (in_array($t, $tags, true)) return $t;
    }
    return '';
}

/**
 * 发送预警通知（写 notice_user）。
 * @param int $dedupeDays 去重窗口：同一学员、同一标题在 N 天内已发过则跳过（0 = 不去重）
 * @return string 'sent' | 'dup' | 'fail'
 */
function alert_notify(PDO $pdo, array $row, int $dedupeDays = 0): string {
    $tag = alert_top_tag($row['tags']);
    if ($tag === '') return 'fail';
    [$title, $content] = alert_notice_text($row, $tag);

    if ($dedupeDays > 0) {
        $since = date('Y-m-d H:i:s', strtotime('-' . $dedupeDays . ' days'));
        $st = $pdo->prepare("SELECT COUNT(*) FROM notice_user WHERE student_id=? AND title=? AND created_at>=?");
        $st->execute([(int)$row['id'], $title, $since]);
        if ((int)$st->fetchColumn() > 0) return 'dup';
    }

    $st = $pdo->prepare("INSERT INTO notice_user(student_id,title,content,is_read,created_at) VALUES(?,?,?,0,?)");
    $st->execute([(int)$row['id'], $title, $content, date('Y-m-d H:i:s')]);
    return 'sent';
}
