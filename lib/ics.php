<?php
/**
 * 课表导出 .ics（iCalendar，v14）
 * ============================================================================
 * 纯手写 RFC 5545 最小可用子集（VCALENDAR + VEVENT），不引任何第三方库/CDN：
 *   · 时间统一转成 UTC（Z 结尾），避免各日历客户端对 TZID 支持不一导致差 8 小时；
 *   · 已取消(status=3)的排课也导出，但标 STATUS:CANCELLED，手机日历里会显示为「已取消」；
 *   · 行折叠按 75 字节（UTF-8 安全截断）处理，中文标题不会乱码。
 */

/** 转义 iCalendar 文本值（反斜杠 / 分号 / 逗号 / 换行） */
function ics_esc(string $s): string {
    $s = str_replace(["\r\n", "\r", "\n"], '\\n', $s);
    return str_replace(['\\', ';', ',',], ['\\\\', '\\;', '\\,'], $s);
}

/** 本地时间串（Y-m-d H:i:s，Asia/Shanghai）→ iCal UTC 时间串 Ymd\THis\Z */
function ics_utc(string $local): string {
    $ts = strtotime($local);
    if ($ts === false) $ts = time();
    return gmdate('Ymd\THis\Z', $ts);
}

/** 行折叠：每行不超过 75 字节（UTF-8 按字符切，不截断半个汉字） */
function ics_fold(string $line): string {
    if (strlen($line) <= 75) return $line;
    $out = '';
    $cur = '';
    $limit = 75;
    $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($chars as $ch) {
        if (strlen($cur) + strlen($ch) > $limit) {
            $out .= $cur . "\r\n ";
            $cur = '';
            $limit = 74;   // 续行开头有一个空格，占 1 字节
        }
        $cur .= $ch;
    }
    return $out . $cur;
}

/**
 * 生成并直接输出 .ics 文件（会清空输出缓冲、设置响应头并 exit）
 * @param array $events 每条：['uid','start','end','summary','location','desc','cancelled'(bool)]
 */
function ics_send(string $filename, array $events, string $calName = '课表'): void {
    while (ob_get_level() > 0) ob_end_clean();
    $nl = "\r\n";
    $out  = 'BEGIN:VCALENDAR' . $nl;
    $out .= 'VERSION:2.0' . $nl;
    $out .= 'PRODID:-//Badminton Training System//Course Calendar v14//CN' . $nl;
    $out .= 'CALSCALE:GREGORIAN' . $nl;
    $out .= 'METHOD:PUBLISH' . $nl;
    $out .= 'X-WR-CALNAME:' . ics_esc($calName) . $nl;
    $out .= 'X-WR-TIMEZONE:Asia/Shanghai' . $nl;
    foreach ($events as $e) {
        $out .= 'BEGIN:VEVENT' . $nl;
        $out .= 'UID:' . ics_esc((string)$e['uid']) . $nl;
        $out .= 'DTSTAMP:' . ics_utc(date('Y-m-d H:i:s')) . $nl;
        $out .= 'DTSTART:' . ics_utc((string)$e['start']) . $nl;
        $out .= 'DTEND:' . ics_utc((string)$e['end']) . $nl;
        $out .= 'SUMMARY:' . ics_esc((string)$e['summary']) . $nl;
        if (($e['location'] ?? '') !== '') $out .= 'LOCATION:' . ics_esc((string)$e['location']) . $nl;
        if (($e['desc'] ?? '') !== '')     $out .= 'DESCRIPTION:' . ics_esc((string)$e['desc']) . $nl;
        $out .= 'STATUS:' . (!empty($e['cancelled']) ? 'CANCELLED' : 'CONFIRMED') . $nl;
        $out .= 'END:VEVENT' . $nl;
    }
    $out .= 'END:VCALENDAR' . $nl;

    // 折行处理：按 \r\n 拆开逐行折叠再拼回
    $lines = explode($nl, rtrim($out, $nl));
    $folded = [];
    foreach ($lines as $ln) { $folded[] = ics_fold($ln); }
    $body = implode($nl, $folded) . $nl;

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"');
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

/** 从 schedule 行（含 course_name / court_name / coach_names）组装一条事件 */
function ics_event_from_schedule(array $s, string $prefix, string $siteName = '', string $roleHint = ''): array {
    $status = (int)($s['status'] ?? 0);
    $course = trim((string)($s['course_name'] ?? '')) !== '' ? (string)$s['course_name'] : '羽毛球培训课';
    $court  = trim((string)($s['court_name'] ?? '')) !== '' ? (string)$s['court_name'] : '';
    $coach  = trim((string)($s['coach_names'] ?? ''));
    $stText = [0 => '待上课', 1 => '已上完', 2 => '请假待审', 3 => '已取消', 4 => '上课中'][$status] ?? '未知';
    $desc = '状态：' . $stText;
    if ($coach !== '') $desc .= '；教练：' . $coach;
    if ($siteName !== '') $desc .= '；机构：' . $siteName;
    if ($roleHint !== '') $desc .= '；' . $roleHint;
    return [
        'uid'       => $prefix . '-sch' . (int)$s['id'] . '@badminton',
        'start'     => (string)$s['start_time'],
        'end'       => (string)$s['end_time'],
        'summary'   => $course . '（' . $siteName . '）',
        'location'  => $court,
        'desc'      => $desc,
        'cancelled' => $status === 3,
    ];
}

/** 通用：查某学员/某教练的排课（含名称）并输出 ics；$mode = 'student' | 'coach' */
function ics_export_schedule(PDO $pdo, string $mode, int $id, string $filename, string $siteName, string $roleHint = ''): void {
    if ($mode === 'student') {
        $sql = "SELECT s.*, c.name AS course_name, ct.name AS court_name
                  FROM schedule s
                  LEFT JOIN course c ON s.course_id = c.id
                  LEFT JOIN court ct ON s.court_id = ct.id
                 WHERE IFNULL(s.deleted_at,'')='' AND (s.student_id = ? OR (',' || REPLACE(s.student_ids,' ','') || ',') LIKE ?)
                   AND s.start_time >= ? ORDER BY s.start_time ASC";
        $st = $pdo->prepare($sql);
        $st->execute([$id, '%,' . $id . ',%', date('Y-m-d 00:00:00', strtotime('-30 day'))]);
    } else {
        $sql = "SELECT s.*, c.name AS course_name, ct.name AS court_name
                  FROM schedule s
                  LEFT JOIN course c ON s.course_id = c.id
                  LEFT JOIN court ct ON s.court_id = ct.id
                 WHERE IFNULL(s.deleted_at,'')='' AND (s.coach_id = ? OR (',' || REPLACE(s.coach_ids,' ','') || ',') LIKE ?)
                   AND s.start_time >= ? ORDER BY s.start_time ASC";
        $st = $pdo->prepare($sql);
        $st->execute([$id, '%,' . $id . ',%', date('Y-m-d 00:00:00', strtotime('-30 day'))]);
    }
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    // 教练姓名映射
    $cn = [];
    foreach ($pdo->query("SELECT id, name FROM coach") as $r) { $cn[(int)$r['id']] = (string)$r['name']; }

    $events = [];
    foreach ($rows as $s) {
        $names = [];
        if ((int)$s['coach_id'] > 0 && ($cn[(int)$s['coach_id']] ?? '') !== '') $names[] = $cn[(int)$s['coach_id']];
        if ((string)($s['coach_ids'] ?? '') !== '') {
            foreach (explode(',', (string)$s['coach_ids']) as $x) {
                $x = (int)trim($x);
                if ($x > 0 && ($cn[$x] ?? '') !== '' && !in_array($cn[$x], $names, true)) $names[] = $cn[$x];
            }
        }
        $s['coach_names'] = implode('、', $names);
        $events[] = ics_event_from_schedule($s, $mode . $id, $siteName, $roleHint);
    }
    ics_send($filename, $events, $siteName . ' · ' . ($mode === 'student' ? '学员课表' : '教练排课'));
}